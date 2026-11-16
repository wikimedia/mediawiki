<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Api\Vocab;

/**
 * Renders the shared vocabulary for values in API results (see VocabTerm), in one
 * dialect. Get it from VocabRendererFactory.
 *
 * The objects in the terms (PageIdentity, UserIdentity, ...) are the canonical form.
 * VocabFields names their fields and reads them; this class decides how they are written.
 *
 * The options of the dialect decide how the fields are written (see VocabDialect), and
 * the options of a term merge with them, so a module only writes what differs. For each
 * field that is written, the value comes from VocabFields and goes through the conversion
 * that the options name (see VocabConversions). Only the fields that are written are read.
 *
 * Experimental, see T440117.
 *
 * @since 1.48
 * @unstable
 */
class VocabRenderer {

	/**
	 * Memoization cache for getMergedOptions(): per kind, the last options of a term and their
	 * merge with the dialect's. Terms in a list usually share their options, e.g. those
	 * of addTitleInfo(), so most terms skip the merge.
	 *
	 * @var array<string,array>
	 */
	private array $termOptionCache = [];

	/**
	 * @internal Use VocabRendererFactory
	 */
	public function __construct(
		private readonly VocabFields $fields,
		private readonly VocabDialect $dialect,
	) {
	}

	/**
	 * Whether the term is merged into the array that contains it.
	 */
	private function spreads( VocabTerm $term ): bool {
		return $this->getMergedOptions( $term )['spread'] ?? false;
	}

	/**
	 * Render a term.
	 *
	 * @return mixed An array, or a single value if the term is plucked
	 */
	public function render( VocabTerm $term ) {
		$options = $this->getMergedOptions( $term );
		$out = $this->renderFields( $term, $options['fields'], $options );

		if ( isset( $options['pluck'] ) ) {
			return $out[$options['pluck']] ?? null;
		}
		$prefix = $options['prefix'] ?? '';
		if ( $prefix !== '' ) {
			$prefixed = [];
			foreach ( $out as $k => $v ) {
				$prefixed[$prefix . $k] = $v;
			}
			$out = $prefixed;
		}
		return $out;
	}

	/**
	 * Render the terms directly in an array, including the domain objects that
	 * VocabTerm::fromValue() accepts. Terms that spread are merged in their place,
	 * without overwriting keys the array already has: code may have set such a
	 * key explicitly, and that value is what clients have always seen.
	 *
	 * @param array $data
	 * @return array The same array if it has no terms
	 */
	public function renderTerms( array $data ): array {
		$out = null;
		foreach ( $data as $key => $value ) {
			$term = is_object( $value ) ? VocabTerm::fromValue( $value ) : null;
			if ( !$term ) {
				if ( $out !== null ) {
					$out[$key] = $value;
				}
				continue;
			}
			// Only copy the array once it has a term
			$out ??= array_slice( $data, 0, (int)array_search( $key, array_keys( $data ), true ), true );
			$rendered = $this->render( $term );
			if ( !is_array( $rendered ) || !$this->spreads( $term ) ) {
				$out[$key] = $rendered;
				continue;
			}
			foreach ( $rendered as $k => $v ) {
				if ( $k === $key || !array_key_exists( $k, $data ) ) {
					$out[$k] = $v;
				}
			}
		}
		return $out ?? $data;
	}

	/**
	 * Render the terms in a value and in all arrays it contains, e.g. a REST response.
	 *
	 * @param mixed $data
	 * @return mixed
	 */
	public function renderTree( $data ) {
		$term = is_object( $data ) ? VocabTerm::fromValue( $data ) : null;
		if ( $term ) {
			$data = $this->render( $term );
		}
		if ( !is_array( $data ) ) {
			return $data;
		}
		$data = $this->renderTerms( $data );
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$rendered = $this->renderTree( $value );
				// Writing back unchanged arrays would copy them
				if ( $rendered !== $value ) {
					$data[$key] = $rendered;
				}
			}
		}
		return $data;
	}

	/**
	 * @param VocabTerm $term
	 * @param array $fields Enabled fields, as getMergedOptions() returns them
	 * @param array $options
	 * @return array
	 */
	private function renderFields( VocabTerm $term, array $fields, array $options ): array {
		$out = [];
		foreach ( $fields as $field => [ $key, $conversion ] ) {
			$value = $this->fields->get( $term, $field );
			if ( $conversion ) {
				$pairs = VocabConversions::convert( $conversion, $key, $value, $options );
			} elseif ( $value !== null ) {
				$pairs = [ $key => $value ];
			} else {
				continue;
			}
			foreach ( $pairs as $k => $v ) {
				$out[$k] = $v;
			}
		}
		return $out;
	}

	/**
	 * The options of the dialect for this kind, merged with the term's own.
	 * Fields become field => [ key, conversion|null ], enabled fields only, in the order of VocabFields::FIELDS.
	 */
	private function getMergedOptions( VocabTerm $term ): array {
		$termOptions = $term->options[$this->dialect->value] ?? [];
		// Comparing the same array is cheap, see $termOptionCache
		$last = &$this->termOptionCache[$term->kind];
		if ( $last === null || $last[0] !== $termOptions ) {
			$dialectOptions = $this->dialect->getOptions( $term->kind );
			$last = [ $termOptions, $this->merge( $term->kind, $dialectOptions, $termOptions ) ];
		}
		return $last[1];
	}

	private function merge( string $kind, array $dialectOptions, array $termOptions ): array {
		$fields = [];
		foreach ( VocabFields::FIELDS[$kind] as $field ) {
			$entry = self::normalize( $field, $dialectOptions['fields'][$field] ?? false );
			if ( array_key_exists( $field, $termOptions['fields'] ?? [] ) ) {
				$override = $termOptions['fields'][$field];
				$entry = match ( true ) {
					$override === null || $override === false => null,
					$override === true => $entry ?? [ $field, null ],
					// A rename keeps the dialect's conversion
					is_string( $override ) => [ $override, $entry[1] ?? null ],
					default => self::normalize( $field, $override ),
				};
			}
			if ( $entry !== null ) {
				$fields[$field] = $entry;
			}
		}
		return [ 'fields' => $fields ] + $termOptions + $dialectOptions;
	}

	/**
	 * @return array|null [ key, conversion|null ], or null if the field is left out
	 */
	private static function normalize( string $field, mixed $entry ): ?array {
		return match ( true ) {
			is_array( $entry ) => [ $entry[0], $entry[1] ],
			$entry === true => [ $field, null ],
			is_string( $entry ) => [ $entry, null ],
			// false or null
			default => null,
		};
	}

}
