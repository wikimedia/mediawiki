<?php
namespace MediaWiki\Skin\Fragments;

/**
 * Interface that allows to flag whether skin supports Fragments.
 *
 * Each skin can define its own fragments set.
 * Additional fragments configuration like fragments TTL should be handled by Skin options.
 *
 * @unstable
 * @since 1.48
 */
interface SkinSupportingFragments {

	public function getFragment( string $fragmentName, array $templateData ): string;

}
