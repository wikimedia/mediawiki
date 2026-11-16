<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Api\Vocab;

/**
 * Conversions that a dialect applies to the value of a field when it writes it,
 * such as the habits of the action API: 0 for a missing id, spaces in titles,
 * the anon and temp flags. The value itself comes from VocabFields; which field
 * gets which conversion is up to the dialect tables of VocabRenderer.
 *
 * Experimental, see T440117.
 *
 * @since 1.48
 * @internal
 */
class VocabConversions {

	/** The conversions that a field entry can name */
	public const NAMES = [ 'spaces', 'zeroIfMissing', 'userFlags', 'infinityIfMissing', 'emptyIfMissing' ];

	/**
	 * Apply a conversion to the value of a field.
	 *
	 * @param string $conversion One of NAMES
	 * @param string|null $key The output key, null if the conversion picks the keys
	 * @param mixed $value The value of the field, see VocabFields
	 * @param array $options The options of the term, e.g. its prefix
	 * @return array key => value pairs
	 */
	public static function convert( string $conversion, ?string $key, mixed $value, array $options ): array {
		return match ( $conversion ) {
			'spaces' => self::spaces( $key, $value ),
			'zeroIfMissing' => self::zeroIfMissing( $key, $value ),
			'userFlags' => self::userFlags( $value, $options ),
			'infinityIfMissing' => self::infinityIfMissing( $key, $value ),
			'emptyIfMissing' => self::emptyIfMissing( $key, $value ),
		};
	}

	/**
	 * Conversion: underscores to spaces, the text form of a title. Left out without a value.
	 */
	private static function spaces( ?string $key, ?string $value ): array {
		return $value === null ? [] : [ $key => strtr( $value, '_', ' ' ) ];
	}

	/**
	 * Conversion: 0 for an id that does not apply, as the action API has always written.
	 */
	private static function zeroIfMissing( ?string $key, ?int $value ): array {
		return [ $key => $value ?? 0 ];
	}

	/**
	 * Conversion of the user type: the temp and anon flags of the action API.
	 * None with a prefix, since keys like byanon never existed.
	 */
	private static function userFlags( ?string $value, array $options ): array {
		if ( ( $options['prefix'] ?? '' ) !== '' ) {
			return [];
		}
		$flags = [];
		if ( $value === 'temp' ) {
			$flags['temp'] = true;
		}
		if ( $value === 'anonymous' || $value === 'external' ) {
			$flags['anon'] = true;
		}
		return $flags;
	}

	/**
	 * Conversion of the expiry timestamp: 'infinity' if there is none,
	 * as the action API has always written it.
	 */
	private static function infinityIfMissing( ?string $key, ?string $value ): array {
		return [ $key => $value ?? 'infinity' ];
	}

	/**
	 * Conversion: an empty string if there is no value, e.g. for an expiry that never comes.
	 * Not null, since event schemas do not allow null values.
	 */
	private static function emptyIfMissing( ?string $key, ?string $value ): array {
		return [ $key => $value ?? '' ];
	}
}
