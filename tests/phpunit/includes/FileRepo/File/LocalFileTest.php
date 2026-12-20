<?php

/**
 * These tests should work regardless of $wgCapitalLinks
 * @todo Split tests into providers and test methods
 */

use MediaWiki\FileRepo\File\ArchivedFile;
use MediaWiki\FileRepo\File\File;
use MediaWiki\FileRepo\File\LocalFile;
use MediaWiki\FileRepo\File\OldLocalFile;
use MediaWiki\FileRepo\LocalRepo;
use MediaWiki\MainConfigNames;
use MediaWiki\Media\ImageHandler;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\Event\PageCreatedEvent;
use MediaWiki\Page\Event\PageLatestRevisionChangedEvent;
use MediaWiki\Tests\ExpectCallbackTrait;
use MediaWiki\Tests\Recentchanges\ChangeTrackingUpdateSpyTrait;
use MediaWiki\Tests\Search\SearchUpdateSpyTrait;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;
use PHPUnit\Framework\Assert;
use Wikimedia\ArrayUtils\ArrayUtils;
use Wikimedia\FileBackend\FSFileBackend;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\TestingAccessWrapper;

/**
 * @group Database
 */
class LocalFileTest extends MediaWikiIntegrationTestCase {
	use MockAuthorityTrait;
	use ChangeTrackingUpdateSpyTrait;
	use SearchUpdateSpyTrait;
	use ExpectCallbackTrait;

	private static function getDefaultInfo() {
		return [
			'name' => 'test',
			'directory' => '/testdir',
			'url' => '/testurl',
			'hashLevels' => 2,
			'transformVia404' => false,
			'backend' => new FSFileBackend( [
				'name' => 'local-backend',
				'wikiId' => WikiMap::getCurrentWikiId(),
				'containerPaths' => [
					'cont1' => "/testdir/local-backend/tempimages/cont1",
					'cont2' => "/testdir/local-backend/tempimages/cont2"
				]
			] )
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getHashPath
	 * @dataProvider provideGetHashPath
	 * @param string $expected
	 * @param bool $capitalLinks
	 * @param array $info
	 */
	public function testGetHashPath( $expected, $capitalLinks, array $info ) {
		$this->overrideConfigValue( MainConfigNames::CapitalLinks, $capitalLinks );
		$this->assertSame( $expected, ( new LocalRepo( $info + self::getDefaultInfo() ) )
			->newFile( 'test!' )->getHashPath() );
	}

	public static function provideGetHashPath() {
		return [
			[ '', true, [ 'hashLevels' => 0 ] ],
			[ 'a/a2/', true, [ 'hashLevels' => 2 ] ],
			[ 'c/c4/', false, [ 'initialCapital' => false ] ],
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getRel
	 * @dataProvider provideGetRel
	 * @param string $expected
	 * @param bool $capitalLinks
	 * @param array $info
	 */
	public function testGetRel( $expected, $capitalLinks, array $info ) {
		$this->overrideConfigValue( MainConfigNames::CapitalLinks, $capitalLinks );

		$this->assertSame( $expected, ( new LocalRepo( $info + self::getDefaultInfo() ) )
			->newFile( 'test!' )->getRel() );
	}

	public static function provideGetRel() {
		return [
			[ 'Test!', true, [ 'hashLevels' => 0 ] ],
			[ 'a/a2/Test!', true, [ 'hashLevels' => 2 ] ],
			[ 'c/c4/test!', false, [ 'initialCapital' => false ] ],
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getUrlRel
	 * @dataProvider provideGetUrlRel
	 * @param string $expected
	 * @param bool $capitalLinks
	 * @param array $info
	 */
	public function testGetUrlRel( $expected, $capitalLinks, array $info ) {
		$this->overrideConfigValue( MainConfigNames::CapitalLinks, $capitalLinks );

		$this->assertSame( $expected, ( new LocalRepo( $info + self::getDefaultInfo() ) )
			->newFile( 'test!' )->getUrlRel() );
	}

	public static function provideGetUrlRel() {
		return [
			[ 'Test%21', true, [ 'hashLevels' => 0 ] ],
			[ 'a/a2/Test%21', true, [ 'hashLevels' => 2 ] ],
			[ 'c/c4/test%21', false, [ 'initialCapital' => false ] ],
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getArchivePath
	 * @dataProvider provideGetArchivePath
	 * @param string $expected
	 * @param bool $capitalLinks
	 * @param array $info
	 * @param array $args
	 */
	public function testGetArchivePath( $expected, $capitalLinks, array $info, array $args ) {
		$this->overrideConfigValue( MainConfigNames::CapitalLinks, $capitalLinks );

		$this->assertSame( $expected, ( new LocalRepo( $info + self::getDefaultInfo() ) )
			->newFile( 'test!' )->getArchivePath( ...$args ) );
	}

	public static function provideGetArchivePath() {
		return [
			[ 'mwstore://local-backend/test-public/archive', true, [ 'hashLevels' => 0 ], [] ],
			[ 'mwstore://local-backend/test-public/archive/a/a2', true, [ 'hashLevels' => 2 ], [] ],
			[
				'mwstore://local-backend/test-public/archive/!',
				true, [ 'hashLevels' => 0 ], [ '!' ]
			], [
				'mwstore://local-backend/test-public/archive/a/a2/!',
				true, [ 'hashLevels' => 2 ], [ '!' ]
			],
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getThumbPath
	 * @dataProvider provideGetThumbPath
	 * @param string $expected
	 * @param bool $capitalLinks
	 * @param array $info
	 * @param array $args
	 */
	public function testGetThumbPath( $expected, $capitalLinks, array $info, array $args ) {
		$this->overrideConfigValue( MainConfigNames::CapitalLinks, $capitalLinks );

		$this->assertSame( $expected, ( new LocalRepo( $info + self::getDefaultInfo() ) )
			->newFile( 'test!' )->getThumbPath( ...$args ) );
	}

	public static function provideGetThumbPath() {
		return [
			[ 'mwstore://local-backend/test-thumb/Test!', true, [ 'hashLevels' => 0 ], [] ],
			[ 'mwstore://local-backend/test-thumb/a/a2/Test!', true, [ 'hashLevels' => 2 ], [] ],
			[
				'mwstore://local-backend/test-thumb/Test!/x',
				true, [ 'hashLevels' => 0 ], [ 'x' ]
			], [
				'mwstore://local-backend/test-thumb/a/a2/Test!/x',
				true, [ 'hashLevels' => 2 ], [ 'x' ]
			],
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getArchiveUrl
	 * @dataProvider provideGetArchiveUrl
	 * @param string $expected
	 * @param bool $capitalLinks
	 * @param array $info
	 * @param array $args
	 */
	public function testGetArchiveUrl( $expected, $capitalLinks, array $info, array $args ) {
		$this->overrideConfigValue( MainConfigNames::CapitalLinks, $capitalLinks );

		$this->assertSame( $expected, ( new LocalRepo( $info + self::getDefaultInfo() ) )
			->newFile( 'test!' )->getArchiveUrl( ...$args ) );
	}

	public static function provideGetArchiveUrl() {
		return [
			[ '/testurl/archive', true, [ 'hashLevels' => 0 ], [] ],
			[ '/testurl/archive/a/a2', true, [ 'hashLevels' => 2 ], [] ],
			[ '/testurl/archive/%21', true, [ 'hashLevels' => 0 ], [ '!' ] ],
			[ '/testurl/archive/a/a2/%21', true, [ 'hashLevels' => 2 ], [ '!' ] ],
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getThumbUrl
	 * @dataProvider provideGetThumbUrl
	 * @param string $expected
	 * @param bool $capitalLinks
	 * @param array $info
	 * @param array $args
	 */
	public function testGetThumbUrl( $expected, $capitalLinks, array $info, array $args ) {
		$this->overrideConfigValue( MainConfigNames::CapitalLinks, $capitalLinks );

		$this->assertSame( $expected, ( new LocalRepo( $info + self::getDefaultInfo() ) )
			->newFile( 'test!' )->getThumbUrl( ...$args ) );
	}

	public static function provideGetThumbUrl() {
		return [
			[ '/testurl/thumb/Test%21', true, [ 'hashLevels' => 0 ], [] ],
			[ '/testurl/thumb/a/a2/Test%21', true, [ 'hashLevels' => 2 ], [] ],
			[ '/testurl/thumb/Test%21/x', true, [ 'hashLevels' => 0 ], [ 'x' ] ],
			[ '/testurl/thumb/a/a2/Test%21/x', true, [ 'hashLevels' => 2 ], [ 'x' ] ],
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getArchiveVirtualUrl
	 * @dataProvider provideGetArchiveVirtualUrl
	 * @param string $expected
	 * @param bool $capitalLinks
	 * @param array $info
	 * @param array $args
	 */
	public function testGetArchiveVirtualUrl(
		$expected, $capitalLinks, array $info, array $args
	) {
		$this->overrideConfigValue( MainConfigNames::CapitalLinks, $capitalLinks );

		$this->assertSame( $expected, ( new LocalRepo( $info + self::getDefaultInfo() ) )
			->newFile( 'test!' )->getArchiveVirtualUrl( ...$args ) );
	}

	public static function provideGetArchiveVirtualUrl() {
		return [
			[ 'mwrepo://test/public/archive', true, [ 'hashLevels' => 0 ], [] ],
			[ 'mwrepo://test/public/archive/a/a2', true, [ 'hashLevels' => 2 ], [] ],
			[ 'mwrepo://test/public/archive/%21', true, [ 'hashLevels' => 0 ], [ '!' ] ],
			[ 'mwrepo://test/public/archive/a/a2/%21', true, [ 'hashLevels' => 2 ], [ '!' ] ],
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getThumbVirtualUrl
	 * @dataProvider provideGetThumbVirtualUrl
	 * @param string $expected
	 * @param bool $capitalLinks
	 * @param array $info
	 * @param array $args
	 */
	public function testGetThumbVirtualUrl( $expected, $capitalLinks, array $info, array $args ) {
		$this->overrideConfigValue( MainConfigNames::CapitalLinks, $capitalLinks );

		$this->assertSame( $expected, ( new LocalRepo( $info + self::getDefaultInfo() ) )
			->newFile( 'test!' )->getThumbVirtualUrl( ...$args ) );
	}

	public static function provideGetThumbVirtualUrl() {
		return [
			[ 'mwrepo://test/thumb/Test%21', true, [ 'hashLevels' => 0 ], [] ],
			[ 'mwrepo://test/thumb/a/a2/Test%21', true, [ 'hashLevels' => 2 ], [] ],
			[ 'mwrepo://test/thumb/Test%21/%21', true, [ 'hashLevels' => 0 ], [ '!' ] ],
			[ 'mwrepo://test/thumb/a/a2/Test%21/%21', true, [ 'hashLevels' => 2 ], [ '!' ] ],
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getUrl
	 * @dataProvider provideGetUrl
	 * @param string $expected
	 * @param bool $capitalLinks
	 * @param array $info
	 */
	public function testGetUrl( $expected, $capitalLinks, array $info ) {
		$this->overrideConfigValue( MainConfigNames::CapitalLinks, $capitalLinks );

		$this->assertSame( $expected, ( new LocalRepo( $info + self::getDefaultInfo() ) )
			->newFile( 'test!' )->getUrl() );
	}

	public static function provideGetUrl() {
		return [
			[ '/testurl/Test%21', true, [ 'hashLevels' => 0 ] ],
			[ '/testurl/a/a2/Test%21', true, [ 'hashLevels' => 2 ] ],
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\LocalFile::getUploader
	 */
	public function testGetUploaderForNonExistingFile() {
		$file = ( new LocalRepo( self::getDefaultInfo() ) )->newFile( 'test!' );
		$this->assertNull( $file->getUploader() );
	}

	public static function providePermissionChecks() {
		yield 'Deleted, RAW' => [
			'performerMock' => 'without',
			'audience' => File::RAW,
			'deleted' => File::DELETED_USER | File::DELETED_COMMENT,
			'expected' => true,
		];
		yield 'No permission, not deleted' => [
			'performerMock' => 'without',
			'audience' => File::FOR_THIS_USER,
			'deleted' => 0,
			'expected' => true,
		];
		yield 'No permission, deleted' => [
			'performerMock' => 'without',
			'audience' => File::FOR_THIS_USER,
			'deleted' => File::DELETED_USER | File::DELETED_COMMENT,
			'expected' => false,
		];
		yield 'Not deleted, public' => [
			'performerMock' => 'with',
			'audience' => File::FOR_PUBLIC,
			'deleted' => 0,
			'expected' => true,
		];
		yield 'Deleted, public' => [
			'performerMock' => 'with',
			'audience' => File::FOR_PUBLIC,
			'deleted' => File::DELETED_USER | File::DELETED_COMMENT,
			'expected' => false,
		];
		yield 'With permission, deleted' => [
			'performerMock' => 'with',
			'audience' => File::FOR_THIS_USER,
			'deleted' => File::DELETED_USER | File::DELETED_COMMENT,
			'expected' => true,
		];
	}

	private function getOldLocalFileWithDeletion(
		UserIdentity $uploader,
		int $deletedFlags
	): OldLocalFile {
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'oldimage' )
			->row( [
				'oi_name' => 'Random-11m.png',
				'oi_archive_name' => 'Random-11m.png',
				'oi_size' => 10816824,
				'oi_width' => 1000,
				'oi_height' => 1800,
				'oi_metadata' => '',
				'oi_bits' => 16,
				'oi_media_type' => 'BITMAP',
				'oi_major_mime' => 'image',
				'oi_minor_mime' => 'png',
				'oi_description_id' => $this->getServiceContainer()
					->getCommentStore()
					->createComment( $this->getDb(), 'comment' )->id,
				'oi_actor' => $this->getServiceContainer()
					->getActorStore()
					->acquireActorId( $uploader, $this->getDb() ),
				'oi_timestamp' => $this->getDb()->timestamp( '20201105235242' ),
				'oi_sha1' => 'sy02psim0bgdh0jt4vdltuzoh7j80ru',
				'oi_deleted' => $deletedFlags,
			] )
			->caller( __METHOD__ )
			->execute();
		$file = OldLocalFile::newFromTitle(
			Title::makeTitle( NS_FILE, 'Random-11m.png' ),
			$this->getServiceContainer()->getRepoGroup()->getLocalRepo(),
			'20201105235242'
		);
		$this->assertInstanceOf( File::class, $file, 'Created a test file' );
		return $file;
	}

	private function getArchivedFileWithDeletion(
		UserIdentity $uploader,
		int $deletedFlags
	): ArchivedFile {
		return ArchivedFile::newFromRow( (object)[
				'fa_id' => 1,
				'fa_storage_group' => 'test',
				'fa_storage_key' => 'bla',
				'fa_name' => 'Random-11m.png',
				'fa_archive_name' => 'Random-11m.png',
				'fa_size' => 10816824,
				'fa_width' => 1000,
				'fa_height' => 1800,
				'fa_metadata' => '',
				'fa_bits' => 16,
				'fa_media_type' => 'BITMAP',
				'fa_major_mime' => 'image',
				'fa_minor_mime' => 'png',
				'fa_description_id' => $this->getServiceContainer()
					->getCommentStore()
					->createComment( $this->getDb(), 'comment' )->id,
				'fa_actor' => $this->getServiceContainer()
					->getActorStore()
					->acquireActorId( $uploader, $this->getDb() ),
				'fa_user' => $uploader->getId(),
				'fa_user_text' => $uploader->getName(),
				'fa_timestamp' => $this->getDb()->timestamp( '20201105235242' ),
				'fa_sha1' => 'sy02psim0bgdh0jt4vdltuzoh7j80ru',
				'fa_deleted' => $deletedFlags,
			]
		);
	}

	/**
	 * @dataProvider providePermissionChecks
	 * @covers \MediaWiki\FileRepo\File\LocalFile::getUploader
	 */
	public function testGetUploader(
		string $performerMock,
		int $audience,
		int $deleted,
		bool $expected
	) {
		$performer = $performerMock === 'with'
			? $this->mockRegisteredAuthorityWithPermissions( [ 'deletedhistory', 'deletedtext' ] )
			: $this->mockRegisteredAuthorityWithoutPermissions( [ 'deletedhistory', 'deletedtext' ] );
		$file = $this->getOldLocalFileWithDeletion( $performer->getUser(), $deleted );
		if ( $expected ) {
			$this->assertTrue( $performer->getUser()->equals( $file->getUploader( $audience, $performer ) ) );
		} else {
			$this->assertNull( $file->getUploader( $audience, $performer ) );
		}
	}

	/**
	 * @dataProvider providePermissionChecks
	 * @covers \MediaWiki\FileRepo\File\ArchivedFile::getDescription
	 */
	public function testGetDescription(
		string $performerMock,
		int $audience,
		int $deleted,
		bool $expected
	) {
		$performer = $performerMock === 'with'
			? $this->mockRegisteredAuthorityWithPermissions( [ 'deletedhistory', 'deletedtext' ] )
			: $this->mockRegisteredAuthorityWithoutPermissions( [ 'deletedhistory', 'deletedtext' ] );
		$file = $this->getArchivedFileWithDeletion( $performer->getUser(), $deleted );
		if ( $expected ) {
			$this->assertSame( 'comment', $file->getDescription( $audience, $performer ) );
		} else {
			$this->assertSame( '', $file->getDescription( $audience, $performer ) );
		}
	}

	/**
	 * @dataProvider providePermissionChecks
	 * @covers \MediaWiki\FileRepo\File\ArchivedFile::getUploader
	 */
	public function testArchivedGetUploader(
		string $performerMock,
		int $audience,
		int $deleted,
		bool $expected
	) {
		$performer = $performerMock === 'with'
			? $this->mockRegisteredAuthorityWithPermissions( [ 'deletedhistory', 'deletedtext' ] )
			: $this->mockRegisteredAuthorityWithoutPermissions( [ 'deletedhistory', 'deletedtext' ] );
		$file = $this->getArchivedFileWithDeletion( $performer->getUser(), $deleted );
		if ( $expected ) {
			$this->assertTrue( $performer->getUser()->equals( $file->getUploader( $audience, $performer ) ) );
		} else {
			$this->assertNull( $file->getUploader( $audience, $performer ) );
		}
	}

	/**
	 * @dataProvider providePermissionChecks
	 * @covers \MediaWiki\FileRepo\File\LocalFile::getDescription
	 */
	public function testArchivedGetDescription(
		string $performerMock,
		int $audience,
		int $deleted,
		bool $expected
	) {
		$performer = $performerMock === 'with'
			? $this->mockRegisteredAuthorityWithPermissions( [ 'deletedhistory', 'deletedtext' ] )
			: $this->mockRegisteredAuthorityWithoutPermissions( [ 'deletedhistory', 'deletedtext' ] );
		$file = $this->getOldLocalFileWithDeletion( $performer->getUser(), $deleted );
		if ( $expected ) {
			$this->assertSame( 'comment', $file->getDescription( $audience, $performer ) );
		} else {
			$this->assertSame( '', $file->getDescription( $audience, $performer ) );
		}
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::getDescriptionShortUrl
	 */
	public function testDescriptionShortUrlForNonExistingFile() {
		$file = ( new LocalRepo( self::getDefaultInfo() ) )->newFile( 'test!' );
		$this->assertNull( $file->getDescriptionShortUrl() );
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\LocalFile::getDescriptionText
	 */
	public function testDescriptionText_NonExisting() {
		$file = ( new LocalRepo( self::getDefaultInfo() ) )->newFile( 'test!' );
		$lang = MediaWikiServices::getInstance()->getLanguageFactory()->getLanguage( 'en' );
		$this->assertFalse( $file->getDescriptionText( $lang ) );
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\LocalFile::getDescriptionText
	 */
	public function testDescriptionText_Existing() {
		$this->assertTrue( $this->editPage(
			__METHOD__,
			'TEST CONTENT',
			'',
			NS_FILE
		)->isOK() );
		$file = ( new LocalRepo( self::getDefaultInfo() ) )->newFile( __METHOD__ );
		$lang = MediaWikiServices::getInstance()->getLanguageFactory()->getLanguage( 'en' );
		$this->assertStringContainsString( 'TEST CONTENT', $file->getDescriptionText( $lang ) );
	}

	public static function provideLoadFromDBAndCache() {
		return [
			'legacy' => [
				'a:6:{s:10:"frameCount";i:0;s:9:"loopCount";i:1;s:8:"duration";d:0;s:8:"bitDepth";i:16;s:9:"colorType";s:10:"truecolour";s:8:"metadata";a:2:{s:8:"DateTime";s:19:"2019:07:30 13:52:32";s:15:"_MW_PNG_VERSION";i:1;}}',
				[],
				false,
			],
			'json' => [
				'{"data":{"frameCount":0,"loopCount":1,"duration":0,"bitDepth":16,"colorType":"truecolour","metadata":{"DateTime":"2019:07:30 13:52:32","_MW_PNG_VERSION":1}}}',
				[],
				false,
			],
			'json with blobs' => [
				'{"blobs":{"colorType":"__BLOB0__"},"data":{"frameCount":0,"loopCount":1,"duration":0,"bitDepth":16,"metadata":{"DateTime":"2019:07:30 13:52:32","_MW_PNG_VERSION":1}}}',
				[ '"truecolour"' ],
				false,
			],
			'large (>100KB triggers uncached case)' => [
				'{"data":{"large":"' . str_repeat( 'x', 102401 ) . '","frameCount":0,"loopCount":1,"duration":0,"bitDepth":16,"colorType":"truecolour","metadata":{"DateTime":"2019:07:30 13:52:32","_MW_PNG_VERSION":1}}}',
				[],
				102401,
			],
			'large json blob' => [
				'{"blobs":{"large":"__BLOB0__"},"data":{"frameCount":0,"loopCount":1,"duration":0,"bitDepth":16,"colorType":"truecolour","metadata":{"DateTime":"2019:07:30 13:52:32","_MW_PNG_VERSION":1}}}',
				[ '"' . str_repeat( 'x', 102401 ) . '"' ],
				102401,
			],
		];
	}

	/**
	 * Test loadFromDB() and loadFromCache() and helpers
	 *
	 * @dataProvider provideLoadFromDBAndCache
	 * @covers \MediaWiki\FileRepo\File\File
	 * @covers \MediaWiki\FileRepo\File\LocalFile
	 * @param string $meta
	 * @param array $blobs Metadata blob values
	 * @param int|false $largeItemSize The size of the "large" metadata item,
	 *   or false if there will be no such item.
	 */
	public function testLoadFromDBAndCache( $meta, $blobs, $largeItemSize ) {
		$services = $this->getServiceContainer();
		$dbw = $this->getDb();
		$norm = $services->getActorNormalization();
		$user = $this->getTestSysop()->getUserIdentity();
		$actorId = $norm->acquireActorId( $user, $dbw );
		$comment = $services->getCommentStore()->createComment( $dbw, 'comment' );
		$title = Title::makeTitle( NS_FILE, 'Random-11m.png' );

		if ( $blobs ) {
			$blobStore = $services->getBlobStore();
			foreach ( $blobs as $i => $value ) {
				$address = $blobStore->storeBlob( $value );
				$meta = str_replace( "__BLOB{$i}__", $address, $meta );
			}
		}

		// The provided metadata strings should all unserialize to this
		$expectedMetaArray = [
			'frameCount' => 0,
			'loopCount' => 1,
			'duration' => 0.0,
			'bitDepth' => 16,
			'colorType' => 'truecolour',
			'metadata' => [
				'DateTime' => '2019:07:30 13:52:32',
				'_MW_PNG_VERSION' => 1,
			],
		];
		if ( $largeItemSize ) {
			$expectedMetaArray['large'] = str_repeat( 'x', $largeItemSize );
		}
		$expectedProps = [
			'name' => 'Random-11m.png',
			'size' => 10816824,
			'width' => 1000,
			'height' => 1800,
			'metadata' => $expectedMetaArray,
			'bits' => 16,
			'media_type' => 'BITMAP',
			'mime' => 'image/png',
			'timestamp' => '20201105235242',
			'sha1' => 'sy02psim0bgdh0jt4vdltuzoh7j80ru'
		];

		$dbw->newInsertQueryBuilder()
			->insertInto( 'image' )
			->row( [
				'img_name' => 'Random-11m.png',
				'img_size' => 10816824,
				'img_width' => 1000,
				'img_height' => 1800,
				'img_metadata' => $dbw->encodeBlob( $meta ),
				'img_bits' => 16,
				'img_media_type' => 'BITMAP',
				'img_major_mime' => 'image',
				'img_minor_mime' => 'png',
				'img_description_id' => $comment->id,
				'img_actor' => $actorId,
				'img_timestamp' => $dbw->timestamp( '20201105235242' ),
				'img_sha1' => 'sy02psim0bgdh0jt4vdltuzoh7j80ru',
			] )
			->caller( __METHOD__ )
			->execute();
		$repo = $services->getRepoGroup()->getLocalRepo();
		$file = $repo->findFile( $title );

		$this->assertFileProperties( $expectedProps, $file );
		$this->assertSame( 'truecolour', $file->getMetadataItem( 'colorType' ) );
		$this->assertSame(
			[ 'loopCount' => 1, 'bitDepth' => 16 ],
			$file->getMetadataItems( [ 'loopCount', 'bitDepth', 'nonexistent' ] )
		);
		$this->assertSame( 'comment', $file->getDescription() );
		$this->assertTrue( $user->equals( $file->getUploader() ) );

		// Test cache by corrupting DB
		// Don't wipe img_metadata though since that will be loaded by loadExtraFromDB()
		$dbw->newUpdateQueryBuilder()
			->update( 'image' )
			->set( [ 'img_size' => 0 ] )
			->where( [ 'img_name' => 'Random-11m.png' ] )
			->caller( __METHOD__ )->execute();
		$file = LocalFile::newFromTitle( $title, $repo );

		$this->assertFileProperties( $expectedProps, $file );
		$this->assertSame( 'truecolour', $file->getMetadataItem( 'colorType' ) );
		$this->assertSame(
			[ 'loopCount' => 1, 'bitDepth' => 16 ],
			$file->getMetadataItems( [ 'loopCount', 'bitDepth', 'nonexistent' ] )
		);
		$this->assertSame( 'comment', $file->getDescription() );
		$this->assertTrue( $user->equals( $file->getUploader() ) );

		// Make sure we were actually hitting the WAN cache
		$dbw->newDeleteQueryBuilder()
			->deleteFrom( 'image' )
			->where( [ 'img_name' => 'Random-11m.png' ] )
			->caller( __METHOD__ )->execute();
		$file->invalidateCache();
		$file = LocalFile::newFromTitle( $title, $repo );
		$this->assertSame( false, $file->exists() );
	}

	private function assertFileProperties( $expectedProps, $file ) {
		// Compare metadata without ordering
		if ( isset( $expectedProps['metadata'] ) ) {
			$this->assertArrayEquals( $expectedProps['metadata'], $file->getMetadataArray() );
		}

		// Filter out unsupported expected properties
		$expectedProps = array_intersect_key(
			$expectedProps,
			array_fill_keys( [
				'name', 'size', 'width', 'height',
				'bits', 'media_type', 'mime', 'timestamp', 'sha1'
			], true )
		);

		// Compare the other properties
		$actualProps = [
			'name' => $file->getName(),
			'size' => $file->getSize(),
			'width' => $file->getWidth(),
			'height' => $file->getHeight(),
			'bits' => $file->getBitDepth(),
			'media_type' => $file->getMediaType(),
			'mime' => $file->getMimeType(),
			'timestamp' => $file->getTimestamp(),
			'sha1' => $file->getSha1()
		];
		$actualProps = array_intersect_key( $actualProps, $expectedProps );
		$this->assertArrayEquals( $expectedProps, $actualProps, false, true );
	}

	public static function provideLegacyMetadataRoundTrip() {
		return [
			[ '0' ],
			[ '-1' ],
			[ '' ]
		];
	}

	/**
	 * Test the legacy function LocalFile::getMetadata()
	 * @dataProvider provideLegacyMetadataRoundTrip
	 * @covers \MediaWiki\FileRepo\File\LocalFile
	 */
	public function testLegacyMetadataRoundTrip( $meta ) {
		$file = new class( $meta ) extends LocalFile {
			public function __construct( $meta ) {
				$repo = MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo();
				parent::__construct(
					Title::makeTitle( NS_FILE, 'TestLegacyMetadataRoundTrip' ),
					$repo );
				$this->loadMetadataFromString( $meta );
				$this->dataLoaded = true;
			}
		};
		$this->expectDeprecationAndContinue( "/LocalFile::getMetadata was deprecated in MediaWiki 1\.37/" );
		$this->assertSame( $meta, $file->getMetadata() );
	}

	/**
	 * Base file properties for recordUpload3() tests, keyed by file name.
	 *
	 * @return array
	 */
	private static function getTestFileProps() {
		return [
			'test.jpg' => [
				'width' => 20,
				'height' => 20,
				'bits' => 8,
				'metadata' => [
					'ImageDescription' => 'Test file',
					'XResolution' => '72/1',
					'YResolution' => '72/1',
					'ResolutionUnit' => 2,
					'YCbCrPositioning' => 1,
					'JPEGFileComment' => [
						'Created with GIMP',
					],
					'MEDIAWIKI_EXIF_VERSION' => 2,
				],
				'fileExists' => true,
				'size' => 437,
				'file-mime' => 'image/jpeg',
				'major_mime' => 'image',
				'minor_mime' => 'jpeg',
				'mime' => 'image/jpeg',
				'sha1' => '620ezvucfyia1mltnavzpqg9gmai2gf',
				'media_type' => 'BITMAP',
			],
			'large-text.pdf' => [
				'width' => 1275,
				'height' => 1650,
				'fileExists' => true,
				'size' => 10598657,
				'file-mime' => 'application/pdf',
				'major_mime' => 'application',
				'minor_mime' => 'pdf',
				'mime' => 'application/pdf',
				'sha1' => '1o3l1yqjue2diq07grnnyq9kyapfpor',
				'bits' => 0,
				'media_type' => 'OFFICE',
				'metadata' => [
					'Pages' => '6',
					'text' => [
						'Page 1 text .................................',
						'Page 2 text .................................',
						'Page 3 text .................................',
						'Page 4 text .................................',
						'Page 5 text .................................',
						'Page 6 text .................................',
					]
				]
			],
			'no-text.pdf' => [
				'width' => 1275,
				'height' => 1650,
				'fileExists' => true,
				'size' => 10598657,
				'file-mime' => 'application/pdf',
				'major_mime' => 'application',
				'minor_mime' => 'pdf',
				'mime' => 'application/pdf',
				'sha1' => '1o3l1yqjue2diq07grnnyq9kyapfpor',
				'bits' => 0,
				'media_type' => 'OFFICE',
				'metadata' => [
					'Pages' => '6',
				]
			]
		];
	}

	public static function provideRecordUpload3() {
		$configurations = [
			[],
			[ 'useJsonMetadata' => true ],
			[
				'useJsonMetadata' => true,
				'useSplitMetadata' => true,
				'splitMetadataThreshold' => 50
			]
		];
		return ArrayUtils::cartesianProduct( self::getTestFileProps(), $configurations );
	}

	private function getMockPdfHandler() {
		return new class extends ImageHandler {
			public function doTransform( $image, $dstPath, $dstUrl, $params, $flags = 0 ) {
			}

			public function useSplitMetadata() {
				return true;
			}
		};
	}

	/**
	 * Test recordUpload3() and confirm that file properties are reflected back
	 * after loading the new file from the DB.
	 *
	 * @covers \MediaWiki\FileRepo\File\LocalFile
	 * @dataProvider provideRecordUpload3
	 * @param array $props File properties
	 * @param array $conf LocalRepo configuration overrides
	 */
	public function testRecordUpload3( $props, $conf ) {
		$repo = new LocalRepo(
			[
				'class' => LocalRepo::class,
				'name' => 'test',
				'backend' => new FSFileBackend( [
					'name' => 'test-backend',
					'wikiId' => WikiMap::getCurrentWikiId(),
					'basePath' => '/nonexistent'
				] )
			] + $conf
		);
		$title = Title::makeTitle( NS_FILE, 'Test.jpg' );
		$file = new LocalFile( $title, $repo );

		if ( $props['mime'] === 'application/pdf' ) {
			TestingAccessWrapper::newFromObject( $file )->handler = $this->getMockPdfHandler();
		}

		$status = $file->recordUpload3(
			'oldver',
			'comment',
			'page text',
			$this->getTestSysop()->getUser(),
			$props
		);
		$this->assertStatusGood( $status );
		// Check properties of the same object immediately after upload
		$this->assertFileProperties( $props, $file );
		// Check round-trip through the DB
		$file = new LocalFile( $title, $repo );
		$this->assertFileProperties( $props, $file );
	}

	/**
	 * Serialize twice, get same output.
	 *
	 * Test to guard against recurrence of double write losing blob
	 * address references of splitMetadata (phab:T420341).
	 *
	 * @covers \MediaWiki\FileRepo\File\LocalFile::getMetadataForDb
	 */
	public function testGetMetadataForDbIsIdempotent() {
		$repo = new LocalRepo( [
			'class' => LocalRepo::class,
			'name' => 'test',
			'useJsonMetadata' => true,
			'useSplitMetadata' => true,
			'splitMetadataThreshold' => 50,
			'backend' => new FSFileBackend( [
				'name' => 'test-backend',
				'wikiId' => WikiMap::getCurrentWikiId(),
				'basePath' => '/nonexistent'
			] )
		] );
		$file = new LocalFile( Title::makeTitle( NS_FILE, 'Test.pdf' ), $repo );
		$wrapper = TestingAccessWrapper::newFromObject( $file );
		$wrapper->handler = $this->getMockPdfHandler();
		$wrapper->metadataArray = [
			'Pages' => '6',
			// Keeps metadata over threshold once "text" split out
			'padding' => str_repeat( 'x', 40 ),
			'text' => [ str_repeat( 'Page text. ', 20 ) ],
		];
		$wrapper->dataLoaded = true;
		$wrapper->extraDataLoaded = true;

		$dbw = $this->getDb();
		$first = $dbw->decodeBlob( $file->getMetadataForDb( $dbw ) );
		$second = $dbw->decodeBlob( $file->getMetadataForDb( $dbw ) );

		// No split, no address to lose, nothing proven
		$this->assertArrayHasKey( 'text', json_decode( $first, true )['blobs'] ?? [] );
		$this->assertSame( $first, $second );
	}

	/**
	 * recordUpload3() serializes once per schema. filerevision ended up without
	 * the blob addresses image got (T420341).
	 *
	 * This is a more specific testcase of testGetMetadataForDbIsIdempotent to make
	 * clear the connection with the schema migration behavior.
	 * When this is removed, testGetMetadataForDbIsIdempotent will guard for the future.
	 *
	 * @covers \MediaWiki\FileRepo\File\LocalFile::recordUpload3
	 */
	public function testRecordUpload3SplitMetadataWriteBoth() {
		$this->overrideConfigValue(
			MainConfigNames::FileSchemaMigrationStage,
			SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_NEW
		);

		$props = self::getTestFileProps()['large-text.pdf'];
		// Keeps metadata over splitMetadata threshold once "text" split out
		$props['metadata']['padding'] = str_repeat( 'x', 40 );

		$repo = new LocalRepo( [
			'class' => LocalRepo::class,
			'name' => 'test',
			'useJsonMetadata' => true,
			'useSplitMetadata' => true,
			'splitMetadataThreshold' => 50,
			'backend' => new FSFileBackend( [
				'name' => 'test-backend',
				'wikiId' => WikiMap::getCurrentWikiId(),
				'basePath' => '/nonexistent'
			] )
		] );
		$title = Title::makeTitle( NS_FILE, 'Test.pdf' );
		$file = new LocalFile( $title, $repo );
		TestingAccessWrapper::newFromObject( $file )->handler = $this->getMockPdfHandler();

		$status = $file->recordUpload3(
			'oldver',
			'comment',
			'page text',
			$this->getTestSysop()->getUser(),
			$props
		);
		$this->assertStatusGood( $status );

		$dbw = $this->getDb();
		foreach ( [ 'img_metadata' => 'image', 'fr_metadata' => 'filerevision' ] as $field => $table ) {
			$row = $dbw->newSelectQueryBuilder()
				->select( $field )
				->from( $table )
				->caller( __METHOD__ )->fetchField();
			$envelope = json_decode( $dbw->decodeBlob( $row ), true );
			$this->assertArrayHasKey( 'text', $envelope['blobs'] ?? [],
				"$field lost the BlobStore address for the split item" );
		}

		// Still readable through the file object
		$file = new LocalFile( $title, $repo );
		$this->assertSame( $props['metadata']['text'], $file->getMetadataItem( 'text' ) );
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\LocalFile
	 */
	public function testUpload() {
		$repo = $this->getLocalRepoForUpload();
		$title = Title::makeTitle( NS_FILE, 'Test.jpg' );
		$file = new LocalFile( $title, $repo );
		$path = __DIR__ . '/../../../data/media/test.jpg';
		$status = $file->upload(
			$path,
			'comment',
			'page text',
			0,
			false,
			false,
			$this->getTestUser()->getUser()
		);
		$this->assertStatusGood( $status );

		// Test reupload
		$file = new LocalFile( $title, $repo );
		$path = __DIR__ . '/../../../data/media/jpeg-xmp-nullchar.jpg';
		$status = $file->upload(
			$path,
			'comment',
			'page text',
			0,
			false,
			false,
			$this->getTestUser()->getUser()
		);
		$this->assertStatusGood( $status );
	}

	public static function provideMoveOntoDeletedFile() {
		foreach ( [
			'write both, read old' => SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_OLD,
			'write both, read new' => SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_NEW,
			'new' => SCHEMA_COMPAT_NEW,
		] as $stageName => $stage ) {
			yield "deleted, $stageName" => [ $stage, false ];
			yield "suppressed, $stageName" => [ $stage, true ];
		}
	}

	/**
	 * @dataProvider provideMoveOntoDeletedFile
	 * @covers \MediaWiki\FileRepo\File\LocalFileMoveBatch
	 */
	public function testMoveOntoDeletedFile( int $migrationStage, bool $suppress ) {
		$this->overrideConfigValue( MainConfigNames::FileSchemaMigrationStage, $migrationStage );
		$repo = $this->getLocalRepoForUpload();
		$user = $this->getTestUser()->getUser();
		$sourceTitle = Title::makeTitle( NS_FILE, 'Source.png' );
		$targetTitle = Title::makeTitle( NS_FILE, 'Target.png' );

		$source = new LocalFile( $sourceTitle, $repo );
		$this->assertStatusGood( $source->upload(
			__DIR__ . '/../../../data/media/greyscale-png.png', 'comment', 'page text', 0, false, false, $user
		) );
		$target = new LocalFile( $targetTitle, $repo );
		$this->assertStatusGood( $target->upload(
			__DIR__ . '/../../../data/media/1bit-png.png', 'comment', 'page text', 0, false, false, $user
		) );
		$this->assertStatusGood( $target->deleteFile( 'reason', $user, $suppress ) );

		$source = new LocalFile( $sourceTitle, $repo );
		$sourceSha1 = $source->getSha1();
		$this->assertStatusGood( $source->move( $targetTitle ) );

		$rows = iterator_to_array( $this->getDb()->newSelectQueryBuilder()
			->select( [ 'file_deleted', 'fr_sha1' ] )
			->from( 'file' )
			->join( 'filerevision', null, 'file_latest = fr_id' )
			->where( [ 'file_name' => 'Target.png' ] )
			->caller( __METHOD__ )->fetchResultSet() );
		$this->assertCount( 1, $rows );
		$this->assertSame( 0, (int)$rows[0]->file_deleted );
		$this->assertSame( $sourceSha1, $rows[0]->fr_sha1 );

		// The file was moved, not copied
		$this->assertFalse( $repo->fileExists( ( new LocalFile( $sourceTitle, $repo ) )->getPath() ) );
		$this->assertTrue( $repo->fileExists( ( new LocalFile( $targetTitle, $repo ) )->getPath() ) );
	}

	public static function provideDeleteFileArchivesAllVersions() {
		yield 'old' => [ SCHEMA_COMPAT_OLD ];
		yield 'write both, read new' => [ SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_NEW ];
		yield 'new' => [ SCHEMA_COMPAT_NEW ];
	}

	/**
	 * @dataProvider provideDeleteFileArchivesAllVersions
	 * @covers \MediaWiki\FileRepo\File\LocalFileDeleteBatch
	 */
	public function testDeleteFileArchivesAllVersions( int $migrationStage ) {
		$this->overrideConfigValue( MainConfigNames::FileSchemaMigrationStage, $migrationStage );
		$repo = $this->getLocalRepoForUpload();
		$title = Title::makeTitle( NS_FILE, 'Test.png' );
		$user = $this->getTestUser()->getUser();
		foreach ( [ 'greyscale-png.png', '1bit-png.png' ] as $src ) {
			$file = new LocalFile( $title, $repo );
			$status = $file->upload(
				__DIR__ . "/../../../data/media/$src", 'comment', 'page text', 0, false, false, $user
			);
			$this->assertStatusGood( $status );
		}
		$currentSha1 = $file->getSha1();

		$file = new LocalFile( $title, $repo );
		$this->assertStatusGood( $file->deleteFile( 'reason', $user ) );

		$rows = iterator_to_array( $this->getDb()->newSelectQueryBuilder()
			->select( [ 'fa_archive_name', 'fa_sha1', 'fa_media_type', 'fa_major_mime', 'fa_minor_mime' ] )
			->from( 'filearchive' )
			->where( [ 'fa_name' => 'Test.png' ] )
			->orderBy( 'fa_timestamp' )
			->caller( __METHOD__ )->fetchResultSet() );
		$this->assertCount( 2, $rows );
		$this->assertNotNull( $rows[0]->fa_archive_name );
		$this->assertNull( $rows[1]->fa_archive_name, 'current version is archived' );
		$this->assertSame( $currentSha1, $rows[1]->fa_sha1 );
		$this->assertSame( 'BITMAP', $rows[1]->fa_media_type );
		$this->assertSame( 'image', $rows[1]->fa_major_mime );
		$this->assertSame( 'png', $rows[1]->fa_minor_mime );
	}

	public static function provideFileTypeFollowsCurrentVersion() {
		foreach ( [
			'write both, read old' => SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_OLD,
			'write both, read new' => SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_NEW,
			'new' => SCHEMA_COMPAT_NEW,
		] as $stageName => $stage ) {
			yield "reupload, $stageName" => [ $stage, false ];
			yield "upload over deleted file, $stageName" => [ $stage, true ];
		}
	}

	/**
	 * @dataProvider provideFileTypeFollowsCurrentVersion
	 * @covers \MediaWiki\FileRepo\File\LocalFile::recordUpload3
	 */
	public function testFileTypeFollowsCurrentVersion( int $migrationStage, bool $deleteFirst ) {
		$this->overrideConfigValue( MainConfigNames::FileSchemaMigrationStage, $migrationStage );
		$repo = $this->getLocalRepoForUpload();
		$title = Title::makeTitle( NS_FILE, 'Test.png' );
		$user = $this->getTestUser()->getUser();

		$file = new LocalFile( $title, $repo );
		$this->assertStatusGood( $file->upload(
			__DIR__ . '/../../../data/media/greyscale-png.png', 'comment', 'page text', 0, false, false, $user
		) );
		if ( $deleteFirst ) {
			$this->assertStatusGood( $file->deleteFile( 'reason', $user ) );
			$file = new LocalFile( $title, $repo );
		}
		// Reuse the object, so a type id cached by the first upload would be reused
		$this->assertStatusGood( $file->upload(
			__DIR__ . '/../../../data/media/test.jpg', 'comment', 'page text', 0, false, false, $user
		) );

		$row = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'ft_media_type', 'ft_major_mime', 'ft_minor_mime' ] )
			->from( 'file' )
			->join( 'filetypes', null, 'file_type = ft_id' )
			->where( [ 'file_name' => 'Test.png' ] )
			->caller( __METHOD__ )->fetchRow();
		$this->assertSame(
			[ 'BITMAP', 'image', 'jpeg' ],
			[ $row->ft_media_type, $row->ft_major_mime, $row->ft_minor_mime ]
		);
		$this->assertSame( 'image/jpeg', ( new LocalFile( $title, $repo ) )->getMimeType() );
	}

	public static function provideRestoreSetsFileTypeOfCurrentVersion() {
		$stages = [
			'write both, read old' => SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_OLD,
			'write both, read new' => SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_NEW,
			'new' => SCHEMA_COMPAT_NEW,
		];
		// T430442: history split. Only while reading old, as reading new archives
		// old versions with the type of the file.
		yield 'restore only the old version, write both, read old' => [
			SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_OLD,
			SCHEMA_COMPAT_WRITE_BOTH | SCHEMA_COMPAT_READ_OLD,
			true
		];
		foreach ( $stages as $stageName => $stage ) {
			if ( $stage & SCHEMA_COMPAT_WRITE_OLD ) {
				// Restore creates the file row
				yield "deleted before migration, $stageName" => [ SCHEMA_COMPAT_OLD, $stage, false ];
			}
		}
	}

	/**
	 * @dataProvider provideRestoreSetsFileTypeOfCurrentVersion
	 * @covers \MediaWiki\FileRepo\File\LocalFileRestoreBatch
	 */
	public function testRestoreSetsFileTypeOfCurrentVersion(
		int $stageBeforeRestore, int $restoreStage, bool $restoreOnlyOldVersion
	) {
		$this->overrideConfigValue( MainConfigNames::FileSchemaMigrationStage, $stageBeforeRestore );
		$repo = $this->getLocalRepoForUpload();
		$title = Title::makeTitle( NS_FILE, 'Test.png' );
		$user = $this->getTestUser()->getUser();
		foreach ( [ 'test.jpg', 'greyscale-png.png' ] as $src ) {
			$file = new LocalFile( $title, $repo );
			$this->assertStatusGood( $file->upload(
				__DIR__ . "/../../../data/media/$src", 'comment', 'page text', 0, false, false, $user
			) );
		}
		$this->assertStatusGood( ( new LocalFile( $title, $repo ) )->deleteFile( 'reason', $user ) );
		$this->runDeferredUpdates();

		$this->overrideConfigValue( MainConfigNames::FileSchemaMigrationStage, $restoreStage );
		$versions = [];
		if ( $restoreOnlyOldVersion ) {
			$versions[] = (int)$this->getDb()->newSelectQueryBuilder()
				->select( 'fa_id' )
				->from( 'filearchive' )
				->where( [ 'fa_name' => 'Test.png', $this->getDb()->expr( 'fa_archive_name', '!=', null ) ] )
				->caller( __METHOD__ )->fetchField();
		}
		// Like UndeletePage
		$file = new LocalFile( $title, $repo );
		$file->load( IDBAccessObject::READ_LATEST );
		$this->assertStatusGood( $file->restore( $versions ) );

		$expected = $restoreOnlyOldVersion ? 'jpeg' : 'png';
		$row = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'file_deleted', 'ft_major_mime', 'ft_minor_mime' ] )
			->from( 'file' )
			->join( 'filetypes', null, 'file_type = ft_id' )
			->where( [ 'file_name' => 'Test.png' ] )
			->caller( __METHOD__ )->fetchRow();
		$this->assertSame( [ 0, 'image', $expected ],
			[ (int)$row->file_deleted, $row->ft_major_mime, $row->ft_minor_mime ] );
		// Skip the cache, which is not purged in tests
		$file = new LocalFile( $title, $repo );
		$file->load( IDBAccessObject::READ_LATEST );
		$this->assertSame( "image/$expected", $file->getMimeType() );
	}

	public static function providePurgeCache() {
		yield 'default' => [
			[ MainConfigNames::TrackMediaRequestProvenance => false ],
			[
				'/b/bd/Test.jpg',
			]
		];
		yield 'media provenance' => [
			[ MainConfigNames::TrackMediaRequestProvenance => true ],
			[
				'/b/bd/Test.jpg',
			]
		];
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\LocalFile
	 * @dataProvider providePurgeCache
	 */
	public function testPurgeCache( array $config, array $expected ) {
		$this->overrideConfigValues( $config );
		$purgeUrls = [];
		$hcu = $this->createMock( NullHTMLCacheUpdater::class );
		$hcu->method( 'purgeUrls' )
			->willReturnCallback( static function ( $urls ) use ( &$purgeUrls ) {
				array_push( $purgeUrls, ...(array)$urls );
			} );

		$this->setService( 'HTMLCacheUpdater', $hcu );
		$repo = $this->getLocalRepoForUpload();
		$title = Title::makeTitle( NS_FILE, 'Test.jpg' );
		$file = new LocalFile( $title, $repo );
		$file->purgeCache();
		$this->assertSame( $expected, $purgeUrls );
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\LocalFile
	 */
	public function testUpload_updatePropagation() {
		// Clear some extension hook handlers that may interfere with mock object expectations.
		$this->clearHooks( [
			'PageSaveComplete',
			'RevisionRecordInserted',
		] );

		// Expect two non-edit recent changes entries but only one edit count.
		$this->expectChangeTrackingUpdates( 0, 2, 1, 0, 1 );

		// Expect only one search update, the re-upload doesn't change the page.
		$this->expectSearchUpdates( 1 );

		// now upload
		$repo = $this->getLocalRepoForUpload();
		$title = Title::makeTitle( NS_FILE, 'Test.jpg' );
		$file = new LocalFile( $title, $repo );
		$path = __DIR__ . '/../../../data/media/test.jpg';
		$status = $file->upload(
			$path,
			'comment',
			'page text',
			0,
			false,
			false,
			$this->getTestUser()->getUser()
		);
		$this->assertStatusGood( $status );

		// now upload again
		$file = new LocalFile( $title, $repo );
		$path = __DIR__ . '/../../../data/media/jpeg-xmp-nullchar.jpg';
		$status = $file->upload(
			$path,
			'comment',
			'page text',
			0,
			false,
			false,
			$this->getTestUser()->getUser()
		);
		$this->assertStatusGood( $status );
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\LocalFile
	 */
	public function testUpload_eventEmission() {
		$repo = $this->getLocalRepoForUpload();
		$title = Title::makeTitle( NS_FILE, 'Test.jpg' );
		$file = new LocalFile( $title, $repo );

		// Event emitted by PageUpdater::saveRevision
		$this->expectDomainEvent(
			PageLatestRevisionChangedEvent::TYPE, 1,
			static function ( PageLatestRevisionChangedEvent $event ) use ( &$calls, $file ) {
				Assert::assertSame( $file->getName(), $event->getPage()->getDBkey() );

				Assert::assertTrue( $event->isCreation(), 'isCreation' );
				Assert::assertTrue( $event->changedLatestRevisionId(), 'changedLatestRevisionId' );
				Assert::assertTrue( $event->isEffectiveContentChange(), 'isEffectiveContentChange' );
				Assert::assertTrue( $event->isNominalContentChange(), 'isNominalContentChange' );

				Assert::assertTrue(
					$event->hasCause( PageLatestRevisionChangedEvent::CAUSE_UPLOAD ),
					PageLatestRevisionChangedEvent::CAUSE_UPLOAD
				);

				Assert::assertTrue( $event->isSilent(), 'isSilent' );
				Assert::assertFalse( $event->isImplicit(), 'isImplicit' );
			}
		);

		$this->expectDomainEvent(
			PageCreatedEvent::TYPE, 1,
			static function ( PageCreatedEvent $event ) {
				Assert::assertSame(
					PageLatestRevisionChangedEvent::CAUSE_UPLOAD,
					$event->getCause(),
					'getCause'
				);
			}
		);

		// Hooks fired by PageUpdater::saveRevision
		$this->expectHook( 'RevisionFromEditComplete' );
		$this->expectHook( 'PageSaveComplete' );

		// now upload
		$path = __DIR__ . '/../../../data/media/test.jpg';
		$status = $file->upload(
			$path,
			'comment',
			'page text',
			0,
			false,
			false,
			$this->getTestUser()->getUser()
		);
		$this->assertStatusGood( $status );
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\LocalFile
	 */
	public function testReUpload_eventEmission() {
		// initial upload
		$repo = $this->getLocalRepoForUpload();
		$title = Title::makeTitle( NS_FILE, 'Test.jpg' );
		$file = new LocalFile( $title, $repo );
		$path = __DIR__ . '/../../../data/media/test.jpg';
		$status = $file->upload(
			$path,
			'comment',
			'page text',
			0,
			false,
			false,
			$this->getTestUser()->getUser()
		);
		$this->assertStatusGood( $status );

		// flush the queue
		$this->runDeferredUpdates();

		$this->expectDomainEvent(
			PageLatestRevisionChangedEvent::TYPE, 1,
			static function ( PageLatestRevisionChangedEvent $event ) use ( &$calls, $file ) {
				Assert::assertSame( $file->getName(), $event->getPage()->getDBkey() );

				Assert::assertFalse( $event->isCreation(), 'isCreation' );
				Assert::assertTrue( $event->changedLatestRevisionId(), 'changedLatestRevisionId' );
				Assert::assertFalse( $event->isEffectiveContentChange(), 'isEffectiveContentChange' );
				Assert::assertFalse( $event->isNominalContentChange(), 'isNominalContentChange' );

				Assert::assertTrue(
					$event->hasCause( PageLatestRevisionChangedEvent::CAUSE_UPLOAD ),
					PageLatestRevisionChangedEvent::CAUSE_UPLOAD
				);

				Assert::assertTrue( $event->isSilent(), 'isSilent' );
				Assert::assertTrue( $event->isImplicit(), 'isImplicit' );

				Assert::assertFalse(
					$event->getLatestRevisionAfter()->isMinor(),
					'isMinor'
				);
			}
		);

		$this->expectDomainEvent( PageCreatedEvent::TYPE, 0 );

		// Hooks fired by PageUpdater
		$this->expectHook( 'RevisionFromEditComplete' );
		$this->expectHook( 'PageSaveComplete' );

		// now upload again
		$file = new LocalFile( $title, $repo );
		$path = __DIR__ . '/../../../data/media/jpeg-xmp-nullchar.jpg';
		$status = $file->upload(
			$path,
			'comment',
			'page text',
			0,
			false,
			false,
			$this->getTestUser()->getUser()
		);
		$this->assertStatusGood( $status );
	}

	public static function provideReserializeMetadata() {
		return [
			[
				'',
				''
			],
			[
				'a:1:{s:4:"test";i:1;}',
				'{"data":{"test":1}}'
			],
			[
				serialize( [ 'test' => str_repeat( 'x', 100 ) ] ),
				'{"data":[],"blobs":{"test":"tt:%d"}}'
			]
		];
	}

	/**
	 * Test reserializeMetadata() via maybeUpgradeRow()
	 *
	 * @covers \MediaWiki\FileRepo\File\LocalFile::maybeUpgradeRow
	 * @covers \MediaWiki\FileRepo\File\LocalFile::reserializeMetadata
	 * @dataProvider provideReserializeMetadata
	 */
	public function testReserializeMetadata( $input, $expected ) {
		$dbw = $this->getDb();
		$services = $this->getServiceContainer();
		$norm = $services->getActorNormalization();
		$user = $this->getTestSysop()->getUserIdentity();
		$actorId = $norm->acquireActorId( $user, $dbw );
		$comment = $services->getCommentStore()->createComment( $dbw, 'comment' );

		$dbw->newInsertQueryBuilder()
			->insertInto( 'image' )
			->row( [
				'img_name' => 'Test.pdf',
				'img_size' => 1,
				'img_width' => 1,
				'img_height' => 1,
				'img_metadata' => $dbw->encodeBlob( $input ),
				'img_bits' => 0,
				'img_media_type' => 'OFFICE',
				'img_major_mime' => 'application',
				'img_minor_mime' => 'pdf',
				'img_description_id' => $comment->id,
				'img_actor' => $actorId,
				'img_timestamp' => $dbw->timestamp( '20201105235242' ),
				'img_sha1' => 'hhhh',
			] )
			->caller( __METHOD__ )
			->execute();

		$repo = new LocalRepo( [
			'class' => LocalRepo::class,
			'name' => 'test',
			'useJsonMetadata' => true,
			'useSplitMetadata' => true,
			'splitMetadataThreshold' => 50,
			'updateCompatibleMetadata' => true,
			'reserializeMetadata' => true,
			'backend' => new FSFileBackend( [
				'name' => 'test-backend',
				'wikiId' => WikiMap::getCurrentWikiId(),
				'basePath' => '/nonexistent'
			] )
		] );
		$title = Title::makeTitle( NS_FILE, 'Test.pdf' );
		$file = new LocalFile( $title, $repo );
		TestingAccessWrapper::newFromObject( $file )->handler = $this->getMockPdfHandler();
		$file->load();
		$file->maybeUpgradeRow();

		$metadata = $dbw->decodeBlob( $dbw->newSelectQueryBuilder()
			->select( 'img_metadata' )
			->from( 'image' )
			->where( [ 'img_name' => 'Test.pdf' ] )
			->caller( __METHOD__ )->fetchField()
		);
		$this->assertStringMatchesFormat( $expected, $metadata );
	}

	/**
	 * Test upgradeRow() via maybeUpgradeRow()
	 *
	 * @covers \MediaWiki\FileRepo\File\LocalFile::maybeUpgradeRow
	 * @covers \MediaWiki\FileRepo\File\LocalFile::upgradeRow
	 */
	public function testUpgradeRow() {
		$repo = new LocalRepo( [
			'class' => LocalRepo::class,
			'name' => 'test',
			'updateCompatibleMetadata' => true,
			'useJsonMetadata' => true,
			'hashLevels' => 0,
			'backend' => new FSFileBackend( [
				'name' => 'test-backend',
				'wikiId' => WikiMap::getCurrentWikiId(),
				'containerPaths' => [ 'test-public' => __DIR__ . '/../../../data/media' ]
			] )
		] );
		$dbw = $this->getDb();
		$services = $this->getServiceContainer();
		$norm = $services->getActorNormalization();
		$user = $this->getTestSysop()->getUserIdentity();
		$actorId = $norm->acquireActorId( $user, $dbw );
		$comment = $services->getCommentStore()->createComment( $dbw, 'comment' );

		$dbw->newInsertQueryBuilder()
			->insertInto( 'image' )
			->row( [
				'img_name' => 'Png-native-test.png',
				'img_size' => 1,
				'img_width' => 1,
				'img_height' => 1,
				'img_metadata' => $dbw->encodeBlob( 'a:1:{s:8:"metadata";a:1:{s:15:"_MW_PNG_VERSION";i:0;}}' ),
				'img_bits' => 0,
				'img_media_type' => 'OFFICE',
				'img_major_mime' => 'image',
				'img_minor_mime' => 'png',
				'img_description_id' => $comment->id,
				'img_actor' => $actorId,
				'img_timestamp' => $dbw->timestamp( '20201105235242' ),
				'img_sha1' => 'hhhh',
			] )
			->caller( __METHOD__ )
			->execute();

		$title = Title::makeTitle( NS_FILE, 'Png-native-test.png' );
		$file = new LocalFile( $title, $repo );
		$file->load();
		$file->maybeUpgradeRow();
		$metadata = $dbw->decodeBlob( $dbw->newSelectQueryBuilder()
			->select( 'img_metadata' )
			->from( 'image' )
			->where( [ 'img_name' => 'Png-native-test.png' ] )
			->fetchField()
		);
		// Just confirm that it looks like JSON with real metadata
		$this->assertStringStartsWith( '{"data":{"frameCount":0,', $metadata );

		$file = new LocalFile( $title, $repo );
		$this->assertFileProperties(
			[
				'size' => 4665,
				'width' => 420,
				'height' => 300,
				'sha1' => '3n69qtiaif1swp3kyfueqjtmw2u4c2b',
				'bits' => 8,
				'media_type' => 'BITMAP',
			],
			$file );
	}

	/**
	 * @return LocalRepo
	 */
	private function getLocalRepoForUpload(): LocalRepo {
		$repo = new LocalRepo(
			[
				'class' => LocalRepo::class,
				'name' => 'test',
				'backend' => new FSFileBackend( [
					'name' => 'test-backend',
					'wikiId' => WikiMap::getCurrentWikiId(),
					'basePath' => $this->getNewTempDirectory()
				] )
			]
		);

		return $repo;
	}
}
