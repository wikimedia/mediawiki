<?php

declare( strict_types=1 );

namespace MediaWiki\Tests;

use Closure;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiQuery;
use MediaWiki\Auth\PreAuthenticationProvider;
use MediaWiki\Auth\PrimaryAuthenticationProvider;
use MediaWiki\Auth\SecondaryAuthenticationProvider;
use MediaWiki\Content\ContentHandler;
use MediaWiki\DomainEvent\DomainEventIngress;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\JobQueue\Job;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Rest\Handler;
use MediaWiki\Tests\Api\ApiTestContext;
use MediaWikiIntegrationTestCase;
use ReflectionClass;
use ReflectionFunction;
use Wikimedia\Http\MultiHttpClient;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;
use Wikimedia\Rdbms\LBFactory;

/**
 * Base class for testing extension.json.
 *
 * While {@link \ExtensionJsonValidationTest} tests basic validity of all
 * extension.json and skin.json files that are available,
 * individual extensions can use this class to opt into further testing
 * by adding a test class extending this base class.
 *
 * This includes tests for object factory specifications
 * (API modules, special pages, hook handlers, etc.) to ensure that:
 * * The specifications are valid,
 *   i.e. they can be created without any errors.
 *   This protects, for instance, against misconfigured services.
 *   (This works best if the constructor factory function being called
 *   declares types for the parameters it receives.)
 * * No HTTP or database connections are made during initialization.
 *   Opening connections already when an object is created,
 *   not only when it is used, is a potential performance issue.
 * * The constructor or factory has a parameter for each listed service.
 *   PHP ignores surplus arguments without an error. But the service
 *   container still creates each listed service, and nothing uses it.
 * * Optionally: Each specification's list of services is sorted.
 *   Prescribing an automatically testable order frees the developer
 *   from having to think about the most logical order for any services.
 *
 * @license GPL-2.0-or-later
 */
abstract class ExtensionJsonTestBase extends MediaWikiIntegrationTestCase {

	/**
	 * @var string The path to the extension.json file.
	 * Should be specified as `__DIR__ . '/.../extension.json'`.
	 */
	protected static string $extensionJsonPath;

	/**
	 * @var string|null The prefix of the extension's own services in the service container.
	 * If non-null, all services lists must be sorted,
	 * and first list all services outside the extension (without the prefix),
	 * then all services within the extension (with the prefix), in alphabetical order.
	 * If null (default), the order of services lists is not tested.
	 * To require all services to be listed in alphabetical order,
	 * regardless of whether they belong to the extension or not,
	 * set this to the empty string.
	 * @see ExtensionServicesTestBase::$serviceNamePrefix
	 */
	protected ?string $serviceNamePrefix = null;

	/**
	 * @var bool If true, require all hooks to be implemented as hook handlers
	 * (i.e. references to a named "HookHandlers" entry),
	 * rather than direct callable references to a static hook handler method.
	 */
	protected static bool $requireHookHandlers = false;

	/**
	 * @var bool If true, tests that JobClasses can be constructed. By default, jobs are
	 * constructed with no parameters. getJobParams() can be used to modify this behavior.
	 * @see self::getJobParams()
	 */
	protected static bool $testJobClasses = false;

	/**
	 * @var array[] Cache for extension.json, shared between all tests.
	 * Maps {@link $extensionJsonPath} values to parsed extension.json contents.
	 */
	private static array $extensionJsonCache = [];

	protected function setUp(): void {
		parent::setUp();

		// Factory methods should never access the database or do http requests
		// https://phabricator.wikimedia.org/T243729
		$this->disallowDBAccess();
		$this->disallowHttpAccess();
	}

	final protected static function getExtensionJson(): array {
		if ( !array_key_exists( static::$extensionJsonPath, self::$extensionJsonCache ) ) {
			self::$extensionJsonCache[static::$extensionJsonPath] = json_decode(
				file_get_contents( static::$extensionJsonPath ),
				true,
				512,
				JSON_THROW_ON_ERROR
			);
		}
		return self::$extensionJsonCache[static::$extensionJsonPath];
	}

	/** @dataProvider provideHookHandlerNames */
	public function testHookHandler( string $hookHandlerName ): void {
		$specification = self::getExtensionJson()['HookHandlers'][$hookHandlerName];
		$objectFactory = MediaWikiServices::getInstance()->getObjectFactory();
		$objectFactory->createObject( $specification, [
			'allowClassName' => true,
		] );
		$this->assertNoUnusedArguments( $specification );
		$this->assertTrue( true );
	}

	public static function provideHookHandlerNames(): iterable {
		foreach ( self::getExtensionJson()['HookHandlers'] ?? [] as $hookHandlerName => $specification ) {
			yield [ $hookHandlerName ];
		}
	}

	/** @dataProvider provideHookNamesForUsesHookHandler */
	public function testHookUsesHookHandler( string $hookName ) {
		$extensionJson = self::getExtensionJson();
		$handlers = (array)$extensionJson['Hooks'][$hookName];

		if ( isset( $handlers['handler'] ) ) {
			$handlers = [ $handlers ];
		}

		foreach ( $handlers as $handler ) {
			if ( isset( $handler['handler' ] ) ) {
				$handler = $handler['handler'];
			}

			$this->assertIsNotCallable( $handler, 'Hook handler must not be callable.' );
			$this->assertArrayHasKey( $handler, $extensionJson['HookHandlers'] ?? [],
				'Hook handler must be registered in "HookHandlers".' );
		}
	}

	public static function provideHookNamesForUsesHookHandler(): iterable {
		if ( !static::$requireHookHandlers ) {
			self::markTestSkipped( 'self::$requireHookHandlers is not enabled' );
		}
		yield from self::provideHookNames();
	}

	public static function provideHookNames(): iterable {
		foreach ( self::getExtensionJson()['Hooks'] ?? [] as $hookName => $handler ) {
			yield $hookName => [ $hookName ];
		}
	}

	/**
	 * Test that each handler registered under "Hooks" actually implements the
	 * hook it is registered for.
	 *
	 * For handlers referencing a "HookHandlers" entry with a known class, this
	 * asserts that the class has the corresponding on<Hook>() method, using the
	 * same name normalization as HookContainer. For legacy callable handlers,
	 * it asserts that the callable is valid.
	 *
	 * This guards against dangling registrations, e.g. when a handler method is
	 * removed but its "Hooks" entry is left behind: testHookHandler() only
	 * constructs the handler class, so such a registration would otherwise go
	 * unnoticed until the hook fires at runtime.
	 *
	 * @dataProvider provideHookNamesAndHandlers
	 */
	public function testHookImplementedByHandler( string $hookName, string $handler ): void {
		$hookHandlers = self::getExtensionJson()['HookHandlers'] ?? [];
		// Mirror HookContainer::getHookMethodName().
		$method = 'on' . strtr( $hookName, ':\\-', '___' );

		if ( array_key_exists( $handler, $hookHandlers ) ) {
			$object = MediaWikiServices::getInstance()->getObjectFactory()
				->createObject( $hookHandlers[$handler], [ 'allowClassName' => true ] );
			$class = get_class( $object );
			$this->assertTrue(
				method_exists( $object, $method ),
				"Handler '$handler' ($class) is registered for hook '$hookName' " .
				"but does not implement $class::$method()."
			);
		} else {
			// Legacy callable handler, e.g. "Class::method".
			$this->assertIsCallable( $handler,
				"Hook '$hookName' is registered with a handler that is not callable." );
		}
	}

	public static function provideHookNamesAndHandlers(): iterable {
		$extensionJson = self::getExtensionJson();
		$hookHandlers = $extensionJson['HookHandlers'] ?? [];

		// Handlers depending on an optional extension that is not loaded are filtered
		// out by (subclass overrides of) provideHookHandlerNames(); constructing such
		// a handler would fatal because it implements an interface from the missing
		// extension. Honour the same filtering here.
		$testableHandlers = [];
		foreach ( static::provideHookHandlerNames() as [ $hookHandlerName ] ) {
			$testableHandlers[$hookHandlerName] = true;
		}

		foreach ( $extensionJson['Hooks'] ?? [] as $hookName => $handlers ) {
			$handlers = (array)$handlers;
			if ( isset( $handlers['handler'] ) ) {
				$handlers = [ $handlers ];
			}

			foreach ( $handlers as $index => $handler ) {
				if ( is_array( $handler ) && isset( $handler['handler'] ) ) {
					$handler = $handler['handler'];
				}

				if ( array_key_exists( $handler, $hookHandlers ) && !isset( $testableHandlers[$handler] ) ) {
					continue;
				}

				yield "$hookName/$index" => [ $hookName, $handler ];
			}
		}
	}

	/** @dataProvider provideContentModelIDs */
	public function testContentHandler( string $contentModelID ): void {
		$specification = self::getExtensionJson()['ContentHandlers'][$contentModelID];
		$objectFactory = MediaWikiServices::getInstance()->getObjectFactory();
		$objectFactory->createObject( $specification, [
			'assertClass' => ContentHandler::class,
			'allowCallable' => true,
			'allowClassName' => true,
			'extraArgs' => [ $contentModelID ],
		] );
		$this->assertNoUnusedArguments( $specification, [ $contentModelID ] );
		$this->assertTrue( true );
	}

	public static function provideContentModelIDs(): iterable {
		foreach ( self::getExtensionJson()['ContentHandlers'] ?? [] as $contentModelID => $specification ) {
			yield [ $contentModelID ];
		}
	}

	/** @dataProvider provideApiModuleNames */
	public function testApiModule( string $moduleName ): void {
		$specification = self::getExtensionJson()['APIModules'][$moduleName];
		$objectFactory = MediaWikiServices::getInstance()->getObjectFactory();
		$extraArgs = [ $this->mockApiMain(), 'modulename' ];
		$objectFactory->createObject( $specification, [
			'allowClassName' => true,
			'extraArgs' => $extraArgs,
		] );
		$this->assertNoUnusedArguments( $specification, $extraArgs );
		$this->assertTrue( true );
	}

	public static function provideApiModuleNames(): iterable {
		foreach ( self::getExtensionJson()['APIModules'] ?? [] as $moduleName => $specification ) {
			yield [ $moduleName ];
		}
	}

	/** @dataProvider provideApiQueryModuleListsAndNames */
	public function testApiQueryModule( string $moduleList, string $moduleName ): void {
		$specification = self::getExtensionJson()[$moduleList][$moduleName];
		$objectFactory = MediaWikiServices::getInstance()->getObjectFactory();
		$extraArgs = [ $this->mockApiQuery(), 'query' ];
		$objectFactory->createObject( $specification, [
			'allowClassName' => true,
			'extraArgs' => $extraArgs,
		] );
		$this->assertNoUnusedArguments( $specification, $extraArgs );
		$this->assertTrue( true );
	}

	public static function provideApiQueryModuleListsAndNames(): iterable {
		$extensionJson = self::getExtensionJson();
		foreach ( [ 'APIListModules', 'APIMetaModules', 'APIPropModules' ] as $moduleList ) {
			foreach ( $extensionJson[$moduleList] ?? [] as $moduleName => $specification ) {
				yield [ $moduleList, $moduleName ];
			}
		}
	}

	/** @dataProvider provideSpecialPageNames */
	public function testSpecialPage( string $specialPageName ): void {
		$specification = self::getExtensionJson()['SpecialPages'][$specialPageName];
		$objectFactory = MediaWikiServices::getInstance()->getObjectFactory();
		$objectFactory->createObject( $specification, [
			'allowClassName' => true,
		] );
		$this->assertNoUnusedArguments( $specification );
		$this->assertTrue( true );
	}

	public static function provideSpecialPageNames(): iterable {
		foreach ( self::getExtensionJson()['SpecialPages'] ?? [] as $specialPageName => $specification ) {
			yield [ $specialPageName ];
		}
	}

	/** @dataProvider provideAuthenticationProviders */
	public function testAuthenticationProviders( string $providerType, string $providerName, string $providerClass ): void {
		$specification = self::getExtensionJson()['AuthManagerAutoConfig'][$providerType][$providerName];
		$objectFactory = MediaWikiServices::getInstance()->getObjectFactory();
		$objectFactory->createObject( $specification, [
			'assertClass' => $providerClass,
		] );
		$this->assertNoUnusedArguments( $specification );
		$this->assertTrue( true );
	}

	public static function provideAuthenticationProviders(): iterable {
		$config = self::getExtensionJson()['AuthManagerAutoConfig'] ?? [];

		$types = [
			'preauth'       => PreAuthenticationProvider::class,
			'primaryauth'   => PrimaryAuthenticationProvider::class,
			'secondaryauth' => SecondaryAuthenticationProvider::class,
		];

		foreach ( $types as $providerType => $providerClass ) {
			foreach ( $config[$providerType] ?? [] as $providerName => $specification ) {
				yield [ $providerType, $providerName, $providerClass ];
			}
		}
	}

	/** @dataProvider provideSessionProviders */
	public function testSessionProviders( string $providerName ): void {
		$specification = self::getExtensionJson()['SessionProviders'][$providerName];
		$objectFactory = MediaWikiServices::getInstance()->getObjectFactory();
		$objectFactory->createObject( $specification );
		$this->assertNoUnusedArguments( $specification );
		$this->assertTrue( true );
	}

	public static function provideSessionProviders(): iterable {
		foreach ( self::getExtensionJson()['SessionProviders'] ?? [] as $providerName => $specification ) {
			yield [ $providerName ];
		}
	}

	/** @dataProvider provideJobClassesNames */
	public function testJobClasses( string $jobName ) {
		$jobFactory = $this->getServiceContainer()->getJobFactory();
		$this->assertInstanceOf(
			Job::class,
			$jobFactory->newJob( $jobName, $this->getJobParams( $jobName ) )
		);
	}

	/**
	 * Get job parameters for a job
	 *
	 * Parameters returned in this job should cause the job to be safely constructed.
	 * The default implementation returns an empty array.
	 *
	 * @stable to override
	 * @param string $jobName
	 * @return array
	 */
	protected function getJobParams( string $jobName ): array {
		// To be implemented within the extension-provided subclasses
		// This is not static, so that extensions can access the service container via
		// self::getServiceContainer().

		return [];
	}

	private static function doProvideJobClassesNames() {
		foreach ( self::getExtensionJson()['JobClasses'] ?? [] as $jobName => $specification ) {
			yield [ $jobName ];
		}
	}

	public static function provideJobClassesNames() {
		if ( !static::$testJobClasses ) {
			return [];
		}

		yield from self::doProvideJobClassesNames();
	}

	/** @dataProvider provideDomainEventIngresses */
	public function testDomainEventIngresses( array $eventIngressSpecification ) {
		$objectFactory = MediaWikiServices::getInstance()->getObjectFactory();
		$domainEventIngress = $objectFactory->createObject( $eventIngressSpecification );
		$this->assertInstanceOf( DomainEventIngress::class, $domainEventIngress );
		$this->assertNoUnusedArguments( $eventIngressSpecification );
	}

	public static function provideDomainEventIngresses() {
		foreach ( self::getExtensionJson()['DomainEventIngresses'] ?? [] as $specification ) {
			yield [ $specification ];
		}
	}

	/** @dataProvider provideRestRoutes */
	public function testRestRoutes( array $restRouteSpecification ) {
		$objectFactory = MediaWikiServices::getInstance()->getObjectFactory();
		$restHandler = $objectFactory->createObject( $restRouteSpecification );
		$this->assertInstanceOf( Handler::class, $restHandler );
		$this->assertNoUnusedArguments( $restRouteSpecification );
	}

	public static function provideRestRoutes() {
		foreach ( self::getExtensionJson()['RestRoutes'] ?? [] as $specification ) {
			yield [ $specification ];
		}
	}

	/** @dataProvider provideRestModuleHandlers */
	public function testRestModuleHandlers( array $handlerSpecification ) {
		$objectFactory = MediaWikiServices::getInstance()->getObjectFactory();
		$restHandler = $objectFactory->createObject( $handlerSpecification );
		$this->assertInstanceOf( Handler::class, $restHandler );
		$this->assertNoUnusedArguments( $handlerSpecification );
	}

	public static function provideRestModuleHandlers(): iterable {
		$extensionDir = dirname( static::$extensionJsonPath );
		foreach ( self::getExtensionJson()['RestModuleFiles'] ?? [] as $file ) {
			$module = json_decode(
				file_get_contents( "$extensionDir/$file" ),
				true,
				512,
				JSON_THROW_ON_ERROR
			);
			foreach ( $module['paths'] ?? [] as $path => $operations ) {
				foreach ( $operations as $method => $operation ) {
					if ( isset( $operation['handler'] ) ) {
						yield "$file $method $path" => [ $operation['handler'] ];
					}
				}
			}
		}
	}

	/** @dataProvider provideServicesLists */
	public function testServicesSorted( array $services ): void {
		if ( $this->serviceNamePrefix === null ) {
			// do not test sorting
			$this->assertTrue( true );
			return;
		}
		$sortedServices = $services;
		usort( $sortedServices, function ( $serviceA, $serviceB ) {
			$isExtensionServiceA = str_starts_with( $serviceA, $this->serviceNamePrefix );
			$isExtensionServiceB = str_starts_with( $serviceB, $this->serviceNamePrefix );
			if ( $isExtensionServiceA !== $isExtensionServiceB ) {
				return $isExtensionServiceA ? 1 : -1;
			}
			return strcmp( $serviceA, $serviceB );
		} );

		$this->assertSame( $sortedServices, $services,
			'Services should be sorted: first all MediaWiki services, ' .
			"then all {$this->serviceNamePrefix}* ones." );
	}

	public static function provideServicesLists(): iterable {
		foreach ( self::provideSpecifications() as $name => $specification ) {
			if (
				is_array( $specification ) &&
				array_key_exists( 'services', $specification )
			) {
				yield $name => [ $specification['services'] ];
			}
		}
	}

	public static function provideSpecifications(): iterable {
		$extensionJson = self::getExtensionJson();
		foreach ( self::provideHookHandlerNames() as [ $hookHandlerName ] ) {
			yield "HookHandlers/$hookHandlerName" => $extensionJson['HookHandlers'][$hookHandlerName];
		}

		foreach ( self::provideContentModelIDs() as [ $contentModelID ] ) {
			yield "ContentHandlers/$contentModelID" => $extensionJson['ContentHandlers'][$contentModelID];
		}

		foreach ( self::provideApiModuleNames() as [ $moduleName ] ) {
			yield "APIModules/$moduleName" => $extensionJson['APIModules'][$moduleName];
		}

		foreach ( self::provideApiQueryModuleListsAndNames() as [ $moduleList, $moduleName ] ) {
			yield "$moduleList/$moduleName" => $extensionJson[$moduleList][$moduleName];
		}

		foreach ( self::provideSpecialPageNames() as [ $specialPageName ] ) {
			yield "SpecialPages/$specialPageName" => $extensionJson['SpecialPages'][$specialPageName];
		}

		foreach ( self::provideAuthenticationProviders() as [ $providerType, $providerName, $providerClass ] ) {
			yield "AuthManagerAutoConfig/$providerType/$providerName" => $extensionJson['AuthManagerAutoConfig'][$providerType][$providerName];
		}

		foreach ( self::provideSessionProviders() as [ $providerName ] ) {
			yield "SessionProviders/$providerName" => $extensionJson['SessionProviders'][$providerName];
		}

		foreach ( self::doProvideJobClassesNames() as [ $jobName ] ) {
			yield "JobClasses/$jobName" => $extensionJson['JobClasses'][$jobName];
		}

		foreach ( self::provideDomainEventIngresses() as $index => $domainEventIngressSpecification ) {
			yield "DomainEventIngresses/$index" => $domainEventIngressSpecification;
		}

		foreach ( self::provideRestRoutes() as $index => $restRoute ) {
			yield "RestRoutes/$index" => $restRoute;
		}

		foreach ( self::provideRestModuleHandlers() as $name => [ $handlerSpecification ] ) {
			yield "RestModuleFiles/$name" => $handlerSpecification;
		}
	}

	/**
	 * Assert that the factory or constructor of an object specification
	 * has a parameter for each argument that ObjectFactory gives to it.
	 *
	 * @param array|string|callable $specification
	 * @param array $extraArgs The extraArgs that the caller gives to ObjectFactory
	 */
	private function assertNoUnusedArguments( $specification, array $extraArgs = [] ): void {
		if (
			!is_array( $specification ) ||
			is_callable( $specification ) ||
			!empty( $specification['spec_is_arg'] )
		) {
			return;
		}

		if ( isset( $specification['factory'] ) ) {
			$callee = new ReflectionFunction( Closure::fromCallable( $specification['factory'] ) );
			$calleeName = is_string( $specification['factory'] ) ? $specification['factory'] . '()' : 'The factory';
		} else {
			$callee = ( new ReflectionClass( $specification['class'] ) )->getConstructor();
			$calleeName = $specification['class'] . '::__construct()';
		}
		if ( $callee && $callee->isVariadic() ) {
			return;
		}

		// Use the same argument order as ObjectFactory::getObjectFromSpec().
		$arguments = array_merge(
			array_map( static fn ( $index ) => "extraArgs[$index]", array_keys( $extraArgs ) ),
			$specification['services'] ?? [],
			$specification['optional_services'] ?? [],
			array_map( static fn ( $index ) => "args[$index]", array_keys( $specification['args'] ?? [] ) )
		);
		$parameterCount = $callee ? $callee->getNumberOfParameters() : 0;
		$this->assertSame( [], array_slice( $arguments, $parameterCount ),
			"$calleeName has $parameterCount parameter(s), but ObjectFactory gives it " .
			count( $arguments ) . ' argument(s). Remove the unused services or args from the specification.'
		);
	}

	private function disallowDBAccess() {
		$this->setService(
			'DBLoadBalancerFactory',
			function () {
				$lb = $this->createNoOpMock( ILoadBalancer::class, [ 'getConnection' ] );

				// This IDatabase will fail when actually trying to do database actions
				$lb->method( 'getConnection' )
					->willReturn( $this->createNoOpMock( IDatabase::class ) );

				// All calls on this LBFactory service will return null, except for getMainLB
				$lbFactory = $this->createMock( LBFactory::class );
				$lbFactory->method( 'getMainLB' )
					->willReturn( $lb );

				return $lbFactory;
			}
		);
	}

	private function disallowHttpAccess() {
		$this->setService(
			'HttpRequestFactory',
			function () {
				$factory = $this->createNoOpMock( HttpRequestFactory::class,
					[ 'createMultiClient', 'getUserAgent' ]
				);
				$factory->method( 'createMultiClient' )
					->willReturn( $this->createNoOpMock( MultiHttpClient::class ) );
				return $factory;
			}
		);
	}

	private function mockApiMain(): ApiMain {
		$request = new FauxRequest();
		$ctx = new ApiTestContext();
		$ctx = $ctx->newTestContext( $request );
		return new ApiMain( $ctx );
	}

	private function mockApiQuery(): ApiQuery {
		return $this->mockApiMain()->getModuleManager()->getModule( 'query' );
	}

}
