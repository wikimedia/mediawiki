<?php

namespace MediaWiki\Tests\Api\Query;

use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\User\UserEditTracker;
use MediaWiki\User\UserIdentity;

/**
 * @group API
 * @group Database
 * @group medium
 *
 * @covers \MediaWiki\Api\ApiQueryUsers
 */
class ApiQueryUsersTest extends ApiTestCase {

	public function testPreloadsEditCounts() {
		$userA = $this->getMutableTestUser()->getUser();
		$userB = $this->getMutableTestUser()->getUser();

		$editTracker = $this->createMock( UserEditTracker::class );
		$editTracker->expects( $this->once() )
			->method( 'preloadUserEditCountCache' )
			->with( $this->callback( static function ( array $users ) use ( $userA, $userB ) {
				$ids = array_map( static fn ( UserIdentity $u ) => $u->getId(), $users );
				sort( $ids );
				return $ids === [ $userA->getId(), $userB->getId() ];
			} ) );
		$this->setService( 'UserEditTracker', $editTracker );

		$this->doApiRequest( [
			'action' => 'query',
			'list' => 'users',
			'ususers' => $userA->getName() . '|' . $userB->getName(),
			'usprop' => 'editcount',
		] );
	}
}
