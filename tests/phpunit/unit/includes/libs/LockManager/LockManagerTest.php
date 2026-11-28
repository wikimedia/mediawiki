<?php

namespace Wikimedia\Tests\LockManager;

use MediaWikiUnitTestCase;
use Wikimedia\LockManager\NullLockManager;

/**
 * @covers \Wikimedia\LockManager\LockManager
 */
class LockManagerTest extends MediaWikiUnitTestCase {

	public function testUnlockKeyReleasesAHeldLock() {
		$lockManager = new NullLockManager( [] );
		$this->assertTrue( $lockManager->lockKey( 'test-key' ) );
		$this->assertTrue( $lockManager->unlockKey( 'test-key' ) );
	}

	public function testUnlockKeyReturnsFalseWhenTheLockIsNotHeld() {
		// T444382: the lock may be held by another process, or not at all
		$lockManager = new NullLockManager( [] );
		$this->assertFalse( $lockManager->unlockKey( 'test-key' ) );
	}

	public function testUnlockKeyReturnsFalseAfterTheLockWasReleased() {
		$lockManager = new NullLockManager( [] );
		$lockManager->lockKey( 'test-key' );
		$lockManager->unlockKey( 'test-key' );
		$this->assertFalse( $lockManager->unlockKey( 'test-key' ) );
	}
}
