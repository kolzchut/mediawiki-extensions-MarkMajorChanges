<?php

namespace MediaWiki\Extension\MarkMajorChanges\Tests\Integration;

use MediaWiki\Registration\ExtensionRegistry;
use MediaWikiIntegrationTestCase;
use Wikimedia\TestingAccessWrapper;

/**
 * How a site's $wgMarkMajorChangesLanguages meets the default when MediaWiki loads
 * extension.json (kolzchut/kz-mediawiki-main#439)
 *
 * @coversNothing
 * @group MarkMajorChanges
 */
class LanguagesConfigTest extends MediaWikiIntegrationTestCase {

	private const SETTING = 'wgMarkMajorChangesLanguages';

	public static function provideSiteValues(): array {
		return [
			'not set' => [ null, [ 'ar', 'ru' ] ],
			'one more language' => [ [ 'ar', 'ru', 'en' ], [ 'ar', 'ru', 'en' ] ],
			'fewer languages' => [ [ 'en' ], [ 'en' ] ],
			'no languages' => [ [], [] ],
		];
	}

	/**
	 * @dataProvider provideSiteValues
	 */
	public function testSiteValueReplacesTheDefault( ?array $siteValue, array $expected ) {
		$path = dirname( __DIR__, 3 ) . '/extension.json';
		$registry = TestingAccessWrapper::newFromObject( new ExtensionRegistry() );
		$info = $registry->readFromQueue( [ $path => 1 ] );
		// Only this setting: the rest is already loaded in the wiki the test runs in
		$info = [
			'globals' => [ self::SETTING => $info['globals'][self::SETTING] ],
			'defines' => [], 'callbacks' => [], 'credits' => [], 'attributes' => [],
		];

		// Restored after the test
		$this->setMwGlobals( self::SETTING, $siteValue );
		if ( $siteValue === null ) {
			unset( $GLOBALS[self::SETTING] );
		}
		$registry->exportExtractedData( $info );

		$this->assertSame( $expected, $GLOBALS[self::SETTING] );
	}
}
