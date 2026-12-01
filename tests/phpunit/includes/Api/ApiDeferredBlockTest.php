<?php

namespace MediaWiki\Tests\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\Context\RequestContext;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\WikiPage;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Integration\Block\DeferredBlockTestTrait;
use MediaWiki\User\User;
use Wikimedia\TestingAccessWrapper;

/**
 * @group API
 * @group Blocking
 * @group Database
 * @group medium
 * @covers \MediaWiki\Api\ApiBase::getUserBlock
 * @covers \MediaWiki\Api\ApiBase::dieIfBlocked
 * @covers \MediaWiki\Api\ApiPurge
 * @covers \MediaWiki\Api\ApiRevisionDelete
 * @covers \MediaWiki\Api\ApiTag
 * @covers \MediaWiki\Api\ApiUndelete
 * @covers \MediaWiki\Api\ApiUserrights
 */
class ApiDeferredBlockTest extends ApiTestCase {
	use DeferredBlockTestTrait;

	private User $target;
	private User $sysop;
	private WikiPage $page;

	protected function setUp(): void {
		parent::setUp();
		$this->enableDeferredBlocks();
		$this->target = $this->getTestUser()->getUser();
		$this->sysop = $this->getTestSysop()->getUser();
		$this->page = $this->getExistingTestPage( 'ApiDeferredBlockTest page' );
		RequestContext::getMain()->setUser( $this->target );
	}

	private function placeDeferredBlock( array $options = [], array $restrictions = [] ): DatabaseBlock {
		return $this->placeTestDeferredBlock( $this->target, $this->sysop, $options, $restrictions );
	}

	private function placeDeferredPartialBlock( WikiPage $page ): DatabaseBlock {
		return $this->placeDeferredBlock(
			[ 'isPartial' => true ],
			[ new PageRestriction( 0, $page->getId() ) ]
		);
	}

	private function assertBlockedError( array $params ): void {
		try {
			$this->doApiRequestWithToken( $params, null, $this->target );
			$this->fail( 'Expected ApiUsageException' );
		} catch ( ApiUsageException $e ) {
			$this->assertApiErrorCode( 'blocked', $e );
		}
	}

	public function testPurgeMaterializesSitewideBlock(): void {
		$block = $this->placeDeferredBlock();

		$this->assertBlockedError( [
			'action' => 'purge',
			'titles' => $this->page->getTitle()->getPrefixedText(),
		] );
		$this->assertFalse( $this->isDeferred( $block ) );
	}

	public function testPurgeDoesNotMaterializePartialBlock(): void {
		$block = $this->placeDeferredPartialBlock( $this->getExistingTestPage( 'Other page' ) );

		$this->doApiRequestWithToken( [
			'action' => 'purge',
			'titles' => $this->page->getTitle()->getPrefixedText(),
		], null, $this->target );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testRevisionDeleteMaterializesPartialBlockForPage(): void {
		$this->setGroupPermissions( 'user', 'deleterevision', true );
		$block = $this->placeDeferredPartialBlock( $this->page );

		$this->assertBlockedError( [
			'action' => 'revisiondelete',
			'type' => 'revision',
			'target' => $this->page->getTitle()->getPrefixedText(),
			'ids' => $this->page->getLatest(),
			'hide' => 'comment',
		] );
		$this->assertFalse( $this->isDeferred( $block ) );
	}

	public function testTagMaterializesPartialBlockForPage(): void {
		$this->setGroupPermissions( 'user', 'changetags', true );
		$this->getServiceContainer()->getChangeTagsStore()->defineTag( 'api-deferred-block-test' );
		$block = $this->placeDeferredPartialBlock( $this->page );

		[ $result ] = $this->doApiRequestWithToken( [
			'action' => 'tag',
			'revid' => $this->page->getLatest(),
			'add' => 'api-deferred-block-test',
		], null, $this->target );

		$this->assertSame( 'blocked', $result['tag'][0]['code'] );
		$this->assertFalse( $this->isDeferred( $block ) );
	}

	public function testUndeleteMaterializesSitewideBlock(): void {
		$block = $this->placeDeferredBlock();

		$this->assertBlockedError( [
			'action' => 'undelete',
			'title' => $this->page->getTitle()->getPrefixedText(),
		] );
		$this->assertFalse( $this->isDeferred( $block ) );
	}

	public function testUserrightsMaterializesSitewideBlock(): void {
		$this->overrideConfigValue( MainConfigNames::AddGroups, [ 'user' => [ 'sysop' ] ] );
		$block = $this->placeDeferredBlock();

		$this->assertBlockedError( [
			'action' => 'userrights',
			'user' => $this->getMutableTestUser()->getUser()->getName(),
			'add' => 'sysop',
		] );
		$this->assertFalse( $this->isDeferred( $block ) );
	}

	public function testUserrightsDoesNotMaterializeWithUserrightsRight(): void {
		$this->setGroupPermissions( 'user', 'userrights', true );
		$block = $this->placeDeferredBlock();

		$this->doApiRequestWithToken( [
			'action' => 'userrights',
			'user' => $this->getMutableTestUser()->getUser()->getName(),
			'add' => 'sysop',
		], null, $this->target );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	private function newTestModule( bool $writeMode, bool $mustBePosted ): ApiBase {
		$context = RequestContext::getMain();
		$context->setRequest( new FauxRequest( [], true ) );
		return new class(
			new ApiMain( $context ),
			'apideferredblocktest',
			$writeMode,
			$mustBePosted
		) extends ApiBase {
			public function __construct(
				ApiMain $main,
				string $name,
				private readonly bool $write,
				private readonly bool $posted
			) {
				parent::__construct( $main, $name );
			}

			/** @inheritDoc */
			public function execute() {
			}

			/** @inheritDoc */
			public function isWriteMode() {
				return $this->write;
			}

			/** @inheritDoc */
			public function mustBePosted() {
				return $this->posted;
			}
		};
	}

	public static function provideModuleModes(): array {
		return [
			'Write module that requires POST' => [ true, true, false ],
			'Read module' => [ false, true, true ],
			'Write module that accepts GET' => [ true, false, true ],
		];
	}

	/** @dataProvider provideModuleModes */
	public function testGetUserBlockSitewide( bool $writeMode, bool $mustBePosted, bool $staysDeferred ): void {
		$block = $this->placeDeferredBlock();
		$module = $this->newTestModule( $writeMode, $mustBePosted );

		$result = TestingAccessWrapper::newFromObject( $module )->getUserBlock();

		$this->assertSame( $staysDeferred, $this->isDeferred( $block ) );
		$this->assertSame( $staysDeferred, $result === null );
	}

	public static function providePages(): array {
		return [
			'Partial block for the page materializes' => [ true ],
			'Partial block for other page stays deferred' => [ false ],
		];
	}

	/** @dataProvider providePages */
	public function testGetUserBlockPage( bool $blockForPage ): void {
		$block = $this->placeDeferredPartialBlock(
			$blockForPage ? $this->page : $this->getExistingTestPage( 'Other page' )
		);
		$module = $this->newTestModule( true, true );

		$result = TestingAccessWrapper::newFromObject( $module )->getUserBlock( 'edit', $this->page->getTitle() );

		$this->assertSame( $blockForPage, $result !== null );
		$this->assertSame( !$blockForPage, $this->isDeferred( $block ) );
	}

	public function testGetUserBlockIgnoresPartialBlockWithoutPage(): void {
		$block = $this->placeDeferredPartialBlock( $this->page );
		$module = $this->newTestModule( true, true );

		$this->assertNull( TestingAccessWrapper::newFromObject( $module )->getUserBlock() );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public function testGetUserBlockEnforcedWhenReadOnly(): void {
		$block = $this->placeDeferredBlock();
		$module = $this->newTestModule( true, true );
		$this->overrideConfigValue( MainConfigNames::ReadOnly, 'Testing' );

		$this->assertNotNull( TestingAccessWrapper::newFromObject( $module )->getUserBlock() );
		$this->assertTrue( $this->isDeferred( $block ) );
	}
}
