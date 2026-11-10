<?php

namespace MediaWiki\Tests\Unit\Output;

use MediaWiki\Context\IContextSource;
use MediaWiki\Output\OutputStrategy;
use MediaWiki\Skin\Fragments\SkinSupportingFragments;
use MediaWiki\Skin\SkinMustache;
use MediaWiki\User\User;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Output\OutputStrategy
 */
class OutputStrategyTest extends MediaWikiUnitTestCase {

	private function makeContext( bool $isAnon, bool $isTemp ): IContextSource {
		$user = $this->createMock( User::class );
		$user->method( 'isAnon' )->willReturn( $isAnon );
		$user->method( 'isTemp' )->willReturn( $isTemp );

		$skin = new class( [ 'name' => 'test' ] ) extends SkinMustache implements SkinSupportingFragments {
		};
		$context = $this->createMock( IContextSource::class );
		$context->method( 'getSkin' )->willReturn( $skin );
		$context->method( 'getUser' )->willReturn( $user );
		return $context;
	}

	public function testReturnsFalseWhenFragmentsConfigIsNull(): void {
		$strategy = new OutputStrategy( null );
		$context = $this->makeContext( true, false );

		$this->assertFalse( $strategy->areFragmentsEnabled( $context ) );
	}

	public function testReturnsTrueForAnonUser(): void {
		$strategy = new OutputStrategy( OutputStrategy::MODE_ESI );
		$context = $this->makeContext( true, false );

		$this->assertTrue( $strategy->areFragmentsEnabled( $context ) );
	}

	public function testReturnsTrueForTempUser(): void {
		$strategy = new OutputStrategy( OutputStrategy::MODE_ESI );
		$context = $this->makeContext( false, true );

		$this->assertTrue( $strategy->areFragmentsEnabled( $context ) );
	}

	public function testDoesNotCheckUserWhenSkinDoesNotSupportFragments(): void {
		$strategy = new OutputStrategy( OutputStrategy::MODE_ESI );
		$context = $this->createMock( IContextSource::class );
		$context->method( 'getSkin' )->willReturn( new SkinMustache( [ 'name' => 'test' ] ) );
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
