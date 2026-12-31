<?php

namespace MediaWiki\Extension\MarkMajorChanges\Tests\Integration;

use Article;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\MarkMajorChanges\MajorChangeAction;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Status\Status;
use MediaWikiIntegrationTestCase;
use MWHttpRequest;

/**
 * What the editor sees when the parent Jira issue is refused, or cannot be checked
 * (kolzchut/kz-mediawiki-main#422). The whole form is sent; only Jira is a mock.
 *
 * @covers \MediaWiki\Extension\MarkMajorChanges\MajorChangeAction
 * @group MarkMajorChanges
 * @group Database
 */
class MajorChangeActionParentIssueTest extends MediaWikiIntegrationTestCase {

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
			// The main namespace is exempt, so the page needs no language links
			'MarkMajorChangesLangLinksExemptNamespaces' => [ NS_MAIN ],
			'MarkMajorChangesLanguages' => [ 'ar' ],
		] );
	}

	/**
	 * Send the form with a parent issue. The test fails if the change is then saved.
	 *
	 * @param string $uselang
	 * @param int $httpStatus
	 * @param Status $status What executing the Jira request returns
	 * @param string $body
	 * @return string The HTML of the page
	 */
	private function sendForm( string $uselang, int $httpStatus, Status $status, string $body ): string {
		$jira = $this->createMock( MWHttpRequest::class );
		$jira->method( 'execute' )->willReturn( $status );
		$jira->method( 'getStatus' )->willReturn( $httpStatus );
		$jira->method( 'getContent' )->willReturn( $body );
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->once() )->method( 'create' )
			->with( 'https://jira.example.test/rest/api/2/issue/KZ-7' )->willReturn( $jira );

		$title = $this->getExistingTestPage( 'MarkMajorChanges parent issue page' )->getTitle();
		$user = $this->getTestUser()->getUser();
		$this->overrideUserPermissions( $user, [ 'read', 'edit', 'changetags', 'markmajorchange' ] );
		$request = new FauxRequest( [
			'wpjira_issue_id' => 'KZ-7',
			'wpreason' => [],
			'wpreason-other' => 'the typed reason',
			'wpEditToken' => $user->getEditToken(),
		], true );
		$context = new RequestContext();
		$context->setRequest( $request );
		$context->setTitle( $title );
		$context->setUser( $user );
		$context->setLanguage( $uselang );

		$services = $this->getServiceContainer();
		$action = $this->getMockBuilder( MajorChangeAction::class )
			->setConstructorArgs( [
				Article::newFromTitle( $title, $context ),
				$context,
				$services->getMainConfig(),
				$services->getContentLanguage(),
				$services->getLanguageNameUtils(),
				$services->getPermissionManager(),
				$factory,
				$services->getConnectionProvider(),
				$services->getRevisionLookup(),
			] )
			->onlyMethods( [ 'saveTags' ] )
			->getMock();
		$action->expects( $this->never() )->method( 'saveTags' );

		$action->show();

		return $context->getOutput()->getHTML();
	}

	public static function provideLanguages(): array {
		return [
			'English' => [
				'en',
				'Issue KZ-7 could not be checked in Jira, so it is unclear whether it exists. ' .
					'Nothing was saved, and you can send the form again. Cause: ',
				"Jira issue KZ-7 doesn't exist.",
				'HTTP request timed out.',
			],
			'Hebrew' => [
				'he',
				"לא ניתן היה לבדוק את קריאה KZ-7 בג'ירה, ולכן לא ברור אם היא קיימת. " .
					'דבר לא נשמר, ואפשר לשלוח את הטופס שוב. הסיבה: ',
				"קריאה KZ-7 לא קיימת בג'ירה.",
				'זמן ההמתנה של בקשת ה־HTTP פג.',
			],
		];
	}

	/**
	 * @dataProvider provideLanguages
	 */
	public function testUnreachableJiraIsNotAMissingIssue(
		string $uselang, string $unchecked, string $missing, string $cause
	) {
		$status = Status::newFatal( 'http-timed-out', 'https://jira.example.test' );
		$status->fatal( 'http-bad-status', '0', 'Error' );

		$html = $this->sendForm( $uselang, 0, $status, '' );

		$text = html_entity_decode( strip_tags( $html ), ENT_QUOTES );
		$this->assertStringContainsString( $unchecked . $cause, $text );
		$this->assertStringNotContainsString( $missing, $text );
		// The form is shown again with what the editor typed
		$this->assertStringContainsString( 'the typed reason', $html );
		$this->assertMatchesRegularExpression( '/value=["\']KZ-7["\']/', $html );
	}

	/**
	 * @dataProvider provideLanguages
	 */
	public function testMissingIssueIsStillReportedAsMissing(
		string $uselang, string $unchecked, string $missing
	) {
		$html = $this->sendForm(
			$uselang, 404, Status::newFatal( 'http-bad-status', 404, 'Not Found' ),
			'{"errorMessages":["Issue does not exist"]}'
		);

		$text = html_entity_decode( strip_tags( $html ), ENT_QUOTES );
		$this->assertStringContainsString( $missing, $text );
		$this->assertStringNotContainsString( $unchecked, $text );
	}

	/**
	 * Jira's raw answer is untrusted upstream text
	 */
	public function testJirasErrorBodyIsShownLiterally() {
		$body = "'''bold''' [[Main Page]] {{SITENAME}} <b>tag</b>";

		$html = $this->sendForm( 'en', 401, Status::newFatal( 'http-bad-status', 401, 'Unauthorized' ), $body );

		$this->assertStringContainsString( '<bdi>' . htmlspecialchars( $body, ENT_QUOTES ) . '</bdi>', $html );
	}
}
