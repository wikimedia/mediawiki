<?php

namespace MediaWiki\Tests\PageEdit;

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\Context\RequestContext;
use MediaWiki\EditPage\IEditObject;
use MediaWiki\MainConfigNames;
use MediaWiki\MainConfigSchema;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\Page\ProperPageIdentity;
use MediaWiki\PageEdit\PageEdit;
use MediaWiki\PageEdit\PageEditContent;
use MediaWiki\PageEdit\PageEditFactory;
use MediaWiki\PageEdit\PageEditInputs;
use MediaWiki\Revision\RevisionStore;
use MediaWiki\Tests\Mocks\Content\DummySerializeErrorContentHandler;
use MediaWiki\Title\Title;
use MediaWiki\User\Options\StaticUserOptionsLookup;
use MediaWikiIntegrationTestCase;
use TestUser;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\PageEdit\PageEdit
 * @covers \MediaWiki\PageEdit\PageEditInputs
 * @covers \MediaWiki\PageEdit\PageEditResult
 * @group Database
 */
class PageEditIntegrationTest extends MediaWikiIntegrationTestCase {

	/**
	 * @return PageEdit
	 */
	private function newPageEdit(
		ProperPageIdentity $page,
		TestUser $user,
		?string $contentModel = null,
		?IContextSource $context = null,
		?string $edittime = null,
		?int $editRevId = null,
		string $section = '',
		string $summary = 'Edit summary',
		string $text = 'Test',
		int $undidRev = 0,
		int $undoAfter = 0,
	) {
		$wikiPage = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $page );
		$context ??= new DerivativeContext( RequestContext::getMain() );
		$context->setUser( $user->getUser() );
		$inputs = ( new PageEditInputs(
			authority: $user->getAuthority(),
			content: PageEditContent::fromText( $text, $contentModel ?? $wikiPage->getTitle()->getContentModel() ),
			context: $context,
			page: $wikiPage,
			summary: $summary,
		) )
			->setEdittime( $edittime )
			->setEditRevId( $editRevId )
			->setSection( $section )
			->setUndidRev( $undidRev )
			->setUndoAfter( $undoAfter );

		$factory = $this->getServiceContainer()->getService( '_PageEditFactory' );
		/** @var PageEditFactory $factory */
		return TestingAccessWrapper::newFromObject( $factory->newPageEdit( $inputs ) );
	}

	public function testIsUndoClean_Good() {
		$page = $this->getExistingTestPage();
		$initialRev = $this->editPage( $page, 'Initial revision' )->getNewRevision();
		$undoRev = $this->editPage( $page, 'Undo revision' )->getNewRevision();

		$pageEdit = $this->newPageEdit(
			$page,
			$this->getTestUser(),
			text: 'Initial revision',
			undidRev: $undoRev->getId()
		);
		$this->assertTrue( $pageEdit->isUndoClean( $initialRev->getMainContentRaw(), $page ) );
	}

	public function testIsUndoClean_DifferentContent() {
		$page = $this->getExistingTestPage();
		$undoRev = $this->editPage( $page, 'Undo Revision' )->getNewRevision();

		$pageEdit = $this->newPageEdit( $page, $this->getTestUser(), undidRev: $undoRev->getId() );
		$this->assertFalse( $pageEdit->isUndoClean( $pageEdit->getContent()->getValue(), $page ) );
	}

	public function testIsUndoClean_NoUndidRev() {
		$page = $this->getExistingTestPage();

		$pageEdit = $this->newPageEdit( $page, $this->getTestUser() );
		$this->assertFalse( $pageEdit->isUndoClean( $page->getContent(), $page ) );
	}

	public function testIsUndoClean_RevDeleted() {
		$page = $this->getExistingTestPage();
		$initialRev = $page->getRevisionRecord();
		$undoRev = $this->editPage( $page, 'Undo Revision' )->getNewRevision();
		$this->editPage( $page, 'Latest Revision' );
		$this->revisionDelete( $undoRev );

		$pageEdit = $this->newPageEdit( $page, $this->getTestUser(), undidRev: $undoRev->getId() );
		$this->assertFalse( $pageEdit->isUndoClean( $initialRev->getMainContentRaw(), $page ) );
	}

	public function testHasConflict_NoConflictWhenEditingLatestRevision() {
		$page = $this->getExistingTestPage();
		$user = $this->getTestUser();
		$pageEdit = $this->newPageEdit(
			$page,
			$user,
			edittime: $page->getTimestamp(),
			editRevId: $page->getLatest(),
		);
		$this->assertFalse( $pageEdit->hasConflict( $page ) );
	}

	public function testHasConflict_ConflictWhenEditingOutdatedRevision() {
		$page = $this->getExistingTestPage();
		$editRevId = $page->getLatest();
		$edittime = $page->getTimestamp();

		$this->editPage( $page, 'New revision' );

		// Mock the revision store so this test doesn't depend on the actual timestamps
		$mockRevisionStore = $this->createMock( RevisionStore::class );
		$mockRevisionStore->method( 'userWasLastToEdit' )->willReturn( false );
		$this->setService( 'RevisionStore', $mockRevisionStore );

		$user = $this->getTestUser();
		$pageEdit = $this->newPageEdit(
			$page,
			$user,
			edittime: $edittime,
			editRevId: $editRevId,
		);
		$this->assertTrue( $pageEdit->hasConflict( $page ) );
	}

	public function testHasConflict_NoConflictWithSelf() {
		$page = $this->getExistingTestPage();
		$user = $this->getTestUser();
		$edittime = $page->getTimestamp();

		$editRevId = $page->getLatest();

		$this->editPage( $page, 'New revision', performer: $user->getAuthority() );

		// Mock the revision store so we don't have to sleep for a second before making the
		// second edit; otherwise userWasLastToEdit() will return `false` if the initial revision
		// and the new revision were created at the same second
		$mockRevisionStore = $this->createMock( RevisionStore::class );
		$mockRevisionStore->method( 'userWasLastToEdit' )->willReturn( true );
		$this->setService( 'RevisionStore', $mockRevisionStore );

		$pageEdit = $this->newPageEdit(
			$page,
			$user,
			edittime: $edittime,
			editRevId: $editRevId,
		);
		$this->assertFalse( $pageEdit->hasConflict( $page ) );
	}

	public function testHasConflict_NoConflictForNewSection() {
		$page = $this->getExistingTestPage();
		$user = $this->getTestUser();
		$edittime = $page->getTimestamp();
		$editRevId = $page->getLatest();

		$this->editPage( $page, 'New revision' );

		$pageEdit = $this->newPageEdit(
			$page,
			$user,
			edittime: $edittime,
			editRevId: $editRevId,
			section: 'new'
		);
		$this->assertFalse( $pageEdit->hasConflict( $page ) );
	}

	public function testHasConflict_ConflictForDuplicateSectionSubmission() {
		$page = $this->getExistingTestPage();
		$edittime = $page->getTimestamp();
		$editRevId = $page->getLatest();

		$user = $this->getTestUser();
		$summary = '/* test */ new section';
		$this->editPage(
			$page,
			'New revision',
			summary: $summary,
			performer: $user->getAuthority(),
		);

		$pageEdit = $this->newPageEdit(
			$page,
			$user,
			edittime: $edittime,
			editRevId: $editRevId,
			section: 'new',
			summary: $summary,
		);
		$this->assertTrue( $pageEdit->hasConflict( $page ) );
	}

	/**
	 * @dataProvider provideTestShouldForceEditSummary
	 */
	public function testShouldForceEditSummary(
		int $namespace,
		bool $userPrefEnabled,
		bool $expected,
	) {
		$user = $this->getTestUser();
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setUser( $user->getUser() );
		$this->setService( 'UserOptionsLookup', new StaticUserOptionsLookup( [
			$user->getUserIdentity()->getName() => [
				'forceeditsummary' => $userPrefEnabled,
			]
		] ) );

		$pageEdit = $this->newPageEdit(
			page: PageIdentityValue::localIdentity( 1, $namespace, $user->getUserIdentity()->getName() ),
			user: $user,
			context: $context,
		);
		$this->assertEquals( $expected, $pageEdit->shouldForceEditSummary() );
	}

	public static function provideTestShouldForceEditSummary(): array {
		return [
			'Standard behaviour with preference enabled' => [
				'namespace' => NS_MAIN,
				'userPrefEnabled' => true,
				'expected' => true,
			],
			'Editing own user page' => [
				'namespace' => NS_USER,
				'userPrefEnabled' => true,
				'expected' => false,
			],
			'Editing own talk page' => [
				'namespace' => NS_USER_TALK,
				'userPrefEnabled' => true,
				'expected' => false,
			],
			'User preference disabled' => [
				'namespace' => NS_MAIN,
				'userPrefEnabled' => false,
				'expected' => false,
			],
		];
	}

	public function testFileRedirectCheckedAfterPST() {
		// Make sure that ImageRedirectConstraint cannot be bypassed using PST (T435457)
		$pageEdit = $this->newPageEdit(
			$this->getNonexistingTestPage( Title::makeTitle( NS_FILE, 'FileRedirect' ) ),
			$this->getTestUser(),
			summary: 'Test edit',
			text: '{{subst:ucfirst:#REDIRECT [[File:RedirectTarget.png]]}}',
		);
		$this->setGroupPermissions( 'user', 'upload', false );

		$result = $pageEdit->edit();
		$this->assertStatusNotGood( $result->getStatus() );
		$this->assertStatusValue( IEditObject::AS_IMAGE_REDIRECT_LOGGED, $result->getStatus() );
	}

	/** @dataProvider provideTestPerformBasicEdit */
	public function testPerformBasicEdit( bool $existingPage ) {
		$page = $existingPage ? $this->getExistingTestPage() : $this->getNonexistingTestPage();
		$contents = 'Test page contents';
		$pageEdit = $this->newPageEdit(
			$page,
			$this->getTestUser(),
			summary: 'Test edit',
			text: $contents,
		);

		$result = $pageEdit->edit();
		$this->assertStatusGood( $result->getStatus() );
		$this->assertEquals( strlen( $contents ), $result->getContent()->getSize() );
		$this->assertFalse( $result->isConflict() );
		$this->assertFalse( $result->isNullEdit() );
		$this->assertSame( 0, $result->getParentRevId() );
		$this->assertFalse( $result->getContent()->isRedirect() );
		$this->assertSame( '', $result->getSection() );
		$this->assertSame( '', $result->getSectionanchor() );
		$this->assertEquals( $contents, $result->getContent()->serialize() );

		$this->assertTrue( $page->exists() );
		$revision = $page->getRevisionRecord();
		$this->assertEquals( $contents, $revision->getMainContentRaw()->serialize() );
	}

	public static function provideTestPerformBasicEdit(): array {
		return [
			[ true ],
			[ false ]
		];
	}

	public function testCannotUnserializeContent() {
		$this->overrideConfigValue( MainConfigNames::ContentHandlers, [
			'testing' => DummySerializeErrorContentHandler::class
		] + MainConfigSchema::getDefaultValue( MainConfigNames::ContentHandlers ) );

		$pageEdit = $this->newPageEdit(
			$this->getNonexistingTestPage(),
			$this->getTestUser(),
			contentModel: 'testing',
		);

		$result = $pageEdit->edit();
		$this->assertStatusError( 'content-failed-to-parse', $result->getStatus() );
		$this->assertNull( $result->getContent() );
		$this->assertFalse( $result->isConflict() );
		$this->assertNull( $result->isNullEdit() );
	}

}
