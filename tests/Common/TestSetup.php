<?php

use MediaWiki\Auth\LocalPasswordPrimaryAuthenticationProvider;
use MediaWiki\Auth\TemporaryPasswordPrimaryAuthenticationProvider;
use MediaWiki\JobQueue\JobQueueMemory;
use MediaWiki\Language\LCStoreNull;
use MediaWiki\Logger\LegacySpi;
use MediaWiki\Maintenance\MaintenanceFatalError;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Search\SearchEngineDummy;
use MediaWiki\Session\CookieSessionProvider;
use Wikimedia\Rdbms\DatabaseFactory;

/**
 * Common code for test environment initialisation and teardown
 */
class TestSetup {
	/** @var array */
	public static $bootstrapGlobals;

	/**
	 * For use in MediaWikiUnitTestCase.
	 *
	 * This should be called before default settings are applied or Setup.php loads.
	 */
	public static function snapshotGlobals() {
		self::$bootstrapGlobals = [];
		foreach ( $GLOBALS as $key => $_ ) {
			// Support: HHVM (avoid self-ref)
			if ( $key !== 'GLOBALS' ) {
				self::$bootstrapGlobals[ $key ] =& $GLOBALS[$key];
			}
		}
	}

	/**
	 * Overrides config settings for testing.
	 * This should be called after loading local settings, typically from the finalSetup() method
	 * of a Maintenance subclass which then gets called via MW_SETUP_CALLBACK in Setup.php.
	 */
	public static function applyInitialConfig() {
		global $wgScriptPath, $wgScript, $wgResourceBasePath, $wgStylePath, $wgExtensionAssetsPath;
		global $wgArticlePath, $wgActionPaths, $wgVariantArticlePath, $wgUploadNavigationUrl;
		global $wgMainCacheType, $wgMessageCacheType, $wgParserCacheType, $wgSessionCacheType;
		global $wgMainStash;
		global $wgLanguageConverterCacheType, $wgUseDatabaseMessages;
		global $wgLocaltimezone, $wgLocalTZoffset, $wgLocalisationCacheConf;
		global $wgMetaNamespace;
		global $wgSearchType;
		global $wgDevelopmentWarnings;
		global $wgSessionProviders, $wgSessionPbkdf2Iterations;
		global $wgCentralIdLookupProvider;
		global $wgMiserMode;
		global $wgJobTypeConf;
		global $wgMWLoggerDefaultSpi;
		global $wgAuthManagerConfig;
		global $wgShowExceptionDetails, $wgShowHostnames;
		global $wgDBStrictWarnings, $wgUsePigLatinVariant;
		global $wgOpenTelemetryConfig;
		global $wgVirtualDomainsMapping;
		global $wgAutoCreateTempUser;
		global $wgForeignFileRepos, $wgUseInstantCommons;

		$wgShowExceptionDetails = true;
		$wgShowHostnames = true;

		// wfWarn should cause tests to fail
		$wgDevelopmentWarnings = true;
		$wgDBStrictWarnings = true;

		// Server URLs
		$wgScriptPath = '';
		$wgScript = '/index.php';
		$wgResourceBasePath = '';
		$wgStylePath = '/skins';
		$wgExtensionAssetsPath = '/extensions';
		$wgArticlePath = '/wiki/$1';
		$wgActionPaths = [];
		$wgVariantArticlePath = false;
		$wgUploadNavigationUrl = false;

		// Make sure all caches and stashes are either disabled or use
		// in-process cache only to prevent tests from using any preconfigured
		// cache meant for the local wiki from outside the test run.
		// See also MediaWikiIntegrationTestCase::run() which mocks CACHE_DB and APC.

		// Disabled by default in MainConfigSchema, override local settings
		$wgMainCacheType = CACHE_NONE;
		// Uses CACHE_ANYTHING by default in MainConfigSchema, use hash instead of db
		$wgMessageCacheType =
		$wgParserCacheType =
		$wgSessionCacheType =
		$wgLanguageConverterCacheType = 'hash';
		// Uses db-replicated by default in MainConfigSchema
		$wgMainStash = 'hash';
		// Use memory job queue
		$wgJobTypeConf = [
			'default' => [ 'class' => JobQueueMemory::class, 'order' => 'fifo' ],
		];
		// Always default to LegacySpi and LegacyLogger during test
		// See also MediaWikiIntegrationTestCase::setNullLogger().
		// Note that MediaWikiLoggerPHPUnitExtension may wrap this in
		// a MediaWiki\Logger\LogCapturingSpi at run-time.
		$wgMWLoggerDefaultSpi = [
			'class' => LegacySpi::class,
		];

		$wgUseDatabaseMessages = false; # Set for future resets

		// Assume UTC for testing purposes
		$wgLocaltimezone = 'UTC';
		$wgLocalTZoffset = 0;

		// T427462
		$wgMetaNamespace = 'Project';

		$wgLocalisationCacheConf['class'] = TestLocalisationCache::class;
		$wgLocalisationCacheConf['storeClass'] = LCStoreNull::class;

		// Do not bother updating search tables
		$wgSearchType = SearchEngineDummy::class;

		// Generic MediaWiki\Session\SessionManager configuration for tests
		// We use CookieSessionProvider because things might be expecting
		// cookies to show up in a MediaWiki\Request\FauxRequest somewhere.
		$wgSessionProviders = [
			[
				'class' => CookieSessionProvider::class,
				'args' => [ [
					'priority' => 30,
				] ],
				'services' => [
					'JwtCodec',
					'UrlUtils',
				],
			],
		];

		// Single-iteration PBKDF2 session secret derivation, for speed.
		$wgSessionPbkdf2Iterations = 1;

		// T277470
		$wgCentralIdLookupProvider = 'local';
		$wgMiserMode = false;

		// Generic AuthManager configuration for testing
		$wgAuthManagerConfig = [
			'preauth' => [],
			'primaryauth' => [
				[
					'class' => TemporaryPasswordPrimaryAuthenticationProvider::class,
					'services' => [
						'DBLoadBalancerFactory',
						'UserOptionsLookup',
					],
					'args' => [ [
						'authoritative' => false,
					] ],
				],
				[
					'class' => LocalPasswordPrimaryAuthenticationProvider::class,
					'services' => [
						'DBLoadBalancerFactory',
					],
					'args' => [ [
						'authoritative' => true,
					] ],
				],
			],
			'secondaryauth' => [],
		];

		// This is often used for variant testing
		$wgUsePigLatinVariant = true;

		// Disable tracing in tests.
		$wgOpenTelemetryConfig = null;

		// Ensure code using virtual domains uses the local database for integration tests,
		// since most test code isn't aware of virtual domains (T384238).
		$wgVirtualDomainsMapping = [];

		// Avoid "HTTP request blocked" error from NullHttpRequestFactory in tests,
		// when LocalSettings contains a foreign FileRepo (T277470)
		$wgUseInstantCommons = false;
		$wgForeignFileRepos = [];

		$wgAutoCreateTempUser['enabled'] = true;

		// xdebug's default of 100 is too low for MediaWiki
		ini_set( 'xdebug.max_nesting_level', 1000 );

		// Make sure that serialize_precision is set to its default value
		// so floating-point numbers within serialized or JSON-encoded data
		// will match the expected string representations (T116683).
		ini_set( 'serialize_precision', -1 );

		$envTestToken = getenv( 'TEST_TOKEN' ) ?: getenv( 'MW_PHPUNIT_SPLIT_GROUP_ID' );
		if ( $envTestToken !== false ) {
			self::applyOverridesForParallelTests( $envTestToken );
		}
	}

	/**
	 * When running parallel tests, use different temp directories for each process, and under SQLite, also use
	 * different databases to work around concurrency limitations.
	 * Taken from https://github.com/AaronSchulz/mediawiki-developer-tools ParatestSettings.php
	 */
	public static function applyOverridesForParallelTests( string $testToken ): void {
		global $wgTmpDirectory, $wgDirectoryMode, $wgDBtype, $wgDBservers, $wgUploadDirectory, $wgCacheDirectory;

		/**
		 * Make an empty SQLite DB with the same schema as the reference DB
		 */
		$initSQLiteSchemaClone = static function ( string $liveDbPath, string $cloneDbPath ) {
			$fh = fopen( $cloneDbPath, 'c' );
			if ( !flock( $fh, LOCK_EX ) ) {
				throw new RuntimeException( "Failed to lock '$cloneDbPath'" );
			}

			$stat = fstat( $fh );
			// Rebuild the temp DB for this slot. As an optimization, this is skipped if the DB already exists and
			// it was created recently, in which case its schema is supposed to already be up-to-date.
			$schemaMaxAgeSeconds = 15;
			if ( !$stat['size'] || ( time() - $stat['mtime'] ) > $schemaMaxAgeSeconds ) {
				ftruncate( $fh, 0 );

				$getSQLiteHandle = static function ( $filename ) {
					$p = [
						'dbFilePath' => $filename,
						'schema' => null,
						'tablePrefix' => '',
						'trxMode' => 'IMMEDIATE',
					];

					return ( new DatabaseFactory() )->create( 'sqlite', $p );
				};

				$dbl = $getSQLiteHandle( $liveDbPath );
				$dbc = $getSQLiteHandle( $cloneDbPath );

				$sqls = $dbl->selectFieldValues(
					'sqlite_master',
					'sql',
					[
						'type' => [ 'index', 'table' ],
						"name NOT " . $dbl->buildLike( 'sqlite_', $dbl->anyString() ),
						"name NOT " . $dbl->buildLike( 'searchindex_', $dbl->anyString() ),
						"name NOT " . $dbl->buildLike( MediaWikiIntegrationTestCase::DB_PREFIX, $dbl->anyString() ),
						"name NOT " . $dbl->buildLike( ParserTestRunner::DB_PREFIX, $dbl->anyString() ),
					],
					__FILE__
				);
				foreach ( $sqls as $sql ) {
					// @phan-suppress-next-line SecurityCheck-SQLInjection Can't be checked statically
					$dbc->query( $sql, __FILE__, $dbc::QUERY_CHANGE_SCHEMA );
				}
			}

			flock( $fh, LOCK_UN );
			fclose( $fh );
		};

		$wgTmpDirectory = wfTempDir() . "/$testToken";
		// Clear leftovers from previous runs
		wfRecursiveRemoveDir( $wgTmpDirectory );
		mkdir( $wgTmpDirectory, $wgDirectoryMode );

		// Normalize $wgDBservers if not set
		if ( $wgDBtype === 'sqlite' && !is_array( $wgDBservers ) ) {
			global $wgDBserver, $wgDBname, $wgDBuser, $wgDBpassword, $wgSQLiteDataDir;

			$wgDBservers = [
				[
					'host' => $wgDBserver,
					'dbname' => $wgDBname,
					'user' => $wgDBuser,
					'password' => $wgDBpassword,
					'dbDirectory' => $wgSQLiteDataDir,
					'type' => $wgDBtype,
					'load' => 100
				]
			];
		}

		// Make $wgDBservers use the assigned temp dir where applicable
		if ( is_array( $wgDBservers ) ) {
			global $wgSQLiteDataDir, $wgDBname;

			foreach ( $wgDBservers as $i => $server ) {
				if ( $server['type'] !== 'sqlite' ) {
					continue;
				}
				// Create or reuse the empty test DB for the assigned slot
				$liveDbPath = ( $server['dbDirectory'] ?? $wgSQLiteDataDir ) . "/$wgDBname.sqlite";
				$cloneDbPath = "$wgTmpDirectory/$wgDBname.sqlite";
				$initSQLiteSchemaClone( $liveDbPath, $cloneDbPath );
				// Avoid sharing certain resources among concurrent threads
				$wgDBservers[$i]['dbDirectory'] = $wgTmpDirectory;
				// Use the test DB with relaxed settings
				$wgDBservers[$i]['variables'] = [
					'temp_store' => 'MEMORY',
					'synchronous' => 'OFF',
					'journal_mode' => 'MEMORY',
				];
			}
		}

		// Avoid sharing certain resources among concurrent threads
		$wgUploadDirectory = $wgTmpDirectory;
		$wgCacheDirectory = $wgTmpDirectory;
		$wgSQLiteDataDir = $wgTmpDirectory;
	}

	/**
	 * @internal Should only be used in bootstrap.php and bootstrap.maintenance.php
	 *
	 * PHPUnit includes the bootstrap file inside a method body, while most MediaWiki startup files
	 * assume to be included in the global scope.
	 * This utility provides a way to include these files: it makes all globals available in the
	 * inclusion scope before including the file, then exports all new or changed globals.
	 *
	 * @param string $fileName the file to include
	 */
	public static function requireOnceInGlobalScope( string $fileName ): void {
		$ignore = [
			'fileName' => true,
			'originalGlobalsMap' => true,
			'key' => true,
			'_' => true,
			'ignore' => true,
			'wgAutoloadClasses' => true,
		];

		// Import $GLOBALS into local scope for the file.
		// Modifications to these from the required file automatically affect the real global.
		foreach ( $GLOBALS as $key => $_ ) {
			$ignore[$key] = true;
			// phpcs:ignore MediaWiki.VariableAnalysis.UnusedGlobalVariables,MediaWiki.NamingConventions.ValidGlobalName.allowedPrefix
			global $$key;
		}

		// Setup.php creates this variable, but we cannot wait for the below code to make it global,
		// because Setup.php (and MW_SETUP_CALLBACK -> TestsAutoLoader.php) needs this to be a
		// global during its execution (not just after).
		// phpcs:ignore MediaWiki.VariableAnalysis.UnusedGlobalVariables
		global $wgAutoloadClasses;

		require_once $fileName;

		// Create any new variables as actual globals.
		foreach ( get_defined_vars() as $varName => $value ) {
			// Skip our own internal variables, and variables that were already global.
			if ( array_key_exists( $varName, $ignore ) ) {
				continue;
			}
			$GLOBALS[$varName] = $value;
		}
	}

	/**
	 * Verifies that the composer.lock file is up-to-date, unless this check is disabled.
	 */
	public static function maybeCheckComposerLockUpToDate(): void {
		if ( !getenv( 'MW_SKIP_EXTERNAL_DEPENDENCIES' ) ) {
			try {
				$composerLockUpToDate = new CheckComposerLockUpToDate();
				$composerLockUpToDate->loadParamsAndArgs( 'phpunit', [ 'quiet' => true ] );
				$composerLockUpToDate->execute();
			} catch ( MaintenanceFatalError $e ) {
				exit( $e->getCode() );
			}
		}
	}

	public static function loadSettingsFiles(): void {
		// phpcs:ignore MediaWiki.Usage.ForbiddenFunctions.define
		define( 'MW_SETUP_CALLBACK', self::setupCallback( ... ) );
		self::requireOnceInGlobalScope( MW_INSTALL_PATH . "/includes/Setup.php" );
	}

	private static function setupCallback() {
		global $wgDBadminuser, $wgDBadminpassword;
		global $wgDBuser, $wgDBpassword, $wgDBservers, $wgLBFactoryConf;

		// These are already set in the PHPUnit config, but set them again in case they were changed in a settings file
		ini_set( 'memory_limit', '-1' );
		ini_set( 'max_execution_time', '0' );

		if ( $wgDBadminuser !== null ) {
			$wgDBuser = $wgDBadminuser;
			$wgDBpassword = $wgDBadminpassword;

			if ( $wgDBservers ) {
				/**
				 * @var array $wgDBservers
				 */
				foreach ( $wgDBservers as $i => $server ) {
					$wgDBservers[$i]['user'] = $wgDBuser;
					$wgDBservers[$i]['password'] = $wgDBpassword;
				}
			}
			if ( isset( $wgLBFactoryConf['serverTemplate'] ) ) {
				$wgLBFactoryConf['serverTemplate']['user'] = $wgDBuser;
				$wgLBFactoryConf['serverTemplate']['password'] = $wgDBpassword;
			}
			$service = MediaWikiServices::getInstance()->peekService( 'DBLoadBalancerFactory' );
			if ( $service ) {
				$service->destroy();
			}
		}

		self::requireOnceInGlobalScope( __DIR__ . '/TestsAutoLoader.php' );

		self::applyInitialConfig();

		ExtensionRegistry::getInstance()->setLoadTestClassesAndNamespaces( true );
	}
}
