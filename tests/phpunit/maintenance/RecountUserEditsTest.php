<?php

namespace MediaWiki\Tests\Maintenance;

use RecountUserEdits;

/**
 * @covers \RecountUserEdits
 * @group Database
 */
class RecountUserEditsTest extends MaintenanceBaseTestCase {

	public function getMaintenanceClass() {
		return RecountUserEdits::class;
	}

	public function testExecute() {
		$editor = $this->getMutableTestUser()->getUser();
		$nonEditor = $this->getMutableTestUser()->getUserIdentity();
		$page = $this->getNonexistingTestPage();
		$this->editPage( $page, 'A', '', NS_MAIN, $editor );
		$this->editPage( $page, 'B', '', NS_MAIN, $editor );
		// Deleted edits are counted too
		$deletedPage = $this->getNonexistingTestPage();
		$this->editPage( $deletedPage, 'C', '', NS_MAIN, $editor );
		$this->deletePage( $deletedPage );

		// Make the stored edit counts wrong
		$db = $this->getDb();
		$db->newUpdateQueryBuilder()
			->update( 'user' )
			->set( [ 'user_editcount' => 10 ] )
			->where( [ 'user_id' => [ $editor->getId(), $nonEditor->getId() ] ] )
			->caller( __METHOD__ )
			->execute();

		// Use small batches to check that all of them are processed
		$this->maintenance->setBatchSize( 1 );
		$this->maintenance->execute();

		$this->newSelectQueryBuilder()
			->select( [ 'user_id', 'user_editcount' ] )
			->from( 'user' )
			->where( [ 'user_id' => [ $editor->getId(), $nonEditor->getId() ] ] )
			->orderBy( 'user_id' )
			->caller( __METHOD__ )
			->assertResultSet( [
				[ (string)$editor->getId(), '3' ],
				[ (string)$nonEditor->getId(), '0' ],
			] );
	}

	public function testExecute_onlyNull() {
		$uninitialized = $this->getMutableTestUser()->getUser();
		$initialized = $this->getMutableTestUser()->getUser();
		$page = $this->getNonexistingTestPage();
		$this->editPage( $page, 'A', '', NS_MAIN, $uninitialized );
		$this->editPage( $page, 'B', '', NS_MAIN, $uninitialized );
		$this->editPage( $page, 'C', '', NS_MAIN, $initialized );

		$db = $this->getDb();
		$db->newUpdateQueryBuilder()
			->update( 'user' )
			->set( [ 'user_editcount' => null ] )
			->where( [ 'user_id' => $uninitialized->getId() ] )
			->caller( __METHOD__ )
			->execute();
		// Wrong, but not NULL, so it should be left alone
		$db->newUpdateQueryBuilder()
			->update( 'user' )
			->set( [ 'user_editcount' => 10 ] )
			->where( [ 'user_id' => $initialized->getId() ] )
			->caller( __METHOD__ )
			->execute();

		$this->maintenance->setBatchSize( 1 );
		$this->maintenance->setOption( 'only-null', true );
		$this->maintenance->execute();

		$this->newSelectQueryBuilder()
			->select( [ 'user_id', 'user_editcount' ] )
			->from( 'user' )
			->where( [ 'user_id' => [ $uninitialized->getId(), $initialized->getId() ] ] )
			->orderBy( 'user_id' )
			->caller( __METHOD__ )
			->assertResultSet( [
				[ (string)$uninitialized->getId(), '2' ],
				[ (string)$initialized->getId(), '10' ],
			] );
	}
}
