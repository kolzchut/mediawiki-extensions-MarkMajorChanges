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

	/** @var bool[] For each Jira issue, whether database writes were still uncommitted */
	private array $uncommittedAtJira = [];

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
			->method( 'getJiraApiRequestCreateIssue' )->willReturnCallback( function () use ( $jira ) {
				$this->uncommittedAtJira[] = $this->getServiceContainer()
					->getDBLoadBalancerFactory()->hasPrimaryChanges();
				return $jira;
			} );
		TestingAccessWrapper::newFromObject( $action )->reason = 'a reason';

		$action->onSuccess();

		return $this->context->getOutput()->getHTML();
	}

	/**
	 * Send the form as in a web request, where one transaction holds everything that
	 * is not committed explicitly, and MediaWiki commits the rest at the end
	 *
	 * @param string $uselang
	 * @param int $jiraIssues How many Jira issues must be created
	 * @param bool $earlierWrite Whether something else wrote to the database before
	 * @return string The page's HTML
	 */
	private function sendFormInWebRequest( string $uselang, int $jiraIssues, bool $earlierWrite ): string {
		$lbFactory = $this->getServiceContainer()->getDBLoadBalancerFactory();
		$dbw = $lbFactory->getPrimaryDatabase();
		$dbw->setFlag( DBO_TRX );
		try {
			if ( $earlierWrite ) {
				$dbw->newInsertQueryBuilder()->insertInto( 'updatelog' )
					->row( [ 'ul_key' => 'markmajorchanges-earlier-write' ] )->caller( __METHOD__ )->execute();
			}
			$html = $this->sendForm( $uselang, $jiraIssues );
			$lbFactory->commitPrimaryChanges( __METHOD__ );
		} finally {
			$lbFactory->rollbackPrimaryChanges( __METHOD__ );
			$dbw->clearFlag( DBO_TRX );
		}
		return $html;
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

	public static function provideDatabaseFailures(): array {
		$cases = [];
		foreach ( self::provideLanguages() as $name => [ $uselang, $applied, , $failed ] ) {
			$cases["$name, between the tag and its log entry"] = [ $uselang, $applied, $failed, false, true ];
			$cases["$name, during the commit"] = [ $uselang, $applied, $failed, true, false ];
		}
		return $cases;
	}

	/**
	 * A tag without its log entry would make the next submit count as a repeat, so
	 * neither is kept. No Jira issue is created, also when it is the commit that fails
	 * (kolzchut/kz-mediawiki-main#441).
	 *
	 * The error is a real one, from a statement that the database refuses. For the
	 * commit it is a statement that MediaWiki runs as part of committing, just before
	 * COMMIT itself, which cannot be made to fail here on every database.
	 *
	 * The rollback must take the whole transaction, not go back to a savepoint: a MySQL
	 * deadlock removes the savepoints too, and MediaWiki then loops until the request
	 * times out. A real deadlock needs a second connection, which cannot see the
	 * temporary tables that tests use, so the test checks for the full rollback.
	 *
	 * @dataProvider provideDatabaseFailures
	 */
	public function testDatabaseErrorSavesNothingAndSaysSo(
		string $uselang, string $applied, string $failed, bool $atCommit, bool $earlierWrite
	) {
		$dbw = $this->getServiceContainer()->getConnectionProvider()->getPrimaryDatabase();
		$fail = true;
		$fname = __METHOD__;
		$this->setTemporaryHook( 'ChangeTagsAfterUpdateTags',
			static function () use ( $dbw, $fname, $atCommit, &$fail ) {
				$refused = static fn () => $dbw->newInsertQueryBuilder()->insertInto( 'logging' )
					->row( [ 'no_such_column' => 1 ] )->caller( $fname )->execute();
				if ( $fail && $atCommit ) {
					$dbw->onTransactionPreCommitOrIdle( $refused, $fname );
				} elseif ( $fail ) {
					$refused();
				}
			}
		);

		$html = $this->sendFormInWebRequest( $uselang, 0, $earlierWrite );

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
		$this->assertStringContainsString( $applied, $this->sendFormInWebRequest( $uselang, 1, false ) );
		$this->assertSame( [ 1, 1 ], $this->countSaved() );
	}

	public static function provideEarlierWrite(): array {
		return [
			'nothing else was written' => [ false ],
			// Core refuses to commit another caller's write, so the form still works but
			// is no longer protected from a failed commit
			'something else was written first' => [ true ],
		];
	}

	/**
	 * The tag and its log entry are committed before the first Jira issue is created
	 * (kolzchut/kz-mediawiki-main#441).
	 *
	 * @dataProvider provideEarlierWrite
	 */
	public function testSavedBeforeJiraUnlessSomethingElseWasWritten( bool $earlierWrite ) {
		$html = $this->sendFormInWebRequest( 'en', 1, $earlierWrite );

		$this->assertSame( [ $earlierWrite ], $this->uncommittedAtJira );
		$this->assertStringContainsString( 'KZ-42', $html );
		$this->assertSame( [ 1, 1 ], $this->countSaved() );
	}
}
