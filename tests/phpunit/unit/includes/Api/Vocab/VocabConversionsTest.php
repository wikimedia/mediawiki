<?php

namespace MediaWiki\Tests\Api\Vocab;

use MediaWiki\Api\Vocab\VocabConversions;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Api\Vocab\VocabConversions
 */
class VocabConversionsTest extends MediaWikiUnitTestCase {

	public static function provideConversions(): iterable {
		yield 'spaces' => [ 'spaces', 'title', 'Talk:Foo_bar', [], [ 'title' => 'Talk:Foo bar' ] ];
		yield 'spaces without a value' => [ 'spaces', 'title', null, [], [] ];
		yield 'zeroIfMissing with an id' => [ 'zeroIfMissing', 'pageid', 7, [], [ 'pageid' => 7 ] ];
		yield 'zeroIfMissing without' => [ 'zeroIfMissing', 'pageid', null, [], [ 'pageid' => 0 ] ];
		yield 'userFlags, named' => [ 'userFlags', null, 'named', [], [] ];
		yield 'userFlags, temp' => [ 'userFlags', null, 'temp', [], [ 'temp' => true ] ];
		yield 'userFlags, anonymous' => [ 'userFlags', null, 'anonymous', [], [ 'anon' => true ] ];
		yield 'userFlags, external' => [ 'userFlags', null, 'external', [], [ 'anon' => true ] ];
		yield 'userFlags with a prefix' => [ 'userFlags', null, 'anonymous', [ 'prefix' => 'by' ], [] ];
		yield 'infinityIfMissing' => [ 'infinityIfMissing', 'expiry', null, [], [ 'expiry' => 'infinity' ] ];
		yield 'infinityIfMissing with a timestamp' => [ 'infinityIfMissing', 'expiry', '2030-01-01T00:00:00Z', [],
			[ 'expiry' => '2030-01-01T00:00:00Z' ] ];
		yield 'emptyIfMissing' => [ 'emptyIfMissing', 'expiry', null, [], [ 'expiry' => '' ] ];
		yield 'emptyIfMissing with a timestamp' => [ 'emptyIfMissing', 'expiry', '2030-01-01T00:00:00Z', [],
			[ 'expiry' => '2030-01-01T00:00:00Z' ] ];
	}

	/**
	 * @dataProvider provideConversions
	 */
	public function testConvert( string $conversion, ?string $key, mixed $value, array $options, array $expected ) {
		$this->assertSame( $expected, VocabConversions::convert( $conversion, $key, $value, $options ) );
	}

	public function testEveryNameIsImplemented() {
		foreach ( VocabConversions::NAMES as $conversion ) {
			$this->assertIsArray( VocabConversions::convert( $conversion, 'key', null, [] ), $conversion );
		}
	}
}
