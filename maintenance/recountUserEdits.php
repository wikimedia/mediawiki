<?php
/**
 * Recalculate user edit counts from the number of live and deleted revisions
 * of each user.
 *
 * @license GPL-2.0-or-later
 * @file
 * @ingroup Maintenance
 */

// @codeCoverageIgnoreStart
require_once __DIR__ . '/Maintenance.php';
// @codeCoverageIgnoreEnd

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

class RecountUserEdits extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Batch-recalculate user edit counts from the revision and archive tables' );
		$this->addOption( 'only-null', 'Only set the edit count of users whose edit count is NULL, ' .
			'i.e. has not been initialized yet' );
		$this->setBatchSize( 100 );
	}

	public function execute() {
		$dbw = $this->getPrimaryDB();
		$dbr = $this->getReplicaDB();
		$batchSize = $this->getBatchSize();
		$onlyNull = $this->hasOption( 'only-null' );
		$lastUser = (int)$dbr->newSelectQueryBuilder()
			->select( 'MAX(user_id)' )
			->from( 'user' )
			->caller( __METHOD__ )->fetchField();
		if ( !$lastUser ) {
			$this->output( "No users.\n" );
			return;
		}

		$editCountSql = $this->getEditCountSql( $dbr );
		$start = ConvertibleTimestamp::hrtime();
		$migrated = 0;
		for ( $min = 0; $min <= $lastUser; $min += $batchSize ) {
			$max = $min + $batchSize;

			$queryBuilder = $dbr->newSelectQueryBuilder()
				->select( [ 'user_id', 'new_editcount' => $editCountSql ] )
				->from( 'user' )
				->where( $dbr->expr( 'user_id', '>', $min )->and( 'user_id', '<=', $max ) );
			if ( $onlyNull ) {
				$queryBuilder->andWhere( [ 'user_editcount' => null ] );
			}
			$result = $queryBuilder->caller( __METHOD__ )->fetchResultSet();

			$this->beginTransactionRound( __METHOD__ );
			foreach ( $result as $row ) {
				$updateBuilder = $dbw->newUpdateQueryBuilder()
					->update( 'user' )
					->set( [ 'user_editcount' => (int)$row->new_editcount ] )
					->where( [ 'user_id' => (int)$row->user_id ] );
				if ( $onlyNull ) {
					$updateBuilder->andWhere( [ 'user_editcount' => null ] );
				}
				$updateBuilder->caller( __METHOD__ )->execute();
				++$migrated;
			}
			$this->commitTransactionRound( __METHOD__ );

			$delta = ( ConvertibleTimestamp::hrtime() - $start ) / 1e9;
			$rate = ( $delta == 0.0 ) ? 0.0 : $migrated / $delta;
			$this->output( sprintf( "%s %d (%0.1f%%) done in %0.1f secs (%0.3f accounts/sec).\n",
				WikiMap::getCurrentWikiDbDomain()->getId(),
				$migrated,
				min( $max, $lastUser ) / $lastUser * 100.0,
				$delta,
				$rate ) );
		}

		$this->output( "Done!\n" );
	}

	/**
	 * Get an SQL expression for the number of live and deleted revisions of
	 * the user in the user_id field of the outer query
	 *
	 * @param IReadableDatabase $db
	 * @return string
	 */
	private function getEditCountSql( IReadableDatabase $db ): string {
		$revisions = $db->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'revision' )
			->join( 'actor', 'actor_rev_user', 'actor_rev_user.actor_id = rev_actor' )
			->where( 'user_id = actor_rev_user.actor_user' )
			->caller( __METHOD__ )->getSQL();
		$archived = $db->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'archive' )
			->join( 'actor', 'actor_ar_user', 'actor_ar_user.actor_id = ar_actor' )
			->where( 'user_id = actor_ar_user.actor_user' )
			->caller( __METHOD__ )->getSQL();

		return "(($revisions) + ($archived))";
	}
}

// @codeCoverageIgnoreStart
$maintClass = RecountUserEdits::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
