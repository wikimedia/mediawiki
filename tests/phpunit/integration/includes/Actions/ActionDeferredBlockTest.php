<?php

namespace MediaWiki\Tests\Integration\Actions;

use MediaWiki\Actions\Action;
use MediaWiki\Actions\DeleteAction;
use MediaWiki\Actions\FormlessAction;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\UserBlockedError;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\Article;
use MediaWiki\Page\WikiPage;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Integration\Block\DeferredBlockTestTrait;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Wikimedia\TestingAccessWrapper;

/**
 * @group Blocking
 * @group Database
 * @covers \MediaWiki\Actions\Action
 * @covers \MediaWiki\Actions\DeleteAction
 * @covers \MediaWiki\Block\DeferredBlockMaterializer
 */
class ActionDeferredBlockTest extends MediaWikiIntegrationTestCase {
	use DeferredBlockTestTrait;

	private User $target;
	private User $sysop;
	private WikiPage $page;

	protected function setUp(): void {
		parent::setUp();
		$this->enableDeferredBlocks();
		$this->target = $this->getTestUser()->getUser();
		$this->sysop = $this->getTestSysop()->getUser();
		$this->page = $this->getExistingTestPage( 'Action page' );
		RequestContext::getMain()->setUser( $this->target );
	}

	private function placePartialBlock( WikiPage $page, bool $deferred ): DatabaseBlock {
		$options = [ 'isPartial' => true ];
		$restrictions = [ new PageRestriction( 0, $page->getId() ) ];
		return $deferred
			? $this->placeTestDeferredBlock( $this->target, $this->sysop, $options, $restrictions )
			: $this->placeTestBlock( $this->target, $this->sysop, $options, $restrictions );
	}

	private function newContext( bool $wasPosted ): RequestContext {
		$context = RequestContext::getMain();
		$context->setRequest( new FauxRequest( [], $wasPosted ) );
		$context->setTitle( $this->page->getTitle() );
		return $context;
	}

	private function checkCanExecute( Action $action ): void {
		TestingAccessWrapper::newFromObject( $action )->checkCanExecute( $this->target );
	}

	private function checkTestAction( bool $wasPosted, bool $requiresUnblock = true ): void {
		$context = $this->newContext( $wasPosted );
		$action = new class(
			Article::newFromWikiPage( $this->page, $context ),
			$context,
			$requiresUnblock
		) extends FormlessAction {
			public function __construct( Article $article, RequestContext $context, private readonly bool $unblock ) {
				parent::__construct( $article, $context );
			}

			/** @inheritDoc */
			public function getName() {
				return 'actiondeferredblocktest';
			}

			/** @inheritDoc */
			public function onView() {
				return '';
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
		$this->checkCanExecute( $action );
	}

	public function testSitewideBlockMaterializesOnPost(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		try {
			$this->checkTestAction( true );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
			$this->assertFalse( $this->isDeferred( $block ) );
		}
	}

	public function testSitewideBlockNotMaterializedOnGet(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		$this->checkTestAction( false );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testNotMaterializedWhenUnblockNotRequired(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );

		$this->checkTestAction( true, false );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testPartialBlockForPageMaterializesOnPost(): void {
		$block = $this->placePartialBlock( $this->page, true );

		try {
			$this->checkTestAction( true );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
			$this->assertFalse( $this->isDeferred( $block ) );
		}
	}

	public function testPartialBlockForOtherPageNotMaterialized(): void {
		$block = $this->placePartialBlock( $this->getExistingTestPage( 'Other page' ), true );

		$this->checkTestAction( true );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testSitewideBlockEnforcedWhenReadOnly(): void {
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );
		$this->overrideConfigValue( MainConfigNames::ReadOnly, 'Testing' );

		try {
			$this->checkTestAction( true );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
			$this->assertTrue( $this->isDeferred( $block ) );
		}
	}

	public static function provideRequests(): array {
		return [
			'Blocks not materialized on GET' => [ false ],
			'Blocks materialized on POST' => [ true ],
		];
	}

	/** @dataProvider provideRequests */
	public function testActiveSitewideBlockIsEnforced( bool $wasPosted ): void {
		$this->placeTestBlock( $this->target, $this->sysop );

		$this->expectException( UserBlockedError::class );
		$this->checkTestAction( $wasPosted );
	}

	public function testDeleteActionMaterializesBlockOnPost(): void {
		$this->setGroupPermissions( 'user', 'delete', true );
		$block = $this->placeTestDeferredBlock( $this->target, $this->sysop );
		$context = $this->newContext( true );
		$action = new DeleteAction( Article::newFromWikiPage( $this->page, $context ), $context );

		try {
			$this->checkCanExecute( $action );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
			$this->assertFalse( $this->isDeferred( $block ) );
		}
	}
}
