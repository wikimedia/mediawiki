<?php

use MediaWiki\FileRepo\File\File;
use MediaWiki\FileRepo\FileRepo;
use MediaWiki\FileRepo\ForeignAPIRepo;
use MediaWiki\FileRepo\LocalRepo;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\MainConfigNames;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\FileRepo\RepoGroup
 */
class RepoGroupTest extends MediaWikiIntegrationTestCase {

	public function testHasForeignRepoNegative() {
		$this->overrideConfigValue( MainConfigNames::ForeignFileRepos, [] );
		$this->assertFalse( $this->getServiceContainer()->getRepoGroup()->hasForeignRepos() );
	}

	public function testHasForeignRepoPositive() {
		$this->setUpForeignRepo();
		$this->assertTrue( $this->getServiceContainer()->getRepoGroup()->hasForeignRepos() );
	}

	public function testForEachForeignRepo() {
		$this->setUpForeignRepo();
		$fakeCallback = $this->createMock( RepoGroupTestHelper::class );
		$fakeCallback->expects( $this->once() )->method( 'callback' );
		$this->getServiceContainer()->getRepoGroup()->forEachForeignRepo(
			[ $fakeCallback, 'callback' ], [ [] ] );
	}

	public function testForEachForeignRepoNone() {
		$this->overrideConfigValue( MainConfigNames::ForeignFileRepos, [] );
		$fakeCallback = $this->createMock( RepoGroupTestHelper::class );
		$fakeCallback->expects( $this->never() )->method( 'callback' );
		$this->getServiceContainer()->getRepoGroup()->forEachForeignRepo(
			[ $fakeCallback, 'callback' ], [ [] ] );
	}

	public function testFindFilesKeepsNumericKeysWithForeignRepos() {
		$localFile = $this->createMock( File::class );
		$foreignFile = $this->createMock( File::class );
		$localRepo = $this->createMock( LocalRepo::class );
		$localRepo->method( 'findFiles' )->willReturn( [ '123' => $localFile ] );
		$foreignRepo = $this->createMock( FileRepo::class );
		$foreignRepo->method( 'findFiles' )->willReturn( [ '456' => $foreignFile ] );

		$repoGroup = new RepoGroup(
			[],
			[],
			WANObjectCache::newEmpty(),
			$this->getServiceContainer()->getMimeAnalyzer()
		);
		$wrapper = TestingAccessWrapper::newFromObject( $repoGroup );
		$wrapper->localRepo = $localRepo;
		$wrapper->foreignRepos = [ $foreignRepo ];
		$wrapper->reposInitialised = true;

		$this->assertSame(
			[ '123' => $localFile, '456' => $foreignFile ],
			$repoGroup->findFiles( [ '123', '456' ] )
		);
	}

	private function setUpForeignRepo() {
		global $wgUploadDirectory;
		$this->overrideConfigValue( MainConfigNames::ForeignFileRepos, [ [
			'class' => ForeignAPIRepo::class,
			'name' => 'wikimediacommons',
			'backend' => 'wikimediacommons-backend',
			'apibase' => 'https://commons.wikimedia.org/w/api.php',
			'hashLevels' => 2,
			'fetchDescription' => true,
			'descriptionCacheExpiry' => 43200,
			'apiThumbCacheExpiry' => 86400,
			'directory' => $wgUploadDirectory
		] ] );
	}
}

/**
 * Quick helper class to use as a mock callback for RepoGroup::forEachForeignRepo.
 */
class RepoGroupTestHelper {
	public function callback( FileRepo $repo, array $foo ) {
		return true;
	}
}
