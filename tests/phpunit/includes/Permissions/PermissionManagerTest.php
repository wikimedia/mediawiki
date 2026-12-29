<?php

namespace MediaWiki\Tests\Integration\Permissions;

use MediaWiki\Actions\Action;
use MediaWiki\Api\ApiMessage;
use MediaWiki\Auth\AuthManager;
use MediaWiki\Block\AnonIpBlockTarget;
use MediaWiki\Block\BlockActionInfo;
use MediaWiki\Block\CompositeBlock;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Block\Restriction\ActionRestriction;
use MediaWiki\Block\Restriction\CreatePageNamespaceRestriction;
use MediaWiki\Block\Restriction\NamespaceRestriction;
use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\Block\SystemBlock;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use MediaWiki\Page\CacheKeyHelper;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Permissions\PermissionStatus;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Request\WebRequest;
use MediaWiki\Session\Session;
use MediaWiki\Session\SessionId;
use MediaWiki\Tests\Session\TestUtils;
use MediaWiki\Tests\Unit\MockBlockTrait;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserGroupMembership;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiLangTestCase;
use StatusValue;
use stdClass;
use TestAllServiceOptionsUsed;
use Wikimedia\Message\ListType;
use Wikimedia\ScopedCallback;
use Wikimedia\TestingAccessWrapper;
use Wikimedia\Timestamp\TimestampFormat as TS;

/**
 * For the pure unit tests, see \MediaWiki\Tests\Unit\Permissions\PermissionManagerTest.
 *
 * @group Database
 * @covers \MediaWiki\Permissions\PermissionManager
 */
class PermissionManagerTest extends MediaWikiLangTestCase {
	use TestAllServiceOptionsUsed;
	use MockBlockTrait;
	use TempUserTestTrait;

	protected string $userName;
	protected Title $title;
	protected User $user;
	protected User $anonUser;
	protected User $userUser;
	protected User $altUser;

	private const USER_TALK_PAGE = '<user talk page>';

	protected function setUp(): void {
		parent::setUp();

		$localZone = 'UTC';
		$localOffset = date( 'Z' ) / 60;

		$this->overrideConfigValues( [
			MainConfigNames::BlockDisablesLogin => false,
			MainConfigNames::Localtimezone => $localZone,
			MainConfigNames::LocalTZoffset => $localOffset,
			MainConfigNames::ImplicitRights => [
				'limitabletest'
			],
			MainConfigNames::RevokePermissions => [
				'formertesters' => [
					'runtest' => true
				]
			],
			MainConfigNames::AvailableRights => [
				'test',
				'runtest',
				'writetest',
				'nukeworld',
				'modifytest',
				'editmyoptions',
				'editinterface',

				// Interface admin
				'editsitejs',
				'edituserjs',

				// Admin
				'delete',
				'undelete',
				'deletedhistory',
				'deletedtext',
			],
			MainConfigNames::RestrictedGroups => [],
			MainConfigNames::ReauthenticateForActions => [
				'editsitejs' => 'editsitejscss',
			]
		] );

		$this->setGroupPermissions( [
			'unittesters' => [
				'test' => true,
				'runtest' => true,
				'writetest' => false,
				'nukeworld' => false,
			],
			'testwriters' => [
				'test' => true,
				'writetest' => true,
				'modifytest' => true,
			],
			'*' => [
				'editmyoptions' => true,
			],
			'deleted-viewer' => [
				'deletedhistory' => true,
				'deletedtext' => true,
				'viewsuppressed' => true,
			],
			'interface-admin' => [
				'editalluserpages' => true,
				'editinterface' => true,
				'editsitejs' => true,
				'edituserjs' => true,
			],
			'sysop' => [
				'editalluserpages' => true,
				'editinterface' => true,
				'delete' => true,
				'undelete' => true,
				'deletedhistory' => true,
				'deletedtext' => true,
			],
		] );

		// Without this testUserBlock will use a non-English context on non-English MediaWiki
		// installations (because of how Title::checkUserBlock is implemented) and fail.
		RequestContext::resetMain();

		$this->userName = 'Useruser';
		$altUserName = 'Altuseruser';
		date_default_timezone_set( $localZone );

		/**
		 * TODO: We should provision title object(s) via providers not in here
		 * in order for us to avoid setting mInterwiki via reflection property.
		 */
		$this->title = Title::makeTitle( NS_MAIN, "Main Page" );
		if ( !isset( $this->userUser ) || !( $this->userUser instanceof User ) ) {
			$this->userUser = User::newFromName( $this->userName );

			if ( !$this->userUser->isRegistered() ) {
				$this->userUser = User::createNew( $this->userName, [
					"email" => "test@example.com",
					"real_name" => "Test User" ] );
				$this->userUser->load();
			}

			$this->altUser = User::newFromName( $altUserName );
			if ( !$this->altUser->isRegistered() ) {
				$this->altUser = User::createNew( $altUserName, [
					"email" => "alttest@example.com",
					"real_name" => "Test User Alt" ] );
				$this->altUser->load();
			}

			$this->anonUser = User::newFromId( 0 );

			$this->user = $this->userUser;
		}
	}

	protected function setTitle( $ns, $title = "Main_Page" ) {
		$this->title = Title::makeTitle( $ns, $title );
	}

	protected function setUser( $userName = null ) {
		if ( $userName === 'anon' ) {
			$this->user = $this->anonUser;
		} elseif ( $userName === null || $userName === $this->userName ) {
			$this->user = $this->userUser;
		} else {
			$this->user = $this->altUser;
		}
	}

	/**
	 * @dataProvider provideSpecialsAndNSPermissions
	 */
	public function testSpecialsAndNSPermissions(
		$namespace,
		$userPerms,
		$namespaceProtection,
		$expectedPermErrors,
		$expectedUserCan
	) {
		$this->setUser( $this->userName );
		$this->setTitle( $namespace );

		$this->mergeMwGlobalArrayValue( 'wgNamespaceProtection', $namespaceProtection );
		$this->overrideConfigValue(
			MainConfigNames::NamespaceProtection,
			$namespaceProtection + [ NS_MEDIAWIKI => 'editinterface' ]
		);

		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		$this->overrideUserPermissions( $this->user, $userPerms );

		$this->assertEquals(
			$expectedPermErrors,
			$permissionManager->getPermissionErrors( 'bogus', $this->user, $this->title )
		);
		$this->assertSame(
			$expectedUserCan,
			$permissionManager->userCan( 'bogus', $this->user, $this->title )
		);
	}

	public static function provideSpecialsAndNSPermissions() {
		yield [
			'namespace' => NS_SPECIAL,
			'userPerms' => [],
			'namespaceProtection' => [],
			'expectedPermErrors' => [ [ 'badaccess-group0' ], [ 'ns-specialprotected' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_MAIN,
			'userPerms' => [ 'bogus' ],
			'namespaceProtection' => [],
			'expectedPermErrors' => [],
			'expectedUserCan' => true,
		];
		yield [
			'namespace' => NS_MAIN,
			'userPerms' => [],
			'namespaceProtection' => [],
			'expectedPermErrors' => [ [ 'badaccess-group0' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_USER,
			'userPerms' => [],
			'namespaceProtection' => [ NS_USER => [ 'bogus' ] ],
			'expectedPermErrors' => [ [ 'badaccess-group0' ], [ 'namespaceprotected', 'User', 'bogus' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_MEDIAWIKI,
			'userPerms' => [ 'bogus' ],
			'namespaceProtection' => [],
			'expectedPermErrors' => [ [ 'protectedinterface', 'bogus' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_MAIN,
			'userPerms' => [ 'bogus' ],
			'namespaceProtection' => [],
			'expectedPermErrors' => [],
			'expectedUserCan' => true,
		];
	}

	public function testCascadingSourcesRestrictions() {
		$this->setTitle( NS_MAIN, "Test page" );
		$this->overrideUserPermissions( $this->user, [ "edit", "bogus", 'createpage' ] );

		$rs = $this->getServiceContainer()->getRestrictionStore();
		$wrapper = TestingAccessWrapper::newFromObject( $rs );
		$wrapper->cache = [ CacheKeyHelper::getKeyForPage( $this->title ) => [
			'cascade_sources' => [
				[
					Title::makeTitle( NS_MAIN, "Bogus" ),
					Title::makeTitle( NS_MAIN, "UnBogus" )
				],
				[
					"bogus" => [ 'bogus', "sysop", "protect", "" ],
				],
				[
					Title::makeTitle( NS_MAIN, "Bogus" ),
					Title::makeTitle( NS_MAIN, "UnBogus" )
				],
				[]
			],
		] ];

		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		$this->assertFalse( $permissionManager->userCan( 'bogus', $this->user, $this->title ) );
		$this->assertEquals( [
			[ "cascadeprotected", 2, "* [[:Bogus]]\n* [[:UnBogus]]\n", 'bogus' ] ],
			$permissionManager->getPermissionErrors(
				'bogus', $this->user, $this->title ) );

		$this->assertTrue( $permissionManager->userCan( 'edit', $this->user, $this->title ) );
		$this->assertEquals(
			[],
			$permissionManager->getPermissionErrors( 'edit', $this->user, $this->title )
		);
	}

	public function testCascadingSourcesRestrictionsForFile() {
		$this->setTitle( NS_FILE, 'Test.jpg' );
		$this->overrideUserPermissions( $this->user, [ 'edit', 'move', 'upload', 'movefile', 'createpage' ] );

		$rs = $this->getServiceContainer()->getRestrictionStore();
		$wrapper = TestingAccessWrapper::newFromObject( $rs );
		$wrapper->cache = [ CacheKeyHelper::getKeyForPage( $this->title ) => [
				'cascade_sources' => [
					[
						Title::makeTitle( NS_MAIN, 'FileTemplate' ),
						Title::makeTitle( NS_MAIN, 'FileUser' )
					],
					[
						'edit' => [ 'sysop' ],
					],
					[
						Title::makeTitle( NS_MAIN, 'FileTemplate' )
					],
					[
						Title::makeTitle( NS_MAIN, 'FileUser' )
					]
				],
			] ];

		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		$this->assertFalse( $permissionManager->userCan( 'upload', $this->user, $this->title ) );
		$this->assertEquals( [
			[ 'cascadeprotected', 2, "* [[:FileTemplate]]\n* [[:FileUser]]\n", 'upload' ] ],
			$permissionManager->getPermissionErrors( 'upload', $this->user, $this->title )
		);

		$this->assertFalse( $permissionManager->userCan( 'move', $this->user, $this->title ) );
		$this->assertEquals( [
			[ 'cascadeprotected', 2, "* [[:FileTemplate]]\n* [[:FileUser]]\n", 'move' ] ],
			$permissionManager->getPermissionErrors( 'move', $this->user, $this->title )
		);

		$this->assertFalse( $permissionManager->userCan( 'edit', $this->user, $this->title ) );
		$this->assertEquals( [
			[ 'cascadeprotected', 2, "* [[:FileTemplate]]\n* [[:FileUser]]\n", 'edit' ] ],
			$permissionManager->getPermissionErrors( 'edit', $this->user, $this->title )
		);
	}

	/**
	 * @dataProvider provideActionPermissions
	 */
	public function testActionPermissions(
		$namespace,
		$titleOverrides,
		$action,
		$userPerms,
		$expectedPermErrors,
		$expectedUserCan
	) {
		$this->overrideConfigValue( MainConfigNames::LanguageCode, 'qqx' );
		$this->setTitle( $namespace, "Test page" );

		$this->overrideUserPermissions( $this->user, $userPerms );

		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		$rs = $this->getServiceContainer()->getRestrictionStore();
		$wrapper = TestingAccessWrapper::newFromObject( $rs );
		$wrapper->cache = [ CacheKeyHelper::getKeyForPage( $this->title ) => [
			'create_protection' => [
				'permission' => $titleOverrides['protectedPermission'] ?? '',
				'user' => $this->user->getId(),
				'expiry' => 'infinity',
				'reason' => 'test',
			],
			'has_cascading' => false,
			// XXX This is bogus, restrictions won't be empty if there's create protection
			'restrictions' => [],
		] ];

		if ( isset( $titleOverrides['interwiki'] ) ) {
			$reflectedTitle = TestingAccessWrapper::newFromObject( $this->title );
			$reflectedTitle->mInterwiki = $titleOverrides['interwiki'];
		}

		$this->assertEquals(
			$expectedPermErrors,
			$permissionManager->getPermissionErrors( $action, $this->user, $this->title )
		);
		$this->assertSame(
			$expectedUserCan,
			$permissionManager->userCan( $action, $this->user, $this->title )
		);
	}

	public static function provideActionPermissions() {
		// title overrides can include "protectedPermission" to override
		// $title->mTitleProtection['permission'], and "interwiki" to override
		// $title->mInterwiki, for the few cases those are needed
		yield [
			'namespace' => NS_MAIN,
			'titleOverrides' => [],
			'action' => 'create',
			'userPerms' => [ 'createpage' ],
			'expectedPermErrors' => [ [ 'titleprotected', 'Useruser', 'test' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_MAIN,
			'titleOverrides' => [ 'protectedPermission' => 'editprotected' ],
			'action' => 'create',
			'userPerms' => [ 'createpage', 'protect' ],
			'expectedPermErrors' => [ [ 'titleprotected', 'Useruser', 'test' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_MAIN,
			'titleOverrides' => [ 'protectedPermission' => 'editprotected' ],
			'action' => 'create',
			'userPerms' => [ 'createpage', 'editprotected' ],
			'expectedPermErrors' => [],
			'expectedUserCan' => true,
		];
		yield [
			'namespace' => NS_MEDIA,
			'titleOverrides' => [],
			'action' => 'move',
			'userPerms' => [ 'move' ],
			'expectedPermErrors' => [ [ 'immobile-source-namespace', 'Media' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_HELP,
			'titleOverrides' => [],
			'action' => 'move',
			'userPerms' => [ 'move' ],
			'expectedPermErrors' => [],
			'expectedUserCan' => true,
		];
		yield [
			'namespace' => NS_HELP,
			'titleOverrides' => [ 'interwiki' => 'no' ],
			'action' => 'move',
			'userPerms' => [ 'move' ],
			'expectedPermErrors' => [ [ 'immobile-source-page' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_MEDIA,
			'titleOverrides' => [],
			'action' => 'move-target',
			'userPerms' => [ 'move' ],
			'expectedPermErrors' => [ [ 'immobile-target-namespace', 'Media' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_HELP,
			'titleOverrides' => [],
			'action' => 'move-target',
			'userPerms' => [ 'move' ],
			'expectedPermErrors' => [],
			'expectedUserCan' => true,
		];
		yield [
			'namespace' => NS_HELP,
			'titleOverrides' => [ 'interwiki' => 'no' ],
			'action' => 'move-target',
			'userPerms' => [ 'move' ],
			'expectedPermErrors' => [ [ 'immobile-target-page' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_MAIN,
			'titleOverrides' => [],
			'action' => 'edit',
			'userPerms' => [ 'createpage', 'edit' ],
			'expectedPermErrors' => [ [ 'titleprotected', 'Useruser', 'test' ] ],
			'expectedUserCan' => false,
		];
		yield [
			'namespace' => NS_MAIN,
			'titleOverrides' => [],
			'action' => 'edit',
			'userPerms' => [ 'edit' ],
			'expectedPermErrors' => [
				[ 'nocreate-loggedin' ],
				[ 'badaccess-group0' ],
				[ 'titleprotected', 'Useruser', 'test' ]
			],
			'expectedUserCan' => false,
		];
	}

	/**
	 * @dataProvider provideUserPageEditPermissions
	 */
	public function testUserPageEditPermissions(
		int $namespace,
		string $pageTitle,
		string $action,
		array $userPerms,
		array $expectedPermErrors,
		bool $expectedUserCan
	): void {
		$this->overrideConfigValue( MainConfigNames::RestrictUserPageEditing, true );
		$this->setTitle( $namespace, $pageTitle );

		$this->overrideUserPermissions( $this->user, $userPerms );

		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		$permErrors = $permissionManager->getPermissionErrors( $action, $this->user, $this->title );

		$this->assertSame(
			$expectedPermErrors,
			array_map( static fn ( $error ) => $error[0], $permErrors )
		);
		$this->assertSame(
			$expectedUserCan,
			$permissionManager->userCan( $action, $this->user, $this->title )
		);
	}

	public static function provideUserPageEditPermissions() {
		yield 'Own user page edit allowed' => [
			NS_USER,
			'Useruser/subpage',
			'edit',
			[ 'edit', 'createpage' ],
			[],
			true,
		];

		yield 'Other user page edit denied' => [
			NS_USER,
			'Altuseruser/subpage',
			'edit',
			[ 'edit', 'createpage' ],
			[ 'badaccess-groups' ],
			false,
		];

		yield 'Other user page edit with editalluserpages allowed' => [
			NS_USER,
			'Altuseruser/subpage',
			'edit',
			[ 'edit', 'createpage', 'editalluserpages' ],
			[],
			true,
		];

		yield 'Other user page move denied' => [
			NS_USER,
			'Altuseruser/subpage',
			'move',
			[ 'move' ],
			[ 'badaccess-groups' ],
			false,
		];

		yield 'Other user page move target denied' => [
			NS_USER,
			'Altuseruser/subpage',
			'move-target',
			[ 'move' ],
			[ 'badaccess-groups' ],
			false,
		];

		yield 'Non-user page edit allowed' => [
			NS_MAIN,
			'Test page',
			'edit',
			[ 'edit', 'createpage' ],
			[],
			true,
		];
	}

	public function testEditActionPermissionWithExistingPage() {
		$title = $this->getExistingTestPage( 'test page' )->getTitle();

		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		$this->overrideUserPermissions( $this->user, [ 'edit' ] );

		$this->assertSame( [], $permissionManager->getPermissionErrors( 'edit', $this->user, $title ) );
		$this->assertTrue( $permissionManager->userCan( 'edit', $this->user, $title ) );
	}

	public function testAutocreatePermissionsHack() {
		$this->enableAutoCreateTempUser();
		$this->overrideConfigValue( MainConfigNames::GroupPermissions, [
			'*' => [ 'edit' => false ],
			'temp' => [ 'edit' => true, 'createpage' => true ],
		] );
		$services = $this->getServiceContainer();
		$permissionManager = $services->getPermissionManager();
		$user = $services->getUserFactory()->newAnonymous();
		$title = $this->getNonexistingTestPage()->getTitle();
		$this->assertNotEmpty(
			$permissionManager->getPermissionErrors(
				'edit',
				$user,
				$title
			)
		);
		$this->assertSame(
			[],
			$permissionManager->getPermissionErrors(
				'edit',
				$user,
				$title,
				PermissionManager::RIGOR_QUICK
			)
		);
	}

	/**
	 * @dataProvider provideTestCheckUserBlockActions
	 */
	public function testCheckUserBlockActions( $block, $restriction, $expected ) {
		$this->overrideConfigValues( [
			MainConfigNames::EmailConfirmToEdit => false,
		] );

		if ( $restriction ) {
			$pageRestriction = new PageRestriction( 0, $this->title->getArticleID() );
			$pageRestriction->setTitle( $this->title );
			$block->setRestrictions( [ $pageRestriction ] );
		}

		$user = $this->createUserWithBlock( $block );

		$this->overrideUserPermissions( $user, [
			'createpage',
			'edit',
			'move',
			'rollback',
			'patrol',
			'upload',
			'purge'
		] );

		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		// Check that user is blocked or unblocked from specific actions using getPermissionErrors
		foreach ( $expected as $action => $blocked ) {
			$expectedErrorCount = $blocked ? 1 : 0;
			$this->assertCount(
				$expectedErrorCount,
				$permissionManager->getPermissionErrors(
					$action,
					$user,
					$this->title
				),
				"Number of permission errors for action \"$action\""
			);
		}

		// Check that user is blocked or unblocked from specific actions using getApplicableBlock
		foreach ( $expected as $action => $blocked ) {
			$this->assertSame(
				$blocked,
				$permissionManager->getApplicableBlock(
					$action,
					$user,
					PermissionManager::RIGOR_FULL,
					$this->title,
					null
				) !== null,
				"Block returned by getApplicableBlock() for action \"$action\""
			);
		}

		// quickUserCan should ignore user blocks
		$this->assertTrue(
			$permissionManager->quickUserCan( 'move-target', $this->user, $this->title )
		);
	}

	/**
	 * Create a user that is blocked in global state
	 *
	 * @param array $options $block
	 * @return User
	 */
	private function createUserWithBlock( $options = [] ) {
		$newUser = new User();
		$newUser->setId( 12345 );
		$newUser->setName( 'BlockedUser' );

		$this->installMockBlockManager( $options, $newUser );
		return $newUser;
	}

	/**
	 * Regression test for T348451
	 */
	public function testGetApplicableBlockForSpecialPage() {
		$block = new DatabaseBlock( [
			'target' => new AnonIpBlockTarget( '127.0.8.1' ),
			'by' => new UserIdentityValue( 100, 'TestUser' ),
			'auto' => true,
		] );

		$user = $this->createUserWithBlock( $block );
		$title = Title::makeTitle( NS_SPECIAL, 'Blankpage' );

		$this->overrideUserPermissions( $user, [
			'createpage',
			'edit',
		] );

		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		// The block is applicable even if the target page is a special page
		// for which we cannot instantiate an Action object.
		$this->assertSame(
			$block,
			$permissionManager->getApplicableBlock(
				'edit',
				$user,
				PermissionManager::RIGOR_FULL,
				$title,
				null
			)
		);
	}

	/**
	 * Regression test for T350202
	 */
	public function testGetApplicableBlockForImplicitRight() {
		$block = new DatabaseBlock( [
			'target' => new AnonIpBlockTarget( '127.0.8.1' ),
			'by' => new UserIdentityValue( 100, 'TestUser' ),
			'auto' => true,
		] );

		$user = $this->createUserWithBlock( $block );
		$title = Title::makeTitle( NS_MAIN, 'Test' );

		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		// The block is not applicable because the purge permission is implicit.
		$this->assertNull(
			$permissionManager->getApplicableBlock(
				'purge',
				$user,
				PermissionManager::RIGOR_FULL,
				$title,
				null
			)
		);
	}

	public function testCreatePageNamespaceRestrictionBlocksOnlyCreationInNamespace() {
		$block = new DatabaseBlock( [
			'target' => new AnonIpBlockTarget( '127.0.8.1' ),
			'by' => UserIdentityValue::newRegistered( 100, 'TestUser' ),
			'sitewide' => false,
			'allowUsertalk' => true,
		] );
		$block->setRestrictions( [
			new CreatePageNamespaceRestriction( 0, NS_MAIN ),
			new CreatePageNamespaceRestriction( 0, NS_USER_TALK )
		] );

		$user = $this->createUserWithBlock( $block );
		$this->overrideUserPermissions( $user, [ 'createpage', 'edit' ] );

		$permissionManager = $this->getServiceContainer()->getPermissionManager();
		$mainTitle = Title::makeTitle( NS_MAIN, 'CreatePageNamespaceRestrictionMain' );
		$userTitle = Title::makeTitle( NS_USER, 'CreatePageNamespaceRestrictionUser' );
		$otherUserTalkTitle = Title::makeTitle( NS_USER_TALK, 'AnotherUser' );

		$this->assertSame(
			$block,
			$permissionManager->getApplicableBlock(
				'create',
				$user,
				PermissionManager::RIGOR_FULL,
				$mainTitle,
				null
			)
		);
		$this->assertNull(
			$permissionManager->getApplicableBlock(
				'edit',
				$user,
				PermissionManager::RIGOR_FULL,
				$mainTitle,
				null
			)
		);
		$this->assertNull(
			$permissionManager->getApplicableBlock(
				'create',
				$user,
				PermissionManager::RIGOR_FULL,
				$userTitle,
				null
			)
		);
		$this->assertNull(
			$permissionManager->getApplicableBlock(
				'create',
				$user,
				PermissionManager::RIGOR_FULL,
				$user->getTalkPage(),
				null
			)
		);
		$this->assertSame(
			$block,
			$permissionManager->getApplicableBlock(
				'create',
				$user,
				PermissionManager::RIGOR_FULL,
				$otherUserTalkTitle,
				null
			)
		);
	}

	public static function provideTestCheckUserBlockActions() {
		return [
			'Sitewide autoblock' => [
				new DatabaseBlock( [
					'target' => new AnonIpBlockTarget( '127.0.8.1' ),
					'by' => new UserIdentityValue( 100, 'TestUser' ),
					'auto' => true,
				] ),
				false,
				[
					'edit' => true,
					'move-target' => true,
					'rollback' => true,
					'patrol' => true,
					'upload' => true,
					'purge' => false,
				]
			],
			'Sitewide block' => [
				new DatabaseBlock( [
					'target' => new AnonIpBlockTarget( '127.0.8.1' ),
					'by' => new UserIdentityValue( 100, 'TestUser' ),
				] ),
				false,
				[
					'edit' => true,
					'move-target' => true,
					'rollback' => true,
					'patrol' => true,
					'upload' => true,
					'purge' => false,
				]
			],
			'Partial block without restriction against this page' => [
				new DatabaseBlock( [
					'target' => new AnonIpBlockTarget( '127.0.8.1' ),
					'by' => new UserIdentityValue( 100, 'TestUser' ),
					'sitewide' => false,
				] ),
				false,
				[
					'edit' => false,
					'move-target' => false,
					'rollback' => false,
					'patrol' => false,
					'upload' => false,
					'purge' => false,
				]
			],
			'Partial block with restriction against this page' => [
				new DatabaseBlock( [
					'target' => new AnonIpBlockTarget( '127.0.8.1' ),
					'by' => new UserIdentityValue( 100, 'TestUser' ),
					'sitewide' => false,
				] ),
				true,
				[
					'edit' => true,
					'move-target' => true,
					'rollback' => true,
					'patrol' => true,
					'upload' => false,
					'purge' => false,
				]
			],
			'Partial block with action restriction against uploading' => [
				( new DatabaseBlock( [
					'target' => new AnonIpBlockTarget( '127.0.8.1' ),
					'by' => UserIdentityValue::newRegistered( 100, 'Test' ),
					'sitewide' => false,
				] ) )->setRestrictions( [
					new ActionRestriction( 0, BlockActionInfo::ACTION_UPLOAD )
				] ),
				false,
				[
					'edit' => false,
					'move-target' => false,
					'rollback' => false,
					'patrol' => false,
					'upload' => true,
					'purge' => false,
				]
			],
			'System block' => [
				new SystemBlock( [
					'target' => new AnonIpBlockTarget( '127.0.8.1' ),
					'by' => 100,
					'systemBlock' => 'test',
				] ),
				false,
				[
					'edit' => true,
					'move-target' => true,
					'rollback' => true,
					'patrol' => true,
					'upload' => true,
					'purge' => false,
				]
			],
			'No block' => [
				null,
				false,
				[
					'edit' => false,
					'move-target' => false,
					'rollback' => false,
					'patrol' => false,
					'upload' => false,
					'purge' => false,
				]
			]
		];
	}

	/**
	 * A test of the filter() calls in getApplicableBlock()
	 */
	public function testGetApplicableBlockCompositeFilter() {
		$blockOptions = [
			'target' => new AnonIpBlockTarget( '127.0.8.1' ),
			'by' => UserIdentityValue::newRegistered( 100, 'Test' ),
			'sitewide' => false,
		];

		$uploadBlock = new DatabaseBlock( $blockOptions );
		$uploadBlock->setRestrictions( [
			new ActionRestriction( 0, BlockActionInfo::ACTION_UPLOAD )
		] );

		$emailBlock = new DatabaseBlock(
			[
				'blockEmail' => true,
				'sitewide' => true
			] + $blockOptions
		);

		$page = $this->getExistingTestPage();
		$page2 = $this->getExistingTestPage( __FUNCTION__ . ' page2' );
		$pageBlock = new DatabaseBlock( $blockOptions );
		$pageBlock->setRestrictions( [
			new PageRestriction( 0, $page->getId() )
		] );

		$compositeBlock = new CompositeBlock( [
			'originalBlocks' => [
				$uploadBlock,
				$emailBlock,
				$pageBlock
			]
		] );
		$user = $this->createUserWithBlock( $compositeBlock );
		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		// The email block, being a sitewide block with an additional
		// blockEmail option, also blocks upload.
		// assertEquals() gives nicer failure messages than assertSame().
		$this->assertEquals(
			[ $uploadBlock, $emailBlock ],
			$permissionManager->getApplicableBlock(
				'upload', $user, PermissionManager::RIGOR_FULL, null, null
			)->toArray()
		);

		// Emailing is only blocked by the email block
		$this->assertEquals(
			[ $emailBlock ],
			$permissionManager->getApplicableBlock(
				'sendemail', $user, PermissionManager::RIGOR_FULL, null, null
			)->toArray()
		);

		// As for upload, the email block applies to sitewide editing
		$this->assertEquals(
			[ $emailBlock, $pageBlock ],
			$permissionManager->getApplicableBlock(
				'edit', $user, PermissionManager::RIGOR_FULL, $page->getTitle(), null
			)->toArray()
		);

		// Test filtering by page -- we use $page2 so $pageBlock does not apply
		$this->assertEquals(
			[ $emailBlock ],
			$permissionManager->getApplicableBlock(
				'edit', $user, PermissionManager::RIGOR_FULL, $page2->getTitle(), null
			)->toArray()
		);
	}

	/**
	 * @dataProvider provideTestCheckUserBlockMessage
	 */
	public function testCheckUserBlockMessage( $blockType, $blockParams, $restriction, $expected ) {
		$this->overrideConfigValue(
			MainConfigNames::EmailConfirmToEdit, false
		);
		$block = new $blockType( array_merge( [
			'target' => new AnonIpBlockTarget( '127.0.8.1' ),
			'by' => $this->user,
			'reason' => 'Test reason',
			'timestamp' => '20000101000000',
			'expiry' => 0,
		], $blockParams ) );

		if ( $restriction ) {
			$pageRestriction = new PageRestriction( 0, $this->title->getArticleID() );
			$pageRestriction->setTitle( $this->title );
			$block->setRestrictions( [ $pageRestriction ] );
		}

		$user = $this->createUserWithBlock( $block );
		$this->overrideUserPermissions( $user, [ 'edit', 'createpage' ] );

		$permissionManager = $this->getServiceContainer()->getPermissionManager();
		$errors = $permissionManager->getPermissionErrors(
			'edit',
			$user,
			$this->title
		);

		$this->assertEquals(
			$expected['message'],
			$errors[0][0]
		);
	}

	public static function provideTestCheckUserBlockMessage() {
		return [
			'Sitewide autoblock' => [
				DatabaseBlock::class,
				[ 'auto' => true ],
				false,
				[
					'message' => 'autoblockedtext',
				],
			],
			'Sitewide block' => [
				DatabaseBlock::class,
				[],
				false,
				[
					'message' => 'blockedtext',
				],
			],
			'Partial block with restriction against this page' => [
				DatabaseBlock::class,
				[ 'sitewide' => false ],
				true,
				[
					'message' => 'blockedtext-partial',
				],
			],
			'System block' => [
				SystemBlock::class,
				[ 'systemBlock' => 'test' ],
				false,
				[
					'message' => 'systemblockedtext',
				],
			],
		];
	}

	/**
	 * @dataProvider provideTestCheckUserBlockEmailConfirmToEdit
	 */
	public function testCheckUserBlockEmailConfirmToEdit( $emailConfirmToEdit, $assertion ) {
		$this->overrideConfigValues( [
			MainConfigNames::EmailConfirmToEdit => $emailConfirmToEdit,
			MainConfigNames::EmailAuthentication => true,
		] );

		$this->overrideUserPermissions( $this->user, [
			'edit',
			'move',
		] );

		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		$this->$assertion( [ 'confirmedittext' ],
			$permissionManager->getPermissionErrors( 'edit', $this->user, $this->title ) );

		// $wgEmailConfirmToEdit only applies to 'edit' action
		$this->assertEquals( [],
			$permissionManager->getPermissionErrors( 'move-target', $this->user, $this->title ) );
	}

	public static function provideTestCheckUserBlockEmailConfirmToEdit() {
		return [
			'User must confirm email to edit' => [
				true,
				'assertContains',
			],
			'User may edit without confirming email' => [
				false,
				'assertNotContains',
			],
		];
	}

	/**
	 * Determine that the passed-in permission does not get mixed up with
	 * an action of the same name.
	 */
	public function testCheckUserBlockActionPermission() {
		$tester = $this->createMock( Action::class );
		$tester->method( 'getName' )
			->willReturn( 'tester' );
		$tester->method( 'getRestriction' )
			->willReturn( 'test' );
		$tester->method( 'requiresUnblock' )
			->willReturn( false );
		$tester->method( 'requiresWrite' )
			->willReturn( false );
		$tester->method( 'needsReadRights' )
			->willReturn( false );

		$this->overrideConfigValues( [
			MainConfigNames::Actions => [
				'tester' => $tester,
			],
			MainConfigNames::GroupPermissions => [
				'*' => [
					'tester' => true,
				],
			],
		] );

		$user = $this->createUserWithBlock( new DatabaseBlock( [
			'target' => new AnonIpBlockTarget( '127.0.8.1' ),
			'by' => $this->user,
		] ) );
		$this->assertCount( 1, $this->getServiceContainer()->getPermissionManager()
			->getPermissionErrors( 'tester', $user, $this->title )
		);
	}

	public function testBlockInstanceCache() {
		// First, check the user isn't blocked
		$user = $this->getMutableTestUser()->getUser();
		$ut = Title::makeTitle( NS_USER_TALK, $user->getName() );
		$this->assertNull( $user->getBlock( false ) );
		$this->assertFalse( $this->getServiceContainer()->getPermissionManager()
			->isBlockedFrom( $user, $ut ) );

		// Block the user
		$blocker = $this->getTestSysop()->getUser();
		$blockStore = $this->getServiceContainer()->getDatabaseBlockStore();
		$block = $blockStore->insertBlockWithParams( [
			'targetUser' => $user,
			'hideName' => true,
			'allowUsertalk' => false,
			'reason' => 'Because',
			'by' => $blocker,
		] );
		$this->assertNotNull( $block, 'Failed to insert block' );

		// Clear cache and confirm it loaded the block properly
		$user->clearInstanceCache();
		$this->assertInstanceOf( DatabaseBlock::class, $user->getBlock( false ) );
		$this->assertTrue( $this->getServiceContainer()->getPermissionManager()
			->isBlockedFrom( $user, $ut ) );

		// Unblock
		$blockStore->deleteBlock( $block );

		// Clear cache and confirm it loaded the not-blocked properly
		$user->clearInstanceCache();
		$this->assertNull( $user->getBlock( false ) );
		$this->assertFalse( $this->getServiceContainer()->getPermissionManager()
			->isBlockedFrom( $user, $ut ) );
	}

	/**
	 * @dataProvider provideIsBlockedFrom
	 * @param string|null $title Title to test.
	 * @param bool $expect Expected result from User::isBlockedFrom()
	 * @param array $options Additional test options:
	 *  - 'blockAllowsUTEdit': (bool, default true) Value for $wgBlockAllowsUTEdit
	 *  - 'allowUsertalk': (bool, default false) Passed to DatabaseBlock::__construct()
	 *  - 'pageRestrictions': (array|null) If non-empty, page restriction titles for the block.
	 */
	public function testIsBlockedFrom( $title, $expect, array $options = [] ) {
		$this->overrideConfigValue(
			MainConfigNames::BlockAllowsUTEdit,
			$options['blockAllowsUTEdit'] ?? true
		);

		$user = $this->getTestUser()->getUser();

		if ( $title === self::USER_TALK_PAGE ) {
			$title = $user->getTalkPage();
		} else {
			$title = Title::newFromText( $title );
		}

		$restrictions = [];
		foreach ( $options['pageRestrictions'] ?? [] as $pagestr ) {
			$page = $this->getExistingTestPage(
				$pagestr === self::USER_TALK_PAGE ? $user->getTalkPage() : $pagestr
			);
			$restrictions[] = new PageRestriction( 0, $page->getId() );
		}
		foreach ( $options['namespaceRestrictions'] ?? [] as $ns ) {
			$restrictions[] = new NamespaceRestriction( 0, $ns );
		}

		$blockStore = $this->getServiceContainer()->getDatabaseBlockStore();
		$block = $blockStore->newUnsaved( [
			'targetUser' => $user,
			'expiry' => wfTimestamp( TS::MW, wfTimestamp() + ( 40 * 60 * 60 ) ),
			'allowUsertalk' => $options['allowUsertalk'] ?? false,
			'sitewide' => !$restrictions,
		] );
		$block->setBlocker( $this->getTestSysop()->getUser() );
		if ( $restrictions ) {
			$block->setRestrictions( $restrictions );
		}
		$blockStore->insertBlock( $block );

		$this->assertSame( $expect, $this->getServiceContainer()->getPermissionManager()
			->isBlockedFrom( $user, $title ) );
	}

	public static function provideIsBlockedFrom() {
		return [
			'Sitewide block, basic operation' => [ 'Test page', true ],
			'Sitewide block, not allowing user talk' => [
				self::USER_TALK_PAGE, true, [
					'allowUsertalk' => false,
				]
			],
			'Sitewide block, allowing user talk' => [
				self::USER_TALK_PAGE, false, [
					'allowUsertalk' => true,
				]
			],
			'Sitewide block, allowing user talk but $wgBlockAllowsUTEdit is false' => [
				self::USER_TALK_PAGE, true, [
					'allowUsertalk' => true,
					'blockAllowsUTEdit' => false,
				]
			],
			'Partial block, blocking the page' => [
				'Test page', true, [
					'pageRestrictions' => [ 'Test page' ],
				]
			],
			'Partial block, not blocking the page' => [
				'Test page 2', false, [
					'pageRestrictions' => [ 'Test page' ],
				]
			],
			'Partial block, not allowing user talk but user talk page is not blocked' => [
				self::USER_TALK_PAGE, false, [
					'allowUsertalk' => false,
					'pageRestrictions' => [ 'Test page' ],
				]
			],
			'Partial block, allowing user talk but user talk page is blocked' => [
				self::USER_TALK_PAGE, true, [
					'allowUsertalk' => true,
					'pageRestrictions' => [ self::USER_TALK_PAGE ],
				]
			],
			'Partial block, user talk page is not blocked but $wgBlockAllowsUTEdit is false' => [
				self::USER_TALK_PAGE, false, [
					'allowUsertalk' => false,
					'pageRestrictions' => [ 'Test page' ],
					'blockAllowsUTEdit' => false,
				]
			],
			'Partial block, user talk page is blocked and $wgBlockAllowsUTEdit is false' => [
				self::USER_TALK_PAGE, true, [
					'allowUsertalk' => true,
					'pageRestrictions' => [ self::USER_TALK_PAGE ],
					'blockAllowsUTEdit' => false,
				]
			],
			'Partial user talk namespace block, not allowing user talk' => [
				self::USER_TALK_PAGE, true, [
					'allowUsertalk' => false,
					'namespaceRestrictions' => [ NS_USER_TALK ],
				]
			],
			'Partial user talk namespace block, allowing user talk' => [
				self::USER_TALK_PAGE, false, [
					'allowUsertalk' => true,
					'namespaceRestrictions' => [ NS_USER_TALK ],
				]
			],
			'Partial user talk namespace block, where $wgBlockAllowsUTEdit is false' => [
				self::USER_TALK_PAGE, true, [
					'allowUsertalk' => true,
					'namespaceRestrictions' => [ NS_USER_TALK ],
					'blockAllowsUTEdit' => false,
				]
			],
		];
	}

	public function testGetUserPermissions() {
		$user = $this->getTestUser( [ 'unittesters' ] )->getUser();
		$rights = $this->getServiceContainer()->getPermissionManager()
			->getUserPermissions( $user );
		$this->assertContains( 'runtest', $rights );
		$this->assertNotContains( 'writetest', $rights );
		$this->assertNotContains( 'modifytest', $rights );
		$this->assertNotContains( 'nukeworld', $rights );
	}

	public function testGetUserPermissionsHooks() {
		$user = $this->getTestUser( [ 'unittesters', 'testwriters' ] )->getUser();
		$userWrapper = TestingAccessWrapper::newFromObject( $user );

		$permissionManager = $this->getServiceContainer()->getPermissionManager();
		$rights = $permissionManager->getUserPermissions( $user );
		$this->assertContains( 'test', $rights );
		$this->assertContains( 'runtest', $rights );
		$this->assertContains( 'writetest', $rights );
		$this->assertNotContains( 'nukeworld', $rights );

		// Add a hook manipulating the rights
		$this->setTemporaryHook( 'UserGetRights', static function ( $user, &$rights ) {
			$rights[] = 'nukeworld';
			$rights = array_diff( $rights, [ 'writetest' ] );
		} );

		$permissionManager->invalidateUsersRightsCache( $user );
		$rights = $permissionManager->getUserPermissions( $user );
		$this->assertContains( 'test', $rights );
		$this->assertContains( 'runtest', $rights );
		$this->assertNotContains( 'writetest', $rights );
		$this->assertContains( 'nukeworld', $rights );

		// Add a Session that limits rights. We're mocking a stdClass because the Session
		// class is final, and thus not mockable.
		$mock = $this->getMockBuilder( stdClass::class )
			->addMethods( [ 'getAllowedUserRights', 'deregisterSession', 'getSessionId' ] )
			->getMock();
		$mock->method( 'getAllowedUserRights' )->willReturn( [ 'test', 'writetest' ] );
		$mock->method( 'getSessionId' )->willReturn(
			new SessionId( str_repeat( 'X', 32 ) )
		);
		$session = TestUtils::getDummySession( $mock );
		$mockRequest = $this->getMockBuilder( FauxRequest::class )
			->onlyMethods( [ 'getSession' ] )
			->getMock();
		$mockRequest->method( 'getSession' )->willReturn( $session );
		$userWrapper->mRequest = $mockRequest;

		$this->resetServices();
		$rights = $this->getServiceContainer()
			->getPermissionManager()
			->getUserPermissions( $user );
		$this->assertContains( 'test', $rights );
		$this->assertNotContains( 'runtest', $rights );
		$this->assertNotContains( 'writetest', $rights );
		$this->assertNotContains( 'nukeworld', $rights );
	}

	/** @dataProvider provideUserHasRight */
	public function testUserHasRight( string $group, string $right, bool $expected ) {
		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		$result = $permissionManager->userHasRight(
			$this->getTestUser( $group )->getUser(),
			$right
		);
		$this->assertSame( $expected, $result );
	}

	public static function provideUserHasRight() {
		yield 'right was granted to group, so should be allowed' => [
			'unittesters', 'test', true
		];
		yield 'not granted, but listed as implicit' => [
			'unittesters', 'limitabletest', true
		];
		yield 'not granted, but has a limit, so should be allowed' => [
			'unittesters', 'mailpassword', true
		];
		yield 'not granted, has a limit but is listed as available, so should not be allowed' => [
			'unittesters', 'rollback', false
		];
		yield 'not granted, should not be allowed' => [
			'formertesters', 'runtest', false
		];
		yield 'empty action should always be granted' => [
			'formertesters', '', true
		];
	}

	/** @dataProvider provideGetUserRightStatus */
	public function testGetUserRightStatus(
		string $group,
		string $right,
		bool $detailedPermissionErrors,
		StatusValue $expectedStatus
	) {
		$permissionManager = $this->getServiceContainer()->getPermissionManager();
		$this->overrideConfigValue( MainConfigNames::LanguageCode, 'qqx' );

		$result = $permissionManager->getUserRightStatus(
			$this->getTestUser( $group )->getUser(),
			$right,
			PermissionManager::RIGOR_SECURE,
			$detailedPermissionErrors
		);
		$this->assertStatusMessagesExactly( $expectedStatus, $result );
	}

	public static function provideGetUserRightStatus() {
		yield 'right was granted to group, so should be allowed' => [
			'unittesters', 'test', true, StatusValue::newGood()
		];
		yield 'not granted, but listed as implicit' => [
			'unittesters', 'limitabletest', true, StatusValue::newGood()
		];
		yield 'not granted, but has a limit, so should be allowed' => [
			'unittesters', 'mailpassword', true, StatusValue::newGood()
		];
		yield 'not granted, has a limit but is listed as available, so should not be allowed' => [
			'unittesters', 'rollback', true, StatusValue::newFatal( 'badaccess-groups', Message::listParam( [
				'[[(grouppage-sysop)|(group-sysop)]]'
			], ListType::COMMA ), 1 )
		];
		yield 'not granted, should not be allowed' => [
			'formertesters', 'runtest', true, StatusValue::newFatal( 'badaccess-groups', Message::listParam( [
				'[[(grouppage-unittesters)|(group-unittesters)]]'
			], ListType::COMMA ), 1 )
		];
		yield 'detailed permission error not given when not requested' => [
			'formertesters', 'runtest', false, StatusValue::newFatal( 'badaccess-group0' )
		];
		yield 'empty action should always be granted' => [
			'formertesters', '', true, StatusValue::newGood()
		];
	}

	public function testReauthenticateForAction() {
		$permissionManager = $this->getServiceContainer()->getPermissionManager();
		$user = $this->getTestUser( 'interface-admin' )->getUser();
		$siteJsPage = Title::makeTitle( NS_MEDIAWIKI, 'Foo.js' );
		$operationStatus = AuthManager::SEC_REAUTH;
		$expectingDone = false;
		$mockAuthManager = $this->createMock( AuthManager::class );
		$mockAuthManager->method( 'securitySensitiveOperationStatus' )
			->willReturnCallback( static function () use ( &$operationStatus ) {
				return $operationStatus;
			} );
		$mockAuthManager->method( 'securitySensitiveOperationDone' )
			->willReturnCallback( function ( $operation ) use ( &$expectingDone ) {
				$this->assertTrue( $expectingDone, 'securitySensitiveOperationDone should not be called when rigor is not RIGOR_SECURE or status is not SEC_OK' );
				$this->assertSame( 'editsitejscss', $operation );
			} );
		// Set up the mock so that $authManager->getRequest()->getSession()->getUser() returns $user
		$mockSession = $this->createMock( Session::class );
		$mockSession->method( 'getUser' )->willReturn( $user );
		$mockRequest = $this->createMock( WebRequest::class );
		$mockRequest->method( 'getSession' )->willReturn( $mockSession );
		$mockAuthManager->method( 'getRequest' )->willReturn( $mockRequest );
		$this->setService( 'AuthManager', $mockAuthManager );

		$result = $permissionManager->getPermissionStatus( 'edit', $user, $siteJsPage, PermissionManager::RIGOR_SECURE );
		$this->assertStatusNotOK( $result, 'RIGOR_SECURE check sets status to not OK' );
		$messages = $result->getMessages();
		$this->assertCount( 2, $messages, 'Status has both sitejsprotected and reauth messages' );
		$this->assertSame( 'sitejsprotected', $messages[0]->getKey() );
		$reauthMessage = $messages[1];
		$this->assertInstanceOf( ApiMessage::class, $reauthMessage );
		$this->assertSame( 'badaccess-reauthenticate', $reauthMessage->getKey() );
		$this->assertSame( 'reauthenticate', $reauthMessage->getApiCode() );
		$this->assertSame( [ 'operation' => 'editsitejscss' ], $reauthMessage->getApiData() );
		$this->assertSame( 'editsitejscss', $result->getReauthOperation(), 'RIGOR_SECURE check sets reauth operation is set' );

		$result = $permissionManager->getPermissionStatus( 'edit', $user, $siteJsPage, PermissionManager::RIGOR_FULL );
		$this->assertStatusGood( $result, 'RIGOR_FULL check is OK despite reauth requirement' );
		$this->assertSame( 'editsitejscss', $result->getReauthOperation(), 'RIGOR_FULL check sets reauth operation is set' );

		$result = $permissionManager->getPermissionStatus( 'edit', $user, $siteJsPage, PermissionManager::RIGOR_QUICK );
		$this->assertStatusGood( $result, 'RIGOR_QUICK check is OK despite reauth requirement' );
		$this->assertSame( 'editsitejscss', $result->getReauthOperation(), 'RIGOR_QUICK check sets reauth operation is set' );

		// Test that operations are allowed when the user has reauthenticated
		$operationStatus = AuthManager::SEC_OK;
		// Verify that securitySensitiveOperationDone() is only called in this case, and not in other cases
		$expectingDone = true;
		$mockAuthManager->expects( $this->once() )
			->method( 'securitySensitiveOperationDone' )
			->with( 'editsitejscss' );
		$result = $permissionManager->getPermissionStatus( 'edit', $user, $siteJsPage, PermissionManager::RIGOR_SECURE );
		$expectingDone = false;
		$this->assertStatusGood( $result, 'RIGOR_SECURE check is OK when user has reauthenticated' );
		$this->assertNull( $result->getReauthOperation(), 'RIGOR_SECURE check sets reauth operation is set' );

		$result = $permissionManager->getPermissionStatus( 'edit', $user, $siteJsPage, PermissionManager::RIGOR_FULL );
		$this->assertStatusGood( $result, 'RIGOR_FULL check is OK when user has reauthenticated' );
		$this->assertNull( $result->getReauthOperation(), 'RIGOR_FULL check sets reauth operation is set' );

		$result = $permissionManager->getPermissionStatus( 'edit', $user, $siteJsPage, PermissionManager::RIGOR_QUICK );
		$this->assertStatusGood( $result, 'RIGOR_QUICK check is OK when user has reauthenticated' );
		$this->assertNull( $result->getReauthOperation(), 'RIGOR_QUICK check sets reauth operation is set' );
	}

	public function testIsEveryoneAllowed() {
		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		$result = $permissionManager->isEveryoneAllowed( 'editmyoptions' );
		$this->assertTrue( $result );

		$result = $permissionManager->isEveryoneAllowed( 'test' );
		$this->assertFalse( $result );
	}

	public function testAddTemporaryUserRights() {
		$permissionManager = $this->getServiceContainer()->getPermissionManager();
		$this->overrideUserPermissions( $this->user, [ 'read', 'edit' ] );

		$this->assertEquals( [ 'read', 'edit' ], $permissionManager->getUserPermissions( $this->user ) );
		$this->assertFalse( $permissionManager->userHasRight( $this->user, 'move' ) );

		$scope = $permissionManager->addTemporaryUserRights( $this->user, [ 'move', 'delete' ] );
		$this->assertEquals( [ 'read', 'edit', 'move', 'delete' ],
			$permissionManager->getUserPermissions( $this->user ) );
		$this->assertTrue( $permissionManager->userHasRight( $this->user, 'move' ) );

		$scope2 = $permissionManager->addTemporaryUserRights( $this->user, [ 'delete', 'upload' ] );
		$this->assertEquals( [ 'read', 'edit', 'move', 'delete', 'upload' ],
			$permissionManager->getUserPermissions( $this->user ) );

		ScopedCallback::consume( $scope );
		$this->assertEquals( [ 'read', 'edit', 'delete', 'upload' ],
			$permissionManager->getUserPermissions( $this->user ) );
		ScopedCallback::consume( $scope2 );
		$this->assertEquals( [ 'read', 'edit' ],
			$permissionManager->getUserPermissions( $this->user ) );
		$this->assertFalse( $permissionManager->userHasRight( $this->user, 'move' ) );

		( function () use ( $permissionManager ) {
			$scope = $permissionManager->addTemporaryUserRights( $this->user, 'move' );
			$this->assertTrue( $permissionManager->userHasRight( $this->user, 'move' ) );
		} )();
		$this->assertFalse( $permissionManager->userHasRight( $this->user, 'move' ) );
	}

	public static function provideGetRestrictionLevels() {
		return [
			'No namespace restriction' => [ [ '', 'autoconfirmed', 'sysop' ], NS_TALK ],
			'Restricted to autoconfirmed' => [ [ '', 'sysop' ], NS_MAIN ],
			'Restricted to sysop' => [ [ '' ], NS_USER ],
			'Restricted to someone in two groups' => [ [ '', 'sysop' ], 101 ],
			'No special permissions' => [
				[ '' ],
				NS_TALK,
				[]
			],
			'autoconfirmed' => [
				[ '', 'autoconfirmed' ],
				NS_TALK,
				[ 'autoconfirmed' ]
			],
			'autoconfirmed revoked' => [
				[ '' ],
				NS_TALK,
				[ 'autoconfirmed', 'noeditsemiprotected' ]
			],
			'sysop' => [
				[ '', 'autoconfirmed', 'sysop' ],
				NS_TALK,
				[ 'sysop' ]
			],
			'sysop with autoconfirmed revoked (a bit silly)' => [
				[ '', 'sysop' ],
				NS_TALK,
				[ 'sysop', 'noeditsemiprotected' ]
			],
		];
	}

	/**
	 * @dataProvider provideGetRestrictionLevels
	 */
	public function testGetRestrictionLevels( array $expected, $ns, ?array $userGroups = null ) {
		$this->overrideConfigValues( [
			MainConfigNames::GroupPermissions => [
				'*' => [ 'edit' => true ],
				'autoconfirmed' => [ 'editsemiprotected' => true ],
				'sysop' => [
					'editsemiprotected' => true,
					'editprotected' => true,
				],
				'privileged' => [ 'privileged' => true ],
			],
			MainConfigNames::RevokePermissions => [
				'noeditsemiprotected' => [ 'editsemiprotected' => true ],
			],
			MainConfigNames::NamespaceProtection => [
				NS_MAIN => 'autoconfirmed',
				NS_USER => 'sysop',
				101 => [ 'editsemiprotected', 'privileged' ],
			],
			MainConfigNames::RestrictionLevels => [ '', 'autoconfirmed', 'sysop' ],
			MainConfigNames::Autopromote => []
		] );
		$user = $userGroups === null ? null : $this->getTestUser( $userGroups )->getUser();
		$this->assertSame( $expected, $this->getServiceContainer()
			->getPermissionManager()
			->getNamespaceRestrictionLevels( $ns, $user ) );
	}

	public function testGetAllPermissions() {
		$this->overrideConfigValue( MainConfigNames::AvailableRights, [ 'test_right' ] );
		$this->assertContains(
			'test_right',
			$this->getServiceContainer()
				->getPermissionManager()
				->getAllPermissions()
		);
	}

	public function testAnonPermissionsNotClash() {
		$user1 = User::newFromName( 'User1' );
		$user2 = User::newFromName( 'User2' );
		$pm = $this->getServiceContainer()->getPermissionManager();
		$pm->overrideUserRightsForTesting( $user2, [] );
		$this->assertNotSame( $pm->getUserPermissions( $user1 ), $pm->getUserPermissions( $user2 ) );
	}

	public function testAnonPermissionsNotClashOneRegistered() {
		$user1 = User::newFromName( 'User1' );
		$user2 = $this->getTestSysop()->getUser();
		$pm = $this->getServiceContainer()->getPermissionManager();
		$this->assertNotSame( $pm->getUserPermissions( $user1 ), $pm->getUserPermissions( $user2 ) );
	}

	/**
	 * Test delete-redirect checks for Special:MovePage
	 */
	public function testDeleteRedirect() {
		$this->editPage( 'ExistentRedirect3', '#REDIRECT [[Existent]]' );
		$page = Title::makeTitle( NS_MAIN, 'ExistentRedirect3' );
		$pm = $this->getServiceContainer()->getPermissionManager();

		$user = $this->getTestUser()->getUser();

		$this->assertFalse( $pm->quickUserCan( 'delete-redirect', $user, $page ) );

		$pm->overrideUserRightsForTesting( $user, 'delete-redirect' );

		$this->assertTrue( $pm->quickUserCan( 'delete-redirect', $user, $page ) );
		$this->assertArrayEquals( [], $pm->getPermissionErrors( 'delete-redirect', $user, $page ) );
	}

	/**
	 * Ensure normal admins can view deleted javascript, but not restore it
	 * See T202989
	 */
	public function testSysopInterfaceAdminRights() {
		$interfaceAdmin = $this->getTestUser( [ 'interface-admin', 'sysop' ] )->getUser();
		$admin = $this->getTestSysop()->getUser();

		$permManager = $this->getServiceContainer()->getPermissionManager();
		$userJs = Title::makeTitle( NS_USER, 'Example/common.js' );

		$this->assertTrue( $permManager->userCan( 'delete', $admin, $userJs ), 'admin can delete user JS' );
		$this->assertTrue( $permManager->userCan( 'delete', $interfaceAdmin, $userJs ), 'interface admin can delete user JS' );
		$this->assertTrue( $permManager->userCan( 'deletedhistory', $admin, $userJs ), 'admin can view deleted history of user JS' );
		$this->assertTrue( $permManager->userCan( 'deletedhistory', $interfaceAdmin, $userJs ), 'interface admin can view deleted history of user JS' );
		$this->assertTrue( $permManager->userCan( 'deletedtext', $admin, $userJs ), 'admin can view deleted text of user JS' );
		$this->assertTrue( $permManager->userCan( 'deletedtext', $interfaceAdmin, $userJs ), 'interface admin can view deleted history of user JS' );
		$this->assertFalse( $permManager->userCan( 'undelete', $admin, $userJs ), 'admin cannot undelete user JS' );
		$this->assertTrue( $permManager->userCan( 'undelete', $interfaceAdmin, $userJs ), 'interface admin can undelete user JS' );
	}

	/**
	 * Ensure normal users can watch interface-protected pages
	 * See T373758
	 */
	public function testWatchlistingInterface() {
		$permManager = $this->getServiceContainer()->getPermissionManager();
		$user = $this->user;

		$userJs = Title::makeTitle( NS_USER, 'Example/common.js' );
		$siteJs = Title::makeTitle( NS_MEDIAWIKI, 'Common.js' );
		$interfacePage = Title::makeTitle( NS_MEDIAWIKI, 'Sidebar' );

		$this->assertTrue( $permManager->userCan( 'editmywatchlist', $user, $userJs ) );
		$this->assertTrue( $permManager->userCan( 'editmywatchlist', $user, $siteJs ) );
		$this->assertTrue( $permManager->userCan( 'editmywatchlist', $user, $interfacePage ) );
	}

	/**
	 * Ensure specific users can view deleted contents regardless of Namespace
	 * Protection, but not restore it
	 * See T362536
	 *
	 * @dataProvider provideDeletedViewerRights
	 */
	public function testDeletedViewerRights(
		$userGroup,
		$userPerms,
		$expectedUserCan
	) {
		$currentUser = $this->getTestUser( $userGroup )->getUser();
		$permManager = $this->getServiceContainer()->getPermissionManager();
		$targetPage = Title::makeTitle( NS_MEDIAWIKI, 'Example' );
		foreach ( $userPerms as $userPerm ) {
			$this->assertSame(
				$expectedUserCan,
				$permManager->userCan( $userPerm, $currentUser, $targetPage )
			);
		}
	}

	public static function provideDeletedViewerRights() {
		yield [
			'userGroup' => '*',
			'userPerms' => [
				'delete',
				'deletedhistory',
				'deletedtext',
				'suppressrevision',
				'undelete',
				'viewsuppressed'
			],
			'expectedUserCan' => false
		];
		yield [
			'userGroup' => 'deleted-viewer',
			'userPerms' => [
				'delete',
				'suppressrevision',
				'undelete'
			],
			'expectedUserCan' => false
		];
		yield [
			'userGroup' => 'deleted-viewer',
			'userPerms' => [
				'deletedhistory',
				'deletedtext',
				'viewsuppressed'
			],
			'expectedUserCan' => true
		];
	}

	/**
	 * Regression test for T306358 -- proper page assertion when checking
	 * blocked status on a special page
	 */
	public function testBlockedFromNonProperPage() {
		$page = Title::makeTitle( NS_SPECIAL, 'Blankpage' );
		$pm = $this->getServiceContainer()->getPermissionManager();
		$user = $this->getMockBuilder( User::class )
			->onlyMethods( [ 'getBlock' ] )
			->getMock();
		$user->method( 'getBlock' )
			->willReturn( new DatabaseBlock( [
				'target' => new AnonIpBlockTarget( '127.0.8.1' ),
				'by' => $this->user,
			] ) );
		$errors = $pm->getPermissionErrors( 'test', $user, $page );
		$this->assertNotEmpty( $errors );
	}

	/**
	 * Test interaction with $wgWhitelistRead.
	 *
	 * @dataProvider provideWhitelistRead
	 */
	public function testWhitelistRead( array $whitelist, string $title, bool $shouldAllow ) {
		$this->overrideConfigValues( [
			MainConfigNames::LanguageCode => 'es',
			MainConfigNames::WhitelistRead => $whitelist,
		] );
		$this->setGroupPermissions( '*', 'read', false );

		$title = Title::newFromText( $title );
		$pm = $this->getServiceContainer()->getPermissionManager();
		$errors = $pm->getPermissionErrors( 'read', new User, $title );
		if ( $shouldAllow ) {
			$this->assertSame( [], $errors );
		} else {
			$this->assertNotEmpty( $errors );
		}
	}

	public static function provideWhitelistRead() {
		yield 'no match' => [ [ 'Bar', 'Baz' ], 'Foo', false ];
		yield 'match' => [ [ 'Bar', 'Foo', 'Baz' ], 'Foo', true ];
		yield 'text form' => [ [ 'Foo bar' ], 'Foo_bar', true ];
		yield 'dbkey form' => [ [ 'Foo_bar' ], 'Foo bar', true ];
		yield 'local namespace' => [ [ 'Usuario:Foo' ], 'User:Foo', true ];
		yield 'legacy mainspace' => [ [ ':Foo' ], 'Foo', true ];
		yield 'local special' => [ [ 'Especial:Todas' ], 'Special:Allpages', true ];
	}

	/**
	 * @covers \MediaWiki\Permissions\PermissionManager::getPermissionErrors
	 */
	public function testGetPermissionErrors_ignoreErrors() {
		$hookCallback = static function ( $title, $user, $action, &$result ) {
			$result = [
				[ 'ignore', 'param' ],
				[ 'noignore', 'param' ],
				'ignore',
				'noignore',
				new Message( 'ignore' ),
			];
			return false;
		};
		$this->setTemporaryHook( 'getUserPermissionsErrors', $hookCallback );

		$pm = $this->getServiceContainer()->getPermissionManager();
		$errors = $pm->getPermissionErrors(
			'read',
			$this->user,
			$this->title,
			$pm::RIGOR_QUICK,
			[ 'ignore' ]
		);

		$this->assertSame( [
			[ 'noignore', 'param' ],
			[ 'noignore' ],
		], $errors );
	}

	/**
	 * @covers \MediaWiki\Permissions\PermissionManager::checkQuickPermissions
	 */
	public function testGetPermissionErrors_objectFromHookResult() {
		$msg = ApiMessage::create( 'mymessage', 'mymessagecode', [ 'mydata' => true ] );
		$this->setTemporaryHook(
			'TitleQuickPermissions',
			static function ( $hookTitle, $hookUser, $hookAction, &$errors, $doExpensiveQueries, $short ) use ( $msg ) {
				$errors[] = [ $msg ];
				return false;
			}
		);

		$pm = $this->getServiceContainer()->getPermissionManager();

		$errorsStatus = $pm->getPermissionStatus( 'create', $this->user, $this->title );
		$errorsArray = $pm->getPermissionErrors( 'create', $this->user, $this->title );

		$this->assertSame(
			[ $msg ],
			$errorsStatus->getMessages(),
			'getPermissionStatus() preserves ApiMessage objects'
		);
		$this->assertArrayEquals( [ [ $msg ] ], $errorsArray );
	}

	/**
	 * @dataProvider provideTestCheckQuickPermissions
	 */
	public function testCheckQuickPermissions(
		int $namespace,
		string $pageTitle,
		string $userType,
		string $action,
		array $rights,
		StatusValue $expectedStatus
	) {
		$userIsAnon = $userType === 'anon';
		$userIsTemp = $userType === 'temp';
		$userIsNamed = $userType === 'user';
		$user = $this->createMock( User::class );
		$user->method( 'getId' )->willReturn( $userIsAnon ? 0 : 123 );
		$user->method( 'getName' )->willReturn( $userIsAnon ? '1.1.1.1' : 'NameOfActingUser' );
		$user->method( 'isAnon' )->willReturn( $userIsAnon );
		$user->method( 'isNamed' )->willReturn( $userIsNamed );
		$user->method( 'isTemp' )->willReturn( $userIsTemp );

		// Cannot use setGroupPermissions as this has to clear all the other user groups
		// in case `GroupPermissionsLookup::groupHasPermission` is called
		$this->overrideConfigValues( [
			MainConfigNames::GroupPermissions => [
				'autoconfirmed' => [
					'move' => true
				]
			]
		] );

		$permissionManager = TestingAccessWrapper::newFromObject( $this->getServiceContainer()->getPermissionManager() );
		$permissionManager->overrideUserRightsForTesting( $user, $rights );

		$title = $this->createMock( Title::class );
		$title->method( 'getNamespace' )->willReturn( $namespace );
		$title->method( 'getText' )->willReturn( $pageTitle );

		// Ensure that `missingPermissionError` doesn't call User::newFatalPermissionDeniedStatus
		// which uses the global state
		$short = true;

		$result = PermissionStatus::newEmpty();
		$permissionManager->checkQuickPermissions(
			$action,
			$user,
			$result,
			PermissionManager::RIGOR_QUICK, // unused
			$short,
			$title
		);
		$this->assertStatusMessagesExactly( $expectedStatus, $result );
	}

	public static function provideTestCheckQuickPermissions() {
		// $namespace, $pageTitle, $userIsAnon, $action, $rights, $expectedError

		// Four different possible errors when trying to create
		yield 'Anon createtalk fail' => [
			NS_TALK, 'Example', 'anon', 'create', [], StatusValue::newFatal( 'nocreatetext' )
		];
		yield 'Anon createpage fail' => [
			NS_MAIN, 'Example', 'anon', 'create', [], StatusValue::newFatal( 'nocreatetext' )
		];
		yield 'User createtalk fail' => [
			NS_TALK, 'Example', 'user', 'create', [], StatusValue::newFatal( 'nocreate-loggedin' )
		];
		yield 'User createpage fail' => [
			NS_MAIN, 'Example', 'user', 'create', [], StatusValue::newFatal( 'nocreate-loggedin' )
		];
		yield 'Temp user createpage fail' => [
			NS_MAIN, 'Example', 'temp', 'create', [], StatusValue::newFatal( 'nocreatetext' )
		];

		yield 'Createpage pass' => [
			NS_MAIN, 'Example', 'anon', 'create', [ 'createpage' ], StatusValue::newGood()
		];

		// Three different namespace specific move failures, even if user has `move` rights
		yield 'Move root user page fail' => [
			NS_USER, 'Example', 'anon', 'move', [ 'move' ], StatusValue::newFatal( 'cant-move-user-page' )
		];
		yield 'Move file fail' => [
			NS_FILE, 'Example', 'anon', 'move', [ 'move' ], StatusValue::newFatal( 'movenotallowedfile' )
		];
		yield 'Move category fail' => [
			NS_CATEGORY, 'Example', 'anon', 'move', [ 'move' ], StatusValue::newFatal( 'cant-move-category-page' )
		];

		// No move rights at all. Different failures depending on who is allowed to move.
		// Test method sets group permissions to [ 'autoconfirmed' => [ 'move' => true ] ]
		yield 'Anon move fail, autoconfirmed can move' => [
			NS_TALK, 'Example', 'anon', 'move', [], StatusValue::newFatal( 'movenologintext' )
		];
		yield 'User move fail, autoconfirmed can move' => [
			NS_TALK, 'Example', 'user', 'move', [], StatusValue::newFatal( 'movenotallowed' )
		];
		yield 'Temp user move fail, autoconfirmed can move' => [
			NS_TALK, 'Example', 'temp', 'move', [], StatusValue::newFatal( 'movenologintext' )
		];
		yield 'Move pass' => [
			NS_MAIN, 'Example', 'anon', 'move', [ 'move' ], StatusValue::newGood()
		];

		// Three different possible failures for move target
		yield 'Move-target no rights' => [
			NS_MAIN, 'Example', 'user', 'move-target', [], StatusValue::newFatal( 'movenotallowed' )
		];
		yield 'Move-target to user root' => [
			NS_USER, 'Example', 'user', 'move-target', [ 'move' ], StatusValue::newFatal( 'cant-move-to-user-page' )
		];
		yield 'Move-target to category' => [
			NS_CATEGORY, 'Example', 'user', 'move-target', [ 'move' ], StatusValue::newFatal( 'cant-move-to-category-page' )
		];
		yield 'Move-target pass' => [
			NS_MAIN, 'Example', 'user', 'move-target', [ 'move' ], StatusValue::newGood()
		];

		// Other actions without special handling
		yield 'Missing rights for edit' => [
			NS_MAIN, 'Example', 'user', 'edit', [], StatusValue::newFatal( 'badaccess-group0' )
		];
		yield 'Having rights for edit' => [
			NS_MAIN, 'Example', 'user', 'edit', [ 'edit', ], StatusValue::newGood()
		];
	}

	public function testShouldLimitPermissionsForBlockedUserWhenBlockDisablesLogin(): void {
		$this->overrideConfigValues( [
			MainConfigNames::BlockDisablesLogin => true,
			MainConfigNames::GroupPermissions => [
				'*' => [ 'edit' => true ],
				'user' => [ 'edit' => true, 'move' => true ],
				'sysop' => [ 'block' => true ],
			],
		] );

		$testUser = $this->getTestUser()->getUserIdentity();
		$this->blockUser( $testUser );

		$permissions = $this->getServiceContainer()->getPermissionManager()->getUserPermissions( $testUser );

		$this->assertSame( [ 'edit' ], $permissions );
	}

	public function testShouldLimitPermissionsForBlockedUserShouldAllowPermissionChecksInGetUserBlock(): void {
		$this->overrideConfigValues( [
			MainConfigNames::BlockDisablesLogin => true,
			MainConfigNames::GroupPermissions => [
				'*' => [ 'edit' => true ],
				'user' => [ 'edit' => true, 'move' => true ],
				'sysop' => [ 'block' => true ],
			],
		] );

		$testUser = $this->getTestUser()->getUserIdentity();
		$hookRan = false;

		$this->setTemporaryHook(
			'GetUserBlock',
			function ( UserIdentity $user ) use ( $testUser, &$hookRan ): void {
				if ( $user->equals( $testUser ) ) {
					// Trigger an arbitrary permissions check to verify that they do not cause an infinite loop
					// when BlockDisablesLogin = true (T384197).
					$this->getServiceContainer()->getPermissionManager()
						->userHasRight( $user, 'test' );

					$hookRan = true;
				}
			}
		);

		$testUser = $this->getTestUser()->getUserIdentity();
		$this->blockUser( $testUser );

		$permissions = $this->getServiceContainer()->getPermissionManager()->getUserPermissions( $testUser );

		$this->assertSame( [ 'edit' ], $permissions );
		$this->assertTrue( $hookRan );
	}

	public function testFatalStatusWithDisabledGroups() {
		$groupPermissions = $this->getConfVar( MainConfigNames::GroupPermissions );
		$groupPermissions['sysop']['loremipsum'] = true;
		$groupPermissions['interface-admin']['loremipsum'] = true;
		$this->overrideConfigValues( [
			MainConfigNames::GroupPermissions => $groupPermissions,
			MainConfigNames::RestrictedGroups => [
				'sysop' => [
					'memberConditions' => [ APCOND_EDITCOUNT, 1000 ],
				],
			]
		] );

		$user = $this->getTestUser( [ 'sysop' ] )->getUser();
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setLanguage( 'qqx' );
		$context->setUser( $user );
		$status = $this->getServiceContainer()->getPermissionManager()
			->newFatalPermissionDeniedStatus( 'loremipsum', $context );

		$this->assertStatusMessage( 'badaccess-groups-disabled', $status );
		$messageText = Message::newFromSpecifier( $status->getMessages()[0] )->inLanguage( 'qqx' )->text();
		$linkSysop = UserGroupMembership::getLinkWiki( 'sysop', $context );
		$linkIntAdmin = UserGroupMembership::getLinkWiki( 'interface-admin', $context );
		$this->assertSame(
			"(badaccess-groups-disabled: $linkSysop(comma-separator)$linkIntAdmin, 2, (group-sysop), 1)",
			$messageText
		);
	}

	/**
	 * Convenience function to block a given user.
	 * @param UserIdentity $user
	 * @return void
	 */
	private function blockUser( UserIdentity $user ): void {
		$status = $this->getServiceContainer()
			->getBlockUserFactory()
			->newBlockUser( $user, $this->getTestSysop()->getAuthority(), 'infinity' )
			->placeBlock();

		$this->assertStatusGood( $status );
	}
}
