<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Api\Vocab;

use MediaWiki\Title\TitleFormatter;
use MediaWiki\User\UserNameUtils;

/**
 * Gives the VocabRenderer of each dialect.
 *
 * Experimental, see T440117.
 *
 * @since 1.48
 * @unstable
 */
class VocabRendererFactory {

	/** @var array<string,VocabRenderer> Per dialect, so each keeps its memoization cache */
	private array $renderers = [];

	private readonly VocabFields $fields;

	public function __construct( TitleFormatter $titleFormatter, UserNameUtils $userNameUtils ) {
		$this->fields = new VocabFields( $titleFormatter, $userNameUtils );
	}

	public function getRenderer( VocabDialect $dialect ): VocabRenderer {
		$this->renderers[$dialect->value] ??= new VocabRenderer( $this->fields, $dialect );
		return $this->renderers[$dialect->value];
	}
}
