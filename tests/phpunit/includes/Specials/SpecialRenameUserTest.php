<?php
namespace MediaWiki\Tests\Specials;

use MediaWiki\Block\Restriction\NamespaceRestriction;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\UserBlockedError;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Specials\SpecialRenameUser;
use MediaWiki\Tests\Integration\Block\DeferredBlockTestTrait;
use MediaWiki\User\User;

/**
 * @group Database
 * @covers \MediaWiki\Specials\SpecialRenameUser
 * @covers \MediaWiki\RenameUser\RenameuserSQL
 */
class SpecialRenameUserTest extends SpecialPageTestBase {
	use DeferredBlockTestTrait;

	protected function newSpecialPage() {
		$services = $this->getServiceContainer();
		return new SpecialRenameUser(
			$services->getConnectionProvider(),
			$services->getPermissionManager(),
			$services->getTitleFactory(),
			$services->getUserFactory(),
			$services->getUserNamePrefixSearch(),
			$services->getRenameUserFactory(),
			$services->getFormatterFactory(),
			$services->getDeferredBlockMaterializer(),
		);
	}

	public static function provideRenameAndMove() {
		return [
			'no move' => [ false, false ],
			'normal move' => [ true, false ],
			'suppress redirect' => [ true, true ]
		];
	}

	/**
	 * @dataProvider provideRenameAndMove
	 * @param bool $movePages
	 * @param bool $suppressRedirects
	 */
	public function testRenameAndMove( $movePages, $suppressRedirects ) {
		$userFactory = $this->getServiceContainer()->getUserFactory();
		$titleFactory = $this->getServiceContainer()->getTitleFactory();

		$performer = $this->getTestSysop()->getUser();
		$oldUser = $this->getTestUser()->getUser();
		$oldName = $oldUser->getName();
		$newName = $oldName . ' new';
		$oldPage = $oldUser->getUserPage();
		$oldTalkPage = $oldUser->getTalkPage();
		$this->editPage( $oldPage, 'user page' );
		$this->editPage( $oldPage->getSubpage( 'subpage' ), 'subpage' );
		$this->editPage( $oldTalkPage, 'user talk page' );

		$formData = [
			'wpEditToken' => $performer->getEditToken(),
			'oldusername' => $oldName,
			'newusername' => $newName,
			'reason' => 'r',
		];
		if ( $movePages ) {
			$formData['movepages'] = '1';
		}
		if ( $suppressRedirects ) {
			$formData['suppressredirect'] = '1';
		}

		$this->executeSpecialPage(
			'',
			new FauxRequest( $formData, true ),
			null,
			$performer
		);

		$this->assertTrue( $userFactory->newFromName( $newName )->isRegistered(),
			'new user exists' );
		$this->assertSame(
			$movePages,
			$titleFactory->makeTitle( NS_USER, $newName )->exists(),
			'new user page exists'
		);
		$this->assertSame(
			$movePages,
			$titleFactory->makeTitle( NS_USER, "$newName/subpage" )->exists(),
			'new user subpage exists'
		);
		$this->assertSame(
			$movePages,
			$titleFactory->makeTitle( NS_USER_TALK, "$newName" )->exists(),
			'new user talk page exists'
		);

		$oldPage->resetArticleID( false );
		$this->assertSame( !$suppressRedirects, $oldPage->exists() );
	}

	public function testRenamingToPreviouslyUsedNameIsPrevented() {
		$performer = $this->getTestSysop()->getUser();
		$renameUserFactory = $this->getServiceContainer()->getRenameUserFactory();

		$alice = $this->getMutableTestUser()->getUser();
		$firstRename = $renameUserFactory->newRenameUser(
			$performer, $alice, $alice->getName() . ' renamed', 'first rename'
		);
		$this->assertStatusGood( $firstRename->renameLocal() );

		$charlie = $this->getMutableTestUser()->getUser();

		// Check that attempting to rename to Alice's old name results in a warning
		[ $html ] = $this->executeRename(
			$performer,
			true,
			$charlie->getName(),
			$alice->getName()
		);

		$this->assertStringContainsString( '(renameuser-warning-previously-renamed-account)', $html );
	}

	public function testSitewideDeferredBlockMaterializesOnPost() {
		$this->enableDeferredBlocks();
		$this->setGroupPermissions( 'user', 'renameuser', true );
		$performer = $this->getTestUser()->getUser();
		RequestContext::getMain()->setUser( $performer );
		$block = $this->placeTestDeferredBlock( $performer, $this->getTestSysop()->getUser() );

		try {
			$this->executeRename( $performer, true );
			$this->fail( 'Expected UserBlockedError' );
		} catch ( UserBlockedError ) {
		}
		$this->assertFalse( $this->isDeferred( $block ) );
	}

	public function testSitewideDeferredBlockNotMaterializedOnGet() {
		$this->enableDeferredBlocks();
		$this->setGroupPermissions( 'user', 'renameuser', true );
		$performer = $this->getTestUser()->getUser();
		RequestContext::getMain()->setUser( $performer );
		$block = $this->placeTestDeferredBlock( $performer, $this->getTestSysop()->getUser() );

		$this->executeRename( $performer, false );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public static function providePartialBlock(): array {
		return [
			'active partial block' => [
				'isDeferred' => false,
			],
			'deferred partial block' => [
				'isDeferred' => true,
			],
		];
	}

	/**
	 * @dataProvider providePartialBlock
	 */
	public function testPartialBlockDoesNotPreventRename( bool $isDeferred ) {
		$this->enableDeferredBlocks();
		$this->setGroupPermissions( 'user', 'renameuser', true );
		$performer = $this->getTestUser()->getUser();
		RequestContext::getMain()->setUser( $performer );
		$block = $this->placeTestBlock(
			$performer,
			$this->getTestSysop()->getUser(),
			[ 'isDeferred' => $isDeferred ],
			[ new NamespaceRestriction( 0, NS_MAIN ) ]
		);

		$newName = 'SpecialRenameUserTest new name';
		$this->executeRename( $performer, true, null, $newName );

		$this->assertTrue(
			$this->getServiceContainer()->getUserFactory()->newFromName( $newName )->isRegistered()
		);
		$this->assertSame( $isDeferred, $this->isDeferred( $block ) );
	}

	private function executeRename(
		User $performer,
		bool $wasPosted,
		?string $oldName = null,
		?string $newName = null
	): array {
		return $this->executeSpecialPage(
			'',
			new FauxRequest( [
				'wpEditToken' => $performer->getEditToken(),
				'oldusername' => $oldName ?? $this->getMutableTestUser()->getUser()->getName(),
				'newusername' => $newName ?? 'SpecialRenameUserTest new name',
				'reason' => 'reason',
			], $wasPosted ),
			'qqx',
			$performer
		);
	}
}
