<?php
/**
 * @license GPL-2.0-or-later
 * @file
 * @ingroup Maintenance
 */

use MediaWiki\Maintenance\LoggedUpdateMaintenance;
use MediaWiki\Maintenance\LoggedUpdateOutcome;

// @codeCoverageIgnoreStart
require_once __DIR__ . '/Maintenance.php';
// @codeCoverageIgnoreEnd

/**
 * Initialize the edit counts of users whose user_editcount field is NULL.
 *
 * Old versions of MediaWiki left the edit count of existing accounts NULL, and
 * initialized it when it was first needed. MediaWiki no longer does that, so this
 * counts the edits of such users once, using recountUserEdits.php --only-null.
 *
 * @since 1.48
 * @ingroup Maintenance
 */
class FixNullUserEditCounts extends LoggedUpdateMaintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Initialize user edit counts that are NULL' );
		$this->setBatchSize( 100 );
	}

	/** @inheritDoc */
	protected function getUpdateKey() {
		return __CLASS__;
	}

	/** @inheritDoc */
	protected function doDBUpdates(): LoggedUpdateOutcome {
		$recount = $this->createChild( RecountUserEdits::class );
		$recount->setOption( 'only-null', true );
		$recount->setBatchSize( $this->getBatchSize() );
		$recount->execute();

		return LoggedUpdateOutcome::COMPLETE;
	}
}

// @codeCoverageIgnoreStart
$maintClass = FixNullUserEditCounts::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
