<?php
/**
 * @license GPL-2.0-or-later
 * @file
 * @ingroup Testing
 */

use MediaWiki\Config\HashConfig;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Deferred\DeferredUpdatesScopeMediaWikiStack;
use MediaWiki\Deferred\DeferredUpdatesScopeStack;
use MediaWiki\Logger\LogCapturingSpi;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Logger\NullSpi;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Settings\SettingsBuilder;
use PHPUnit\Framework\TestCase;
use Wikimedia\Services\NoSuchServiceException;

/**
 * Base class for unit tests.
 *
 * Extend this class if you are testing classes which use dependency injection and do not access
 * global functions, variables, services or a storage backend.
 *
 * @stable to extend
 * @since 1.34
 */
abstract class MediaWikiUnitTestCase extends TestCase {
	use MediaWikiCoversValidator;
	use MediaWikiTestCaseTrait;

	/** @var array */
	private static $originalGlobals;
	/** @var array */
	private static $unitGlobals;
	/** @var \MediaWiki\Logger\Spi */
	private static $originalSpi;
	/** @var \MediaWiki\Logger\Spi */
	private static $originalInnerSpi;

	private ?MediaWikiServices $serviceContainer = null;

	/**
	 * @var array<string,object>
	 */
	private array $services = [];

	/**
	 * List of allowed globals to allow in MediaWikiUnitTestCase.
	 *
	 * Please, keep this list to the bare minimum.
	 */
	private const ALLOWED_GLOBALS_LIST = [
		// The autoloader may change between bootstrap and the first test,
		// so (lazily) capture these here instead.
		'wgAutoloadClasses',
		'wgAutoloadLocalClasses',
		// Need for LoggerFactory. Default is NullSpi.
		'wgMWLoggerDefaultSpi',
		'wgLegalTitleChars',
		'wgDevelopmentWarnings',
		// Needed for wfEscapeWikiText()
		'wgUrlProtocols',
		// For LegacyLogger, injected by DevelopmentSettings.php
		'wgDebugLogFile',
		'wgDebugLogGroups',
	];

	/**
	 * @stable to call
	 * @param string|null $name
	 * @param array $data
	 * @param string $dataName
	 */
	public function __construct( $name = null, array $data = [], $dataName = '' ) {
		self::assertNotDataProviderInstance( $name );
		parent::__construct( $name, $data, $dataName );
	}

	/**
	 * The annotation causes this to be called immediately before setUpBeforeClass()
	 * @beforeClass
	 */
	final public static function mediaWikiSetUpBeforeClass(): void {
		$reflection = new ReflectionClass( static::class );
		$dirSeparator = DIRECTORY_SEPARATOR;
		if ( stripos( $reflection->getFileName(), "{$dirSeparator}unit{$dirSeparator}" ) === false ) {
			self::fail( 'This unit test needs to be in "tests/phpunit/unit"!' );
		}

		self::$unitGlobals =& TestSetup::$bootstrapGlobals;

		foreach ( self::ALLOWED_GLOBALS_LIST as $global ) {
			self::$unitGlobals[ $global ] =& $GLOBALS[ $global ];
		}

		// Would be nice if we could simply replace $GLOBALS as a whole,
		// but un-setting or re-assigning that breaks the reference of this magic
		// variable. Thus we have to modify it in place.
		self::$originalGlobals = [];
		foreach ( $GLOBALS as $key => $_ ) {
			if ( $key !== 'IP' && !str_starts_with( $key, 'wg' ) && !array_key_exists( $key, self::$unitGlobals ) ) {
				// Don't touch globals not defined by MediaWiki, even if they are not part of the initial snapshot (for
				// example, PHPUnit declares some internal globals after bootstrap). See T440794.
				self::$unitGlobals[$key] =& $GLOBALS[$key];
			}
			// Stash current values
			self::$originalGlobals[$key] =& $GLOBALS[$key];

			// Remove globals not part of the snapshot (see bootstrap.php).
			if ( $key !== 'GLOBALS' && !array_key_exists( $key, self::$unitGlobals ) ) {
				unset( $GLOBALS[$key] );
			}
		}
		// Restore values from the early snapshot
		// Not by ref because tests must not be able to modify the snapshot.
		foreach ( self::$unitGlobals as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}

		// Set DeferredUpdates into standalone mode
		DeferredUpdates::setScopeStack( new DeferredUpdatesScopeStack() );
		MediaWikiServices::disallowGlobalInstanceInUnitTests();
		ExtensionRegistry::disableForTest();
		SettingsBuilder::disableAccessForUnitTests();

		// Temporarily remove LegacySpi or other LoggerFactory::getProvider() objects that may
		// use globals and services we don't allow during unit tests.
		// T448625: Don't remove LogCapturingSpi from MediaWikiLoggerPHPUnitExtension.
		$originalSpi = LoggerFactory::getProvider();
		if ( $originalSpi instanceof LogCapturingSpi ) {
			self::$originalSpi = $originalSpi;
			self::$originalInnerSpi = $originalSpi->getInnerSpi();
			$originalSpi->setInnerSpi( new NullSpi() );
		} else {
			self::$originalSpi = $originalSpi;
			LoggerFactory::registerProvider( new NullSpi() );
		}
	}

	/**
	 * The annotation causes this to be called immediately after tearDown()
	 * @after
	 */
	final protected function mediaWikiTearDown(): void {
		// Quick reset between tests
		foreach ( $GLOBALS as $key => $_ ) {
			if ( $key !== 'GLOBALS' && !array_key_exists( $key, self::$unitGlobals ) ) {
				unset( $GLOBALS[$key] );
			}
		}
		foreach ( self::$unitGlobals as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
	}

	/**
	 * The annotation causes this to be called immediately after tearDownAfterClass()
	 * @afterClass
	 */
	final public static function mediaWikiTearDownAfterClass(): void {
		// Remove globals created by the test
		foreach ( $GLOBALS as $key => $_ ) {
			if ( $key !== 'GLOBALS' && !array_key_exists( $key, self::$originalGlobals ) ) {
				unset( $GLOBALS[$key] );
			}
		}
		// Restore values (including reference!)
		foreach ( self::$originalGlobals as $key => &$value ) {
			$GLOBALS[ $key ] =& $value;
		}
		unset( $value );

		MediaWikiServices::allowGlobalInstanceAfterUnitTests();
		DeferredUpdates::setScopeStack( new DeferredUpdatesScopeMediaWikiStack() );
		ExtensionRegistry::enableForTest();
		SettingsBuilder::enableAccessAfterUnitTests();
		LoggerFactory::registerProvider( self::$originalSpi );
		if ( self::$originalInnerSpi ) {
			self::$originalSpi->setInnerSpi( self::$originalInnerSpi );
			self::$originalInnerSpi = null;
		}
	}

	/**
	 * Returns a mock service container.
	 * To populate the service container with service objects, use setService().
	 *
	 * @since 1.43
	 */
	protected function getServiceContainer(): MediaWikiServices {
		if ( !$this->serviceContainer ) {
			$this->serviceContainer = $this->getMockBuilder( MediaWikiServices::class )
				->setConstructorArgs( [ new HashConfig() ] )
				->onlyMethods( [
					'getService',
					'disableStorage',
					'isStorageDisabled',
					'redefineService',
					'resetServiceForTesting',
					'resetChildProcessServices',
					'peekService'
				] )
				->getMock();

			$this->serviceContainer
				->method( 'getService' )
				->willReturnCallback( $this->getService( ... ) );
		}

		return $this->serviceContainer;
	}

	/**
	 * Returns a service previously defined with setService().
	 *
	 * @param string $name
	 *
	 * @return mixed The service instance
	 */
	protected function getService( string $name ) {
		if ( !isset( $this->services[$name] ) ) {
			throw new NoSuchServiceException( $name );
		}

		if ( is_callable( $this->services[$name] ) ) {
			$func = $this->services[$name];
			$this->services[$name] = $func( $this->serviceContainer );
		}

		return $this->services[$name];
	}

	/**
	 * Register a service object with the service container returned by
	 * getServiceContainer().
	 *
	 * @param string $name
	 * @param mixed $service
	 *
	 * @since 1.43
	 */
	protected function setService( string $name, $service ) {
		$this->services[$name] = $service;
	}

}
