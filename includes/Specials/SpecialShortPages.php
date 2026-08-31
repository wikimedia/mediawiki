<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Specials;

use MediaWiki\MainConfigNames;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\SpecialPage\PageSizeQueryPage;
use MediaWiki\Title\NamespaceInfo;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * List of the shortest pages in the database.
 *
 * @ingroup SpecialPage
 */
class SpecialShortPages extends PageSizeQueryPage {

	public function __construct(
		NamespaceInfo $namespaceInfo,
		IConnectionProvider $dbProvider,
		LinkBatchFactory $linkBatchFactory
	) {
		parent::__construct(
			'Shortpages',
			$namespaceInfo,
		);
		$this->setDatabaseProvider( $dbProvider );
		$this->setLinkBatchFactory( $linkBatchFactory );
	}

	/** @inheritDoc */
	protected function getExcludedPageProperty(): ?string {
		return 'expectshortpage';
	}

	/** @inheritDoc */
	protected function getNamespaceExclusionsConfig(): ?string {
		return MainConfigNames::ShortPagesNamespaceExclusions;
	}

	/** @inheritDoc */
	protected function runQueryHook( array &$tables, array &$conds, array &$joinConds, array &$options ): void {
		$this->getHookRunner()->onShortPagesQuery( $tables, $conds, $joinConds, $options );
	}

	/** @inheritDoc */
	protected function sortDescending() {
		return false;
	}

	/** @inheritDoc */
	protected function getGroupName() {
		return 'maintenance';
	}
}

// @codeCoverageIgnoreStart
/**
 * Retain the old class name for backwards compatibility.
 * @deprecated since 1.41
 */
class_alias( SpecialShortPages::class, 'SpecialShortPages' );
// @codeCoverageIgnoreEnd
