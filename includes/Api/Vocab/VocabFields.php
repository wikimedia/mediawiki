<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Api\Vocab;

use MediaWiki\Page\PageIdentity;
use MediaWiki\Page\PageReference;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\TitleFormatter;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserNameUtils;
use Wikimedia\IPUtils;
use Wikimedia\Timestamp\TimestampFormat as TS;

/**
 * The fields of the shared vocabulary: which facts each kind of term has, and how
 * they are read from its object. Decides in one place which pages have an id, which
 * kind of user this is, and so on. How a dialect writes them is up to VocabRenderer.
 *
 * Experimental, see T440117.
 *
 * @since 1.48
 * @internal Use VocabRendererFactory
 */
class VocabFields {

	/** The fields of each kind, named as in the published schema */
	public const FIELDS = [
		'page' => [ 'namespace', 'title', 'id', 'unprefixed_title' ],
		'revision' => [ 'id', 'page_id' ],
		'user' => [ 'name', 'id', 'type' ],
		'expiry' => [ 'infinite', 'timestamp' ],
	];

	public function __construct(
		private readonly TitleFormatter $titleFormatter,
		private readonly UserNameUtils $userNameUtils,
	) {
	}

	/**
	 * The value of a field of a term, read from its object, or null if it has none.
	 */
	public function get( VocabTerm $term, string $field ): mixed {
		return match ( $term->kind ) {
			'page' => $this->getPageField( $term->value, $field ),
			'revision' => self::getRevisionField( $term->value, $field ),
			'user' => $this->getUserField( $term->value, $field ),
			'expiry' => self::getExpiryField( $term->value, $field ),
		};
	}

	private function getPageField( PageReference $page, string $field ): mixed {
		return match ( $field ) {
			'namespace' => $page->getNamespace(),
			// The prefixed DB key
			'title' => $this->titleFormatter->getPrefixedDBkey( $page ),
			// Pages that cannot exist (e.g. special pages) and page references have none,
			// pages that do not exist yet have 0
			'id' => $page instanceof PageIdentity && $page->canExist() ? $page->getId() : null,
			'unprefixed_title' => $page->getDBkey(),
		};
	}

	private static function getRevisionField( RevisionRecord $revision, string $field ): mixed {
		return match ( $field ) {
			'id' => $revision->getId(),
			'page_id' => $revision->getPageId(),
		};
	}

	private function getUserField( UserIdentity $user, string $field ): mixed {
		return match ( $field ) {
			'name' => $user->getName(),
			// Only registered users (named or temporary) have one
			'id' => $user->isRegistered() ? $user->getId() : null,
			'type' => $this->getUserType( $user ),
		};
	}

	private static function getExpiryField( ?string $expiry, string $field ): mixed {
		return match ( $field ) {
			'infinite' => self::isInfinite( $expiry ),
			'timestamp' => self::isInfinite( $expiry ) ? null : wfTimestamp( TS::ISO_8601, $expiry ),
		};
	}

	/**
	 * Unregistered names that are not IPs come from imports or are reserved,
	 * e.g. "MediaWiki default".
	 *
	 * @return string named, temp, anonymous or external
	 */
	private function getUserType( UserIdentity $user ): string {
		if ( $user->isRegistered() ) {
			return $this->userNameUtils->isTemp( $user->getName() ) ? 'temp' : 'named';
		}
		return IPUtils::isIPAddress( $user->getName() ) ? 'anonymous' : 'external';
	}

	private static function isInfinite( ?string $expiry ): bool {
		return $expiry === null || $expiry === '' || wfIsInfinity( $expiry );
	}
}
