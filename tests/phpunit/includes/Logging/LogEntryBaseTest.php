<?php

use MediaWiki\Logging\LogEntryBase;
use MediaWiki\MainConfigNames;
use MediaWiki\Registration\ExtensionRegistry;
use Psr\Log\LogLevel;

/**
 * @covers \MediaWiki\Logging\LogEntryBase
 */
class LogEntryBaseTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( MainConfigNames::LogParamsMigrationStage, SCHEMA_COMPAT_NEW );
	}

	public function testExtractParams() {
		$this->assertEquals( [ 'foo' => 'bar' ], LogEntryBase::extractParams( json_encode( [ 'foo' => 'bar' ] ) ) );
		$this->assertFalse( LogEntryBase::extractParams( json_encode( 'asdf' ) ) );

		$this->assertEquals( [ 'foo' => 'bar' ], LogEntryBase::extractParams( serialize( [ 'foo' => 'bar' ] ) ) );
		$this->assertFalse( LogEntryBase::extractParams( serialize( 'asdf' ) ) );

		$this->assertEquals(
			[ 'foo' => [ 'prop' => 'value' ] ],
			LogEntryBase::extractParams( json_encode( [ 'foo' => [ 'prop' => 'value' ] ] ) )
		);

		$this->assertNotEquals(
			[ 'foo' => new stdClass() ],
			LogEntryBase::extractParams( serialize( [ 'foo' => new stdClass() ] ) )
		);

		$scope = ExtensionRegistry::getInstance()->setAttributeForTest( 'LogParamsAllowedClasses', [
			'test/test' => [ stdClass::class ],
		] );
		$this->assertEquals(
			[ 'foo' => new stdClass() ],
			LogEntryBase::extractParams( serialize( [ 'foo' => new stdClass() ] ), 'test/test' )
		);
		$this->assertNotEquals(
			[ 'foo' => new stdClass() ],
			LogEntryBase::extractParams( serialize( [ 'foo' => new stdClass() ] ), 'blah/blah' )
		);
	}

	public function testMakeParamBlobWritesSerializedPhpForOldStage() {
		$this->overrideConfigValue( MainConfigNames::LogParamsMigrationStage, SCHEMA_COMPAT_OLD );
		$params = [ 'foo' => 'bar', 'number' => 42 ];
		$blob = LogEntryBase::makeParamBlob( $params );

		$this->assertSame( serialize( $params ), $blob );
		$this->assertSame( $params, LogEntryBase::extractParams( $blob ) );
	}

	public function testMakeParamBlob() {
		$params = [ 'foo' => 'bar', 'number' => 42 ];
		$blob = LogEntryBase::makeParamBlob( $params );

		$this->assertIsString( $blob );
		$this->assertEquals( $params, json_decode( $blob, true ) );

		$this->assertEquals( $params, LogEntryBase::extractParams( $blob ) );
	}

	public function testMakeParamBlobDoesNotEscapeUnicodeOrSlashes() {
		$params = [ '4::target' => 'Benutzer:Müller/Test' ];
		$blob = LogEntryBase::makeParamBlob( $params );

		$this->assertSame( '{"4::target":"Benutzer:Müller/Test"}', $blob );
		$this->assertSame( $params, LogEntryBase::extractParams( $blob ) );
	}

	public function testMakeParamBlobFallsBackForInvalidUtf8() {
		$logger = new TestLogger( true, null, true );
		$this->setLogger( 'logentry', $logger );

		$params = [ 'foo' => "\xff\xfe" ];
		$blob = LogEntryBase::makeParamBlob( $params );

		$this->assertNotSame( '', $blob );
		$this->assertSame( $params, LogEntryBase::extractParams( $blob ) );

		$buffer = $logger->getBuffer();
		$this->assertCount( 1, $buffer );
		[ $level, , $context ] = $buffer[0];
		$this->assertSame( LogLevel::WARNING, $level );
		$this->assertStringContainsString( 'UTF-8', $context['error'] );
		$this->assertSame( 'foo', $context['param_keys'] );
		$this->assertInstanceOf( RuntimeException::class, $context['exception'] );
	}

	public function testMakeParamBlobDoesNotWarnForValidParams() {
		$logger = new TestLogger( true );
		$this->setLogger( 'logentry', $logger );

		LogEntryBase::makeParamBlob( [ 'foo' => 'bar' ] );

		$this->assertSame( [], $logger->getBuffer() );
	}

	public function testContainsUnsafeParams() {
		$hasIncompleteClass = unserialize( serialize( [ 'foo' => new stdClass() ] ), [ 'allowed_classes' => false ] );
		$hasStdClass = unserialize( serialize( [ 'foo' => new stdClass() ] ), [ 'allowed_classes' => [ stdClass::class ] ] );

		$this->assertTrue( LogEntryBase::containsUnsafeParams( $hasIncompleteClass ) );
		$this->assertFalse( LogEntryBase::containsUnsafeParams( $hasStdClass ) );
		$this->assertFalse( LogEntryBase::containsUnsafeParams( [ 'asdf' ] ) );
	}

}
