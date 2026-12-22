<?php

// @phan-file-suppress PhanAbstractStaticMethodCallInStatic

declare( strict_types = 1 );

namespace MediaWiki\Tests\Unit\Password;

use MediaWiki\Password\PasswordError;
use MediaWiki\Password\PasswordFactory;

abstract class Pbkdf2PasswordTestCase extends PasswordTestCase {
	abstract protected static function getPbkdf2PasswordClass();

	protected static function getTypeConfigs() {
		return [ 'pbkdf2' => [
			'class' => static::getPbkdf2PasswordClass(),
			'algo' => 'sha256',
			'cost' => '1000',
			'length' => '128',
		] ];
	}

	public static function providePasswordTests() {
		return [
			[ true, ":pbkdf2:sha512:1:20:c2FsdA==:hn9wzxreAs/zdSWZo6U9xK80x6Y=", 'password' ],
			[ true, ":pbkdf2:sha512:2:20:c2FsdA==:4dnBaqaBcIpF9cfE4hXOtm4BGi4=", 'password' ],
			[ true, ":pbkdf2:sha512:4096:20:c2FsdA==:0Zexsz2wFD4BixLz0dFHnmzevcw=", 'password' ],
			[ true, ":pbkdf2:sha512:4096:16:c2EAbHQ=:nZ6cTNIf5L4k1bgkTHWWZQ==", "pass\x00word" ],
		];
	}

	public static function provideNeedsUpdate() {
		// Config values may be given as strings or as ints
		yield 'Same params as strings' => [ false, '1000', '128' ];
		yield 'Same params as ints' => [ false, 1000, 128 ];
		yield 'More rounds' => [ true, 2000, 128 ];
		yield 'Different length' => [ true, '1000', '64' ];
	}

	/**
	 * @dataProvider provideNeedsUpdate
	 */
	public function testNeedsUpdate( bool $expected, int|string $cost, int|string $length ) {
		$stored = $this->passwordFactory->newFromType( 'pbkdf2' );
		$stored->crypt( 'password' );

		$this->passwordFactory->register( 'pbkdf2', [
			'class' => static::getPbkdf2PasswordClass(),
			'algo' => 'sha256',
			'cost' => $cost,
			'length' => $length,
		] );
		$reloaded = $this->passwordFactory->newFromCiphertext( $stored->toString() );
		$this->assertSame( $expected, $reloaded->needsUpdate() );
	}

	public function testCryptThrowsOnInvalidAlgo() {
		$factory = new PasswordFactory();
		$class = static::getPbkdf2PasswordClass();
		$password = new $class(
			$factory,
			[
				'type' => 'pbkdf2',
				'algo' => 'fail',
				'cost' => '10000',
				'length' => '128',
			]
		);
		$this->expectException( PasswordError::class );
		$this->expectExceptionMessage( 'Unknown or unsupported algo: fail' );
		$password->crypt( 'whatever' );
	}

	public function testCryptThrowsOnInvalidCost() {
		$factory = new PasswordFactory();
		$class = static::getPbkdf2PasswordClass();
		$password = new $class(
			$factory,
			[
				'type' => 'pbkdf2',
				'algo' => 'sha256',
				'cost' => '0',
				'length' => '128',
			]
		);
		$this->expectException( PasswordError::class );
		$this->expectExceptionMessage( 'Invalid number of rounds.' );
		$password->crypt( 'whatever' );
	}

	public function testCryptThrowsOnInvalidLength() {
		$factory = new PasswordFactory();
		$class = static::getPbkdf2PasswordClass();
		$password = new $class(
			$factory,
			[
				'type' => 'pbkdf2',
				'algo' => 'sha256',
				'cost' => '10000',
				'length' => '0',
			]
		);
		$this->expectException( PasswordError::class );
		$this->expectExceptionMessage( 'Invalid length.' );
		$password->crypt( 'whatever' );
	}
}
