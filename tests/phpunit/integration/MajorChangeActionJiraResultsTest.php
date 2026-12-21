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
 * What the success page says about each Jira issue it tried to create
 * (kolzchut/kz-mediawiki-main#410), rendered with the real messages in each
 * interface language. Only Jira is a mock: the issue request runs through the
 * action's own code, and the change tag save is stubbed out.
 *
 * @covers \MediaWiki\Extension\MarkMajorChanges\MajorChangeAction
 * @group MarkMajorChanges
 * @group Database
 */
class MajorChangeActionJiraResultsTest extends MediaWikiIntegrationTestCase {

	/** Wikitext and HTML that must reach the page as text, not markup */
	private const MARKUP_BODY = "'''bold''' [[Main Page]] {{SITENAME}} <b>tag</b> [https://evil.example.test link]";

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
	}

	/**
	 * Mark a page as changed with Jira answering every request the same way, and
	 * return the HTML the success page shows.
	 *
	 * @param string $uselang Interface language of the editor
	 * @param Status $jiraStatus What executing the Jira request returns
	 * @param string $jiraBody The body Jira answers with
	 * @return string
	 */
	private function renderSuccessPage( string $uselang, Status $jiraStatus, string $jiraBody ): string {
		return $this->renderSuccessPageForAnswers( $uselang, [ $this->newJiraResponse( $jiraStatus, $jiraBody ) ] );
	}

	/**
	 * @param Status $status What executing the request returns
	 * @param string $body
	 * @return MWHttpRequest
	 */
	private function newJiraResponse( Status $status, string $body ): MWHttpRequest {
		// Core reports 0 when no HTTP status came back
		$httpStatus = $status->isOK() ? 201 : 0;
		foreach ( $status->getMessages() as $message ) {
			if ( $message->getKey() === 'http-bad-status' ) {
				$httpStatus = (int)$message->getParams()[0]->getValue();
			}
		}
		$response = $this->createMock( MWHttpRequest::class );
		$response->method( 'execute' )->willReturn( $status );
		$response->method( 'getStatus' )->willReturn( $httpStatus );
		$response->method( 'getContent' )->willReturn( $body );
		return $response;
	}

	/**
	 * @param string $uselang Interface language of the editor
	 * @param MWHttpRequest[] $answers One for each of $wgMarkMajorChangesLanguages, in order
	 * @return string
	 */
	private function renderSuccessPageForAnswers( string $uselang, array $answers ): string {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->exactly( count( $answers ) ) )->method( 'create' )
			->willReturnOnConsecutiveCalls( ...$answers );

		$title = $this->getExistingTestPage( 'MarkMajorChanges Jira results page' )->getTitle();
		$context = new RequestContext();
		$context->setRequest( new FauxRequest( [] ) );
		$context->setTitle( $title );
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
		$action->method( 'saveTags' )->willReturn( true );

		$action->onSuccess();

		return $context->getOutput()->getHTML();
	}

	/**
	 * @param string $key
	 * @param string $lang
	 * @return string The message's text as a plaintext param shows it
	 */
	private function plaintextIn( string $key, string $lang ): string {
		return htmlspecialchars( wfMessage( $key )->inLanguage( $lang )->text(), ENT_QUOTES );
	}

	public static function provideLanguages(): array {
		return [
			// The words of markmajorchanges-jira-error that say no issue was created
			'English' => [ 'en', 'Error creating Jira issue' ],
			'Hebrew' => [ 'he', 'לא ניתן היה ליצור פניה' ],
		];
	}

	/**
	 * Jira answered with a success status but no readable key, so the issue may
	 * exist. The page must say so without also saying the issue was not created.
	 *
	 * @dataProvider provideLanguages
	 */
	public function testUnreadableAnswerMakesNoClaimOfFailure( string $uselang, string $failureClaim ) {
		$html = $this->renderSuccessPage(
			$uselang, Status::newGood(), '<html><body><h1>502 Bad Gateway</h1></body></html>'
		);

		$this->assertStringContainsString(
			$this->plaintextIn( 'markmajorchanges-jira-unreadable-response', $uselang ), $html
		);
		$this->assertStringNotContainsString( $failureClaim, $html );
		$this->assertStringContainsString( 'cdx-message--warning', $html );
		$this->assertStringNotContainsString( 'cdx-message--error', $html );
		// The language code the issue was for is still named
		$this->assertStringContainsString( "'<bdi>ar</bdi>'", $html );
	}

	public static function provideFailedStatuses(): array {
		$cases = [];
		foreach ( self::provideLanguages() as $name => [ $uselang, $failureClaim ] ) {
			$cases["$name, refused"] = [ $uselang, $failureClaim, 400, true ];
			$cases["$name, no definite answer"] = [ $uselang, $failureClaim, 502, false ];
		}
		return $cases;
	}

	/**
	 * A failed request reports the body that came back, which is untrusted upstream
	 * text. Only a refusal says that no issue was created
	 * (kolzchut/kz-mediawiki-main#422).
	 *
	 * @dataProvider provideFailedStatuses
	 */
	public function testJirasErrorBodyIsShownLiterally(
		string $uselang, string $failureClaim, int $httpStatus, bool $claimsFailure
	) {
		$html = $this->renderSuccessPage(
			$uselang, Status::newFatal( 'http-bad-status', $httpStatus, 'Reason' ), self::MARKUP_BODY
		);

		$this->assertSame( $claimsFailure, str_contains( $html, 'cdx-message--error' ) );
		$this->assertSame( !$claimsFailure, str_contains( $html, 'cdx-message--warning' ) );
		$this->assertSame( $claimsFailure, str_contains( $html, $failureClaim ) );
		$this->assertStringContainsString( htmlspecialchars( self::MARKUP_BODY, ENT_QUOTES ), $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringNotContainsString( 'evil.example.test"', $html );
		$this->assertStringNotContainsString( 'title="Main Page', $html );
	}

	public static function provideRetryAdvice(): array {
		return [
			'English' => [ 'en', 'Check Jira before trying again' ],
			'Hebrew' => [ 'he', "אנא בדקו בג'ירה לפני שתנסו שוב" ],
		];
	}

	/**
	 * Trying again after a lost answer can create a second issue, so the page asks the
	 * editor to look in Jira first, whether or not the answer had a body
	 * (kolzchut/kz-mediawiki-main#422).
	 *
	 * @dataProvider provideRetryAdvice
	 */
	public function testUnknownResultAsksToCheckJiraFirst( string $uselang, string $advice ) {
		$answers = [
			'timeout' => [ Status::newFatal( 'http-timed-out', 'https://jira.example.test' ), '' ],
			'502' => [ Status::newFatal( 'http-bad-status', 502, 'Bad Gateway' ), 'Bad Gateway' ],
			'unreadable success' => [ Status::newGood(), 'not JSON' ],
		];
		foreach ( $answers as $name => [ $status, $body ] ) {
			$html = html_entity_decode( $this->renderSuccessPage( $uselang, $status, $body ), ENT_QUOTES );
			$this->assertSame( 1, substr_count( $html, $advice ), $name );
		}
	}

	public static function provideMixedResultTexts(): array {
		return [
			'English' => [
				'en',
				"Jira issue KZ-42 was created for language code 'ar'.",
				"whether a Jira issue was created for language code 'ru'.",
				"Error creating Jira issue for language code 'en': refused",
				'Do not send this form again: it would create a duplicate for each language whose issue was ' .
					'already created. If an issue is missing, create it directly in Jira.',
			],
			'Hebrew' => [
				'he',
				"פניה KZ-42 נוצרה בג'ירה עבור קוד שפה 'ar'.",
				"לא ברור אם נוצרה פניה בג'ירה עבור קוד שפה 'ru'.",
				"לא ניתן היה ליצור פניה חדשה בג'ירה עבור קוד שפה 'en': refused",
				'אל תשלחו את הטופס שוב: שליחה נוספת תיצור פניה כפולה עבור כל שפה שכבר נוצרה לה פניה. ' .
					"אם חסרה פניה, צרו אותה ישירות בג'ירה.",
			],
		];
	}

	/**
	 * One submit can create several issues, and sending the form again creates all of
	 * them again. So the page names each issue that was created, and tells the editor
	 * not to send the form again but to create a missing one in Jira (kolzchut/kz-mediawiki-main#432).
	 *
	 * @dataProvider provideMixedResultTexts
	 */
	public function testMixedResultsAreReportedPerLanguage(
		string $uselang, string $created, string $unknown, string $failed, string $whatToDo
	) {
		$this->overrideConfigValue( 'MarkMajorChangesLanguages', [ 'ar', 'ru', 'en' ] );

		$html = $this->renderSuccessPageForAnswers( $uselang, [
			$this->newJiraResponse( Status::newGood(), '{"key":"KZ-42"}' ),
			$this->newJiraResponse( Status::newFatal( 'http-bad-status', 504, 'Gateway Timeout' ), 'lost' ),
			$this->newJiraResponse( Status::newFatal( 'http-bad-status', 400, 'Bad Request' ), 'refused' ),
		] );

		$text = html_entity_decode( strip_tags( $html ), ENT_QUOTES );
		$this->assertStringContainsString( $created, $text );
		$this->assertStringContainsString( $unknown, $text );
		$this->assertStringContainsString( ': lost', $text );
		$this->assertStringContainsString( $failed, $text );
		$this->assertSame( 1, substr_count( $text, $whatToDo ) );
		// The saved change tag has a success box too
		$this->assertSame( 2, substr_count( $html, 'cdx-message--success' ) );
		// The unknown result, and the request not to send the form again
		$this->assertSame( 2, substr_count( $html, 'cdx-message--warning' ) );
		$this->assertSame( 1, substr_count( $html, 'cdx-message--error' ) );
	}

	/**
	 * A language that is listed twice gets one issue (kolzchut/kz-mediawiki-main#439).
	 * The mocked factory fails the test on a second request for it.
	 */
	public function testRepeatedLanguageCreatesOneIssue() {
		$this->overrideConfigValue( 'MarkMajorChangesLanguages', [ 'ar', 'ru', 'ar', 'ru' ] );

		$html = $this->renderSuccessPageForAnswers( 'en', [
			$this->newJiraResponse( Status::newGood(), '{"key":"KZ-42"}' ),
			$this->newJiraResponse( Status::newGood(), '{"key":"KZ-43"}' ),
		] );

		$this->assertStringContainsString( "Jira issue KZ-42 was created for language code 'ar'.", $html );
		$this->assertStringContainsString( "Jira issue KZ-43 was created for language code 'ru'.", $html );
	}

	public static function provideUniformResults(): array {
		return [
			'all created' => [ Status::newGood(), 2 ],
			'none created' => [ Status::newFatal( 'http-bad-status', 400, 'Bad Request' ), 0 ],
		];
	}

	/**
	 * Without a created issue beside a missing one, there is nothing to warn about.
	 *
	 * @dataProvider provideUniformResults
	 */
	public function testUniformResultsDoNotWarnAgainstSendingAgain( Status $status, int $created ) {
		$this->overrideConfigValue( 'MarkMajorChangesLanguages', [ 'ar', 'ru' ] );

		$html = $this->renderSuccessPageForAnswers( 'en', [
			$this->newJiraResponse( $status, '{"key":"KZ-42"}' ),
			$this->newJiraResponse( $status, '{"key":"KZ-43"}' ),
		] );

		$this->assertSame( $created, preg_match_all( '/Jira issue KZ-4[23] was created/', $html ) );
		$this->assertStringNotContainsString( 'Do not send this form again', $html );
	}

	public static function provideFailuresWithoutABody(): array {
		// MediaWiki adds the "0 Error" status after every failed connection
		$noAnswer = [ 'http-bad-status', '0', 'Error' ];
		$failures = [
			'timeout' => [
				'warning', [ [ 'http-timed-out', 'https://jira.example.test/rest/api/2/issue' ], $noAnswer ], '',
				[ 'en' => 'HTTP request timed out.', 'he' => 'זמן ההמתנה של בקשת ה־HTTP פג.' ],
			],
			'refused connection' => [
				'error', [ [ 'http-curl-error', 'Could not connect to server' ], $noAnswer ], '',
				[
					'en' => 'Error fetching URL: Could not connect to server',
					'he' => "שגיאה בשליפת כתובת ה־URL\u{200F}: Could not connect to server",
				],
			],
			'error status with a blank body' => [
				'warning', [ [ 'http-bad-status', '503', '{{SITENAME}} <b>down</b>' ] ], " \r\n",
				[
					'en' => 'There was a problem during the HTTP request: 503 {{SITENAME}} <b>down</b>',
					'he' => "הייתה בעיה בשליחת בקשת ה־HTTP\u{200F}: 503 {{SITENAME}} <b>down</b>",
				],
			],
		];
		$cases = [];
		foreach ( $failures as $name => [ $box, $errors, $body, $expected ] ) {
			foreach ( $expected as $uselang => $text ) {
				$cases["$name, $uselang"] = [ $uselang, $box, $errors, $body, $text ];
			}
		}
		return $cases;
	}

	/**
	 * A request that got no answer has no body to show, so the page gives the
	 * request's own error (kolzchut/kz-mediawiki-main#415).
	 *
	 * @dataProvider provideFailuresWithoutABody
	 */
	public function testFailureWithoutABodyShowsTheRequestError(
		string $uselang, string $box, array $errors, string $body, string $expected
	) {
		$status = Status::newGood();
		foreach ( $errors as $error ) {
			$status->fatal( ...$error );
		}

		$html = $this->renderSuccessPage( $uselang, $status, $body );

		$this->assertStringContainsString( "cdx-message--$box", $html );
		$this->assertStringContainsString( ': <bdi>' . htmlspecialchars( $expected, ENT_QUOTES ) . '</bdi>', $html );
		$this->assertStringNotContainsString( '0 Error', $html );
	}

	/**
	 * A proxy's error page can be a whole HTML document. Its start is enough, and
	 * the cut is made before escaping, so no HTML entity is split.
	 *
	 * @dataProvider provideLanguages
	 */
	public function testLongErrorBodyIsTruncated( string $uselang ) {
		$status = Status::newFatal( 'http-bad-status', 502, 'Bad Gateway' );

		$html = $this->renderSuccessPage( $uselang, $status, str_repeat( '<א>', 5000 ) . 'END' );

		$ellipsis = wfMessage( 'ellipsis' )->inLanguage( $uselang )->text();
		$shown = mb_substr( str_repeat( '<א>', 500 ), 0, 500 - mb_strlen( $ellipsis ) ) . $ellipsis;
		$this->assertStringContainsString( ': <bdi>' . htmlspecialchars( $shown, ENT_QUOTES ) . '</bdi>', $html );
		$this->assertStringNotContainsString( 'END', $html );
	}

	public function testErrorBodyAtTheLimitIsShownWhole() {
		$body = str_repeat( 'א', 499 ) . 'Z';

		$html = $this->renderSuccessPage( 'en', Status::newFatal( 'http-bad-status', 502, 'Bad Gateway' ), $body );

		$this->assertStringContainsString( ": <bdi>$body</bdi>", $html );
	}

	/**
	 * Escaping text that is not valid UTF-8 gives an empty string, so such a body
	 * would leave the error as empty as no body at all.
	 */
	public function testErrorBodyInAnotherEncodingIsNotLost() {
		$html = $this->renderSuccessPage(
			'en', Status::newFatal( 'http-bad-status', 502, 'Bad Gateway' ), "Gateway \xF9\xE2\xE9\xE0\xE4 page"
		);

		$this->assertStringContainsString( ': <bdi>Gateway ', $html );
		$this->assertStringContainsString( ' page', $html );
	}
}
