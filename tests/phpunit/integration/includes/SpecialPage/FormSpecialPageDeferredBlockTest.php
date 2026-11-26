<?php

namespace MediaWiki\Tests\Integration\SpecialPage;

use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\UserBlockedError;
use MediaWiki\MainConfigNames;
use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\FormSpecialPage;
use MediaWiki\Tests\Integration\Block\DeferredBlockTestTrait;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Wikimedia\TestingAccessWrapper;

/**
 * @group Blocking
 * @group Database
 * @covers \MediaWiki\SpecialPage\FormSpecialPage
 * @covers \MediaWiki\Block\DeferredBlockMaterializer
 */
class FormSpecialPageDeferredBlockTest extends MediaWikiIntegrationTestCase {
	use DeferredBlockTestTrait;

	private User $target;
	private User $sysop;

	protected function setUp(): void {
		parent::setUp();
		$this->enableDeferredBlocks();
		$this->target = $this->getTestUser()->getUser();
		$this->sysop = $this->getTestSysop()->getUser();
		RequestContext::getMain()->setUser( $this->target );
	}

	private function checkExecutePermissions(
		bool $wasPosted,
		bool $requiresUnblock = true,
		bool $requiresPost = true
	): void {
		$context = RequestContext::getMain();
		$context->setRequest( new FauxRequest( [], $wasPosted ) );

		$page = new class( $requiresUnblock, $requiresPost ) extends FormSpecialPage {
			public function __construct(
				private readonly bool $unblock,
				private readonly bool $post
			) {
				parent::__construct( 'FormSpecialPageDeferredBlockTest' );
			}

			/** @inheritDoc */
			public function requiresPost() {
				return $this->post;
			}

			/** @inheritDoc */
			protected function getFormFields() {
				return [];
			}

			/** @inheritDoc */
			public function onSubmit( array $data ) {
				return true;
			}

			/** @inheritDoc */
			public function requiresUnblock() {
				return $this->unblock;
			}

			/** @inheritDoc */
			public function requiresWrite() {
				return false;
			}
		};
		$page->setContext( $context );

		TestingAccessWrapper::newFromObject( $page )->checkExecutePermissions( $this->target );
	}

	public function testSitewideBlockMaterializesOnPost(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		try {
			$this->checkExecutePermissions( true );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
			$this->assertFalse( $this->isDeferred( $block ) );
		}
	}

	public function testSitewideBlockNotMaterializedOnGet(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		$this->checkExecutePermissions( false );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testNotMaterializedWhenUnblockNotRequired(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		$this->checkExecutePermissions( true, false );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testNotMaterializedWhenPostNotRequired(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		$this->checkExecutePermissions( true, true, false );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testSitewideBlockEnforcedWhenReadOnly(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );
		$this->overrideConfigValue( MainConfigNames::ReadOnly, 'Testing' );

		try {
			$this->checkExecutePermissions( true );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
			$this->assertTrue( $this->isDeferred( $block ) );
		}
	}

	public function testSitewideBlockEnforcedWithOrdinaryBlockWhenReadOnly(): void {
		$this->placeTestBlock(
			$this->target,
			$this->sysop,
			[ 'isPartial' => true ],
			[
				new PageRestriction( 0, $this->getExistingTestPage( 'Blocked page' )->getId() )
			]
		);
		$deferredBlock = $this->placeTestDeferredBlock( $this->target, $this->sysop );
		$this->overrideConfigValue( MainConfigNames::ReadOnly, 'Testing' );

		try {
			$this->checkExecutePermissions( true );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
			$this->assertTrue( $this->isDeferred( $deferredBlock ) );
		}
	}

	public static function provideRequests(): array {
		return [
			'Blocks not materialized' => [ false ],
			'Blocks materialized' => [ true ],
		];
	}

	/** @dataProvider provideRequests */
	public function testActiveSitewideBlockIsEnforced( bool $wasPosted ): void {
		$this->placeTestBlock( $this->target, $this->sysop );

		$this->expectException( UserBlockedError::class );
		$this->checkExecutePermissions( $wasPosted );
	}
}
