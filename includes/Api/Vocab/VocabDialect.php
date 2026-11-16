<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Api\Vocab;

use LogicException;

/**
 * The dialects in which VocabRenderer renders vocabulary terms.
 *
 * Each dialect has options for each kind of term (see DIALECTS), in the grammar of
 * VocabTerm::withOptionsFor(). The options of a term merge with them. A field
 * entry is one of:
 * - true: write the field under its own name
 * - false or null: leave it out
 * - a string: write it under that key
 * - [ key, conversion ]: write it under that key (null if the conversion picks the keys),
 *   converted by one of VocabConversions::NAMES. A string from the term renames the
 *   key and keeps the conversion.
 * A field without a value is left out, unless a conversion handles it.
 *
 * Experimental, see T440117.
 *
 * @since 1.48
 * @unstable
 */
enum VocabDialect: string {
	/** The keys the action API has always used, e.g. ns, title and pageid */
	case ActionLegacy = 'action-legacy';

	/** Objects described by vocabulary-v1-beta.json, for REST responses */
	case Rest26 = 'rest26';

	private const DIALECTS = [
		self::ActionLegacy->value => [
			'page' => [ 'spread' => true, 'fields' => [
				'namespace' => 'ns',
				'title' => [ 'title', 'spaces' ],
				'id' => [ 'pageid', 'zeroIfMissing' ],
				'unprefixed_title' => false,
			] ],
			'revision' => [ 'spread' => true, 'fields' => [
				'id' => 'revid',
				'page_id' => 'pageid',
			] ],
			'user' => [ 'spread' => true, 'fields' => [
				'name' => 'user',
				'id' => [ 'userid', 'zeroIfMissing' ],
				'type' => [ null, 'userFlags' ],
			] ],
			'expiry' => [ 'pluck' => 'expiry', 'fields' => [
				'infinite' => false,
				'timestamp' => [ 'expiry', 'infinityIfMissing' ],
			] ],
		],
		self::Rest26->value => [
			'page' => [ 'fields' => [
				'namespace' => true,
				'title' => true,
				'id' => true,
				'unprefixed_title' => false,
			] ],
			'revision' => [ 'fields' => [ 'id' => true, 'page_id' => true ] ],
			'user' => [ 'fields' => [ 'name' => true, 'id' => true, 'type' => true ] ],
			'expiry' => [ 'pluck' => 'expiry', 'fields' => [
				'infinite' => false,
				'timestamp' => [ 'expiry', 'emptyIfMissing' ],
			] ],
		],
	];

	/**
	 * The options of this dialect for a kind of term, which the options of a term merge with.
	 *
	 * @param string $kind A key of VocabFields::FIELDS
	 * @return array Options in the grammar of VocabTerm::withOptionsFor()
	 */
	public function getOptions( string $kind ): array {
		return self::DIALECTS[$this->value][$kind]
			?? throw new LogicException( "Dialect {$this->value} has no options for $kind" );
	}
}
