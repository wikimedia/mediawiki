<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\MainConfigNames;
use MediaWiki\Output\OutputPage;
use MediaWiki\Output\OutputStrategy;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Skin\Fragments\SkinSupportingFragments;
use MediaWiki\Skin\SkinMustache;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @covers \MediaWiki\Skin\SkinMustache
 * @group Skin
 * @group Database
 */
class SkinMustacheTest extends MediaWikiIntegrationTestCase {

	use TempUserTestTrait;

	private const ESI_INCLUDE = '<!--esi <esi:include src="/esi/test/foobar" /> -->';

	protected function setUp(): void {
		parent::setUp();

		// Avoid failures if CentralAuth is loaded and configured to use SUL3
		$this->clearHook( 'AuthManagerFilterProviders' );
	}

	/**
	 * @param string $html
	 * @param Title $title
	 * @return MockObject|OutputPage
	 */
	private function getMockOutputPage( $html, $title ) {
		$mock = $this->createMock( OutputPage::class );
		$mock->method( 'getHTML' )
			->willReturn( $html );
		$mock->method( 'getCategoryLinks' )
			->willReturn( [] );
		$mock->method( 'getIndicators' )
			->willReturn( [
				'id' => '<a>indicator</a>'
			] );
		$mock->method( 'getTitle' )
			->willReturn( $title );
		$mock->method( 'getIndicators' )
			->willReturn( [ '' ] );
		$mock->method( 'getLanguageLinks' )
			->willReturn( [] );
		$mock->method( 'isTOCEnabled' )
			->willReturn( true );
		$mock->method( 'getTOCData' )
			->willReturn( null );
		return $mock;
	}

	private function validateTemplateData( $data, $key ) {
		$value = $data[$key];
		if ( $value === null ) {
			// Cannot validate a null value
			return;
		} elseif ( is_array( $value ) ) {
			$this->assertTrue(
				str_starts_with( $key, 'data-' ) || str_starts_with( $key, 'array-' ),
				"Template data that is an object should be associated with a key" .
				" prefixed with `data-` or `array-` ($key)"
			);

			// Validate the children
			foreach ( $value as $childKey => $childValue ) {
				if ( is_string( $childKey ) ) {
					$this->validateTemplateData( $value, $childKey );
				} else {
					$this->assertStringStartsWith(
						'array-',
						$key,
						"Template data that is a flat array should be associated with a key prefixed `array-` ($key)"
					);
				}
			}
		} elseif ( is_string( $value ) ) {
			if ( str_contains( $value, '<' ) ) {
				$this->assertTrue(
					str_starts_with( $key, 'html-' ) || $key === 'html',
					"Template data containing HTML must be prefixed with `html-` ($key)"
				);
			}
		} elseif ( is_bool( $value ) ) {
			$this->assertTrue(
				str_starts_with( $key, 'is-' ) || str_starts_with( $key, 'has-' ),
				"Template data containing booleans must be prefixed with `is-` or `has-` ($key)"
			);
		} elseif ( is_numeric( $value ) ) {
			$this->assertTrue(
				str_starts_with( $key, 'number-' ),
				"Template data containing numbers must be prefixed with `number-` ($key)"
			);
		} else {
			$this->fail(
				"Keys must be primitives e.g. arrays OR strings OR bools OR null ($key)."
			);
		}
	}

	/**
	 * @covers \MediaWiki\Skin\Skin
	 * @covers \MediaWiki\Skin\Components\SkinComponentLogo
	 * @covers \MediaWiki\Skin\Components\SkinComponentSearch
	 * @covers \MediaWiki\Skin\Components\SkinComponentTableOfContents
	 * @covers \MediaWiki\Skin\Components\SkinComponentFooter
	 */
	public function testGetTemplateData() {
		$config = $this->getServiceContainer()->getMainConfig();
		$bodytext = '<p>hello</p>';
		$context = new RequestContext();
		$title = Title::makeTitle( NS_MAIN, 'Mustache skin' );
		$context->setTitle( $title );
		$out = $this->getMockOutputPage( $bodytext, $title );
		$context->setOutput( $out );
		$this->overrideConfigValue( MainConfigNames::Logos, [] );
		$skin = new SkinMustache( [
			'name' => 'test',
			'menus' => [],
			'templateDirectory' => __DIR__,
		] );
		$context->setConfig( $config );
		$skin->setContext( $context );
		$data = $skin->getTemplateData();

		// Validate the default template data respects the naming rules
		foreach ( $data as $key => $_ ) {
			$this->validateTemplateData( $data, $key );
		}

		// Validate search data
		$searchData = $data['data-search-box'];
		foreach ( $searchData as $key => $_ ) {
			$this->validateTemplateData( $searchData, $key );
		}
	}

	/**
	 * A skin for the given user. Its page template is
	 * tests/phpunit/data/templates/skin_fragments.mustache, which prints ANON or USER
	 * and then the foobar fragment ("hello world!").
	 *
	 * @param User $user
	 * @param string|null $mode Value of $wgOutputUseFragments. Null turns fragments off.
	 * @param string[] $fragments
	 */
	private function newFragmentSkin(
		User $user,
		?string $mode,
		array $fragments = [ 'foobar' ]
	): SkinMustache {
		$this->overrideConfigValue( MainConfigNames::OutputUseFragments, $mode );

		$context = new RequestContext();
		$context->setTitle( Title::makeTitle( NS_MAIN, 'Mustache skin' ) );
		$context->setUser( $user );

		$options = [
			'name' => 'test',
			'templateDirectory' => dirname( __DIR__, 2 ) . '/data/templates',
			'template' => 'skin_fragments',
			'fragments' => $fragments,
		];
		$skin = new class( $options ) extends SkinMustache implements SkinSupportingFragments {
			public function getTemplateData() {
				return [ 'is-anon' => $this->getUser()->isAnon() ];
			}
		};
		$context->setSkin( $skin );
		$skin->setContext( $context );

		return $skin;
	}

	public function testGenerateHTMLWithFragmentsDisabled() {
		$skin = $this->newFragmentSkin( new User(), null );

		$html = $skin->generateHTML();

		$this->assertStringContainsString( 'hello world!', $html );
		$this->assertStringNotContainsString( 'esi:include', $html );
	}

	public function testGenerateHTMLWrapsFragmentForAnonymousUser() {
		$skin = $this->newFragmentSkin( new User(), OutputStrategy::MODE_ESI );

		$html = $skin->generateHTML();

		$this->assertStringContainsString( self::ESI_INCLUDE, $html );
		$this->assertStringContainsString(
			"<!--esi <esi:remove> -->hello world!\n<!--esi </esi:remove> -->", $html
		);
	}

	public function testGenerateHTMLDoesNotWrapFragmentForNamedUser() {
		$skin = $this->newFragmentSkin( $this->getTestUser()->getUser(), OutputStrategy::MODE_ESI );

		$html = $skin->generateHTML();

		$this->assertStringContainsString( 'USER hello world!', $html );
		$this->assertStringNotContainsString( 'esi:include', $html );
	}

	private function newTempUser(): User {
		$this->enableAutoCreateTempUser();
		$status = $this->getServiceContainer()->getTempUserCreator()
			->create( null, new FauxRequest() );

		$this->assertStatusOK( $status );
		return $status->getUser();
	}

	public function testGenerateHTMLRendersTempUserPageAsAnonymous() {
		$tempUser = $this->newTempUser();
		$skin = $this->newFragmentSkin( $tempUser, OutputStrategy::MODE_ESI );

		$html = $skin->generateHTML();

		$this->assertStringContainsString( 'ANON ' . self::ESI_INCLUDE, $html );
		$this->assertSame( $tempUser, $skin->getUser() );
	}

	public function testGenerateHTMLRendersTempUserPageAsAnonymousWithoutSkinFragments() {
		$tempUser = $this->newTempUser();
		$skin = $this->newFragmentSkin( $tempUser, OutputStrategy::MODE_ESI, [] );

		$html = $skin->generateHTML();

		$this->assertSame( 'ANON', trim( $html ) );
		$this->assertSame( $tempUser, $skin->getUser() );
	}
}
