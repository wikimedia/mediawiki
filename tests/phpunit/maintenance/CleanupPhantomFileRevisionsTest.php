<?php

namespace MediaWiki\Tests\Maintenance;

use CleanupPhantomFileRevisions;
use MediaWiki\MainConfigNames;

/**
 * @covers \CleanupPhantomFileRevisions
 * @group Database
 */
class CleanupPhantomFileRevisionsTest extends MaintenanceBaseTestCase {

	protected function getMaintenanceClass() {
		return CleanupPhantomFileRevisions::class;
	}

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( MainConfigNames::FileSchemaMigrationStage,
			SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_OLD );
	}

	private function addFile( string $name, array $versions, array $phantoms ): int {
		$dbw = $this->getDb();
		$actorId = $this->getServiceContainer()->getActorNormalization()
			->acquireActorId( $this->getTestSysop()->getUserIdentity(), $dbw );
		$commentId = $this->getServiceContainer()->getCommentStore()
			->createComment( $dbw, 'comment' )->id;

		$dbw->newInsertQueryBuilder()
			->insertInto( 'file' )
			->row( [ 'file_name' => $name, 'file_latest' => 0, 'file_type' => 0, 'file_deleted' => 0 ] )
			->caller( __METHOD__ )->execute();
		$fileId = $dbw->insertId();

		$current = array_pop( $versions );
		$dbw->newInsertQueryBuilder()
			->insertInto( 'image' )
			->row( [
				'img_name' => $name,
				'img_size' => 1,
				'img_width' => 1,
				'img_height' => 1,
				'img_metadata' => '',
				'img_bits' => 8,
				'img_media_type' => 'BITMAP',
				'img_major_mime' => 'image',
				'img_minor_mime' => 'png',
				'img_description_id' => $commentId,
				'img_actor' => $actorId,
				'img_timestamp' => $dbw->timestamp( $current ),
				'img_sha1' => "sha$current",
			] )
			->caller( __METHOD__ )->execute();
		foreach ( $versions as $ts ) {
			$dbw->newInsertQueryBuilder()
				->insertInto( 'oldimage' )
				->row( [
					'oi_name' => $name,
					'oi_archive_name' => "$ts!$name",
					'oi_size' => 1,
					'oi_width' => 1,
					'oi_height' => 1,
					'oi_metadata' => '',
					'oi_bits' => 8,
					'oi_media_type' => 'BITMAP',
					'oi_major_mime' => 'image',
					'oi_minor_mime' => 'png',
					'oi_description_id' => $commentId,
					'oi_actor' => $actorId,
					'oi_timestamp' => $dbw->timestamp( $ts ),
					'oi_sha1' => "sha$ts",
					'oi_deleted' => 0,
				] )
				->caller( __METHOD__ )->execute();
		}

		$frIds = [];
		foreach ( [ ...$versions, $current, ...$phantoms ] as $ts ) {
			$dbw->newInsertQueryBuilder()
				->insertInto( 'filerevision' )
				->row( [
					'fr_file' => $fileId,
					'fr_metadata' => '',
					'fr_description_id' => $commentId,
					'fr_actor' => $actorId,
					'fr_timestamp' => $dbw->timestamp( $ts ),
					'fr_sha1' => "sha$ts",
					'fr_archive_name' => $ts === $current || in_array( $ts, $phantoms ) ? '' : "$ts!$name",
					'fr_deleted' => 0,
				] )
				->caller( __METHOD__ )->execute();
			$frIds[$ts] = $dbw->insertId();
		}
		$dbw->newUpdateQueryBuilder()
			->update( 'file' )
			->set( [ 'file_latest' => $frIds[$current] ] )
			->where( [ 'file_id' => $fileId ] )
			->caller( __METHOD__ )->execute();
		return $fileId;
	}

	public function testDryRunCountsEachFileOnce() {
		// Versions and a phantom row spread over several one-row batches.
		$fileId = $this->addFile( 'Phantom.png',
			[ '20200101000000', '20210101000000', '20220101000000' ], [ '20230101000000' ] );
		$this->addFile( 'Clean.png', [ '20200101000000', '20210101000000' ], [] );

		$this->maintenance->setOption( 'dry-run', true );
		$this->maintenance->setBatchSize( 1 );
		$this->maintenance->execute();

		$output = $this->getActualOutputForAssertion();
		$this->assertSame( 1, substr_count( $output, 'File:Phantom.png' ) );
		$this->assertStringContainsString(
			'Would fix 1 files: 1 rows deleted, 0 inserted, 0 updated.', $output );
		$this->assertSame( 4, (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'filerevision' )
			->where( [ 'fr_file' => $fileId ] )
			->caller( __METHOD__ )->fetchField() );
	}
}
