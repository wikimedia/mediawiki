<?php
/**
 * User edit count incrementing.
 *
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Deferred;

use MediaWiki\HookContainer\HookRunner;
use MediaWiki\MediaWikiServices;
use MediaWiki\User\UserIdentity;
use RuntimeException;
use Wikimedia\Assert\Assert;
use Wikimedia\Rdbms\RawSQLValue;

/**
 * Handles increment the edit count for a given set of users
 */
class UserEditCountUpdate implements DeferrableUpdate, MergeableUpdate {
	/**
	 * We need to keep a single copy of the relevant UserIdentity to be able to pass to UserEditTracker
	 *
	 * @var UserEditCountInfo[] Map of (user ID => UserEditCountInfo)
	 */
	private $infoByUser;

	/**
	 * @param UserIdentity $user
	 * @param int $increment
	 */
	public function __construct( UserIdentity $user, $increment ) {
		if ( !$user->isRegistered() ) {
			throw new RuntimeException( "Got anonymous user" );
		}
		$this->infoByUser = [
			$user->getId() => new UserEditCountInfo( $user, $increment ),
		];
	}

	public function merge( MergeableUpdate $update ) {
		/** @var UserEditCountUpdate $update */
		Assert::parameterType( __CLASS__, $update, '$update' );
		'@phan-var UserEditCountUpdate $update';

		foreach ( $update->infoByUser as $userId => $info ) {
			if ( !isset( $this->infoByUser[$userId] ) ) {
				$this->infoByUser[$userId] = $info;
			} else {
				$this->infoByUser[$userId]->merge( $info );
			}
		}
	}

	/**
	 * Commits the provided user edit count increments to the database
	 */
	public function doUpdate() {
		$mwServices = MediaWikiServices::getInstance();
		$dbw = $mwServices->getConnectionProvider()->getPrimaryDatabase();
		$editTracker = $mwServices->getUserEditTracker();
		$fname = __METHOD__;

		( new AutoCommitUpdate( $dbw, __METHOD__, function () use ( $dbw, $fname, $editTracker ) {
			foreach ( $this->infoByUser as $userId => $info ) {
				$user = $info->getUser();
				// This will generally loop only over one user (the current user)
				// for which edit count is already preloaded by User::load
				// and UserEditTracker::setCachedUserEditCount.
				$oldCountCached = $editTracker->getUserEditCount( $user );

				$dbw->newUpdateQueryBuilder()
					->update( 'user' )
					->set( [
						'user_editcount' => new RawSQLValue(
							'user_editcount+' . (int)$info->getIncrement()
						)
					] )
					->where( [ 'user_id' => $userId ] )
					->caller( $fname )->execute();

				// Clear the edit count in the UserEditTracker cache.
				$editTracker->clearUserEditCache( $user );

				// Optimization: Avoid recomputing first-edit timestamp after every edit
				// Only purge if this is (one of) the user's first edits
				if ( $oldCountCached === 0 ) {
					$editTracker->invalidateCachedFirstEditTimestamps( [ $user ] );
				}
			}
		} ) )->doUpdate();

		$hookRunner = new HookRunner( $mwServices->getHookContainer() );
		$hookRunner->onUserEditCountUpdate( array_values( $this->infoByUser ) );
	}
}

/** @deprecated class alias since 1.42 */
class_alias( UserEditCountUpdate::class, 'UserEditCountUpdate' );
