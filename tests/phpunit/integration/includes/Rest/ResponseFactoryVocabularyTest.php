<?php

namespace MediaWiki\Tests\Rest;

use MediaWiki\Api\Vocab\VocabDialect;
use MediaWiki\Api\Vocab\VocabTerm;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\Rest\ErrorFormatterV1;
use MediaWiki\Rest\ResponseFactory;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Rest\ResponseFactory
 */
class ResponseFactoryVocabularyTest extends MediaWikiIntegrationTestCase {

	private function getBody( ResponseFactory $factory, $value ): array {
		return json_decode( $factory->createFromReturnValue( $value )->getBody()->getContents(), true );
	}

	public function testRendersVocabularyCanonically() {
		$factory = new ResponseFactory(
			new ErrorFormatterV1( [], false ),
			$this->getServiceContainer()->getVocabRendererFactory()->getRenderer( VocabDialect::Rest26 )
		);
		$value = [
			'items' => [ [
				'page' => PageIdentityValue::localIdentity( 7, NS_TALK, 'Foo_bar' ),
				// Legacy options don't apply to REST
				'user' => VocabTerm::user( new UserIdentityValue( 5, 'Foo' ) )
					->withOptionsFor( VocabDialect::ActionLegacy, [ 'fields' => [ 'id' => false ] ] ),
				'size' => 3,
			] ],
		];

		$this->assertSame( [
			'items' => [ [
				'page' => [ 'namespace' => NS_TALK, 'title' => 'Talk:Foo_bar', 'id' => 7 ],
				'user' => [ 'name' => 'Foo', 'id' => 5, 'type' => 'named' ],
				'size' => 3,
			] ],
		], $this->getBody( $factory, $value ) );
	}

	public function testWithoutTermsNothingChanges() {
		$factory = new ResponseFactory(
			new ErrorFormatterV1( [], false ),
			$this->getServiceContainer()->getVocabRendererFactory()->getRenderer( VocabDialect::Rest26 )
		);
		$this->assertSame( [ 'a' => [ 'b' => 1 ] ], $this->getBody( $factory, [ 'a' => [ 'b' => 1 ] ] ) );
	}

	public function testWithoutRendererIsDeprecated() {
		$this->expectDeprecationAndContinue( '/without a VocabRenderer is deprecated/' );
		$factory = new ResponseFactory( new ErrorFormatterV1( [], false ) );
		// As before the vocabulary, nothing is rendered
		$this->assertSame( [ 'a' => [ 'b' => 1 ] ], $this->getBody( $factory, [ 'a' => [ 'b' => 1 ] ] ) );
	}
}
