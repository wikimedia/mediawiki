<?php

use MediaWiki\Config\ServiceOptions;
use MediaWiki\DAO\WikiAwareEntity;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Linker\LinkRendererFactory;
use MediaWiki\Linker\LinkTarget;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\LinkCache;
use MediaWiki\Page\PageReference;
use MediaWiki\Page\PageReferenceValue;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleValue;
use Wikimedia\HtmlArmor\HtmlArmor;

/**
 * @covers \MediaWiki\Linker\LinkRenderer
 * @group Database
 */
class LinkRendererTest extends MediaWikiLangTestCase {
	use LinkCacheTestTrait;
	use MockTitleTrait;

	/**
	 * @var LinkRendererFactory
	 */
	private $factory;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			MainConfigNames::Server => '//example.org',
			MainConfigNames::CanonicalServer => 'http://example.org',
			MainConfigNames::ScriptPath => '/w',
			MainConfigNames::Script => '/w/index.php',
		] );
		$this->factory = $this->getServiceContainer()->getLinkRendererFactory();
	}

	public static function provideMergeAttribs() {
		yield [ new TitleValue( NS_SPECIAL, 'BlankPage' ) ];
		yield [ PageReferenceValue::localReference( NS_SPECIAL, 'BlankPage' ) ];
	}

	/**
	 * @dataProvider provideMergeAttribs
	 * @covers \MediaWiki\Linker\LinkRenderer::makeBrokenLink
	 */
	public function testMergeAttribs( $target ) {
		$linkRenderer = $this->factory->create();
		$link = $linkRenderer->makeBrokenLink( $target, null, [
			// Appended to class
			'class' => 'foobar',
			// Suppresses href attribute
			'href' => false,
			// Extra attribute
			'bar' => 'baz'
		] );
		$this->assertEquals(
			'<a href="/wiki/Special:BlankPage" class="foobar new" '
			. 'title="Special:BlankPage (page does not exist)" bar="baz">'
			. 'Special:BlankPage</a>',
			$link
		);
	}

	public static function provideMakeKnownLink() {
		yield [ new TitleValue( NS_MAIN, 'Foobar' ) ];
		yield [ PageReferenceValue::localReference( NS_MAIN, 'Foobar' ) ];
	}

	/**
	 * @dataProvider provideMakeKnownLink
	 * @covers \MediaWiki\Linker\LinkRenderer::makeKnownLink
	 */
	public function testMakeKnownLink( $target ) {
		$linkCache = $this->createMock( LinkCache::class );
		$linkCache->method( 'addLinkObj' )->willReturn( 42 );
		$this->setService( 'LinkCache', $linkCache );
		$linkRenderer = $this->getServiceContainer()->getLinkRendererFactory()->create();

		// Query added
		$this->assertEquals(
			'<a href="/w/index.php?title=Foobar&amp;foo=bar" title="Foobar">Foobar</a>',
			$linkRenderer->makeKnownLink( $target, null, [], [ 'foo' => 'bar' ] )
		);

		$linkRenderer->setForceArticlePath( true );
		$this->assertEquals(
			'<a href="/wiki/Foobar?foo=bar" title="Foobar">Foobar</a>',
			$linkRenderer->makeKnownLink( $target, null, [], [ 'foo' => 'bar' ] )
		);

		// expand = HTTPS
		$linkRenderer->setForceArticlePath( false );
		$linkRenderer->setExpandURLs( PROTO_HTTPS );
		$this->assertEquals(
			'<a href="https://example.org/wiki/Foobar" title="Foobar">Foobar</a>',
			$linkRenderer->makeKnownLink( $target )
		);
	}

	public static function provideMakeBrokenLink() {
		yield [
			new TitleValue( NS_MAIN, 'Foobar' ),
			new TitleValue( NS_SPECIAL, 'Foobar' )
		];
		yield [
			PageReferenceValue::localReference( NS_MAIN, 'Foobar' ),
			PageReferenceValue::localReference( NS_SPECIAL, 'Foobar' )
		];
	}

	/**
	 * @dataProvider provideMakeBrokenLink
	 * @covers \MediaWiki\Linker\LinkRenderer::makeBrokenLink
	 */
	public function testMakeBrokenLink( $target, $special ) {
		$linkRenderer = $this->factory->create();

		// action=edit&redlink=1 added
		$this->assertEquals(
			'<a href="/w/index.php?title=Foobar&amp;action=edit&amp;redlink=1" '
			. 'class="new" title="Foobar (page does not exist)">Foobar</a>',
			$linkRenderer->makeBrokenLink( $target )
		);

		// action=edit&redlink=1 not added due to action query parameter
		$this->assertEquals(
			'<a href="/w/index.php?title=Foobar&amp;action=foobar" class="new" '
			. 'title="Foobar (page does not exist)">Foobar</a>',
			$linkRenderer->makeBrokenLink( $target, null, [], [ 'action' => 'foobar' ] )
		);

		// action=edit&redlink=1 not added due to NS_SPECIAL
		$this->assertEquals(
			'<a href="/wiki/Special:Foobar" class="new" title="Special:Foobar '
			. '(page does not exist)">Special:Foobar</a>',
			$linkRenderer->makeBrokenLink( $special )
		);

		// fragment stripped
		if ( $target instanceof LinkTarget ) {
			$this->assertEquals(
				'<a href="/w/index.php?title=Foobar&amp;action=edit&amp;redlink=1" class="new" '
				. 'title="Foobar (page does not exist)">Foobar</a>',
				$linkRenderer->makeBrokenLink( $target->createFragmentTarget( 'foobar' ) )
			);
		}
	}

	public static function provideMakeLink() {
		yield [
			new TitleValue( NS_SPECIAL, 'Foobar' ),
			new TitleValue( NS_SPECIAL, 'BlankPage' )
		];
		yield [
			PageReferenceValue::localReference( NS_SPECIAL, 'Foobar' ),
			PageReferenceValue::localReference( NS_SPECIAL, 'BlankPage' )
		];
	}

	/**
	 * @dataProvider provideMakeLink
	 * @covers \MediaWiki\Linker\LinkRenderer::makeLink
	 */
	public function testMakeLink( $foobar, $blankpage ) {
		$linkRenderer = $this->factory->create();
		$this->assertEquals(
			'<a href="/wiki/Special:Foobar" class="new" title="Special:Foobar '
			. '(page does not exist)">foo</a>',
			$linkRenderer->makeLink( $foobar, 'foo' )
		);

		$this->assertEquals(
			'<a href="/wiki/Special:BlankPage" title="Special:BlankPage">blank</a>',
			$linkRenderer->makeLink( $blankpage, 'blank' )
		);

		$this->assertEquals(
			'<a href="/wiki/Special:Foobar" class="new" title="Special:Foobar '
			. '(page does not exist)">&lt;script&gt;evil()&lt;/script&gt;</a>',
			$linkRenderer->makeLink( $foobar, '<script>evil()</script>' )
		);

		$this->assertEquals(
			'<a href="/wiki/Special:Foobar" class="new" title="Special:Foobar '
			. '(page does not exist)"><script>evil()</script></a>',
			$linkRenderer->makeLink( $foobar, new HtmlArmor( '<script>evil()</script>' ) )
		);

		$this->assertEquals(
			'<a href="#fragment">fragment</a>',
			$linkRenderer->makeLink( Title::newFromText( '#fragment' ) )
		);
	}

	public static function provideMakeRedirectHeader() {
		return [
			[
				[
					'title' => 'Main_Page',
				],
				'<div class="redirectMsg"><p>Redirect to:</p><ul class="redirectText"><li><a href="/wiki/Main_Page" class="new" title="Main Page (page does not exist)">Main Page</a></li></ul></div><link rel="mw:PageProp/redirect" href="/wiki/Main_Page">'
			],
			[
				[
					'title' => 'Redirect',
					'redirect' => true,
				],
				'<div class="redirectMsg"><p>Redirect to:</p><ul class="redirectText"><li><a href="/wiki/Redirect" class="new" title="Redirect (page does not exist)">Redirect</a></li></ul></div><link rel="mw:PageProp/redirect" href="/wiki/Redirect">'
			],
			// Test 'addLinkTag' => false
			[
				[
					'title' => 'Redirect',
					'redirect' => true,
					'addLinkTag' => false,
				],
				'<div class="redirectMsg"><p>Redirect to:</p><ul class="redirectText"><li><a href="/wiki/Redirect" class="new" title="Redirect (page does not exist)">Redirect</a></li></ul></div>'
			],
			// Test "forceKnown"; change namespace to NS_SPECIAL so we don't
			// have to mock the LinkCache.
			[
				[
					'title' => 'Main_Page',
					'namespace' => NS_SPECIAL,
					'forceKnown' => true,
				],
				'<div class="redirectMsg"><p>Redirect to:</p><ul class="redirectText"><li><a href="/wiki/Special:Main_Page" title="Special:Main Page">Special:Main Page</a></li></ul></div><link rel="mw:PageProp/redirect" href="/wiki/Special:Main_Page">',
			],
			[
				[
					'title' => 'Redirect',
					'namespace' => NS_SPECIAL,
					'redirect' => true,
					'forceKnown' => true,
				],
				'<div class="redirectMsg"><p>Redirect to:</p><ul class="redirectText"><li><a href="/w/index.php?title=Special:Redirect&amp;redirect=no" title="Special:Redirect">Special:Redirect</a></li></ul></div><link rel="mw:PageProp/redirect" href="/wiki/Special:Redirect">',
			],
		];
	}

	/**
	 * @dataProvider provideMakeRedirectHeader
	 * @covers \MediaWiki\Linker\LinkRenderer::makeRedirectHeader
	 */
	public function testMakeRedirectHeader( $test, $expected ) {
		$lang = $this->getServiceContainer()->getContentLanguage();
		$target = $this->makeMockTitle( $test['title'], $test );
		$forceKnown = $test['forceKnown'] ?? false;
		$addLinkTag = $test['addLinkTag'] ?? true;

		$linkRenderer = $this->factory->create();
		$this->assertEquals(
			$expected,
			$linkRenderer->makeRedirectHeader( $lang, $target, $forceKnown, $addLinkTag )
		);
	}

	/**
	 * @covers \MediaWiki\Linker\LinkRenderer::makeRedirectHeader
	 */
	public function testMakeRedirectHeaderSelfRedirect() {
		$lang = $this->getServiceContainer()->getContentLanguage();
		$page = Title::makeTitle( NS_MAIN, 'Self redirect' );
		$linkRenderer = $this->factory->create();

		// T396336: a redirect to the page itself is shown like a self-link
		$this->assertEquals(
			'<div class="redirectMsg"><p>Redirect to:</p><ul class="redirectText"><li>' .
				'<a class="mw-selflink selflink">Self redirect</a></li></ul></div>',
			$linkRenderer->makeRedirectHeader( $lang, $page, true, false, $page )
		);

		// A redirect to a section of the same page is still a link
		$this->assertStringContainsString(
			'href="/wiki/Self_redirect#Section"',
			$linkRenderer->makeRedirectHeader(
				$lang, Title::makeTitle( NS_MAIN, 'Self redirect', 'Section' ), true, false, $page
			)
		);
	}

	public static function provideGetLinkClasses() {
		yield [
			new TitleValue( NS_MAIN, 'FooBar' ),
			new TitleValue( NS_MAIN, 'Redirect' ),
			new TitleValue( NS_USER, '~2025-1' )
		];
		yield [
			PageReferenceValue::localReference( NS_MAIN, 'FooBar' ),
			PageReferenceValue::localReference( NS_MAIN, 'Redirect' ),
			PageReferenceValue::localReference( NS_USER, '~2025-1' )
		];
		yield [
			new TitleValue( NS_MAIN, 'FooBar', 'ignore' ),
			new TitleValue( NS_MAIN, 'Redirect', 'ignore' ),
			new TitleValue( NS_SPECIAL, 'Contributions/~2025-1', 'ignore' )
		];
	}

	/**
	 * @dataProvider provideGetLinkClasses
	 * @covers \MediaWiki\Linker\LinkRenderer::getLinkClasses
	 */
	public function testGetLinkClasses( $foobarTitle, $redirectTitle, $userTitle ) {
		$services = $this->getServiceContainer();
		$titleFormatter = $services->getTitleFormatter();
		$specialPageFactory = $services->getSpecialPageFactory();
		$hookContainer = $services->getHookContainer();
		$tempUserConfig = $services->getTempUserConfig();
		$tempUserDetailsLookup = $services->getTempUserDetailsLookup();
		$userIdentityLookup = $services->getUserIdentityLookup();
		$userNameUtils = $services->getUserNameUtils();
		$urlUtils = $services->getUrlUtils();
		$options = new ServiceOptions( LinkRenderer::CONSTRUCTOR_OPTIONS, $services->getMainConfig() );
		$linkCache = $services->getLinkCache();
		if ( $foobarTitle instanceof PageReference ) {
			$cacheTitle = Title::newFromPageReference( $foobarTitle );
		} else {
			$cacheTitle = $foobarTitle;
		}
		$this->addGoodLinkObject( 1, $cacheTitle, 10, 0 );
		if ( $redirectTitle instanceof PageReference ) {
			$cacheTitle = Title::newFromPageReference( $redirectTitle );
		} else {
			$cacheTitle = $redirectTitle;
		}
		$this->addGoodLinkObject( 2, $cacheTitle, 10, 1 );

		if ( $userTitle instanceof PageReference ) {
			$cacheTitle = Title::newFromPageReference( $userTitle );
		} else {
			$cacheTitle = $userTitle;
		}
		$this->addGoodLinkObject( 3, $cacheTitle, 10, 0 );

		$linkRenderer = new LinkRenderer(
			$titleFormatter,
			$linkCache,
			$specialPageFactory,
			$hookContainer,
			$tempUserConfig,
			$tempUserDetailsLookup,
			$userIdentityLookup,
			$userNameUtils,
			$urlUtils,
			$options,
			renderForComment: false
		);
		$this->assertSame(
			'',
			$linkRenderer->getLinkClasses( $foobarTitle )
		);
		$this->assertEquals(
			'mw-redirect',
			$linkRenderer->getLinkClasses( $redirectTitle )
		);
		$this->assertEquals(
			'mw-tempuserlink',
			$linkRenderer->getLinkClasses( $userTitle, '~2025-1' )
		);
	}

	/** @dataProvider provideIsDefaultLinkCaption */
	public function testIsDefaultLinkCaption( $target, $caption, $expected ) {
		$linkRenderer = $this->factory->create();
		$this->assertSame(
			$expected,
			$linkRenderer->isDefaultLinkCaption( $target, $caption )
		);
	}

	public static function provideIsDefaultLinkCaption(): iterable {
		yield 'Exact match with page title' => [
			new TitleValue( NS_MAIN, 'Foobar' ),
			'Foobar',
			true
		];
		yield 'Exact match with page title, fragment present' => [
			new TitleValue( NS_MAIN, 'Foobar', 'fragment' ),
			'Foobar',
			true
		];
		yield 'Exact match with page title (with space)' => [
			new TitleValue( NS_MAIN, 'Foo bar' ),
			'Foo bar',
			true
		];
		yield 'Different caption' => [
			new TitleValue( NS_MAIN, 'Foobar' ),
			'Foo',
			false
		];
		yield 'Full title match, non-main namespace' => [
			new TitleValue( NS_USER, 'Foobar' ),
			'User:Foobar',
			true
		];
		yield 'Title match (without namespace), non-main namespace' => [
			new TitleValue( NS_USER, 'Foobar' ),
			'User:Foobar',
			true
		];
		yield 'Subpage title match' => [
			new TitleValue( NS_USER, 'Foobar/baz' ),
			'baz',
			true
		];
		yield 'Two subpage parts match' => [
			new TitleValue( NS_USER, 'Foo/bar/baz' ),
			'bar/baz',
			true
		];
		yield 'No match - no slash nor colon' => [
			new TitleValue( NS_USER, 'Foobar/baz' ),
			'bar/baz',
			false
		];
		yield 'Match when caption has HTML entity' => [
			new TitleValue( NS_USER, '~2025-1' ),
			'&#126;2025-1',
			true
		];
		yield 'Match when caption has HTML tag' => [
			new TitleValue( NS_USER, '~2025-1' ),
			'<b>~2025-1</b>',
			true
		];
	}

	public static function provideGetExternalLinkRel() {
		$defaults = [
			'ns' => null,
			'url' => 'https://example.com',
			'enabled' => true,
			'nsExceptions' => [],
			'domainExceptions' => []
		];
		$nofollow = [ 'expected' => 'nofollow' ];
		$follow = [ 'expected' => null ];
		$cases = [
			'basic' => $nofollow + $defaults,
			'disabled' => [ 'enabled' => false ] + $follow + $defaults,
			'NS exception' => [ 'ns' => 1, 'nsExceptions' => [ 1 ] ] + $follow + $defaults,
			'no title' => [ 'ns' => null, 'nsExceptions' => [ 1 ] ] + $nofollow + $defaults,
			'NS mismatch' => [ 'ns' => 2, 'nsExceptions' => [ 1 ] ] + $nofollow + $defaults,
			'domain exception' => [ 'domainExceptions' => [ 'example.com' ] ] + $follow + $defaults,
			'domain mismatch' => [ 'domainExceptions' => [ 'example.org' ] ] + $nofollow + $defaults,
			'no URL' => [ 'url' => false, 'domainExceptions' => [ 'example.org' ] ] + $nofollow + $defaults,
		];
		foreach ( $cases as $name => $case ) {
			yield $name => [ $case['ns'], $case['url'], $case['enabled'], $case['nsExceptions'],
				$case['domainExceptions'], $case['expected'] ];
		}
	}

	/**
	 * @dataProvider provideGetExternalLinkRel
	 * @param int|null $ns
	 * @param string $url
	 * @param bool $enabled
	 * @param int[] $nsExceptions
	 * @param string[] $domainExceptions
	 * @param string|null $expected
	 */
	public function testGetExternalLinkRel( $ns, $url, $enabled, $nsExceptions,
		$domainExceptions, $expected
	) {
		$this->overrideConfigValues( [
			MainConfigNames::NoFollowLinks => $enabled,
			MainConfigNames::NoFollowNsExceptions => $nsExceptions,
			MainConfigNames::NoFollowDomainExceptions => $domainExceptions,
		] );
		$linkRenderer = $this->getServiceContainer()->getLinkRendererFactory()->create();
		$title = $ns === null ? null
			: new PageReferenceValue( $ns, 'Foo', WikiAwareEntity::LOCAL );
		$result = $linkRenderer->getExternalLinkRel( $url, $title );
		$this->assertSame( $expected, $result );
	}
}
