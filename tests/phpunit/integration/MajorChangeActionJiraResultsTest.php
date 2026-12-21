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
		$jiraResponse = $this->createMock( MWHttpRequest::class );
		$jiraResponse->method( 'execute' )->willReturn( $jiraStatus );
		$jiraResponse->method( 'getContent' )->willReturn( $jiraBody );
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturn( $jiraResponse );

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
		$this->assertStringContainsString( "'ar'", $html );
	}

	/**
	 * A failed request reports Jira's own body, which is untrusted upstream text.
	 *
	 * @dataProvider provideLanguages
	 */
	public function testJirasErrorBodyIsShownLiterally( string $uselang, string $failureClaim ) {
		$html = $this->renderSuccessPage(
			$uselang, Status::newFatal( 'http-bad-status', 502, 'Bad Gateway' ), self::MARKUP_BODY
		);

		$this->assertStringContainsString( 'cdx-message--error', $html );
		$this->assertStringContainsString( $failureClaim, $html );
		$this->assertStringContainsString( htmlspecialchars( self::MARKUP_BODY, ENT_QUOTES ), $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringNotContainsString( 'evil.example.test"', $html );
		$this->assertStringNotContainsString( 'title="Main Page', $html );
	}

	public static function provideFailuresWithoutABody(): array {
		// MediaWiki adds the "0 Error" status after every failed connection
		$noAnswer = [ 'http-bad-status', '0', 'Error' ];
		$failures = [
			'timeout' => [
				[ [ 'http-timed-out', 'https://jira.example.test/rest/api/2/issue' ], $noAnswer ], '',
				[ 'en' => 'HTTP request timed out.', 'he' => 'זמן ההמתנה של בקשת ה־HTTP פג.' ],
			],
			'refused connection' => [
				[ [ 'http-curl-error', 'Could not connect to server' ], $noAnswer ], '',
				[
					'en' => 'Error fetching URL: Could not connect to server',
					'he' => "שגיאה בשליפת כתובת ה־URL\u{200F}: Could not connect to server",
				],
			],
			'error status with a blank body' => [
				[ [ 'http-bad-status', '503', '{{SITENAME}} <b>down</b>' ] ], " \r\n",
				[
					'en' => 'There was a problem during the HTTP request: 503 {{SITENAME}} <b>down</b>',
					'he' => "הייתה בעיה בשליחת בקשת ה־HTTP\u{200F}: 503 {{SITENAME}} <b>down</b>",
				],
			],
		];
		$cases = [];
		foreach ( $failures as $name => [ $errors, $body, $expected ] ) {
			foreach ( $expected as $uselang => $text ) {
				$cases["$name, $uselang"] = [ $uselang, $errors, $body, $text ];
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
		string $uselang, array $errors, string $body, string $expected
	) {
		$status = Status::newGood();
		foreach ( $errors as $error ) {
			$status->fatal( ...$error );
		}

		$html = $this->renderSuccessPage( $uselang, $status, $body );

		$this->assertStringContainsString( 'cdx-message--error', $html );
		$this->assertStringContainsString( ': ' . htmlspecialchars( $expected, ENT_QUOTES ), $html );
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
		$this->assertStringContainsString( ': ' . htmlspecialchars( $shown, ENT_QUOTES ), $html );
		$this->assertStringNotContainsString( 'END', $html );
	}

	public function testErrorBodyAtTheLimitIsShownWhole() {
		$body = str_repeat( 'א', 499 ) . 'Z';

		$html = $this->renderSuccessPage( 'en', Status::newFatal( 'http-bad-status', 502, 'Bad Gateway' ), $body );

		$this->assertStringContainsString( ": $body", $html );
	}

	/**
	 * Escaping text that is not valid UTF-8 gives an empty string, so such a body
	 * would leave the error as empty as no body at all.
	 */
	public function testErrorBodyInAnotherEncodingIsNotLost() {
		$html = $this->renderSuccessPage(
			'en', Status::newFatal( 'http-bad-status', 502, 'Bad Gateway' ), "Gateway \xF9\xE2\xE9\xE0\xE4 page"
		);

		$this->assertStringContainsString( ': Gateway ', $html );
		$this->assertStringContainsString( ' page', $html );
	}
}
