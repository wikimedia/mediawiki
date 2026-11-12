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
	public function areFragmentsEnabled( IContextSource $context ): bool {
		// @TODO add a config variable that enables/disables fragments support
		$selectedSkin = $context->getSkin();
		if ( !$selectedSkin instanceof SkinSupportingFragments ) {
			return false;
		}
		// @TODO Add a config to limit by skin
		$user = $context->getUser();
		return $user->isAnon() || $user->isTemp();
	}
}
