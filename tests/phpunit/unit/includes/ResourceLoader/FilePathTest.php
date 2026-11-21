<?php

namespace MediaWiki\Tests\Unit\ResourceLoader;

use MediaWiki\ResourceLoader\FilePath;
use MediaWikiUnitTestCase;
use RuntimeException;

/**
 * @group ResourceLoader
 * @covers \MediaWiki\ResourceLoader\FilePath
 */
class FilePathTest extends MediaWikiUnitTestCase {

	public function testGetterSimple() {
		$path = new FilePath( 'dummy/path', '/local' );

		$this->assertSame( '/local/dummy/path', @$path->getLocalPath() );
		$this->assertSame( '/local', $path->getLocalBasePath() );
		$this->assertSame( 'dummy/path', $path->getPath() );
	}

	public function testGetterNoBase() {
		$path = new FilePath( 'dummy/path' );

		$this->assertSame( null, $path->getLocalBasePath() );
		$this->assertSame( 'dummy/path', $path->getPath() );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Base path was not provided' );
		@$path->getLocalPath();
	}
}
