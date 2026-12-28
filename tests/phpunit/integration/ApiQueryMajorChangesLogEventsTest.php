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

	private function addMajorChange(): void {
		$entry = new ManualLogEntry( 'tag', 'update' );
		$entry->setPerformer( $this->getTestSysop()->getUserIdentity() );
		$entry->setTarget( $this->getExistingTestPage()->getTitle() );
		$entry->setComment( self::REASON );
		$entry->setParameters( [ 'tagsAdded' => [ MarkMajorChanges::getMainTagName() ] ] );
		$entry->insert();
	}

	private function queryLog( Authority $performer ): ApiMain {
		$context = new RequestContext();
		$context->setRequest( new FauxRequest( [ 'action' => 'query', 'list' => 'majorchangeslogevents' ] ) );
		$context->setAuthority( $performer );
		$main = new ApiMain( $context );
		$main->execute();
		return $main;
	}

	private function assertRefused( Authority $performer ): void {
		try {
			$this->queryLog( $performer );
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
}
