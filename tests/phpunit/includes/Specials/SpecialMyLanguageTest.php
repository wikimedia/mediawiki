<?php
namespace MediaWiki\Tests\Specials;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\MainConfigNames;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Specials\SpecialMyLanguage;
use MediaWiki\Specials\SpecialPageLanguage;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;

/**
 * @group Database
 * @covers \MediaWiki\Specials\SpecialMyLanguage
 */
class SpecialMyLanguageTest extends SpecialPageTestBase {
	use MockAuthorityTrait;
	use TempUserTestTrait;

	/** @inheritDoc */
	protected function newSpecialPage() {
		return new SpecialMyLanguage(
			$this->getServiceContainer()->getLanguageNameUtils(),
			$this->getServiceContainer()->getRedirectLookup(),
			$this->getServiceContainer()->getSearchEngineFactory(),
		);
	}

	public function addDBDataOnce() {
		$titles = [
			'Page/Another',
			'Page/Another/ar',
			'Page/Another/en',
			'Page/Another/ru',
			'Page/Another/zh',
			'Page/Foreign',
			'Page/Foreign/en',
			'Page/Foreign/zh',
			'Page/Redirect',
		];
		// In the real-world, they are in respective languages,
		// but we don't need to set all of them for tests.
		$pageLang = [
			'Page/Foreign' => 'zh',
		];
		$pageContent = [
			'Page/Redirect' => '#REDIRECT [[Page/Another#Section]]',
		];
		$user = $this->getTestSysop()->getUser();
		$context = RequestContext::getMain();
		$context->setUser( $user );
		foreach ( $titles as $title ) {
			$this->editPage(
				$title,
				new WikitextContent( $pageContent[$title] ?? 'SpecialMyLanguageTest content' ),
				'SpecialMyLanguageTest Summary',
				NS_MAIN,
				$user
			);
			if ( isset( $pageLang[$title] ) ) {
				SpecialPageLanguage::changePageLanguage(
					$context, Title::newFromText( $title ), $pageLang[$title], 'Test' );
			}
		}
	}

	public function testRawActionNotRedirected(): void {
		$this->disableAutoCreateTempUser();
		[ $html, $response ] = $this->executeSpecialPage(
			'Testing',
			new FauxRequest( [ 'action' => 'raw', 'ctype' => 'text/css' ] ),
			null,
			$this->mockRegisteredNullAuthority()
		);
		$this->assertNull( $response->getHeader( 'LOCATION' ), 'action=raw must not redirect' );
		$this->assertStringContainsString(
			'(special-disallowed-raw-action)',
			$html,
			'The refusal message is shown'
		);
	}

	/**
	 * @covers \MediaWiki\Specials\SpecialMyLanguage::findTitle
	 * @dataProvider provideFindTitle
	 * @param string $expected
	 * @param string $subpage
	 * @param string $contLang
	 * @param string $userLang
	 */
	public function testFindTitle( $expected, $subpage, $contLang, $userLang ) {
		$this->setContentLang( $contLang );
		$special = $this->newSpecialPage();
		$special->getContext()->setLanguage( $userLang );
		$this->overrideConfigValue( MainConfigNames::PageLanguageUseDB, true );
		// Test with subpages both enabled and disabled
		$this->mergeMwGlobalArrayValue( 'wgNamespacesWithSubpages', [ NS_MAIN => true ] );
		$this->assertTitle( $expected, $special->findTitle( $subpage ) );
		$this->mergeMwGlobalArrayValue( 'wgNamespacesWithSubpages', [ NS_MAIN => false ] );
		$this->assertTitle( $expected, $special->findTitle( $subpage ) );
	}

	/**
	 * @param string $expected
	 * @param Title|null $title
	 */
	private function assertTitle( $expected, $title ) {
		if ( $expected === null ) {
			$this->assertNull( $title );
		} else {
			$expected = Title::newFromText( $expected );
			$this->assertTrue( $expected->isSameLinkAs( $title ) );
		}
	}

	public static function provideFindTitle() {
		// See addDBDataOnce() for page declarations
		return [
			// [ $expected, $subpage, $contLang, $userLang ]
			[ null, '::Fail', 'en', 'en' ],
			[ 'Page/Another', 'Page/Another/en', 'en', 'en' ],
			[ 'Page/Another', 'Page/Another', 'en', 'en' ],
			[ 'Page/Another/ru', 'Page/Another', 'en', 'ru' ],
			[ 'Page/Another', 'Page/Another', 'en', 'es' ],
			[ 'Page/Another/zh', 'Page/Another', 'en', 'zh' ],
			[ 'Page/Another/zh', 'Page/Another', 'en', 'zh-hans' ],
			[ 'Page/Another/zh', 'Page/Another', 'en', 'zh-mo' ],
			[ 'Page/Another/zh', 'Page/Another', 'en', 'gan' ],
			[ 'Page/Another/zh', 'Page/Another', 'en', 'gan-hant' ],
			[ 'Page/Another/en', 'Page/Another', 'de', 'es' ],
			[ 'Page/Another/ar', 'Page/Another', 'en', 'ar' ],
			[ 'Page/Another/ar', 'Page/Another', 'en', 'arz' ],
			[ 'Page/Another/ar', 'Page/Another/de', 'en', 'arz' ],
			[ 'Page/Another/ru', 'Page/Another/ru', 'en', 'arz' ],
			[ 'Page/Another/ar', 'Page/Another/ru', 'en', 'ar' ],
			[ null, 'Special:Blankpage', 'en', 'ar' ],
			[ null, 'Media:Fail', 'en', 'ar' ],
			[ 'Page/Foreign/en', 'Page/Foreign', 'en', 'en' ],
			[ 'Page/Foreign', 'Page/Foreign', 'en', 'zh-hk' ],
			[ 'Page/Another/ar#Section', 'Page/Redirect', 'en', 'ar' ],
		];
	}

	/**
	 * @covers \MediaWiki\Specials\SpecialMyLanguage::findTitleForTransclusion
	 * @dataProvider provideFindTitleForTransclusion
	 * @param string $expected
	 * @param string $subpage
	 * @param string $langCode
	 * @param string $userLang
	 */
	public function testFindTitleForTransclusion( $expected, $subpage, $langCode, $userLang ) {
		$this->setContentLang( $langCode );
		$special = $this->newSpecialPage();
		$special->getContext()->setLanguage( $userLang );
		// Test with subpages both enabled and disabled
		$this->mergeMwGlobalArrayValue( 'wgNamespacesWithSubpages', [ NS_MAIN => true ] );
		$this->assertTitle( $expected, $special->findTitleForTransclusion( $subpage ) );
		$this->mergeMwGlobalArrayValue( 'wgNamespacesWithSubpages', [ NS_MAIN => false ] );
		$this->assertTitle( $expected, $special->findTitleForTransclusion( $subpage ) );
	}

	public static function provideFindTitleForTransclusion() {
		// See addDBDataOnce() for page declarations
		return [
			// [ $expected, $subpage, $langCode, $userLang ]
			[ 'Page/Another/en', 'Page/Another/en', 'en', 'en' ],
			[ 'Page/Another/en', 'Page/Another', 'en', 'en' ],
			[ 'Page/Another/en', 'Page/Another', 'en', 'frc' ],
		];
	}

	/** @dataProvider provideRedirectParams */
	public function testRedirectParams( array $params, ?string $expected ) {
		$request = new FauxRequest( $params, wasPosted: false );
		[ , $response ] = $this->executeSpecialPage( 'Test', $request );
		$this->assertEquals(
			$expected !== null ? "title=Test&$expected" : null,
			explode( '?', $response->getHeader( 'LOCATION' ), 2 )[1] ?? null
		);
	}

	public static function provideRedirectParams() {
		yield 'none' => [ [], null ];
		yield 'allowed' => [ [ 'safemode' => '1' ], 'safemode=1' ];
		yield 'allowed array' => [ [ 'preloadparams' => [ 'a', 'b', 'c' ] ],
			'preloadparams%5B0%5D=a&preloadparams%5B1%5D=b&preloadparams%5B2%5D=c' ];
		yield 'not allowed' => [ [ 'idk' => 'asdf' ], null ];
		yield 'mix' => [ [ 'safemode' => '1', 'idk' => 'asdf' ], 'safemode=1' ];
	}

	public function testRedirectParamsSafeModePref() {
		$request = new FauxRequest( [], wasPosted: false );

		// Simulate the 'forcesafemode' preference like in ActionEntryPoint::performRequest()
		$request->setVal( 'safemode', '1' );

		[ , $response ] = $this->executeSpecialPage( 'Test', $request );
		$this->assertNull(
			explode( '?', $response->getHeader( 'LOCATION' ), 2 )[1] ?? null
		);
	}

	public function testPrefixSearchSubpages() {
		$this->assertSame(
			[ 'Page/Foreign' ],
			$this->newSpecialPage()->prefixSearchSubpages( 'Page/Fo', 1, 0 )
		);
	}
}
