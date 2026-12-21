<?php

namespace MediaWiki\Tests\Unit;

use MediaWiki\PHPVersionCheck;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\PHPVersionCheck
 */
class PHPVersionCheckTest extends MediaWikiUnitTestCase {

	public static function provideIsVersionInRange() {
		return [
			'Below single version' => [ '8.5.9', '8.6.0', false ],
			'Equal to single version' => [ '8.6.0', '8.6.0', true ],
			'Above single version' => [ '8.6.1', '8.6.0', false ],
			'Whitespace around single version' => [ '8.6.0', ' 8.6.0 ', true ],
			'Below range' => [ '8.4.99', '8.5.0 - 8.5.13', false ],
			'Lower bound of range' => [ '8.5.0', '8.5.0 - 8.5.13', true ],
			'Inside range' => [ '8.5.9', '8.5.0 - 8.5.13', true ],
			'Upper bound of range' => [ '8.5.13', '8.5.0 - 8.5.13', true ],
			'Above range' => [ '8.5.14', '8.5.0 - 8.5.13', false ],
			'Range without whitespace' => [ '8.5.9', '8.5.0-8.5.13', true ],
		];
	}

	/**
	 * @dataProvider provideIsVersionInRange
	 */
	public function testIsVersionInRange( $version, $range, $expected ) {
		$this->assertSame( $expected, PHPVersionCheck::isVersionInRange( $version, $range ) );
	}
}
