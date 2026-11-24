<?php

namespace MediaWiki\Tests\Unit\Output;

use MediaWiki\Context\IContextSource;
use MediaWiki\Output\OutputStrategy;
use MediaWiki\Skin\Fragments\SkinSupportingFragments;
use MediaWiki\User\User;
use MediaWikiUnitTestCase;
use Skin;

/**
 * @covers \MediaWiki\Output\OutputStrategy
 */
class OutputStrategyTest extends MediaWikiUnitTestCase {

	private function makeContext( object $skin, bool $isAnon, bool $isTemp ): IContextSource {
		$user = $this->createMock( User::class );
		$user->method( 'isAnon' )->willReturn( $isAnon );
		$user->method( 'isTemp' )->willReturn( $isTemp );

		$context = $this->createMock( IContextSource::class );
		$context->method( 'getSkin' )->willReturn( $skin );
		$context->method( 'getUser' )->willReturn( $user );
		return $context;
	}

	public function testReturnsFalseWhenFragmentsConfigIsNull(): void {
		$strategy = new OutputStrategy( null );
		$context = $this->makeContext( $this->createMock( SkinSupportingFragments::class ), true, false );

		$this->assertFalse( $strategy->areFragmentsEnabled( $context ) );
	}

	public function testReturnsFalseWhenSkinDoesNotSupportFragments(): void {
		$strategy = new OutputStrategy( OutputStrategy::MODE_ESI );
		$context = $this->makeContext( $this->createMock( Skin::class ), true, false );

		$this->assertFalse( $strategy->areFragmentsEnabled( $context ) );
	}

	public function testReturnsTrueForAnonUserWithFragmentSkin(): void {
		$strategy = new OutputStrategy( OutputStrategy::MODE_ESI );
		$context = $this->makeContext( $this->createMock( SkinSupportingFragments::class ), true, false );

		$this->assertTrue( $strategy->areFragmentsEnabled( $context ) );
	}

	public function testReturnsTrueForTempUserWithFragmentSkin(): void {
		$strategy = new OutputStrategy( OutputStrategy::MODE_ESI );
		$context = $this->makeContext( $this->createMock( SkinSupportingFragments::class ), false, true );

		$this->assertTrue( $strategy->areFragmentsEnabled( $context ) );
	}

	public function testReturnsFalseForLoggedInUserWithFragmentSkin(): void {
		$strategy = new OutputStrategy( OutputStrategy::MODE_ESI );
		$context = $this->makeContext( $this->createMock( SkinSupportingFragments::class ), false, false );

		$this->assertFalse( $strategy->areFragmentsEnabled( $context ) );
	}

	public function testDoesNotCheckUserWhenSkinDoesNotSupportFragments(): void {
		$strategy = new OutputStrategy( OutputStrategy::MODE_ESI );

		$context = $this->createMock( IContextSource::class );
		$context->method( 'getSkin' )->willReturn( $this->createMock( Skin::class ) );
		$context->expects( $this->never() )->method( 'getUser' );

		$this->assertFalse( $strategy->areFragmentsEnabled( $context ) );
	}

	public function testDoesNotCheckSkinOrUserWhenConfigIsNull(): void {
		$strategy = new OutputStrategy( null );

		$context = $this->createMock( IContextSource::class );
		$context->expects( $this->never() )->method( 'getSkin' );
		$context->expects( $this->never() )->method( 'getUser' );

		$this->assertFalse( $strategy->areFragmentsEnabled( $context ) );
	}
}
