<?php

namespace MediaWiki\Tests\Specials;

use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\UserBlockedError;
use MediaWiki\Page\WikiPage;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Integration\Block\DeferredBlockTestTrait;
use MediaWiki\User\User;
use SpecialPageTestBase;

/**
 * @group Blocking
 * @group Database
 * @covers \MediaWiki\Specials\SpecialRevisionDelete
 */
class SpecialRevisionDeleteTest extends SpecialPageTestBase {
	use DeferredBlockTestTrait;

	private User $target;
	private User $sysop;
	private WikiPage $page;

	protected function setUp(): void {
		parent::setUp();
		$this->enableDeferredBlocks();
		$this->setGroupPermissions( 'user', 'deleterevision', true );
		$this->target = $this->getTestUser()->getUser();
		$this->sysop = $this->getTestSysop()->getUser();
		$this->page = $this->getExistingTestPage( 'SpecialRevisionDeleteTest page' );
		RequestContext::getMain()->setUser( $this->target );
	}

	protected function newSpecialPage() {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'Revisiondelete' );
	}

	private function executeRevisionDelete( bool $wasPosted ): void {
		$request = new FauxRequest( [
			'type' => 'revision',
			'target' => $this->page->getTitle()->getPrefixedText(),
			'ids' => (string)$this->page->getLatest(),
			'wpSubmit' => '1',
		], $wasPosted );
		$this->executeSpecialPage( '', $request, null, $this->target );
	}

	public function testSitewideBlockMaterializesOnSubmit(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		try {
			$this->executeRevisionDelete( true );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
		}
		$this->assertFalse( $this->isDeferred( $block ) );
	}

	public function testSitewideBlockNotMaterializedOnGet(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		$this->executeRevisionDelete( false );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testActiveSitewideBlockIsEnforcedOnGet(): void {
		$this->placeTestBlock( $this->target, $this->sysop );

		$this->expectException( UserBlockedError::class );
		$this->executeRevisionDelete( false );
	}

	public function testPartialBlockOnTargetPageMaterializesOnSubmit(): void {
		$block = $this->placeTestDeferredBlock(
			$this->target,
			$this->sysop,
			[ 'isPartial' => true ],
			[ new PageRestriction( 0, $this->page->getId() ) ]
		);

		try {
			$this->executeRevisionDelete( true );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
		}
		$this->assertFalse( $this->isDeferred( $block ) );
	}

	public function testPartialBlockOnOtherPageNotMaterialized(): void {
		$block = $this->placeTestDeferredBlock(
			$this->target,
			$this->sysop,
			[ 'isPartial' => true ],
			[ new PageRestriction( 0, $this->getExistingTestPage( 'Other page' )->getId() ) ]
		);

		$this->executeRevisionDelete( true );
		$this->assertTrue( $this->isDeferred( $block ) );
	}
}
