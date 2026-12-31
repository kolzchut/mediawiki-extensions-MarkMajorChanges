<?php

namespace MediaWiki\Extension\MarkMajorChanges\Tests\Integration;

use ManualLogEntry;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\MarkMajorChanges\MarkMajorChanges;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;

/**
 * list=majorchangeslogevents gives the same data as Special:MajorChangesLog, so
 * it is for the same people, and the module checks that itself
 * (kolzchut/kz-mediawiki-main#396).
 *
 * This is not an ApiTestCase: that class sets the content language to English,
 * and Semantic MediaWiki, where it is loaded, then fails every later test.
 *
 * @covers \MediaWiki\Extension\MarkMajorChanges\ApiQueryMajorChangesLogEvents
 * @group MarkMajorChanges
 * @group Database
 */
class ApiQueryMajorChangesLogEventsTest extends MediaWikiIntegrationTestCase {

	private const REASON = 'MarkMajorChanges API test reason';

	protected function setUp(): void {
		parent::setUp();
		// Kol-Zchut's settings guard this module from these two hooks. Without
		// them, only what the extension does by itself is judged.
		$this->clearHooks( [ 'ApiCheckCanExecute', 'APIAfterExecute' ] );
	}

	private function addMajorChange(): Title {
		$title = $this->getExistingTestPage()->getTitle();
		$entry = new ManualLogEntry( 'tag', 'update' );
		$entry->setPerformer( $this->getTestSysop()->getUserIdentity() );
		$entry->setTarget( $title );
		$entry->setComment( self::REASON );
		$entry->setParameters( [ 'tagsAdded' => [ MarkMajorChanges::getMainTagName() ] ] );
		$entry->insert();
		return $title;
	}

	private function queryLog( Authority $performer, array $params = [] ): ApiMain {
		$context = new RequestContext();
		$context->setRequest( new FauxRequest(
			$params + [ 'action' => 'query', 'list' => 'majorchangeslogevents' ]
		) );
		$context->setAuthority( $performer );
		$main = new ApiMain( $context );
		$main->execute();
		return $main;
	}

	/** The answer as a formatversion=2 client gets it */
	private function queryLogData( Authority $performer, array $params = [] ): array {
		return $this->queryLog( $performer, $params )->getResult()
			->getResultData( null, [ 'Strip' => 'all' ] );
	}

	private function assertRefused( Authority $performer, array $params = [] ): void {
		try {
			$this->queryLog( $performer, $params );
		} catch ( ApiUsageException $e ) {
			$this->assertStatusError( 'apierror-permissiondenied', $e->getStatusValue() );
			return;
		}
		$this->fail( 'The request was answered, not refused.' );
	}

	private function assertSeesTheLog( Authority $performer ): void {
		$rows = $this->queryLog( $performer )->getResult()
			->getResultData( [ 'query', 'majorchangeslogevents' ], [ 'Strip' => 'all' ] );
		$this->assertContains( self::REASON, array_column( $rows, 'comment' ) );
	}

	public function testAnonymousCallerIsRefused() {
		$this->assertRefused( $this->getServiceContainer()->getUserFactory()->newAnonymous() );
	}

	public function testUserInNoGroupIsRefused() {
		$this->assertRefused( $this->getTestUser()->getUser() );
	}

	public static function provideAllowedGroups(): array {
		return [
			'editor' => [ 'editor' ],
			'staff' => [ 'staff' ],
		];
	}

	/**
	 * @dataProvider provideAllowedGroups
	 */
	public function testAllowedGroupSeesTheLog( string $group ) {
		$this->addMajorChange();
		$this->assertSeesTheLog( $this->getTestUser( [ $group ] )->getUser() );
	}

	/**
	 * A bot password session keeps only the rights its grants name, so without
	 * a grant for the right an editor's bot would be refused.
	 */
	public function testEditorsBotPasswordSeesTheLog() {
		$this->addMajorChange();
		$services = $this->getServiceContainer();
		$editor = $this->getTestUser( [ 'editor' ] )->getUser();
		$this->assertSeesTheLog( new SimpleAuthority( $editor, array_intersect(
			$services->getPermissionManager()->getUserPermissions( $editor ),
			$services->getGrantsInfo()->getGrantRights( 'basic' )
		) ) );
	}

	public function testBasicGrantDoesNotLetAPlainUserIn() {
		$services = $this->getServiceContainer();
		$user = $this->getTestUser()->getUser();
		$this->assertRefused( new SimpleAuthority( $user, array_intersect(
			$services->getPermissionManager()->getUserPermissions( $user ),
			$services->getGrantsInfo()->getGrantRights( 'basic' )
		) ) );
	}

	public function testAnswerIsNotPubliclyCacheable() {
		$main = $this->queryLog( $this->getTestUser( [ 'editor' ] )->getUser() );
		$this->assertSame( 'private', $main->getCacheMode() );
	}

	public static function provideListOrders(): array {
		return [
			'this module last' => [ 'allpages|majorchangeslogevents' ],
			'this module first' => [ 'majorchangeslogevents|allpages' ],
		];
	}

	/**
	 * The result is shared by the whole query, so writing this module's rows must
	 * leave the others' alone (kolzchut/kz-mediawiki-main#459).
	 *
	 * @dataProvider provideListOrders
	 */
	public function testCombinedQueryKeepsEveryModulesResults( string $list ) {
		$this->addMajorChange();
		$page = $this->getExistingTestPage();
		$data = $this->queryLogData( $this->getTestUser( [ 'editor' ] )->getUser(), [
			'list' => $list,
			'aplimit' => 'max',
			'meta' => 'siteinfo',
			'prop' => 'info',
			'titles' => $page->getTitle()->getPrefixedText(),
		] );

		$this->assertContains( $page->getId(), array_column( $data['query']['allpages'], 'pageid' ) );
		$this->assertArrayHasKey( 'general', $data['query'] );
		$this->assertSame( [ $page->getId() ], array_column( $data['query']['pages'], 'pageid' ) );
		$this->assertContains(
			self::REASON, array_column( $data['query']['majorchangeslogevents'], 'comment' )
		);
	}

	public function testGeneratorsPagesAreKept() {
		$this->addMajorChange();
		$data = $this->queryLogData( $this->getTestUser( [ 'editor' ] )->getUser(), [
			'generator' => 'allpages',
			'gaplimit' => 1,
			'prop' => 'info',
		] );

		$this->assertCount( 1, $data['query']['pages'] );
		$this->assertCount( 1, $data['query']['majorchangeslogevents'] );
	}

	public function testContinuationReachesEveryRowOfEveryModule() {
		$this->addMajorChange();
		$this->addMajorChange();
		$this->addMajorChange();
		$this->getExistingTestPage( 'MarkMajorChanges API test, second page' );
		$editor = $this->getTestUser( [ 'editor' ] )->getUser();
		$params = [ 'list' => 'allpages|majorchangeslogevents' ];
		$all = $this->queryLogData( $editor, $params )['query'];

		$pageIds = $logIds = $continue = [];
		$requests = 0;
		do {
			$data = $this->queryLogData(
				$editor, $continue + $params + [ 'aplimit' => 1, 'lelimit' => 1 ]
			);
			array_push( $pageIds, ...array_column( $data['query']['allpages'] ?? [], 'pageid' ) );
			array_push( $logIds,
				...array_column( $data['query']['majorchangeslogevents'] ?? [], 'logid' ) );
			$continue = $data['continue'] ?? [];
		} while ( $continue && ++$requests < 20 );

		$this->assertSame( [], $continue, 'Continuation ended' );
		$this->assertCount( 3, $logIds );
		$this->assertSame( array_column( $all['majorchangeslogevents'], 'logid' ), $logIds );
		$this->assertSame( array_column( $all['allpages'], 'pageid' ), $pageIds );
	}

	public function testPlainQueryRow() {
		$title = $this->addMajorChange();
		$data = $this->queryLogData( $this->getTestUser( [ 'editor' ] )->getUser() );

		$this->assertSame( [ 'majorchangeslogevents' ], array_keys( $data['query'] ) );
		$this->assertCount( 1, $data['query']['majorchangeslogevents'] );
		$row = $data['query']['majorchangeslogevents'][0];
		$this->assertSame(
			[ 'logid', 'ns', 'title', 'pageid', 'logpage', 'params', 'user', 'timestamp', 'comment', 'url' ],
			array_keys( $row )
		);
		$this->assertSame( $title->getPrefixedText(), $row['title'] );
		$this->assertSame( $title->getFullURL(), $row['url'] );
	}

	public function testPlainQueryWithoutUrl() {
		$this->addMajorChange();
		$data = $this->queryLogData(
			$this->getTestUser( [ 'editor' ] )->getUser(), [ 'leprop' => 'ids|type' ]
		);
		$this->assertSame(
			[ 'logid', 'pageid', 'logpage' ],
			array_keys( $data['query']['majorchangeslogevents'][0] )
		);
	}

	/**
	 * @dataProvider provideListOrders
	 */
	public function testCombinedQueryIsRefusedToAPlainUser( string $list ) {
		$this->addMajorChange();
		$this->assertRefused( $this->getTestUser()->getUser(), [ 'list' => $list ] );
	}
}
