<?php

namespace MediaWiki\Tests\Maintenance;

use FixNullUserEditCounts;

/**
 * @covers \FixNullUserEditCounts
 * @group Database
 */
class FixNullUserEditCountsTest extends MaintenanceBaseTestCase {

	protected function getMaintenanceClass() {
		return FixNullUserEditCounts::class;
	}

	public function testExecute() {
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
		// Wrong, but not NULL, so it is left alone
		$db->newUpdateQueryBuilder()
			->update( 'user' )
			->set( [ 'user_editcount' => 10 ] )
			->where( [ 'user_id' => $initialized->getId() ] )
			->caller( __METHOD__ )
			->execute();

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
