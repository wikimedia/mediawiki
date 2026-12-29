<?php

namespace MediaWiki\Tests\Auth;

use Closure;
use DomainException;
use DummySessionProvider;
use Exception;
use InvalidArgumentException;
use LogicException;
use MediaWiki\Auth\AbstractPreAuthenticationProvider;
use MediaWiki\Auth\AbstractPrimaryAuthenticationProvider;
use MediaWiki\Auth\AbstractSecondaryAuthenticationProvider;
use MediaWiki\Auth\AuthenticationProvider;
use MediaWiki\Auth\AuthenticationRequest;
use MediaWiki\Auth\AuthenticationResponse;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Auth\ConfirmLinkSecondaryAuthenticationProvider;
use MediaWiki\Auth\CreatedAccountAuthenticationRequest;
use MediaWiki\Auth\CreateFromLoginAuthenticationRequest;
use MediaWiki\Auth\CreationReasonAuthenticationRequest;
use MediaWiki\Auth\ElevatedSecurityAuthenticationRequest;
use MediaWiki\Auth\Hook\AuthManagerLoginAuthenticateAuditHook;
use MediaWiki\Auth\Hook\AuthManagerVerifyAuthenticationHook;
use MediaWiki\Auth\Hook\LocalUserCreatedHook;
use MediaWiki\Auth\Hook\SecuritySensitiveOperationStatusHook;
use MediaWiki\Auth\Hook\UserLoggedInHook;
use MediaWiki\Auth\PasswordAuthenticationRequest;
use MediaWiki\Auth\PrimaryAuthenticationProvider;
use MediaWiki\Auth\RememberMeAuthenticationRequest;
use MediaWiki\Auth\TemporaryPasswordAuthenticationRequest;
use MediaWiki\Auth\UserDataAuthenticationRequest;
use MediaWiki\Auth\UsernameAuthenticationRequest;
use MediaWiki\Block\BlockManager;
use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\Block\SystemBlock;
use MediaWiki\ChangeTags\ChangeTagsStore;
use MediaWiki\Config\Config;
use MediaWiki\Config\HashConfig;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\HookContainer\StaticHookRegistry;
use MediaWiki\Language\Language;
use MediaWiki\Language\LanguageConverterFactory;
use MediaWiki\Language\RawMessage;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Logging\DatabaseLogEntry;
use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Notification\NotificationService;
use MediaWiki\ObjectCache\ObjectCacheFactory;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Request\WebRequest;
use MediaWiki\Session\SessionBackend;
use MediaWiki\Session\SessionInfo;
use MediaWiki\Session\SessionManager;
use MediaWiki\Session\SessionProvider;
use MediaWiki\Session\UserInfo;
use MediaWiki\Status\Status;
use MediaWiki\User\BotPasswordStore;
use MediaWiki\User\Options\UserOptionsManager;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentityLookup;
use MediaWiki\User\UserIdentityUtils;
use MediaWiki\User\UserNameUtils;
use MediaWiki\Watchlist\WatchlistManager;
use MediaWikiIntegrationTestCase;
use PHPUnit\Framework\Constraint\Constraint;
use PHPUnit\Framework\MockObject\Builder\InvocationMocker;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use ReflectionClass;
use RuntimeException;
use StatusValue;
use TestLogger;
use TestUser;
use UnexpectedValueException;
use Wikimedia\Message\MessageSpecifier;
use Wikimedia\ObjectFactory\ObjectFactory;
use Wikimedia\Rdbms\ILoadBalancer;
use Wikimedia\Rdbms\ReadOnlyMode;
use Wikimedia\ScopedCallback;
use Wikimedia\TestingAccessWrapper;

/**
 * @group AuthManager
 * @group Database
 * @covers \MediaWiki\Auth\AuthManager
 */
class AuthManagerTest extends MediaWikiIntegrationTestCase {
	protected WebRequest $request;
	protected Config $config;
	protected ObjectFactory $objectFactory;
	protected ReadOnlyMode $readOnlyMode;
	private HookContainer $hookContainer;
	protected UserNameUtils $userNameUtils;
	protected LoggerInterface|TestLogger $logger;

	/** @var AbstractPreAuthenticationProvider&MockObject[] */
	protected $preauthMocks = [];
	/** @var AbstractPrimaryAuthenticationProvider&MockObject[] */
	protected $primaryauthMocks = [];
	/** @var AbstractSecondaryAuthenticationProvider&MockObject[] */
	protected $secondaryauthMocks = [];

	protected AuthManager $manager;
	/** @var TestingAccessWrapper|AuthManager */
	protected $managerPriv;

	private BlockManager $blockManager;
	private WatchlistManager $watchlistManager;
	private ILoadBalancer $loadBalancer;
	private Language $contentLanguage;
	private LanguageConverterFactory $languageConverterFactory;
	private BotPasswordStore $botPasswordStore;
	private UserFactory $userFactory;
	private UserIdentityLookup $userIdentityLookup;
	private UserIdentityUtils $userIdentityUtils;
	private ChangeTagsStore $changeTagsStore;
	private UserOptionsManager $userOptionsManager;
	private ObjectCacheFactory $objectCacheFactory;
	private NotificationService $notificationService;
	private SessionManager $sessionManager;

	private const string TAG = 'foo';

	/**
	 * Registers a mock hook.
	 * Note this should be called after initializeManager( true ) as that removes mock hooks.
	 * @param string $hook
	 * @param string $hookInterface
	 * @param InvocationOrder $expect From $this->once(), $this->never(), etc.
	 * @return InvocationMocker $mock->expects( $expect )->method( ... ).
	 */
	protected function hook( string $hook, string $hookInterface, InvocationOrder $expect ): InvocationMocker {
		$mock = $this->getMockBuilder( $hookInterface )
			->onlyMethods( [ "on$hook" ] )
			->getMock();
		$this->hookContainer->register( $hook, $mock );
		return $mock->expects( $expect )->method( "on$hook" );
	}

	/**
	 * Unsets a hook
	 */
	protected function unhook( string $hook ) {
		$this->hookContainer->clear( $hook );
	}

	/**
	 * Ensure a value is a clean Message object
	 */
	protected function message( string|Message|null $key, array $params = [] ): ?Message {
		if ( $key === null ) {
			return null;
		}
		if ( $key instanceof MessageSpecifier ) {
			$params = $key->getParams();
			$key = $key->getKey();
		}
		return new Message( $key, $params,
			MediaWikiServices::getInstance()->getLanguageFactory()->getLanguage( 'en' ) );
	}

	/**
	 * Test two AuthenticationResponses for equality.  We don't want to use regular assertEquals
	 * because that recursively compares members, which leads to false negatives if e.g. Language
	 * caches are reset.
	 */
	private function assertResponseEquals(
		AuthenticationResponse $expected,
		AuthenticationResponse $actual,
		string $msg = ''
	) {
		foreach ( ( new ReflectionClass( $expected ) )->getProperties() as $prop ) {
			$name = $prop->getName();
			$usedMsg = ltrim( "$msg ($name)" );
			if ( $name === 'message' && $expected->message ) {
				$this->assertSame( $expected->message->__serialize(), $actual->message->__serialize(),
					$usedMsg );
			} else {
				$this->assertEquals( $expected->$name, $actual->$name, $usedMsg );
			}
		}
	}

	/**
	 * Initialize the AuthManagerConfig variable in $this->config
	 *
	 * Uses data from the various 'mocks' fields.
	 */
	protected function initializeConfig() {
		$config = [
			'preauth' => [],
			'primaryauth' => [],
			'secondaryauth' => [],
		];

		foreach ( [ 'preauth', 'primaryauth', 'secondaryauth' ] as $type ) {
			$key = $type . 'Mocks';
			foreach ( $this->$key as $mock ) {
				$config[$type][$mock->getUniqueId()] = [ 'factory' => static function () use ( $mock ) {
					return $mock;
				} ];
			}
		}

		$this->config->set( MainConfigNames::AuthManagerConfig, $config );
		$this->config->set( MainConfigNames::LanguageCode, 'en' );
		$this->config->set( MainConfigNames::NewUserLog, false );
		$this->config->set( MainConfigNames::RememberMe, RememberMeAuthenticationRequest::CHOOSE_REMEMBER );
		$this->config->set( MainConfigNames::TrxProfilerLimits, [
			'POST' => [],
			'PostSend-POST' => [],
		] );
		$this->config->set( MainConfigNames::WatchUserPageOnAccountCreation, true );
	}

	/**
	 * Initialize $this->manager
	 * @param bool $regen Force a call to $this->initializeConfig()
	 */
	protected function initializeManager( bool $regen = false ) {
		if ( $regen || !isset( $this->config ) ) {
			$this->config = new HashConfig();
		}
		if ( $regen || !isset( $this->request ) ) {
			$this->request = new FauxRequest();
		}

		$this->changeTagsStore ??= $this->getServiceContainer()->getChangeTagsStore();
		$this->objectFactory ??= new ObjectFactory( $this->createNoOpAbstractMock( ContainerInterface::class ) );
		$this->readOnlyMode ??= $this->getServiceContainer()->getReadOnlyMode();
		// Override BlockManager::checkHost. Formerly testAuthorizeCreateAccount_DNSBlacklist
		// required *.localhost to resolve as 127.0.0.1, but that is system-dependent.
		$this->blockManager ??= new class(
			new ServiceOptions(
				BlockManager::CONSTRUCTOR_OPTIONS,
				$this->getServiceContainer()->getMainConfig()
			),
			$this->getServiceContainer()->getUserFactory(),
			$this->getServiceContainer()->getUserIdentityUtils(),
			LoggerFactory::getInstance( 'BlockManager' ),
			$this->getServiceContainer()->getHookContainer(),
			$this->getServiceContainer()->getDatabaseBlockStore(),
			$this->getServiceContainer()->getBlockTargetFactory(),
			$this->getServiceContainer()->getProxyLookup()
		) extends BlockManager {
			protected function checkHost( $hostname ) {
				return '127.0.0.1';
			}
		};
		$this->watchlistManager ??= $this->getServiceContainer()->getWatchlistManager();
		$this->hookContainer ??= new HookContainer(
			new StaticHookRegistry( [], [], [] ),
			$this->objectFactory
		);
		$this->userNameUtils ??= $this->getServiceContainer()->getUserNameUtils();
		$this->loadBalancer ??= $this->getServiceContainer()->getDBLoadBalancer();
		$this->contentLanguage ??= $this->getServiceContainer()->getContentLanguage();
		$this->languageConverterFactory ??= $this->getServiceContainer()->getLanguageConverterFactory();
		$this->botPasswordStore ??= $this->getServiceContainer()->getBotPasswordStore();
		$this->userFactory ??= $this->getServiceContainer()->getUserFactory();
		$this->userIdentityLookup ??= $this->getServiceContainer()->getUserIdentityLookup();
		$this->userIdentityUtils ??= $this->getServiceContainer()->getUserIdentityUtils();
		$this->userOptionsManager ??= $this->getServiceContainer()->getUserOptionsManager();
		$this->objectCacheFactory ??= $this->getServiceContainer()->getObjectCacheFactory();
		$this->logger ??= new TestLogger();
		$this->notificationService ??= $this->getServiceContainer()->getNotificationService();
		$this->sessionManager ??= $this->getServiceContainer()->getSessionManager();

		if ( $regen || !$this->config->has( MainConfigNames::AuthManagerConfig ) ) {
			$this->initializeConfig();
		}

		$this->manager = new AuthManager(
			$this->request,
			$this->config,
			$this->changeTagsStore,
			$this->objectFactory,
			$this->objectCacheFactory,
			$this->hookContainer,
			$this->readOnlyMode,
			$this->userNameUtils,
			$this->blockManager,
			$this->watchlistManager,
			$this->loadBalancer,
			$this->contentLanguage,
			$this->languageConverterFactory,
			$this->botPasswordStore,
			$this->userFactory,
			$this->userIdentityLookup,
			$this->userIdentityUtils,
			$this->userOptionsManager,
			$this->notificationService,
			$this->sessionManager
		);
		$this->manager->setLogger( $this->logger );
		$this->managerPriv = TestingAccessWrapper::newFromObject( $this->manager );
	}

	/**
	 * Setup SessionManager with a mock session provider
	 * @param bool|null $canChangeUser If non-null, canChangeUser will be mocked to return this
	 * @param array $methods Additional methods to mock
	 */
	protected function getMockSessionProvider( ?bool $canChangeUser = null, array $methods = [] ): SessionProvider {
		if ( !isset( $this->config ) ) {
			$this->config = new HashConfig();
			$this->initializeConfig();
		}
		$this->config->set( MainConfigNames::ObjectCacheSessionExpiry, 100 );

		$methods[] = '__toString';
		$methods[] = 'describe';
		if ( $canChangeUser !== null ) {
			$methods[] = 'canChangeUser';
		}
		$provider = $this->getMockBuilder( DummySessionProvider::class )
			->onlyMethods( $methods )
			->getMock();
		$provider->method( '__toString' )
			->willReturn( 'MockSessionProvider' );
		$provider->method( 'describe' )
			->willReturn( 'MockSessionProvider sessions' );
		if ( $canChangeUser !== null ) {
			$provider->method( 'canChangeUser' )
				->willReturn( $canChangeUser );
		}
		$this->config->set( MainConfigNames::SessionProviders, [
			[ 'factory' => static function () use ( $provider ) {
				return $provider;
			} ],
		] );

		$manager = new SessionManager(
			$this->config,
			new NullLogger(),
			$this->getServiceContainer()->getCentralIdLookup(),
			$this->getServiceContainer()->getCentralIdLookupFactory()->getLocalLookup(),
			$this->getServiceContainer()->getHookContainer(),
			$this->getServiceContainer()->getObjectFactory(),
			$this->getServiceContainer()->getProxyLookup(),
			$this->getServiceContainer()->getUrlUtils(),
			$this->getServiceContainer()->getUserNameUtils(),
			$this->getServiceContainer()->getSessionStore()
		);
		TestingAccessWrapper::newFromObject( $manager )->getProvider( (string)$provider );

		$this->setService( 'SessionManager', $manager );

		if ( isset( $this->request ) ) {
			$manager->getSessionForRequest( $this->request );
		}

		return $provider;
	}

	public function testCanAuthenticateNow_False() {
		$this->initializeManager();
		$provider = $this->getMockSessionProvider( false );
		$this->assertFalse( $this->manager->canAuthenticateNow() );
	}

	public function testCanAuthenticateNow_True() {
		$this->initializeManager();
		$provider = $this->getMockSessionProvider( true );
		$this->assertTrue( $this->manager->canAuthenticateNow() );
	}

	public function testNormalizeUsername() {
		$mocks = [
			$this->createMock( AbstractPrimaryAuthenticationProvider::class ),
			$this->createMock( AbstractPrimaryAuthenticationProvider::class ),
			$this->createMock( AbstractPrimaryAuthenticationProvider::class ),
			$this->createMock( AbstractPrimaryAuthenticationProvider::class ),
		];
		foreach ( $mocks as $key => $mock ) {
			$mock->method( 'getUniqueId' )->willReturn( $key );
		}
		$mocks[0]->expects( $this->once() )->method( 'providerNormalizeUsername' )
			->with( $this->identicalTo( 'XYZ' ) )
			->willReturn( 'Foo' );
		$mocks[1]->expects( $this->once() )->method( 'providerNormalizeUsername' )
			->with( $this->identicalTo( 'XYZ' ) )
			->willReturn( 'Foo' );
		$mocks[2]->expects( $this->once() )->method( 'providerNormalizeUsername' )
			->with( $this->identicalTo( 'XYZ' ) )
			->willReturn( null );
		$mocks[3]->expects( $this->once() )->method( 'providerNormalizeUsername' )
			->with( $this->identicalTo( 'XYZ' ) )
			->willReturn( 'Bar!' );

		$this->primaryauthMocks = $mocks;

		$this->initializeManager();

		$this->assertSame( [ 'Foo', 'Bar!' ], $this->manager->normalizeUsername( 'XYZ' ) );
	}

	/**
	 * @dataProvider provideSecuritySensitiveOperationStatus
	 */
	public function testSecuritySensitiveOperationStatus( bool $mutableSession ) {
		$this->logger = new NullLogger();
		$user = $this->getTestSysop()->getUser();
		$provideUser = null;
		$reauth = $mutableSession ? AuthManager::SEC_REAUTH : AuthManager::SEC_FAIL;

		$provider = $this->getMockSessionProvider(
			$mutableSession, [ 'provideSessionInfo', 'allowSecuritySensitiveOperationIfCannotReauthenticate' ]
		);
		$provider->method( 'provideSessionInfo' )
			->willReturnCallback( static function () use ( $provider, &$provideUser ) {
				return new SessionInfo( SessionInfo::MIN_PRIORITY, [
					'provider' => $provider,
					'id' => DummySessionProvider::ID,
					'persisted' => true,
					'userInfo' => UserInfo::newFromUser( $provideUser, true )
				] );
			} );
		$allowIfCannotReauth = true;
		$provider->method( 'allowSecuritySensitiveOperationIfCannotReauthenticate' )
			->willReturnCallback( static function ( SessionBackend $session, WebRequest $request ) use ( &$allowIfCannotReauth ) {
				return $allowIfCannotReauth;
			} );
		$this->initializeManager();

		$this->config->set( MainConfigNames::ReauthenticateTime, [] );
		$provideUser = new User;
		$session = $provider->getManager()->getSessionForRequest( $this->request );
		$this->assertSame( 0, $session->getUser()->getId() );

		// Anonymous user => reauth
		$session->set( 'AuthManager:lastAuthId', 0 );
		$session->set( 'AuthManager:lastAuthTimestamps', [ 'foo' => time() - 5 ] );
		$this->assertSame( $reauth, $this->manager->securitySensitiveOperationStatus( 'foo' ) );

		$provideUser = $user;
		$session = $provider->getManager()->getSessionForRequest( $this->request );
		$this->assertSame( $user->getId(), $session->getUser()->getId() );

		if ( $mutableSession ) {
			// Error for no default (only gets thrown for non-anonymous user with a mutable session)
			$session->set( 'AuthManager:lastAuthId', $user->getId() + 1 );
			$session->set( 'AuthManager:lastAuthTimestamps', [ 'foo' => time() - 5 ] );
			try {
				$this->manager->securitySensitiveOperationStatus( 'foo' );
				$this->fail( 'Expected exception not thrown' );
			} catch ( UnexpectedValueException $ex ) {
				$this->assertSame( '$wgReauthenticateTime lacks a default', $ex->getMessage() );
			}

			$this->config->set( MainConfigNames::ReauthenticateTime, [
				'test' => 100,
				'test2' => -1,
				'default' => 10,
			] );

			// Mismatched user ID
			$session->set( 'AuthManager:lastAuthId', $user->getId() + 1 );
			$session->set(
				'AuthManager:lastAuthTimestamps',
				[ 'foo' => time() - 5, 'test' => time() - 5, 'test2' => time() - 5 ]
			);
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'foo' )
			);
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'test' )
			);
			$this->assertSame(
				AuthManager::SEC_OK,
				$this->manager->securitySensitiveOperationStatus( 'test2' )
			);

			// Missing time
			$session->set( 'AuthManager:lastAuthId', $user->getId() );
			$session->set( 'AuthManager:lastAuthTimestamps', null );
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'foo' )
			);
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'test' )
			);
			$this->assertSame(
				AuthManager::SEC_OK,
				$this->manager->securitySensitiveOperationStatus( 'test2' )
			);
			$session->set( 'AuthManager:lastAuthId', $user->getId() );
			$session->set( 'AuthManager:lastAuthTimestamps', [] );
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'foo' )
			);
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'test' )
			);
			$this->assertSame(
				AuthManager::SEC_OK,
				$this->manager->securitySensitiveOperationStatus( 'test2' )
			);

			// Recent enough to pass
			$session->set( 'AuthManager:lastAuthTimestamps', [ 'foo' => time() - 5 ] );
			$this->assertSame(
				AuthManager::SEC_OK,
				$this->manager->securitySensitiveOperationStatus( 'foo' )
			);

			// Not recent enough to pass
			$session->set(
				'AuthManager:lastAuthTimestamps',
				[ 'foo' => time() - 20, 'test' => time() - 20 ]
			);
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'foo' )
			);
			// But recent enough for the 'test' operation
			$this->assertSame(
				AuthManager::SEC_OK,
				$this->manager->securitySensitiveOperationStatus( 'test' )
			);

			// Sanity checks to make sure we are not reading the wrong field
			$session->set(
				'AuthManager:lastAuthTimestamps',
				[ 'foo' => time() - 20, 'test' => time() - 20000 ]
			);
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'test' )
			);
			$session->set(
				'AuthManager:lastAuthTimestamps',
				[ 'foo' => time() - 20 ]
			);
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'test' )
			);

			// Rolling window
			$this->config->set( MainConfigNames::ReauthenticateTime, [
				'default' => 10,
				'rolling' => [ 5, 60 ]
			] );
			// Recent enough to pass
			$session->set( 'AuthManager:lastAuthTimestamps', [ 'rolling' => time() - 3 ] );
			$this->assertSame(
				AuthManager::SEC_OK,
				$this->manager->securitySensitiveOperationStatus( 'rolling' )
			);
			// Not recent enough to pass
			$session->set( 'AuthManager:lastAuthTimestamps', [ 'rolling' => time() - 10 ] );
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'rolling' )
			);
			// Reauth not recent enough, but action recent enough
			$session->set( 'AuthManager:lastActionTimestamps', [ 'rolling' => time() - 3 ] );
			$this->assertSame(
				AuthManager::SEC_OK,
				$this->manager->securitySensitiveOperationStatus( 'rolling' )
			);
			// Reauth not recent enough and action not recent enough
			$session->set( 'AuthManager:lastActionTimestamps', [ 'rolling' => time() - 7 ] );
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'rolling' )
			);
			// Action recent enough, but reauth not recent enough
			$session->set( 'AuthManager:lastActionTimestamps', [ 'rolling' => time() - 3 ] );
			$session->set( 'AuthManager:lastAuthTimestamps', [ 'rolling' => time() - 65 ] );
			$this->assertSame(
				AuthManager::SEC_REAUTH,
				$this->manager->securitySensitiveOperationStatus( 'rolling' )
			);
			// Action not recent enough, but reauth recent enough
			$session->set( 'AuthManager:lastActionTimestamps', [ 'rolling' => time() - 65 ] );
			$session->set( 'AuthManager:lastAuthTimestamps', [ 'rolling' => time() - 3 ] );
			$this->assertSame(
				AuthManager::SEC_OK,
				$this->manager->securitySensitiveOperationStatus( 'rolling' )
			);

		} else {
			$allowIfCannotReauth = true;
			$this->assertEquals(
				AuthManager::SEC_OK,
				$this->manager->securitySensitiveOperationStatus( 'foo' )
			);

			$allowIfCannotReauth = false;
			$this->assertEquals(
				AuthManager::SEC_FAIL,
				$this->manager->securitySensitiveOperationStatus( 'foo' )
			);
		}

		// Test hook, all three possible values
		foreach ( [
			AuthManager::SEC_OK => AuthManager::SEC_OK,
			AuthManager::SEC_REAUTH => $reauth,
			AuthManager::SEC_FAIL => AuthManager::SEC_FAIL,
		] as $hook => $expect ) {
			$expectedTimeSinceAuthValues = [ 500, 10, PHP_INT_MAX ];
			$sessionId = $session->getId();
			$this->hook( 'SecuritySensitiveOperationStatus',
				SecuritySensitiveOperationStatusHook::class,
				$this->exactly( count( $expectedTimeSinceAuthValues ) )
			)
				->willReturnCallback( function (
					&$status, $operation, $session, $timeSinceAuth
				) use (
					$hook, $sessionId, $mutableSession, &$expectedTimeSinceAuthValues
				) {
					$expectedTimeSinceAuth = array_shift( $expectedTimeSinceAuthValues );
					$this->assertEquals( $sessionId, $session->getId() );
					if ( $mutableSession ) {
						$this->assertEqualsWithDelta( $expectedTimeSinceAuth, $timeSinceAuth, 2 );
					} else {
						$this->assertEquals( -1, $timeSinceAuth );
					}
					$status = $hook;
					return true;
				} );

			$session->set(
				'AuthManager:lastAuthTimestamps',
				[ 'test' => time() - 500, 'test2' => time() - 10 ]
			);
			$this->assertEquals(
				$expect,
				$this->manager->securitySensitiveOperationStatus( 'test' ),
				"hook $hook"
			);
			$this->assertEquals(
				$expect,
				$this->manager->securitySensitiveOperationStatus( 'test2' ),
				"hook $hook"
			);
			$this->assertEquals(
				$expect,
				$this->manager->securitySensitiveOperationStatus( 'test3' ),
				"hook $hook"
			);
			$this->unhook( 'SecuritySensitiveOperationStatus' );
		}
	}

	public static function provideSecuritySensitiveOperationStatus() {
		return [
			[ true ],
			[ false ],
		];
	}

	/**
	 * @dataProvider provideUserCanAuthenticate
	 */
	public function testUserCanAuthenticate( bool $primary1Can, bool $primary2Can, bool $expect ) {
		$userName = 'TestUserCanAuthenticate';
		$mock1 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock1->method( 'getUniqueId' )
			->willReturn( 'primary1' );
		$mock1->method( 'testUserCanAuthenticate' )
			->with( $userName )
			->willReturn( $primary1Can );
		$mock2 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock2->method( 'getUniqueId' )
			->willReturn( 'primary2' );
		$mock2->method( 'testUserCanAuthenticate' )
			->with( $userName )
			->willReturn( $primary2Can );
		$this->primaryauthMocks = [ $mock1, $mock2 ];

		$this->initializeManager( true );
		$this->assertSame( $expect, $this->manager->userCanAuthenticate( $userName ) );
	}

	public static function provideUserCanAuthenticate() {
		return [
			[ false, false, false ],
			[ true, false, true ],
			[ false, true, true ],
			[ true, true, true ],
		];
	}

	public function testRevokeAccessForUser() {
		$userName = 'TestRevokeAccessForUser';
		$this->initializeManager();

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )
			->willReturn( 'primary' );
		$mock->expects( $this->once() )->method( 'providerRevokeAccessForUser' )
			->with( $userName );
		$this->primaryauthMocks = [ $mock ];

		$this->initializeManager( true );
		$this->logger->setCollect( true );

		$this->manager->revokeAccessForUser( $userName );

		$this->assertSame( [
			[ LogLevel::INFO, 'Revoking access for {user}' ],
		], $this->logger->getBuffer() );
	}

	public function testProviderCreation() {
		$mocks = [
			'pre' => $this->createMock( AbstractPreAuthenticationProvider::class ),
			'primary' => $this->createMock( AbstractPrimaryAuthenticationProvider::class ),
			'secondary' => $this->createMock( AbstractSecondaryAuthenticationProvider::class ),
		];
		foreach ( $mocks as $key => $mock ) {
			$mock->method( 'getUniqueId' )->willReturn( $key );
			$mock->expects( $this->once() )->method( 'init' );
		}
		$this->preauthMocks = [ $mocks['pre'] ];
		$this->primaryauthMocks = [ $mocks['primary'] ];
		$this->secondaryauthMocks = [ $mocks['secondary'] ];

		// Normal operation
		$this->initializeManager();
		$this->assertSame(
			$mocks['primary'],
			$this->managerPriv->getAuthenticationProvider( 'primary' )
		);
		$this->assertSame(
			$mocks['secondary'],
			$this->managerPriv->getAuthenticationProvider( 'secondary' )
		);
		$this->assertSame(
			$mocks['pre'],
			$this->managerPriv->getAuthenticationProvider( 'pre' )
		);
		$this->assertSame(
			[ 'pre' => $mocks['pre'] ],
			$this->managerPriv->getPreAuthenticationProviders()
		);
		$this->assertSame(
			[ 'primary' => $mocks['primary'] ],
			$this->managerPriv->getPrimaryAuthenticationProviders()
		);
		$this->assertSame(
			[ 'secondary' => $mocks['secondary'] ],
			$this->managerPriv->getSecondaryAuthenticationProviders()
		);

		// Duplicate IDs
		$mock1 = $this->createMock( AbstractPreAuthenticationProvider::class );
		$mock2 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock1->method( 'getUniqueId' )->willReturn( 'X' );
		$mock2->method( 'getUniqueId' )->willReturn( 'X' );
		$this->preauthMocks = [ $mock1 ];
		$this->primaryauthMocks = [ $mock2 ];
		$this->secondaryauthMocks = [];
		$this->initializeManager( true );
		try {
			$this->managerPriv->getAuthenticationProvider( 'Y' );
			$this->fail( 'Expected exception not thrown' );
		} catch ( RuntimeException $ex ) {
			$class1 = get_class( $mock1 );
			$class2 = get_class( $mock2 );
			$this->assertSame(
				"Duplicate specifications for id X (classes $class2 and $class1)", $ex->getMessage()
			);
		}

		// Wrong classes
		$mock = $this->getMockForAbstractClass( AuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$class = get_class( $mock );
		$this->preauthMocks = [ $mock ];
		$this->primaryauthMocks = [];
		$this->secondaryauthMocks = [];
		$this->initializeManager( true );
		try {
			$this->managerPriv->getPreAuthenticationProviders();
			$this->fail( 'Expected exception not thrown' );
		} catch ( RuntimeException $ex ) {
			$this->assertSame(
				"Expected instance of MediaWiki\\Auth\\PreAuthenticationProvider, got $class",
				$ex->getMessage()
			);
		}
		$this->preauthMocks = [];
		$this->primaryauthMocks = [ $mock ];
		$this->secondaryauthMocks = [];
		$this->initializeManager( true );
		try {
			$this->managerPriv->getPrimaryAuthenticationProviders();
			$this->fail( 'Expected exception not thrown' );
		} catch ( RuntimeException $ex ) {
			$this->assertSame(
				"Expected instance of MediaWiki\\Auth\\PrimaryAuthenticationProvider, got $class",
				$ex->getMessage()
			);
		}
		$this->preauthMocks = [];
		$this->primaryauthMocks = [];
		$this->secondaryauthMocks = [ $mock ];
		$this->initializeManager( true );
		try {
			$this->managerPriv->getSecondaryAuthenticationProviders();
			$this->fail( 'Expected exception not thrown' );
		} catch ( RuntimeException $ex ) {
			$this->assertSame(
				"Expected instance of MediaWiki\\Auth\\SecondaryAuthenticationProvider, got $class",
				$ex->getMessage()
			);
		}

		// Sorting
		$mock1 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock2 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock3 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock1->method( 'getUniqueId' )->willReturn( 'A' );
		$mock2->method( 'getUniqueId' )->willReturn( 'B' );
		$mock3->method( 'getUniqueId' )->willReturn( 'C' );
		$this->preauthMocks = [];
		$this->primaryauthMocks = [ $mock1, $mock2, $mock3 ];
		$this->secondaryauthMocks = [];
		$this->initializeConfig();
		$config = $this->config->get( MainConfigNames::AuthManagerConfig );

		$this->initializeManager( false );
		$this->assertSame(
			[ 'A' => $mock1, 'B' => $mock2, 'C' => $mock3 ],
			$this->managerPriv->getPrimaryAuthenticationProviders()
		);

		$config['primaryauth']['A']['sort'] = 100;
		$config['primaryauth']['C']['sort'] = -1;
		$this->config->set( MainConfigNames::AuthManagerConfig, $config );
		$this->initializeManager( false );
		$this->assertSame(
			[ 'C' => $mock3, 'B' => $mock2, 'A' => $mock1 ],
			$this->managerPriv->getPrimaryAuthenticationProviders()
		);

		// filtering
		$mockPreAuth1 = $this->createMock( AbstractPreAuthenticationProvider::class );
		$mockPreAuth2 = $this->createMock( AbstractPreAuthenticationProvider::class );
		$mockPrimary1 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mockPrimary2 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mockSecondary1 = $this->createMock( AbstractSecondaryAuthenticationProvider::class );
		$mockSecondary2 = $this->createMock( AbstractSecondaryAuthenticationProvider::class );
		$mockPreAuth1->method( 'getUniqueId' )->willReturn( 'pre1' );
		$mockPreAuth2->method( 'getUniqueId' )->willReturn( 'pre2' );
		$mockPrimary1->method( 'getUniqueId' )->willReturn( 'primary1' );
		$mockPrimary2->method( 'getUniqueId' )->willReturn( 'primary2' );
		$mockSecondary1->method( 'getUniqueId' )->willReturn( 'secondary1' );
		$mockSecondary2->method( 'getUniqueId' )->willReturn( 'secondary2' );
		$this->preauthMocks = [ $mockPreAuth1, $mockPreAuth2 ];
		$this->primaryauthMocks = [ $mockPrimary1, $mockPrimary2 ];
		$this->secondaryauthMocks = [ $mockSecondary1, $mockSecondary2 ];
		$this->initializeConfig();
		$this->initializeManager( true );
		$this->hookContainer->register( 'AuthManagerFilterProviders', static function ( &$providers ) {
			unset( $providers['preauth']['pre1'] );
			$providers['primaryauth']['primary2'] = false;
			$providers['secondaryauth'] = [ 'secondary2' => true ];
		} );
		$this->assertSame( [ 'pre2' => $mockPreAuth2 ], $this->managerPriv->getPreAuthenticationProviders() );
		$this->assertSame( [ 'primary1' => $mockPrimary1 ], $this->managerPriv->getPrimaryAuthenticationProviders() );
		$this->assertSame( [ 'secondary2' => $mockSecondary2 ], $this->managerPriv->getSecondaryAuthenticationProviders() );
	}

	/**
	 * @dataProvider provideSetDefaultUserOptions
	 */
	public function testSetDefaultUserOptions(
		$contLang, $useContextLang, $expectedLang, $expectedVariant
	) {
		$this->setContentLang( $contLang );
		$this->initializeManager( true );
		$context = RequestContext::getMain();
		$reset = new ScopedCallback( [ $context, 'setLanguage' ], [ $context->getLanguage() ] );
		$context->setLanguage( 'de' );

		$user = User::newFromName( self::usernameForCreation() );
		$user->addToDatabase();
		$oldToken = $user->getToken();
		$this->managerPriv->setDefaultUserOptions( $user, $useContextLang );
		$user->saveSettings();
		$this->assertNotEquals( $oldToken, $user->getToken() );
		$this->assertSame(
			$expectedLang,
			$this->userOptionsManager->getOption( $user, 'language' )
		);
		$this->assertSame(
			$expectedVariant,
			$this->userOptionsManager->getOption( $user, 'variant' )
		);
	}

	public static function provideSetDefaultUserOptions() {
		return [
			[ 'zh', false, 'zh', 'zh' ],
			[ 'zh', true, 'de', 'zh' ],
			[ 'fr', true, 'de', 'fr' ],
		];
	}

	public function testBeginAuthentication_Immutable() {
		$this->initializeManager();

		// Immutable session
		$provider = $this->getMockSessionProvider( false );
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->never() );
		$this->request->getSession()->setSecret( AuthManager::AUTHN_STATE, 'test' );
		try {
			$this->manager->beginAuthentication( [], 'http://localhost/' );
			$this->fail( 'Expected exception not thrown' );
		} catch ( LogicException $ex ) {
			$this->assertSame( 'Authentication is not possible now', $ex->getMessage() );
		}
		$this->unhook( 'UserLoggedIn' );
		$this->assertNull( $this->request->getSession()->getSecret( AuthManager::AUTHN_STATE ) );
	}

	public function testBeginAuthentication_ValidateFails() {
		$this->initializeManager();

		// Request fails validate()
		$invalidReq = $this->getMockBuilder( AuthenticationRequest::class )
			->onlyMethods( [ 'validate' ] )
			->getMockForAbstractClass();
		$invalidReq->expects( $this->any() )
			->method( 'validate' )
			->willReturn( StatusValue::newFatal( 'invalid' ) );
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->never() );
		$this->logger->setCollect( true );
		$ret = $this->manager->beginAuthentication( [ $invalidReq ], 'http://localhost/' );
		$this->logger->setCollect( false );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'invalid', $ret->message->getKey() );
		$this->assertSame( [
			[ LogLevel::DEBUG, 'Login failed at AuthRequest validation' ],
		], $this->logger->getBuffer() );
		$this->unhook( 'UserLoggedIn' );
		$this->assertNull( $this->request->getSession()->getSecret( 'AuthManager::authnState' ) );
	}

	public function testBeginAuthentication_CreatedAccountAuthenticationRequest() {
		$this->initializeManager( true );
		$user = $this->getTestSysop()->getUser();
		$reqs = [
			new CreatedAccountAuthenticationRequest( $user->getId(), $user->getName() )
		];
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->never() );
		try {
			$this->manager->beginAuthentication( $reqs, 'http://localhost/' );
			$this->fail( 'Expected exception not thrown' );
		} catch ( LogicException $ex ) {
			$this->assertSame(
				'CreatedAccountAuthenticationRequests are only valid on the same AuthManager ' .
					'that created the account',
				$ex->getMessage()
			);
		}
		$this->unhook( 'UserLoggedIn' );

		$this->request->getSession()->clear();
		$this->request->getSession()->setSecret( AuthManager::AUTHN_STATE, 'test' );
		$this->managerPriv->createdAccountAuthenticationRequests = [ $reqs[0] ];
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->once() )
			->with( $this->userEqualTo( $user ) );
		$this->hook( 'AuthManagerLoginAuthenticateAudit',
			AuthManagerLoginAuthenticateAuditHook::class, $this->once() );
		$this->logger->clearBuffer();
		$this->logger->setCollect( true );
		$ret = $this->manager->beginAuthentication( $reqs, 'http://localhost/' );
		$this->logger->setCollect( false );
		$this->unhook( 'UserLoggedIn' );
		$this->unhook( 'AuthManagerLoginAuthenticateAudit' );
		$this->assertSame( AuthenticationResponse::PASS, $ret->status );
		$this->assertSame( $user->getName(), $ret->username );
		$this->assertSame( $user->getId(), $this->request->getSessionData( 'AuthManager:lastAuthId' ) );
		$this->assertSame( [], $this->request->getSessionData( 'AuthManager:lastAuthTimestamps' ) );
		$this->assertNull( $this->request->getSession()->getSecret( AuthManager::AUTHN_STATE ) );
		$this->assertSame( $user->getId(), $this->request->getSession()->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::INFO, 'Logging in {user} after account creation' ],
		], $this->logger->getBuffer() );
	}

	public function testCreateFromLogin() {
		$user = $this->getTestSysop()->getUser();
		$req1 = $this->getMockForAbstractClass( AuthenticationRequest::class );
		$req2 = $this->getMockForAbstractClass( AuthenticationRequest::class );
		$req3 = $this->getMockForAbstractClass( AuthenticationRequest::class );
		$userReq = new UsernameAuthenticationRequest;
		$userReq->username = 'UTDummy';

		$req1->returnToUrl = 'http://localhost/';
		$req2->returnToUrl = 'http://localhost/';
		$req3->returnToUrl = 'http://localhost/';
		$req3->username = 'UTDummy';
		$userReq->returnToUrl = 'http://localhost/';

		// Passing one into beginAuthentication(), and an immediate FAIL
		$primary = $this->getMockForAbstractClass( AbstractPrimaryAuthenticationProvider::class );
		$this->primaryauthMocks = [ $primary ];
		$this->initializeManager( true );
		$res = AuthenticationResponse::newFail( wfMessage( 'foo' ) );
		$res->createRequest = $req1;
		$primary->method( 'beginPrimaryAuthentication' )
			->willReturn( $res );
		$createReq = new CreateFromLoginAuthenticationRequest(
			null, [ $req2->getUniqueId() => $req2 ]
		);
		$this->logger->setCollect( true );
		$ret = $this->manager->beginAuthentication( [ $createReq ], 'http://localhost/' );
		$this->logger->setCollect( false );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertInstanceOf( CreateFromLoginAuthenticationRequest::class, $ret->createRequest );
		$this->assertSame( $req1, $ret->createRequest->createRequest );
		$this->assertEquals( [ $req2->getUniqueId() => $req2 ], $ret->createRequest->maybeLink );

		// UI, then FAIL in beginAuthentication()
		$primary = $this->getMockBuilder( AbstractPrimaryAuthenticationProvider::class )
			->onlyMethods( [ 'continuePrimaryAuthentication' ] )
			->getMockForAbstractClass();
		$this->primaryauthMocks = [ $primary ];
		$this->initializeManager( true );
		$primary->method( 'beginPrimaryAuthentication' )
			->willReturn( AuthenticationResponse::newUI( [ $req1 ], wfMessage( 'foo' ) ) );
		$res = AuthenticationResponse::newFail( wfMessage( 'foo' ) );
		$res->createRequest = $req2;
		$primary->method( 'continuePrimaryAuthentication' )
			->willReturn( $res );
		$this->logger->setCollect( true );
		$ret = $this->manager->beginAuthentication( [], 'http://localhost/' );
		$this->assertSame( AuthenticationResponse::UI, $ret->status );
		$ret = $this->manager->continueAuthentication( [] );
		$this->logger->setCollect( false );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertInstanceOf( CreateFromLoginAuthenticationRequest::class, $ret->createRequest );
		$this->assertSame( $req2, $ret->createRequest->createRequest );
		$this->assertEquals( [], $ret->createRequest->maybeLink );

		// Pass into beginAccountCreation(), see that maybeLink and createRequest get copied
		$primary = $this->getMockForAbstractClass( AbstractPrimaryAuthenticationProvider::class );
		$this->primaryauthMocks = [ $primary ];
		$this->initializeManager( true );
		$createReq = new CreateFromLoginAuthenticationRequest( $req3, [ $req2 ] );
		$createReq->returnToUrl = 'http://localhost/';
		$createReq->username = 'UTDummy';
		$res = AuthenticationResponse::newUI( [ $req1 ], wfMessage( 'foo' ) );
		$primary->method( 'beginPrimaryAccountCreation' )
			->with( $this->anything(), $this->anything(), [ $userReq, $createReq, $req3 ] )
			->willReturn( $res );
		$primary->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$this->logger->setCollect( true );
		$ret = $this->manager->beginAccountCreation(
			$user, [ $userReq, $createReq ], 'http://localhost/'
		);
		$this->logger->setCollect( false );
		$this->assertSame( AuthenticationResponse::UI, $ret->status );
		$state = $this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE );
		$this->assertNotNull( $state );
		$this->assertEquals( [ $userReq, $createReq, $req3 ], $state['reqs'] );
		$this->assertEquals( [ $req2 ], $state['maybeLink'] );
	}

	/**
	 * @dataProvider provideAuthentication
	 */
	public function testAuthentication(
		StatusValue $preResponse, $responses, $link = false, $classPrefix = null
	) {
		$this->initializeManager();
		$user = $this->getTestSysop()->getUser();
		$id = $user->getId();
		$name = $user->getName();
		$req = $this->getMockForAbstractClass( AuthenticationRequest::class );
		[ $primaryResponses, $secondaryResponses, $managerResponses ] = $responses( $this, $req, $name );

		// Set up lots of mocks...
		static $count = 0;
		$classPrefix ??= 'Authentication' . $count++;
		$req = new RememberMeAuthenticationRequest;
		$req->rememberMe = (bool)rand( 0, 1 );
		$mocks = [];
		foreach ( [ 'pre', 'primary', 'secondary' ] as $key ) {
			$class = ucfirst( $key ) . 'AuthenticationProvider';
			$mocks[$key] = $this->getMockBuilder( "MediaWiki\\Auth\\Abstract$class" )
				->setMockClassName( $classPrefix . "Abstract$class" )
				->getMock();
			$mocks[$key]->method( 'getUniqueId' )
				->willReturn( $key );
			$mocks[$key . '2'] = $this->createMock( "MediaWiki\\Auth\\Abstract$class" );
			$mocks[$key . '2']->method( 'getUniqueId' )
				->willReturn( $key . '2' );
			$mocks[$key . '3'] = $this->createMock( "MediaWiki\\Auth\\Abstract$class" );
			$mocks[$key . '3']->method( 'getUniqueId' )
				->willReturn( $key . '3' );
		}
		foreach ( $mocks as $mock ) {
			$mock->method( 'getAuthenticationRequests' )
				->willReturn( [] );
		}

		$mocks['pre']->expects( $this->once() )->method( 'testForAuthentication' )
			->willReturnCallback( function ( $reqs ) use ( $req, $preResponse ) {
				$this->assertContains( $req, $reqs );
				return $preResponse;
			} );

		$ct = count( $primaryResponses );
		$callback = function ( $reqs ) use ( $req, &$primaryResponses ) {
			$this->assertContains( $req, $reqs );
			return array_shift( $primaryResponses );
		};
		$mocks['primary']->expects( $this->exactly( min( 1, $ct ) ) )
			->method( 'beginPrimaryAuthentication' )
			->willReturnCallback( $callback );
		$mocks['primary']->expects( $this->exactly( max( 0, $ct - 1 ) ) )
			->method( 'continuePrimaryAuthentication' )
			->willReturnCallback( $callback );
		if ( $link ) {
			$mocks['primary']->method( 'accountCreationType' )
				->willReturn( PrimaryAuthenticationProvider::TYPE_LINK );
		}

		$ct = count( $secondaryResponses );
		$callback = function ( $user, $reqs ) use ( $id, $name, $req, &$secondaryResponses ) {
			$this->assertSame( $id, $user->getId() );
			$this->assertSame( $name, $user->getName() );
			$this->assertContains( $req, $reqs );
			return array_shift( $secondaryResponses );
		};
		$mocks['secondary']->expects( $this->exactly( min( 1, $ct ) ) )
			->method( 'beginSecondaryAuthentication' )
			->willReturnCallback( $callback );
		$mocks['secondary']->expects( $this->exactly( max( 0, $ct - 1 ) ) )
			->method( 'continueSecondaryAuthentication' )
			->willReturnCallback( $callback );

		$abstain = AuthenticationResponse::newAbstain();
		$mocks['pre2']->expects( $this->atMost( 1 ) )->method( 'testForAuthentication' )
			->willReturn( StatusValue::newGood() );
		$mocks['primary2']->expects( $this->atMost( 1 ) )->method( 'beginPrimaryAuthentication' )
				->willReturn( $abstain );
		$mocks['primary2']->expects( $this->never() )->method( 'continuePrimaryAuthentication' );
		$mocks['secondary2']->expects( $this->atMost( 1 ) )->method( 'beginSecondaryAuthentication' )
				->willReturn( $abstain );
		$mocks['secondary2']->expects( $this->never() )->method( 'continueSecondaryAuthentication' );
		$mocks['secondary3']->expects( $this->atMost( 1 ) )->method( 'beginSecondaryAuthentication' )
				->willReturn( $abstain );
		$mocks['secondary3']->expects( $this->never() )->method( 'continueSecondaryAuthentication' );

		$this->preauthMocks = [ $mocks['pre'], $mocks['pre2'] ];
		$this->primaryauthMocks = [ $mocks['primary'], $mocks['primary2'] ];
		$this->secondaryauthMocks = [
			$mocks['secondary3'], $mocks['secondary'], $mocks['secondary2'],
			// So linking happens
			new ConfirmLinkSecondaryAuthenticationProvider,
		];
		$this->initializeManager( true );
		$this->logger->setCollect( true );

		$constraint = $this->logicalOr(
			$this->identicalTo( AuthenticationResponse::PASS ),
			$this->identicalTo( AuthenticationResponse::FAIL )
		);
		$providers = array_filter(
			array_merge(
				$this->preauthMocks, $this->primaryauthMocks, $this->secondaryauthMocks
			),
			static fn ( $p ) => is_callable( [ $p, 'expects' ] )
		);
		$shouldInvokePostCalled = array_any(
			$managerResponses,
			static function ( $r ) {
				return $r instanceof AuthenticationResponse &&
					( $r->status === AuthenticationResponse::PASS ||
						$r->status === AuthenticationResponse::FAIL );
			}
		);
		foreach ( $providers as $p ) {
			if ( $shouldInvokePostCalled ) {
				$p->expects( $this->once() )->method( 'postAuthentication' )
					->willReturnCallback( function ( $userArg, $response ) use ( $user, $constraint, $p ) {
						if ( $userArg !== null ) {
							$this->assertInstanceOf( User::class, $userArg );
							$this->assertSame( $user->getName(), $userArg->getName() );
						}
						$this->assertInstanceOf( AuthenticationResponse::class, $response );
						$this->assertThat( $response->status, $constraint );
					} );
			} else {
				$p->expects( $this->never() )
					->method( 'postAuthentication' );
			}
		}

		$session = $this->request->getSession();
		$session->setRememberUser( !$req->rememberMe );

		foreach ( $managerResponses as $i => $response ) {
			$success = $response instanceof AuthenticationResponse &&
				$response->status === AuthenticationResponse::PASS;
			if ( $success ) {
				$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->once() )
					->with( $this->callback( static function ( $user ) use ( $id, $name ) {
						return $user->getId() === $id && $user->getName() === $name;
					} ) );
			} else {
				$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->never() );
			}
			if ( $success || (
					$response instanceof AuthenticationResponse &&
					$response->status === AuthenticationResponse::FAIL &&
					$response->message->getKey() !== 'authmanager-authn-not-in-progress' &&
					$response->message->getKey() !== 'authmanager-authn-no-primary'
				)
			) {
				$this->hook( 'AuthManagerLoginAuthenticateAudit',
					AuthManagerLoginAuthenticateAuditHook::class, $this->once() );
			} else {
				$this->hook( 'AuthManagerLoginAuthenticateAudit',
					AuthManagerLoginAuthenticateAuditHook::class, $this->never() );
			}

			try {
				if ( !$i ) {
					$ret = $this->manager->beginAuthentication( [ $req ], 'http://localhost/' );
				} else {
					$ret = $this->manager->continueAuthentication( [ $req ] );
				}
				if ( $response instanceof Exception ) {
					$this->fail( 'Expected exception not thrown', "Response $i" );
				}
			} catch ( Exception $ex ) {
				if ( !$response instanceof Exception ) {
					throw $ex;
				}
				$this->assertEquals(
					str_replace( '{classPrefix}', $classPrefix, $response->getMessage() ),
					$ex->getMessage(),
					"Response $i, exception"
				);
				$this->assertNull( $session->getSecret( AuthManager::AUTHN_STATE ),
					"Response $i, exception, session state" );
				$this->unhook( 'UserLoggedIn' );
				$this->unhook( 'AuthManagerLoginAuthenticateAudit' );
				return;
			}

			$this->unhook( 'UserLoggedIn' );
			$this->unhook( 'AuthManagerLoginAuthenticateAudit' );

			$this->assertSame( 'http://localhost/', $req->returnToUrl );

			$ret->message = $this->message( $ret->message );
			$this->assertResponseEquals( $response, $ret, "Response $i, response" );
			if ( $success ) {
				$this->assertSame( $id, $session->getUser()->getId(),
					"Response $i, authn" );
			} else {
				$this->assertSame( 0, $session->getUser()->getId(),
					"Response $i, authn" );
			}
			if ( $success || $response->status === AuthenticationResponse::FAIL ) {
				$this->assertNull( $session->getSecret( AuthManager::AUTHN_STATE ),
					"Response $i, session state" );
			} else {
				$this->assertNotNull( $session->getSecret( AuthManager::AUTHN_STATE ),
					"Response $i, session state" );
				foreach ( $ret->neededRequests as $neededReq ) {
					$this->assertEquals( AuthManager::ACTION_LOGIN, $neededReq->action,
						"Response $i, neededRequest action" );
				}
				$this->assertEquals(
					$ret->neededRequests,
					$this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN_CONTINUE ),
					"Response $i, continuation check"
				);
			}

			$state = $session->getSecret( AuthManager::AUTHN_STATE );
			$maybeLink = $state['maybeLink'] ?? [];
			if ( $link && $response->status === AuthenticationResponse::RESTART ) {
				$this->assertEquals(
					$response->createRequest->maybeLink,
					$maybeLink,
					"Response $i, maybeLink"
				);
			} else {
				$this->assertEquals( [], $maybeLink, "Response $i, maybeLink" );
			}
		}

		if ( $success ) {
			$this->assertSame( $req->rememberMe, $session->shouldRememberUser(),
				'rememberMe checkbox had effect' );
		} else {
			$this->assertNotSame( $req->rememberMe, $session->shouldRememberUser(),
				'rememberMe checkbox wasn\'t applied' );
		}
	}

	public static function provideAuthentication() {
		return [
			'Failure in pre-auth' => [
				StatusValue::newFatal( 'fail-from-pre' ),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					return [
						[],
						[],
						[
							AuthenticationResponse::newFail( $testCase->message( 'fail-from-pre' ) ),
							AuthenticationResponse::newFail(
								$testCase->message( 'authmanager-authn-not-in-progress' )
							),
						]
					];
				},
			],
			'Failure in primary' => [
				StatusValue::newGood(),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					$tmp = [
						AuthenticationResponse::newFail( $testCase->message( 'fail-from-primary' ) ),
					];
					return [
						$tmp,
						[],
						$tmp
					];
				},
			],
			'All primary abstain' => [
				StatusValue::newGood(),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					return [
						[
							AuthenticationResponse::newAbstain(),
						],
						[],
						[
							AuthenticationResponse::newFail( $testCase->message( 'authmanager-authn-no-primary' ) )
						]
					];
				},
			],
			'Primary UI, then redirect, then fail' => [
				StatusValue::newGood(),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					$tmp = [
						AuthenticationResponse::newUI( [ $req ], $testCase->message( '...' ) ),
						AuthenticationResponse::newRedirect( [ $req ], '/foo.html', [ 'foo' => 'bar' ] ),
						AuthenticationResponse::newFail( $testCase->message( 'fail-in-primary-continue' ) ),
					];
					return [
						$tmp,
						[],
						$tmp
					];
				},
			],
			'Primary redirect, then abstain' => [
				StatusValue::newGood(),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					$tmp = AuthenticationResponse::newRedirect(
						[ $req ], '/foo.html', [ 'foo' => 'bar' ]
					);
					return [
						[
							$tmp,
							AuthenticationResponse::newAbstain(),
						],
						[],
						[
							$tmp,
							new DomainException(
								'{classPrefix}AbstractPrimaryAuthenticationProvider::continuePrimaryAuthentication() returned ABSTAIN'
							)
						]
					];
				},
				'AuthenticationRedirect',
			],
			'Primary UI, then pass with no local user' => [
				StatusValue::newGood(),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					$rememberReq = new RememberMeAuthenticationRequest;
					$rememberReq->action = AuthManager::ACTION_LOGIN;

					$restartResponse = AuthenticationResponse::newRestart(
						$testCase->message( 'authmanager-authn-no-local-user' )
					);
					$restartResponse->neededRequests = [ $rememberReq ];
					$tmp = AuthenticationResponse::newUI( [ $req ], $testCase->message( '...' ) );
					return [
						[
							$tmp,
							AuthenticationResponse::newPass( null ),
						],
						[],
						[
							$tmp,
							$restartResponse,
						]
					];
				},
			],
			'Primary UI, then pass with no local user (link type)' => [
				StatusValue::newGood(),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					$rememberReq = new RememberMeAuthenticationRequest;
					$rememberReq->action = AuthManager::ACTION_LOGIN;

					$restartResponse2Pass = AuthenticationResponse::newPass( null );
					$restartResponse2Pass->linkRequest = $req;
					$restartResponse2 = AuthenticationResponse::newRestart(
						$testCase->message( 'authmanager-authn-no-local-user-link' )
					);
					$restartResponse2->createRequest = new CreateFromLoginAuthenticationRequest(
						null, [ $req->getUniqueId() => $req ]
					);
					$restartResponse2->createRequest->action = AuthManager::ACTION_LOGIN;
					$restartResponse2->neededRequests = [ $rememberReq, $restartResponse2->createRequest ];

					$tmp = AuthenticationResponse::newUI( [ $req ], $testCase->message( '...' ) );
					return [
						[
							$tmp,
							$restartResponse2Pass,
						],
						[],
						[
							$tmp,
							$restartResponse2,
						],
					];
				},
				true
			],
			'Primary pass with invalid username' => [
				StatusValue::newGood(),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					return [
						[
							AuthenticationResponse::newPass( '<>' ),
						],
						[],
						[
							new DomainException(
								'{classPrefix}AbstractPrimaryAuthenticationProvider returned an invalid username: <>'
							),
						]
					];
				},
				'AuthenticationInvalid',
			],
			'Secondary fail' => [
				StatusValue::newGood(),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					$tmp = [
						AuthenticationResponse::newFail( $testCase->message( 'fail-in-secondary' ) ),
					];
					return [
						[
							AuthenticationResponse::newPass( $userNamePlaceholder ),
						],
						$tmp,
						$tmp
					];
				},
			],
			'Secondary UI, then abstain' => [
				StatusValue::newGood(),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					$tmp = AuthenticationResponse::newUI( [ $req ], $testCase->message( '...' ) );
					return [
						[
							AuthenticationResponse::newPass( $userNamePlaceholder ),
						],
						[
							$tmp,
							AuthenticationResponse::newAbstain()
						],
						[
							$tmp,
							AuthenticationResponse::newPass( $userNamePlaceholder ),
						]
					];
				},
			],
			'Secondary pass' => [
				StatusValue::newGood(),
				static function ( $testCase, $req, $userNamePlaceholder ) {
					return [
						[
							AuthenticationResponse::newPass( $userNamePlaceholder ),
						],
						[
							AuthenticationResponse::newPass()
						],
						[
							AuthenticationResponse::newPass( $userNamePlaceholder ),
						]
					];
				},
			],
		];
	}

	public function testAuthentication_AuthManagerVerifyAuthentication() {
		$this->logger = new NullLogger();
		$this->initializeManager();

		$primaryConfig = [
			'getUniqueId' => 'primary',
			'testUserForCreation' => StatusValue::newGood(),
			'getAuthenticationRequests' => [],
			'beginPrimaryAuthentication' => AuthenticationResponse::newPass( 'UTDummy' ),
		];
		$secondaryConfig = [
			'getUniqueId' => 'secondary',
			'testUserForCreation' => StatusValue::newGood(),
			'getAuthenticationRequests' => [],
			'beginSecondaryAuthentication' => AuthenticationResponse::newAbstain(),
		];
		$updateManager = function () use ( &$primaryConfig, &$secondaryConfig ) {
			$primaryMock = $this->createConfiguredMock( AbstractPrimaryAuthenticationProvider::class, $primaryConfig );
			foreach ( [ 'beginPrimaryAuthentication', 'continuePrimaryAuthentication' ] as $method ) {
				$primaryMock->expects(
					array_key_exists( $method, $primaryConfig ) ? $this->once() : $this->never()
				)->method( $method );
			}
			$secondaryMock = $this->createConfiguredMock( AbstractSecondaryAuthenticationProvider::class, $secondaryConfig );
			foreach ( [ 'beginSecondaryAuthentication', 'continueSecondaryAuthentication' ] as $method ) {
				$secondaryMock->expects(
					array_key_exists( $method, $secondaryConfig ) ? $this->once() : $this->never()
				)->method( $method );
			}
			$this->primaryauthMocks = [ $primaryMock ];
			$this->secondaryauthMocks = [ $secondaryMock ];
			$this->initializeManager( true );
		};
		$req = new RememberMeAuthenticationRequest();
		$req->rememberMe = true;

		// Gets expected data
		$updateManager();
		$hook = $this->hook( 'AuthManagerVerifyAuthentication', AuthManagerVerifyAuthenticationHook::class, $this->once() );
		$hook->willReturnCallback( function ( $user, &$response, $authManager, $info ) {
			$this->assertSame( 'UTDummy', $user->getName() );
			$this->assertSame( AuthenticationResponse::PASS, $response->status );
			$this->assertSame( $this->manager, $authManager );
			$this->assertSame( AuthManager::ACTION_LOGIN, $info['action'] );
			$this->assertSame( 'primary', $info['primaryId'] );
		} );
		$response = $this->manager->beginAuthentication( [ $req ], 'http://localhost/' );
		$this->assertEquals( AuthenticationResponse::newPass( 'UTDummy' ), $response );
		$this->assertNotNull( $this->manager->getRequest()->getSession()->getUser() );
		$this->assertSame( 'UTDummy', $this->manager->getRequest()->getSession()->getUser()->getName() );
		$this->unhook( 'AuthManagerVerifyAuthentication' );

		// Will prevent login
		$updateManager();
		$hook = $this->hook( 'AuthManagerVerifyAuthentication', AuthManagerVerifyAuthenticationHook::class, $this->once() );
		$hook->willReturnCallback( static function ( $user, &$response, $authManager, $info ) {
			$response = AuthenticationResponse::newFail( wfMessage( 'hook-fail' ) );
			return false;
		} );
		$response = $this->manager->beginAuthentication( [ $req ], 'http://localhost/' );
		$this->assertEquals( AuthenticationResponse::newFail( wfMessage( 'hook-fail' ) ), $response );
		$this->assertTrue( $this->manager->getRequest()->getSession()->getUser()->isAnon() );
		$this->unhook( 'AuthManagerVerifyAuthentication' );

		// Will not allow invalid responses
		$updateManager();
		$hook = $this->hook( 'AuthManagerVerifyAuthentication', AuthManagerVerifyAuthenticationHook::class, $this->once() );
		$hook->willReturnCallback( static function ( $user, &$response, $authManager, $info ) {
			$response = 'invalid';
			return false;
		} );
		try {
			$this->manager->beginAuthentication( [ $req ], 'http://localhost/' );
			$this->fail( 'Expected exception not thrown' );
		} catch ( LogicException $ex ) {
			$this->assertSame( '$response must be an AuthenticationResponse', $ex->getMessage() );
		}
		$this->unhook( 'AuthManagerVerifyAuthentication' );

		$updateManager();
		$hook = $this->hook( 'AuthManagerVerifyAuthentication', AuthManagerVerifyAuthenticationHook::class, $this->once() );
		$hook->willReturnCallback( static function ( $user, &$response, $authManager, $info ) {
			$response = AuthenticationResponse::newPass( 'UTDummy' );
		} );
		try {
			$this->manager->beginAuthentication( [ $req ], 'http://localhost/' );
			$this->fail( 'Expected exception not thrown' );
		} catch ( LogicException $ex ) {
			$this->assertSame( 'AuthManagerVerifyAuthenticationHook must not modify the response unless it returns false', $ex->getMessage() );
		}
		$this->unhook( 'AuthManagerVerifyAuthentication' );

		$updateManager();
		$hook = $this->hook( 'AuthManagerVerifyAuthentication', AuthManagerVerifyAuthenticationHook::class, $this->once() );
		$hook->willReturn( false );
		try {
			$this->manager->beginAuthentication( [ $req ], 'http://localhost/' );
			$this->fail( 'Expected exception not thrown' );
		} catch ( LogicException $ex ) {
			$this->assertSame( 'AuthManagerVerifyAuthenticationHook must set the response to FAIL if it returns false', $ex->getMessage() );
		}
		$this->unhook( 'AuthManagerVerifyAuthentication' );

		// Will prevent restart
		$primaryConfig['beginPrimaryAuthentication'] = AuthenticationResponse::newPass( null );
		unset( $secondaryConfig['beginSecondaryAuthentication'] );
		$updateManager();
		$hook = $this->hook( 'AuthManagerVerifyAuthentication', AuthManagerVerifyAuthenticationHook::class, $this->once() );
		$hook->willReturnCallback( function ( $user, &$response, $authManager, $info ) {
			$this->assertSame( AuthenticationResponse::RESTART, $response->status );
			$response = AuthenticationResponse::newFail( wfMessage( 'hook-fail' ) );
			return false;
		} );
		$response = $this->manager->beginAuthentication( [ $req ], 'http://localhost/' );
		$this->assertEquals( AuthenticationResponse::newFail( wfMessage( 'hook-fail' ) ), $response );
		$this->assertTrue( $this->manager->getRequest()->getSession()->getUser()->isAnon() );
		$this->assertNull( $this->manager->getRequest()->getSession()->get( AuthManager::AUTHN_STATE ) );
		$this->unhook( 'AuthManagerVerifyAuthentication' );
	}

	public function testElevatedSecurityReauthentication() {
		$user1 = $this->getTestUser()->getUser();
		$user2 = $this->getTestUser( 'sysop' )->getUser();
		$session = RequestContext::getMain()->getRequest()->getSession();
		// prevent initializeManager() from detaching from the global request
		$this->request = $session->getRequest();
		$authResult = null;
		$loginWasInteractive = null;
		$mockPrimary = $this->getMockBuilder( PrimaryAuthenticationProvider::class )
			->onlyMethods( [ 'getUniqueId', 'getAuthenticationRequests', 'beginPrimaryAuthentication' ] )
			->addMethods( [ 'init' ] )
			->getMockForAbstractClass();
		$mockPrimary->expects( $this->any() )
			->method( 'getUniqueId' )
			->willReturn( 'primary' );
		$mockPrimary->expects( $this->any() )
			->method( 'getAuthenticationRequests' )
			->willReturn( [] );
		$mockPrimary->expects( $this->any() )
			->method( 'beginPrimaryAuthentication' )
			->willReturnCallback( function () use ( &$authResult, &$loginWasInteractive ) {
				if ( $loginWasInteractive === null ) {
					$this->manager->removeAuthenticationSessionData( AuthManager::LOGIN_WAS_INTERACTIVE );
				} else {
					$this->manager->setAuthenticationSessionData( AuthManager::LOGIN_WAS_INTERACTIVE, $loginWasInteractive );
				}
				return $authResult;
			} );
		$this->primaryauthMocks = [ $mockPrimary ];
		$this->logger = new TestLogger( false, static fn ( $message, $level ) =>
			in_array( $level, [ LogLevel::DEBUG, LogLevel::INFO ], true ) ? null : $message
		);
		$this->initializeManager();
		$this->config->set( MainConfigNames::ReauthenticateTime, [ 'default' => 100 ] );

		// normal authentication
		$session->setUser( new User() );
		$authResult = AuthenticationResponse::newPass( $user1->getName() );
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->once() )
			->with( $this->userEqualTo( $user1 ) );
		$this->hook(
			'AuthManagerLoginAuthenticateAudit',
			AuthManagerLoginAuthenticateAuditHook::class,
			$this->once()
		)
			->with( $this->anything(), $this->anything(), $this->anything(),
				$this->logicalNot( $this->arrayHasKey( 'securityLevel' ) ) );
		$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN );
		$secReq = AuthenticationRequest::getRequestByClass( $reqs,
			ElevatedSecurityAuthenticationRequest::class );
		$this->assertNull( $secReq );
		$this->assertNotNull( AuthenticationRequest::getRequestByClass( $reqs,
			RememberMeAuthenticationRequest::class ) );
		$res = $this->manager->beginAuthentication( $reqs, 'null:' );
		$this->assertEquals( AuthenticationResponse::PASS, $res->status );
		$this->assertTrue( $user1->equals( $session->getUser() ) );
		$this->assertEquals( AuthManager::SEC_REAUTH,
			$this->manager->securitySensitiveOperationStatus( 'op1' ) );

		// normal reauthentication
		$session->setUser( $user1 );
		$authResult = AuthenticationResponse::newPass( $user1->getName() );
		$this->unhook( 'UserLoggedIn' );
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->once() )
			->with( $this->userEqualTo( $user1 ) );
		$this->unhook( 'AuthManagerLoginAuthenticateAudit' );
		$this->hook(
			'AuthManagerLoginAuthenticateAudit',
			AuthManagerLoginAuthenticateAuditHook::class,
			$this->once()
		)
			->with( $this->anything(), $this->anything(), $this->anything(),
				$this->logicalNot( $this->arrayHasKey( 'securityLevel' ) ) );
		$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN );

		$secReq = AuthenticationRequest::getRequestByClass( $reqs,
			ElevatedSecurityAuthenticationRequest::class );
		$this->assertNull( $secReq );
		$this->assertNotNull( AuthenticationRequest::getRequestByClass( $reqs,
			RememberMeAuthenticationRequest::class ) );
		$res = $this->manager->beginAuthentication( $reqs, 'null:' );
		$this->assertEquals( AuthenticationResponse::PASS, $res->status );
		$this->assertTrue( $user1->equals( $session->getUser() ) );
		$this->assertEquals( AuthManager::SEC_REAUTH,
			$this->manager->securitySensitiveOperationStatus( 'op1' ) );

		// reauthentication as a different user
		$session->setUser( $user2 );
		$session->set( 'AuthManager:lastAuthId', $user2->getId() );
		$session->set( 'AuthManager:lastAuthTimestamps', [ 'op1' => time() ] );
		$this->assertEquals( AuthManager::SEC_OK,
			$this->manager->securitySensitiveOperationStatus( 'op1' ) );
		$authResult = AuthenticationResponse::newPass( $user1->getName() );
		$this->unhook( 'UserLoggedIn' );
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->once() )
			->with( $this->userEqualTo( $user1 ) );
		$this->unhook( 'AuthManagerLoginAuthenticateAudit' );
		$this->hook(
			'AuthManagerLoginAuthenticateAudit',
			AuthManagerLoginAuthenticateAuditHook::class,
			$this->once()
		)
			->with( $this->anything(), $this->anything(), $this->anything(),
				$this->logicalNot( $this->arrayHasKey( 'securityLevel' ) ) );
		$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN );
		$secReq = AuthenticationRequest::getRequestByClass( $reqs,
			ElevatedSecurityAuthenticationRequest::class );
		$this->assertNull( $secReq );
		$this->assertNotNull( AuthenticationRequest::getRequestByClass( $reqs,
			RememberMeAuthenticationRequest::class ) );
		$res = $this->manager->beginAuthentication( $reqs, 'null:' );
		$this->assertEquals( AuthenticationResponse::PASS, $res->status );
		$this->assertTrue( $user1->equals( $session->getUser() ) );
		$this->assertEquals( AuthManager::SEC_REAUTH,
			$this->manager->securitySensitiveOperationStatus( 'op1' ) );

		// elevated security, success
		$session->setUser( $user1 );
		$session->setRememberUser( false );
		$authResult = AuthenticationResponse::newPass( $user1->getName() );
		$this->unhook( 'UserLoggedIn' );
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->once() )
			->with( $this->userEqualTo( $user1 ) );
		$this->unhook( 'AuthManagerLoginAuthenticateAudit' );
		$this->hook(
			'AuthManagerLoginAuthenticateAudit',
			AuthManagerLoginAuthenticateAuditHook::class,
			$this->once()
		)
			->with( $this->anything(), $this->anything(), $this->anything(),
				$this->callback( static fn ( $options ) => ( $options['securityLevel'] ?? null ) === 'op1' )
			);
		$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN, null,
			[ 'securityLevel' => 'op1' ] );
		$secReq = AuthenticationRequest::getRequestByClass( $reqs,
			ElevatedSecurityAuthenticationRequest::class );
		$this->assertNotNull( $secReq );
		$this->assertNull( AuthenticationRequest::getRequestByClass( $reqs,
			RememberMeAuthenticationRequest::class ) );
		TestingAccessWrapper::newFromObject( $secReq )->validationStatus = StatusValue::newGood();
		$this->assertEquals( $user1->getId(), $secReq->userId );
		$this->assertEquals( 'op1', $secReq->securityLevel );
		$res = $this->manager->beginAuthentication( $reqs, 'null:' );
		$this->assertEquals( AuthenticationResponse::PASS, $res->status );
		$this->assertTrue( $user1->equals( $session->getUser() ) );
		$this->assertFalse( $session->shouldRememberUser() );
		$this->assertEquals( AuthManager::SEC_OK,
			$this->manager->securitySensitiveOperationStatus( 'op1' ) );

		// multiple security levels can coexist
		// also make sure reauth does not trample on the remember flag
		$session->setRememberUser( true );
		$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN, null,
			[ 'securityLevel' => 'op2' ] );
		$secReq = AuthenticationRequest::getRequestByClass( $reqs,
			ElevatedSecurityAuthenticationRequest::class );
		$this->assertNotNull( $secReq );
		TestingAccessWrapper::newFromObject( $secReq )->validationStatus = StatusValue::newGood();
		$this->unhook( 'UserLoggedIn' );
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->once() )
			->with( $this->userEqualTo( $user1 ) );
		$this->unhook( 'AuthManagerLoginAuthenticateAudit' );
		$this->hook(
			'AuthManagerLoginAuthenticateAudit',
			AuthManagerLoginAuthenticateAuditHook::class,
			$this->once()
		)
			->with( $this->anything(), $this->anything(), $this->anything(),
				$this->callback( static fn ( $options ) => ( $options['securityLevel'] ?? null ) === 'op2' )
			);
		$res = $this->manager->beginAuthentication( $reqs, 'null:' );
		$this->assertTrue( $session->shouldRememberUser() );
		$this->assertEquals( AuthenticationResponse::PASS, $res->status );
		$this->assertEquals( AuthManager::SEC_OK,
			$this->manager->securitySensitiveOperationStatus( 'op1' ) );
		$this->assertEquals( AuthManager::SEC_OK,
			$this->manager->securitySensitiveOperationStatus( 'op2' ) );

		// non-interactive logins don't count for reauthentication
		$loginWasInteractive = false;
		$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN, null,
			[ 'securityLevel' => 'op3' ] );
		$secReq = AuthenticationRequest::getRequestByClass( $reqs,
			ElevatedSecurityAuthenticationRequest::class );
		$this->assertNotNull( $secReq );
		TestingAccessWrapper::newFromObject( $secReq )->validationStatus = StatusValue::newGood();
		$this->unhook( 'UserLoggedIn' );
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->once() )
			->with( $this->userEqualTo( $user1 ) );
		$this->unhook( 'AuthManagerLoginAuthenticateAudit' );
		$this->hook(
			'AuthManagerLoginAuthenticateAudit',
			AuthManagerLoginAuthenticateAuditHook::class,
			$this->once()
		)
			->with( $this->anything(), $this->anything(), $this->anything(),
				$this->logicalNot( $this->arrayHasKey( 'securityLevel' ) )
			);
		$res = $this->manager->beginAuthentication( $reqs, 'null:' );
		$this->assertEquals( AuthenticationResponse::PASS, $res->status );
		$this->assertEquals( AuthManager::SEC_OK,
			$this->manager->securitySensitiveOperationStatus( 'op1' ) );
		$this->assertEquals( AuthManager::SEC_OK,
			$this->manager->securitySensitiveOperationStatus( 'op2' ) );
		$this->assertEquals( AuthManager::SEC_REAUTH,
			$this->manager->securitySensitiveOperationStatus( 'op3' ) );
		$loginWasInteractive = null;

		// error cases from here on
		$this->unhook( 'UserLoggedIn' );
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->never() );
		$this->unhook( 'AuthManagerLoginAuthenticateAudit' );

		// elevated security, no user
		$session->setUser( new User );
		$authResult = AuthenticationResponse::newPass( $user1->getName() );
		try {
			$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN, null,
				[ 'securityLevel' => 'op3' ] );
			$this->fail( 'getAuthenticationRequests did not throw on securityLevel + logged-out' );
		} catch ( InvalidArgumentException ) {
		}

		// elevated security, wrong action
		$session->setUser( $user1 );
		$authResult = AuthenticationResponse::newPass( $user1->getName() );
		try {
			$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_CREATE, null,
				[ 'securityLevel' => 'op3' ] );
			$this->fail( 'getAuthenticationRequests did not throw on securityLevel + wrong action' );
		} catch ( InvalidArgumentException ) {
		}

		// elevated security, no local user
		$session->setUser( $user1 );
		$authResult = AuthenticationResponse::newPass();
		$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN, null,
			[ 'securityLevel' => 'op4' ] );
		$secReq = AuthenticationRequest::getRequestByClass( $reqs,
			ElevatedSecurityAuthenticationRequest::class );
		$this->assertNotNull( $secReq );
		TestingAccessWrapper::newFromObject( $secReq )->validationStatus = StatusValue::newGood();
		$res = $this->manager->beginAuthentication( $reqs, 'null:' );
		$this->assertEquals( AuthenticationResponse::FAIL, $res->status );
		$this->assertEquals( 'authmanager-authn-reauth-switch', $res->message->getKey() );
		$this->assertEquals( AuthManager::SEC_REAUTH,
			$this->manager->securitySensitiveOperationStatus( 'op4' ) );

		// elevated security, no local account
		$session->setUser( $user1 );
		$authResult = AuthenticationResponse::newPass( 'NoSuchLocalUser' );
		$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN, null,
			[ 'securityLevel' => 'op5' ] );
		$secReq = AuthenticationRequest::getRequestByClass( $reqs,
			ElevatedSecurityAuthenticationRequest::class );
		$this->assertNotNull( $secReq );
		TestingAccessWrapper::newFromObject( $secReq )->validationStatus = StatusValue::newGood();
		$res = $this->manager->beginAuthentication( $reqs, 'null:' );
		$this->assertEquals( AuthenticationResponse::FAIL, $res->status );
		$this->assertEquals( 'authmanager-authn-reauth-switch', $res->message->getKey() );
		$this->assertEquals( AuthManager::SEC_REAUTH,
			$this->manager->securitySensitiveOperationStatus( 'op5' ) );

		// elevated security, wrong user
		$session->setUser( $user1 );
		$authResult = AuthenticationResponse::newPass( $user2->getName() );
		$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN, null,
			[ 'securityLevel' => 'op6' ] );
		$secReq = AuthenticationRequest::getRequestByClass( $reqs,
			ElevatedSecurityAuthenticationRequest::class );
		$this->assertNotNull( $secReq );
		TestingAccessWrapper::newFromObject( $secReq )->validationStatus = StatusValue::newGood();
		$res = $this->manager->beginAuthentication( $reqs, 'null:' );
		$this->assertEquals( AuthenticationResponse::FAIL, $res->status );
		$this->assertEquals( 'authmanager-authn-reauth-switch', $res->message->getKey() );
		$this->assertEquals( AuthManager::SEC_REAUTH,
			$this->manager->securitySensitiveOperationStatus( 'op6' ) );

		// reauth request validation error
		$session->setUser( $user1 );
		$authResult = AuthenticationResponse::newPass( $user1->getName() );
		$reqs = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN, null,
			[ 'securityLevel' => 'op6' ] );
		$secReq = AuthenticationRequest::getRequestByClass( $reqs,
			ElevatedSecurityAuthenticationRequest::class );
		$this->assertNotNull( $secReq );
		TestingAccessWrapper::newFromObject( $secReq )->validationStatus
			= StatusValue::newFatal( 'reauth-validation-error' );
		$res = $this->manager->beginAuthentication( $reqs, 'null:' );
		$this->assertEquals( AuthenticationResponse::FAIL, $res->status );
		$this->assertEquals( 'reauth-validation-error', $res->message->getKey() );
		$this->assertEquals( AuthManager::SEC_REAUTH,
			$this->manager->securitySensitiveOperationStatus( 'op6' ) );
	}

	/**
	 * @dataProvider provideUserExists
	 */
	public function testUserExists( bool $primary1Exists, bool $primary2Exists, bool $expect ) {
		$userName = 'TestUserExists';
		$mock1 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock1->method( 'getUniqueId' )
			->willReturn( 'primary1' );
		$mock1->method( 'testUserExists' )
			->with( $userName )
			->willReturn( $primary1Exists );
		$mock2 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock2->method( 'getUniqueId' )
			->willReturn( 'primary2' );
		$mock2->method( 'testUserExists' )
			->with( $userName )
			->willReturn( $primary2Exists );
		$this->primaryauthMocks = [ $mock1, $mock2 ];

		$this->initializeManager( true );
		$this->assertSame( $expect, $this->manager->userExists( $userName ) );
	}

	public static function provideUserExists() {
		return [
			[ false, false, false ],
			[ true, false, true ],
			[ false, true, true ],
			[ true, true, true ],
		];
	}

	/**
	 * @dataProvider provideAllowsAuthenticationDataChange
	 */
	public function testAllowsAuthenticationDataChange(
		callable $req,
		StatusValue $primaryReturn,
		StatusValue $secondaryReturn,
		Status $expect,
		array $expectedLogs = []
	) {
		$req = $req( $this );
		$mock1 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock1->method( 'getUniqueId' )->willReturn( '1' );
		$mock1->method( 'providerAllowsAuthenticationDataChange' )
			->with( $req )
			->willReturn( $primaryReturn );
		$mock2 = $this->createMock( AbstractSecondaryAuthenticationProvider::class );
		$mock2->method( 'getUniqueId' )->willReturn( '2' );
		$mock2->method( 'providerAllowsAuthenticationDataChange' )
			->with( $req )
			->willReturn( $secondaryReturn );

		$this->primaryauthMocks = [ $mock1 ];
		$this->secondaryauthMocks = [ $mock2 ];
		$this->initializeManager( true );
		$this->logger->setCollect( true );
		$actualStatus = $this->manager->allowsAuthenticationDataChange( $req );
		$this->assertEquals( $expect->isOK(), $actualStatus->isOK() );
		$this->assertStatusMessagesExactly( $expect, $actualStatus );
		$this->assertSame( $expectedLogs, $this->logger->getBuffer() );
	}

	public static function provideAllowsAuthenticationDataChange() {
		$req = static function ( $testCase ) {
			return $testCase->getMockForAbstractClass( AuthenticationRequest::class );
		};
		$invalidReq = static function ( $testCase ) {
			$invalidReq = $testCase->getMockBuilder( AuthenticationRequest::class )
				->onlyMethods( [ 'validate' ] )
				->getMockForAbstractClass();
			$invalidReq->expects( $testCase->any() )
				->method( 'validate' )
				->willReturn( StatusValue::newFatal( 'invalid' ) );
			return $invalidReq;
		};

		$ignored = Status::newGood( 'ignored' );
		$ignored->warning( 'authmanager-change-not-supported' );

		$okFromPrimary = StatusValue::newGood();
		$okFromPrimary->warning( 'warning-from-primary' );
		$okFromSecondary = StatusValue::newGood();
		$okFromSecondary->warning( 'warning-from-secondary' );

		$throttledMailPassword = StatusValue::newFatal( 'throttled-mailpassword' );

		return [
			[
				$invalidReq,
				StatusValue::newGood(),
				StatusValue::newGood(),
				Status::newFatal( 'invalid' ),
				[ [ LogLevel::DEBUG, 'Auth data change failed at AuthRequest validation' ] ],
			],
			[
				$req,
				StatusValue::newGood(),
				StatusValue::newGood(),
				Status::newGood(),
			],
			[
				$req,
				StatusValue::newGood(),
				StatusValue::newGood( 'ignore' ),
				Status::newGood(),
			],
			[
				$req,
				StatusValue::newGood( 'ignored' ),
				StatusValue::newGood(),
				Status::newGood(),
			],
			[
				$req,
				StatusValue::newGood( 'ignored' ),
				StatusValue::newGood( 'ignored' ),
				$ignored,
			],
			[
				$req,
				StatusValue::newFatal( 'fail from primary' ),
				StatusValue::newGood(),
				Status::newFatal( 'fail from primary' ),
			],
			[
				$req,
				$okFromPrimary,
				StatusValue::newGood(),
				Status::wrap( $okFromPrimary ),
			],
			[
				$req,
				StatusValue::newGood(),
				StatusValue::newFatal( 'fail from secondary' ),
				Status::newFatal( 'fail from secondary' ),
			],
			[
				$req,
				StatusValue::newGood(),
				$okFromSecondary,
				Status::wrap( $okFromSecondary ),
			],
			[
				$req,
				StatusValue::newGood(),
				$throttledMailPassword,
				Status::newGood( 'throttled-mailpassword' ),
			]
		];
	}

	public function testChangeAuthenticationData() {
		// Request fails validate()
		$invalidReq = $this->getMockBuilder( AuthenticationRequest::class )
			->onlyMethods( [ 'validate' ] )
			->getMockForAbstractClass();
		$invalidReq->expects( $this->any() )
			->method( 'validate' )
			->willReturn( StatusValue::newFatal( new RawMessage( 'invalid' ) ) );
		$invalidReq->username = 'Foo';
		$mock1 = $this->getMockForAbstractClass( PrimaryAuthenticationProvider::class );
		$mock1->expects( $this->any() )->method( 'getUniqueId' )->willReturn( '1' );
		$mock1->expects( $this->never() )->method( 'providerChangeAuthenticationData' );
		$this->primaryauthMocks = [ $mock1 ];
		$this->initializeManager( true );
		try {
			$this->manager->changeAuthenticationData( $invalidReq );
			$this->fail( 'Expected exception not thrown' );
		} catch ( LogicException $e ) {
			$this->assertEquals( "Invalid auth data submitted for change for 'Foo': invalid",
				$e->getMessage() );
		}

		// Successful change
		$req = $this->getMockForAbstractClass( AuthenticationRequest::class );
		$req->username = 'TestChangeAuthenticationData';

		$mock1 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock1->method( 'getUniqueId' )->willReturn( '1' );
		$mock1->expects( $this->once() )->method( 'providerChangeAuthenticationData' )
			->with( $req );
		$mock2 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock2->method( 'getUniqueId' )->willReturn( '2' );
		$mock2->expects( $this->once() )->method( 'providerChangeAuthenticationData' )
			->with( $req );

		$this->primaryauthMocks = [ $mock1, $mock2 ];
		$this->initializeManager( true );
		$this->logger->setCollect( true );
		$this->manager->changeAuthenticationData( $req );
		$this->assertSame( [
			[ LogLevel::INFO, 'Changing authentication data for {user} class {what}' ],
		], $this->logger->getBuffer() );
	}

	public function testCanCreateAccounts() {
		$types = [
			PrimaryAuthenticationProvider::TYPE_CREATE => true,
			PrimaryAuthenticationProvider::TYPE_LINK => true,
			PrimaryAuthenticationProvider::TYPE_NONE => false,
		];

		foreach ( $types as $type => $can ) {
			$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
			$mock->method( 'getUniqueId' )->willReturn( $type );
			$mock->method( 'accountCreationType' )
				->willReturn( $type );
			$this->primaryauthMocks = [ $mock ];
			$this->initializeManager( true );
			$this->assertSame( $can, $this->manager->canCreateAccounts(), $type );
		}
	}

	/**
	 * @covers \MediaWiki\Auth\AuthManager::probablyCanCreateAccount()
	 */
	public function testProbablyCanCreateAccount() {
		$this->setGroupPermissions( '*', 'createaccount', true );
		$this->initializeManager( true );
		$this->assertEquals(
			StatusValue::newGood(),
			$this->manager->probablyCanCreateAccount( new User )
		);
	}

	/**
	 * @covers \MediaWiki\Auth\AuthManager::definitelyCanCreateAccount()
	 */
	public function testDefinitelyCanCreateAccount() {
		$this->setGroupPermissions( '*', 'createaccount', true );
		$this->initializeManager( true );
		$this->assertEquals(
			StatusValue::newGood(),
			$this->manager->definitelyCanCreateAccount( new User )
		);
	}

	/**
	 * @covers \MediaWiki\Auth\AuthManager::definitelyCanCreateAccount()
	 */
	public function testDefinitelyCanCreateAccount_ipBlocked() {
		$this->getServiceContainer()->getDatabaseBlockStore()
			->insertBlockWithParams( [
				'address' => RequestContext::getMain()->getRequest()->getIP(),
				'by' => $this->getTestSysop()->getUser(),
				'reason' => __METHOD__,
				'expiry' => 'infinity',
				'createAccount' => true,
			] );
		$this->setGroupPermissions( '*', 'createaccount', true );
		$this->initializeManager( true );

		$this->assertStatusGood( $this->manager->probablyCanCreateAccount( new User ) );
		$this->assertStatusError(
			'blockedtext',
			$this->manager->definitelyCanCreateAccount( new User )
		);
	}

	/**
	 * @covers \MediaWiki\Auth\AuthManager::authorizeCreateAccount()
	 */
	public function testAuthorizeCreateAccount_anon() {
		$this->setGroupPermissions( '*', 'createaccount', true );
		$this->initializeManager( true );
		$this->assertEquals(
			StatusValue::newGood(),
			$this->manager->authorizeCreateAccount( new User )
		);
	}

	/**
	 * @covers \MediaWiki\Auth\AuthManager::authorizeCreateAccount()
	 */
	public function testAuthorizeCreateAccount_anonNotAllowed() {
		$this->setGroupPermissions( '*', 'createaccount', false );
		$this->initializeManager( true );
		$status = $this->manager->authorizeCreateAccount( new User );
		$this->assertStatusError( 'badaccess-groups', $status );
	}

	/**
	 * @covers \MediaWiki\Auth\AuthManager::authorizeCreateAccount()
	 */
	public function testAuthorizeCreateAccount_readOnly() {
		$this->initializeManager( true );
		$readOnlyMode = $this->getServiceContainer()->getReadOnlyMode();
		$readOnlyMode->setReason( 'Because' );
		$this->assertEquals(
			StatusValue::newFatal( 'readonlytext', 'Because' ),
			$this->manager->authorizeCreateAccount( new User )
		);
		$readOnlyMode->setReason( false );
	}

	/**
	 * @covers \MediaWiki\Auth\AuthManager::authorizeCreateAccount()
	 * @covers \MediaWiki\Permissions\PermissionManager::checkUserBlock()
	 */
	public function testAuthorizeCreateAccount_blocked() {
		$this->initializeManager( true );

		$user = User::newFromName( 'UTBlockee' );
		if ( !$user->isRegistered() ) {
			$user->addToDatabase();
			TestUser::setPasswordForUser( $user, 'UTBlockeePassword' );
			$user->saveSettings();
		}
		$this->getServiceContainer()->getDatabaseBlockStore()
			->insertBlockWithParams( [
				'address' => $user,
				'by' => $this->getTestSysop()->getUser(),
				'reason' => __METHOD__,
				'expiry' => time() + 100500,
				'createAccount' => true,
			] );
		$this->resetServices();
		$this->initializeManager( true );
		$status = $this->manager->authorizeCreateAccount( $user );
		$this->assertStatusError( 'blockedtext', $status );
	}

	public function testContinueAuthentication() {
		// most tests for this are in testAuthentication()
		$this->initializeManager();

		$session = [
			'reqs' => [],
			'providerIds' => [ 'preauth' => [], 'primaryauth' => [], 'secondaryauth' => [] ],
			'returnToUrl' => 'http://localhost/',
			'guessUserName' => null,
			'primary' => null,
			'primaryResponse' => null,
			'secondary' => [],
			'maybeLink' => [],
			'continueRequests' => [],
		];

		// Request fails validate()
		$invalidReq = $this->getMockBuilder( AuthenticationRequest::class )
			->onlyMethods( [ 'validate' ] )
			->getMockForAbstractClass();
		$invalidReq->expects( $this->any() )
			->method( 'validate' )
			->willReturn( StatusValue::newFatal( 'invalid' ) );
		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->never() );
		$this->initializeManager();
		$this->logger->setCollect( true );
		$this->request->getSession()->setSecret( 'AuthManager::authnState',
			[ 'continueRequests' => [ $invalidReq ] ] + $session );
		$ret = $this->manager->continueAuthentication( [ $invalidReq ] );
		$this->logger->setCollect( false );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'invalid', $ret->message->getKey() );
		$this->assertSame( [ [ LogLevel::DEBUG, 'Login failed at AuthRequest validation' ] ],
			$this->logger->getBuffer() );
		$this->assertNull( $this->request->getSession()->getSecret( 'AuthManager::authnState' ) );
	}

	/**
	 * @covers \MediaWiki\Auth\AuthManager::authorizeCreateAccount()
	 * @covers \MediaWiki\Permissions\PermissionManager::checkUserBlock()
	 */
	public function testAuthorizeCreateAccount_ipBlocked() {
		$this->setGroupPermissions( '*', 'createaccount', true );
		$this->initializeManager( true );
		$this->getServiceContainer()->getDatabaseBlockStore()
			->insertBlockWithParams( [
				'address' => '127.0.0.0/24',
				'by' => $this->getTestSysop()->getUser(),
				'reason' => __METHOD__,
				'expiry' => time() + 100500,
				'createAccount' => true,
				'sitewide' => false,
			] );
		$status = $this->manager->authorizeCreateAccount( new User );
		$this->assertStatusError( 'blockedtext-partial', $status );
	}

	/**
	 * @covers \MediaWiki\Auth\AuthManager::authorizeCreateAccount()
	 */
	public function testAuthorizeCreateAccount_DNSBlacklist() {
		$this->overrideConfigValues( [
			MainConfigNames::EnableDnsBlacklist => true,
			MainConfigNames::DnsBlacklistUrls => [
				'localhost',
			],
			MainConfigNames::ProxyWhitelist => [],
		] );
		unset( $this->blockManager );
		$this->initializeManager( true );

		$status = $this->manager->authorizeCreateAccount( new User );
		$this->assertStatusError( 'sorbs_create_account_reason', $status );

		$this->overrideConfigValue( MainConfigNames::ProxyWhitelist, [ '127.0.0.1' ] );
		unset( $this->blockManager );
		$this->initializeManager( true );
		$status = $this->manager->authorizeCreateAccount( new User );
		$this->assertStatusGood( $status );

		unset( $this->blockManager );
	}

	/**
	 * @covers \MediaWiki\Auth\AuthManager::authorizeCreateAccount()
	 * @covers \MediaWiki\Permissions\PermissionManager::checkUserBlock()
	 */
	public function testAuthorizeCreateAccount_ipIsBlockedByUserNot() {
		$this->initializeManager( true );

		$user = User::newFromName( 'UTBlockee' );
		if ( !$user->isRegistered() ) {
			$user->addToDatabase();
			TestUser::setPasswordForUser( $user, 'UTBlockeePassword' );
			$user->saveSettings();
		}
		$blockStore = $this->getServiceContainer()->getDatabaseBlockStore();
		$blockStore->insertBlockWithParams( [
			'targetUser' => $user,
			'by' => $this->getTestSysop()->getUser(),
			'reason' => __METHOD__,
			'expiry' => time() + 100500,
			'createAccount' => false,
		] );

		$blockStore->insertBlockWithParams( [
			'address' => '127.0.0.0/24',
			'by' => $this->getTestSysop()->getUser(),
			'reason' => __METHOD__,
			'expiry' => time() + 100500,
			'createAccount' => true,
			'sitewide' => false,
		] );

		$this->resetServices();
		$this->initializeManager( true );
		$status = $this->manager->authorizeCreateAccount( $user );
		$this->assertStatusError( 'blockedtext-partial', $status );
	}

	private static function usernameForCreation( string $uniq = '' ): string {
		$i = 0;
		do {
			$username = "UTAuthManagerTestAccountCreation" . $uniq . ++$i;
		} while ( User::newFromName( $username )->isRegistered() );
		return $username;
	}

	public function testCanCreateAccount() {
		$username = self::usernameForCreation();
		$this->initializeManager();

		$this->assertEquals(
			Status::newFatal( 'authmanager-create-disabled' ),
			$this->manager->canCreateAccount( $username )
		);

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( true );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );
		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );

		$this->assertEquals(
			Status::newFatal( 'userexists' ),
			$this->manager->canCreateAccount( $username )
		);

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( false );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );
		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );

		$this->assertEquals(
			Status::newFatal( 'noname' ),
			$this->manager->canCreateAccount( $username . '<>' )
		);

		$existingUserName = $this->getTestSysop()->getUserIdentity()->getName();
		$this->assertEquals(
			Status::newFatal( 'userexists' ),
			$this->manager->canCreateAccount( $existingUserName )
		);

		$this->assertEquals(
			Status::newGood(),
			$this->manager->canCreateAccount( $username )
		);

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( false );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newFatal( 'fail' ) );
		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );

		$this->assertEquals(
			Status::newFatal( 'fail' ),
			$this->manager->canCreateAccount( $username )
		);
	}

	public function testBeginAccountCreation() {
		$creator = $this->getTestSysop()->getUser();
		$userReq = new UsernameAuthenticationRequest;
		$this->logger = new TestLogger( false, static function ( $message, $level ) {
			return $level === LogLevel::DEBUG ? null : $message;
		} );
		$this->initializeManager();

		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE, 'test' );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		try {
			$this->manager->beginAccountCreation(
				$creator, [], 'http://localhost/'
			);
			$this->fail( 'Expected exception not thrown' );
		} catch ( LogicException $ex ) {
			$this->assertEquals( 'Account creation is not possible', $ex->getMessage() );
		}
		$this->unhook( 'LocalUserCreated' );
		$this->assertNull(
			$this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE )
		);

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( true );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );
		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );

		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->beginAccountCreation( $creator, [], 'http://localhost/' );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'noname', $ret->message->getKey() );

		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$userReq->username = self::usernameForCreation();
		$userReq2 = new UsernameAuthenticationRequest;
		$userReq2->username = $userReq->username . 'X';
		$ret = $this->manager->beginAccountCreation(
			$creator, [ $userReq, $userReq2 ], 'http://localhost/'
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'noname', $ret->message->getKey() );

		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$readOnlyMode = $this->getServiceContainer()->getReadOnlyMode();
		$readOnlyMode->setReason( 'Because' );
		$userReq->username = self::usernameForCreation();
		$ret = $this->manager->beginAccountCreation( $creator, [ $userReq ], 'http://localhost/' );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'readonlytext', $ret->message->getKey() );
		$this->assertSame( [ 'Because' ], $ret->message->getParams() );
		$readOnlyMode->setReason( false );

		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$userReq->username = self::usernameForCreation();
		$ret = $this->manager->beginAccountCreation( $creator, [ $userReq ], 'http://localhost/' );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'userexists', $ret->message->getKey() );

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( false );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newFatal( 'fail' ) );
		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );

		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$userReq->username = self::usernameForCreation();
		$ret = $this->manager->beginAccountCreation( $creator, [ $userReq ], 'http://localhost/' );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'fail', $ret->message->getKey() );

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( false );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );
		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );

		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$userReq->username = self::usernameForCreation() . '<>';
		$ret = $this->manager->beginAccountCreation( $creator, [ $userReq ], 'http://localhost/' );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'noname', $ret->message->getKey() );

		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$userReq->username = $creator->getName();
		$ret = $this->manager->beginAccountCreation( $creator, [ $userReq ], 'http://localhost/' );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'userexists', $ret->message->getKey() );

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( false );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );
		$mock->method( 'testForAccountCreation' )
			->willReturn( StatusValue::newFatal( 'fail' ) );
		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );

		$req = $this->getMockBuilder( UserDataAuthenticationRequest::class )
			->onlyMethods( [ 'populateUser' ] )
			->getMock();
		$req->method( 'populateUser' )
			->willReturn( StatusValue::newFatal( 'populatefail' ) );
		$userReq->username = self::usernameForCreation();
		$ret = $this->manager->beginAccountCreation(
			$creator, [ $userReq, $req ], 'http://localhost/'
		);
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'populatefail', $ret->message->getKey() );

		$req = new UserDataAuthenticationRequest;
		$userReq->username = self::usernameForCreation();

		$ret = $this->manager->beginAccountCreation(
			$creator, [ $userReq, $req ], 'http://localhost/'
		);
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'fail', $ret->message->getKey() );

		$this->manager->beginAccountCreation(
			User::newFromName( $userReq->username ), [ $userReq, $req ], 'http://localhost/'
		);
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'fail', $ret->message->getKey() );
	}

	public function testContinueAccountCreation() {
		$creator = $this->getTestSysop()->getUser();
		$username = self::usernameForCreation();
		$this->logger = new TestLogger( false, static function ( $message, $level ) {
			return $level === LogLevel::DEBUG ? null : $message;
		} );
		$this->initializeManager();

		$session = [
			'userid' => 0,
			'username' => $username,
			'creatorid' => 0,
			'creatorname' => $username,
			'reqs' => [],
			'providerIds' => [ 'preauth' => [], 'primaryauth' => [], 'secondaryauth' => [] ],
			'returnToUrl' => 'http://localhost/',
			'primary' => null,
			'primaryResponse' => null,
			'secondary' => [],
			'ranPreTests' => true,
		];

		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		try {
			$this->manager->continueAccountCreation( [] );
			$this->fail( 'Expected exception not thrown' );
		} catch ( LogicException $ex ) {
			$this->assertEquals( 'Account creation is not possible', $ex->getMessage() );
		}
		$this->unhook( 'LocalUserCreated' );

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( false );
		$mock->method( 'beginPrimaryAccountCreation' )
			->willReturn( AuthenticationResponse::newFail( $this->message( 'fail' ) ) );
		$this->primaryauthMocks = [ $mock ];
		$session['providerIds']['primaryauth'][] = 'X';
		$this->initializeManager( true );

		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE, null );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->continueAccountCreation( [] );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'authmanager-create-not-in-progress', $ret->message->getKey() );

		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE,
			[ 'username' => "$username<>" ] + $session );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->continueAccountCreation( [] );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'noname', $ret->message->getKey() );
		$this->assertNull(
			$this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE )
		);

		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE, $session );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$cache = $this->objectCacheFactory->getLocalClusterInstance();
		$lock = $cache->getScopedLock( $cache->makeGlobalKey( 'account', md5( $username ) ) );
		$this->assertNotNull( $lock );
		$ret = $this->manager->continueAccountCreation( [] );
		unset( $lock );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'usernameinprogress', $ret->message->getKey() );
		// This error shouldn't remove the existing session, because the
		// raced-with process "owns" it.
		$this->assertSame(
			$session, $this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE )
		);

		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE,
			[ 'username' => $creator->getName() ] + $session );
		$readOnlyMode = $this->getServiceContainer()->getReadOnlyMode();
		$readOnlyMode->setReason( 'Because' );
		$ret = $this->manager->continueAccountCreation( [] );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'readonlytext', $ret->message->getKey() );
		$this->assertSame( [ 'Because' ], $ret->message->getParams() );
		$readOnlyMode->setReason( false );

		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE,
			[ 'username' => $creator->getName() ] + $session );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->continueAccountCreation( [] );
		$this->unhook( 'LocalUserCreated' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'userexists', $ret->message->getKey() );
		$this->assertNull(
			$this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE )
		);

		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE,
			[ 'userid' => $creator->getId() ] + $session );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		try {
			$ret = $this->manager->continueAccountCreation( [] );
			$this->fail( 'Expected exception not thrown' );
		} catch ( UnexpectedValueException $ex ) {
			$this->assertEquals( "User \"{$username}\" should exist now, but doesn't!", $ex->getMessage() );
		}
		$this->unhook( 'LocalUserCreated' );
		$this->assertNull(
			$this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE )
		);

		$id = $creator->getId();
		$name = $creator->getName();
		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE,
			[ 'username' => $name, 'userid' => $id + 1 ] + $session );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		try {
			$ret = $this->manager->continueAccountCreation( [] );
			$this->fail( 'Expected exception not thrown' );
		} catch ( UnexpectedValueException $ex ) {
			$this->assertEquals(
				"User \"{$name}\" exists, but ID $id !== " . ( $id + 1 ) . '!', $ex->getMessage()
			);
		}
		$this->unhook( 'LocalUserCreated' );
		$this->assertNull(
			$this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE )
		);

		$req = $this->getMockBuilder( UserDataAuthenticationRequest::class )
			->onlyMethods( [ 'populateUser' ] )
			->getMock();
		$req->method( 'populateUser' )
			->willReturn( StatusValue::newFatal( 'populatefail' ) );
		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE,
			[ 'reqs' => [ $req ] ] + $session );
		$ret = $this->manager->continueAccountCreation( [] );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'populatefail', $ret->message->getKey() );
		$this->assertNull(
			$this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE )
		);

		// Request fails validate()
		$invalidReq = $this->getMockBuilder( AuthenticationRequest::class )
			->onlyMethods( [ 'validate' ] )
			->getMockForAbstractClass();
		$invalidReq->expects( $this->any() )
			->method( 'validate' )
			->willReturn( StatusValue::newFatal( 'invalid' ) );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE,
			[ 'reqs' => [ $invalidReq ] ] + $session );
		$ret = $this->manager->continueAccountCreation( [ $invalidReq ] );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'invalid', $ret->message->getKey() );
		$this->assertNull(
			$this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE )
		);
	}

	/**
	 * @dataProvider provideAccountCreation
	 */
	public function testAccountCreation(
		StatusValue $preTest, $primaryTest, $secondaryTest,
		$responses, $classPrefix = null
	) {
		$creator = $this->getTestSysop()->getUser();
		$username = self::usernameForCreation();

		$this->initializeManager();
		$req = $this->getMockForAbstractClass( AuthenticationRequest::class );
		[ $primaryResponses, $secondaryResponses, $managerResponses ] = $responses( $this, $req );

		// Set up lots of mocks...
		static $count = 0;
		$classPrefix ??= 'AccountCreation' . $count++;
		$mocks = [];
		foreach ( [ 'pre', 'primary', 'secondary' ] as $key ) {
			$class = ucfirst( $key ) . 'AuthenticationProvider';
			$mocks[$key] = $this->getMockBuilder( "MediaWiki\\Auth\\Abstract$class" )
				->setMockClassName( $classPrefix . "Abstract$class" )
				->getMock();
			$mocks[$key]->method( 'getUniqueId' )
				->willReturn( $key );
			$mocks[$key]->method( 'testUserForCreation' )
				->willReturn( StatusValue::newGood() );
			$mocks[$key]->method( 'testForAccountCreation' )
				->willReturnCallback(
					function ( $user, $creatorIn, $reqs )
						use ( $username, $creator, $req, $key, $preTest, $primaryTest, $secondaryTest )
					{
						$this->assertSame( $username, $user->getName() );
						$this->assertSame( $creator->getId(), $creatorIn->getId() );
						$this->assertSame( $creator->getName(), $creatorIn->getName() );
						$foundReq = false;
						foreach ( $reqs as $r ) {
							$this->assertSame( $username, $r->username );
							$foundReq = $foundReq || get_class( $r ) === get_class( $req );
						}
						$this->assertTrue( $foundReq, '$reqs contains $req' );
						if ( $key === 'pre' ) {
							return $preTest;
						}
						if ( $key === 'primary' ) {
							return $primaryTest;
						}
						return $secondaryTest;
					}
				);

			for ( $i = 2; $i <= 3; $i++ ) {
				$mocks[$key . $i] = $this->createMock( "MediaWiki\\Auth\\Abstract$class" );
				$mocks[$key . $i]->method( 'getUniqueId' )
					->willReturn( $key . $i );
				$mocks[$key . $i]->method( 'testUserForCreation' )
					->willReturn( StatusValue::newGood() );
				$mocks[$key . $i]->expects( $this->atMost( 1 ) )->method( 'testForAccountCreation' )
					->willReturn( StatusValue::newGood() );
			}
		}

		$mocks['primary']->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mocks['primary']->method( 'testUserExists' )
			->willReturn( false );
		$ct = count( $primaryResponses );
		$callback = function ( $user, $creatorArg, $reqs ) use ( $creator, $username, $req, &$primaryResponses ) {
			$this->assertSame( $username, $user->getName() );
			$this->assertSame( $creator->getName(), $creatorArg->getName() );
			$foundReq = false;
			foreach ( $reqs as $r ) {
				$this->assertSame( $username, $r->username );
				$foundReq = $foundReq || get_class( $r ) === get_class( $req );
			}
			$this->assertTrue( $foundReq, '$reqs contains $req' );
			return array_shift( $primaryResponses );
		};
		$mocks['primary']->expects( $this->exactly( min( 1, $ct ) ) )
			->method( 'beginPrimaryAccountCreation' )
			->willReturnCallback( $callback );
		$mocks['primary']->expects( $this->exactly( max( 0, $ct - 1 ) ) )
			->method( 'continuePrimaryAccountCreation' )
			->willReturnCallback( $callback );

		$ct = count( $secondaryResponses );
		$callback = function ( $user, $creatorArg, $reqs ) use ( $creator, $username, $req, &$secondaryResponses ) {
			$this->assertSame( $username, $user->getName() );
			$this->assertSame( $creator->getName(), $creatorArg->getName() );
			$foundReq = false;
			foreach ( $reqs as $r ) {
				$this->assertSame( $username, $r->username );
				$foundReq = $foundReq || get_class( $r ) === get_class( $req );
			}
			$this->assertTrue( $foundReq, '$reqs contains $req' );
			return array_shift( $secondaryResponses );
		};
		$mocks['secondary']->expects( $this->exactly( min( 1, $ct ) ) )
			->method( 'beginSecondaryAccountCreation' )
			->willReturnCallback( $callback );
		$mocks['secondary']->expects( $this->exactly( max( 0, $ct - 1 ) ) )
			->method( 'continueSecondaryAccountCreation' )
			->willReturnCallback( $callback );

		$abstain = AuthenticationResponse::newAbstain();
		$mocks['primary2']->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_LINK );
		$mocks['primary2']->method( 'testUserExists' )
			->willReturn( false );
		$mocks['primary2']->expects( $this->atMost( 1 ) )->method( 'beginPrimaryAccountCreation' )
			->willReturn( $abstain );
		$mocks['primary2']->expects( $this->never() )->method( 'continuePrimaryAccountCreation' );
		$mocks['primary3']->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_NONE );
		$mocks['primary3']->method( 'testUserExists' )
			->willReturn( false );
		$mocks['primary3']->expects( $this->never() )->method( 'beginPrimaryAccountCreation' );
		$mocks['primary3']->expects( $this->never() )->method( 'continuePrimaryAccountCreation' );
		$mocks['secondary2']->expects( $this->atMost( 1 ) )
			->method( 'beginSecondaryAccountCreation' )
			->willReturn( $abstain );
		$mocks['secondary2']->expects( $this->never() )->method( 'continueSecondaryAccountCreation' );
		$mocks['secondary3']->expects( $this->atMost( 1 ) )
			->method( 'beginSecondaryAccountCreation' )
			->willReturn( $abstain );
		$mocks['secondary3']->expects( $this->never() )->method( 'continueSecondaryAccountCreation' );

		$this->preauthMocks = [ $mocks['pre'], $mocks['pre2'] ];
		$this->primaryauthMocks = [ $mocks['primary3'], $mocks['primary'], $mocks['primary2'] ];
		$this->secondaryauthMocks = [
			$mocks['secondary3'], $mocks['secondary'], $mocks['secondary2']
		];

		$this->logger = new TestLogger( true, static function ( $message, $level ) {
			return $level === LogLevel::DEBUG ? null : $message;
		} );
		$expectLog = [];
		$this->initializeManager( true );

		$constraint = $this->logicalOr(
			$this->identicalTo( AuthenticationResponse::PASS ),
			$this->identicalTo( AuthenticationResponse::FAIL )
		);
		$providers = array_merge(
			$this->preauthMocks, $this->primaryauthMocks, $this->secondaryauthMocks
		);
		$shouldInvokePostCalled = array_any(
			$managerResponses,
			static function ( $r ) {
				return $r instanceof AuthenticationResponse &&
					( $r->status === AuthenticationResponse::PASS ||
						$r->status === AuthenticationResponse::FAIL );
			}
		);
		foreach ( $providers as $p ) {
			if ( $shouldInvokePostCalled ) {
				$p->expects( $this->once() )->method( 'postAccountCreation' )
					->willReturnCallback( function ( $user, $creatorArg, $response )
						use ( $creator, $constraint, $p, $username )
					{
						$this->assertInstanceOf( User::class, $user );
						$this->assertSame( $username, $user->getName() );
						$this->assertSame( $creator->getName(), $creatorArg->getName() );
						$this->assertInstanceOf( AuthenticationResponse::class, $response );
						$this->assertThat( $response->status, $constraint );
					} );
			} else {
				$p->expects( $this->never() )
					->method( 'postAccountCreation' );
			}
		}

		// We're testing with $wgNewUserLog = false, so assert that it worked
		$dbw = $this->getDb();
		$maxLogId = $dbw->newSelectQueryBuilder()
			->select( 'MAX(log_id)' )
			->from( 'logging' )
			->where( [ 'log_type' => 'newusers' ] )
			->fetchField();

		$first = true;
		$created = false;
		foreach ( $managerResponses as $i => $response ) {
			$success = $response instanceof AuthenticationResponse &&
				$response->status === AuthenticationResponse::PASS;
			if ( $i === 'created' ) {
				$created = true;
				$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->once() )
					->with(
						$this->callback( static function ( $user ) use ( $username ) {
							return $user->getName() === $username;
						} ),
						false
					);
				$expectLog[] = [ LogLevel::INFO, "Creating user {user} during account creation" ];
			} else {
				$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
			}

			try {
				if ( $first ) {
					$userReq = new UsernameAuthenticationRequest;
					$userReq->username = $username;
					$ret = $this->manager->beginAccountCreation(
						$creator, [ $userReq, $req ], 'http://localhost/'
					);
				} else {
					$ret = $this->manager->continueAccountCreation( [ $req ] );
				}
				if ( $response instanceof Exception ) {
					$this->fail( 'Expected exception not thrown', "Response $i" );
				}
			} catch ( Exception $ex ) {
				if ( !$response instanceof Exception ) {
					throw $ex;
				}
				$this->assertEquals(
					str_replace( '{classPrefix}', $classPrefix, $response->getMessage() ),
					$ex->getMessage(),
					"Response $i, exception"
				);
				$this->assertNull(
					$this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE ),
					"Response $i, exception, session state"
				);
				$this->unhook( 'LocalUserCreated' );
				return;
			}

			$this->unhook( 'LocalUserCreated' );

			$this->assertSame( 'http://localhost/', $req->returnToUrl );

			if ( $success ) {
				$this->assertNotNull( $ret->loginRequest, "Response $i, login marker" );
				$this->assertContains(
					$ret->loginRequest, $this->managerPriv->createdAccountAuthenticationRequests,
					"Response $i, login marker"
				);

				$expectLog[] = [
					LogLevel::INFO,
					"MediaWiki\Auth\AuthManager::continueAccountCreation: Account creation succeeded for {user}"
				];

				// Set some fields in the expected $response that we couldn't
				// know in provideAccountCreation().
				$response->username = $username;
				$response->loginRequest = $ret->loginRequest;
			} else {
				$this->assertNull( $ret->loginRequest, "Response $i, login marker" );
				$this->assertSame( [], $this->managerPriv->createdAccountAuthenticationRequests,
					"Response $i, login marker" );
			}
			$ret->message = $this->message( $ret->message );
			$this->assertResponseEquals( $response, $ret, "Response $i, response" );
			if ( $success || $response->status === AuthenticationResponse::FAIL ) {
				$this->assertNull(
					$this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE ),
					"Response $i, session state"
				);
			} else {
				$this->assertNotNull(
					$this->request->getSession()->getSecret( AuthManager::ACCOUNT_CREATION_STATE ),
					"Response $i, session state"
				);
				foreach ( $ret->neededRequests as $neededReq ) {
					$this->assertEquals( AuthManager::ACTION_CREATE, $neededReq->action,
						"Response $i, neededRequest action" );
				}
				$this->assertEquals(
					$ret->neededRequests,
					$this->manager->getAuthenticationRequests( AuthManager::ACTION_CREATE_CONTINUE ),
					"Response $i, continuation check"
				);
			}

			$userIdentity = $this->userIdentityLookup->getUserIdentityByName( $username );
			$this->assertSame( $created, $userIdentity && $userIdentity->isRegistered() );

			$first = false;
		}

		$this->assertSame( $expectLog, $this->logger->getBuffer() );

		$this->assertSame(
			$maxLogId,
			$dbw->newSelectQueryBuilder()
				->select( 'MAX(log_id)' )
				->from( 'logging' )
				->where( [ 'log_type' => 'newusers' ] )
				->fetchField() );
	}

	public static function provideAccountCreation() {
		$good = StatusValue::newGood();

		return [
			'Pre-creation test fail in pre' => [
				StatusValue::newFatal( 'fail-from-pre' ), $good, $good,
				static function ( $testCase, $req ) {
					return [
						[],
						[],
						[
							AuthenticationResponse::newFail( $testCase->message( 'fail-from-pre' ) ),
						]
					];
				},
			],
			'Pre-creation test fail in primary' => [
				$good, StatusValue::newFatal( 'fail-from-primary' ), $good,
				static function ( $testCase, $req ) {
					return [
						[],
						[],
						[
							AuthenticationResponse::newFail( $testCase->message( 'fail-from-primary' ) ),
						]
					];
				},
			],
			'Pre-creation test fail in secondary' => [
				$good, $good, StatusValue::newFatal( 'fail-from-secondary' ),
				static function ( $testCase, $req ) {
					return [
						[],
						[],
						[
							AuthenticationResponse::newFail( $testCase->message( 'fail-from-secondary' ) ),
						]
					];
				},
			],
			'Failure in primary' => [
				$good, $good, $good,
				static function ( $testCase, $req ) {
					$tmp = [
						AuthenticationResponse::newFail( $testCase->message( 'fail-from-primary' ) ),
					];
					return [
						$tmp,
						[],
						$tmp
					];
				},
			],
			'All primary abstain' => [
				$good, $good, $good,
				static function ( $testCase, $req ) {
					return [
						[
							AuthenticationResponse::newAbstain(),
						],
						[],
						[
							AuthenticationResponse::newFail( $testCase->message( 'authmanager-create-no-primary' ) )
						]
					];
				},
			],
			'Primary UI, then redirect, then fail' => [
				$good, $good, $good,
				static function ( $testCase, $req ) {
					$tmp = [
						AuthenticationResponse::newUI( [ $req ], $testCase->message( '...' ) ),
						AuthenticationResponse::newRedirect( [ $req ], '/foo.html', [ 'foo' => 'bar' ] ),
						AuthenticationResponse::newFail( $testCase->message( 'fail-in-primary-continue' ) ),
					];
					return [
						$tmp,
						[],
						$tmp
					];
				},
			],
			'Primary redirect, then abstain' => [
				$good, $good, $good,
				static function ( $testCase, $req ) {
					$tmp = AuthenticationResponse::newRedirect(
						[ $req ], '/foo.html', [ 'foo' => 'bar' ]
					);
					return [
						[
							$tmp,
							AuthenticationResponse::newAbstain(),
						],
						[],
						[
							$tmp,
							new DomainException(
								'{classPrefix}AbstractPrimaryAuthenticationProvider::continuePrimaryAccountCreation() returned ABSTAIN'
							)
						]
					];
				},
				'AccountCreationRedirect',
			],
			'Primary UI, then pass; secondary abstain' => [
				$good, $good, $good,
				static function ( $testCase, $req ) {
					$tmp = AuthenticationResponse::newUI( [ $req ], $testCase->message( '...' ) );
					return [
						[
							$tmp,
							AuthenticationResponse::newPass(),
						],
						[
							AuthenticationResponse::newAbstain(),
						],
						[
							$tmp,
							'created' => AuthenticationResponse::newPass( '' ),
						]
					];
				},
			],
			'Primary pass; secondary UI then pass' => [
				$good, $good, $good,
				static function ( $testCase, $req ) {
					$tmp = AuthenticationResponse::newUI( [ $req ], $testCase->message( '...' ) );
					return [
						[
							AuthenticationResponse::newPass( '' ),
						],
						[
							$tmp,
							AuthenticationResponse::newPass( '' ),
						],
						[
							'created' => $tmp,
							AuthenticationResponse::newPass( '' ),
						]
					];
				},
			],
			'Primary pass; secondary fail' => [
				$good, $good, $good,
				static function ( $testCase, $req ) {
					return [
						[
							AuthenticationResponse::newPass(),
						],
						[
							AuthenticationResponse::newFail( $testCase->message( '...' ) ),
						],
						[
							'created' => new DomainException(
								'{classPrefix}AbstractSecondaryAuthenticationProvider::beginSecondaryAccountCreation() returned FAIL. ' .
									'Secondary providers are not allowed to fail account creation, ' .
									'that should have been done via testForAccountCreation().'
							)
						]
					];
				},
				'AccountCreationFail',
			],
		];
	}

	/**
	 * @dataProvider provideAccountCreationLogging
	 */
	public function testAccountCreationLogging( bool $isAnon, ?string $logSubtype ) {
		$creator = $isAnon ? new User : $this->getTestSysop()->getUser();
		$username = self::usernameForCreation();

		$this->initializeManager();

		// Set up lots of mocks...
		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )
			->willReturn( 'primary' );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );
		$mock->method( 'testForAccountCreation' )
			->willReturn( StatusValue::newGood() );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )
			->willReturn( false );
		$mock->method( 'beginPrimaryAccountCreation' )
			->willReturn( AuthenticationResponse::newPass( $username ) );
		$mock->method( 'finishAccountCreation' )
			->willReturn( $logSubtype );

		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );
		$this->logger->setCollect( true );

		$this->config->set( MainConfigNames::NewUserLog, true );

		$dbw = $this->getDb();
		$maxLogId = $dbw->newSelectQueryBuilder()
			->select( 'MAX(log_id)' )
			->from( 'logging' )
			->where( [ 'log_type' => 'newusers' ] )
			->fetchField();

		$userReq = new UsernameAuthenticationRequest;
		$userReq->username = $username;
		$reasonReq = new CreationReasonAuthenticationRequest;
		$reasonReq->reason = $this->toString();
		$ret = $this->manager->beginAccountCreation(
			$creator, [ $userReq, $reasonReq ], 'http://localhost/'
		);

		$this->assertSame( AuthenticationResponse::PASS, $ret->status );

		$user = User::newFromName( $username );
		$this->assertNotEquals( 0, $user->getId() );
		$this->assertNotEquals( $creator->getId(), $user->getId() );

		$queryBuilder = DatabaseLogEntry::newSelectQueryBuilder( $dbw )
			->where( [ 'log_id > ' . (int)$maxLogId, 'log_type' => 'newusers' ] );
		$rows = iterator_to_array( $queryBuilder->caller( __METHOD__ )->fetchResultSet() );
		$this->assertCount( 1, $rows );
		$entry = DatabaseLogEntry::newFromRow( reset( $rows ) );

		$this->assertSame( $logSubtype ?: ( $isAnon ? 'create' : 'create2' ), $entry->getSubtype() );
		$this->assertSame(
			$isAnon ? $user->getId() : $creator->getId(),
			$entry->getPerformerIdentity()->getId()
		);
		$this->assertSame(
			$isAnon ? $user->getName() : $creator->getName(),
			$entry->getPerformerIdentity()->getName()
		);
		$this->assertSame( $user->getUserPage()->getFullText(), $entry->getTarget()->getFullText() );
		$this->assertSame( [ '4::userid' => $user->getId() ], $entry->getParameters() );
		$this->assertSame( $this->toString(), $entry->getComment() );
	}

	public static function provideAccountCreationLogging() {
		return [
			[ true, null ],
			[ true, 'foobar' ],
			[ false, null ],
			[ false, 'byemail' ],
		];
	}

	/**
	 * @dataProvider provideWatchUserPageOnAccountCreation
	 */
	public function testAccountCreation_watchUserPageOnAccountCreation( bool $watch ) {
		$username = self::usernameForCreation();

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )
			->willReturn( 'primary' );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );
		$mock->method( 'testForAccountCreation' )
			->willReturn( StatusValue::newGood() );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )
			->willReturn( false );
		$mock->method( 'beginPrimaryAccountCreation' )
			->willReturn( AuthenticationResponse::newPass( $username ) );

		$this->primaryauthMocks = [ $mock ];
		$this->logger = new NullLogger();
		$this->initializeManager( true );
		$this->config->set( MainConfigNames::WatchUserPageOnAccountCreation, $watch );

		$userReq = new UsernameAuthenticationRequest;
		$userReq->username = $username;
		$ret = $this->manager->beginAccountCreation( new User, [ $userReq ], 'http://localhost/' );
		$this->assertSame( AuthenticationResponse::PASS, $ret->status );

		$user = User::newFromName( $username );
		$this->assertSame( $watch, $this->watchlistManager->isWatched( $user, $user->getUserPage() ) );
		$this->assertSame( $watch, $this->watchlistManager->isWatched( $user, $user->getTalkPage() ) );
	}

	/**
	 * @dataProvider provideWatchUserPageOnAccountCreation
	 */
	public function testAutoAccountCreation_watchUserPageOnAccountCreation( bool $watch ) {
		$this->logger = new NullLogger();
		$this->initializeManager( true );
		$this->config->set( MainConfigNames::WatchUserPageOnAccountCreation, $watch );

		$user = User::newFromName( self::usernameForCreation() );
		$ret = $this->manager->autoCreateUser( $user, AuthManager::AUTOCREATE_SOURCE_SESSION, false, true );
		$this->assertStatusGood( $ret );
		DeferredUpdates::doUpdates();

		$this->assertSame( $watch, $this->watchlistManager->isWatched( $user, $user->getUserPage() ) );
		$this->assertSame( $watch, $this->watchlistManager->isWatched( $user, $user->getTalkPage() ) );
	}

	public static function provideWatchUserPageOnAccountCreation() {
		return [
			'enabled' => [ true ],
			'disabled' => [ false ],
		];
	}

	public function testAccountCreation_AuthManagerVerifyAuthentication() {
		$this->logger = new NullLogger();
		$this->initializeManager();

		$primaryConfig = [
			'getUniqueId' => 'primary',
			'accountCreationType' => PrimaryAuthenticationProvider::TYPE_CREATE,
			'testUserForCreation' => StatusValue::newGood(),
			'testForAccountCreation' => StatusValue::newGood(),
			'getAuthenticationRequests' => [],
			'beginPrimaryAccountCreation' => AuthenticationResponse::newPass(),
		];
		$secondaryConfig = [
			'getUniqueId' => 'secondary',
			'testUserForCreation' => StatusValue::newGood(),
			'testForAccountCreation' => StatusValue::newGood(),
			'getAuthenticationRequests' => [],
			'beginSecondaryAccountCreation' => AuthenticationResponse::newAbstain(),
		];
		$updateManager = function () use ( &$primaryConfig, &$secondaryConfig ) {
			$primaryMock = $this->createConfiguredMock( AbstractPrimaryAuthenticationProvider::class, $primaryConfig );
			foreach ( [ 'beginPrimaryAccountCreation', 'continuePrimaryAccountCreation' ] as $method ) {
				$primaryMock->expects(
					array_key_exists( $method, $primaryConfig ) ? $this->once() : $this->never()
				)->method( $method );
			}
			$secondaryMock = $this->createConfiguredMock( AbstractSecondaryAuthenticationProvider::class, $secondaryConfig );
			foreach ( [ 'beginSecondaryAccountCreation', 'continueSecondaryAccountCreation' ] as $method ) {
				$secondaryMock->expects(
					array_key_exists( $method, $secondaryConfig ) ? $this->once() : $this->never()
				)->method( $method );
			}
			$this->primaryauthMocks = [ $primaryMock ];
			$this->secondaryauthMocks = [ $secondaryMock ];
			$this->initializeManager( true );
		};
		$req = new UsernameAuthenticationRequest();
		$req->username = 'UTDummy';

		// Gets expected data
		$updateManager();
		$hook = $this->hook( 'AuthManagerVerifyAuthentication', AuthManagerVerifyAuthenticationHook::class, $this->once() );
		$hook->willReturnCallback( function ( $user, &$response, $authManager, $info ) {
			$this->assertSame( 'UTDummy', $user->getName() );
			$this->assertSame( AuthenticationResponse::PASS, $response->status );
			$this->assertSame( $this->manager, $authManager );
			$this->assertSame( AuthManager::ACTION_CREATE, $info['action'] );
			$this->assertSame( 'primary', $info['primaryId'] );
		} );
		$response = $this->manager->beginAccountCreation( new User(), [ $req ], 'http://localhost/' );
		// Simplify verifying $response, loginRequest would include the user ID
		$response->loginRequest = null;
		$this->assertEquals( AuthenticationResponse::newPass( 'UTDummy' ), $response );
		$this->assertNotNull( $this->manager->getRequest()->getSession()->getUser() );
		$this->assertTrue( $this->getServiceContainer()->getUserFactory()->newFromName( 'UTDummy' )->isRegistered() );
		$this->unhook( 'AuthManagerVerifyAuthentication' );

		// Will prevent login
		unset( $secondaryConfig['beginSecondaryAccountCreation'] );
		$updateManager();
		$req = new UsernameAuthenticationRequest();
		$req->username = 'UTDummy2';
		$hook = $this->hook( 'AuthManagerVerifyAuthentication', AuthManagerVerifyAuthenticationHook::class, $this->once() );
		$hook->willReturnCallback( static function ( $user, &$response, $authManager, $info ) {
			$response = AuthenticationResponse::newFail( wfMessage( 'hook-fail' ) );
			return false;
		} );
		$response = $this->manager->beginAccountCreation( new User(), [ $req ], 'http://localhost/' );
		$this->assertEquals( AuthenticationResponse::newFail( wfMessage( 'hook-fail' ) ), $response );
		$this->assertFalse( $this->getServiceContainer()->getUserFactory()->newFromName( 'UTDummy2' )->isRegistered() );
		$this->unhook( 'AuthManagerVerifyAuthentication' );

		// the LogicError paths are already tested under testAuthentication_AuthManagerVerifyAuthentication
	}

	public function testAutoAccountCreation() {
		// PHPUnit seems to have a bug where it will call the ->with()
		// callbacks for our hooks again after the test is run (WTF?), which
		// breaks here because $username no longer matches $user by the end of
		// the testing.
		$workaroundPHPUnitBug = false;

		$username = self::usernameForCreation();
		$expectedSource = AuthManager::AUTOCREATE_SOURCE_SESSION;

		$this->setGroupPermissions( [
			'*' => [
				'createaccount' => true,
				'autocreateaccount' => false,
			]
		] );
		$this->initializeManager( true );

		// Set up lots of mocks...
		$mocks = [];
		foreach ( [ 'pre', 'primary', 'secondary' ] as $key ) {
			$class = ucfirst( $key ) . 'AuthenticationProvider';
			$mocks[$key] = $this->createMock( "MediaWiki\\Auth\\Abstract$class" );
			$mocks[$key]->method( 'getUniqueId' )
				->willReturn( $key );
		}

		$good = StatusValue::newGood();
		$ok = StatusValue::newFatal( 'ok' );
		$callback = $this->callback( static function ( $user ) use ( &$username, &$workaroundPHPUnitBug ) {
			return $workaroundPHPUnitBug || $user->getName() === $username;
		} );
		$callback2 = $this->callback(
			static function ( $source ) use ( &$expectedSource, &$workaroundPHPUnitBug ) {
				return $workaroundPHPUnitBug || $source === $expectedSource;
			}
		);

		$mocks['pre']->expects( $this->exactly( 13 ) )->method( 'testUserForCreation' )
			->with( $callback, $callback2 )
			->willReturnOnConsecutiveCalls(
				$ok, $ok, $ok, // For testing permissions
				StatusValue::newFatal( 'fail-in-pre' ), $good, $good,
				$good, // backoff test
				$good, // addToDatabase fails test
				$good, // addToDatabase throws test
				$good, // addToDatabase exists test
				$good, $good, $good // success
			);

		$mocks['primary']->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mocks['primary']->method( 'testUserExists' )
			->willReturn( true );
		$mocks['primary']->expects( $this->exactly( 9 ) )->method( 'testUserForCreation' )
			->with( $callback, $callback2 )
			->willReturnOnConsecutiveCalls(
				StatusValue::newFatal( 'fail-in-primary' ), $good,
				$good, // backoff test
				$good, // addToDatabase fails test
				$good, // addToDatabase throws test
				$good, // addToDatabase exists test
				$good, $good, $good
			);
		$mocks['primary']->expects( $this->exactly( 3 ) )->method( 'autoCreatedAccount' )
			->with( $callback, $callback2 );

		$mocks['secondary']->expects( $this->exactly( 8 ) )->method( 'testUserForCreation' )
			->with( $callback, $callback2 )
			->willReturnOnConsecutiveCalls(
				StatusValue::newFatal( 'fail-in-secondary' ),
				$good, // backoff test
				$good, // addToDatabase fails test
				$good, // addToDatabase throws test
				$good, // addToDatabase exists test
				$good, $good, $good
			);
		$mocks['secondary']->expects( $this->exactly( 3 ) )->method( 'autoCreatedAccount' )
			->with( $callback, $callback2 );

		$this->preauthMocks = [ $mocks['pre'] ];
		$this->primaryauthMocks = [ $mocks['primary'] ];
		$this->secondaryauthMocks = [ $mocks['secondary'] ];
		$this->initializeManager( true );
		$session = $this->request->getSession();

		$logger = new TestLogger( true, static function ( $m ) {
			$m = str_replace( 'MediaWiki\\Auth\\AuthManager::autoCreateUser: ', '', $m );
			return $m;
		} );
		$this->logger = $logger;
		$this->manager->setLogger( $logger );

		try {
			$userMock = $this->createMock( User::class );
			$this->manager->autoCreateUser( $userMock, 'InvalidSource', true, true );
			$this->fail( 'Expected exception not thrown' );
		} catch ( InvalidArgumentException $ex ) {
			$this->assertSame( 'Unknown auto-creation source: InvalidSource', $ex->getMessage() );
		}

		// First, check an existing user
		$session->clear();
		$existingUser = $this->getTestSysop()->getUser();
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$existingUser, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$expect = Status::newGood();
		$expect->warning( 'userexists' );
		$this->assertEquals( $expect, $ret );
		$this->assertNotEquals( 0, $existingUser->getId() );
		$this->assertEquals( $existingUser->getId(), $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::DEBUG, '{username} already exists locally' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();

		$session->clear();
		$user = $this->getTestSysop()->getUser();
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, false, true
		);
		$this->unhook( 'LocalUserCreated' );
		$expect = Status::newGood();
		$expect->warning( 'userexists' );
		$this->assertEquals( $expect, $ret );
		$this->assertNotEquals( 0, $user->getId() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::DEBUG, '{username} already exists locally' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();

		// Wiki is read-only
		$session->clear();
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$readOnlyMode = $this->getServiceContainer()->getReadOnlyMode();
		$readOnlyMode->setReason( 'Because' );
		$user = User::newFromName( $username );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertEquals( Status::newFatal( 'readonlytext', 'Because' ), $ret );
		$this->assertSame( 0, $user->getId() );
		$this->assertNotEquals( $username, $user->getName() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::DEBUG, 'denied because of read only mode: {reason}' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();
		$readOnlyMode->setReason( false );

		// Invalid name
		$session->clear();
		$user = User::newFromName( $username . "\u{0080}", false );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertEquals( Status::newFatal( 'noname' ), $ret );
		$this->assertSame( 0, $user->getId() );
		$this->assertNotEquals( $username . "\u{0080}", $user->getName() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::DEBUG, 'name "{username}" is not usable' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();

		// IP unable to create accounts
		$this->setGroupPermissions( [
			'*' => [
				'createaccount' => false,
				'autocreateaccount' => false,
			]
		] );
		$this->initializeManager( true );
		$session = $this->request->getSession();
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertTrue( $ret->hasMessage( 'badaccess-groups' ) );
		$this->assertSame( 0, $user->getId() );
		$this->assertNotEquals( $username, $user->getName() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::DEBUG, 'cannot create or autocreate accounts' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();

		// maintenance scripts always work
		$expectedSource = AuthManager::AUTOCREATE_SOURCE_MAINT;
		$this->initializeManager( true );
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_MAINT, true, false
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertStatusError( 'ok', $ret );

		// Test that both permutations of permissions are allowed
		// (this hits the two "ok" entries in $mocks['pre'])
		$expectedSource = AuthManager::AUTOCREATE_SOURCE_SESSION;
		$this->setGroupPermissions( '*', 'autocreateaccount', true );
		$this->initializeManager( true );
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertStatusError( 'ok', $ret );

		$this->setGroupPermissions( [
			'*' => [
				'createaccount' => true,
				'autocreateaccount' => false,
			]
		] );
		$this->initializeManager( true );
		$session = $this->request->getSession();
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertStatusError( 'ok', $ret );
		$logger->clearBuffer();

		// Test lock fail
		$session->clear();
		unset( $this->objectCacheFactory );
		$this->initializeManager( true );
		$session = $this->request->getSession();
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$cache = $this->objectCacheFactory->getLocalClusterInstance();
		$lock = $cache->getScopedLock( $cache->makeGlobalKey( 'account', md5( $username ) ) );
		$this->assertNotNull( $lock );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		unset( $lock );
		$this->unhook( 'LocalUserCreated' );
		$this->assertStatusError( 'usernameinprogress', $ret );
		$this->assertSame( 0, $user->getId() );
		$this->assertNotEquals( $username, $user->getName() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::DEBUG, 'Could not acquire account creation lock' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();

		// Test pre-authentication provider fail
		$session->clear();
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertStatusError( 'fail-in-pre', $ret );
		$this->assertSame( 0, $user->getId() );
		$this->assertNotEquals( $username, $user->getName() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::DEBUG, 'Provider denied creation of {username}: {reason}' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();

		$session->clear();
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertStatusError( 'fail-in-primary', $ret );
		$this->assertSame( 0, $user->getId() );
		$this->assertNotEquals( $username, $user->getName() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::DEBUG, 'Provider denied creation of {username}: {reason}' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();

		$session->clear();
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertStatusError( 'fail-in-secondary', $ret );
		$this->assertSame( 0, $user->getId() );
		$this->assertNotEquals( $username, $user->getName() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::DEBUG, 'Provider denied creation of {username}: {reason}' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();

		// Test backoff
		$cache = $this->objectCacheFactory->getLocalClusterInstance();
		$backoffKey = $cache->makeKey( 'AuthManager', 'autocreate-failed', md5( $username ) );
		$cache->set( $backoffKey, true );
		$session->clear();
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertStatusError( 'authmanager-autocreate-exception', $ret );
		$this->assertSame( 0, $user->getId() );
		$this->assertNotEquals( $username, $user->getName() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::DEBUG, '{username} denied by prior creation attempt failures' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();
		$cache->delete( $backoffKey );

		// Test addToDatabase fails
		$session->clear();
		$user = $this->getMockBuilder( User::class )
			->onlyMethods( [ 'addToDatabase' ] )->getMock();
		$user->expects( $this->once() )->method( 'addToDatabase' )
			->willReturn( Status::newFatal( 'because' ) );
		$user->setName( $username );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->assertStatusError( 'because', $ret );
		$this->assertSame( 0, $user->getId() );
		$this->assertNotEquals( $username, $user->getName() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::INFO, 'creating new user ({username}) - from: {from}' ],
			[ LogLevel::ERROR, '{username} failed with message {msg}' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();

		// Test addToDatabase throws an exception
		$cache = $this->objectCacheFactory->getLocalClusterInstance();
		$backoffKey = $cache->makeKey( 'AuthManager', 'autocreate-failed', md5( $username ) );
		$this->assertFalse( $cache->get( $backoffKey ) );
		$session->clear();
		$user = $this->getMockBuilder( User::class )
			->onlyMethods( [ 'addToDatabase' ] )->getMock();
		$user->expects( $this->once() )->method( 'addToDatabase' )
			->willThrowException( new Exception( 'Excepted' ) );
		$user->setName( $username );
		try {
			$this->manager->autoCreateUser(
				$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
			);
			$this->fail( 'Expected exception not thrown' );
		} catch ( Exception $ex ) {
			$this->assertSame( 'Excepted', $ex->getMessage() );
		}
		$this->assertSame( 0, $user->getId() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::INFO, 'creating new user ({username}) - from: {from}' ],
			[ LogLevel::ERROR, '{username} failed with exception {exception}' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();
		$this->assertNotFalse( $cache->get( $backoffKey ) );
		$cache->delete( $backoffKey );

		// Test addToDatabase fails because the user already exists.
		$session->clear();
		$user = $this->getMockBuilder( User::class )
			->onlyMethods( [ 'addToDatabase' ] )->getMock();
		$user->expects( $this->once() )->method( 'addToDatabase' )
			->willReturnCallback( function () use ( $username, &$user ) {
				$oldUser = User::newFromName( $username );
				$status = $oldUser->addToDatabase();
				$this->assertStatusOK( $status );
				$user->setId( $oldUser->getId() );
				return Status::newFatal( 'userexists' );
			} );
		$user->setName( $username );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$expect = Status::newGood();
		$expect->warning( 'userexists' );
		$this->assertEquals( $expect, $ret );
		$this->assertNotEquals( 0, $user->getId() );
		$this->assertEquals( $username, $user->getName() );
		$this->assertEquals( $user->getId(), $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::INFO, 'creating new user ({username}) - from: {from}' ],
			[ LogLevel::INFO, '{username} already exists locally (race)' ],
		], $logger->getBuffer() );
		$this->assertFalse( $this->watchlistManager->isWatched( $user, $user->getUserPage() ) );
		$logger->clearBuffer();

		// Success!
		$session->clear();
		$username = self::usernameForCreation();
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->once() )
			->with( $callback, true );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, true, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertEquals( Status::newGood(), $ret );
		$this->assertNotEquals( 0, $user->getId() );
		$this->assertEquals( $username, $user->getName() );
		$this->assertEquals( $user->getId(), $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::INFO, 'creating new user ({username}) - from: {from}' ],
		], $logger->getBuffer() );
		$this->assertTrue( $this->watchlistManager->isWatched( $user, $user->getUserPage() ) );
		$logger->clearBuffer();

		$dbw = $this->getDb();
		$maxLogId = $dbw->newSelectQueryBuilder()
			->select( 'MAX(log_id)' )
			->from( 'logging' )
			->where( [ 'log_type' => 'newusers' ] )
			->fetchField();
		$session->clear();
		$username = self::usernameForCreation();
		$user = User::newFromName( $username );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->once() )
			->with( $callback, true );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, false, true
		);
		$this->unhook( 'LocalUserCreated' );
		$this->assertEquals( Status::newGood(), $ret );
		$this->assertNotEquals( 0, $user->getId() );
		$this->assertEquals( $username, $user->getName() );
		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( [
			[ LogLevel::INFO, 'creating new user ({username}) - from: {from}' ],
		], $logger->getBuffer() );
		$logger->clearBuffer();
		$this->assertSame(
			$maxLogId,
			$dbw->newSelectQueryBuilder()
				->select( 'MAX(log_id)' )
				->from( 'logging' )
				->where( [ 'log_type' => 'newusers' ] )
				->fetchField() );

		$this->config->set( MainConfigNames::NewUserLog, true );
		$session->clear();
		$username = self::usernameForCreation();
		$user = User::newFromName( $username );
		$ret = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, false, true
		);
		$this->assertEquals( Status::newGood(), $ret );
		$logger->clearBuffer();

		$queryBuilder = DatabaseLogEntry::newSelectQueryBuilder( $dbw )
			->where( [ 'log_id > ' . (int)$maxLogId, 'log_type' => 'newusers' ] );
		$rows = iterator_to_array( $queryBuilder->caller( __METHOD__ )->fetchResultSet() );
		$this->assertCount( 1, $rows );
		$entry = DatabaseLogEntry::newFromRow( reset( $rows ) );

		$this->assertSame( 'autocreate', $entry->getSubtype() );
		$this->assertSame( $user->getId(), $entry->getPerformerIdentity()->getId() );
		$this->assertSame( $user->getName(), $entry->getPerformerIdentity()->getName() );
		$this->assertSame( $user->getUserPage()->getFullText(), $entry->getTarget()->getFullText() );
		$this->assertSame( [ '4::userid' => $user->getId() ], $entry->getParameters() );

		$workaroundPHPUnitBug = true;
	}

	public static function provideTestAutoAccountCreationWithTags() {
		return [
			'Auto-create user without a log' => [
				'log' => false
			],
			'Auto-create user with a untagged log' => [
				'log' => true
			],
			'Auto-create user with a tagged log' => [
				'log' => true,
				'tags' => [ self::TAG ]
			],
		];
	}

	/**
	 * @dataProvider provideTestAutoAccountCreationWithTags
	 */
	public function testAutoAccountCreationWithTags( bool $log, array $tags = [] ) {
		$this->initializeManager();
		$this->config->set( MainConfigNames::NewUserLog, true );

		$logger = new TestLogger( true, static function ( $m ) {
			$m = str_replace( 'MediaWiki\\Auth\\AuthManager::autoCreateUser: ', '', $m );
			return $m;
		} );
		$this->logger = $logger;
		$this->manager->setLogger( $logger );

		$changeTagsStore = $this->getServiceContainer()->getChangeTagsStore();
		$changeTagsStore->defineTag( self::TAG );

		$user = User::newFromName( self::usernameForCreation() );
		$status = $this->manager->autoCreateUser(
			$user, AuthManager::AUTOCREATE_SOURCE_SESSION, false, $log, null, $tags
		);
		$this->assertStatusOK( $status, 'Failed to auto-create user' );
		$this->assertSame( [
			[ LogLevel::INFO, 'creating new user ({username}) - from: {from}' ],
		], $logger->getBuffer() );

		$db = $this->getDb();
		$builder = $db->newSelectQueryBuilder();
		$logid = $builder
			->select( 'log_id' )
			->from( 'logging' )
			->where( [
				'log_type' => 'newusers',
				'log_action' => 'autocreate',
				'log_namespace' => NS_USER,
				'log_title' => $user->getTitleKey()
			] )
			->orderBy( 'log_timestamp', $builder::SORT_DESC )
			->limit( 1 )
			->caller( __METHOD__ )
			->fetchField();

		if ( !$log ) {
			$this->assertFalse( $logid, 'Auto-creation is incorrectly logged' );
		} else {
			$this->assertNotFalse( $logid, 'Auto-creation is not logged' );

			$actualTags = $changeTagsStore->getTags( $db, null, null, (int)$logid );
			$this->assertSame( $tags, $actualTags, 'Tag mismatch for the auto-creation log' );
		}
	}

	/**
	 * @dataProvider provideAutoCreateUserBlocks
	 */
	public function testAutoCreateUserBlocks(
		string $blockType,
		array $blockOptions,
		string $performerType,
		bool $expectedStatus
	) {
		if ( $blockType === 'ip' ) {
			$blockOptions['address'] = '127.0.0.0/24';
		} elseif ( $blockType === 'global-ip' ) {
			$this->setTemporaryHook( 'GetUserBlock',
				static function ( $user, $ip, &$block ) use ( $blockOptions ) {
					$block = new SystemBlock( $blockOptions );
					$block->isCreateAccountBlocked( true );
				}
			);
			$blockOptions = null;
		} elseif ( $blockType === 'none' ) {
			$blockOptions = null;
		} else {
			$this->fail( "Unknown block type \"$blockType\"" );
		}

		if ( $blockOptions !== null ) {
			$blockOptions += [
				'by' => $this->getTestSysop()->getUser(),
				'reason' => __METHOD__,
				'expiry' => time() + 100500,
			];
			$this->getServiceContainer()->getDatabaseBlockStore()
				->insertBlockWithParams( $blockOptions );
		}

		if ( $performerType === 'sysop' ) {
			$performer = $this->getTestSysop()->getUser();
		} elseif ( $performerType === 'anon' ) {
			$performer = null;
		} else {
			$this->fail( "Unknown performer type \"$performerType\"" );
		}

		$this->logger = LoggerFactory::getInstance( 'AuthManagerTest' );
		$this->initializeManager( true );

		$user = $this->userFactory->newFromName( 'NewUser' );
		$status = $this->manager->autoCreateUser( $user,
			AuthManager::AUTOCREATE_SOURCE_SESSION, true, true, $performer );
		$this->assertSame( $expectedStatus, $status->isGood() );
	}

	public static function provideAutoCreateUserBlocks() {
		return [
			// block type (ip/global/none), block options, performer, expected status
			'not blocked' => [ 'none', [], 'anon', true ],
			'ip-blocked' => [ 'ip', [], 'anon', true ],
			'ip-blocked with createAccount' => [
				'ip',
				[ 'createAccount' => true ],
				'anon',
				false
			],
			'partially ip-blocked' => [
				'ip',
				[ 'restrictions' => [ new PageRestriction( 0, 1 ) ] ],
				'anon',
				true
			],
			'ip-blocked with sysop performer' => [
				'ip',
				[ 'createAccount' => true ],
				'sysop',
				true
			],
			'globally blocked' => [
				'global-ip',
				[ 'systemBlock' => 'test-systemBlock' ],
				'anon',
				false
			],
		];
	}

	/** @dataProvider provideAutoCreateUserSkipsWatchlistEntryForTempUser */
	public function testAutoCreateUserSkipsWatchlistEntryForTempUser( string $source ): void {
		$this->logger = new NullLogger();
		$this->initializeManager( true );
		$session = $this->request->getSession();

		// Test addToDatabase fails because the user already exists.
		$tempUsername = $this->getServiceContainer()->getTempUserCreator()->acquireAndStashName( $session );
		$user = $this->getServiceContainer()->getUserFactory()->newFromName( $tempUsername );
		$returnedStatus = $this->manager->autoCreateUser( $user, $source, true, true );

		// Check the temp account was created successfully
		$this->assertStatusGood( $returnedStatus );
		$this->assertNotEquals( 0, $user->getId() );
		$this->assertEquals( $tempUsername, $user->getName() );
		$this->assertEquals( $user->getId(), $session->getUser()->getId() );
		$this->assertTrue( $user->isTemp() );

		// In no situation should the temporary account have watchlist entries after creation,
		// including watching their own user page
		$this->assertCount(
			0,
			$this->getServiceContainer()->getWatchedItemStore()->getWatchedItemsForUser( $user ),
			'Temporary account should not have any watchlist entries after autocreation'
		);
	}

	public static function provideAutoCreateUserSkipsWatchlistEntryForTempUser(): array {
		return [
			'Temporary account autocreation on edit' => [ 'source' => AuthManager::AUTOCREATE_SOURCE_TEMP ],
			'Temporary account autocreation on view' => [ 'source' => AuthManager::AUTOCREATE_SOURCE_SESSION ],
		];
	}

	/**
	 * @dataProvider provideGetAuthenticationRequests
	 */
	public function testGetAuthenticationRequests( string $action, array $expect, array $state = [] ) {
		$makeReq = function ( $key ) use ( $action ) {
			$req = $this->createMock( AuthenticationRequest::class );
			$req->method( 'getUniqueId' )
				->willReturn( $key );
			$req->action = $action === AuthManager::ACTION_UNLINK ? AuthManager::ACTION_REMOVE : $action;
			return $req;
		};
		$cmpReqs = static function ( $a, $b ) {
			return ( get_class( $a ) <=> get_class( $b ) )
				?: ( $a->getUniqueId() <=> $b->getUniqueId() );
		};

		$good = StatusValue::newGood();

		$mocks = [];
		$mocks['pre'] = $this->createMock( AbstractPreAuthenticationProvider::class );
		$mocks['pre']->method( 'getUniqueId' )
			->willReturn( 'pre' );
		$mocks['pre']->method( 'getAuthenticationRequests' )
			->willReturnCallback( static function ( $action ) use ( $makeReq ) {
				return [ $makeReq( "pre-$action" ), $makeReq( 'generic' ) ];
			} );
		foreach ( [ 'primary', 'secondary' ] as $key ) {
			$class = ucfirst( $key ) . 'AuthenticationProvider';
			$mocks[$key] = $this->createMock( "MediaWiki\\Auth\\Abstract$class" );
			$mocks[$key]->method( 'getUniqueId' )
				->willReturn( $key );
			$mocks[$key]->method( 'getAuthenticationRequests' )
				->willReturnCallback( static function ( $action ) use ( $key, $makeReq ) {
					return [ $makeReq( "$key-$action" ), $makeReq( 'generic' ) ];
				} );
			$mocks[$key]->method( 'providerAllowsAuthenticationDataChange' )
				->willReturn( $good );
		}

		foreach ( [
			PrimaryAuthenticationProvider::TYPE_NONE,
			PrimaryAuthenticationProvider::TYPE_CREATE,
			PrimaryAuthenticationProvider::TYPE_LINK
		] as $type ) {
			$class = 'PrimaryAuthenticationProvider';
			$mocks["primary-$type"] = $this->createMock( "MediaWiki\\Auth\\Abstract$class" );
			$mocks["primary-$type"]->method( 'getUniqueId' )
				->willReturn( "primary-$type" );
			$mocks["primary-$type"]->method( 'accountCreationType' )
				->willReturn( $type );
			$mocks["primary-$type"]->method( 'getAuthenticationRequests' )
				->willReturnCallback( static function ( $action ) use ( $type, $makeReq ) {
					return [ $makeReq( "primary-$type-$action" ), $makeReq( 'generic' ) ];
				} );
			$mocks["primary-$type"]->method( 'providerAllowsAuthenticationDataChange' )
				->willReturn( $good );
			$this->primaryauthMocks[] = $mocks["primary-$type"];
		}

		$mocks['primary2'] = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mocks['primary2']->method( 'getUniqueId' )
			->willReturn( 'primary2' );
		$mocks['primary2']->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_LINK );
		$mocks['primary2']->method( 'getAuthenticationRequests' )
			->willReturn( [] );
		$mocks['primary2']->method( 'providerAllowsAuthenticationDataChange' )
			->willReturnCallback( static function ( $req ) use ( $good ) {
				return $req->getUniqueId() === 'generic' ? StatusValue::newFatal( 'no' ) : $good;
			} );
		$this->primaryauthMocks[] = $mocks['primary2'];

		$this->preauthMocks = [ $mocks['pre'] ];
		$this->secondaryauthMocks = [ $mocks['secondary'] ];
		$this->initializeManager( true );

		if ( $state ) {
			if ( isset( $state['continueRequests'] ) ) {
				$state['continueRequests'] = array_map( $makeReq, $state['continueRequests'] );
			}
			if ( $action === AuthManager::ACTION_LOGIN_CONTINUE ) {
				$this->request->getSession()->setSecret( AuthManager::AUTHN_STATE, $state );
			} elseif ( $action === AuthManager::ACTION_CREATE_CONTINUE ) {
				$this->request->getSession()->setSecret( AuthManager::ACCOUNT_CREATION_STATE, $state );
			} elseif ( $action === AuthManager::ACTION_LINK_CONTINUE ) {
				$this->request->getSession()->setSecret( AuthManager::ACCOUNT_LINK_STATE, $state );
			}
		}

		$expectReqs = array_map( $makeReq, $expect );
		if ( $action === AuthManager::ACTION_LOGIN ) {
			$req = new RememberMeAuthenticationRequest;
			$req->action = $action;
			$req->required = AuthenticationRequest::REQUIRED;
			$expectReqs[] = $req;
		} elseif ( $action === AuthManager::ACTION_CREATE ) {
			$req = new UsernameAuthenticationRequest;
			$req->action = $action;
			$expectReqs[] = $req;
			$req = new UserDataAuthenticationRequest;
			$req->action = $action;
			$req->required = AuthenticationRequest::REQUIRED;
			$expectReqs[] = $req;
		}
		usort( $expectReqs, $cmpReqs );

		$actual = $this->manager->getAuthenticationRequests( $action );
		foreach ( $actual as $req ) {
			// Don't test this here.
			$req->required = AuthenticationRequest::REQUIRED;
		}
		usort( $actual, $cmpReqs );

		$this->assertEquals( $expectReqs, $actual );

		// Test CreationReasonAuthenticationRequest gets returned
		if ( $action === AuthManager::ACTION_CREATE ) {
			$req = new CreationReasonAuthenticationRequest;
			$req->action = $action;
			$req->required = AuthenticationRequest::REQUIRED;
			$expectReqs[] = $req;
			usort( $expectReqs, $cmpReqs );

			$user = $this->getTestSysop()->getUser();
			$actual = $this->manager->getAuthenticationRequests( $action, $user );
			foreach ( $actual as $req ) {
				// Don't test this here.
				$req->required = AuthenticationRequest::REQUIRED;
			}
			usort( $actual, $cmpReqs );

			$this->assertEquals( $expectReqs, $actual );
		}
	}

	public static function provideGetAuthenticationRequests() {
		return [
			[
				AuthManager::ACTION_LOGIN,
				[ 'pre-login', 'primary-none-login', 'primary-create-login',
					'primary-link-login', 'secondary-login', 'generic' ],
			],
			[
				AuthManager::ACTION_CREATE,
				[ 'pre-create', 'primary-none-create', 'primary-create-create',
					'primary-link-create', 'secondary-create', 'generic' ],
			],
			[
				AuthManager::ACTION_LINK,
				[ 'primary-link-link', 'generic' ],
			],
			[
				AuthManager::ACTION_CHANGE,
				[ 'primary-none-change', 'primary-create-change', 'primary-link-change',
					'secondary-change' ],
			],
			[
				AuthManager::ACTION_REMOVE,
				[ 'primary-none-remove', 'primary-create-remove', 'primary-link-remove',
					'secondary-remove' ],
			],
			[
				AuthManager::ACTION_UNLINK,
				[ 'primary-link-remove' ],
			],
			[
				AuthManager::ACTION_LOGIN_CONTINUE,
				[],
			],
			[
				AuthManager::ACTION_LOGIN_CONTINUE,
				$reqs = [ 'continue-login', 'foo', 'bar' ],
				[
					'continueRequests' => $reqs,
				],
			],
			[
				AuthManager::ACTION_CREATE_CONTINUE,
				[],
			],
			[
				AuthManager::ACTION_CREATE_CONTINUE,
				$reqs = [ 'continue-create', 'foo', 'bar' ],
				[
					'continueRequests' => $reqs,
				],
			],
			[
				AuthManager::ACTION_LINK_CONTINUE,
				[],
			],
			[
				AuthManager::ACTION_LINK_CONTINUE,
				$reqs = [ 'continue-link', 'foo', 'bar' ],
				[
					'continueRequests' => $reqs,
				],
			],
		];
	}

	public function testGetAuthenticationRequestsRequired() {
		$makeReq = function ( $key, $required ) {
			$req = $this->createMock( AuthenticationRequest::class );
			$req->method( 'getUniqueId' )
				->willReturn( $key );
			$req->action = AuthManager::ACTION_LOGIN;
			$req->required = $required;
			return $req;
		};
		$cmpReqs = static function ( $a, $b ) {
			return ( get_class( $a ) <=> get_class( $b ) )
				?: ( $a->getUniqueId() <=> $b->getUniqueId() );
		};

		$primary1 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$primary1->method( 'getUniqueId' )
			->willReturn( 'primary1' );
		$primary1->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$primary1->method( 'getAuthenticationRequests' )
			->willReturnCallback( static function ( $action ) use ( $makeReq ) {
				return [
					$makeReq( "primary-shared", AuthenticationRequest::REQUIRED ),
					$makeReq( "required", AuthenticationRequest::REQUIRED ),
					$makeReq( "optional", AuthenticationRequest::OPTIONAL ),
					$makeReq( "foo", AuthenticationRequest::REQUIRED ),
					$makeReq( "bar", AuthenticationRequest::REQUIRED ),
					$makeReq( "baz", AuthenticationRequest::OPTIONAL ),
				];
			} );

		$primary2 = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$primary2->method( 'getUniqueId' )
			->willReturn( 'primary2' );
		$primary2->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$primary2->method( 'getAuthenticationRequests' )
			->willReturnCallback( static function ( $action ) use ( $makeReq ) {
				return [
					$makeReq( "primary-shared", AuthenticationRequest::REQUIRED ),
					$makeReq( "required2", AuthenticationRequest::REQUIRED ),
					$makeReq( "optional2", AuthenticationRequest::OPTIONAL ),
				];
			} );

		$secondary = $this->createMock( AbstractSecondaryAuthenticationProvider::class );
		$secondary->method( 'getUniqueId' )
			->willReturn( 'secondary' );
		$secondary->method( 'getAuthenticationRequests' )
			->willReturnCallback( static function ( $action ) use ( $makeReq ) {
				return [
					$makeReq( "foo", AuthenticationRequest::OPTIONAL ),
					$makeReq( "bar", AuthenticationRequest::REQUIRED ),
					$makeReq( "baz", AuthenticationRequest::REQUIRED ),
				];
			} );

		$rememberReq = new RememberMeAuthenticationRequest;
		$rememberReq->action = AuthManager::ACTION_LOGIN;

		$this->primaryauthMocks = [ $primary1, $primary2 ];
		$this->secondaryauthMocks = [ $secondary ];
		$this->initializeManager( true );

		$actual = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN );
		$expected = [
			$rememberReq,
			$makeReq( "primary-shared", AuthenticationRequest::PRIMARY_REQUIRED ),
			$makeReq( "required", AuthenticationRequest::PRIMARY_REQUIRED ),
			$makeReq( "required2", AuthenticationRequest::PRIMARY_REQUIRED ),
			$makeReq( "optional", AuthenticationRequest::OPTIONAL ),
			$makeReq( "optional2", AuthenticationRequest::OPTIONAL ),
			$makeReq( "foo", AuthenticationRequest::PRIMARY_REQUIRED ),
			$makeReq( "bar", AuthenticationRequest::REQUIRED ),
			$makeReq( "baz", AuthenticationRequest::REQUIRED ),
		];
		usort( $actual, $cmpReqs );
		usort( $expected, $cmpReqs );
		$this->assertEquals( $expected, $actual );

		$this->primaryauthMocks = [ $primary1 ];
		$this->secondaryauthMocks = [ $secondary ];
		$this->initializeManager( true );

		$actual = $this->manager->getAuthenticationRequests( AuthManager::ACTION_LOGIN );
		$expected = [
			$rememberReq,
			$makeReq( "primary-shared", AuthenticationRequest::PRIMARY_REQUIRED ),
			$makeReq( "required", AuthenticationRequest::PRIMARY_REQUIRED ),
			$makeReq( "optional", AuthenticationRequest::OPTIONAL ),
			$makeReq( "foo", AuthenticationRequest::PRIMARY_REQUIRED ),
			$makeReq( "bar", AuthenticationRequest::REQUIRED ),
			$makeReq( "baz", AuthenticationRequest::REQUIRED ),
		];
		usort( $actual, $cmpReqs );
		usort( $expected, $cmpReqs );
		$this->assertEquals( $expected, $actual );
	}

	public function testAllowsPropertyChange() {
		$mocks = [];
		foreach ( [ 'primary', 'secondary' ] as $key ) {
			$class = ucfirst( $key ) . 'AuthenticationProvider';
			$mocks[$key] = $this->createMock( "MediaWiki\\Auth\\Abstract$class" );
			$mocks[$key]->method( 'getUniqueId' )
				->willReturn( $key );
			$mocks[$key]->method( 'providerAllowsPropertyChange' )
				->willReturnCallback( static function ( $prop ) use ( $key ) {
					return $prop !== $key;
				} );
		}

		$this->primaryauthMocks = [ $mocks['primary'] ];
		$this->secondaryauthMocks = [ $mocks['secondary'] ];
		$this->initializeManager( true );

		$this->assertTrue( $this->manager->allowsPropertyChange( 'foo' ) );
		$this->assertFalse( $this->manager->allowsPropertyChange( 'primary' ) );
		$this->assertFalse( $this->manager->allowsPropertyChange( 'secondary' ) );
	}

	public function testAutoCreateOnLogin() {
		$username = self::usernameForCreation();

		$req = $this->createMock( AuthenticationRequest::class );

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'primary' );
		$mock->method( 'beginPrimaryAuthentication' )
			->willReturn( AuthenticationResponse::newPass( $username ) );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( true );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );

		$mock2 = $this->createMock( AbstractSecondaryAuthenticationProvider::class );
		$mock2->method( 'getUniqueId' )
			->willReturn( 'secondary' );
		$mock2->method( 'beginSecondaryAuthentication' )
			->willReturn( AuthenticationResponse::newUI( [ $req ], $this->message( '...' ) ) );
		$mock2->method( 'continueSecondaryAuthentication' )
			->willReturn( AuthenticationResponse::newAbstain() );
		$mock2->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );

		$this->primaryauthMocks = [ $mock ];
		$this->secondaryauthMocks = [ $mock2 ];
		$this->initializeManager( true );
		$this->manager->setLogger( new NullLogger() );
		$session = $this->request->getSession();
		$session->clear();

		$this->assertSame( 0, User::newFromName( $username )->getId() );

		$callback = $this->callback( static function ( $user ) use ( $username ) {
			return $user->getName() === $username;
		} );

		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->never() );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->once() )
			->with( $callback, true );
		$ret = $this->manager->beginAuthentication( [], 'http://localhost/' );
		$this->unhook( 'LocalUserCreated' );
		$this->unhook( 'UserLoggedIn' );
		$this->assertSame( AuthenticationResponse::UI, $ret->status );

		$id = (int)User::newFromName( $username )->getId();
		$this->assertNotSame( 0, User::newFromName( $username )->getId() );
		$this->assertSame( 0, $session->getUser()->getId() );

		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->once() )
			->with( $callback );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->continueAuthentication( [] );
		$this->unhook( 'LocalUserCreated' );
		$this->unhook( 'UserLoggedIn' );
		$this->assertSame( AuthenticationResponse::PASS, $ret->status );
		$this->assertSame( $username, $ret->username );
		$this->assertSame( $id, $session->getUser()->getId() );
	}

	public function testAutoCreateFailOnLogin() {
		$username = self::usernameForCreation();

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'primary' );
		$mock->method( 'beginPrimaryAuthentication' )
			->willReturn( AuthenticationResponse::newPass( $username ) );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( true );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newFatal( 'fail-from-primary' ) );

		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );
		$this->manager->setLogger( new NullLogger() );
		$session = $this->request->getSession();
		$session->clear();

		$this->assertSame( 0, $session->getUser()->getId() );
		$this->assertSame( 0, User::newFromName( $username )->getId() );

		// Check that the AuthManagerLoginAuthenticateAudit hook is called with the correct arguments (T390051)
		$authenticateAuditHookCalled = false;
		$this->hookContainer->register(
			'AuthManagerLoginAuthenticateAudit',
			function ( AuthenticationResponse $response, $actualUser, $actualUsername ) use (
				&$authenticateAuditHookCalled, $username
			) {
				$authenticateAuditHookCalled = true;

				$this->assertSame( AuthenticationResponse::FAIL, $response->status );
				$this->assertSame( 'authmanager-authn-autocreate-failed', $response->message->getKey() );

				$this->assertSame( $username, $actualUsername );
				$this->assertSame( $username, $actualUser->getName() );
			}
		);

		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->never() );
		$this->hook( 'LocalUserCreated', LocalUserCreatedHook::class, $this->never() );
		$ret = $this->manager->beginAuthentication( [], 'http://localhost/' );
		$this->unhook( 'LocalUserCreated' );
		$this->unhook( 'UserLoggedIn' );
		$this->assertTrue( $authenticateAuditHookCalled );

		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'authmanager-authn-autocreate-failed', $ret->message->getKey() );

		$this->assertSame( 0, User::newFromName( $username )->getId() );
		$this->assertSame( 0, $session->getUser()->getId() );
	}

	public function testAuthenticationSessionData() {
		$this->initializeManager( true );

		$this->assertNull( $this->manager->getAuthenticationSessionData( 'foo' ) );
		$this->manager->setAuthenticationSessionData( 'foo', 'foo!' );
		$this->manager->setAuthenticationSessionData( 'bar', 'bar!' );
		$this->assertSame( 'foo!', $this->manager->getAuthenticationSessionData( 'foo' ) );
		$this->assertSame( 'bar!', $this->manager->getAuthenticationSessionData( 'bar' ) );
		$this->manager->removeAuthenticationSessionData( 'foo' );
		$this->assertNull( $this->manager->getAuthenticationSessionData( 'foo' ) );
		$this->assertSame( 'bar!', $this->manager->getAuthenticationSessionData( 'bar' ) );
		$this->manager->removeAuthenticationSessionData( 'bar' );
		$this->assertNull( $this->manager->getAuthenticationSessionData( 'bar' ) );

		$this->manager->setAuthenticationSessionData( 'foo', 'foo!' );
		$this->manager->setAuthenticationSessionData( 'bar', 'bar!' );
		$this->manager->removeAuthenticationSessionData( null );
		$this->assertNull( $this->manager->getAuthenticationSessionData( 'foo' ) );
		$this->assertNull( $this->manager->getAuthenticationSessionData( 'bar' ) );
	}

	public function testCanLinkAccounts() {
		$types = [
			PrimaryAuthenticationProvider::TYPE_CREATE => false,
			PrimaryAuthenticationProvider::TYPE_LINK => true,
			PrimaryAuthenticationProvider::TYPE_NONE => false,
		];

		foreach ( $types as $type => $can ) {
			$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
			$mock->method( 'getUniqueId' )->willReturn( $type );
			$mock->method( 'accountCreationType' )
				->willReturn( $type );
			$this->primaryauthMocks = [ $mock ];
			$this->initializeManager( true );
			$this->assertSame( $can, $this->manager->canLinkAccounts(), $type );
		}
	}

	public function testBeginAccountLink() {
		$user = $this->getTestSysop()->getUser();
		$this->initializeManager();

		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_LINK_STATE, 'test' );
		try {
			$this->manager->beginAccountLink( $user, [], 'http://localhost/' );
			$this->fail( 'Expected exception not thrown' );
		} catch ( LogicException $ex ) {
			$this->assertEquals( 'Account linking is not possible', $ex->getMessage() );
		}
		$this->assertNull( $this->request->getSession()->getSecret( AuthManager::ACCOUNT_LINK_STATE ) );

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_LINK );
		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );

		$ret = $this->manager->beginAccountLink( new User, [], 'http://localhost/' );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'noname', $ret->message->getKey() );

		$ret = $this->manager->beginAccountLink(
			User::newFromName( 'UTDoesNotExist' ), [], 'http://localhost/'
		);
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'authmanager-userdoesnotexist', $ret->message->getKey() );

		// Request fails validate()
		$invalidReq = $this->getMockBuilder( AuthenticationRequest::class )
			->onlyMethods( [ 'validate' ] )
			->getMockForAbstractClass();
		$invalidReq->expects( $this->any() )
			->method( 'validate' )
			->willReturn( StatusValue::newFatal( 'invalid' ) );
		$this->logger->setCollect( true );
		$ret = $this->manager->beginAccountLink(
			$this->getTestUser()->getUser(), [ $invalidReq ], 'http://localhost/' );
		$this->logger->setCollect( false );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'invalid', $ret->message->getKey() );
		$this->assertNull( $this->request->getSession()->getSecret( 'AuthManager::accountLinkState' ) );
		$this->assertSame( [ [ LogLevel::DEBUG, 'Account linking failed at AuthRequest validation' ] ],
			$this->logger->getBuffer() );
	}

	public function testContinueAccountLink() {
		$user = $this->getTestSysop()->getUser();
		$this->initializeManager();

		$session = [
			'userid' => $user->getId(),
			'username' => $user->getName(),
			'returnToUrl' => 'http://localhost/',
			'providerIds' => [ 'preauth' => [], 'primaryauth' => [ 'X' ], 'secondaryauth' => [] ],
			'primary' => 'X',
			'continueRequests' => [],
		];

		try {
			$this->manager->continueAccountLink( [] );
			$this->fail( 'Expected exception not thrown' );
		} catch ( LogicException $ex ) {
			$this->assertEquals( 'Account linking is not possible', $ex->getMessage() );
		}

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'X' );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_LINK );
		$mock->method( 'beginPrimaryAccountLink' )
			->willReturn( AuthenticationResponse::newFail( $this->message( 'fail' ) ) );
		$this->primaryauthMocks = [ $mock ];
		$this->initializeManager( true );

		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_LINK_STATE, null );
		$ret = $this->manager->continueAccountLink( [] );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'authmanager-link-not-in-progress', $ret->message->getKey() );

		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_LINK_STATE,
			[ 'username' => $user->getName() . '<>' ] + $session );
		$ret = $this->manager->continueAccountLink( [] );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'noname', $ret->message->getKey() );
		$this->assertNull( $this->request->getSession()->getSecret( AuthManager::ACCOUNT_LINK_STATE ) );

		$id = $user->getId();
		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_LINK_STATE,
			[ 'userid' => $id + 1 ] + $session );
		try {
			$ret = $this->manager->continueAccountLink( [] );
			$this->fail( 'Expected exception not thrown' );
		} catch ( UnexpectedValueException $ex ) {
			$this->assertEquals(
				"User \"{$user->getName()}\" is valid, but ID $id !== " . ( $id + 1 ) . '!',
				$ex->getMessage()
			);
		}
		$this->assertNull( $this->request->getSession()->getSecret( AuthManager::ACCOUNT_LINK_STATE ) );

		// Request fails validate()
		$invalidReq = $this->getMockBuilder( AuthenticationRequest::class )
			->onlyMethods( [ 'validate' ] )
			->getMockForAbstractClass();
		$invalidReq->expects( $this->any() )
			->method( 'validate' )
			->willReturn( StatusValue::newFatal( 'invalid' ) );
		$this->request->getSession()->setSecret( AuthManager::ACCOUNT_LINK_STATE,
			[ 'continueRequests' => [ $invalidReq ] ] + $session );
		$this->logger->setCollect( true );
		$ret = $this->manager->continueAccountLink( [ $invalidReq ] );
		$this->logger->setCollect( false );
		$this->assertSame( AuthenticationResponse::FAIL, $ret->status );
		$this->assertSame( 'invalid', $ret->message->getKey() );
		$this->assertNull( $this->request->getSession()->getSecret( AuthManager::ACCOUNT_LINK_STATE ) );
		$this->assertSame( [ [ LogLevel::DEBUG, 'Account linking failed at AuthRequest validation' ] ],
			$this->logger->getBuffer() );
	}

	/**
	 * @dataProvider provideAccountLink
	 */
	public function testAccountLink(
		StatusValue $preTest, $responses, $classPrefix = null
	) {
		$user = $this->getTestSysop()->getUser();

		$this->initializeManager();
		$req = $this->getMockForAbstractClass( AuthenticationRequest::class );
		[ $primaryResponses, $managerResponses ] = $responses( $this, $req );

		// Set up lots of mocks...
		static $count = 0;
		$classPrefix ??= 'AccountLink' . $count++;
		$req = $this->getMockForAbstractClass( AuthenticationRequest::class );
		$mocks = [];

		foreach ( [ 'pre', 'primary' ] as $key ) {
			$class = ucfirst( $key ) . 'AuthenticationProvider';
			$mocks[$key] = $this->getMockBuilder( "MediaWiki\\Auth\\Abstract$class" )
				->setMockClassName( $classPrefix . "Abstract$class" )
				->getMock();
			$mocks[$key]->method( 'getUniqueId' )
				->willReturn( $key );

			for ( $i = 2; $i <= 3; $i++ ) {
				$mocks[$key . $i] = $this->getMockBuilder( "MediaWiki\\Auth\\Abstract$class" )
					->setMockClassName( $classPrefix . $i . "Abstract$class" )
					->getMock();
				$mocks[$key . $i]->method( 'getUniqueId' )
					->willReturn( $key . $i );
			}
		}

		$mocks['pre']->method( 'testForAccountLink' )
			->willReturnCallback(
				function ( $u )
					use ( $user, $preTest )
				{
					$this->assertSame( $user->getId(), $u->getId() );
					$this->assertSame( $user->getName(), $u->getName() );
					return $preTest;
				}
			);

		$mocks['pre2']->expects( $this->atMost( 1 ) )->method( 'testForAccountLink' )
			->willReturn( StatusValue::newGood() );

		$mocks['primary']->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_LINK );
		$ct = count( $primaryResponses );
		$callback = function ( $u, $reqs ) use ( $user, $req, &$primaryResponses ) {
			$this->assertSame( $user->getId(), $u->getId() );
			$this->assertSame( $user->getName(), $u->getName() );
			$foundReq = false;
			foreach ( $reqs as $r ) {
				$this->assertSame( $user->getName(), $r->username );
				$foundReq = $foundReq || get_class( $r ) === get_class( $req );
			}
			$this->assertTrue( $foundReq, '$reqs contains $req' );
			return array_shift( $primaryResponses );
		};
		$mocks['primary']->expects( $this->exactly( min( 1, $ct ) ) )
			->method( 'beginPrimaryAccountLink' )
			->willReturnCallback( $callback );
		$mocks['primary']->expects( $this->exactly( max( 0, $ct - 1 ) ) )
			->method( 'continuePrimaryAccountLink' )
			->willReturnCallback( $callback );

		$abstain = AuthenticationResponse::newAbstain();
		$mocks['primary2']->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_LINK );
		$mocks['primary2']->expects( $this->atMost( 1 ) )->method( 'beginPrimaryAccountLink' )
			->willReturn( $abstain );
		$mocks['primary2']->expects( $this->never() )->method( 'continuePrimaryAccountLink' );
		$mocks['primary3']->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mocks['primary3']->expects( $this->never() )->method( 'beginPrimaryAccountLink' );
		$mocks['primary3']->expects( $this->never() )->method( 'continuePrimaryAccountLink' );

		$this->preauthMocks = [ $mocks['pre'], $mocks['pre2'] ];
		$this->primaryauthMocks = [ $mocks['primary3'], $mocks['primary2'], $mocks['primary'] ];
		$this->logger = new TestLogger( true, static function ( $message, $level ) {
			return $level === LogLevel::DEBUG ? null : $message;
		} );
		$this->initializeManager( true );

		$constraint = $this->logicalOr(
			$this->identicalTo( AuthenticationResponse::PASS ),
			$this->identicalTo( AuthenticationResponse::FAIL )
		);
		$providers = array_merge( $this->preauthMocks, $this->primaryauthMocks );
		$shouldInvokePostCalled = array_any(
			$managerResponses,
			static function ( $r ) {
				return $r instanceof AuthenticationResponse &&
					( $r->status === AuthenticationResponse::PASS ||
						$r->status === AuthenticationResponse::FAIL );
			}
		);
		foreach ( $providers as $p ) {
			if ( $shouldInvokePostCalled ) {
				$p->expects( $this->once() )
					->method( 'postAccountLink' )
					->willReturnCallback( function ( $userArg, $response ) use ( $user, $constraint, $p ) {
						$this->assertInstanceOf( User::class, $userArg );
						$this->assertSame( $user->getName(), $userArg->getName() );
						$this->assertInstanceOf( AuthenticationResponse::class, $response );
						$this->assertThat( $response->status, $constraint );
					} );
			} else {
				$p->expects( $this->never() )
					->method( 'postAccountLink' );
			}
		}

		$first = true;
		$expectLog = [];
		foreach ( $managerResponses as $i => $response ) {
			if ( $response instanceof AuthenticationResponse &&
				$response->status === AuthenticationResponse::PASS
			) {
				$expectLog[] = [ LogLevel::INFO, 'Account linked to {user} by {id}' ];
			}

			try {
				if ( $first ) {
					$ret = $this->manager->beginAccountLink( $user, [ $req ], 'http://localhost/' );
				} else {
					$ret = $this->manager->continueAccountLink( [ $req ] );
				}
				if ( $response instanceof Exception ) {
					$this->fail( 'Expected exception not thrown', "Response $i" );
				}
			} catch ( Exception $ex ) {
				if ( !$response instanceof Exception ) {
					throw $ex;
				}
				$this->assertEquals(
					str_replace( '{classPrefix}', $classPrefix, $response->getMessage() ),
					$ex->getMessage(),
					"Response $i, exception"
				);
				$this->assertNull( $this->request->getSession()->getSecret( AuthManager::ACCOUNT_LINK_STATE ),
					"Response $i, exception, session state" );
				return;
			}

			$this->assertSame( 'http://localhost/', $req->returnToUrl );

			$ret->message = $this->message( $ret->message );
			$this->assertResponseEquals( $response, $ret, "Response $i, response" );
			if ( $response->status === AuthenticationResponse::PASS ||
				$response->status === AuthenticationResponse::FAIL
			) {
				$this->assertNull( $this->request->getSession()->getSecret( AuthManager::ACCOUNT_LINK_STATE ),
					"Response $i, session state" );
			} else {
				$this->assertNotNull(
					$this->request->getSession()->getSecret( AuthManager::ACCOUNT_LINK_STATE ),
					"Response $i, session state"
				);
				foreach ( $ret->neededRequests as $neededReq ) {
					$this->assertEquals( AuthManager::ACTION_LINK, $neededReq->action,
						"Response $i, neededRequest action" );
				}
				$this->assertEquals(
					$ret->neededRequests,
					$this->manager->getAuthenticationRequests( AuthManager::ACTION_LINK_CONTINUE ),
					"Response $i, continuation check"
				);
			}

			$first = false;
		}

		$this->assertSame( $expectLog, $this->logger->getBuffer() );
	}

	public static function provideAccountLink() {
		$good = StatusValue::newGood();

		return [
			'Pre-link test fail in pre' => [
				StatusValue::newFatal( 'fail-from-pre' ),
				static function ( $testCase, $req ) {
					return [
						[],
						[
							AuthenticationResponse::newFail( $testCase->message( 'fail-from-pre' ) ),
						]
					];
				},
			],
			'Failure in primary' => [
				$good,
				static function ( $testCase, $req ) {
					$tmp = [
						AuthenticationResponse::newFail( $testCase->message( 'fail-from-primary' ) ),
					];
					return [
						$tmp,
						$tmp
					];
				},
			],
			'All primary abstain' => [
				$good,
				static function ( $testCase, $req ) {
					return [
						[
							AuthenticationResponse::newAbstain(),
						],
						[
							AuthenticationResponse::newFail( $testCase->message( 'authmanager-link-no-primary' ) )
						]
					];
				},
			],
			'Primary UI, then redirect, then fail' => [
				$good,
				static function ( $testCase, $req ) {
					$tmp = [
						AuthenticationResponse::newUI( [ $req ], $testCase->message( '...' ) ),
						AuthenticationResponse::newRedirect( [ $req ], '/foo.html', [ 'foo' => 'bar' ] ),
						AuthenticationResponse::newFail( $testCase->message( 'fail-in-primary-continue' ) ),
					];
					return [
						$tmp,
						$tmp
					];
				},
			],
			'Primary redirect, then abstain' => [
				$good,
				static function ( $testCase, $req ) {
					$tmp = AuthenticationResponse::newRedirect(
						[ $req ], '/foo.html', [ 'foo' => 'bar' ]
					);
					return [
						[
							$tmp,
							AuthenticationResponse::newAbstain(),
						],
						[
							$tmp,
							new DomainException(
								'{classPrefix}AbstractPrimaryAuthenticationProvider::continuePrimaryAccountLink() returned ABSTAIN'
							)
						]
					];
				},
				'AccountLinkRedirect',
			],
			'Primary UI, then pass' => [
				$good,
				static function ( $testCase, $req ) {
					$tmp = AuthenticationResponse::newUI( [ $req ], $testCase->message( '...' ) );
					return [
						[
							$tmp,
							AuthenticationResponse::newPass(),
						],
						[
							$tmp,
							AuthenticationResponse::newPass( '' ),
						]
					];
				},
			],
			'Primary pass' => [
				$good,
				static function ( $testCase, $req ) {
					return [
						[
							AuthenticationResponse::newPass( '' ),
						],
						[
							AuthenticationResponse::newPass( '' ),
						]
					];
				},
			],
		];
	}

	public function testSetRequestContextUserFromSessionUser() {
		$user = $this->getTestUser()->getUser();
		$context = RequestContext::getMain();
		$context->setUser( $this->getTestUser()->getUser() );
		$context->getRequest()->getSession()->setUser( $user );
		$this->assertSame( $context->getRequest()->getSession()->getUser()->getName(), $context->getUser()->getName() );

		// Update the session with a new user, but leave the context user as the old user
		$newSessionUser = $this->getTestUser( 'sysop' )->getUser();
		$context->getRequest()->getSession()->setUser( $newSessionUser );
		$this->assertNotSame( $newSessionUser->getName(), $context->getUser()->getName() );

		$authManager = $this->getServiceContainer()->getAuthManager();
		$authManager->setRequestContextUserFromSessionUser();
		$this->assertSame( $context->getRequest()->getSession()->getUser()->getName(), $newSessionUser->getName() );
		$this->assertSame( $context->getRequest()->getSession()->getUser()->getName(), $context->getUser()->getName() );
	}

	/**
	 * @dataProvider provideAccountCreationAuthenticationRequestTestCases
	 *
	 * @param Closure $userProvider Closure returning the user performing the account creation
	 * @param string[] $expectedReqsByLevel Map of expected auth request classes keyed by requirement level
	 */
	public function testDefaultAccountCreationAuthenticationRequests(
		Closure $userProvider,
		array $expectedReqsByLevel
	): void {
		// Test the default primary and secondary authentication providers
		// irrespective of any potentially conflicting local configuration.
		$authConfig = $this->getServiceContainer()
			->getConfigSchema()
			->getDefaultFor( MainConfigNames::AuthManagerAutoConfig );

		$this->overrideConfigValues( [
			MainConfigNames::AuthManagerConfig => null,
			MainConfigNames::AuthManagerAutoConfig => $authConfig
		] );

		$authManager = $this->getServiceContainer()->getAuthManager();
		$userProvider = $userProvider->bindTo( $this );

		$reqs = $authManager->getAuthenticationRequests( AuthManager::ACTION_CREATE, $userProvider() );

		$reqsByLevel = [];
		foreach ( $reqs as $req ) {
			$reqsByLevel[$req->required][] = get_class( $req );
		}

		foreach ( $expectedReqsByLevel as $level => $expectedReqs ) {
			$reqs = $reqsByLevel[$level] ?? [];
			sort( $reqs );
			sort( $expectedReqs );

			$this->assertSame( $expectedReqs, $reqs );
		}
	}

	public static function provideAccountCreationAuthenticationRequestTestCases(): iterable {
		// phpcs:disable Squiz.Scope.StaticThisUsage.Found
		yield 'account creation on behalf of anonymous user' => [
			fn (): User => $this->getServiceContainer()->getUserFactory()->newAnonymous( '127.0.0.1' ),
			[
				AuthenticationRequest::OPTIONAL => [],
				AuthenticationRequest::REQUIRED => [
					UserDataAuthenticationRequest::class,
					UsernameAuthenticationRequest::class
				],
				AuthenticationRequest::PRIMARY_REQUIRED => [ PasswordAuthenticationRequest::class ]
			]
		];

		yield 'account creation on behalf of temporary user' => [
			function (): User {
				$req = new FauxRequest();
				return $this->getServiceContainer()
					->getTempUserCreator()
					->create( null, $req )
					->getUser();
			},
			[
				AuthenticationRequest::OPTIONAL => [],
				AuthenticationRequest::REQUIRED => [
					UserDataAuthenticationRequest::class,
					UsernameAuthenticationRequest::class
				],
				AuthenticationRequest::PRIMARY_REQUIRED => [ PasswordAuthenticationRequest::class ]
			]
		];

		yield 'account creation on behalf of registered user' => [
			fn (): User => $this->getTestUser()->getUser(),
			[
				AuthenticationRequest::OPTIONAL => [ CreationReasonAuthenticationRequest::class ],
				AuthenticationRequest::REQUIRED => [
					UserDataAuthenticationRequest::class,
					UsernameAuthenticationRequest::class
				],
				AuthenticationRequest::PRIMARY_REQUIRED => [
					PasswordAuthenticationRequest::class,
					TemporaryPasswordAuthenticationRequest::class
				]
			]
		];
		// phpcs:enable
	}

	public function testTemporaryAccountNamedAccountCreation() {
		$tempAccount = $this->getServiceContainer()->getTempUserCreator()->create( null, new FauxRequest() )->getUser();
		$this->clearHook( 'UserLogout' );
		$this->clearHook( 'SaveUserOptions' );
		$this->mergeMwGlobalArrayValue(
			'wgRevokePermissions',
			[
				'temp' => [
					'createaccount' => false
				]
			]
		);
		$primaryAuthProvider = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$primaryAuthProvider->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$primaryAuthProvider->method( 'continuePrimaryAuthentication' )->willReturn( AuthenticationResponse::PASS );
		$primaryAuthProvider->method( 'testForAccountCreation' )->willReturn( StatusValue::newGood() );
		$primaryAuthProvider->method( 'beginPrimaryAccountCreation' )->willReturn( AuthenticationResponse::newPass() );
		$primaryAuthProvider->method( 'testUserForCreation' )->willReturn( StatusValue::newGood() );
		$primaryAuthProvider->method( 'getUniqueId' )->willReturn( __METHOD__ );
		$this->primaryauthMocks = [ $primaryAuthProvider ];
		$this->logger = new TestLogger( true, static fn ( $message, $level ) => $message );
		$this->initializeManager();
		$this->logger->setCollectContext( true );
		$this->logger->setCollect( true );
		$initialToken = $tempAccount->getToken();

		$usernameAuthRequest = new UsernameAuthenticationRequest();
		$usernameAuthRequest->username = ucfirst( wfRandomString() );
		$userDataAuthRequest = new UserDataAuthenticationRequest();
		$userDataAuthRequest->username = $tempAccount->getName();
		$session = $this->request->getSession();
		$session->setUser( $tempAccount );
		$this->manager->setRequestContextUserFromSessionUser();
		$session->set( 'TempUser:name', $tempAccount->getName() );
		$result = $this->manager->beginAccountCreation( $tempAccount, [
			$usernameAuthRequest,
			$userDataAuthRequest
		], '' );
		$this->assertSame( $usernameAuthRequest->username, $result->username );
		$this->assertSame( AuthenticationResponse::PASS, $result->status );
		$this->assertSame(
			[ 'username' => $usernameAuthRequest->username, 'creator' => '127.0.0.1' ],
			// Check the context variables on the last message passed to the logger
			$this->logger->getBuffer()[0][2]
		);
		$this->assertNotEquals( $initialToken, $tempAccount->getToken() );
		$this->assertSame( null, $this->request->getSession()->get( 'TempUser:name' ) );
	}

	public function testTemporaryAccountLoginToNamedAccount() {
		$this->overrideConfigValue( MainConfigNames::SessionProviders, [ [ 'class' => DummySessionProvider::class ] ] );
		$tempAccount = $this->getServiceContainer()->getTempUserCreator()->create( null, new FauxRequest() )->getUser();
		$username = self::usernameForCreation();
		$req = $this->createMock( AuthenticationRequest::class );

		$mock = $this->createMock( AbstractPrimaryAuthenticationProvider::class );
		$mock->method( 'getUniqueId' )->willReturn( 'primary' );
		$mock->method( 'beginPrimaryAuthentication' )
			->willReturn( AuthenticationResponse::newPass( $username ) );
		$mock->method( 'accountCreationType' )
			->willReturn( PrimaryAuthenticationProvider::TYPE_CREATE );
		$mock->method( 'testUserExists' )->willReturn( true );
		$mock->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );

		$mock2 = $this->createMock( AbstractSecondaryAuthenticationProvider::class );
		$mock2->method( 'getUniqueId' )
			->willReturn( 'secondary' );
		$mock2->method( 'beginSecondaryAuthentication' )
			->willReturn( AuthenticationResponse::newUI( [ $req ], $this->message( '...' ) ) );
		$mock2->method( 'continueSecondaryAuthentication' )
			->willReturn( AuthenticationResponse::newAbstain() );
		$mock2->method( 'testUserForCreation' )
			->willReturn( StatusValue::newGood() );

		$this->primaryauthMocks = [ $mock ];
		$this->secondaryauthMocks = [ $mock2 ];
		$this->initializeManager();
		$this->manager->setLogger( new NullLogger() );
		$session = $this->request->getSession();
		$session->setUser( $tempAccount );
		$this->manager->setRequestContextUserFromSessionUser();
		$session->set( 'TempUser:name', $tempAccount->getName() );
		$this->assertTrue( $this->request->getSession()->getUser()->isTemp() );
		$this->assertEquals( $tempAccount->getName(), $session->get( 'TempUser:name' ) );
		$this->assertTrue( RequestContext::getMain()->getUser()->isTemp() );

		$callback = $this->callback( static function ( $user ) use ( $username ) {
			return $user->getName() === $username;
		} );

		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->never() );

		$ret = $this->manager->beginAuthentication( [], 'http://localhost/' );
		$this->unhook( 'UserLoggedIn' );
		$this->assertSame( AuthenticationResponse::UI, $ret->status );

		$this->hook( 'UserLoggedIn', UserLoggedInHook::class, $this->once() )
			->with( $callback );
		$ret = $this->manager->continueAuthentication( [] );
		$this->unhook( 'UserLoggedIn' );
		$this->assertSame( AuthenticationResponse::PASS, $ret->status );
		$this->assertSame( $username, $ret->username );
		$session = $this->manager->getRequest()->getSession();
		$this->assertFalse( $session->getUser()->isTemp() );
		$this->assertTrue( $session->getUser()->isNamed() );
		$this->assertEquals( $username, $session->getUser()->getName() );
		$this->assertNull( $session->get( 'TempUser:name' ) );
	}

	/**
	 * Matcher for user objects
	 */
	private function userEqualTo( User $user ): Constraint {
		return $this->callback( static fn ( User $otherUser ) =>
			$user->getId() === $otherUser->getId() && $user->getName() === $otherUser->getName()
		);
	}

}
