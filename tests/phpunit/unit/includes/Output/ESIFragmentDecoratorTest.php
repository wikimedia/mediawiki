<?php

namespace MediaWiki\Tests\Unit\Output;

use MediaWiki\Context\IContextSource;
use MediaWiki\Output\ESIFragmentDecorator;
use MediaWiki\Output\OutputStrategy;
use MediaWikiUnitTestCase;
use Skin;

/**
 * @covers \MediaWiki\Output\ESIFragmentDecorator
 */
class ESIFragmentDecoratorTest extends MediaWikiUnitTestCase {

	private function makeStrategy( bool $fragmentsEnabled ): OutputStrategy {
		$strategy = $this->createMock( OutputStrategy::class );
		$strategy->method( 'areFragmentsEnabled' )->willReturn( $fragmentsEnabled );
		return $strategy;
	}

	private function makeContext( string $skinName = 'vector' ): IContextSource {
		$skin = $this->createMock( Skin::class );
		$skin->method( 'getSkinName' )->willReturn( $skinName );

		$context = $this->createMock( IContextSource::class );
		$context->method( 'getSkin' )->willReturn( $skin );
		return $context;
	}

	public function testDecorateReturnsRendererOutputWhenFragmentsDisabled(): void {
		$decorator = new ESIFragmentDecorator( $this->makeStrategy( false ) );
		$result = $decorator->decorate( $this->makeContext(), static fn () => '<p>Hello</p>', 'userbar' );

		$this->assertSame( '<p>Hello</p>', $result );
	}

	public function testDecorateAlwaysCallsFragmentRenderer(): void {
		$called = false;
		$decorator = new ESIFragmentDecorator( $this->makeStrategy( false ) );
		$decorator->decorate( $this->makeContext(), static function () use ( &$called ) {
			$called = true;
			return '';
		}, 'userbar' );

		$this->assertTrue( $called );
	}

	public function testDecorateWrapsOutputInEsiCommentsWhenFragmentsEnabled(): void {
		$decorator = new ESIFragmentDecorator( $this->makeStrategy( true ) );
		$result = $decorator->decorate( $this->makeContext( 'vector' ), static fn () => '<p>Hello</p>', 'userbar' );

		$this->assertStringContainsString(
			'<!--esi <esi:remove> --><p>Hello</p><!--esi </esi:remove> -->', $result
		);
		$this->assertStringContainsString(
			'<!--esi <esi:include src="/esi/vector/userbar" /> -->', $result
		);
	}

	public function testDecorateEncodesFragmentNameAttributeForXss(): void {
		$decorator = new ESIFragmentDecorator( $this->makeStrategy( true ) );
		$result = $decorator->decorate(
			$this->makeContext( 'vector' ),
			static fn () => '',
			'userbar"onload="alert(1)'
		);

		$this->assertStringNotContainsString( '"onload="', $result );
		$this->assertStringContainsString( '&quot;', $result );
	}

	public function testDecorateDoesNotModifyOutputWhenFragmentsDisabled(): void {
		$decorator = new ESIFragmentDecorator( $this->makeStrategy( false ) );
		$result = $decorator->decorate(
			$this->makeContext(),
			static fn () => 'content with output',
			'userbar'
		);

		$this->assertSame( 'content with output', $result );
	}
}
