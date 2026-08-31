<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Specials;

use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\SpecialPage\PageSizeQueryPage;
use MediaWiki\Title\NamespaceInfo;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Implements Special:Longpages
 *
 * @ingroup SpecialPage
 */
class SpecialLongPages extends PageSizeQueryPage {

	public function __construct(
		NamespaceInfo $namespaceInfo,
		IConnectionProvider $dbProvider,
		LinkBatchFactory $linkBatchFactory
	) {
		parent::__construct(
			'Longpages',
			$namespaceInfo,
		);
		$this->setDatabaseProvider( $dbProvider );
		$this->setLinkBatchFactory( $linkBatchFactory );
	}

	/** @inheritDoc */
	protected function sortDescending() {
		return true;
	}

	/** @inheritDoc */
	protected function getGroupName() {
		return 'maintenance';
	}
}

// @codeCoverageIgnoreStart
/** @deprecated class alias since 1.41 */
class_alias( SpecialLongPages::class, 'SpecialLongPages' );
// @codeCoverageIgnoreEnd
