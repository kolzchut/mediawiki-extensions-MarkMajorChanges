<?php

namespace MediaWiki\Extension\MarkMajorChanges\Tests\Unit;

use Article;
use MediaWiki\Config\HashConfig;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\MarkMajorChanges\MajorChangeAction;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Language\Language;
use MediaWiki\Languages\LanguageNameUtils;
use MediaWiki\Message\Message;
use MediaWiki\Output\OutputPage;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Request\WebRequest;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiUnitTestCase;
use MWHttpRequest;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\TestingAccessWrapper;
use WikiPage;

/**
 * Whether Jira counts as configured, and what each caller of the Jira request
 * builder does when it is not (kolzchut/kz-mediawiki-main#400). The site sets
 * every unset credential to '' rather than leaving it null, so an empty string
 * must read as "not configured", and no caller may then fatal on the null
 * request. HttpRequestFactory is always a mock, so no test reaches a real Jira.
 *
 * @covers \MediaWiki\Extension\MarkMajorChanges\MajorChangeAction
 * @group MarkMajorChanges
 */
class MajorChangeActionJiraConfigTest extends MediaWikiUnitTestCase {

	private const JIRA_URL = 'https://jira.example.test';

	private const CONFIGURED = [
		'url' => self::JIRA_URL,
		'username' => 'test-user',
		'password' => 'test-password',
		'project' => 'TEST',
		'shortlinkFormat' => null,
	];

	/** What main's CommonSettings.php gives an environment with no Jira env vars */
	private const UNCONFIGURED_SITE = [
		'url' => '',
		'username' => '',
		'password' => '',
		'project' => '',
		'shortlinkFormat' => 'https://wiki.example.test/page/$lang/$articleId',
	];

	/** @var string[] HTML passed to OutputPage::addHTML() */
	private array $html = [];

	/**
	 * @param array $jiraConf
	 * @param HttpRequestFactory $httpRequestFactory
	 * @param User|null $user
	 * @param array $requestData
	 * @param string[] $mockMethods Methods of the action to stub out
	 * @return MajorChangeAction
	 */
	private function newAction(
		array $jiraConf,
		HttpRequestFactory $httpRequestFactory,
		?User $user = null,
		array $requestData = [],
		array $mockMethods = []
	): MajorChangeAction {
		$user ??= $this->createMock( User::class );

		$request = $this->createMock( WebRequest::class );
		$request->method( 'getArray' )->willReturnCallback(
			static fn ( $name ) => $requestData[$name] ?? null
		);
		$request->method( 'getText' )->willReturnCallback(
			static fn ( $name, $default = '' ) => $requestData[$name] ?? $default
		);

		$output = $this->createMock( OutputPage::class );
		$output->method( 'getUser' )->willReturn( $user );
		$output->method( 'addHTML' )->willReturnCallback( function ( $html ) {
			$this->html[] = $html;
		} );

		$context = $this->createMock( IContextSource::class );
		$context->method( 'getRequest' )->willReturn( $request );
		$context->method( 'getUser' )->willReturn( $user );
		$context->method( 'getOutput' )->willReturn( $output );
		$context->method( 'msg' )->willReturnCallback( function ( $key ) {
			$message = $this->createMock( Message::class );
			foreach ( [ 'text', 'escaped', 'parse', 'plain' ] as $format ) {
				$message->method( $format )->willReturn( $key );
			}
			$message->method( 'params' )->willReturnSelf();
			return $message;
		} );

		$title = $this->createMock( Title::class );
		$title->method( 'getNamespace' )->willReturn( NS_MAIN );
		$title->method( 'getFullText' )->willReturn( 'Some page' );
		$title->method( 'getArticleID' )->willReturn( 42 );
		$language = $this->createMock( Language::class );
		$language->method( 'getHtmlCode' )->willReturn( 'he' );
		$context->method( 'getLanguage' )->willReturn( $language );
		$wikiPage = $this->createMock( WikiPage::class );
		$wikiPage->method( 'getTitle' )->willReturn( $title );
		$article = $this->createMock( Article::class );
		$article->method( 'getTitle' )->willReturn( $title );
		$article->method( 'getPage' )->willReturn( $wikiPage );
		$context->method( 'getTitle' )->willReturn( $title );

		$contentLanguage = $this->createMock( Language::class );
		$contentLanguage->method( 'getCode' )->willReturn( 'he' );

		$config = new HashConfig( [
			'MarkMajorChangesJiraConf' => $jiraConf,
			'MarkMajorChangesLanguages' => [ 'ar', 'ru' ],
			// The main namespace is exempt, so issue creation needs no langlinks query
			'MarkMajorChangesLangLinksExemptNamespaces' => [ NS_MAIN ],
		] );

		$args = [
			$article,
			$context,
			$config,
			$contentLanguage,
			$this->createMock( LanguageNameUtils::class ),
			$this->createMock( PermissionManager::class ),
			$httpRequestFactory,
			$this->createMock( IConnectionProvider::class ),
			$this->createMock( RevisionLookup::class ),
		];
		if ( !$mockMethods ) {
			return new MajorChangeAction( ...$args );
		}
		return $this->getMockBuilder( MajorChangeAction::class )
			->setConstructorArgs( $args )
			->onlyMethods( $mockMethods )
			->getMock();
	}

	/**
	 * @return HttpRequestFactory A factory that fails the test if asked for a request
	 */
	private function newFactoryNeverCalled(): HttpRequestFactory {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->never() )->method( 'create' );
		return $factory;
	}

	/**
	 * @return User A user with a confirmed email address, so a reporter lookup is attempted
	 */
	private function newUserWithEmail(): User {
		$user = $this->createMock( User::class );
		$user->method( 'isEmailConfirmed' )->willReturn( true );
		$user->method( 'getEmail' )->willReturn( 'editor@example.test' );
		return $user;
	}

	public static function provideUnconfigured(): array {
		return [
			'every value an empty string, as the site sets it' => [ self::UNCONFIGURED_SITE ],
			'empty password only' => [ [ 'password' => '' ] + self::CONFIGURED ],
			'empty username only' => [ [ 'username' => '' ] + self::CONFIGURED ],
			'empty URL only' => [ [ 'url' => '' ] + self::CONFIGURED ],
			'whitespace-only password' => [ [ 'password' => ' ' ] + self::CONFIGURED ],
			'extension.json defaults (all null)' => [ [
				'url' => null, 'username' => null, 'password' => null,
				'project' => null, 'shortlinkFormat' => null,
			] ],
			'keys missing' => [ [] ],
		];
	}

	/**
	 * @dataProvider provideUnconfigured
	 */
	public function testUnconfiguredJiraGivesNoRequest( array $jiraConf ) {
		$action = TestingAccessWrapper::newFromObject(
			$this->newAction( $jiraConf, $this->newFactoryNeverCalled() )
		);

		$this->assertNull( $action->getJiraApiRequest( 'issue/KZ-1' ) );
	}

	public function testConfiguredJiraGivesARequestToTheConfiguredHost() {
		$request = $this->createMock( MWHttpRequest::class );
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->once() )
			->method( 'create' )
			->with( self::JIRA_URL . '/rest/api/2/issue/KZ-1' )
			->willReturn( $request );

		$action = TestingAccessWrapper::newFromObject( $this->newAction( self::CONFIGURED, $factory ) );

		$this->assertSame( $request, $action->getJiraApiRequest( 'issue/KZ-1' ) );
	}

	public function testParentIssueIsRefusedWithAMessageWhenJiraIsUnconfigured() {
		$action = $this->newAction(
			self::UNCONFIGURED_SITE,
			$this->newFactoryNeverCalled(),
			null,
			[ 'wpreason' => [ 'Some reason' ], 'wpreason-other' => '' ]
		);

		$result = $action->onSubmit( [ 'jira_issue_id' => 'KZ-1' ] );

		$this->assertStatusError( 'markmajorchanges-jira-not-configured', $result );
	}

	public function testReporterLookupIsSkippedWhenJiraIsUnconfigured() {
		$action = TestingAccessWrapper::newFromObject(
			$this->newAction( self::UNCONFIGURED_SITE, $this->newFactoryNeverCalled(), $this->newUserWithEmail() )
		);

		$this->assertNull( $action->lookupCurrentUserJiraAccountId() );
	}

	public static function provideParentIssue(): array {
		return [
			'subtask under a parent issue' => [ 'KZ-1' ],
			'standalone issues per language' => [ null ],
		];
	}

	/**
	 * @dataProvider provideParentIssue
	 */
	public function testIssueCreationIsSkippedWhenJiraIsUnconfigured( ?string $parentIssueId ) {
		$action = TestingAccessWrapper::newFromObject(
			$this->newAction( self::UNCONFIGURED_SITE, $this->newFactoryNeverCalled(), $this->newUserWithEmail() )
		);

		$this->assertNull( $action->createJiraIssues( $parentIssueId ) );
	}

	public function testSingleIssueCreationReportsAnErrorWhenJiraIsUnconfigured() {
		$action = TestingAccessWrapper::newFromObject(
			$this->newAction( self::UNCONFIGURED_SITE, $this->newFactoryNeverCalled(), $this->newUserWithEmail() )
		);

		$this->assertSame(
			[ 'status' => 'error', 'message' => 'markmajorchanges-jira-not-configured' ],
			$action->createJiraIssue( 'KZ-1', 'he' )
		);
	}

	public static function provideNoShortlinkFormat(): array {
		return [
			'key missing' => [ array_diff_key( self::CONFIGURED, [ 'shortlinkFormat' => true ] ) ],
			'null, as extension.json defaults it' => [ self::CONFIGURED ],
			'empty string' => [ [ 'shortlinkFormat' => '' ] + self::CONFIGURED ],
		];
	}

	/**
	 * shortlinkFormat is optional: without it the issue gets no short URL, and
	 * a missing key raises no warning (kolzchut/kz-mediawiki-main#410)
	 *
	 * @dataProvider provideNoShortlinkFormat
	 */
	public function testNoShortlinkFormatGivesNoShortUrl( array $jiraConf ) {
		$action = TestingAccessWrapper::newFromObject(
			$this->newAction( $jiraConf, $this->newFactoryNeverCalled() )
		);

		// A PHP warning fails the test, so this also proves no warning is raised
		$this->assertNull( $action->getShortUrl() );
	}

	public function testShortlinkFormatGivesTheShortUrl() {
		$action = TestingAccessWrapper::newFromObject( $this->newAction(
			[ 'shortlinkFormat' => 'https://wiki.example.test/page/$lang/$articleId' ] + self::CONFIGURED,
			$this->newFactoryNeverCalled()
		) );

		$this->assertSame( 'https://wiki.example.test/page/he/42', $action->getShortUrl() );
	}

	public function testSuccessPageSaysNoIssueWasCreatedWhenJiraIsUnconfigured() {
		$action = $this->newAction(
			self::UNCONFIGURED_SITE,
			$this->newFactoryNeverCalled(),
			$this->newUserWithEmail(),
			[],
			[ 'saveTags' ]
		);
		$action->expects( $this->once() )->method( 'saveTags' )->willReturn( true );

		$action->onSuccess();

		$this->assertCount( 2, $this->html, 'the tag success box, then one notice about Jira' );
		$this->assertStringContainsString( 'tags-edit-success', $this->html[0] );
		$this->assertStringContainsString( 'markmajorchanges-jira-not-configured', $this->html[1] );
	}
}
