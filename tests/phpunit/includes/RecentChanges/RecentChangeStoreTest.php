<?php

use MediaWiki\Content\WikitextContent;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\Page\PageProps;
use MediaWiki\Page\PageReferenceValue;
use MediaWiki\RecentChanges\RecentChange;
use MediaWiki\RecentChanges\RecentChangeStore;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\MutableRevisionRecord;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\Utils\MWTimestamp;
use Wikimedia\Assert\PreconditionException;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * @group Database
 */
class RecentChangeStoreTest extends MediaWikiIntegrationTestCase {

	private RecentChangeStore $recentChangeStore;
	protected PageIdentity $title;
	protected PageIdentity $target;
	protected UserIdentity $user;

	private const USER_COMMENT = '<User comment about action>';

	protected function setUp(): void {
		parent::setUp();

		$extRegistry = ExtensionRegistry::getInstance();
		$reset = $extRegistry->setAttributeForTest(
			'RecentChangeSources',
			[
				'defaults' => [],
				'primary' => [ 'primary' => true ],
				'not-primary' => [ 'primary' => false ]
			]
		);

		$this->overrideConfigValues( [
			MainConfigNames::CanonicalServer => 'https://example.org',
			MainConfigNames::ServerName => 'example.org',
			MainConfigNames::ScriptPath => '/w',
			MainConfigNames::Script => '/w/index.php',
			MainConfigNames::UseRCPatrol => false,
			MainConfigNames::UseNPPatrol => false,
			MainConfigNames::RCFeeds => [],
		] );

		$this->recentChangeStore = $this->getServiceContainer()->getRecentChangeStore();

		$this->title = PageIdentityValue::localIdentity( 17, NS_MAIN, 'SomeTitle' );
		$this->target = PageIdentityValue::localIdentity( 78, NS_MAIN, 'TestTarget' );

		$user = $this->getTestUser()->getUser();
		$this->user = new UserIdentityValue( $user->getId(), $user->getName() );
	}

	/**
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::newRecentChangeFromRow
	 * @covers \MediaWiki\RecentChanges\RecentChange::loadFromRow
	 * @covers \MediaWiki\RecentChanges\RecentChange::getAttributes
	 * @covers \MediaWiki\RecentChanges\RecentChange::getPerformerIdentity
	 */
	public function testNewFromRow() {
		$user = $this->getTestUser()->getUser();

		$row = (object)[
			'rc_foo' => 'AAA',
			'rc_timestamp' => '20150921134808',
			'rc_deleted' => 'bar',
			'rc_comment_text' => 'comment',
			'rc_comment_data' => null,
			'rc_user' => $user->getId(), // lookup by id
		];

		$rc = $this->recentChangeStore->newRecentChangeFromRow( $row );

		$expected = [
			'rc_foo' => 'AAA',
			'rc_timestamp' => '20150921134808',
			'rc_deleted' => 'bar',
			'rc_comment' => 'comment',
			'rc_comment_text' => 'comment',
			'rc_comment_data' => null,
			'rc_user' => $user->getId(),
			'rc_user_text' => $user->getName()
		];
		$this->assertEquals( $expected, $rc->getAttributes() );
		$this->assertTrue( $user->equals( $rc->getPerformerIdentity() ) );

		$row = (object)[
			'rc_foo' => 'AAA',
			'rc_timestamp' => '20150921134808',
			'rc_deleted' => 'bar',
			'rc_comment' => 'comment',
			'rc_user_text' => $user->getName(), // lookup by name
		];
		$rc = @$this->recentChangeStore->newRecentChangeFromRow( $row );

		$expected = [
			'rc_foo' => 'AAA',
			'rc_timestamp' => '20150921134808',
			'rc_deleted' => 'bar',
			'rc_comment' => 'comment',
			'rc_comment_text' => 'comment',
			'rc_comment_data' => null,
			'rc_user' => $user->getId(),
			'rc_user_text' => $user->getName()
		];
		$this->assertEquals( $expected, $rc->getAttributes() );
		$this->assertEquals( $expected, $rc->getAttributes() );
		$this->assertTrue( $user->equals( $rc->getPerformerIdentity() ) );
	}

	/**
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::createNewPageRecentChange
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::insertRecentChange
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::getRecentChangeById
	 * @covers \MediaWiki\RecentChanges\RecentChange::getAttributes
	 * @covers \MediaWiki\RecentChanges\RecentChange::getPerformerIdentity
	 */
	public function testCreateNewPageRecentChange() {
		$now = MWTimestamp::now();
		$rc = $this->recentChangeStore->createNewPageRecentChange(
			$now,
			$this->title,
			false,
			$this->user,
			self::USER_COMMENT,
			false
		);
		$this->recentChangeStore->insertRecentChange( $rc );

		$expected = [
			'rc_timestamp' => $now,
			'rc_deleted' => 0,
			'rc_comment_text' => self::USER_COMMENT,
			'rc_user' => $this->user->getId(),
			'rc_user_text' => $this->user->getName()
		];

		$actual = array_intersect_key( $rc->getAttributes(), $expected );

		$this->assertEquals( $expected, $actual );
		$this->assertTrue( $this->user->equals( $rc->getPerformerIdentity() ) );

		$rc = $this->recentChangeStore->getRecentChangeById( $rc->getAttribute( 'rc_id' ) );

		$actual = array_intersect_key( $rc->getAttributes(), $expected );

		$this->assertEquals( $expected, $actual );
		$this->assertTrue( $this->user->equals( $rc->getPerformerIdentity() ) );
	}

	/**
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::createEditRecentChange
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::insertRecentChange
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::getRecentChangeById
	 * @covers \MediaWiki\RecentChanges\RecentChange::getAttributes
	 * @covers \MediaWiki\RecentChanges\RecentChange::getPerformerIdentity
	 */
	public function testCreateEditRecentChange() {
		$now = MWTimestamp::now();
		$rc = $this->recentChangeStore->createEditRecentChange(
			$now,
			$this->title,
			false,
			$this->user,
			self::USER_COMMENT,
			0,
			false
		);
		$this->recentChangeStore->insertRecentChange( $rc );

		$expected = [
			'rc_timestamp' => $now,
			'rc_deleted' => 0,
			'rc_comment_text' => self::USER_COMMENT,
			'rc_user' => $this->user->getId(),
			'rc_user_text' => $this->user->getName()
		];

		$actual = array_intersect_key( $rc->getAttributes(), $expected );

		$this->assertEquals( $expected, $actual );
		$this->assertTrue( $this->user->equals( $rc->getPerformerIdentity() ) );

		$rc = $this->recentChangeStore->getRecentChangeById( $rc->getAttribute( 'rc_id' ) );

		$actual = array_intersect_key( $rc->getAttributes(), $expected );

		$this->assertEquals( $expected, $actual );
		$this->assertTrue( $this->user->equals( $rc->getPerformerIdentity() ) );
	}

	/**
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::createLogRecentChange
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::insertRecentChange
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::getRecentChangeById
	 * @covers \MediaWiki\RecentChanges\RecentChange::getAttributes
	 * @covers \MediaWiki\RecentChanges\RecentChange::getPerformerIdentity
	 */
	public function testCreateLogRecentChange() {
		$now = MWTimestamp::now();
		$logPage = PageReferenceValue::localReference( NS_SPECIAL, 'Log/test' );

		$rc = $this->recentChangeStore->createLogRecentChange(
			$now,
			$logPage,
			$this->user,
			'action comment',
			'192.168.0.2',
			'test',
			'testing',
			$this->title,
			self::USER_COMMENT,
			'a|b|c',
			7,
			'',
			42,
			false,
			true
		);
		$this->recentChangeStore->insertRecentChange( $rc );

		$expected = [
			'rc_timestamp' => $now,
			'rc_comment_text' => self::USER_COMMENT,
			'rc_user' => $this->user->getId(),
			'rc_user_text' => $this->user->getName(),
			'rc_title' => $this->title->getDBkey(),
			'rc_logid' => 7,
			'rc_log_type' => 'test',
			'rc_log_action' => 'testing',
			'rc_this_oldid' => 42,
			'rc_patrolled' => RecentChange::PRC_AUTOPATROLLED,
			'rc_bot' => 1,
		];

		$actual = array_intersect_key( $rc->getAttributes(), $expected );

		$this->assertEquals( $expected, $actual );
		$this->assertTrue( $this->user->equals( $rc->getPerformerIdentity() ) );
		$this->assertTrue( $this->title->isSamePageAs( $rc->getPage() ) );
		$this->assertTrue( $this->title->isSamePageAs( $rc->getTitle() ) );
	}

	public static function provideCategoryContent() {
		return [
			[ true ],
			[ false ],
		];
	}

	/**
	 * @dataProvider provideCategoryContent
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::createCategorizationRecentChange
	 */
	public function testHiddenCategoryChange( $isHidden ) {
		$categoryTitle = Title::makeTitle( NS_CATEGORY, 'CategoryPage' );

		$pageProps = $this->createMock( PageProps::class );
		$pageProps->expects( $this->once() )
			->method( 'getProperties' )
			->with( $categoryTitle, 'hiddencat' )
			->willReturn( $isHidden ? [ $categoryTitle->getArticleID() => '' ] : [] );

		$this->setService( 'PageProps', $pageProps );

		$rc = $this->recentChangeStore->createCategorizationRecentChange(
			'0',
			$categoryTitle,
			$this->user,
			self::USER_COMMENT,
			$this->title,
			$categoryTitle->getLatestRevID(),
			$categoryTitle->getLatestRevID(),
			false
		);
		$this->recentChangeStore->insertRecentChange( $rc );

		$this->assertEquals( $isHidden, $rc->getParam( 'hidden-cat' ) );
	}

	public static function provideCategorizationParamsFormat() {
		$params = [ 'hidden-cat' => false, 'added' => true ];
		return [
			'serialized PHP' => [ SCHEMA_COMPAT_OLD, serialize( $params ) ],
			'JSON' => [ SCHEMA_COMPAT_NEW, '{"hidden-cat":false,"added":true}' ],
		];
	}

	/**
	 * @dataProvider provideCategorizationParamsFormat
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::createCategorizationRecentChange
	 */
	public function testCategorizationParamsFormat( int $stage, string $expected ) {
		$this->overrideConfigValue( MainConfigNames::LogParamsMigrationStage, $stage );

		$rc = $this->recentChangeStore->createCategorizationRecentChange(
			'0',
			Title::makeTitle( NS_CATEGORY, 'CategoryPage' ),
			$this->user,
			self::USER_COMMENT,
			$this->title,
			0,
			0,
			false,
			'',
			0,
			true
		);

		$this->assertSame( $expected, $rc->getAttribute( 'rc_params' ) );
		$this->assertFalse( $rc->getParam( 'hidden-cat' ) );
		$this->assertTrue( $rc->getParam( 'added' ) );
	}

	/**
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::getPrimarySources
	 */
	public function testGetPrimarySources() {
		$expected = [ 'mw.edit', 'mw.new', 'mw.log', 'primary' ];
		$sources = $this->recentChangeStore->getPrimarySources();
		$this->assertArrayEquals( $expected, $sources );
	}

	public static function provideGetRecentChangeByRevision() {
		yield 'edit' => [ RecentChange::SRC_EDIT, 0 ];
		yield 'new page' => [ RecentChange::SRC_NEW, 0 ];
		yield 'log' => [ RecentChange::SRC_LOG, 0 ];
		yield 'edit, read latest' => [ RecentChange::SRC_EDIT, IDBAccessObject::READ_LATEST ];
	}

	/**
	 * @dataProvider provideGetRecentChangeByRevision
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::getRecentChangeByRevision
	 */
	public function testGetRecentChangeByRevision( string $source, int $flags ) {
		$revId = 12345;
		// Add a categorization change with the same rc_this_oldid first.
		// The method must not return this change.
		$this->insertRecentChangeForRevision( $revId, RecentChange::SRC_CATEGORIZE );
		$expected = $this->insertRecentChangeForRevision( $revId, $source );

		$rc = $this->recentChangeStore->getRecentChangeByRevision( $this->newRevision( $revId ), $flags );

		$this->assertNotNull( $rc );
		$this->assertSame( (int)$expected->getAttribute( 'rc_id' ), (int)$rc->getAttribute( 'rc_id' ) );
		$this->assertSame( $source, $rc->getAttribute( 'rc_source' ) );
	}

	/**
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::getRecentChangeByRevision
	 */
	public function testGetRecentChangeByRevision_noChange() {
		$this->assertNull(
			$this->recentChangeStore->getRecentChangeByRevision( $this->newRevision( 12345 ) )
		);
	}

	/**
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::getRecentChangeByRevision
	 */
	public function testGetRecentChangeByRevision_onlyCategorizationChange() {
		$revId = 12345;
		$this->insertRecentChangeForRevision( $revId, RecentChange::SRC_CATEGORIZE );

		$this->assertNull(
			$this->recentChangeStore->getRecentChangeByRevision( $this->newRevision( $revId ) )
		);
	}

	/**
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::getRecentChangeByRevision
	 */
	public function testGetRecentChangeByRevision_foreignWiki() {
		$page = new PageIdentityValue( 17, NS_MAIN, 'SomeTitle', 'otherwiki' );
		$rev = new MutableRevisionRecord( $page, 'otherwiki' );
		$rev->setId( 12345 );

		$this->expectException( PreconditionException::class );
		$this->recentChangeStore->getRecentChangeByRevision( $rev );
	}

	/**
	 * @covers \MediaWiki\RecentChanges\RecentChangeStore::getRecentChangeByRevision
	 */
	public function testGetRecentChange() {
		$page = $this->getExistingTestPage();
		$content = new WikitextContent( __METHOD__ );
		$status = $page->doUserEditContent(
			$content,
			$this->getTestSysop()->getUser(),
			__METHOD__
		);
		$revRecord = $status->getNewRevision();

		$revisionStore = $this->getServiceContainer()->getRevisionStore();
		$storeRecord = $revisionStore->getRevisionById( $revRecord->getId() );
		$recentChange = $this->recentChangeStore->getRecentChangeByRevision( $storeRecord );

		$this->assertEquals( $revRecord->getId(), $recentChange->getAttribute( 'rc_this_oldid' ) );
	}

	private function newRevision( int $revId ): RevisionRecord {
		$rev = new MutableRevisionRecord( $this->title );
		$rev->setId( $revId );
		return $rev;
	}

	/**
	 * Add a recent change for a revision to the database.
	 *
	 * @param int $revId The value for rc_this_oldid
	 * @param string $source One of the RecentChange::SRC_* constants
	 * @return RecentChange
	 */
	private function insertRecentChangeForRevision( int $revId, string $source ): RecentChange {
		$now = MWTimestamp::now();
		$rc = match ( $source ) {
			RecentChange::SRC_EDIT => $this->recentChangeStore->createEditRecentChange(
				$now, $this->title, false, $this->user, self::USER_COMMENT, 0, false,
				'', 0, 0, $revId
			),
			RecentChange::SRC_NEW => $this->recentChangeStore->createNewPageRecentChange(
				$now, $this->title, false, $this->user, self::USER_COMMENT, false,
				'', 0, $revId
			),
			RecentChange::SRC_LOG => $this->recentChangeStore->createLogRecentChange(
				$now, PageReferenceValue::localReference( NS_SPECIAL, 'Log/test' ), $this->user,
				'action comment', '192.168.0.2', 'test', 'testing', $this->title, self::USER_COMMENT,
				'', 7, '', $revId
			),
			RecentChange::SRC_CATEGORIZE => $this->recentChangeStore->createCategorizationRecentChange(
				$now, Title::makeTitle( NS_CATEGORY, 'SomeCategory' ), $this->user, self::USER_COMMENT,
				$this->title, 0, $revId, false
			),
		};
		$this->recentChangeStore->insertRecentChange( $rc );
		return $rc;
	}
}
