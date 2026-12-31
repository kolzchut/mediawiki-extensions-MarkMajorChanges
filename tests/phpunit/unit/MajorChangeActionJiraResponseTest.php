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
	 * @param Status|null $result What executing the request returns, a success by default
	 * @return MWHttpRequest
	 */
	private function newJiraResponse( int $status, string $content, ?Status $result = null ): MWHttpRequest {
		$request = $this->createMock( MWHttpRequest::class );
		$request->method( 'execute' )->willReturn( $result ?? Status::newGood() );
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
	 * @dataProvider provideParentIssueLookup
	 */
	public function testParentIssueLookup( int $status, string $body, ?string $expectedError ) {
		$jiraStatus = $status < 400 ? Status::newGood() : Status::newFatal( 'http-bad-status', $status, 'Reason' );
		$action = $this->newAction( $this->newJiraResponse( $status, $body, $jiraStatus ) );

		$result = $action->onSubmit( [ 'jira_issue_id' => 'KZ-1' ] );

		if ( $expectedError === null ) {
			$this->assertTrue( $result );
		} else {
			$this->assertStatusError( $expectedError, $result );
		}
	}

	/**
	 * Jira gave no usable answer about the parent issue, so the form is stopped without
	 * a claim that the issue does not exist (kolzchut/kz-mediawiki-main#422)
	 *
	 * @param string $cause
	 * @param MWHttpRequest $response
	 */
	private function assertParentIssueUnchecked( string $cause, MWHttpRequest $response ): void {
		$action = $this->newAction( $response );

		// A PHP warning fails the test, so this also proves no warning is raised
		$result = $action->onSubmit( [ 'jira_issue_id' => 'KZ-1' ] );

		$this->assertInstanceOf( Status::class, $result );
		$this->assertStatusError( 'markmajorchanges-jira-parent-issue-unchecked', $result );
		$messages = $result->getMessages();
		$this->assertCount( 1, $messages );
		$this->assertSame( [ 'KZ-1', $cause ], array_map(
			static fn ( $param ) => $param->getValue(), $messages[0]->getParams()
		) );
		$this->assertNull( TestingAccessWrapper::newFromObject( $action )->parentIssueKey );
	}

	public static function provideUnreadableSuccesses(): array {
		$cases = [ 'empty redirect' => [ 302, '' ] ];
		foreach ( self::NOT_JIRA_JSON as $name => [ $body ] ) {
			$cases[$name] = [ 200, $body ];
		}
		return $cases;
	}

	/**
	 * @dataProvider provideUnreadableSuccesses
	 */
	public function testParentIssueWithUnreadableSuccessBodyIsUnchecked( int $httpStatus, string $body ) {
		$this->assertParentIssueUnchecked(
			'markmajorchanges-jira-unreadable-response', $this->newJiraResponse( $httpStatus, $body )
		);
	}

	public static function provideFailedParentLookups(): array {
		// Unlike when creating an issue, it does not matter whether the request reached
		// Jira. Only a 404 is about the issue itself; see provideParentIssueLookup().
		$cases = array_map(
			static fn ( $case ) => [ $case[0], $case[1] ], self::provideFailedCreations()
		);
		unset( $cases['HTTP 404'] );
		return $cases;
	}

	/**
	 * @dataProvider provideFailedParentLookups
	 */
	public function testParentIssueIsUncheckedAfterAFailedRequest( int $httpStatus, array $errors ) {
		$status = Status::newGood();
		foreach ( $errors as $error ) {
			$status->fatal( ...$error );
		}

		$this->assertParentIssueUnchecked( 'the cause', $this->newJiraResponse( $httpStatus, 'the cause', $status ) );
	}

	/**
	 * A connection that broke off can leave a body, which proves nothing
	 */
	public function testParentIssueIsUncheckedWhenTheRequestFailedWithAReadableBody() {
		$body = '{"key":"KZ-1","fields":{"resolution":null}}';
		$status = Status::newFatal( 'http-curl-error', 'Recv failure: Connection reset by peer' );

		$this->assertParentIssueUnchecked( $body, $this->newJiraResponse( 0, $body, $status ) );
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
			'JSON object with an empty key' => [ '{"key":""}' ],
			'JSON object with markup for a key' => [ '{"key":"<b>KZ-42</b>"}' ],
			'JSON object with a newline after the key' => [ '{"key":"KZ-42\\n"}' ],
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

	public static function provideFailedCreations(): array {
		// MediaWiki adds the "0 Error" status after every request that got no answer
		$noAnswer = [ 'http-bad-status', '0', 'Error' ];
		$curl = static fn ( string $error ) => [ [ 'http-curl-error', $error ], $noAnswer ];
		return [
			// Refused, or never sent: no issue was created
			'HTTP 400' => [ 400, [ [ 'http-bad-status', '400', 'Bad Request' ] ], 'error' ],
			'HTTP 401' => [ 401, [ [ 'http-bad-status', '401', 'Unauthorized' ] ], 'error' ],
			'HTTP 403' => [ 403, [ [ 'http-bad-status', '403', 'Forbidden' ] ], 'error' ],
			'HTTP 404' => [ 404, [ [ 'http-bad-status', '404', 'Not Found' ] ], 'error' ],
			'HTTP 429' => [ 429, [ [ 'http-bad-status', '429', 'Too Many Requests' ] ], 'error' ],
			'refused connection' => [
				0,
				$curl( 'Failed to connect to jira.example.test port 443 after 3 ms: Could not connect to server' ),
				'error'
			],
			'refused connection, older curl' => [ 0, $curl( "Couldn't connect to server" ), 'error' ],
			'DNS failure' => [ 0, $curl( 'Could not resolve host: jira.example.test' ), 'error' ],
			'proxy DNS failure' => [ 0, $curl( 'Could not resolve proxy: proxy.example.test' ), 'error' ],
			// execute() stops at the invalid URL, before the "0 Error" is added
			'invalid URL' => [ 0, [ [ 'http-invalid-url', 'jira/rest/api/2/issue' ] ], 'error' ],
			// No definite answer: Jira may have created the issue
			'HTTP 500' => [ 500, [ [ 'http-bad-status', '500', 'Internal Server Error' ] ], 'unknown' ],
			'HTTP 502' => [ 502, [ [ 'http-bad-status', '502', 'Bad Gateway' ] ], 'unknown' ],
			'HTTP 503' => [ 503, [ [ 'http-bad-status', '503', 'Service Unavailable' ] ], 'unknown' ],
			'HTTP 504' => [ 504, [ [ 'http-bad-status', '504', 'Gateway Timeout' ] ], 'unknown' ],
			'timeout' => [ 0, [ [ 'http-timed-out', self::JIRA_URL ], $noAnswer ], 'unknown' ],
			'empty reply' => [ 0, $curl( 'Empty reply from server' ), 'unknown' ],
			'connection reset' => [ 0, $curl( 'Recv failure: Connection reset by peer' ), 'unknown' ],
			'curl error without a text' => [ 0, $curl( '' ), 'unknown' ],
			'request error without curl' => [ 0, [ [ 'http-request-error' ], $noAnswer ], 'unknown' ],
		];
	}

	/**
	 * Only a refusal, or a request that never reached Jira, proves that no issue was
	 * created. Every other failure leaves that open (kolzchut/kz-mediawiki-main#422).
	 *
	 * @dataProvider provideFailedCreations
	 */
	public function testFailedCreationIsAnErrorOnlyWhenDefinite(
		int $httpStatus, array $errors, string $expected
	) {
		$action = TestingAccessWrapper::newFromObject( $this->newAction() );
		$status = Status::newGood();
		foreach ( $errors as $error ) {
			$status->fatal( ...$error );
		}

		$result = $action->handleJiraResponse( $status, $this->newJiraResponse( $httpStatus, 'the cause' ) );

		$this->assertSame( [ 'status' => $expected, 'message' => 'the cause' ], $result );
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
