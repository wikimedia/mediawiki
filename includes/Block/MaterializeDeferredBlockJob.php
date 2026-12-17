<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Block;

use InvalidArgumentException;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobSpecification;

/**
 * Materialize a deferred block on the wiki that runs the job.
 *
 * Use this job when the target attempts an action on a different wiki than the
 * wiki of the block, for example in a check of blocks on all wikis of a global
 * account. On the wiki of the block, use DeferredBlockMaterializer directly.
 *
 * Parameters:
 *   - blockId: ID of the deferred block
 *   - targetUserId: ID of the target user, on the wiki of the block
 *
 * @since 1.48
 * @ingroup JobQueue
 */
class MaterializeDeferredBlockJob extends Job {

	public function __construct(
		array $params,
		private readonly DatabaseBlockStore $blockStore,
		private readonly DeferredBlockMaterializer $materializer,
	) {
		parent::__construct( 'materializeDeferredBlock', $params );
		$this->removeDuplicates = true;
	}

	/**
	 * Make a job specification. Push it to the job queue of the wiki of the block.
	 *
	 * @param DatabaseBlock $block A deferred block that targets a registered user
	 * @return JobSpecification
	 */
	public static function newSpec( DatabaseBlock $block ): JobSpecification {
		$wikiId = $block->getWikiId();
		$target = $block->getTargetUserIdentity();
		if ( !$target || !$target->isRegistered() ) {
			throw new InvalidArgumentException( 'The block must target a registered user' );
		}
		return new JobSpecification(
			'materializeDeferredBlock',
			[
				'blockId' => $block->getId( $wikiId ),
				'targetUserId' => $target->getId( $wikiId ),
			],
			[ 'removeDuplicates' => true ]
		);
	}

	/** @inheritDoc */
	public function run() {
		$block = $this->blockStore->newFromID( $this->params['blockId'], true, false, true );
		// The block was possibly removed, changed or materialized after the job was queued
		if (
			!$block
			|| !$block->isDeferred()
			|| $block->getTargetUserIdentity()?->getId() !== $this->params['targetUserId']
		) {
			return true;
		}
		$this->materializer->materialize( $block );
		return true;
	}
}
