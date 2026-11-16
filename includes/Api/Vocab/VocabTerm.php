<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Api\Vocab;

use InvalidArgumentException;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Page\PageReference;
use MediaWiki\Page\PageReferenceValue;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;

/**
 * A value of the shared API vocabulary, put into an ApiResult as is.
 *
 * The term only holds the value. ApiResult renders it when the result is read,
 * in the dialect the reader asks for (see VocabRenderer), so the module that adds
 * the term does not know, and cannot depend on, the form it ends up in.
 *
 * Needs no services, so static code like ApiQueryBase::addTitleInfo() can create terms.
 *
 * Experimental, see T440117.
 *
 * @since 1.48
 * @unstable
 */
final class VocabTerm {

	private const OPTIONS = [ 'fields', 'prefix', 'pluck', 'spread' ];

	/**
	 * In the action API, pages and users put into a result directly render as they always did.
	 * Fields not needed are left out, an unloaded User or WikiPage would hit the database for them.
	 */
	private const AS_TITLE = [ 'action-legacy' => [ 'pluck' => 'title', 'fields' => [ 'id' => false ] ] ];
	private const AS_NAME = [
		'action-legacy' => [ 'pluck' => 'user', 'fields' => [ 'id' => false, 'type' => false ] ],
	];

	/**
	 * @param string $kind A key of VocabFields::FIELDS
	 * @param mixed $value
	 * @param array<string,array> $options Per dialect value, see withOptionsFor()
	 */
	private function __construct(
		public readonly string $kind,
		public readonly mixed $value,
		public readonly array $options = [],
	) {
	}

	/**
	 * The term for a value put into a result: a VocabTerm, or a page or user
	 * added directly. Those render in the action API as the string they have
	 * always been cast to: the prefixed title text, or the user name.
	 *
	 * @param mixed $value
	 * @return self|null Null if the value is not part of the vocabulary
	 */
	public static function fromValue( mixed $value ): ?self {
		if ( $value instanceof self ) {
			return $value;
		}
		if ( $value instanceof UserIdentity ) {
			return new self( 'user', $value, self::AS_NAME );
		}
		if ( $value instanceof Title ) {
			// Interwiki titles are not pages of a wiki, keep their string form
			return $value->isExternal() ? null : new self( 'page', self::copyReference( $value ), self::AS_TITLE );
		}
		if ( $value instanceof PageReference ) {
			return new self( 'page', $value, self::AS_TITLE );
		}
		return null;
	}

	/**
	 * A page without its ID, such as a link target. Never looks up the ID.
	 */
	public static function pageReference( PageReference $page ): self {
		return new self( 'page', self::copyReference( $page ) );
	}

	/**
	 * A Title is also a PageIdentity, but asking it for the ID may hit the database.
	 */
	private static function copyReference( PageReference $page ): PageReferenceValue {
		return new PageReferenceValue( $page->getNamespace(), $page->getDBkey(), $page->getWikiId() );
	}

	/**
	 * A page, with its ID if it is a PageIdentity: 0 if the page does not exist, none if it
	 * cannot exist. A Title is copied as a reference, without the ID, since asking it for the
	 * ID may hit the database. A caller that knows the ID passes a PageIdentityValue, e.g.
	 * PageIdentityValue::tryNew( $id, $namespace, $dbKey, PageIdentity::LOCAL ) ?? $reference
	 */
	public static function page( PageReference $page ): self {
		return $page instanceof PageIdentity && !$page instanceof Title
			? new self( 'page', $page )
			: self::pageReference( $page );
	}

	public static function revision( RevisionRecord $revision ): self {
		return new self( 'revision', $revision );
	}

	public static function user( UserIdentity $user ): self {
		return new self( 'user', $user );
	}

	/**
	 * @param string|null $expiry Decoded with IReadableDatabase::decodeExpiry() where it was read
	 */
	public static function expiry( ?string $expiry ): self {
		return new self( 'expiry', $expiry );
	}

	/**
	 * Rough size for ApiResult's size limit, without rendering the term.
	 */
	public function getSizeEstimate(): int {
		// shortcut: ignores namespace names and ids, render instead if the limit must be exact
		return match ( $this->kind ) {
			'page' => strlen( $this->value->getDBkey() ),
			'user' => strlen( $this->value->getName() ),
			default => 0,
		} + 10;
	}

	/**
	 * Attach options for one dialect, typically to keep existing action API output.
	 * They merge with the defaults of the dialect, see VocabRenderer.
	 *
	 * @param VocabDialect $dialect
	 * @param array $options Any of:
	 *   - fields: array field => entry, where the entry is
	 *     true (render it, as the dialect does), false or null (leave it out),
	 *     a string (render it under that key), or [ key, conversion ] with a conversion
	 *     of VocabConversions::NAMES, that replaces the dialect's entry. Fields not mentioned keep
	 *     the dialect's entry.
	 *   - prefix: string added in front of every key the term produces
	 *   - pluck: string output key, to render the term as that one value instead of an object
	 *   - spread: bool whether to merge the keys into the containing array.
	 *     Keys already in that array win.
	 * @return self A copy. Options for the same dialect merge, fields merge per field.
	 */
	public function withOptionsFor( VocabDialect $dialect, array $options ): self {
		// Callers like addTitleInfo() pass the same options for every row, check them once
		static $checked = [];
		if ( ( $checked[$this->kind] ?? null ) !== $options ) {
			$this->checkOptions( $options );
			$checked[$this->kind] = $options;
		}

		$all = $this->options;
		$old = $all[$dialect->value] ?? null;
		if ( $old === null ) {
			// Without a merge, callers can share one options array between many terms
			$all[$dialect->value] = $options;
		} else {
			$all[$dialect->value] = [ 'fields' => ( $options['fields'] ?? [] ) + ( $old['fields'] ?? [] ) ]
				+ $options + $old;
		}
		return new self( $this->kind, $this->value, $all );
	}

	private function checkOptions( array $options ): void {
		$unknown = array_diff( array_keys( $options ), self::OPTIONS );
		if ( $unknown ) {
			throw new InvalidArgumentException( 'Unknown vocabulary option: ' . implode( ', ', $unknown ) );
		}
		if ( isset( $options['pluck'] ) && !is_string( $options['pluck'] ) ) {
			throw new InvalidArgumentException( 'pluck must be an output key' );
		}
		foreach ( $options['fields'] ?? [] as $field => $entry ) {
			if ( !in_array( $field, VocabFields::FIELDS[$this->kind], true ) ) {
				throw new InvalidArgumentException( "Unknown field for {$this->kind}: $field" );
			}
			if ( !( $entry === null || is_bool( $entry ) || is_string( $entry )
				|| ( is_array( $entry ) && count( $entry ) === 2
					&& ( $entry[0] === null || is_string( $entry[0] ) )
					&& in_array( $entry[1], VocabConversions::NAMES, true ) ) )
			) {
				throw new InvalidArgumentException( "Invalid entry for field $field" );
			}
		}
	}
}
