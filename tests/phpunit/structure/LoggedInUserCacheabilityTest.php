<?php
namespace MediaWiki\Tests\Structure;

use MediaWiki\Context\RequestContext;
use MediaWiki\Output\OutputPage;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Skin\Skin;
use MediaWiki\Skin\SkinTemplate;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Wikimedia\Message\MessageValue;

/**
 * @group Database
 * @coversNothing
 */
class LoggedInUserCacheabilityTest extends MediaWikiIntegrationTestCase {
	use TempUserTestTrait;

	private const CACHE_ILLEGIBLE_PREFERENCES = [
		// Language varies the footer and heading
		'language',
		// Skin changes the entire HTML.
		'skin',
	];

	// These preferences should be updated so they don't vary cache.
	private const CACHE_BUSTING_PREFERENCES = [
		//
		// core
		// changes output of search HTML in skins (T443087)
		//
		'search-special-page',
		// (T444481)
		'showhiddencats',
		//
		// MobileFrontend
		//
		// AMC changes menus (T421748)
		// TODO: This is not currently being detected because enabling
		// mobile+AMC mode is a pain.
		'mf_amc_optin',
		//
		// PersonalDashboard
		//
		'personaldashboard-eligible',
		//
		// ParserMigration
		//
		'parsermigration-parsoid-readviews',
		'parsermigration',
		//
		// VisualEditor (T443089)
		//
		// these change the edit icons shown in page
		'visualeditor-tabs',
		"visualeditor-editor",
		 "visualeditor-autodisable",
		"visualeditor-betatempdisable",
		//
		// Vector (T443088)
		//
		'vector-page-tools-pinned',
		'vector-main-menu-pinned',
		'vector-toc-pinned',
		'vector-appearance-pinned',
		//
		// Extension:GrowthExperiments (T443090)
		//
		// Adds banner
		'homepage_mobile_discovery_notice_seen',
		// Changes home page link
		'growthexperiments-homepage-enable',
	];

	protected function setUp(): void {
		parent::setUp();

		// Disable ESI - to check it is ESI ready. ESI mode will ignore problems.
		$this->setMwGlobals( 'wgOutputUseFragments', null );
		// Avoid failures if CentralAuth is loaded and configured to use SUL3
		$this->clearHook( 'AuthManagerFilterProviders' );
	}

	private static function getNonDefaultPreference( string $name, string $default = '' ): string {
		switch ( $default ) {
			case '1':
				return '0';
			case '0':
				return '1';
			default:
				// Append rather than transform, so the new value can never coincidentally
				// collide with another meaningful value (e.g. reversing "en" gives "ne").
				return $default . '-nondefault-value';
		}
	}

	/**
	 * @param string $name
	 * @param mixed $default
	 * @return mixed
	 */
	private function getNewValue( string $name, $default ) {
		$newValue = $default;
		// Notifications are enabled by default
		// We intentionally do not flip them.
		if ( strpos( $name, 'echo-subscriptions-web-' ) === 0 ) {
			// In future if notifications don't impact cache set this true.
			$newValue = !$default;
		} elseif ( is_bool( $default ) ) {
			$newValue = !$default;
		} elseif ( is_int( $default ) ) {
			if ( $default === 0 ) {
				// assume binary on/off
				$newValue = 1;
			} elseif ( $default < 3 ) {
				// change a 1 to a 0 or a 2 to 0.
				// probably a [0,1,2] type
				$newValue = 0;
			} else {
				$newValue = $default + 2;
			}
		} elseif ( is_float( $default ) ) {
			$newValue = $default + 1.0;
		} elseif ( is_string( $default ) ) {
			$newValue = self::getNonDefaultPreference( $name, $default );
		} else {
			// assume a date
			$newValue = '20260901000000';
		}
		return $newValue;
	}

	private function changeAllPreferencesFromDefaults( User $user ) {
		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();
		$defaultOptions = $userOptionsManager->getDefaultOptions( $user );
		$ignoredPreferences = array_merge(
			self::CACHE_ILLEGIBLE_PREFERENCES,
			self::CACHE_BUSTING_PREFERENCES
		);
		// The following preferences will not be cached so shouldn't be changed.
		foreach ( $defaultOptions as $name => $default ) {
			if ( in_array( $name, $ignoredPreferences ) ) {
				continue;
			}
			$userOptionsManager->setOption( $user, $name, $this->getNewValue( $name, $default ) );
		}
		$userOptionsManager->saveOptions( $user );
	}

	/**
	 * Allow modifications to the skin prior to testing.
	 *
	 * @param Skin $skin
	 */
	protected function activateSkinForOutput( Skin $skin ): void {
	}

	/**
	 * Assert the HTML output of two skins is likely to be the same
	 *
	 * @param SkinTemplate $skin1
	 * @param SkinTemplate $skin2
	 * @param array $ignoredClasses
	 * @param callable|null $callback (optional) Scrubs items from data before testing
	 * @param bool $testHtml whether to check the final output (when this passes you have ESI support!)
	 */
	private function compareSkinOutput(
		SkinTemplate $skin1, SkinTemplate $skin2, array $ignoredClasses = [], ?callable $callback = null, bool $testHtml = false
	) {
		$skin1User = $skin1->getUser();
		$skin1Type = $skin1User->isAnon() ? 'anonymous' : ( $skin1User->isNamed() ? 'named' : 'temp user' );
		$skin2User = $skin2->getUser();
		$skin2Type = $skin2User->isAnon() ? 'anonymous' : ( $skin2User->isNamed() ? 'named' : 'temp user' );
		$skinName = $skin1->getSkinName();

		// Read each skin's output in full before moving to the next, so a seam
		// that re-activates shared state for $skin2 can't clobber $skin1's output.
		$this->activateSkinForOutput( $skin1 );
		$bodyAttrs1 = $skin1->getOutput()->getBodyAttributes( $skin1 );
		$html1 = $skin1->generateHTML();
		$skin1Data = $skin1->getTemplateData();

		$this->activateSkinForOutput( $skin2 );
		$bodyAttrs2 = $skin2->getOutput()->getBodyAttributes( $skin2 );
		$html2 = $skin2->generateHTML();
		$skin2Data = $skin2->getTemplateData();

		$this->assertSame(
			array_keys( $bodyAttrs1 ),
			array_keys( $bodyAttrs2 ),
			'both body tags for two users (' . $skin1Type . ' and ' . $skin2Type . ') should share the same attributes'
		);

		foreach ( $bodyAttrs1 as $key => $value ) {
			$attribute2Value = $bodyAttrs2[$key];
			$attribute1Value = $value;
			if ( $key === 'class' ) {
				$filterFn = static function ( $class ) use ( $ignoredClasses ) {
					return $class && !in_array( $class, $ignoredClasses );
				};
				$attribute1Value = array_filter( explode( ' ', $attribute1Value ), $filterFn );
				$attribute2Value = array_filter( explode( ' ', $attribute2Value ), $filterFn );
				sort( $attribute1Value );
				sort( $attribute2Value );
			}
			$this->assertSame(
				$attribute1Value,
				$attribute2Value,
				'body tag attribute ' . $key . ' for two users (' . $skin1Type . ' and ' . $skin2Type . ') should be same'
			);
		}

		// Minerva now supports ESI fragments, so no need to compare template data.
		if ( $testHtml ) {
			$this->assertSame(
				$html1,
				$html2,
				'HTML for two users (' . $skin1Type . ' and ' . $skin2Type . ') should be same.'
			);
		}

		if ( $callback ) {
			$skin1Data = $callback( $skin1Data );
			$skin2Data = $callback( $skin2Data );
		}

		// A key present in only one of the two arrays (e.g. a conditionally-unset
		// 'html-*' blob) would otherwise go uncompared below, since the loop only
		// walks $skin1Data's keys.
		$this->assertEqualsCanonicalizing(
			array_keys( $skin1Data ),
			array_keys( $skin2Data ),
			'Skin template data keys for two users (' . $skin1Type . ' and ' . $skin2Type .
				') should match in ' . $skinName
		);

		foreach ( $skin1Data as $key => $value ) {
				$this->assertSame(
				$value,
				$skin2Data[ $key ],
				'Skin key ' . $key . ' for two users (' . $skin1Type .
					' and ' . $skin2Type . ') should be same in ' . $skinName
				);
		}
	}

	 /**
	  * Prepares a skin for testing, assigning context and output page
	  *
	  * @param string $skinName
	  * @param Title $title
	  * @param User $user
	  *
	  * @return Skin
	  * @throws SkinException
	  */
	protected function prepareSkin( string $skinName, Title $title, User $user ): Skin {
		$services = $this->getServiceContainer();
		// Configure the main context BEFORE constructing the skin. Some skins (e.g.
		// SkinMinerva) call $this->getContext() from their own constructor - to hand
		// off to Definitions/MinervaPagePermissions/SkinUserPageHelper - which falls
		// back to RequestContext::getMain() since $skin->setContext() hasn't run yet
		// at that point. If that fallback isn't already configured here, those
		// classes end up holding a context with no title set, and things like
		// Definitions::getMenuData() crash calling getPrefixedText() on null later.
		// Use a fresh main context (rather than a DerivativeContext) so that
		// RequestContext::getMain() returns $context too: this matters for code that
		// falls back to the global context instead of using the one passed to it.
		RequestContext::resetMain();
		$context = RequestContext::getMain();
		$context->setUser( $user );
		$context->setTitle( $title );

		$skinFactory = $services->getSkinFactory();
		$skin = $skinFactory->makeSkin( $skinName );
		// Mock getCategoryLinks() so the categories-dependent output (e.g. wgCategories)
		// is actually exercised by the cacheability comparison below, rather than
		// trivially matching because both users' test page has no categories.
		$outputPage = $this->getMockBuilder( OutputPage::class )
			->setConstructorArgs( [ $context ] )
			->onlyMethods( [ 'getCategoryLinks' ] )
			->getMock();
		$outputPage->method( 'getCategoryLinks' )
			->willReturn( [
				'normal' => [ 'Test category' ],
				'hidden' => [ 'Hidden category' ],
			] );
		$context->setOutput( $outputPage );
		$skin->setContext( $context );
		$context->setSkin( $skin );
		$outputPage->setTitle( $title );
		return $skin;
	}

	public function getSkin(): string {
		return 'vector-2022';
	}

	private static function unsetSidebarItems( Skin $skin, array &$sidebar ): void {
		$sidebar['navigation'] = array_filter( $sidebar['navigation'], static function ( $item ) {
			$id = $item['id'] ?? null;
			// T443081
			return $id ? !in_array( $id, [ 'n-sitesupport' ] ) : true;
		} );
		$sidebar['TOOLBOX'] = array_filter( $sidebar['TOOLBOX'], static function ( $item ) {
			$id = $item['id'] ?? null;
			return $id ? !in_array( $id, [
				// T443083
				'parsermigration-switch',
				'parsermigration-report-bug',
				// T443092
				't-upload'
			] ) : true;
		} );
	}

	private static function unsetRegisteredUserItems( Skin $skin, array &$menus ): void {
		//
		// T443080
		//
		unset( $menus['user-menu']['sandbox'] );
		//
		// T443079
		//
		unset( $menus['user-menu']['mytalk'] );
		unset( $menus['user-menu']['userpage'] );
		unset( $menus['user-page']['userpage'] );
		unset( $menus['user-menu']['mycontris'] );
		// From UploadsLink extension (T445752)
		unset( $menus['user-menu']['uploads'] );
		// From AdminLinks extension (T445751)
		unset( $menus['user-menu']['adminlinks'] );
		// From LiquidThreads extension (T448048)
		unset( $menus['user-menu']['newmessages'] );
		unset( $menus['user-menu']['logout'] );
	}

	private static function unsetNamedUserItems( Skin $skin, array &$menus ): void {
		self::unsetRegisteredUserItems( $skin, $menus );
		//
		// T441365
		//
		unset( $menus['user-menu']['readinglists'] );
	}

	private static function unsetTemporaryUserItems( Skin $skin, array &$menus ): void {
		self::unsetRegisteredUserItems( $skin, $menus );
		//
		// T443741
		//
		unset( $menus['user-menu']['createaccount'] );
		unset( $menus['user-menu']['login'] );
		//
		// Donate link for Vector 2022
		//
		unset( $menus['user-menu']['sitesupport'] );
	}

	private static function unsetLoggedInOnlyItems( Skin $skin, array &$menus ): void {
		//
		// T443071
		//
		unset( $menus['user-menu']['personaldashboard'] );
		unset( $menus['user-menu']['preferences'] );
		unset( $menus['user-menu']['betafeatures'] );
		unset( $menus['user-menu']['watchlist'] );
		unset( $menus['user-menu']['login'] );
		unset( $menus['user-menu']['createaccount'] );
		unset( $menus['user-menu']['sitesupport'] );
		unset( $menus['user-menu']['logout'] );

		//
		// T443077
		//
		unset( $menus['actions']['watch'] );
	}

	private static function unsetPermissionBasedItems( Skin $skin, array &$menus ): void {
		//
		// T443074
		//
		unset( $menus['actions']['unprotect'] );
		unset( $menus['actions']['protect'] );
		unset( $menus['actions']['move'] );
		unset( $menus['actions']['delete'] );
		//
		// phab:T443066
		//
		unset( $menus['views']['edit'] );
		unset( $menus['views']['viewsource'] );
		unset( $menus['associated-pages']['main'] );
	}

	private static function unsetNotificationItems( Skin $skin, array &$menus ): void {
		//
		// T443071
		//
		unset( $menus['notifications']['notifications-alert'] );
		unset( $menus['notifications']['notifications-notice'] );
		unset( $menus['notifications']['talk-alert'] );
		// Minerva
		unset( $menus['notifications']['notifications'] );
	}

	private static function unsetWatchItems( Skin $skin, array &$menus ): void {
		//
		// T443075
		//
		unset( $menus['actions']['watch'] );
		unset( $menus['actions']['unwatch'] );
	}

	/**
	 * Tests whether all logged in users are eligible for caching.
	 *
	 * @coversNothing
	 *
	 * @return void
	 * @throws \Wikimedia\RequestTimeout\TimeoutException
	 * @throws MediaWiki\Config\ConfigException
	 */
	public function testCachingEligibilityLoggedIn() {
		$skinName = $this->getSkin();
		// Register with $replace=false so this is appended after, and thus runs later
		// than, any extension-registered handler.
		$this->setTemporaryHook( 'SkinTemplateNavigation::Universal', static function ( $skin, &$menus ) {
			// Permissions based items
			self::unsetPermissionBasedItems( $skin, $menus );
			// Watching a page changes the watch icon and label
			self::unsetWatchItems( $skin, $menus );
			// Vary by username
			self::unsetNamedUserItems( $skin, $menus );
			// Notifications based.
			self::unsetNotificationItems( $skin, $menus );
		}, false );
		$this->setTemporaryHook( 'SidebarBeforeOutput', static function ( $skin, &$sidebar ) {
			self::unsetSidebarItems( $skin, $sidebar );
		}, false );
		// Check template data
		$loggedinUser = $this->getTestUser()->getUser();
		$title = $this->getExistingTestPage()->getTitle();
		// A mutable (not shared/cached) test user, since it's about to be promoted
		// to sysop below; getTestUser() with the same (empty) groups as $loggedinUser
		// would return that same shared immutable fixture instead of a distinct user.
		$sysopUser = $this->getMutableTestUser( [ 'sysop' ] );
		// FlaggedRevs grants 'stablesettings' to sysops by default, which adds a
		// "Stabilization" action link that isn't otherwise accounted for below -
		// revoke it so this test isolates the page-protection difference it's
		// actually trying to exercise (T448840)
		$this->setGroupPermissions( 'sysop', 'stablesettings', false );
		// Similarly, revoke 'review', which adds a form to the bottom of the page that
		// contains the user's edit token (T448840)
		$this->setGroupPermissions( 'sysop', 'review', false );
		$loggedinUserExtended = $sysopUser->getUser();
		$this->changeAllPreferencesFromDefaults( $loggedinUserExtended );
		$serviceContainer = $this->getServiceContainer();
		$serviceContainer->getNotificationService()->notifySimple(
			MessageValue::new( 'test', [ 'a', 'b' ] ),
			$sysopUser->getUserIdentity()
		);
		// Perform an edit since this might result in changes to user-specific state.
		// Explicitly use the wikitext namespace: getNonexistingTestPage() defaults to
		// NS_MAIN, which some extensions (e.g. WikiLambda) repurpose for non-wikitext
		// content, so 'Hello World!' would fail to unserialize as that content model.
		$testPage = $this->getNonexistingTestPage(
			Title::newFromText( 'Test page ' . wfRandomString(), $this->getDefaultWikitextNS() )
		);
		$status = $this->editPage( $testPage, 'Hello World!', 'Hello World!', $this->getDefaultWikitextNS(), $loggedinUserExtended );
		$cascade = false; // map to variable to pass by reference.
		$wikiPageFactory = $this->getServiceContainer()->getWikiPageFactory();
		$wikiPageFactory->newFromTitle( $title )->doUpdateRestrictions(
			[ 'edit' => 'sysop' ],
			[],
			$cascade,
			'Test page protection for cacheability check',
			$loggedinUserExtended
		);

		// Trigger an "alert" section notification (edit-user-talk) as well, so both
		// notification badges (alert and message) are populated for this user, not
		// just the "message" one triggered by notifySimple() above. edit-user-talk
		// isn't canNotifyAgent, so the editor must be someone other than the
		// recipient - $loggedinUser edits $loggedinUserExtended's talk page.
		$this->editPage(
			$loggedinUserExtended->getTalkPage(),
			'Hello!',
			'Notify test',
			NS_MAIN,
			$loggedinUser
		);
		// Watch the page as the extended user, so the skins are compared with one
		// user's watch state genuinely differing from the other's (rather than both
		// being unwatched, which wouldn't exercise the watch-star/page-actions code
		// at all).
		$serviceContainer->getWatchlistManager()->addWatch(
			$loggedinUserExtended,
			$title
		);

		$skinLoggedIn = $this->prepareSkin( $skinName, $title, $loggedinUser );
		$skinExtendedUserExtended = $this->prepareSkin( $skinName, $title, $loggedinUserExtended );
		$this->compareSkinOutput( $skinLoggedIn, $skinExtendedUserExtended,
			[
				//
				// phab:T443066
				//
				'mw-editable'
			],
			static function ( $data ) {
				//
				// phab:T443066
				//
				unset( $data['data-vector-sticky-header'] );
				//
				// phab:T443068
				//
				unset( $data['data-page-toolbar'] );
				unset( $data['data-minerva-page-actions'] );
				unset( $data['data-portlets']['data-views'] );
				return $data;
			}
		);
	}

	/**
	 * Tests whether all temporary users are eligible for caching.
	 *
	 * @coversNothing
	 *
	 * @return void
	 * @throws \Wikimedia\RequestTimeout\TimeoutException
	 * @throws MediaWiki\Config\ConfigException
	 */
	public function testCachingEligibilityTempAccounts() {
		$this->enableAutoCreateTempUser();
		$skinName = $this->getSkin();
		$this->setTemporaryHook( 'SkinTemplateNavigation::Universal', static function ( $skin, &$menus ) {
			self::unsetTemporaryUserItems( $skin, $menus );
		}, false );
		// Check template data
		$loggedinUser = $this->getTestUser()->getUser();
		$title = $this->getExistingTestPage()->getTitle();
		$tuc = $this->getServiceContainer()->getTempUserCreator();
		$status = $tuc->create( null, new FauxRequest() );
		$userTmp = $status->getUser();
		$statusTwo = $tuc->create( null, new FauxRequest() );
		$userTmpTwo = $statusTwo->getUser();
		$skinTmp = $this->prepareSkin( $skinName, $title, $userTmp );
		$skinTmpTwo = $this->prepareSkin( $skinName, $title, $userTmpTwo );
		$this->compareSkinOutput( $skinTmp, $skinTmpTwo );
	}

	/**
	 * Tests whether a registered user's HTML matches an anonymous user.
	 *
	 * @coversNothing
	 *
	 * @return void
	 * @throws \Wikimedia\RequestTimeout\TimeoutException
	 * @throws MediaWiki\Config\ConfigException
	 */
	public function testCachingEligibilityRegisteredVsAnonymous() {
		$skinName = $this->getSkin();
		$this->setTemporaryHook( 'SkinTemplateNavigation::Universal', static function ( $skin, &$menus ) {
			self::unsetNamedUserItems( $skin, $menus );
			self::unsetLoggedInOnlyItems( $skin, $menus );
			self::unsetPermissionBasedItems( $skin, $menus );
		}, false );
		$this->setTemporaryHook( 'SidebarBeforeOutput', static function ( $skin, &$sidebar ) {
			self::unsetSidebarItems( $skin, $sidebar );
		}, false );
		$title = $this->getExistingTestPage()->getTitle();
		$skinAnon = $this->prepareSkin( $skinName, $title, new User() );
		$skinRegistered = $this->prepareSkin( $skinName, $title, $this->getTestUser()->getUser() );

		$this->compareSkinOutput(
			$skinAnon,
			$skinRegistered,
			[
				//
				// phab:T443066
				//
				'mw-editable',
				//
				// phab:T444332
				//
				'minerva--history-page-action-enabled'
			],
			static function ( $data ) {
				//
				// phab:T443068
				//
				unset( $data['data-page-toolbar'] );
				unset( $data['data-minerva-page-actions'] );
				unset( $data['data-portlets']['data-views'] );

				//
				// phab:T443740
				//
				unset( $data['data-donation-banner'] );

				//
				// phab:T443070
				//
				unset( $data['is-anon'] );

				//
				// phab:T443072
				//
				unset( $data['data-main-menu'] );

				// phab: T443071
				//
				unset( $data['data-vector-user-links'] );
				unset( $data['data-portlets']['data-notifications'] );
				unset( $data['data-minerva-notifications'] );
				return $data;
			}
		);
	}

	/**
	 * Tests whether a temporary user's HTML matches an anonymous user.
	 *
	 * @coversNothing
	 *
	 * @return void
	 * @throws \Wikimedia\RequestTimeout\TimeoutException
	 * @throws MediaWiki\Config\ConfigException
	 */
	public function testCachingEligibilityTemporaryUserVsAnonymous() {
		$this->enableAutoCreateTempUser();
		$skinName = $this->getSkin();
		$this->setTemporaryHook( 'SkinTemplateNavigation::Universal', static function ( $skin, &$menus ) {
			self::unsetTemporaryUserItems( $skin, $menus );
		}, false );
		$this->setTemporaryHook( 'SidebarBeforeOutput', static function ( $skin, &$sidebar ) {
			self::unsetSidebarItems( $skin, $sidebar );
		}, false );
		$title = $this->getExistingTestPage()->getTitle();
		$skinAnon = $this->prepareSkin( $skinName, $title, new User() );
		$tuc = $this->getServiceContainer()->getTempUserCreator();
		$status = $tuc->create( null, new FauxRequest() );
		$userTmp = $status->getUser();
		$skinTmp = $this->prepareSkin( $skinName, $title, $userTmp );

		$this->compareSkinOutput(
			$skinAnon,
			$skinTmp,
			[
				//
				// phab:T444332
				//
				'minerva--history-page-action-enabled',
				//
				// phab:T443066
				//
				'mw-editable'
			],
			static function ( $data ) use ( $skinName ) {
				//
				// phab:T443070
				//
				unset( $data['is-anon'] );

				if ( $skinName !== 'vector-2022' ) {
					unset( $data['data-portlets']['data-user-page'] );
					unset( $data['data-portlets']['data-notifications'] );
					unset( $data['data-donation-banner'] );
					unset( $data['data-minerva-notifications'] );
					unset( $data['data-minerva-page-actions'] );
					return $data;
				}
				//
				// phab:T443088
				//
				unset( $data['data-main-menu']['is-pinned'] );
				unset( $data['data-main-menu']['data-pinnable-header']['is-pinned'] );
				unset( $data['data-page-toolbar']['data-page-tools'] );

				//
				// phab:T443738
				//
				unset( $data['data-vector-user-links'] );
				unset( $data['data-portlets']['data-user-page'] );
				unset( $data['data-portlets']['data-notifications'] );
				return $data;
			}
		);
	}
}
