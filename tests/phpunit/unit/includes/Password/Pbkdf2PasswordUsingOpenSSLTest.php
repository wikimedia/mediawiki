<?php

declare( strict_types = 1 );

namespace MediaWiki\Tests\Unit\Password;

use MediaWiki\Password\Pbkdf2PasswordUsingOpenSSL;

/**
 * @group large
 * @covers \MediaWiki\Password\AbstractPbkdf2Password
 * @covers \MediaWiki\Password\ParameterizedPassword
 * @covers \MediaWiki\Password\Pbkdf2PasswordUsingOpenSSL
 */
class Pbkdf2PasswordUsingOpenSSLTest extends Pbkdf2PasswordTestCase {
	protected static function getPbkdf2PasswordClass() {
		return Pbkdf2PasswordUsingOpenSSL::class;
	}
}
