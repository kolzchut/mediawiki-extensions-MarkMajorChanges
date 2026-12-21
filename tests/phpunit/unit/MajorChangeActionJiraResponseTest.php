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
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Request\WebRequest;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Status\Status;
use MediaWikiUnitTestCase;
use MWHttpRequest;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\TestingAccessWrapper;

/**
 * How the action reads Jira's answers (kolzchut/kz-mediawiki-main#407): the
 * parent-issue lookup in onSubmit(), and the key of a newly created issue. A
 * success status does not prove the body is Jira's JSON — a proxy's error page,
 * an HTML login page or an empty redirect has one too — so neither may warn or
 * fatal on such a body. HttpRequestFactory is always a mock, so no test here
 * reaches a real Jira.
 *
 * @covers \MediaWiki\Extension\MarkMajorChanges\MajorChangeAction
 * @group MarkMajorChanges
 */
class MajorChangeActionJiraResponseTest extends MediaWikiUnitTestCase {

	private const JIRA_URL = 'https://jira.example.test';

	/** Bodies that come with a success status but are not Jira's JSON */
	private const NOT_JIRA_JSON = [
		'empty body' => [ '' ],
		'HTML error page' => [ '<html><body><h1>502 Bad Gateway</h1></body></html>' ],
		'HTML login page' => [ '<!DOCTYPE html><html><form action="/login.jsp"></form></html>' ],
		'truncated JSON' => [ '{"key":"KZ-1","fields":{' ],
		'JSON null' => [ 'null' ],
		'JSON string' => [ '"KZ-1"' ],
		'JSON array' => [ '[]' ],
	];

	/**
	 * @param MWHttpRequest|null $jiraResponse What every Jira request returns
	 * @return MajorChangeAction
	 */
	private function newAction( ?MWHttpRequest $jiraResponse = null ): MajorChangeAction {
		$requestData = [ 'wpreason' => [ 'Some reason' ], 'wpreason-other' => '' ];
		$request = $this->createMock( WebRequest::class );
		$request->method( 'getArray' )->willReturnCallback(
			static fn ( $name ) => $requestData[$name] ?? null
		);
		$request->method( 'getText' )->willReturnCallback(
			static fn ( $name, $default = '' ) => $requestData[$name] ?? $default
		);

		$context = $this->createMock( IContextSource::class );
		$context->method( 'getRequest' )->willReturn( $request );
		$context->method( 'msg' )->willReturnCallback( function ( $key ) {
			$message = $this->createMock( Message::class );
			foreach ( [ 'text', 'escaped', 'parse', 'plain' ] as $format ) {
				$message->method( $format )->willReturn( $key );
			}
			return $message;
		} );
		$language = $this->createMock( Language::class );
		$language->method( 'truncateForVisual' )->willReturnArgument( 0 );
		$context->method( 'getLanguage' )->willReturn( $language );

		$factory = $this->createMock( HttpRequestFactory::class );
		if ( $jiraResponse ) {
			$factory->method( 'create' )->willReturn( $jiraResponse );
		} else {
			$factory->expects( $this->never() )->method( 'create' );
		}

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
			$factory,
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

	public static function provideNotJiraJson(): array {
		return self::NOT_JIRA_JSON;
	}

	public static function provideParentIssueLookup(): array {
		return [
			'open issue' => [ 200, '{"key":"KZ-1","fields":{"resolution":null}}', null ],
			'open issue whose fields carry no resolution' => [ 200, '{"key":"KZ-1","fields":{}}', null ],
			'resolved issue' => [
				200,
				'{"key":"KZ-1","fields":{"resolution":{"name":"Done"}}}',
				'markmajorchanges-jira-parent-issue-is-closed'
			],
			'no such issue' => [
				404,
				'{"errorMessages":["Issue does not exist"]}',
				'markmajorchanges-jira-parent-issue-doesnt-exist'
			],
		];
	}

	/**
	 * The path that remains once jiraIssueExists() and jiraIssueOpen() take only
	 * the executed request, as onSubmit() passes it.
	 *
	 * @dataProvider provideParentIssueLookup
	 */
	public function testParentIssueLookup( int $status, string $body, ?string $expectedError ) {
		$action = $this->newAction( $this->newJiraResponse( $status, $body ) );

		$result = $action->onSubmit( [ 'jira_issue_id' => 'KZ-1' ] );

		if ( $expectedError === null ) {
			$this->assertTrue( $result );
		} else {
			$this->assertStatusError( $expectedError, $result );
		}
	}

	/**
	 * @dataProvider provideNotJiraJson
	 */
	public function testParentIssueWithUnreadableSuccessBodyIsRefused( string $body ) {
		$action = $this->newAction( $this->newJiraResponse( 200, $body ) );

		// A PHP warning fails the test, so this also proves no warning is raised
		$result = $action->onSubmit( [ 'jira_issue_id' => 'KZ-1' ] );

		$this->assertInstanceOf( Status::class, $result );
		$this->assertStatusError( 'markmajorchanges-jira-parent-issue-doesnt-exist', $result );
	}

	public function testUnreadableRedirectIsNotTakenForAnOpenIssue() {
		$action = TestingAccessWrapper::newFromObject( $this->newAction() );
		$redirect = $this->newJiraResponse( 302, '' );

		$this->assertFalse( $action->jiraIssueExists( $redirect ) );
		$this->assertFalse( $action->jiraIssueOpen( $redirect ) );
	}

	public function testCreatedIssueKeyIsRead() {
		$action = TestingAccessWrapper::newFromObject( $this->newAction() );

		$this->assertSame(
			[ 'status' => 'success', 'key' => 'KZ-42' ],
			$action->handleJiraResponse(
				Status::newGood(),
				$this->newJiraResponse( 201, '{"id":"10042","key":"KZ-42","self":"x"}' )
			)
		);
	}

	public static function provideCreateBodiesWithoutAKey(): array {
		return self::NOT_JIRA_JSON + [
			'JSON object without a key' => [ '{"id":"10042"}' ],
			'JSON object with a non-string key' => [ '{"key":{"id":1}}' ],
		];
	}

	/**
	 * Jira may have created the issue and only its answer was lost, so the
	 * outcome is unknown rather than an error (kolzchut/kz-mediawiki-main#410)
	 *
	 * @dataProvider provideCreateBodiesWithoutAKey
	 */
	public function testCreatedIssueWithUnreadableSuccessBodyIsUnknown( string $body ) {
		$action = TestingAccessWrapper::newFromObject( $this->newAction() );

		$this->assertSame(
			[ 'status' => 'unknown', 'message' => 'markmajorchanges-jira-unreadable-response' ],
			$action->handleJiraResponse( Status::newGood(), $this->newJiraResponse( 201, $body ) )
		);
	}

	public function testFailedCreationStillReportsJirasBody() {
		$action = TestingAccessWrapper::newFromObject( $this->newAction() );
		$body = '{"errorMessages":[],"errors":{"summary":"required"}}';

		$this->assertSame(
			[ 'status' => 'error', 'message' => $body ],
			$action->handleJiraResponse( Status::newFatal( 'http-bad-status' ), $this->newJiraResponse( 400, $body ) )
		);
	}
}
