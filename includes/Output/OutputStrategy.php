<?php

namespace MediaWiki\Output;

use MediaWiki\Context\IContextSource;
use MediaWiki\Skin\Fragments\SkinSupportingFragments;

/**
 * Provide a decision on how to handle rendering - whether we support fragment cache or not
 * @unstable
 * @since 1.48
 */
class OutputStrategy {

	public const MODE_ESI = 'esi';

	public function __construct(
		private readonly ?string $fragmentsSupported = null,
	) {
	}

	public function areFragmentsEnabled( IContextSource $context ): bool {
		if ( (string)$this->fragmentsSupported === '' ) {
			// when fragmentsSupported is null, false or an empty string
			return false;
		}
		$selectedSkin = $context->getSkin();
		if ( !$selectedSkin instanceof SkinSupportingFragments ) {
			return false;
		}
		// @TODO Add a config to limit by skin
		$user = $context->getUser();
		return $user->isAnon() || $user->isTemp();
	}

	/**
	 * Returns the fragment decorator for the configured mode.
	 */
	public function getDecorator(): ESIFragmentDecorator {
		// ESIFragmentDecorator handles both the enabled and disabled (passthrough) cases.
		// When SSI support is added, this will select the appropriate decorator by mode.
		return new ESIFragmentDecorator( $this );
	}
}
