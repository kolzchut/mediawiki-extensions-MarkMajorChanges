<?php

namespace MediaWiki\Extension\MarkMajorChanges\Tests\Integration;

use Article;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\MarkMajorChanges\MajorChangeAction;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Output\OutputPage;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Status\Status;
use MediaWikiIntegrationTestCase;
use MWHttpRequest;
use Wikimedia\TestingAccessWrapper;

/**
 * What the page says when the change tag or its log entry was not saved
 * (kolzchut/kz-mediawiki-main#439). The tag and the log entry are saved for real;
 * only Jira is a mock.
 *
 * @covers \MediaWiki\Extension\MarkMajorChanges\MajorChangeAction
 * @group MarkMajorChanges
 * @group Database
 */
class MajorChangeActionSaveTest extends MediaWikiIntegrationTestCase {

	private RequestContext $context;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			'MarkMajorChangesJiraConf' => [
				'url' => 'https://jira.example.test',
				'username' => 'test-user',
				'password' => 'test-password',
				'project' => 'TEST',
				'shortlinkFormat' => null,
			],
			// The main namespace is exempt, so one issue is attempted per language
			'MarkMajorChangesLangLinksExemptNamespaces' => [ NS_MAIN ],
			'MarkMajorChangesLanguages' => [ 'ar' ],
		] );
		$this->context = new RequestContext();
		$this->context->setRequest( new FauxRequest( [] ) );
		$this->context->setTitle( $this->getExistingTestPage( 'MarkMajorChanges save page' )->getTitle() );
		$this->context->setUser( $this->getTestSysop()->getUser() );
	}

	/**
	 * Run the success page once, with a new output page
	 *
	 * @param string $uselang
	 * @param int $jiraIssues How many Jira issues must be created
	 * @return string The page's HTML
	 */
	private function sendForm( string $uselang, int $jiraIssues ): string {
		$this->context->setLanguage( $uselang );
		$this->context->setOutput( new OutputPage( $this->context ) );

		$jira = $this->createMock( MWHttpRequest::class );
		$jira->method( 'execute' )->willReturn( Status::newGood() );
		$jira->method( 'getContent' )->willReturn( '{"key":"KZ-42"}' );

		$services = $this->getServiceContainer();
		$action = $this->getMockBuilder( MajorChangeAction::class )
			->setConstructorArgs( [
				Article::newFromTitle( $this->context->getTitle(), $this->context ),
				$this->context,
				$services->getMainConfig(),
				$services->getContentLanguage(),
				$services->getLanguageNameUtils(),
				$services->getPermissionManager(),
				$this->createNoOpMock( HttpRequestFactory::class ),
				$services->getConnectionProvider(),
				$services->getRevisionLookup(),
			] )
			->onlyMethods( [ 'getJiraApiRequestCreateIssue' ] )
			->getMock();
		$action->expects( $this->exactly( $jiraIssues ) )
			->method( 'getJiraApiRequestCreateIssue' )->willReturn( $jira );
		TestingAccessWrapper::newFromObject( $action )->reason = 'a reason';

		$action->onSuccess();

		return $this->context->getOutput()->getHTML();
	}

	/**
	 * @return int[] How many change tags the page's revision has, and how many log entries
	 */
	private function countSaved(): array {
		$tags = $this->getServiceContainer()->getChangeTagsStore()->getTags(
			$this->getDb(), null, $this->context->getTitle()->getLatestRevID()
		);
		$logEntries = $this->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( 'logging' )
			->where( [ 'log_type' => 'tag', 'log_action' => 'update' ] )->caller( __METHOD__ )->fetchField();
		return [ count( $tags ), (int)$logEntries ];
	}

	public static function provideLanguages(): array {
		return [
			'English' => [
				'en',
				'The changes were applied.',
				'This revision was already marked as a major change.',
				'The action failed: the revision was not marked as a major change',
			],
			'Hebrew' => [
				'he',
				'השינויים הוחלו.',
				'הגרסה הזו כבר סומנה כשינוי מהותי.',
				'הפעולה נכשלה: הגרסה לא סומנה כשינוי מהותי',
			],
		];
	}

	/**
	 * The revision has the tag from the first submit, so the second one saves nothing.
	 * Its Jira issue is still created, as before.
	 *
	 * @dataProvider provideLanguages
	 */
	public function testSecondSubmitDoesNotReportSuccess( string $uselang, string $applied, string $already ) {
		$first = $this->sendForm( $uselang, 1 );
		$this->assertStringContainsString( $applied, $first );
		$this->assertStringNotContainsString( $already, $first );
		$this->assertSame( [ 1, 1 ], $this->countSaved() );
		$actionComplete = wfMessage( 'actioncomplete' )->inLanguage( $uselang )->text();
		$this->assertSame( $actionComplete, $this->context->getOutput()->getPageTitle() );

		$second = $this->sendForm( $uselang, 1 );
		$this->assertStringNotContainsString( $applied, $second );
		$this->assertStringContainsString( $already, $second );
		$this->assertStringContainsString( 'KZ-42', $second );
		$this->assertSame( [ 1, 1 ], $this->countSaved() );
		$this->assertNotSame( $actionComplete, $this->context->getOutput()->getPageTitle() );
	}

	/**
	 * A tag without its log entry would make the next submit count as a repeat, so
	 * neither is kept. No Jira issue is created, as before.
	 *
	 * The error is a real one, from a statement sent between the tag and its log entry.
	 * The rollback must take the whole transaction, not go back to a savepoint: a MySQL
	 * deadlock removes the savepoints too, and MediaWiki then loops until the request
	 * times out. A real deadlock needs a second connection, which cannot see the
	 * temporary tables that tests use, so the test checks for the full rollback.
	 *
	 * @dataProvider provideLanguages
	 */
	public function testDatabaseErrorSavesNothingAndSaysSo(
		string $uselang, string $applied, string $already, string $failed
	) {
		$lbFactory = $this->getServiceContainer()->getDBLoadBalancerFactory();
		$dbw = $lbFactory->getPrimaryDatabase();
		$fail = true;
		$fname = __METHOD__;
		$this->setTemporaryHook( 'ChangeTagsAfterUpdateTags', static function () use ( $dbw, $fname, &$fail ) {
			if ( $fail ) {
				$dbw->newInsertQueryBuilder()->insertInto( 'logging' )
					->row( [ 'no_such_column' => 1 ] )->caller( $fname )->execute();
			}
		} );

		// As in a web request, where one transaction holds everything
		$dbw->setFlag( DBO_TRX );
		try {
			$dbw->newInsertQueryBuilder()->insertInto( 'updatelog' )
				->row( [ 'ul_key' => 'markmajorchanges-earlier-write' ] )->caller( __METHOD__ )->execute();
			$html = $this->sendForm( $uselang, 0 );
			$lbFactory->commitPrimaryChanges( __METHOD__ );
		} finally {
			$lbFactory->rollbackPrimaryChanges( __METHOD__ );
			$dbw->clearFlag( DBO_TRX );
		}

		$this->assertStringContainsString( $failed, $html );
		$this->assertStringContainsString( 'cdx-message--error', $html );
		$this->assertStringNotContainsString( $applied, $html );
		$this->assertStringNotContainsString( 'no_such_column', $html );
		$this->assertSame( [ 0, 0 ], $this->countSaved() );
		$this->newSelectQueryBuilder()->select( 'ul_key' )->from( 'updatelog' )
			->where( [ 'ul_key' => 'markmajorchanges-earlier-write' ] )->caller( __METHOD__ )
			->assertEmptyResult();

		// So the form can be sent again, as the page says
		$fail = false;
		$this->assertStringContainsString( $applied, $this->sendForm( $uselang, 1 ) );
		$this->assertSame( [ 1, 1 ], $this->countSaved() );
	}
}
