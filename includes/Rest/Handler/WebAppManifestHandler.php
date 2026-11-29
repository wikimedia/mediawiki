<?php

/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Rest\Handler;

use MediaWiki\Config\Config;
use MediaWiki\Language\Language;
use MediaWiki\MainConfigNames;
use MediaWiki\MainConfigSchema;
use MediaWiki\Rest\Handler;
use MediaWiki\Rest\Response;
use MediaWiki\Rest\ResponseHeaders;
use MediaWiki\Title\Title;

/**
 * Serves the web app manifest, which browsers read to install the wiki as an app.
 *
 * @see https://www.w3.org/TR/appmanifest/
 * @since 1.48
 */
class WebAppManifestHandler extends Handler {

	private const string CONTENT_TYPE = 'application/manifest+json';

	/** @see MainConfigSchema::WebAppManifest */
	private readonly array|false $configuredMembers;

	private readonly string $sitename;

	/** @see MainConfigSchema::AppleTouchIcon */
	private readonly string|false $appleTouchIcon;

	private readonly string $articlePath;

	private readonly string $scriptPath;

	public function __construct(
		Config $config,
		private readonly Language $contentLanguage,
	) {
		$this->configuredMembers = $config->get( MainConfigNames::WebAppManifest );
		$this->sitename = $config->get( MainConfigNames::Sitename );
		$this->appleTouchIcon = $config->get( MainConfigNames::AppleTouchIcon );
		$this->articlePath = $config->get( MainConfigNames::ArticlePath );
		$this->scriptPath = $config->get( MainConfigNames::ScriptPath );
	}

	public function execute(): Response {
		if ( $this->configuredMembers === false ) {
			return $this->getResponseFactory()
				->createHttpError( 404, [ 'message' => 'Disabled by configuration' ] );
		}

		$response = $this->getResponseFactory()->createJson(
			array_merge( $this->getGeneratedMembers(), $this->configuredMembers ),
			self::CONTENT_TYPE
		);
		$response->setHeader( ResponseHeaders::CACHE_CONTROL, 'public, max-age=86400' );

		return $response;
	}

	private function getGeneratedMembers(): array {
		$members = [
			'name' => $this->sitename,
			'lang' => $this->contentLanguage->toBcp47Code(),
			'dir' => $this->contentLanguage->getDir(),
			'start_url' => Title::newMainPage()->getLocalURL(),
			'scope' => $this->getScope(),
			'display' => 'standalone',
		];

		if ( $this->appleTouchIcon !== false ) {
			$members['icons'] = [ [ 'src' => $this->appleTouchIcon ] ];
		}

		return $members;
	}

	/**
	 * Get the default scope -- the directory which contains
	 * $wgScriptPath and $wgArticlePath
	 */
	private function getScope(): string {
		$articleDirectories = explode( '/', strstr( $this->articlePath, '$1', true ) );
		// The part after the last slash is not a directory
		array_pop( $articleDirectories );

		$scope = '';
		foreach ( explode( '/', $this->scriptPath ) as $i => $directory ) {
			if ( $directory !== ( $articleDirectories[$i] ?? null ) ) {
				break;
			}
			$scope .= $directory . '/';
		}

		return $scope;
	}

	/** @inheritDoc */
	public function needsWriteAccess() {
		return false;
	}

	protected function generateResponseSpec( string $method ): array {
		$spec = parent::generateResponseSpec( $method );
		$spec['200']['content'][self::CONTENT_TYPE]['schema']['type'] = 'object';

		return $spec;
	}
}
