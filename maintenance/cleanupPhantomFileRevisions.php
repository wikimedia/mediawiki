<?php
/**
 * Remove filerevision rows that have no counterpart in image/oldimage.
 *
 * @license GPL-2.0-or-later
 * @file
 * @ingroup Maintenance
 */

// @codeCoverageIgnoreStart
require_once __DIR__ . '/Maintenance.php';
// @codeCoverageIgnoreEnd

use MediaWiki\MainConfigNames;
use MediaWiki\Maintenance\Maintenance;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * Before b992592266f, LocalFile::recordUpload3() wrote filerevision before
 * the same-sha1 check and before the timestamp kludge (T439616). That left:
 * - filerevision rows for "fileexists-no-change" uploads, often file_latest,
 * - rows with a pre-kludge fr_timestamp that image/oldimage never got,
 * - fr_archive_name set on the phantom instead of the real old version.
 *
 * image/oldimage is the source of truth here, so this script makes
 * filerevision match it: delete unmatched and duplicate rows, insert missing
 * rows, fix fr_archive_name and file_latest.
 *
 * @ingroup Maintenance
 */
class CleanupPhantomFileRevisions extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Make filerevision match image/oldimage by removing phantom rows (T439616)' );
		$this->addOption( 'dry-run', 'Only report what would be changed' );
		$this->addOption( 'start', 'fr_id to start scanning from', false, true );
		$this->addOption( 'end', 'fr_id to stop scanning at', false, true );
		$this->setBatchSize( 500 );
	}

	public function execute() {
		$stage = $this->getConfig()->get( MainConfigNames::FileSchemaMigrationStage );
		if ( ( $stage & SCHEMA_COMPAT_WRITE_BOTH ) !== SCHEMA_COMPAT_WRITE_BOTH ) {
			$this->fatalError( 'This script needs image/oldimage as the source of truth, ' .
				'$wgFileSchemaMigrationStage must include SCHEMA_COMPAT_WRITE_BOTH.' );
		}

		$dryRun = $this->hasOption( 'dry-run' );
		$dbw = $this->getPrimaryDB();
		$start = (int)$this->getOption( 'start', 0 );
		$end = $this->getOption( 'end' );
		$batchSize = $this->getBatchSize();
		$totals = [ 'files' => 0, 'deleted' => 0, 'inserted' => 0, 'updated' => 0 ];

		do {
			$qb = $dbw->newSelectQueryBuilder()
				->select( [ 'fr_id', 'fr_file' ] )
				->from( 'filerevision' )
				->where( $dbw->expr( 'fr_id', '>=', $start ) )
				->orderBy( 'fr_id', SelectQueryBuilder::SORT_ASC )
				->limit( $batchSize )
				->caller( __METHOD__ );
			if ( $end !== null ) {
				$qb->andWhere( $dbw->expr( 'fr_id', '<=', (int)$end ) );
			}
			$res = $qb->fetchResultSet();
			if ( !$res->numRows() ) {
				break;
			}

			$fileIds = [];
			foreach ( $res as $row ) {
				$fileIds[(int)$row->fr_file] = true;
				$start = (int)$row->fr_id + 1;
			}
			$this->output( "Checking fr_id up to " . ( $start - 1 ) . "\n" );

			foreach ( array_keys( $fileIds ) as $fileId ) {
				$changes = $this->handleFile( $dbw, $fileId, $dryRun );
				if ( $changes ) {
					$totals['files']++;
					foreach ( $changes as $key => $count ) {
						$totals[$key] += $count;
					}
				}
			}
			$this->waitForReplication();
		} while ( $res->numRows() === $batchSize );

		$verb = $dryRun ? 'Would fix' : 'Fixed';
		$this->output( "$verb {$totals['files']} files: {$totals['deleted']} rows deleted, " .
			"{$totals['inserted']} inserted, {$totals['updated']} updated.\n" );
	}

	/**
	 * @return int[]|null Change counts, null if the file was already consistent
	 */
	private function handleFile( IDatabase $dbw, int $fileId, bool $dryRun ): ?array {
		$fileRow = $dbw->newSelectQueryBuilder()
			->select( [ 'file_name', 'file_latest' ] )
			->from( 'file' )
			->where( [ 'file_id' => $fileId, 'file_deleted' => 0 ] )
			->caller( __METHOD__ )->fetchRow();
		if ( !$fileRow ) {
			return null;
		}
		$name = $fileRow->file_name;

		$file = $this->getServiceContainer()->getRepoGroup()->getLocalRepo()->newFile( $name );
		if ( !$dryRun ) {
			$file->acquireFileLock();
		}
		$dbw->startAtomic( __METHOD__ );
		$lock = static function ( SelectQueryBuilder $qb ) use ( $dryRun ) {
			return $dryRun ? $qb : $qb->forUpdate();
		};

		$imageRow = $lock( $dbw->newSelectQueryBuilder()
			->select( '*' )
			->from( 'image' )
			->where( [ 'img_name' => $name ] )
		)->caller( __METHOD__ )->fetchRow();
		if ( !$imageRow ) {
			// Not caused by this bug, leave it alone.
			$dbw->endAtomic( __METHOD__ );
			if ( !$dryRun ) {
				$file->releaseFileLock();
			}
			$this->output( "Skipping File:$name, it has no image row.\n" );
			return null;
		}
		$oldimageRows = $lock( $dbw->newSelectQueryBuilder()
			->select( '*' )
			->from( 'oldimage' )
			->where( [ 'oi_name' => $name ] )
			->orderBy( 'oi_timestamp', SelectQueryBuilder::SORT_ASC )
		)->caller( __METHOD__ )->fetchResultSet();
		$frRows = $lock( $dbw->newSelectQueryBuilder()
			->select( [ 'fr_id', 'fr_timestamp', 'fr_sha1', 'fr_archive_name' ] )
			->from( 'filerevision' )
			->where( [ 'fr_file' => $fileId ] )
			->orderBy( 'fr_id', SelectQueryBuilder::SORT_ASC )
		)->caller( __METHOD__ )->fetchResultSet();

		// Expected versions keyed by (timestamp, sha1). oldimage can hold
		// duplicates of one key (T67264); migrateFileTables kept one row
		// for those, so accept any of their archive names.
		$expected = [];
		foreach ( $oldimageRows as $oi ) {
			$key = $oi->oi_timestamp . '|' . $oi->oi_sha1;
			$expected[$key] ??= [ 'source' => $oi, 'archiveNames' => [] ];
			$expected[$key]['archiveNames'][] = $oi->oi_archive_name;
		}
		$currentKey = $imageRow->img_timestamp . '|' . $imageRow->img_sha1;
		$expected[$currentKey] = [ 'source' => $imageRow, 'archiveNames' => [ '' ] ];

		$toDelete = [];
		$toUpdate = [];
		$kept = [];
		foreach ( $frRows as $fr ) {
			$key = $fr->fr_timestamp . '|' . $fr->fr_sha1;
			if ( !isset( $expected[$key] ) || isset( $kept[$key] ) ) {
				$toDelete[] = (int)$fr->fr_id;
				continue;
			}
			$kept[$key] = (int)$fr->fr_id;
			$archiveNames = $expected[$key]['archiveNames'];
			if ( !in_array( $fr->fr_archive_name, $archiveNames, true ) ) {
				$toUpdate[(int)$fr->fr_id] = $archiveNames[0];
			}
		}
		$missing = array_diff_key( $expected, $kept );

		$latestOk = isset( $kept[$currentKey] ) && (int)$fileRow->file_latest === $kept[$currentKey];
		if ( !$toDelete && !$toUpdate && !$missing && $latestOk ) {
			$dbw->endAtomic( __METHOD__ );
			if ( !$dryRun ) {
				$file->releaseFileLock();
			}
			return null;
		}

		$this->output( "File:$name (file_id $fileId): delete fr_id " .
			( $toDelete ? implode( ', ', $toDelete ) : 'none' ) .
			"; fix fr_archive_name on " . count( $toUpdate ) . " rows" .
			"; insert " . count( $missing ) . " rows.\n" );

		if ( !$dryRun ) {
			if ( $toDelete ) {
				$dbw->newDeleteQueryBuilder()
					->deleteFrom( 'filerevision' )
					->where( [ 'fr_id' => $toDelete ] )
					->caller( __METHOD__ )->execute();
			}
			foreach ( $toUpdate as $frId => $archiveName ) {
				$dbw->newUpdateQueryBuilder()
					->update( 'filerevision' )
					->set( [ 'fr_archive_name' => $archiveName ] )
					->where( [ 'fr_id' => $frId ] )
					->caller( __METHOD__ )->execute();
			}
			foreach ( $missing as $key => $info ) {
				$dbw->newInsertQueryBuilder()
					->insertInto( 'filerevision' )
					->row( $this->newFileRevisionRow( $fileId, $info['source'], $info['archiveNames'][0] ) )
					->caller( __METHOD__ )->execute();
				$kept[$key] = $dbw->insertId();
			}
			$dbw->newUpdateQueryBuilder()
				->update( 'file' )
				->set( [ 'file_latest' => $kept[$currentKey] ] )
				->where( [ 'file_id' => $fileId ] )
				->caller( __METHOD__ )->execute();
		}

		$dbw->endAtomic( __METHOD__ );
		if ( !$dryRun ) {
			$file->releaseFileLock();
			// Clients (READ_NEW) share this WAN key and may have cached the phantom timestamp.
			$file->invalidateCache();
		}

		return [
			'deleted' => count( $toDelete ),
			'inserted' => count( $missing ),
			'updated' => count( $toUpdate ),
		];
	}

	private function newFileRevisionRow( int $fileId, stdClass $source, string $archiveName ): array {
		$prefix = isset( $source->img_name ) ? 'img_' : 'oi_';
		return [
			'fr_file' => $fileId,
			'fr_size' => $source->{$prefix . 'size'},
			'fr_width' => $source->{$prefix . 'width'},
			'fr_height' => $source->{$prefix . 'height'},
			'fr_metadata' => $source->{$prefix . 'metadata'},
			'fr_bits' => $source->{$prefix . 'bits'},
			'fr_description_id' => $source->{$prefix . 'description_id'},
			'fr_actor' => $source->{$prefix . 'actor'},
			'fr_timestamp' => $source->{$prefix . 'timestamp'},
			'fr_sha1' => $source->{$prefix . 'sha1'},
			'fr_archive_name' => $archiveName,
			'fr_deleted' => $prefix === 'oi_' ? $source->oi_deleted : 0,
		];
	}
}

// @codeCoverageIgnoreStart
$maintClass = CleanupPhantomFileRevisions::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
