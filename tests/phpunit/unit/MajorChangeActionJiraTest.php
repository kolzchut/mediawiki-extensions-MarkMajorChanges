<?php

namespace MediaWiki\Extension\MarkMajorChanges\Tests\Unit;

use Article;
use MediaWiki\Config\HashConfig;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\MarkMajorChanges\MajorChangeAction;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Language\Language;
use MediaWiki\Languages\LanguageNameUtils;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Request\WebRequest;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Status\Status;
use MediaWiki\User\User;
use MediaWikiUnitTestCase;
use MWHttpRequest;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\TestingAccessWrapper;

/**
 * The outbound Jira calls that take user-controlled input: the parent issue key,
 * which goes into the request path, and the user's email, which goes into the
 * query string of the reporter lookup. HttpRequestFactory is always a mock, so
 * no test here reaches a real Jira.
 *
 * @covers \MediaWiki\Extension\MarkMajorChanges\MajorChangeAction
 * @group MarkMajorChanges
 */
class MajorChangeActionJiraTest extends MediaWikiUnitTestCase {

	private const JIRA_URL = 'https://jira.example.test';

	/**
	 * @param HttpRequestFactory $httpRequestFactory
	 * @param User|null $user
	 * @param array $requestData
	 * @return MajorChangeAction
	 */
	private function newAction(
		HttpRequestFactory $httpRequestFactory,
		?User $user = null,
		array $requestData = []
	): MajorChangeAction {
		$context = $this->createMock( IContextSource::class );
		// A WebRequest mock: the real getText() normalises through the service
		// container, which a unit test may not reach.
		$request = $this->createMock( WebRequest::class );
		$request->method( 'getArray' )->willReturnCallback(
			static fn ( $name ) => $requestData[$name] ?? null
		);
		$request->method( 'getText' )->willReturnCallback(
			static fn ( $name, $default = '' ) => $requestData[$name] ?? $default
		);
		$context->method( 'getRequest' )->willReturn( $request );
		$context->method( 'getUser' )->willReturn( $user ?? $this->createMock( User::class ) );

		$config = new HashConfig( [
			'MarkMajorChangesJiraConf' => [
				'url' => self::JIRA_URL,
				'username' => 'test-user',
				'password' => 'test-password',
				'project' => 'TEST',
				'shortlinkFormat' => null,
			],
		] );

		return new MajorChangeAction(
			$this->createMock( Article::class ),
			$context,
			$config,
			$this->createMock( Language::class ),
			$this->createMock( LanguageNameUtils::class ),
			$this->createMock( PermissionManager::class ),
			$httpRequestFactory,
			$this->createMock( IConnectionProvider::class ),
			$this->createMock( RevisionLookup::class )
		);
	}

	/**
	 * @param int $status HTTP status the mocked Jira answers with
	 * @param string $content Response body
	 * @return MWHttpRequest
	 */
	private function newJiraResponse( int $status, string $content ): MWHttpRequest {
		$request = $this->createMock( MWHttpRequest::class );
		$request->method( 'execute' )->willReturn( Status::newGood() );
		$request->method( 'getStatus' )->willReturn( $status );
		$request->method( 'getContent' )->willReturn( $content );
		return $request;
	}

	/**
	 * @param string $key
	 * @return array Form data and request data for onSubmit()
	 */
	private function submission( string $key ): array {
		return [
			[ 'jira_issue_id' => $key ],
			[ 'wpreason' => [ 'Some reason' ], 'wpreason-other' => '' ],
		];
	}

	public static function provideValidKeys(): array {
		return [
			'simple' => [ 'KZ-123', 'KZ-123' ],
			'digits and underscore in project key' => [ 'A_B2-7', 'A_B2-7' ],
			'surrounding whitespace is trimmed' => [ "  KZ-5\t", 'KZ-5' ],
			'lowercase is normalised to Jira\'s uppercase' => [ 'kz-42', 'KZ-42' ],
		];
	}

	/**
	 * @dataProvider provideValidKeys
	 */
	public function testValidKeyIsLookedUpAtItsOwnIssuePath( string $input, string $expectedKey ) {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->once() )
			->method( 'create' )
			->with( self::JIRA_URL . '/rest/api/2/issue/' . $expectedKey )
			->willReturn( $this->newJiraResponse( 200, '{"fields":{"resolution":null}}' ) );

		[ $data, $requestData ] = $this->submission( $input );
		$action = $this->newAction( $factory, null, $requestData );

		$this->assertTrue( $action->onSubmit( $data ) );
		$this->assertSame( $expectedKey, TestingAccessWrapper::newFromObject( $action )->parentIssueKey );
	}

	public static function provideInvalidKeys(): array {
		return [
			'path traversal' => [ '../../myself' ],
			'extra path segment' => [ 'KZ-1/transitions' ],
			'query string' => [ 'KZ-1?expand=names' ],
			'fragment' => [ 'KZ-1#x' ],
			'encoded slash' => [ 'KZ-1%2F..' ],
			'no number' => [ 'KZ-' ],
			'no project key' => [ '-123' ],
			'numeric issue id' => [ '10001' ],
			'project key starts with a digit' => [ '1KZ-1' ],
			'embedded newline' => [ "KZ-1\nKZ-2" ],
			'non-ASCII' => [ 'קז-1' ],
		];
	}

	/**
	 * @dataProvider provideInvalidKeys
	 */
	public function testInvalidKeyIsRefusedWithoutAnyRequest( string $key ) {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->never() )->method( 'create' );

		[ $data, $requestData ] = $this->submission( $key );
		$action = $this->newAction( $factory, null, $requestData );

		$result = $action->onSubmit( $data );
		$this->assertInstanceOf( Status::class, $result );
		$this->assertStatusError( 'markmajorchanges-jira-parent-issue-doesnt-exist', $result );
		$this->assertNull( TestingAccessWrapper::newFromObject( $action )->parentIssueKey );
	}

	public function testIssueRequestRefusesInvalidKeyEvenIfCalledDirectly() {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->never() )->method( 'create' );

		$action = TestingAccessWrapper::newFromObject( $this->newAction( $factory ) );

		$this->expectException( \InvalidArgumentException::class );
		$action->performJiraIssueRequest( 'KZ-1/../../myself' );
	}

	public function testEmptyKeyMakesNoRequest() {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->never() )->method( 'create' );

		[ $data, $requestData ] = $this->submission( '' );
		$action = $this->newAction( $factory, null, $requestData );

		$this->assertTrue( $action->onSubmit( $data ) );
		$this->assertNull( TestingAccessWrapper::newFromObject( $action )->parentIssueKey );
	}

	/**
	 * @param bool $confirmed
	 * @param string $email
	 * @return User
	 */
	private function newUser( bool $confirmed, string $email ): User {
		$user = $this->createMock( User::class );
		$user->method( 'isEmailConfirmed' )->willReturn( $confirmed );
		$user->method( 'getEmail' )->willReturn( $email );
		return $user;
	}

	public function testConfirmedEmailIsEncodedInReporterLookup() {
		$email = 'first+tag@example.test&query=other@example.test';
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->once() )
			->method( 'create' )
			->with( self::JIRA_URL . '/rest/api/2/user/search?query=' .
				'first%2Btag%40example.test%26query%3Dother%40example.test' )
			->willReturn( $this->newJiraResponse( 200, '[{"accountId":"abc123"}]' ) );

		$action = TestingAccessWrapper::newFromObject(
			$this->newAction( $factory, $this->newUser( true, $email ) )
		);

		$this->assertSame( 'abc123', $action->lookupCurrentUserJiraAccountId() );
	}

	public function testUnconfirmedEmailSetsNoReporter() {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->never() )->method( 'create' );

		$action = TestingAccessWrapper::newFromObject(
			$this->newAction( $factory, $this->newUser( false, 'someone.else@example.test' ) )
		);

		$this->assertNull( $action->lookupCurrentUserJiraAccountId() );
	}

	public function testNoMatchingJiraAccountSetsNoReporter() {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturn( $this->newJiraResponse( 200, '[]' ) );

		$action = TestingAccessWrapper::newFromObject(
			$this->newAction( $factory, $this->newUser( true, 'nobody@example.test' ) )
		);

		$this->assertNull( $action->lookupCurrentUserJiraAccountId() );
	}
}
