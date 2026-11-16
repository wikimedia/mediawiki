<?php

namespace MediaWiki\Tests\Api\Query;

use MediaWiki\Api\ApiQueryBase;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use Wikimedia\Assert\ParameterAssertionException;

/**
 * @covers \MediaWiki\Api\ApiQueryBase::addTitleInfo
 */
class ApiQueryBaseTest extends MediaWikiIntegrationTestCase {

	public function testAddTitleInfo_interwikiIsDeprecated() {
		$this->expectDeprecationAndContinue( '/with an interwiki title is deprecated/' );
		$arr = [];
		ApiQueryBase::addTitleInfo( $arr, Title::makeTitle( NS_MAIN, 'Foo', '', 'acme' ), 'to_' );

		// Not a page of this wiki, so it keeps the old keys
		$this->assertSame( [ 'to_ns' => NS_MAIN, 'to_title' => 'acme:Foo' ], $arr );
	}

	public function testAddTitleInfo_existingKey() {
		$arr = [ 'page' => 'something else' ];
		$this->expectException( ParameterAssertionException::class );
		ApiQueryBase::addTitleInfo( $arr, Title::makeTitle( NS_MAIN, 'Foo' ) );
	}
}
