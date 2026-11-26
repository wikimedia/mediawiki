<?php

namespace MediaWiki\Tests\Integration\Block;

use MediaWiki\Block\BlockUser;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\MainConfigNames;
use MediaWiki\Permissions\Authority;
use MediaWiki\User\UserIdentity;

/**
 * Helpers for tests of deferred blocks.
 *
 * @extends \MediaWikiIntegrationTestCase
 */
trait DeferredBlockTestTrait {

	/**
	 * Enable deferred blocks, and let sysops place them.
	 */
	private function enableDeferredBlocks(): void {
		$this->overrideConfigValue( MainConfigNames::EnableMultiBlocks, true );
		$this->setGroupPermissions( 'sysop', 'deferredblock', true );
	}

	private function placeTestBlock(
		UserIdentity|string $target,
		Authority $performer,
		array $options = [],
		array $restrictions = [],
		string $expiry = 'infinity',
		string|bool $conflictMode = BlockUser::CONFLICT_NEW
	): DatabaseBlock {
		$status = $this->getServiceContainer()->getBlockUserFactory()->newBlockUser(
			$target,
			$performer,
			$expiry,
			'test block',
			$options,
			$restrictions
		)->placeBlock( $conflictMode );
		$this->assertStatusGood( $status );
		return $status->getValue();
	}

	private function placeTestDeferredBlock(
		UserIdentity|string $target,
		Authority $performer,
		array $options = [],
		array $restrictions = [],
		string $expiry = 'infinity',
		string|bool $conflictMode = BlockUser::CONFLICT_NEW
	): DatabaseBlock {
		return $this->placeTestBlock(
			$target,
			$performer,
			[ 'isDeferred' => true ] + $options,
			$restrictions,
			$expiry,
			$conflictMode
		);
	}

	/**
	 * Load the block again from the primary DB, and check if it is still deferred.
	 */
	private function isDeferred( DatabaseBlock $block ): bool {
		return $this->getServiceContainer()->getDatabaseBlockStore()
			->newFromID( $block->getId(), true, false, true )
			->isDeferred();
	}
}
