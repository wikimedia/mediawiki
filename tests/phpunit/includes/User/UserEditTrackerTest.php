<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Deferred\UserEditCountUpdate;
use MediaWiki\MainConfigNames;
use MediaWiki\Revision\MutableRevisionRecord;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorStore;
use MediaWiki\User\ActorStoreFactory;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\User\UserRigorOptions;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\RawSQLExpression;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\User\UserEditTracker
 * @group Database
 */
class UserEditTrackerTest extends MediaWikiIntegrationTestCase {

	use TempUserTestTrait;

	/**
	 * Do an edit
	 *
	 * @param UserIdentity $user
	 * @param string $timestamp
	 */
	private function editTrackerDoEdit( $user, $timestamp ) {
		$title = Title::newFromText( __FUNCTION__ );
		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title );
		if ( !$page->exists() ) {
			$page->insertOn( $this->getDb() );
		}

		$rev = MutableRevisionRecord::newFromContent( $title, new WikitextContent( $timestamp ) )
			->setComment( CommentStoreComment::newUnsavedComment( '' ) )
			->setTimestamp( $timestamp )
			->setUser( $user )
			->setPageId( $page->getId() );
		$this->getServiceContainer()->getRevisionStore()->insertRevisionOn( $rev, $this->getDb() );
	}

	/**
	 * Change the user_editcount field in the DB
	 *
	 * @param UserIdentity $user
	 * @param int|null $count
	 */
	private function setDbEditCount( $user, $count ) {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'user' )
			->set( [ 'user_editcount' => $count ] )
			->where( [ 'user_id' => $user->getId() ] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * @param UserIdentity $user
	 * @param int[] $rows Map of shard => count
	 */
	private function insertEditCountRows( UserIdentity $user, array $rows ): void {
		foreach ( $rows as $shard => $count ) {
			$this->getDb()->newInsertQueryBuilder()
				->insertInto( 'user_editcount' )
				->row( [ 'uec_user' => $user->getId(), 'uec_shard' => $shard, 'uec_count' => $count ] )
				->caller( __METHOD__ )
				->execute();
		}
	}

	public function testGetUserEditCount() {
		// Set user_editcount to 5
		$user = $this->getMutableTestUser()->getUser();
		$update = new UserEditCountUpdate( $user, 5 );
		$update->doUpdate();

		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$this->assertSame( 5, $tracker->getUserEditCount( $user ) );

		// Now fetch from cache
		$this->assertSame( 5, $tracker->getUserEditCount( $user ) );
	}

	public function testGetUserEditCount_anon() {
		// getUserEditCount returns null if the user is unregistered
		$anon = UserIdentityValue::newAnonymous( '1.2.3.4' );
		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$this->assertNull( $tracker->getUserEditCount( $anon ) );
	}

	public function testGetUserEditCount_null() {
		// Edit counts are no longer initialized when they are NULL, see FixNullUserEditCounts
		$user = $this->getMutableTestUser()->getUserIdentity();
		$this->setDbEditCount( $user, null );
		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$this->assertSame( 0, $tracker->getUserEditCount( $user ) );

		// Incrementing does not initialize it either
		( new UserEditCountUpdate( $user, 1 ) )->doUpdate();
		$tracker->clearUserEditCache( $user );
		$this->assertSame( 0, $tracker->getUserEditCount( $user ) );
	}

	public function testGetUserEditCount_readBoth() {
		$this->overrideConfigValue(
			MainConfigNames::UserEditCountMigrationStage,
			SCHEMA_COMPAT_WRITE_OLD | SCHEMA_COMPAT_READ_BOTH
		);
		$user = $this->getMutableTestUser()->getUserIdentity();
		$this->setDbEditCount( $user, 7 );
		$this->insertEditCountRows( $user, [ 0 => 3, 2 => 4 ] );

		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$this->assertSame( 14, $tracker->getUserEditCount( $user ) );
	}

	public function testPreloadUserEditCountCache_readBoth() {
		$this->overrideConfigValue(
			MainConfigNames::UserEditCountMigrationStage,
			SCHEMA_COMPAT_WRITE_OLD | SCHEMA_COMPAT_READ_BOTH
		);
		$user1 = $this->getMutableTestUser()->getUserIdentity();
		$user2 = $this->getMutableTestUser()->getUserIdentity();
		$this->setDbEditCount( $user1, 1 );
		$this->setDbEditCount( $user2, 2 );
		$this->insertEditCountRows( $user1, [ 0 => 3, 1 => 2 ] );

		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$tracker->preloadUserEditCountCache( [ $user1, $user2 ] );

		$this->insertEditCountRows( $user1, [ 3 => 10 ] );
		$this->insertEditCountRows( $user2, [ 0 => 10 ] );
		$this->assertSame( 6, $tracker->getUserEditCount( $user1 ) );
		$this->assertSame( 2, $tracker->getUserEditCount( $user2 ) );
	}

	public static function provideGetEditCountSql() {
		return [
			'old' => [ SCHEMA_COMPAT_OLD, 99, 5 ],
			'read both' => [ SCHEMA_COMPAT_WRITE_OLD | SCHEMA_COMPAT_READ_BOTH, 106, 5 ],
		];
	}

	/**
	 * @dataProvider provideGetEditCountSql
	 */
	public function testGetEditCountSql( int $stage, int $expected, int $expectedNoRows ) {
		$this->overrideConfigValue( MainConfigNames::UserEditCountMigrationStage, $stage );
		$user = $this->getMutableTestUser()->getUserIdentity();
		$this->setDbEditCount( $user, 99 );
		$this->insertEditCountRows( $user, [ 0 => 3, 2 => 4 ] );
		$userNoRows = $this->getMutableTestUser()->getUserIdentity();
		$this->setDbEditCount( $userNoRows, 5 );
		$userIds = [ $user->getId(), $userNoRows->getId() ];

		$db = $this->getDb();
		$sql = $this->getServiceContainer()->getUserEditTracker()->getEditCountSql( $db );
		$res = $db->newSelectQueryBuilder()
			->select( [ 'user_id', 'count' => $sql ] )
			->from( 'user' )
			->where( [ 'user_id' => $userIds ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$counts = [];
		foreach ( $res as $row ) {
			$counts[(int)$row->user_id] = (int)$row->count;
		}
		$this->assertSame( [ $user->getId() => $expected, $userNoRows->getId() => $expectedNoRows ], $counts );

		$this->newSelectQueryBuilder()
			->select( 'user_id' )
			->from( 'user' )
			->where( [ 'user_id' => $userIds, new RawSQLExpression( "$sql > $expectedNoRows" ) ] )
			->caller( __METHOD__ )
			->assertFieldValue( $user->getId() );

		$this->newSelectQueryBuilder()
			->select( "$sql * 2" )
			->from( 'user' )
			->where( [ 'user_id' => $user->getId() ] )
			->caller( __METHOD__ )
			->assertFieldValue( 2 * $expected );
	}

	public function testGetEditTimestamp() {
		$user = $this->getMutableTestUser()->getUser();
		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$this->assertFalse( $tracker->getFirstEditTimestamp( $user ) );
		$this->assertFalse( $tracker->getLatestEditTimestamp( $user ) );

		$ts1 = '20010101000000';
		$ts2 = '20020101000000';
		$ts3 = '20030101000000';
		$this->editTrackerDoEdit( $user, $ts3 );
		$this->editTrackerDoEdit( $user, $ts2 );
		$this->editTrackerDoEdit( $user, $ts1 );

		// Normally, this would happen naturally on submitting the edit request
		$tracker->clearUserEditCache( $user );
		$tracker->incrementUserEditCount( $user );
		$tracker->incrementUserEditCount( $user );
		$tracker->incrementUserEditCount( $user );
		$this->runDeferredUpdates();

		$this->assertSame( $ts1, $tracker->getFirstEditTimestamp( $user ) );
		$this->assertSame( $ts3, $tracker->getLatestEditTimestamp( $user ) );
	}

	public function testGetEditTimestamp_anon() {
		$this->disableAutoCreateTempUser();
		$user = $this->getServiceContainer()->getUserFactory()
			->newFromName( '127.0.0.1', UserRigorOptions::RIGOR_NONE );
		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$this->editTrackerDoEdit( $user, '20200101000000' );
		$this->assertFalse( $tracker->getFirstEditTimestamp( $user ) );
		$this->assertFalse( $tracker->getLatestEditTimestamp( $user ) );
	}

	public function testClearUserEditCache() {
		$user = $this->getMutableTestUser()->getUser();
		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$this->assertSame( 0, $tracker->getUserEditCount( $user ) );
		$this->setDbEditCount( $user, 1 );
		$this->assertSame( 0, $tracker->getUserEditCount( $user ) );
		$tracker->clearUserEditCache( $user );
		$this->assertSame( 1, $tracker->getUserEditCount( $user ) );
	}

	public function testIncrementUserEditCount() {
		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$user = $this->getMutableTestUser()->getUser();

		$editCountStart = $tracker->getUserEditCount( $user );

		$this->getDb()->startAtomic( __METHOD__ ); // let deferred updates queue up

		$tracker->incrementUserEditCount( $user );
		$this->assertSame(
			1,
			DeferredUpdates::pendingUpdatesCount(),
			'Update queued for registered user'
		);

		$tracker->incrementUserEditCount( UserIdentityValue::newAnonymous( '1.1.1.1' ) );
		$this->assertSame(
			1,
			DeferredUpdates::pendingUpdatesCount(),
			'No update queued for anonymous user'
		);

		$this->getDb()->endAtomic( __METHOD__ ); // run deferred updates
		$this->runDeferredUpdates();

		$this->assertSame(
			0,
			DeferredUpdates::pendingUpdatesCount(),
			'deferred updates ran'
		);

		$editCountEnd = $tracker->getUserEditCount( $user );
		$this->assertSame(
			1,
			$editCountEnd - $editCountStart,
			'Edit count was incremented'
		);
	}

	public function testManualCache() {
		// Make sure manually setting the cached value overrides the database, in case
		// User::loadFromRow() is called with a row containing user_editcount that is
		// different from the actual database value, the row takes precedence
		$user = new UserIdentityValue( 123, __METHOD__ );
		$this->setDbEditCount( $user, 5 );

		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$tracker->setCachedUserEditCount( $user, 10 );
		$this->assertSame( 10, $tracker->getUserEditCount( $user ) );
	}

	public function testCachesFromDifferentWikisAreDisjoint() {
		$userLocal = new UserIdentityValue( 123, __METHOD__ );
		$userRemote = new UserIdentityValue( 123, __METHOD__, 'otherwiki' );

		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$tracker->setCachedUserEditCount( $userLocal, 10 );
		$tracker->setCachedUserEditCount( $userRemote, 20 );

		$this->assertSame( 10, $tracker->getUserEditCount( $userLocal ) );
		$this->assertSame( 20, $tracker->getUserEditCount( $userRemote ) );
	}

	public function testUsesActorStoreForProperWiki() {
		$actorStore = $this->createMock( ActorStore::class );
		$actorStore->method( 'findActorId' )
			->willReturn( 1 );
		$actorStoreFactory = $this->createMock( ActorStoreFactory::class );
		$actorStoreFactory->method( 'getActorStore' )
			->willReturnCallback( function ( $wiki ) use ( $actorStore ) {
				$this->assertSame( 'otherwiki', $wiki );
				return $actorStore;
			} );
		$this->setService( 'ActorStoreFactory', $actorStoreFactory );

		$db = $this->getDb();
		$dbProvider = $this->createMock( IConnectionProvider::class );
		$dbProvider->method( 'getReplicaDatabase' )
			->willReturnCallback( function ( $dbName ) use ( $db ) {
				$this->assertSame( 'otherwiki', $dbName );
				return $db;
			} );
		$this->setService( 'ConnectionProvider', $dbProvider );

		$user = new UserIdentityValue( 123, __METHOD__, 'otherwiki' );
		$tracker = $this->getServiceContainer()->getUserEditTracker();
		$tracker->getFirstEditTimestamp( $user );
	}

	public function testReadsFromCacheAfterPreloadForMultipleUsers(): void {
		$user1 = $this->getMutableTestUser()->getUser();
		$user2 = $this->getMutableTestUser()->getUser();

		$this->assertTrue(
			$user1->getId() !== $user2->getId(),
			'getTestUser should provide a different user on each call'
		);

		$tracker = $this->getServiceContainer()->getUserEditTracker();

		$tracker->clearUserEditCache( $user1 );
		$tracker->clearUserEditCache( $user2 );

		// Update the user table with known values, then make the service read
		// them into the cache.
		$this->setDbEditCount( $user1, 1 );
		$this->setDbEditCount( $user2, 2 );

		$tracker->preloadUserEditCountCache( [
			$user1,
			$user2
		] );

		$this->assertSame( 1, $tracker->getUserEditCount( $user1 ) );
		$this->assertSame( 2, $tracker->getUserEditCount( $user2 ) );

		// Change the values in the DB and assert than the service still returns
		// the previously-cached values, which means it does not perform
		// additional queries.
		$this->setDbEditCount( $user1, 3 );
		$this->setDbEditCount( $user2, 4 );

		$this->assertSame( 1, $tracker->getUserEditCount( $user1 ) );
		$this->assertSame( 2, $tracker->getUserEditCount( $user2 ) );
	}

	public function testGetEditTimestamp_caching() {
		$user = $this->getMutableTestUser()->getUser();
		$tracker = $this->getServiceContainer()->getUserEditTracker();

		$mockTime = time();
		$wrappedTracker = TestingAccessWrapper::newFromObject( $tracker );
		// Mock time is passed as reference, so it's only seemingly unused later in this test
		$wrappedTracker->wanCache->setMockTime( $mockTime );

		$this->assertFalse( $tracker->getFirstEditTimestamp( $user ) );

		$ts = '20010101000000';
		$this->editTrackerDoEdit( $user, $ts );

		// Normally, this would happen naturally on submitting the edit request
		$tracker->clearUserEditCache( $user );
		$tracker->incrementUserEditCount( $user );
		$this->runDeferredUpdates();

		$mockTime += 1000;
		$this->assertSame( $ts, $tracker->getFirstEditTimestamp( $user ) );

		// Simulate DeletePage::archiveRevisions in two steps to test READ_LATEST in-between
		// 1. Delete the revision
		$this->getDb()->newDeleteQueryBuilder()
			->delete( 'revision' )
			->where( '1=1' )
			->caller( __METHOD__ )
			->execute();
		$this->assertFalse( $tracker->getFirstEditTimestamp( $user, IDBAccessObject::READ_LATEST ) );
		$this->assertSame( $ts, $tracker->getFirstEditTimestamp( $user ) );
		// 2. Purge the cache
		$tracker->invalidateCachedFirstEditTimestamps( [ $user ] );
		$mockTime += 1000;
		$this->assertFalse( $tracker->getFirstEditTimestamp( $user ) );
	}
}
