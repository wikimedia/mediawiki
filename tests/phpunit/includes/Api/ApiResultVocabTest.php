<?php

namespace MediaWiki\Tests\Api;

use MediaWiki\Api\ApiResult;
use MediaWiki\Api\Vocab\VocabDialect;
use MediaWiki\Api\Vocab\VocabRenderer;
use MediaWiki\Api\Vocab\VocabRendererFactory;
use MediaWiki\Api\Vocab\VocabTerm;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * Rendering of VocabTerm values when an ApiResult is read.
 *
 * @covers \MediaWiki\Api\ApiResult
 */
class ApiResultVocabTest extends MediaWikiIntegrationTestCase {

	private function newResult(): ApiResult {
		$result = new ApiResult( false );
		$result->addValue( null, 'item', [
			'rcid' => 1,
			'page' => VocabTerm::page( PageIdentityValue::localIdentity( 7, NS_TALK, 'Foo_bar' ) ),
			'user' => VocabTerm::user( new UserIdentityValue( 0, '127.0.0.1' ) ),
			'size' => 3,
		] );
		return $result;
	}

	public function testDefaultIsActionLegacy() {
		// Spread in place, so key order does not change either
		$this->assertSame(
			[ 'rcid' => 1, 'ns' => 1, 'title' => 'Talk:Foo bar', 'pageid' => 7,
				'user' => '127.0.0.1', 'userid' => 0, 'anon' => true, 'size' => 3 ],
			$this->newResult()->getResultData( [ 'item' ] )
		);
	}

	public function testRest26() {
		$this->assertSame(
			[
				'rcid' => 1,
				'page' => [ 'namespace' => 1, 'title' => 'Talk:Foo_bar', 'id' => 7 ],
				'user' => [ 'name' => '127.0.0.1', 'type' => 'anonymous' ],
				'size' => 3,
			],
			$this->newResult()->getResultData( [ 'item' ], [ 'Dialect' => VocabDialect::Rest26 ] )
		);
	}

	public function testKeepTerms() {
		$data = $this->newResult()->getResultData( [ 'item' ], [ 'Dialect' => false ] );
		$this->assertInstanceOf( VocabTerm::class, $data['page'] );

		// Adding them back keeps them terms
		$result = new ApiResult( false );
		$result->addValue( null, 'item', $data );
		$this->assertSame( 'Talk:Foo_bar',
			$result->getResultData( [ 'item' ], [ 'Dialect' => VocabDialect::Rest26 ] )['page']['title'] );
	}

	public function testExplicitKeysWin() {
		$result = $this->newResult();
		// As BlueSpiceWikiFarm does to rewrite titles of shared files
		$result->addValue( 'item', 'title', 'Shared:Foo' );
		$data = $result->getResultData( [ 'item' ] );
		$this->assertSame( 'Shared:Foo', $data['title'] );
		$this->assertSame( 1, $data['ns'] );
	}

	public function testBcTransformAppliesToRenderedValues() {
		$data = $this->newResult()->getResultData( [ 'item' ], [ 'BC' => [] ] );
		$this->assertSame( '', $data['anon'] );
	}

	public function testDomainObjects() {
		$result = new ApiResult( false );
		$result->addValue( null, 'item', [
			'title' => Title::makeTitle( NS_TALK, 'Foo_bar' ),
			'user' => new UserIdentityValue( 5, 'Foo' ),
		] );
		// The action API gets the strings these objects have always been cast to
		$this->assertSame(
			[ 'title' => 'Talk:Foo bar', 'user' => 'Foo' ],
			$result->getResultData( [ 'item' ] )
		);
		$this->assertSame(
			[
				'title' => [ 'namespace' => NS_TALK, 'title' => 'Talk:Foo_bar' ],
				'user' => [ 'name' => 'Foo', 'id' => 5, 'type' => 'named' ],
			],
			$result->getResultData( [ 'item' ], [ 'Dialect' => VocabDialect::Rest26 ] )
		);

		// setValue() keeps them as terms too, so a row built with it and then added
		// renders the same way
		$row = [];
		ApiResult::setValue( $row, 'title', Title::makeTitle( NS_TALK, 'Foo_bar' ) );
		$this->assertInstanceOf( VocabTerm::class, $row['title'] );
		$result = new ApiResult( false );
		$result->addValue( null, 'row', $row );
		$this->assertSame(
			[ 'title' => [ 'namespace' => NS_TALK, 'title' => 'Talk:Foo_bar' ] ],
			$result->getResultData( [ 'row' ], [ 'Dialect' => VocabDialect::Rest26 ] )
		);
	}

	public function testSamePageTwice() {
		$arr = [];
		ApiResult::setValue( $arr, 'page', Title::makeTitle( NS_MAIN, 'Foo' ) );
		// Equal terms are not a conflict, as equal strings were not
		ApiResult::setValue( $arr, 'page', Title::makeTitle( NS_MAIN, 'Foo' ) );
		$this->expectExceptionMessage( 'existing value is MediaWiki\\Api\\Vocab\\VocabTerm' );
		ApiResult::setValue( $arr, 'page', Title::makeTitle( NS_MAIN, 'Bar' ) );
	}

	public function testInjectedVocabRendererFactory() {
		$renderer = $this->createMock( VocabRenderer::class );
		$renderer->expects( $this->once() )->method( 'renderTerms' )->willReturnArgument( 0 );
		$factory = $this->createMock( VocabRendererFactory::class );
		$factory->expects( $this->once() )->method( 'getRenderer' )
			->with( VocabDialect::Rest26 )->willReturn( $renderer );
		$result = new ApiResult( false, $factory );
		$result->getResultData( null, [ 'Strip' => 'all', 'Dialect' => VocabDialect::Rest26 ] );
	}

	public function testLeafTerm() {
		$result = new ApiResult( false );
		$result->addValue( null, 'user', VocabTerm::user( new UserIdentityValue( 5, 'Foo' ) ) );
		$this->assertSame(
			[ 'name' => 'Foo', 'id' => 5, 'type' => 'named' ],
			$result->getResultData( [ 'user' ], [ 'Dialect' => VocabDialect::Rest26 ] )
		);
	}

	public function testSizeCountsTerms() {
		$result = new ApiResult( false );
		$result->addValue( null, 'user', VocabTerm::user( new UserIdentityValue( 5, 'Foo' ) ) );
		// Estimated, at least the name
		$this->assertGreaterThanOrEqual( 3, $result->getSize() );
	}
}
