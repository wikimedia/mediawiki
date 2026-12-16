<?php

namespace MediaWiki\Tests\Specials;

use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\UserBlockedError;
use MediaWiki\MainConfigNames;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Integration\Block\DeferredBlockTestTrait;
use MediaWiki\User\User;
use SpecialPageTestBase;

/**
 * @group Blocking
 * @group Database
 * @covers \MediaWiki\Specials\SpecialUpload
 */
class SpecialUploadDeferredBlockTest extends SpecialPageTestBase {
	use DeferredBlockTestTrait;

	private User $target;
	private User $sysop;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( MainConfigNames::EnableUploads, true );
		$this->clearHook( 'UploadForm:initial' );
		$this->enableDeferredBlocks();
		$this->target = $this->getTestUser()->getUser();
		$this->sysop = $this->getTestSysop()->getUser();
		RequestContext::getMain()->setUser( $this->target );
	}

	protected function newSpecialPage() {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'Upload' );
	}

	private function executeUpload( bool $wasPosted ): void {
		$request = new FauxRequest( [ 'wpUpload' => '1' ], $wasPosted );
		$this->executeSpecialPage( '', $request, null, $this->target );
	}

	public function testSitewideBlockMaterializesOnSubmit(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		try {
			$this->executeUpload( true );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
		}
		$this->assertFalse( $this->isDeferred( $block ) );
	}

	public function testSitewideBlockNotMaterializedOnGet(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		$this->executeUpload( false );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testPartialBlockNotMaterializedOnSubmit(): void {
		$page = $this->getExistingTestPage( 'SpecialUploadDeferredBlockTest page' );
		$block = $this->placeTestDeferredBlock(
			$this->target,
			$this->sysop,
			[ 'isPartial' => true ],
			[ new PageRestriction( 0, $page->getId() ) ]
		);

		$this->executeUpload( true );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testActiveSitewideBlockIsEnforcedOnGet(): void {
		$this->placeTestBlock( $this->target, $this->sysop );

		$this->expectException( UserBlockedError::class );
		$this->executeUpload( false );
	}
}
