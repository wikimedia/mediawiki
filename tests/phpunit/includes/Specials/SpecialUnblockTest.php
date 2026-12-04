<?php
namespace MediaWiki\Tests\Specials;

use MediaWiki\Block\BlockUser;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Exception\ReadOnlyError;
use MediaWiki\MainConfigNames;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Specials\SpecialUnblock;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;
use Wikimedia\TestingAccessWrapper;

/**
 * @group Blocking
 * @group Database
 * @covers \MediaWiki\Specials\SpecialUnblock
 */
class SpecialUnblockTest extends SpecialPageTestBase {
	/**
	 * @inheritDoc
	 */
	protected function newSpecialPage() {
		$services = $this->getServiceContainer();
		return new SpecialUnblock(
			$services->getUnblockUserFactory(),
			$services->getBlockTargetFactory(),
			$services->getDatabaseBlockStore(),
			$services->getUserNameUtils(),
			$services->getUserNamePrefixSearch(),
			$services->getWatchlistManager(),
			$services->getBlockPermissionCheckerFactory()
		);
	}

	/**
	 * @dataProvider provideGetFields
	 */
	public function testGetFields( $target, $expected ) {
		$page = TestingAccessWrapper::newFromObject( $this->newSpecialPage() );
		$targetFactory = $this->getServiceContainer()->getBlockTargetFactory();
		$page->target = $targetFactory->newFromString( $target );
		$page->block = new DatabaseBlock( [
			'target' => $targetFactory->newFromString( '1.2.3.4' ),
			'by' => $this->getTestSysop()->getUser(),
		] );

		$fields = $page->getFields();
		$this->assertIsArray( $fields );
		foreach ( $expected as $fieldName ) {
			$this->assertArrayHasKey( $fieldName, $fields );
		}
	}

	public static function provideGetFields() {
		return [
			'No target specified' => [
				'',
				[ 'Target', 'Reason' ],
			],
			'Target is not blocked' => [
				'1.1.1.1',
				[ 'Target', 'Reason' ],
			],
			'Target is blocked' => [
				'1.2.3.4',
				[ 'Target', 'Reason', 'Name' ],
			],
		];
	}

	/**
	 * @dataProvider provideProcessUnblockErrors
	 */
	public function testProcessUnblockErrors( $options, $expected ) {
		$performer = $this->getTestSysop()->getUser();

		$target = '1.1.1.1';
		if ( !empty( $options['block'] ) ) {
			$this->getServiceContainer()->getDatabaseBlockStore()
				->insertBlockWithParams( [
					'address' => $target,
					'by' => $performer,
					'hideName' => true,
				] );
		}

		if ( !empty( $options['readOnly'] ) ) {
			$this->overrideConfigValue( MainConfigNames::ReadOnly, true );
			$this->expectException( ReadOnlyError::class );
		}

		if ( isset( $options['permissions'] ) ) {
			$this->overrideUserPermissions( $performer, $options['permissions'] );
		}

		$request = new FauxRequest( [
			'wpTarget' => $target,
			'wpReason' => '',
		], true );
		[ $html, ] = $this->executeSpecialPage( '', $request, 'qqx', $performer );

		$this->assertStringContainsString( $expected, $html );
	}

	public static function provideProcessUnblockErrors() {
		return [
			'Target is not blocked' => [
				[
					'permissions' => [ 'block', 'hideuser' => true ],
				],
				'ipb_cant_unblock',
			],
			'Wrong permissions for unhiding user' => [
				[
					'block' => true,
					'permissions' => [ 'block', 'hideuser' => false ],
				],
				'unblock-hideuser',
			],
			'Delete block failed' => [
				[
					'block' => true,
					'permissions' => [ 'block', 'hideuser' ],
					'readOnly' => true,
				],
				'ipb_cant_unblock',
			],
		];
	}

	public function testProcessUnblockErrorsUnblockSelf() {
		$performer = $this->getTestSysop()->getUser();

		$this->overrideUserPermissions( $performer, [ 'block', 'unblockself' => false ] );

		// Blocker must be different user for unblock self to be disallowed
		$blocker = $this->getTestUser()->getUser();
		$this->getServiceContainer()->getDatabaseBlockStore()
			->insertBlockWithParams( [
				'by' => $blocker,
				'targetUser' => $performer,
			] );

		$request = new FauxRequest( [
			'wpTarget' => $performer->getName(),
			'wpReason' => '',
		], true );
		[ $html, ] = $this->executeSpecialPage( '', $request, 'qqx', $performer );

		$this->assertStringContainsString( 'ipbnounblockself', $html );
	}

	public function testWatched() {
		$performer = $this->getTestSysop()->getUser();

		$target = '1.2.3.4';
		$this->getServiceContainer()->getDatabaseBlockStore()
			->insertBlockWithParams( [
				'by' => $performer,
				'address' => $target,
			] );

		$request = new FauxRequest( [
			'wpTarget' => $target,
			'wpReason' => '',
			'wpWatch' => '1',
		], true );
		$this->executeSpecialPage( '', $request, 'qqx', $performer );

		$userPage = Title::makeTitle( NS_USER, $target );
		$this->assertTrue( $this->getServiceContainer()->getWatchlistManager()
			->isWatched( $performer, $userPage ) );
	}

	public static function provideDeferredBlock() {
		return [
			'With deferredblock right' => [ true ],
			'Without deferredblock right' => [ false ],
		];
	}

	/**
	 * @dataProvider provideDeferredBlock
	 */
	public function testDeferredBlock( bool $canSeeDeferred ) {
		$this->overrideConfigValue( MainConfigNames::EnableMultiBlocks, true );
		$this->setGroupPermissions( 'sysop', 'deferredblock', $canSeeDeferred );
		$target = $this->getTestUser()->getUserIdentity();
		$this->placeBlock( $target, [ 'isDeferred' => true ] );

		[ $html, ] = $this->executeSpecialPage(
			$target->getName(), null, 'qqx', $this->getTestSysop()->getUser()
		);

		if ( $canSeeDeferred ) {
			$this->assertStringContainsString( '(unblock-deferred-notice)', $html );
			$this->assertStringContainsString( '(unblocklog-showdeferredblocklog:', $html );
		} else {
			$this->assertStringNotContainsString( 'unblock-deferred-notice', $html );
			$this->assertStringNotContainsString( 'unblocklog-showdeferredblocklog', $html );
		}
	}

	public function testHiddenDeferredBlockIsNotShownWithoutHideuser() {
		$this->overrideConfigValue( MainConfigNames::EnableMultiBlocks, true );
		$this->setGroupPermissions( 'sysop', 'deferredblock', true );
		$this->setGroupPermissions( 'sysop', 'hideuser', false );
		$target = $this->getTestUser()->getUserIdentity();
		$this->placeBlock( $target, [ 'isDeferred' => true, 'isHideBlock' => true ] );

		[ $html, ] = $this->executeSpecialPage(
			$target->getName(), null, 'qqx', $this->getTestSysop()->getUser()
		);

		$this->assertStringNotContainsString( 'unblock-deferred-notice', $html );
		$this->assertStringNotContainsString( 'mw-input-wpName', $html );
	}

	public function testVisibleBlockIsShownNextToHiddenDeferredBlock() {
		$this->overrideConfigValue( MainConfigNames::EnableMultiBlocks, true );
		$this->setGroupPermissions( 'sysop', 'deferredblock', true );
		$this->setGroupPermissions( 'sysop', 'hideuser', false );
		$target = $this->getTestUser()->getUserIdentity();
		$this->placeBlock( $target, [ 'isDeferred' => true, 'isHideBlock' => true ] );
		$this->placeBlock( $target, [] );

		[ $html, ] = $this->executeSpecialPage(
			$target->getName(), null, 'qqx', $this->getTestSysop()->getUser()
		);

		$this->assertStringNotContainsString( 'unblock-deferred-notice', $html );
		$this->assertStringContainsString( 'mw-input-wpName', $html );
	}

	public static function provideUnblockDeferredBlockById(): array {
		return [
			'Normal deferred block' => [ [] ],
			'Hidden deferred block' => [ [ 'isHideBlock' => true ] ],
			'Deferred block hiding the user' => [ [ 'isHideUser' => true ] ],
		];
	}

	/**
	 * Regression test for T446856.
	 *
	 * @dataProvider provideUnblockDeferredBlockById
	 */
	public function testUnblockDeferredBlockById( array $blockOptions ) {
		$this->overrideConfigValue( MainConfigNames::EnableMultiBlocks, true );
		$this->setGroupPermissions( 'sysop', 'deferredblock', true );
		$target = $this->getTestUser()->getUserIdentity();
		$block = $this->placeBlock( $target, [ 'isDeferred' => true ] + $blockOptions );
		$performer = $this->getTestUser( [ 'sysop', 'suppress' ] )->getUser();

		[ $getHtml, ] = $this->executeSpecialPage( "#{$block->getId()}", null, 'qqx', $performer );
		$this->assertStringContainsString( '(unblock-deferred-notice)', $getHtml );
		$this->assertStringContainsString( 'mw-input-wpName', $getHtml );

		$request = new FauxRequest( [
			'wpTarget' => "#{$block->getId()}",
			'wpReason' => 'Some reason',
		], true );
		[ $html, ] = $this->executeSpecialPage( 'NonexistentUser', $request, 'qqx', $performer );

		$this->assertStringContainsString( "(unblocked-id: &#35;{$block->getId()})", $html );
		$this->assertNull(
			$this->getServiceContainer()->getDatabaseBlockStore()->newFromID(
				$block->getId(), true, false, true
			)
		);
	}

	public function testUnblockDeferredBlockByIdAlongsideOtherBlock() {
		$this->overrideConfigValue( MainConfigNames::EnableMultiBlocks, true );
		$this->setGroupPermissions( 'sysop', 'deferredblock', true );
		$target = $this->getTestUser()->getUserIdentity();
		$normalBlock = $this->placeBlock( $target, [] );
		$deferredBlock = $this->placeBlock( $target, [ 'isDeferred' => true ] );

		$request = new FauxRequest( [
			'wpTarget' => "#{$deferredBlock->getId()}",
			'wpReason' => 'Some reason',
		], true );
		[ $html, ] = $this->executeSpecialPage(
			'NonexistentUser', $request, 'qqx', $this->getTestSysop()->getUser()
		);

		$blockStore = $this->getServiceContainer()->getDatabaseBlockStore();
		$this->assertStringContainsString( "(unblocked-id: &#35;{$deferredBlock->getId()})", $html );
		$this->assertNull( $blockStore->newFromID( $deferredBlock->getId(), true, false, true ) );
		$this->assertNotNull( $blockStore->newFromID( $normalBlock->getId(), true ) );
	}

	public static function provideDeferredBlockByIdWithoutPermission(): array {
		return [
			'Without deferredblock right' => [ [], false, true ],
			'Hidden deferred block without hideuser right' => [ [ 'isHideBlock' => true ], true, false ],
		];
	}

	/** @dataProvider provideDeferredBlockByIdWithoutPermission */
	public function testDeferredBlockByIdWithoutPermission(
		array $blockOptions,
		bool $canSeeDeferred,
		bool $canHideUser
	) {
		$this->overrideConfigValue( MainConfigNames::EnableMultiBlocks, true );
		$this->setGroupPermissions( 'sysop', 'deferredblock', $canSeeDeferred );
		$this->setGroupPermissions( 'sysop', 'hideuser', $canHideUser );
		$target = $this->getTestUser()->getUserIdentity();
		$block = $this->placeBlock( $target, [ 'isDeferred' => true ] + $blockOptions );
		$performer = $this->getTestSysop()->getUser();

		[ $getHtml, ] = $this->executeSpecialPage( "#{$block->getId()}", null, 'qqx', $performer );
		$this->assertStringNotContainsString( 'unblock-deferred-notice', $getHtml );
		$this->assertStringNotContainsString( 'mw-input-wpName', $getHtml );

		$request = new FauxRequest( [
			'wpTarget' => "#{$block->getId()}",
			'wpReason' => 'Some reason',
		], true );
		[ $postHtml, ] = $this->executeSpecialPage( 'NonexistentUser', $request, 'qqx', $performer );

		$this->assertStringContainsString( 'ipb_cant_unblock', $postHtml );
		$this->assertNotNull(
			$this->getServiceContainer()->getDatabaseBlockStore()->newFromID(
				$block->getId(), true, false, true
			)
		);
	}

	private function placeBlock( UserIdentity $target, array $options ): DatabaseBlock {
		$status = $this->getServiceContainer()->getBlockUserFactory()->newBlockUser(
			$target,
			new UltimateAuthority( $this->getTestUser( [ 'sysop' ] )->getUser() ),
			'infinity',
			'Some reason',
			$options
		)->placeBlock( BlockUser::CONFLICT_NEW );
		$this->assertStatusGood( $status );
		return $status->getValue();
	}
}
