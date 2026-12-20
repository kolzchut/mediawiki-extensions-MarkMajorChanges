<?php

namespace MediaWiki\Extension\MarkMajorChanges\Tests\Integration;

use MediaWiki\Extension\MarkMajorChanges\SpecialMajorChangesLog;
use MediaWiki\SpecialPage\SpecialPage;
use PermissionsError;
use SpecialPageTestBase;

/**
 * Special:MajorChangesLog lists who marked which change and why. It is for
 * editors and staff, as Special:Log is, never for anonymous visitors
 * (kolzchut/kz-mediawiki-main#382).
 *
 * The cases run under whatever settings load the extension, so on Kol-Zchut
 * they also check that the site's group setup leaves the grant intact.
 *
 * @covers \MediaWiki\Extension\MarkMajorChanges\SpecialMajorChangesLog::execute
 * @group MarkMajorChanges
 * @group Database
 */
class SpecialMajorChangesLogTest extends SpecialPageTestBase {

	/** @inheritDoc */
	protected function newSpecialPage(): SpecialPage {
		return new SpecialMajorChangesLog(
			$this->getServiceContainer()->getConnectionProvider()
		);
	}

	public function testRightIsNotGrantedToAnonymousOrPlainUsers() {
		$groups = $this->getServiceContainer()->getGroupPermissionsLookup()
			->getGroupsWithPermission( 'majorchanges-log' );
		$this->assertNotContains( '*', $groups, 'Anonymous visitors must not hold majorchanges-log.' );
		$this->assertNotContains( 'user', $groups, 'A plain account must not hold majorchanges-log.' );
		$this->assertContains( 'editor', $groups );
		$this->assertContains( 'staff', $groups );
	}

	public function testAnonymousVisitorIsRefused() {
		$anon = $this->getServiceContainer()->getUserFactory()->newAnonymous();
		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage( '', null, null, $anon );
	}

	public function testUserInNoGroupIsRefused() {
		$user = $this->getTestUser()->getUser();
		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage( '', null, null, $user );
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
		$user = $this->getTestUser( [ $group ] )->getUser();
		[ $html ] = $this->executeSpecialPage( '', null, null, $user );
		// The filter form always renders; the list or its "no results" follows it.
		$this->assertStringContainsString( '<form', $html );
		$this->assertStringContainsString( 'mw-input-mode', $html );
	}
}
