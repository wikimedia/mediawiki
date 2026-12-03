<?php

use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Json\JsonCodec;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\Hook\OpportunisticLinksUpdateHook;
use MediaWiki\Page\ParserOutputAccess;
use MediaWiki\Page\WikiPage;
use MediaWiki\Parser\ParserCache;
use MediaWiki\Parser\ParserCacheFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Parser\RevisionOutputCache;
use MediaWiki\PoolCounter\PoolCounter;
use MediaWiki\PoolCounter\PoolCounterFactory;
use MediaWiki\Revision\MutableRevisionRecord;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\RevisionRenderer;
use MediaWiki\Revision\RevisionStore;
use MediaWiki\Status\Status;
use MediaWiki\Tests\Mocks\PoolCounter\MockPoolCounterFailing;
use MediaWiki\Tests\Parser\ParserCacheTestBase;
use MediaWiki\Utils\MWTimestamp;
use Psr\Log\NullLogger;
use Wikimedia\ObjectCache\EmptyBagOStuff;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Parsoid\Core\HtmlPageBundle;
use Wikimedia\Rdbms\ChronologyProtector;
use Wikimedia\Stats\StatsFactory;
use Wikimedia\TestingAccessWrapper;
use Wikimedia\Timestamp\TimestampFormat as TS;

/**
 * @covers \MediaWiki\Page\ParserOutputAccess
 * @group Database
 */
class ParserOutputAccessTest extends ParserCacheTestBase {

	public function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			// always hit the sample code
			MainConfigNames::ParsoidSelectiveUpdateSampleRate => 1,
			MainConfigNames::UsePostprocCacheLegacy => true,
			MainConfigNames::UsePostprocCacheParsoid => true,
		] );
	}

	private function getHtml( $value, $postproc = true ) {
		if ( $value instanceof StatusValue ) {
			$value = $value->getValue();
		}

		if ( $value instanceof ParserOutput ) {
			if ( $postproc ) {
				$pipeline = MediaWikiServices::getInstance()->getDefaultOutputPipeline();
				$value = $pipeline->run( $value, $this->getParserOptions(), [] )->getContentHolderText();
			} else {
				$value = $value->getContentHolderText();
			}
		}

		$html = preg_replace( '/<!--.*?-->/s', '', $value );
		$html = trim( preg_replace( '/[\r\n]{2,}/', "\n", $html ) );
		$html = trim( preg_replace( '/\s{2,}/', ' ', $html ) );
		return $html;
	}

	private function assertContainsHtml(
		string $needle, $actual, string $msg = '', bool $postproc = true
	) {
		$this->assertNotNull( $actual );

		if ( $actual instanceof StatusValue ) {
			$this->assertStatusOK( $actual, 'isOK' );
		}

		$this->assertMatchesRegularExpression(
			'#' . $needle . '#', $this->getHtml( $actual, $postproc ), $msg
		);
	}

	private function assertSameHtml( $expected, $actual, $msg = '', $postproc = true ) {
		$this->assertNotNull( $actual );

		if ( $actual instanceof StatusValue ) {
			$this->assertStatusOK( $actual, 'isOK' );
		}

		$this->assertSame( $this->getHtml( $expected, $postproc ), $this->getHtml( $actual, $postproc ), $msg );
	}

	private function assertNotSameHtml( $expected, $actual, $msg = '', $postproc = true ) {
		$this->assertNotNull( $actual );

		if ( $actual instanceof StatusValue ) {
			$this->assertStatusOK( $actual, 'isOK' );
		}

		$this->assertNotSame( $this->getHtml( $expected, $postproc ), $this->getHtml( $actual, $postproc ), $msg );
	}

	private function getRevisionOutputCache( $bag = null, $expiry = 3600 ) {
		$wanCache = new WANObjectCache( [ 'cache' => $bag ?: new HashBagOStuff() ] );
		$revisionOutputCache = new RevisionOutputCache(
			'test',
			$wanCache,
			$expiry,
			'19900220000000',
			new JsonCodec( $this->getServiceContainer() ),
			StatsFactory::newNull(),
			new NullLogger(),
			$this->getServiceContainer()->getGlobalIdGenerator()
		);

		return $revisionOutputCache;
	}

	private function makePoolCounter( array $conf = [] ): PoolCounter {
		$conf += [
			'fastStale' => true,
			'mockAcquire' => Status::newGood( PoolCounter::LOCKED ),
			'mockRelease' => Status::newGood( PoolCounter::RELEASED ),
		];

		return new MockPoolCounterFailing(
			$conf,
			'ArticleView',
			'test-key'
		);
	}

	/**
	 * @param PoolCounter|array $poolOrConf
	 * @param ?int $expects
	 *
	 * @return PoolCounterFactory
	 */
	private function makePoolCounterFactory( $poolOrConf = [], ?int $expects = null ) {
		if ( $poolOrConf instanceof PoolCounter ) {
			$poolCounter = $poolOrConf;
		} else {
			$poolCounter = $this->makePoolCounter( $poolOrConf );
		}

		$poolCounterFactory = $this->createNoOpMock( PoolCounterFactory::class, [ 'create' ] );
		$poolCounterFactory
			->expects( $expects ? $this->exactly( $expects ) : $this->any() )
			->method( 'create' )->willReturn( $poolCounter );

		return $poolCounterFactory;
	}

	private function createMockParserCache( ?ParserOutput $output, bool $isFresh ): ParserCache {
		$parserCache = $this->createNoOpMock(
			ParserCache::class,
			[
				'get',
				'getDirty',
				'makeParserOutputKey',
				'getMetadata',
				'save',
				'clearProcessCache',
			]
		);

		if ( $isFresh ) {
			$parserCache->method( 'get' )->willReturn( $output );
		}

		$parserCache->method( 'getDirty' )->willReturn( $output );

		$parserCache->method( 'getMetadata' )->willReturn( $output );

		$parserCache->method( 'makeParserOutputKey' )->willReturn( 'fake-key' );

		return $parserCache;
	}

	private function createMockRevisionOutputCache( $freshValue ): RevisionOutputCache {
		$revisionOutputCache = $this->createNoOpMock(
			RevisionOutputCache::class,
			[
				'get',
				'makeParserOutputKey',
			]
		);

		$revisionOutputCache->method( 'get' )->willReturn( $freshValue );
		$revisionOutputCache->method( 'makeParserOutputKey' )->willReturn( 'fake-key' );

		return $revisionOutputCache;
	}

	/**
	 * @param ParserCache|null $parserCache
	 * @param RevisionOutputCache|null $revisionOutputCache
	 * @param int|false $maxRenderCalls
	 *
	 * @return ParserOutputAccess
	 * @throws Exception
	 */
	private function getParserOutputAccessWithCache(
		$parserCache = null,
		$revisionOutputCache = null,
		$maxRenderCalls = false
	): ParserOutputAccess {
		return $this->getParserOutputAccess( [
			'parserCache' => $parserCache ?? new HashBagOStuff(),
			'revisionOutputCache' => $revisionOutputCache ?? new HashBagOStuff(),
			'maxRenderCalls' => $maxRenderCalls
		] );
	}

	/**
	 * @param array $options
	 *
	 * @return ParserOutputAccess
	 * @throws Exception
	 */
	private function getParserOutputAccess( array $options = [] ): ParserOutputAccess {
		$parserCacheFactory = $options['parserCacheFactory'] ?? null;
		$maxRenderCalls = $options['maxRenderCalls'] ?? null;
		$parserCache = $options['parserCache'] ?? null;
		$revisionOutputCache = $options['revisionOutputCache'] ?? null;
		$poolCounterFactory = $options['poolCounterFactory'] ?? null;
		$poolCounter = $options['poolCounter'] ?? null;
		$poolCounterStatus = $options['poolCounterStatus'] ?? null;
		$chronologyProtector = $options['chronologyProtector']
			?? $this->getServiceContainer()->getChronologyProtector();

		if ( !$parserCacheFactory ) {
			if ( !$parserCache instanceof ParserCache ) {
				$parserCache = $this->getParserCache( 'test', $parserCache ?? new EmptyBagOStuff() );
			}

			if ( !$revisionOutputCache instanceof RevisionOutputCache ) {
				$revisionOutputCache = $this->getRevisionOutputCache(
					$revisionOutputCache ?? new EmptyBagOStuff()
				);
			}

			$parserCacheFactory = $this->createMock( ParserCacheFactory::class );

			$parserCacheFactory->method( 'getParserCache' )
				->willReturn( $parserCache );

			$parserCacheFactory->method( 'getRevisionOutputCache' )
				->willReturn( $revisionOutputCache );
		}

		$revRenderer = $this->getServiceContainer()->getRevisionRenderer();
		if ( is_int( $maxRenderCalls ) ) {
			$realRevRenderer = $revRenderer;

			$revRenderer =
				$this->createNoOpMock( RevisionRenderer::class, [ 'getRenderedRevision' ] );

			$revRenderer->expects( $this->atMost( $maxRenderCalls ) )
				->method( 'getRenderedRevision' )
				->willReturnCallback( $realRevRenderer->getRenderedRevision( ... ) );
		}

		if ( !$poolCounter && $poolCounterStatus ) {
			$poolCounter = [ 'mockAcquire' => $poolCounterStatus ];
		}

		if ( !$poolCounterFactory && $poolCounter ) {
			$poolCounterFactory = $this->makePoolCounterFactory( $poolCounter );
		}

		$poolCounterFactory ??= $this->getServiceContainer()->getPoolCounterFactory();

		$mock = new ParserOutputAccess(
			$this->getServiceContainer()->getMainConfig(),
			$this->getServiceContainer()->getDefaultOutputPipeline(),
			$parserCacheFactory,
			$this->getServiceContainer()->getRevisionLookup(),
			$revRenderer,
			$this->statsHelper->getStatsFactory(),
			$chronologyProtector,
			$this->getServiceContainer()->getWikiPageFactory(),
			$this->getServiceContainer()->getTitleFormatter(),
			$this->getServiceContainer()->getTracer(),
			$poolCounterFactory
		);

		$mock->setLogger( LoggerFactory::getInstance( 'ParserOutputAccess' ) );
		return $mock;
	}

	/**
	 * @param WikiPage $page
	 * @param string $text
	 *
	 * @return RevisionRecord
	 */
	private function makeFakeRevision( WikiPage $page, $text ) {
		// construct fake revision with no ID
		$content = new WikitextContent( $text );
		$rev = MutableRevisionRecord::newFromContent( $page->getTitle(), $content );
		$rev->setPageId( $page->getId() );

		return $rev;
	}

	/**
	 * @return ParserOptions
	 */
	private function getParserOptions() {
		return ParserOptions::newFromAnon();
	}

	/**
	 * Install OpportunisticLinksUpdateHook to inspect whether WikiPage::triggerOpportunisticLinksUpdate
	 * is called or not, the hook implementation will return false disabling the
	 * WikiPage::triggerOpportunisticLinksUpdate to proceed completely.
	 * @param bool $called whether WikiPage::triggerOpportunisticLinksUpdate is expected to be called or not
	 * @return void
	 */
	private function installOpportunisticUpdateHook( bool $called ): void {
		$opportunisticUpdateHook =
			$this->createMock( OpportunisticLinksUpdateHook::class );
		// WikiPage::triggerOpportunisticLinksUpdate is not called by default
		$opportunisticUpdateHook->expects( $this->exactly( $called ? 1 : 0 ) )
			->method( 'onOpportunisticLinksUpdate' )
			->willReturn( false );
		$this->setTemporaryHook( 'OpportunisticLinksUpdate', $opportunisticUpdateHook );
	}

	public function testNormalizeOptions() {
		/** @var ParserOutputAccess $access */
		$access = TestingAccessWrapper::newFromClass( ParserOutputAccess::class );

		$normalized = $access->normalizeOptions( [ ParserOutputAccess::OPT_NO_CACHE => true ] );
		$this->assertTrue( $normalized[ParserOutputAccess::OPT_NO_CHECK_CACHE] );
		$this->assertTrue( $normalized[ParserOutputAccess::OPT_NO_UPDATE_CACHE] );

		$normalized = $access->normalizeOptions( [ ParserOutputAccess::OPT_NO_CACHE => false ] );
		$this->assertFalse( $normalized[ParserOutputAccess::OPT_NO_CHECK_CACHE] );
		$this->assertFalse( $normalized[ParserOutputAccess::OPT_NO_UPDATE_CACHE] );
	}

	/**
	 * Tests that we can get rendered output for the latest revision.
	 */
	public function testOutputForLatestRevision() {
		$cache = new HashBagOStuff();
		$access = $this->getParserOutputAccess( [
			'parserCache' => $cache
		] );

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$parserOptions = $this->getParserOptions();
		// WikiPage::triggerOpportunisticLinksUpdate is not called by default
		$this->installOpportunisticUpdateHook( false );

		$status = $access->getParserOutput( $page, $parserOptions );
		$this->assertStatusOK( $status );

		/** @var ParserOutput $output */
		$output = $status->getValue();
		$this->assertContainsHtml( 'Hello <i[^>]*>World</i>!', $output->getContentHolderText() );

		$this->assertStatsKeyContains( '#case:current' );
		$this->assertStatsKeyContains( '#pool:none', 'Should count direct render' );
		$this->assertStatsKeyNotContains( '#pool:articleview', 'Should not count poolcounter work' );
		$this->flushStats();

		// Check that the output was cached.
		// Create a new instance so we bypass the in-object cache.
		$access = $this->getParserOutputAccess( [
			'parserCache' => $cache
		] );

		$cachedOutput = $access->getCachedParserOutput( $page, $parserOptions );
		$this->assertNotNull( $cachedOutput );
		$this->assertSame( $output->getContentHolderText(), $cachedOutput->getContentHolderText() );

		$this->assertStatsKeyContains(
			'#cache:primary,reason:hit,type:hit',
			'Should count cache hit'
		);
		$this->assertStatsKeyNotContains( '#pool:none', 'Should not count direct render' );
	}

	/**
	 * Tests that we can get rendered output of a redirect, the output is cached,
	 * and the redirect is not followed.
	 */
	public function testOutputForRedirect() {
		$cache = new HashBagOStuff();
		$access = $this->getParserOutputAccess( [
			'parserCache' => $cache
		] );

		$target = $this->getExistingTestPage( __METHOD__ . '_Target' )->getTitle();
		$link = $target->getPrefixedText();

		$page = $this->getNonexistingTestPage( __METHOD__ . '_Redirect' );
		$this->editPage( $page, "#REDIRECT [[$link]]\n\n(redirect footer)" );

		$parserOptions = $this->getParserOptions();

		/** @var ParserOutput $output */
		$output = $access->getParserOutput( $page, $parserOptions )->getValue();
		$this->assertNotNull( $output->getRedirectHeader() );
		$this->assertStringContainsString( 'footer', $output->getContentHolderText() );

		// Check that the output was cached.
		// Create a new instance so we bypass the in-object cache.
		$access = $this->getParserOutputAccess( [
			'parserCache' => $cache
		] );

		$cachedOutput = $access->getCachedParserOutput( $page, $parserOptions );
		$this->assertNotNull( $cachedOutput );
		$this->assertSame( $output->getRedirectHeader(), $cachedOutput->getRedirectHeader() );
	}

	/**
	 * Tests that we can get rendered output for the latest revision.
	 */
	public function testOutputForLatestRevisionUsingPoolCounter() {
		$access = $this->getParserOutputAccess( [
			'poolCounterFactory' => $this->makePoolCounterFactory( [], 1 )
		] );

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$parserOptions = $this->getParserOptions();

		// WikiPage::triggerOpportunisticLinksUpdate is not called by default
		$this->installOpportunisticUpdateHook( false );

		$status = $access->getParserOutput(
			$page,
			$parserOptions,
			null,
			[ ParserOutputAccess::OPT_POOL_COUNTER => ParserOutputAccess::POOL_COUNTER_ARTICLE_VIEW ]
		);
		$this->assertContainsHtml( 'Hello <i[^>]*>World</i>!', $status );

		$this->assertStatsKeyContains( '#case:current' );
		$this->assertStatsKeyContains( '#cache:primary,reason:miss,type:miss' );
		$this->assertStatsKeyContains(
			'#pool:articleview,cache:primary',
			'Should count poolcounter work'
		);
		$this->assertStatsKeyNotContains( '#pool:none', 'Should not count direct render' );
	}

	/**
	 * Tests that we can get rendered output for the latest revision.
	 */
	public function testOutputForLatestRevisionWithLinksUpdate() {
		$access = $this->getParserOutputAccess();

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$parserOptions = $this->getParserOptions();
		// With ParserOutputAccess::OPT_LINKS_UPDATE WikiPage::triggerOpportunisticLinksUpdate can be called
		$this->installOpportunisticUpdateHook( true );
		$status = $access->getParserOutput( $page, $parserOptions, null, [
			ParserOutputAccess::OPT_LINKS_UPDATE => true,
		] );
		$this->assertContainsHtml( 'Hello <i[^>]*>World</i>!', $status );
	}

	/**
	 * Tests that we can get rendered output for the latest revision.
	 */
	public function testOutputForLatestRevisionWithLinksUpdateWithPoolCounter() {
		$access = $this->getParserOutputAccess( [
			'poolCounterFactory' => $this->makePoolCounterFactory( [], 1 )
		] );

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$parserOptions = $this->getParserOptions();
		// With ParserOutputAccess::OPT_LINKS_UPDATE WikiPage::triggerOpportunisticLinksUpdate can be called
		$this->installOpportunisticUpdateHook( true );

		$status = $access->getParserOutput(
			$page,
			$parserOptions,
			null,
			[
				ParserOutputAccess::OPT_LINKS_UPDATE => true,
				ParserOutputAccess::OPT_FOR_ARTICLE_VIEW => true,
			]
		);
		$this->assertContainsHtml( 'Hello <i[^>]*>World</i>!', $status );
	}

	/**
	 * Tests that cached output in the ParserCache will be used for the latest revision.
	 */
	public function testLatestRevisionUseCached() {
		// Allow only one render call, use default caches
		$access = $this->getParserOutputAccessWithCache( null, null, 1 );

		$parserOptions = $this->getParserOptions();
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$access->getParserOutput( $page, $parserOptions );
		$this->flushStats();

		// The second call should use cached output
		$status = $access->getParserOutput( $page, $parserOptions );
		$this->assertContainsHtml( 'Hello <i[^>]*>World</i>!', $status );

		$this->assertStatsKeyNotContains( 'parseroutputaccess_render_total' );
	}

	/**
	 * Tests that output saved with saveToCache() replaces output that
	 * an earlier getParserOutput() call put in the local cache.
	 */
	public function testSaveToCacheReplacesLocalCache() {
		$access = $this->getParserOutputAccessWithCache();

		$parserOptions = $this->getParserOptions();
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		// Puts the output in the local cache
		$access->getParserOutput( $page, $parserOptions );

		// Save new output for the same revision, e.g. after a template changed
		$newOutput = new ParserOutput( 'Updated Text' );
		$access->saveToCache(
			$parserOptions, $newOutput, $page, $page->getRevisionRecord(), []
		);

		$status = $access->getParserOutput( $page, $parserOptions );
		$this->assertContainsHtml( 'Updated Text', $status );
	}

	/**
	 * Tests that cached output in the ParserCache will not be used
	 * for the latest revision if the FORCE_PARSE option is given.
	 */
	public function testLatestRevisionForceParse() {
		$parserCache = $this->getParserCache( 'test', new HashBagOStuff() );
		$access = $this->getParserOutputAccessWithCache( $parserCache );

		$parserOptions = ParserOptions::newFromAnon();
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		// Put something else into the cache, so we'd notice if it got used
		$cachedOutput = new ParserOutput( 'Cached Text' );
		$parserCache->save( $cachedOutput, $page, $parserOptions );

		$status = $access->getParserOutput(
			$page,
			$parserOptions,
			null,
			[ ParserOutputAccess::OPT_FORCE_PARSE => true ]
		);
		$this->assertNotSameHtml( $cachedOutput, $status );
		$this->assertContainsHtml( 'Hello <i[^>]*>World</i>!', $status );

		$this->assertStatsKeyContains( 'mediawiki.parseroutputaccess_render_total:1|c|#pool:none,cache:none' );
		$this->assertStatsKeyNotContains( 'mediawiki.parseroutputaccess_render_total:1|c|#pool:articleview,cache:primary' );
	}

	/**
	 * Tests that an error is reported if the latest revision cannot be loaded.
	 */
	public function testLatestRevisionCantLoad() {
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$revisionStore = $this->createNoOpMock(
			RevisionStore::class,
			[ 'getRevisionByTitle', 'getKnownLatestRevision', 'getRevisionById' ]
		);
		$revisionStore->method( 'getRevisionById' )->willReturn( null );
		$revisionStore->method( 'getRevisionByTitle' )->willReturn( null );
		$revisionStore->method( 'getKnownLatestRevision' )->willReturn( false );
		$this->setService( 'RevisionStore', $revisionStore );
		$this->setService( 'RevisionLookup', $revisionStore );

		$page->clear();

		$access = $this->getParserOutputAccess();

		$parserOptions = $this->getParserOptions();
		$status = $access->getParserOutput( $page, $parserOptions );
		$this->assertStatusError( 'missing-revision', $status );
	}

	/**
	 * Tests that getCachedParserOutput() will return previously generated output.
	 */
	public function testGetCachedParserOutput() {
		$access = $this->getParserOutputAccessWithCache();
		$parserOptions = $this->getParserOptions();

		$page = $this->getNonexistingTestPage( __METHOD__ );

		$output = $access->getCachedParserOutput( $page, $parserOptions );
		$this->assertNull( $output );

		$status = $this->editPage( $page, 'Hello \'\'World\'\' first!' );
		$firstRev = $status->getNewRevision();

		$this->editPage( $page, 'Hello \'\'World\'\' second!' );

		// get latest revision output
		$access->getParserOutput( $page, $parserOptions );
		$output = $access->getCachedParserOutput( $page, $parserOptions );
		$this->assertNotNull( $output );
		$this->assertContainsHtml( 'Hello <i[^>]*>World</i> second!', $output );

		// get first revision output
		$access->getParserOutput( $page, $parserOptions, $firstRev );
		$output = $access->getCachedParserOutput( $page, $parserOptions, $firstRev );
		$this->assertNotNull( $output );
		$this->assertContainsHtml( 'Hello <i[^>]*>World</i> first!', $output );
	}

	public function testGetCachedParserOutputForObsoleteParsoidVersion() {
		$page = $this->getExistingTestPage( __METHOD__ );

		$fakeBundle = new HtmlPageBundle(
			html: 'test',
			contentVersion: '0.0', // an obsolete version
		);
		$output = $this->getServiceContainer()->getPageBundleParserOutputConverter()->parserOutputFromPageBundle(
			$fakeBundle, isParsoidContent: true, title: $page,
		);
		$parserCache = $this->createMockParserCache( $output, true );

		$access = $this->getParserOutputAccess( [
			'parserCache' => $parserCache
		] );

		$parserOptions = $this->getParserOptions();
		$parserOptions->setUseParsoid();

		// Assert that the cached output is skipped if the version doesn't match
		$output = $access->getCachedParserOutput( $page, $parserOptions );
		$this->assertNull( $output );

		// Assert that we can still get the cached output by suppressing the version check.
		$output = $access->getCachedParserOutput(
			$page,
			$parserOptions,
			null,
			[ ParserOutputAccess::OPT_IGNORE_PROFILE_VERSION => true ]
		);
		$this->assertNotNull( $output );
	}

	/**
	 * Tests that getCachedParserOutput() will not return output for current revision when
	 * a fake revision with no ID is supplied.
	 */
	public function testGetCachedParserOutputForFakeRevision() {
		$access = $this->getParserOutputAccessWithCache();

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$parserOptions = $this->getParserOptions();
		$access->getParserOutput( $page, $parserOptions );

		$rev = $this->makeFakeRevision( $page, 'fake text' );

		$output = $access->getCachedParserOutput( $page, $parserOptions, $rev );
		$this->assertNull( $output );
	}

	/**
	 * Tests that getPageOutput() will place the generated output for the latest revision
	 * in the parser cache.
	 */
	public function testLatestRevisionIsCached() {
		$access = $this->getParserOutputAccessWithCache();

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$parserOptions = $this->getParserOptions();
		$access->getParserOutput( $page, $parserOptions );

		$cachedOutput = $access->getCachedParserOutput( $page, $parserOptions );
		$this->assertContainsHtml( 'World', $cachedOutput );
	}

	/**
	 * Tests that the cache for the current revision is split on parser options.
	 */
	public function testLatestRevisionCacheSplit() {
		$access = $this->getParserOutputAccessWithCache();

		$frenchOptions = ParserOptions::newFromAnon();
		$frenchOptions->setUserLang( 'fr' );

		$tongaOptions = ParserOptions::newFromAnon();
		$tongaOptions->setUserLang( 'to' );

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Test {{int:ok}}!' );

		$frenchResult = $access->getParserOutput( $page, $frenchOptions );
		$this->assertContainsHtml( 'Test', $frenchResult );

		// Check that French output was cached
		$cachedFrenchOutput =
			$access->getCachedParserOutput( $page, $frenchOptions );
		$this->assertNotNull( $cachedFrenchOutput, 'French output should be in the cache' );

		// check that we don't get the French output when asking for Tonga
		$cachedTongaOutput =
			$access->getCachedParserOutput( $page, $tongaOptions );
		$this->assertNull( $cachedTongaOutput, 'Tonga output should not be in the cache yet' );

		// check that we can generate the Tonga output, and it's different from French
		$tongaResult = $access->getParserOutput( $page, $tongaOptions );
		$this->assertContainsHtml( 'Test', $tongaResult );
		$this->assertNotSameHtml(
			$frenchResult,
			$tongaResult,
			'Tonga output should be different from French'
		);

		// check that the Tonga output is cached
		$cachedTongaOutput =
			$access->getCachedParserOutput( $page, $tongaOptions );
		$this->assertNotNull( $cachedTongaOutput, 'Tonga output should be in the cache' );
	}

	/**
	 * Tests that getPageOutput() will place the generated output in the parser cache if the
	 * latest revision is passed explicitly. In other words, thins ensures that the current
	 * revision won't get treated like an old revision.
	 */
	public function testLatestRevisionIsDetectedAndCached() {
		$access = $this->getParserOutputAccessWithCache();

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$rev = $this->editPage( $page, 'Hello \'\'World\'\'!' )->getNewRevision();

		// When $rev is passed, it should be detected to be the latest revision.
		$parserOptions = $this->getParserOptions();
		$access->getParserOutput( $page, $parserOptions, $rev );

		$cachedOutput = $access->getCachedParserOutput( $page, $parserOptions );
		$this->assertContainsHtml( 'World', $cachedOutput );
	}

	/**
	 * Tests that getPageOutput() will generate output for an old revision, and
	 * that we still have the output for the current revision cached afterwards.
	 */
	public function testOutputForOldRevision() {
		$access = $this->getParserOutputAccessWithCache();

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$firstRev = $this->editPage( $page, 'First' )->getNewRevision();
		$secondRev = $this->editPage( $page, 'Second' )->getNewRevision();

		// output is for the second revision (write to ParserCache)
		$parserOptions = $this->getParserOptions();
		$status = $access->getParserOutput( $page, $parserOptions );
		$this->assertContainsHtml( 'Second', $status );

		// output is for the first revision (not written to ParserCache)
		$status = $access->getParserOutput( $page, $parserOptions, $firstRev );
		$this->assertContainsHtml( 'First', $status );

		// Latest revision is still the one in the ParserCache
		$output = $access->getCachedParserOutput( $page, $parserOptions );
		$this->assertContainsHtml( 'Second', $output );
	}

	/**
	 * Tests that getPageOutput() will generate output for an old revision, and
	 * that we still have the output for the current revision cached afterwards.
	 */
	public function testOutputForOldRevisionUsingPoolCounter() {
		$access = $this->getParserOutputAccess( [
			'poolCounterFactory' => $this->makePoolCounterFactory( [], 2 ),
			'parserCache' => new HashBagOStuff(),
			'revisionOutputCache' => new HashBagOStuff()
		] );

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$firstRev = $this->editPage( $page, 'First' )->getNewRevision();
		$secondRev = $this->editPage( $page, 'Second' )->getNewRevision();

		// output is for the second revision (write to ParserCache)
		$parserOptions = $this->getParserOptions();
		$status = $access->getParserOutput(
			$page,
			$parserOptions,
			null,
			[ ParserOutputAccess::OPT_POOL_COUNTER => ParserOutputAccess::POOL_COUNTER_ARTICLE_VIEW ]
		);
		$this->assertContainsHtml( 'Second', $status );

		// output is for the first revision (not written to ParserCache)
		$status = $access->getParserOutput(
			$page,
			$parserOptions,
			$firstRev,
			[ ParserOutputAccess::OPT_POOL_COUNTER => ParserOutputAccess::POOL_COUNTER_ARTICLE_VIEW ]
		);
		$this->assertContainsHtml( 'First', $status );

		// Latest revision is still the one in the ParserCache
		$output = $access->getCachedParserOutput( $page, $parserOptions );
		$this->assertContainsHtml( 'Second', $output );
	}

	/**
	 * Tests that trying to get output for a suppressed old revision is denied.
	 */
	public function testOldRevisionSuppressedDenied() {
		$access = $this->getParserOutputAccess();

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$firstRev = $this->editPage( $page, 'First' )->getNewRevision();
		$secondRev = $this->editPage( $page, 'Second' )->getNewRevision();

		$this->revisionDelete( $firstRev );
		$firstRev =
			$this->getServiceContainer()->getRevisionStore()->getRevisionById( $firstRev->getId() );

		// output is for the first revision denied
		$parserOptions = $this->getParserOptions();
		$status = $access->getParserOutput( $page, $parserOptions, $firstRev );
		$this->assertStatusError( 'missing-revision-permission', $status );
		// TODO: Once The PoolCounterWork properly reports errors,
		//       check that the correct error is propagated.
	}

	/**
	 * Tests that getting output for a suppressed old revision is possible when NO_AUDIENCE_CHECK
	 * is set.
	 */
	public function testOldRevisionSuppressedAllowed() {
		$access = $this->getParserOutputAccess();

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$firstRev = $this->editPage( $page, 'First' )->getNewRevision();
		$secondRev = $this->editPage( $page, 'Second' )->getNewRevision();

		$this->revisionDelete( $firstRev );
		$firstRev =
			$this->getServiceContainer()->getRevisionStore()->getRevisionById( $firstRev->getId() );

		// output is for the first revision (even though it's suppressed)
		$parserOptions = $this->getParserOptions();
		$status = $access->getParserOutput(
			$page,
			$parserOptions,
			$firstRev,
			[ ParserOutputAccess::OPT_NO_AUDIENCE_CHECK => true ]
		);
		$this->assertContainsHtml( 'First', $status );

		// even though the output was generated, it wasn't cached, since it's not public
		$cachedOutput = $access->getCachedParserOutput( $page, $parserOptions, $firstRev );
		$this->assertNull( $cachedOutput );
	}

	/**
	 * Tests that output for an old revision is fetched from the secondary parser cache if possible.
	 */
	public function testOldRevisionUseCached() {
		// Allow only one render call, use default caches
		$access = $this->getParserOutputAccessWithCache( null, null, 1 );

		$parserOptions = $this->getParserOptions();
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'First' );
		$oldRev = $page->getRevisionRecord();

		$this->editPage( $page, 'Second' );

		$firstStatus = $access->getParserOutput( $page, $parserOptions, $oldRev );

		// The second call should use cached output
		$secondStatus = $access->getParserOutput( $page, $parserOptions, $oldRev );
		$this->assertSameHtml( $firstStatus, $secondStatus );
	}

	/**
	 * Tests that output for an old revision is fetched from the secondary parser cache if possible.
	 */
	public function testOldRevisionDisableCached() {
		// Use default caches, but expiry 0 for the secondary cache
		$access = $this->getParserOutputAccessWithCache(
			null,
			$this->getRevisionOutputCache( null, 0 )
		);

		$parserOptions = $this->getParserOptions();
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'First' );
		$oldRev = $page->getRevisionRecord();

		$this->editPage( $page, 'Second' );
		$access->getParserOutput( $page, $parserOptions, $oldRev );

		// Should not be cached!
		$cachedOutput = $access->getCachedParserOutput( $page, $parserOptions, $oldRev );
		$this->assertNull( $cachedOutput );
	}

	/**
	 * Tests that the secondary cache for output for old revisions is split on parser options.
	 */
	public function testOldRevisionCacheSplit() {
		$access = $this->getParserOutputAccessWithCache();

		$frenchOptions = ParserOptions::newFromAnon();
		$frenchOptions->setUserLang( 'fr' );

		$tongaOptions = ParserOptions::newFromAnon();
		$tongaOptions->setUserLang( 'to' );

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Test {{int:ok}}!' );
		$oldRev = $page->getRevisionRecord();

		$this->editPage( $page, 'Latest Test' );

		$frenchResult = $access->getParserOutput( $page, $frenchOptions, $oldRev );
		$this->assertContainsHtml( 'Test', $frenchResult );

		// Check that French output was cached
		$cachedFrenchOutput =
			$access->getCachedParserOutput( $page, $frenchOptions, $oldRev );
		$this->assertNotNull( $cachedFrenchOutput, 'French output should be in the cache' );

		// check that we don't get the French output when asking for Tonga
		$cachedTongaOutput =
			$access->getCachedParserOutput( $page, $tongaOptions, $oldRev );
		$this->assertNull( $cachedTongaOutput, 'Tonga output should not be in the cache yet' );

		// check that we can generate the Tonga output, and it's different from French
		$tongaResult = $access->getParserOutput( $page, $tongaOptions, $oldRev );
		$this->assertContainsHtml( 'Test', $tongaResult );
		$this->assertNotSameHtml(
			$frenchResult,
			$tongaResult,
			'Tonga output should be different from French'
		);

		// check that the Tonga output is cached
		$cachedTongaOutput =
			$access->getCachedParserOutput( $page, $tongaOptions, $oldRev );
		$this->assertNotNull( $cachedTongaOutput, 'Tonga output should be in the cache' );
	}

	/**
	 * Tests that a RevisionRecord with no ID can be rendered if OPT_NO_CACHE is set.
	 */
	public function testFakeRevisionNoCache() {
		$access = $this->getParserOutputAccessWithCache();

		$page = $this->getExistingTestPage( __METHOD__ );
		$rev = $this->makeFakeRevision( $page, 'fake text' );

		// Render fake
		$parserOptions = $this->getParserOptions();
		$fakeResult = $access->getParserOutput(
			$page,
			$parserOptions,
			$rev,
			// test multi-bit options key
			[ ParserOutputAccess::OPT_NO_CACHE => true ]
		);
		$this->assertContainsHtml( 'fake text', $fakeResult );

		// check that fake output isn't cached
		$cachedOutput = $access->getCachedParserOutput( $page, $parserOptions );
		if ( $cachedOutput ) {
			// we may have a cache entry for original edit
			$this->assertNotSameHtml( $fakeResult, $cachedOutput );
		}
	}

	/**
	 * Tests that a RevisionRecord with no ID cannot be rendered if OPT_NO_CACHE is not set.
	 */
	public function testFakeRevisionError() {
		$access = $this->getParserOutputAccess();
		$parserOptions = $this->getParserOptions();

		$page = $this->getExistingTestPage( __METHOD__ );
		$rev = $this->makeFakeRevision( $page, 'fake text' );

		// Render should fail
		$this->expectException( InvalidArgumentException::class );
		$access->getParserOutput( $page, $parserOptions, $rev );
	}

	/**
	 * Tests that trying to render a RevisionRecord for another page will throw an exception.
	 */
	public function testPageIdMismatchError() {
		$access = $this->getParserOutputAccess();
		$parserOptions = $this->getParserOptions();

		$page1 = $this->getExistingTestPage( __METHOD__ . '-1' );
		$page2 = $this->getExistingTestPage( __METHOD__ . '-2' );

		$this->expectException( InvalidArgumentException::class );
		$access->getParserOutput( $page1, $parserOptions, $page2->getRevisionRecord() );
	}

	/**
	 * Tests that trying to render a non-existing page will be reported as an error.
	 */
	public function testNonExistingPage() {
		$access = $this->getParserOutputAccess();

		$page = $this->getNonexistingTestPage( __METHOD__ );

		$parserOptions = $this->getParserOptions();
		$status = $access->getParserOutput( $page, $parserOptions );
		$this->assertStatusError( 'nopagetext', $status );
	}

	public static function providePoolWorkDirty() {
		yield [ Status::newGood( PoolCounter::QUEUE_FULL ), false, 'view-pool-overload' ];
		yield [ Status::newGood( PoolCounter::TIMEOUT ), false, 'view-pool-overload' ];
		yield [ Status::newGood( PoolCounter::TIMEOUT ), true, 'view-pool-contention' ];
	}

	/**
	 * Tests that under some circumstances, stale cache entries will be returned,
	 * but get flagged as "dirty".
	 *
	 * @dataProvider providePoolWorkDirty
	 */
	public function testPoolWorkDirty( $status, $fastStale, $expectedMessage ) {
		$this->overrideConfigValues( [
			MainConfigNames::ParserCacheExpireTime => 60,
		] );

		$cache = new HashBagOStuff();

		MWTimestamp::setFakeTime( '2020-04-04T01:02:03' );

		$access = $this->getParserOutputAccess( [
			'poolCounterFactory' => $this->makePoolCounterFactory( [
				'mockAcquire' => Status::newGood( PoolCounter::LOCKED ),
				'fastStale' => $fastStale
			], 1 ),
			'parserCache' => $cache
		] );

		// generate a result in the cache
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$parserOptions = $this->getParserOptions();
		$options = [
			ParserOutputAccess::OPT_POOL_COUNTER
				=> ParserOutputAccess::POOL_COUNTER_ARTICLE_VIEW,
			ParserOutputAccess::OPT_POOL_COUNTER_FALLBACK => true
		];

		$result = $access->getParserOutput(
			$page,
			$parserOptions,
			null,
			$options
		);
		$this->assertContainsHtml( 'World', $result, 'fresh result' );

		$testingAccess = TestingAccessWrapper::newFromObject( $access );
		$testingAccess->localCache->clear();
		$this->flushStats();

		$access = $this->getParserOutputAccess( [
			'poolCounterFactory' => $this->makePoolCounterFactory( [
				'mockAcquire' => $status,
				'fastStale' => $fastStale
			], 1 ),
			'parserCache' => $cache
		] );

		// expire parser cache
		MWTimestamp::setFakeTime( '2020-05-05T01:02:03' );

		$parserOptions = $this->getParserOptions();
		$cachedResult = $access->getParserOutput(
			$page,
			$parserOptions,
			null,
			$options
		);
		$this->assertContainsHtml( 'World', $cachedResult, 'cached result' );

		$this->assertStatusWarning( $expectedMessage, $cachedResult );
		$this->assertStatusWarning( 'view-pool-dirty-output', $cachedResult );

		$this->assertStatsKeyContains( '#pool:articleview', 'Count poolcoutner work' );
		$this->assertStatsKeyContains( 'status:miss,reason:expired', 'Count expired' );
	}

	/**
	 * Tests that the stale fallback uses the output from the parser cache
	 * when the postprocessing cache has no entry. The default
	 * $wgParserCacheFilterConfig does not save entries in the postprocessing
	 * cache (T432762).
	 */
	public function testPoolWorkDirtyPostproc() {
		$this->overrideConfigValues( [
			MainConfigNames::ParserCacheExpireTime => 60,
		] );

		$primaryCache = $this->getParserCache( 'test', new HashBagOStuff() );
		// This cache does not keep entries, as the filter config does.
		$postprocCache = $this->getParserCache( 'test', new EmptyBagOStuff() );
		$parserCacheFactory = $this->createMock( ParserCacheFactory::class );
		$parserCacheFactory->method( 'getParserCache' )
			->willReturnCallback(
				static fn ( $cacheName ) => str_starts_with(
					$cacheName, ParserOutputAccess::POSTPROC_CACHE_PREFIX
				) ? $postprocCache : $primaryCache
			);
		$parserCacheFactory->method( 'getRevisionOutputCache' )
			->willReturn( $this->getRevisionOutputCache( new EmptyBagOStuff() ) );

		MWTimestamp::setFakeTime( '2020-04-04T01:02:03' );

		$access = $this->getParserOutputAccess( [
			'poolCounterFactory' => $this->makePoolCounterFactory( [
				'mockAcquire' => Status::newGood( PoolCounter::LOCKED ),
			], 1 ),
			'parserCacheFactory' => $parserCacheFactory,
		] );

		// Generate a result in the parser cache.
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, "== Hello ==\nHello ''World''!" );

		$parserOptions = $this->getParserOptions();
		$parserOptions->enablePostproc();
		$options = [
			ParserOutputAccess::OPT_POOL_COUNTER
				=> ParserOutputAccess::POOL_COUNTER_ARTICLE_VIEW,
			ParserOutputAccess::OPT_POOL_COUNTER_FALLBACK => true
		];

		$result = $access->getParserOutput( $page, $parserOptions, null, $options );
		$this->assertContainsHtml( 'World', $result, 'fresh result', false );

		$access = $this->getParserOutputAccess( [
			'poolCounterFactory' => $this->makePoolCounterFactory( [
				'mockAcquire' => Status::newGood( PoolCounter::QUEUE_FULL ),
			], 1 ),
			'parserCacheFactory' => $parserCacheFactory,
		] );

		// Expire the parser cache.
		MWTimestamp::setFakeTime( '2020-05-05T01:02:03' );

		$parserOptions = $this->getParserOptions();
		$parserOptions->enablePostproc();
		$cachedResult = $access->getParserOutput( $page, $parserOptions, null, $options );
		$this->assertStatusWarning( 'view-pool-overload', $cachedResult );
		$this->assertStatusWarning( 'view-pool-dirty-output', $cachedResult );
		$this->assertContainsHtml( 'World', $cachedResult, 'cached result', false );
		// The fallback output must have the postprocessing applied.
		$this->assertContainsHtml(
			'<span class="mw-editsection">', $cachedResult, 'postprocessed', false
		);
	}

	public static function provideOutputSavedDuringPoolCounterAcquire() {
		return [
			// Another process did the work (acquire returns DONE), so
			// doCachedWork() reads the entry. We already read the
			// outdated metadata for that entry when we first looked
			// in the cache.
			'canonical request, canonical entry, acquire returns DONE' => [
				false, false, PoolCounter::DONE,
			],
			'postproc request, postproc entry, acquire returns DONE' => [
				true, true, PoolCounter::DONE,
			],
			// We get the lock (acquire returns LOCKED), so
			// renderRevision() reads the canonical entry, which
			// another request can have saved (an API request, say, or
			// a postproc request with another skin). There is no
			// postproc entry, so the stale fallback is what read the
			// outdated canonical metadata.
			'postproc request, canonical entry, acquire returns LOCKED' => [
				true, false, PoolCounter::LOCKED,
			],
			// This test asserts that a reparse will not happen, but cases like
			//   "postproc request, postproc entry, acquire returned LOCKED"
			// result in an *acceptable* reparse: either because
			// workers > 1, or because of the gap between check and
			// lock acquire, it's possible that we reparse even if valid
			// contents could have been present in the cache. If we decide to
			// change that behavior in the future (ie, by adding an
			// additional cache check after the lock has been acquired)
			// these cases could be added to this provider.
		];
	}

	/**
	 * Another host saves output for the latest revision while we are
	 * acquiring the PoolCounter lock. We must use that output, and
	 * not render the page and write to the parser cache again, even
	 * though this process has already read the metadata of the entry
	 * for the previous revision.
	 *
	 * This test is only necessary because of the existence of
	 * process-local ParserCache::metadataProcCache and could be
	 * removed if it was.
	 *
	 * @dataProvider provideOutputSavedDuringPoolCounterAcquire
	 * @param bool $requestIsPostproc Whether we request postprocessed output
	 * @param bool $entryIsPostproc Whether the other host saves postprocessed
	 *   output, rather than canonical output
	 * @param int $acquireResult What the blocking acquire returns
	 */
	public function testUseOutputSavedDuringPoolCounterAcquire(
		bool $requestIsPostproc,
		bool $entryIsPostproc,
		int $acquireResult
	) {
		// Separate caches, as in production: if the fallback found
		// the entry in the postproc cache, it would never read the
		// canonical one.
		$canonicalBag = new HashBagOStuff();
		$postprocBag = new HashBagOStuff();
		$canonicalCache = $this->getParserCache( 'test', $canonicalBag );
		$postprocCache = $this->getParserCache( 'test', $postprocBag );
		$parserCacheFactory = $this->createMock( ParserCacheFactory::class );
		$parserCacheFactory->method( 'getParserCache' )
			->willReturnCallback(
				static fn ( $cacheName ) => str_starts_with(
					$cacheName, ParserOutputAccess::POSTPROC_CACHE_PREFIX
				) ? $postprocCache : $canonicalCache
			);

		$page = $this->getExistingTestPage( __METHOD__ );
		$entryBag = $entryIsPostproc ? $postprocBag : $canonicalBag;
		$entryOptions = $this->getParserOptions();
		if ( $entryIsPostproc ) {
			$entryOptions->enablePostproc();
		}

		// Simulate a concurrent parse from another host by creating
		// separate cache objects that share our same backing storage.
		$otherHostCache = $this->getParserCache( 'test', $entryBag );
		$otherHostSave = static function ( string $text ) use ( $otherHostCache, $page, $entryOptions ) {
			$otherHostCache->save( new ParserOutput( $text ), $page, $entryOptions );
		};

		// This entry is outdated by the time this process looks in the cache
		$otherHostSave( 'from the previous revision' );
		$this->editPage( $page, 'new text' );

		$poolCounter = new class( $acquireResult, $otherHostSave ) extends MockPoolCounterFailing {
			public function __construct(
				private readonly int $acquireResult,
				private readonly Closure $otherHostSave
			) {
				parent::__construct( [
					// With fastStale, PoolCounterWork tries the stale
					// fallback before the blocking acquire. Only the
					// LOCKED case needs this.
					'fastStale' => true,
					// mockAcquire is for acquireForMe(): if
					// doCachedWork() does not find the output after
					// DONE, we get the lock and render the page.
					'mockAcquire' => Status::newGood( PoolCounter::LOCKED ),
				], 'ArticleView', 'test-key' );
			}

			/** @inheritDoc */
			public function acquireForAnyone( $timeout = null ) {
				if ( $timeout === 0 ) {
					return Status::newGood( PoolCounter::TIMEOUT );
				}
				( $this->otherHostSave )( 'from the other host' );
				return Status::newGood( $this->acquireResult );
			}
		};

		// The client recently edited, so the fallback reads the outdated
		// output but declines it, and we go on to the blocking acquire.
		$chronologyProtector = $this->createNoOpMock(
			ChronologyProtector::class, [ 'getTouched' ],
		);
		$chronologyProtector->method( 'getTouched' )->willReturn( true );

		$access = $this->getParserOutputAccess( [
			'poolCounterFactory' => $this->makePoolCounterFactory( $poolCounter ),
			'parserCacheFactory' => $parserCacheFactory,
			'chronologyProtector' => $chronologyProtector,
			'maxRenderCalls' => 0,
		] );

		$parserOptions = $this->getParserOptions();
		if ( $requestIsPostproc ) {
			$parserOptions->enablePostproc();
		}
		$status = $access->getParserOutput( $page, $parserOptions, null, [
			ParserOutputAccess::OPT_POOL_COUNTER => ParserOutputAccess::POOL_COUNTER_ARTICLE_VIEW,
			ParserOutputAccess::OPT_POOL_COUNTER_FALLBACK => true,
		] );

		$this->assertStatusGood( $status );
		$this->assertContainsHtml( 'from the other host', $status, 'not rendered again', false );
		$this->assertSame(
			'from the other host',
			$this->getParserCache( 'test', $entryBag )->get( $page, $entryOptions )->getContentHolderText(),
			'not saved again'
		);
	}

	/**
	 * Tests that a failure to acquire a work lock will be reported as an error if no
	 * stale output can be returned.
	 */
	public function testPoolWorkTimeout() {
		$this->overrideConfigValues( [
			MainConfigNames::ParserCacheExpireTime => 60,
		] );

		$access = $this->getParserOutputAccess( [
			'poolCounterFactory' => $this->makePoolCounterFactory(
				[ 'mockAcquire' => Status::newGood( PoolCounter::TIMEOUT ) ],
				1
			),
		] );

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$parserOptions = $this->getParserOptions();
		$result = $access->getParserOutput(
			$page,
			$parserOptions,
			null,
			[ ParserOutputAccess::OPT_POOL_COUNTER => ParserOutputAccess::POOL_COUNTER_ARTICLE_VIEW ]
		);
		$this->assertStatusError( 'pool-timeout', $result );

		$this->assertStatsKeyContains(
			'#pool:articleview',
			'Should count poolcounter work'
		);
	}

	/**
	 * Tests that a PoolCounter error does not prevent output from being generated.
	 */
	public function testPoolWorkError() {
		$this->overrideConfigValues( [
			MainConfigNames::ParserCacheExpireTime => 60,
		] );

		$access = $this->getParserOutputAccess(	[
			'poolCounter' => $this->makePoolCounter(
				[ 'mockAcquire' => Status::newFatal( 'some-error' ) ]
			)
		] );

		$page = $this->getNonexistingTestPage( __METHOD__ );
		$this->editPage( $page, 'Hello \'\'World\'\'!' );

		$parserOptions = $this->getParserOptions();
		$result = $access->getParserOutput( $page, $parserOptions );
		$this->assertContainsHtml( 'World', $result );

		$this->assertStatsKeyContains( '#pool:none', 'Should count direct render' );
		$this->assertStatsKeyNotContains(
			'#pool:articleview',
			'Should not count poolcounter work'
		);
	}

	public function testParsoidCacheSplit() {
		$this->overrideConfigValue( MainConfigNames::SplitParsoidParserCache, true );
		$parserCacheFactory = $this->createMock( ParserCacheFactory::class );
		$revisionOutputCache = $this->getRevisionOutputCache( new HashBagOStuff() );
		$caches = [
			$this->getParserCache( 'test', new HashBagOStuff() ),
			$this->getParserCache( 'test', new HashBagOStuff() ),
		];
		$calls = [];
		$parserCacheFactory
			->method( 'getParserCache' )
			->willReturnCallback( static function ( $cacheName ) use ( &$calls, $caches ) {
				static $cacheList = [];
				$calls[] = $cacheName;
				$which = array_search( $cacheName, $cacheList );
				if ( $which === false ) {
					$which = count( $cacheList );
					$cacheList[] = $cacheName;
				}
				return $caches[$which];
			} );
		$parserCacheFactory
			->method( 'getRevisionOutputCache' )
			->willReturn( $revisionOutputCache );

		$access = $this->getParserOutputAccess( [
			'parserCacheFactory' => $parserCacheFactory
		] );
		$parserOptions0 = $this->getParserOptions();
		$parserOptions0->setUseParsoid( false );
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$output = $access->getCachedParserOutput( $page, $parserOptions0 );
		$this->assertNull( $output );
		// $calls[0] will remember what cache name we used.
		$this->assertCount( 1, $calls );

		$parserOptions1 = $this->getParserOptions();
		$parserOptions1->setUseParsoid();
		$output = $access->getCachedParserOutput( $page, $parserOptions1 );
		$this->assertNull( $output );
		$this->assertCount( 2, $calls );
		// Check that we used a different cache name this time.
		$this->assertNotEquals( $calls[1], $calls[0], "Should use different caches" );

		// Try this again, with actual content.
		$calls = [];
		$this->editPage( $page, "__NOTOC__" );
		$status0 = $access->getParserOutput( $page, $parserOptions0 );
		$this->assertContainsHtml( '<div class="mw-content-ltr mw-parser-output" lang="en" dir="ltr"></div>', $status0 );
		$status1 = $access->getParserOutput( $page, $parserOptions1 );
		$this->assertContainsHtml( '<meta property="mw:PageProp/notoc"', $status1 );
		$this->assertNotSameHtml( $status0, $status1 );
	}

	public function testParsoidRevisionCacheSplit() {
		$this->overrideConfigValue( MainConfigNames::SplitParsoidParserCache, true );
		$parserCacheFactory = $this->createMock( ParserCacheFactory::class );
		$parserCache = $this->getParserCache( 'test', new HashBagOStuff() );
		$caches = [
			$this->getRevisionOutputCache( new HashBagOStuff() ),
			$this->getRevisionOutputCache( new HashBagOStuff() ),
		];
		$calls = [];
		$parserCacheFactory
			->method( 'getParserCache' )
			->willReturn( $parserCache );
		$parserCacheFactory
			->method( 'getRevisionOutputCache' )
			->willReturnCallback( static function ( $cacheName ) use ( &$calls, $caches ) {
				static $cacheList = [];
				$calls[] = $cacheName;
				$which = array_search( $cacheName, $cacheList );
				if ( $which === false ) {
					$which = count( $cacheList );
					$cacheList[] = $cacheName;
				}
				return $caches[$which];
			} );

		$access = $this->getParserOutputAccess( [
			'parserCacheFactory' => $parserCacheFactory
		] );
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$firstRev = $this->editPage( $page, 'First __NOTOC__' )->getNewRevision();
		$secondRev = $this->editPage( $page, 'Second __NOTOC__' )->getNewRevision();

		$parserOptions0 = $this->getParserOptions();
		$parserOptions0->setUseParsoid( false );
		$status = $access->getParserOutput( $page, $parserOptions0, $firstRev );
		$this->assertContainsHtml( 'First', $status );
		// Check that we used the "not parsoid" revision cache
		$this->assertNotEmpty( $calls );
		$notParsoid = $calls[0];
		$this->assertEquals( array_fill( 0, count( $calls ), $notParsoid ), $calls );

		$calls = [];
		$parserOptions1 = $this->getParserOptions();
		$parserOptions1->setUseParsoid();
		$status = $access->getParserOutput( $page, $parserOptions1, $firstRev );
		$this->assertContainsHtml( 'First', $status );
		$this->assertContainsHtml( '<meta property="mw:PageProp/notoc"', $status );
		$this->assertNotEmpty( $calls );
		$parsoid = $calls[0];
		$this->assertNotEquals( $notParsoid, $parsoid, "Should use different caches" );
		$this->assertEquals( array_fill( 0, count( $calls ), $parsoid ), $calls );
	}

	public static function provideUseParsoid(): array {
		return [
			'Use Parsoid' => [ true ],
			'Use Legacy' => [ false ],
		];
	}

	/**
	 * @dataProvider provideUseParsoid
	 */
	public function testPostprocCacheSplit( bool $useParsoid ) {
		$parserCacheFactory = $this->createMock( ParserCacheFactory::class );
		$revisionOutputCache = $this->getRevisionOutputCache( new HashBagOStuff() );
		$caches = [
			$this->getParserCache( 'test', new HashBagOStuff() ),
			$this->getParserCache( 'test', new HashBagOStuff() ),
		];
		$calls = [];
		$parserCacheFactory
			->method( 'getParserCache' )
			->willReturnCallback( static function ( $cacheName ) use ( &$calls, $caches ) {
				static $cacheList = [];
				$calls[] = $cacheName;
				$which = array_search( $cacheName, $cacheList );
				if ( $which === false ) {
					$which = count( $cacheList );
					$cacheList[] = $cacheName;
				}
				return $caches[$which];
			} );
		$parserCacheFactory
			->method( 'getRevisionOutputCache' )
			->willReturn( $revisionOutputCache );

		$access = $this->getParserOutputAccess( [
			'parserCacheFactory' => $parserCacheFactory
		] );
		$parserOptions0 = $this->getParserOptions();
		$parserOptions0->setUseParsoid( $useParsoid );
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$output = $access->getCachedParserOutput( $page, $parserOptions0 );
		$this->assertNull( $output );
		// $calls[0] will remember what cache name we used.
		$this->assertCount( 1, $calls );

		$parserOptions1 = $this->getParserOptions();
		$parserOptions1->setUseParsoid( $useParsoid );
		$parserOptions1->enablePostproc();
		$output = $access->getCachedParserOutput( $page, $parserOptions1 );
		$this->assertNull( $output );
		$this->assertCount( 2, $calls );
		// Check that we used a different cache name this time.
		$this->assertNotEquals( $calls[1], $calls[0], "Should use different caches" );

		// Try this again, with actual content.
		$calls = [];
		$this->editPage( $page, "== Hello ==" );
		$status0 = $access->getParserOutput( $page, $parserOptions0 );
		if ( !$useParsoid ) {
			$this->assertContainsHtml( '<mw:editsection page="', $status0, '', false );
		}
		$status1 = $access->getParserOutput( $page, $parserOptions1 );
		$this->assertContainsHtml( '<div class="mw-heading mw-heading2"><h2 id="Hello">Hello</h2><span class="mw-editsection">', $status1, '', false );
		$this->assertNotSameHtml( $status0, $status1, '', false );
	}

	public function testPostprocOptionsCacheSplit() {
		$this->overrideConfigValue( MainConfigNames::SplitParsoidParserCache, true );
		$parserCacheFactory = $this->createMock( ParserCacheFactory::class );
		$caches = [
			$this->getParserCache( 'test', new HashBagOStuff() ),
			$this->getParserCache( 'test', new HashBagOStuff() ),
		];
		$calls = [];
		$parserCacheFactory
			->method( 'getParserCache' )
			->willReturnCallback( static function ( $cacheName ) use ( &$calls, $caches ) {
				static $cacheList = [];
				$calls[] = $cacheName;
				$which = array_search( $cacheName, $cacheList );
				if ( $which === false ) {
					$which = count( $cacheList );
					$cacheList[] = $cacheName;
				}
				return $caches[$which];
			} );

		$access = $this->getParserOutputAccess( [
			'parserCacheFactory' => $parserCacheFactory
		] );
		$parserOptions0 = $this->getParserOptions();
		$page = $this->getExistingTestPage( __METHOD__ );

		$calls = [];
		$this->editPage( $page, "__TOC__\n== one ==" );
		$parserOptions0->enablePostproc();
		$parserOptions0->setUseParsoid();
		$parserOptions0->setOption( 'injectTOC', false );

		$calls = [];
		$status0 = $access->getParserOutput( $page, $parserOptions0, $page->getRevisionRecord() );
		$this->assertContainsHtml( '<meta property="mw:PageProp/toc"', $status0, '', false );
		$this->assertArrayEquals(
			[ 'postproc-parsoid-pcache', 'postproc-parsoid-pcache', 'parsoid-pcache',
				'parsoid-pcache', 'parsoid-pcache', 'parsoid-pcache', 'postproc-parsoid-pcache',
				'postproc-parsoid-pcache' ],
			$calls, true
		);

		$calls = [];
		$access->getParserOutput( $page, $parserOptions0, $page->getRevisionRecord() );
		$this->assertArrayEquals( [ 'postproc-parsoid-pcache' ], $calls, true );

		$parserOptions1 = $this->getParserOptions();
		$parserOptions1->enablePostproc();
		$parserOptions1->setUseParsoid();
		$parserOptions1->setOption( 'injectTOC', true );

		$calls = [];
		$status1 = $access->getParserOutput( $page, $parserOptions1, $page->getRevisionRecord() );
		$this->assertArrayEquals( [ 'postproc-parsoid-pcache', 'postproc-parsoid-pcache', 'parsoid-pcache', 'postproc-parsoid-pcache',
			'postproc-parsoid-pcache' ],
			$calls, true );
		$this->assertContainsHtml( '<div id="toc"', $status1, '', false );
		$calls = [];
		$access->getParserOutput( $page, $parserOptions1, $page->getRevisionRecord() );
		$this->assertArrayEquals( [ 'postproc-parsoid-pcache' ], $calls, true );
	}

	public function testPostprocOptionsUnsafeCache() {
		$this->overrideConfigValue( MainConfigNames::SplitParsoidParserCache, true );
		$parserCacheFactory = $this->createMock( ParserCacheFactory::class );
		$caches = [
			$this->getParserCache( 'test', new HashBagOStuff() ),
			$this->getParserCache( 'test', new HashBagOStuff() ),
		];
		$calls = [];
		$parserCacheFactory
			->method( 'getParserCache' )
			->willReturnCallback( static function ( $cacheName ) use ( &$calls, $caches ) {
				static $cacheList = [];
				$calls[] = $cacheName;
				$which = array_search( $cacheName, $cacheList );
				if ( $which === false ) {
					$which = count( $cacheList );
					$cacheList[] = $cacheName;
				}
				return $caches[$which];
			} );

		$access = $this->getParserOutputAccess( [
			'parserCacheFactory' => $parserCacheFactory
		] );
		$parserOptions0 = $this->getParserOptions();
		$page = $this->getExistingTestPage( __METHOD__ );

		$calls = [];
		$this->editPage( $page, "__TOC__\n== one ==" );

		$parserOptions0->enablePostproc();
		$parserOptions0->setUseParsoid();
		$parserOptions0->setOption( 'wrapperDivClass', 'plop' );

		$calls = [];
		$access->getParserOutput( $page, $parserOptions0, $page->getRevisionRecord() );
		$this->assertArrayEquals(
			[ 'postproc-parsoid-pcache', 'postproc-parsoid-pcache', 'parsoid-pcache', 'parsoid-pcache',
				'parsoid-pcache', 'parsoid-pcache', 'postproc-parsoid-pcache', 'postproc-parsoid-pcache' ],
			$calls, true
		);

		$calls = [];
		$access->getParserOutput( $page, $parserOptions0, $page->getRevisionRecord() );
		$this->assertArrayEquals(
			[ 'postproc-parsoid-pcache', 'postproc-parsoid-pcache',
				'parsoid-pcache', 'postproc-parsoid-pcache', 'postproc-parsoid-pcache' ], $calls, true );

		$parserOptions1 = $this->getParserOptions();
		$parserOptions1->enablePostproc();
		$parserOptions1->setUseParsoid();

		$calls = [];
		$access->getParserOutput( $page, $parserOptions1, $page->getRevisionRecord() );
		$this->assertArrayEquals(
			[ 'postproc-parsoid-pcache', 'postproc-parsoid-pcache', 'parsoid-pcache', 'postproc-parsoid-pcache',
				'postproc-parsoid-pcache' ],
			$calls, true
		);

		$calls = [];
		$access->getParserOutput( $page, $parserOptions1, $page->getRevisionRecord() );
		$this->assertArrayEquals( [ 'postproc-parsoid-pcache' ], $calls, true );
	}

	/**
	 * @dataProvider provideUseParsoid
	 */
	public function testPostprocRevisionCacheSplit( bool $useParsoid ) {
		$parserCacheFactory = $this->createMock( ParserCacheFactory::class );
		$parserCache = $this->getParserCache( 'test', new HashBagOStuff() );
		$caches = [
			$this->getRevisionOutputCache( new HashBagOStuff() ),
			$this->getRevisionOutputCache( new HashBagOStuff() ),
		];
		$calls = [];
		$parserCacheFactory
			->method( 'getParserCache' )
			->willReturn( $parserCache );
		$parserCacheFactory
			->method( 'getRevisionOutputCache' )
			->willReturnCallback( static function ( $cacheName ) use ( &$calls, $caches ) {
				static $cacheList = [];
				$calls[] = $cacheName;
				$which = array_search( $cacheName, $cacheList );
				if ( $which === false ) {
					$which = count( $cacheList );
					$cacheList[] = $cacheName;
				}
				return $caches[$which];
			} );

		$access = $this->getParserOutputAccess( [
			'parserCacheFactory' => $parserCacheFactory
		] );
		$page = $this->getNonexistingTestPage( __METHOD__ );
		$firstRev = $this->editPage( $page, '== First ==' )->getNewRevision();
		$secondRev = $this->editPage( $page, '== Second ==' )->getNewRevision();

		$parserOptions0 = $this->getParserOptions();
		$parserOptions0->setUseParsoid( $useParsoid );
		$parserOptions0->setOption( 'includeDebugInfo', false );
		$status = $access->getParserOutput( $page, $parserOptions0, $firstRev );
		$this->assertContainsHtml( 'First', $status );
		// Check that we used the "not postproc" revision cache
		$this->assertNotEmpty( $calls );
		$notPostproc = $calls[0];
		$this->assertEquals( array_fill( 0, count( $calls ), $notPostproc ), $calls );
		$callsNotPostproc = count( $calls );

		$calls = [];
		$parserOptions1 = $this->getParserOptions();
		$parserOptions1->setUseParsoid( $useParsoid );
		$parserOptions1->setOption( 'includeDebugInfo', false );
		$parserOptions1->enablePostproc();
		$status = $access->getParserOutput( $page, $parserOptions1, $firstRev );
		$this->assertContainsHtml( 'First', $status, '', false );
		$this->assertContainsHtml( '<div class="mw-heading mw-heading2"><h2 id="First">First</h2><span class="mw-editsection">', $status, '', false );
		$this->assertNotEmpty( $calls );
		$postproc = $calls[0];
		$this->assertNotEquals( $notPostproc, $postproc, "Should use different caches" );
		$this->assertEquals( $callsNotPostproc, array_count_values( $calls )[$postproc] );
	}

	///////////////////////////////////////////////

	/**
	 * Test that cache miss is not cached in-process, so we can fetch
	 * a parse cached by other pool work after waiting for a lock. See T277829
	 */
	public function testFetchAfterMissWithLock() {
		$bag = new HashBagOStuff();
		$popt = ParserOptions::newFromAnon();
		$page = $this->getExistingTestPage( __METHOD__ );

		$access1 = $this->getParserOutputAccess( [
			'parserCache' => $bag
		] );

		// Pretend we're in another process with another ParserCache,
		// but share the backend store
		$access2 = $this->getParserOutputAccess( [
			'parserCache' => $bag
		] );

		$options = [ ParserOutputAccess::OPT_POOL_COUNTER => ParserOutputAccess::POOL_COUNTER_ARTICLE_VIEW ];

		// cache miss
		$this->assertNull( $access1->getCachedParserOutput( $page, $popt, null, $options ) );

		// generate cache entry
		$this->assertNotNull( $access2->getParserOutput( $page, $popt, null, $options ) );

		// cache hit
		$this->assertNotNull( $access1->getCachedParserOutput( $page, $popt, null, $options ) );
	}

	public static function provideFallbackFromOutdatedParserCache() {
		yield 'fallback but no poolcounter' => [
			[ ParserOutputAccess::OPT_POOL_COUNTER_FALLBACK => true ],
			true,
			null // freshly parsed output, no warnings
		];
		yield 'poolcounter but no fallback' => [
			[ ParserOutputAccess::OPT_POOL_COUNTER => 'test' ],
			false,
			'pool-timeout'
		];
		yield 'poolcounter and fallback' => [
			[
				ParserOutputAccess::OPT_POOL_COUNTER => 'test',
				ParserOutputAccess::OPT_POOL_COUNTER_FALLBACK => true
			],
			true,
			'view-pool-dirty-output'
		];
	}

	/**
	 * @dataProvider provideFallbackFromOutdatedParserCache
	 */
	public function testFallbackFromOutdatedParserCache( $options, $expectedOk, $expectedMessage ) {
		// Fake Unix timestamps
		$lastWrite = 10;
		$outdated = MWTimestamp::convert( TS::MW, $lastWrite );

		$chronologyProtector = $this->createNoOpMock( ChronologyProtector::class, [ 'getTouched' ] );
		$chronologyProtector->method( 'getTouched' )->willReturn( true );

		$output = new ParserOutput( 'cached content' );
		$output->setCacheTime( $outdated );

		$parserCache = $this->createMockParserCache( $output, false );

		// TIMEOUT means that the other process is taking too long
		$access = $this->getParserOutputAccess( [
			'parserCache' => $parserCache,
			'chronologyProtector' => $chronologyProtector,
			'poolCounterStatus' => StatusValue::newGood( PoolCounter::TIMEOUT )
		] );

		$status = $access->getParserOutput(
			$this->getExistingTestPage(),
			$this->getParserOptions(),
			null,
			$options
		);

		if ( $expectedOk ) {
			$this->assertStatusOk( $status );
			$this->assertInstanceOf( ParserOutput::class, $status->getValue() );
		} else {
			$this->assertStatusNotOK( $status );
		}

		if ( $expectedMessage ) {
			$this->assertStatusMessage( $expectedMessage, $status );
		}
	}

	public function testFallbackFromMoreRecentParserCache() {
		// Fake Unix timestamp
		$cacheTime = MWTimestamp::convert( TS::MW, 1301648400 );

		$chronologyProtector = $this->createNoOpMock( ChronologyProtector::class, [ 'getTouched' ] );
		$chronologyProtector->method( 'getTouched' )->willReturn( false );

		$output = new ParserOutput( 'hello world' );
		$output->setCacheTime( $cacheTime );

		$parserCache = $this->createMockParserCache( $output, true );

		// TIMEOUT means that the other process is taking too long
		$access = $this->getParserOutputAccess( [
			'parserCache' => $parserCache,
			'chronologyProtector' => $chronologyProtector,
			'poolCounterStatus' => StatusValue::newGood( PoolCounter::TIMEOUT )
		] );

		$page = $this->getExistingTestPage();
		$status = $access->getParserOutput(
			$page,
			$this->getParserOptions(),
			null,
			// Note that OPT_FOR_ARTICLE_VIEW implies OPT_POOL_COUNTER_FALLBACK.
			[
				ParserOutputAccess::OPT_NO_CHECK_CACHE => true,
				ParserOutputAccess::OPT_FOR_ARTICLE_VIEW => true,
			]
		);

		$this->assertStatusOk( $status );
		$this->assertInstanceOf( ParserOutput::class, $status->getValue() );
		$this->assertStatusWarning( 'view-pool-contention', $status );
	}

	public function testTimeoutWithoutFallback() {
		$parserCache = $this->createMockParserCache( null, false );

		$access = $this->getParserOutputAccess( [
			'parserCache' => $parserCache,
			'poolCounterStatus' => StatusValue::newGood( PoolCounter::TIMEOUT )
		] );

		$status = $access->getParserOutput(
			$this->getExistingTestPage(),
			$this->getParserOptions(),
			null,
			[ ParserOutputAccess::OPT_POOL_COUNTER => ParserOutputAccess::POOL_COUNTER_ARTICLE_VIEW ]
		);

		$this->assertStatusNotOK( $status );
		$this->assertStatusMessage( 'pool-timeout', $status );
	}

	public function testDoesNotCacheNotSafe() {
		$page = $this->getExistingTestPage( __METHOD__ );

		$parserOptions = ParserOptions::newFromAnon();
		$parserOptions->setWrapOutputClass( 'wrapwrap' ); // Not safe to cache!

		$access = $this->getParserOutputAccess();

		$status = $access->getParserOutput(
			$page,
			$parserOptions,
		);

		$this->assertStatusGood( $status );

		// Cache hit, because it's in the local cache (T301310)
		$cached = $access->getCachedParserOutput(
			$page,
			$parserOptions,
		);
		$this->assertNotNull( $cached );

		// but if we clear the local cache it's not ACTUALLY cached
		$access->clearProcessCache();
		$this->assertNull( $access->getCachedParserOutput(
			$page,
			$parserOptions,
		) );
	}

	public function testRenderFakeRevision() {
		$access = $this->getParserOutputAccess();

		$page = $this->getExistingTestPage();
		$fakeRevision = MutableRevisionRecord::newFromContent( $page, new WikitextContent( 'just a test' ) );

		$status = $access->getParserOutput(
			$page,
			$this->getParserOptions(),
			$fakeRevision,
			// test multi-bit option key!
			[ ParserOutputAccess::OPT_NO_CACHE => true ]
		);

		$this->assertStatusGood( $status );

		$output = $status->getValue();
		$this->assertStringContainsString(
			'just a test',
			$output->getContentHolderText()
		);
	}

	public function testUseOutputFromConcurrentParse() {
		$output = new ParserOutput( __METHOD__ );

		$parserCache = $this->createMockParserCache( $output, true );
		$revisionCache = $this->createMockRevisionOutputCache( $output );

		$access = $this->getParserOutputAccess( [
			'parserCache' => $parserCache,
			'revisionOutputCache' => $revisionCache,
			'poolCounterStatus' => StatusValue::newGood( PoolCounter::DONE )
		] );

		$page = $this->getExistingTestPage();
		$rev1 = $page->getRevisionRecord();
		$rev2 = $this->editPage( $page, 'dummy' )->getNewRevision();

		// test mixing string keys and bit keys
		$options = [
			ParserOutputAccess::OPT_POOL_COUNTER
				=> ParserOutputAccess::POOL_COUNTER_ARTICLE_VIEW,
			ParserOutputAccess::OPT_NO_CHECK_CACHE => true,
		];

		// get current revision output
		$status = $access->getParserOutput(
			$page,
			$this->getParserOptions(),
			null,
			$options
		);

		$this->assertStatusOK( $status );
		$this->assertSame( $output->getContentHolderText(), $status->getValue()->getContentHolderText() );

		// get old revision output
		$status = $access->getParserOutput(
			$page,
			$this->getParserOptions(),
			$rev1,
			$options
		);

		$this->assertStatusOK( $status );
		$this->assertSame( $output->getContentHolderText(), $status->getValue()->getContentHolderText() );
	}

	public function testInvalidate() {
		$parserCacheFactory = $this->createMock( ParserCacheFactory::class );
		$caches = [
			$this->getParserCache( 'test', new HashBagOStuff() ),
			$this->getParserCache( 'test', new HashBagOStuff() ),
			$this->getParserCache( 'test', new HashBagOStuff() ),
		];
		$parserCacheFactory
			->method( 'getParserCache' )
			->willReturnCallback( static function ( $cacheName ) use ( $caches ) {
				static $cacheList = [];
				$which = array_search( $cacheName, $cacheList );
				if ( $which === false ) {
					$which = count( $cacheList );
					$cacheList[] = $cacheName;
				}
				return $caches[$which];
			} );

		$access = $this->getParserOutputAccess( [
			'parserCacheFactory' => $parserCacheFactory
		] );

		$parserOptions = $this->getParserOptions();
		$parserOptions->setUseParsoid( false );
		$page = $this->getExistingTestPage( __METHOD__ );

		// get from the legacy non-postprocessed cache
		$this->assertNull( $access->getCachedParserOutput( $page, $parserOptions ) );
		$this->assertNotNull( $access->getParserOutput( $page, $parserOptions ) );

		$parsoidParserOptions = $this->getParserOptions();
		$parsoidParserOptions->setUseParsoid();
		$postprocParserOptions = $this->getParserOptions();
		$postprocParserOptions->setUseParsoid( false );
		$postprocParserOptions->enablePostproc();

		// parsoid cache and postproc cache still null
		$this->assertNull( $access->getCachedParserOutput( $page, $parsoidParserOptions ) );
		$this->assertNull( $access->getCachedParserOutput( $page, $postprocParserOptions ) );

		// fill in parsoid cache, postproc cache still null
		$this->assertNotNull( $access->getParserOutput( $page, $parsoidParserOptions ) );
		$this->assertNotNull( $access->getCachedParserOutput( $page, $parsoidParserOptions ) );
		$this->assertNull( $access->getCachedParserOutput( $page, $postprocParserOptions ) );

		// fill in postproc cache
		$this->assertNotNull( $access->getParserOutput( $page, $postprocParserOptions ) );
		$this->assertNotNull( $access->getCachedParserOutput( $page, $postprocParserOptions ) );

		// check that we can get the page back from the DB and still have cached content for everything
		$page = $this->getExistingTestPage( __METHOD__ );
		$this->assertNotNull( $access->getCachedParserOutput( $page, $parserOptions ) );
		$this->assertNotNull( $access->getCachedParserOutput( $page, $parsoidParserOptions ) );
		$this->assertNotNull( $access->getCachedParserOutput( $page, $postprocParserOptions ) );

		$cachedTime = $access->getCachedParserOutput( $page, $postprocParserOptions )->getCacheTime();

		// invalidate the cache by indicating the page has been touched one minute after it got cached
		$page->getTitle()->invalidateCache(
			strval( ( new DateTime() )->setTimestamp( intval( $cachedTime ) )
				->modify( "+1 min" )
				->getTimestamp() ) );
		// ensure the DB is actually updated
		DeferredUpdates::doUpdates();

		// clear local POA cache as it is not checked for expiry (should it??)
		$access->clearProcessCache();

		// check that the cache has been cleared for all three parserOptions
		$page = $this->getExistingTestPage( __METHOD__ );
		$this->assertNull( $access->getCachedParserOutput( $page, $parserOptions ) );
		$this->assertNull( $access->getCachedParserOutput( $page, $parsoidParserOptions ) );
		$this->assertNull( $access->getCachedParserOutput( $page, $postprocParserOptions ) );

		// but if we do get PostprocOutput, then we also fill in the cache for the base version
		$this->assertNotNull( $access->getParserOutput( $page, $postprocParserOptions ) );
		$this->assertNotNull( $access->getCachedParserOutput( $page, $parserOptions ) );
	}

	private function flushStats(): void {
		$this->statsHelper->consumeAllFormatted();
	}

	private function assertStatsKeyContains( $key, $message = '' ): void {
		$stats = $this->statsHelper->getAllFormatted();

		if ( $message ) {
			$message = "$message\n";
		}

		$this->assertTrue(
			self::arrayContainsSubstring( $key, $stats ),
			"{$message}Stats should contain $key:\n\t" . implode( "\n\t", $stats )
		);
	}

	private function assertStatsKeyNotContains( $key, $message = '' ): void {
		$stats = $this->statsHelper->getAllFormatted();

		if ( $message ) {
			$message = "$message\n";
		}

		$this->assertFalse(
			self::arrayContainsSubstring(
				$key,
				$this->statsHelper->getAllFormatted()
			),
			"{$message}Stats should not contain $key:\n\t" . implode( "\n\t", $stats )
		);
	}

	private static function arrayContainsSubstring( string $needle, array $array ): bool {
		return array_any( $array, static fn ( $s ) => str_contains( $s, $needle ) );
	}

}
