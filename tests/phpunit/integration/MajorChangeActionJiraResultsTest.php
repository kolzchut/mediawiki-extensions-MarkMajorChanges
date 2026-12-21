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
}
