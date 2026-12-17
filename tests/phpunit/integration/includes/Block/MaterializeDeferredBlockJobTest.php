<?php

namespace MediaWiki\Tests\Integration\Block;

use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Block\MaterializeDeferredBlockJob;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;

/**
 * @group Blocking
 * @group Database
 * @covers \MediaWiki\Block\MaterializeDeferredBlockJob
 */
class MaterializeDeferredBlockJobTest extends MediaWikiIntegrationTestCase {
	use DeferredBlockTestTrait;

	private User $target;
	private User $sysop;

	protected function setUp(): void {
		parent::setUp();
		$this->enableDeferredBlocks();
		$this->target = $this->getTestUser()->getUser();
		$this->sysop = $this->getTestSysop()->getUser();
	}

	private function runJob( array $params ): void {
		$job = $this->getServiceContainer()->getJobFactory()
			->newJob( 'materializeDeferredBlock', $params );
		$this->assertTrue( $job->run() );
	}

	private function countBlockLogRows(): int {
		return $this->newSelectQueryBuilder()
			->from( 'logging' )
			->where( [ 'log_type' => 'block', 'log_action' => 'block' ] )
			->caller( __METHOD__ )
			->fetchRowCount();
	}

	private function getParams( DatabaseBlock $block ): array {
		return MaterializeDeferredBlockJob::newSpec( $block )->getParams();
	}

	public function testMaterializesDeferredBlock(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		$this->getServiceContainer()->getJobQueueGroup()
			->push( MaterializeDeferredBlockJob::newSpec( $block ) );
		$this->runJobs( [ 'numJobs' => 1 ], [ 'type' => 'materializeDeferredBlock' ] );

		$this->assertFalse( $this->isDeferred( $block ) );
		$this->assertSame( 1, $this->countBlockLogRows() );
	}

	public function testIgnoresOrdinaryBlock(): void {
		$block = $this->placeTestBlock( $this->target, $this->sysop );
		$logRowsBefore = $this->countBlockLogRows();

		$this->runJob( [ 'blockId' => $block->getId(), 'targetUserId' => $this->target->getId() ] );

		$this->assertSame( $logRowsBefore, $this->countBlockLogRows() );
	}

	public function testIgnoresRemovedBlock(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );
		$params = $this->getParams( $block );
		$this->getServiceContainer()->getDatabaseBlockStore()->deleteBlock( $block );

		$this->runJob( $params );

		$this->assertSame( 0, $this->countBlockLogRows() );
	}

	public function testIgnoresBlockOfOtherUser(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );
		$params = [ 'targetUserId' => $this->sysop->getId() ] + $this->getParams( $block );

		$this->runJob( $params );

		$this->assertTrue( $this->isDeferred( $block ) );
		$this->assertSame( 0, $this->countBlockLogRows() );
	}
}
