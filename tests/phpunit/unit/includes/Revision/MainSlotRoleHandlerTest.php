<?php

namespace MediaWiki\Tests\Unit\Revision;

use MediaWiki\Content\ContentHandler;
use MediaWiki\Revision\MainSlotRoleHandler;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Tests\Unit\DummyServicesTrait;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWikiUnitTestCase;
use MockTitleTrait;

/**
 * @covers \MediaWiki\Revision\MainSlotRoleHandler
 */
class MainSlotRoleHandlerTest extends MediaWikiUnitTestCase {
	use DummyServicesTrait;
	use MockTitleTrait;

	/**
	 * @param string[] $namespaceContentModels
	 * @return MainSlotRoleHandler
	 */
	private function getRoleHandler( array $namespaceContentModels ) {
		// The ContentHandlerFactory is only used for retrieving the content handler
		// for the model in ::isAllowedModel(), so that that content handler can have
		// ::canBeUsedOn() called. We only have tests for ::isAllowedModel() with
		// CONTENT_MODEL_WIKITEXT and CONTENT_MODEL_TEXT, and neither TextContentHandler
		// or WikitextContentHandler overrides the method ::canBeUsedOn(), instead using
		// the default in ContentHandler::canBeUsedOn of returning true unless a hook
		// says otherwise. That hook is called via ProtectedHookAccessorTrait and
		// thus uses MediaWikiServices, which we can't have in this unit test. But, since
		// we aren't testing anything with the hooks, we can just return a mock content
		// handler that returns true directly
		$contentHandler = $this->createMock( ContentHandler::class );
		$contentHandler->method( 'canBeUsedOn' )->willReturn( true );
		$contentHandlerFactory = $this->getDummyContentHandlerFactory( [
			CONTENT_MODEL_WIKITEXT => $contentHandler,
			CONTENT_MODEL_TEXT => $contentHandler,
		] );

		// TitleFactory that for these tests is only called with Title objects, so just
		// return them
		$titleFactory = $this->createMock( TitleFactory::class );
		$titleFactory->method( 'newFromPageReference' )
			->with( $this->isInstanceOf( Title::class ) )
			->willReturnArgument( 0 );
		$titleFactory->method( 'newFromPageIdentity' )
			->with( $this->isInstanceOf( Title::class ) )
			->willReturnArgument( 0 );

		return new MainSlotRoleHandler(
			$namespaceContentModels,
			$contentHandlerFactory,
			$this->createHookContainer(),
			$titleFactory
		);
	}

	public function testConstruction() {
		$handler = $this->getRoleHandler( [] );
		$this->assertSame( SlotRecord::MAIN, $handler->getRole() );
		$this->assertSame( 'slot-name-main', $handler->getNameMessageKey() );

		$hints = $handler->getOutputLayoutHints();
		$this->assertArrayHasKey( 'display', $hints );
		$this->assertArrayHasKey( 'region', $hints );
		$this->assertArrayHasKey( 'placement', $hints );
	}

	/**
	 * @dataProvider provideContentModels
	 */
	public function testGetDefaultModel( int $ns, string $titleText, string $expected ) {
		$handler = $this->getRoleHandler(
			[ 100 => CONTENT_MODEL_TEXT ]
		);

		$title = $this->makeMockTitle( $titleText, [ 'namespace' => $ns ] );
		$this->assertSame( $expected, $handler->getDefaultModel( $title ) );
	}

	public static function provideContentModels() {
		return [
			[ NS_MAIN, 'Article', CONTENT_MODEL_WIKITEXT ],
			[ 100, 'Other page', CONTENT_MODEL_TEXT ],
			[ 999, 'Invalid', CONTENT_MODEL_WIKITEXT ],
			[ NS_MEDIAWIKI, 'Code.js', CONTENT_MODEL_JAVASCRIPT ],
			[ NS_USER, 'Username.js', CONTENT_MODEL_WIKITEXT ],
			[ NS_USER, 'Username/subpage.js', CONTENT_MODEL_JAVASCRIPT ],
		];
	}

	public function testIsAllowedModel() {
		$handler = $this->getRoleHandler( [] );

		// For the main handler, (nearly) all models are allowed
		$title = $this->makeMockTitle(
			'Article',
			[ 'namespace' => NS_MAIN ]
		);
		$this->assertTrue( $handler->isAllowedModel( CONTENT_MODEL_WIKITEXT, $title ) );
		$this->assertTrue( $handler->isAllowedModel( CONTENT_MODEL_TEXT, $title ) );
	}

	public function testSupportsArticleCount() {
		$handler = $this->getRoleHandler( [] );

		$this->assertTrue( $handler->supportsArticleCount() );
	}

}
