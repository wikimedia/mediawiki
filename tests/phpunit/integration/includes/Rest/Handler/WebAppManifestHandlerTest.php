<?php

namespace MediaWiki\Tests\Rest\Handler;

use MediaWiki\MainConfigNames;
use MediaWiki\Rest\ResponseInterface;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Rest\Handler\WebAppManifestHandler
 */
class WebAppManifestHandlerTest extends MediaWikiIntegrationTestCase {
	use HandlerIntegrationTestTrait;

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			// Set the REST path explicitly (T447536).
			MainConfigNames::RestPath => '/rest.php',
			MainConfigNames::Sitename => 'Test Wiki',
			MainConfigNames::AppleTouchIcon => '/apple-touch-icon.png',
			MainConfigNames::WebAppManifest => [],
		] );
	}

	private function fetchManifest(): ResponseInterface {
		return $this->execute( [ 'path' => '/rest.php/site/v1/manifest' ] );
	}

	private function fetchManifestMembers(): array {
		return json_decode( (string)$this->fetchManifest()->getBody(), true );
	}

	public function testGeneratesManifestFromSiteConfiguration() {
		$this->assertEquals(
			[
				'name' => 'Test Wiki',
				'lang' => 'en',
				'dir' => 'ltr',
				'start_url' => '/wiki/Main_Page',
				'scope' => '/',
				'display' => 'standalone',
				'icons' => [ [ 'src' => '/apple-touch-icon.png' ] ],
			],
			$this->fetchManifestMembers()
		);
	}

	public function testDeclaresContentLanguageAsBcp47WithItsDirection() {
		$this->overrideConfigValue( MainConfigNames::LanguageCode, 'ku-arab' );

		$members = $this->fetchManifestMembers();

		$this->assertSame( 'ku-Arab', $members['lang'] );
		$this->assertSame( 'rtl', $members['dir'] );
	}

	public static function provideScope(): iterable {
		yield 'short URLs beside the script path' => [ '/wiki/$1', '/w', '/' ];
		yield 'URLs through index.php' => [ '/w/index.php?title=$1', '/w', '/w/' ];
		yield 'wiki in a subdirectory' => [ '/mywiki/wiki/$1', '/mywiki/w', '/mywiki/' ];
		yield 'scripts at the domain root' => [ '/index.php/$1', '', '/' ];
	}

	/**
	 * @dataProvider provideScope
	 */
	public function testScopeCoversArticleAndScriptPaths(
		string $articlePath,
		string $scriptPath,
		string $expectedScope
	) {
		$this->overrideConfigValues( [
			MainConfigNames::ArticlePath => $articlePath,
			MainConfigNames::ScriptPath => $scriptPath,
		] );

		$this->assertSame( $expectedScope, $this->fetchManifestMembers()['scope'] );
	}

	public function testOmitsIconsWithoutAppleTouchIcon() {
		$this->overrideConfigValue( MainConfigNames::AppleTouchIcon, false );

		$this->assertArrayNotHasKey( 'icons', $this->fetchManifestMembers() );
	}

	public function testConfiguredMemberReplacesGeneratedOne() {
		$this->overrideConfigValue( MainConfigNames::WebAppManifest, [ 'name' => 'Test App' ] );

		$this->assertSame( 'Test App', $this->fetchManifestMembers()['name'] );
	}

	public function testConfiguredMemberIsAdded() {
		$this->overrideConfigValue( MainConfigNames::WebAppManifest, [ 'theme_color' => '#36c' ] );

		$this->assertSame( '#36c', $this->fetchManifestMembers()['theme_color'] );
	}

	public function testIsNotFoundWhenDisabled() {
		$this->overrideConfigValue( MainConfigNames::WebAppManifest, false );

		$this->assertSame( 404, $this->fetchManifest()->getStatusCode() );
	}

	public function testIsServedAsManifestJson() {
		$this->assertSame(
			'application/manifest+json',
			$this->fetchManifest()->getHeaderLine( 'Content-Type' )
		);
	}

	public function testIsPubliclyCacheable() {
		$this->assertSame(
			'public, max-age=86400',
			$this->fetchManifest()->getHeaderLine( 'Cache-Control' )
		);
	}

	public function testDocumentsManifestJsonResponse() {
		$spec = json_decode(
			(string)$this->execute( [ 'path' => '/rest.php/specs/v0/module/site/v1' ] )->getBody(),
			true
		);

		$this->assertArrayHasKey(
			'application/manifest+json',
			$spec['paths']['/manifest']['get']['responses']['200']['content']
		);
	}
}
