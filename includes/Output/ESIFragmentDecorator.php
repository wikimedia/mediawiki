<?php

namespace MediaWiki\Output;

use MediaWiki\Context\IContextSource;
use MediaWiki\Parser\Sanitizer;

/**
 * Wrap the specific fragment with ESI tags
 * Wrapping happens conditionally, whether the current request is eligible for caching
 * @unstable
 * @since 1.48
 */
class ESIFragmentDecorator {
	public function __construct(
		private readonly OutputStrategy $strategy
	) {
	}

	/**
	 * @param IContextSource $context Current context, required to check whether skin supports ESI
	 * @param callable(): string $fragmentRenderer A callable that will return a rendered HTML
	 * @param string $fragment The fragment name
	 * @return string Rendered HTML, that may be wrapped with fragment tags
	 */
	public function decorate(
		IContextSource $context,
		callable $fragmentRenderer,
		string $fragment
	): string {
		$output = $fragmentRenderer();

		if ( $this->strategy->areFragmentsEnabled( $context ) ) {
			$skin = $context->getSkin();
			$esiSrc = Sanitizer::encodeAttribute( "/esi/{$skin->getSkinName()}/{$fragment}" );
			$output = <<<HTML
<!--esi <esi:include src="$esiSrc" /> -->
<!--esi <esi:remove> -->$output<!--esi </esi:remove> -->
HTML;
		}
		return $output;
	}

}
