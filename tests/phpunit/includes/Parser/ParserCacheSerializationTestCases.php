<?php

namespace MediaWiki\Tests\Parser;

use MediaWiki\Debug\MWDebug;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\CacheTime;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Parser\ParserOutputFlags;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Parser\Parsoid\PageBundleParserOutputConverter;
use MediaWiki\Tests\Mocks\Json\JsonDeserializableSubClass;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleValue;
use MediaWiki\Utils\MWTimestamp;
use MediaWikiIntegrationTestCase;
use stdClass;
use Wikimedia\Message\MessageValue;
use Wikimedia\Parsoid\Core\BasePageBundle;
use Wikimedia\Parsoid\Core\DomPageBundle;
use Wikimedia\Parsoid\Core\HtmlPageBundle;
use Wikimedia\Parsoid\Ext\ContentUtils;
use Wikimedia\Parsoid\Mocks\MockSiteConfig;
use Wikimedia\Tests\SerializationTestUtils;
use Wikimedia\Timestamp\TimestampFormat as TS;

/**
 * A collection of serialization test cases for parser cache.
 *
 * Contains a set of acceptance tests for CacheTime and ParserOutput objects.
 * The acceptance tests will be run on instances created by the current code,
 * as well as instances deserialized from stored serializations for various MW
 * versions.
 *
 * Since backwards compatibility for objects stored in ParserCache is necessary,
 * failure of a deserialization test most likely indicates an error in the code.
 * However, since the serialization format may change, thus if proper compatibility
 * logic was added but a serialization test is still failing, you might want to
 * update stored serialized data using the validateSerializationTestData.php
 * script. The same script should be run when more acceptance tests are added
 * to generate and save serialized object, which would be used for acceptance
 * deserialization tests.
 *
 * See:
 * https://www.mediawiki.org/wiki/Manual:Parser_cache/Serialization_compatibility
 *
 * @see SerializationTestTrait
 * @see SerializationTestUtils
 * @see ValidateSerializationTestData
 */
abstract class ParserCacheSerializationTestCases {

	public const FAKE_TIME = 123456789;

	public const FAKE_CACHE_EXPIRY = 42;

	public const FAKE_ASYNC_CACHE_EXPIRY = 3;

	private const MOCK_EXT_DATA = [
		'boolean' => true,
		'null' => null,
		'number' => 42,
		'string' => 'string',
		'array' => [ 1, 2, 3 ],
		'map' => [ 'key' => 'value' ]
	];

	private const MOCK_FALSY_PROPERTIES = [
		'boolean' => false,
		'null' => null,
		'number' => 0,
		'string' => '',
		'numstring' => '0',
		'array' => [],
	];

	private const MOCK_BINARY_PROPERTIES = [
		'empty' => '',
		'\x00' => "\x00",
		'gzip' => "\x1f\x8b\x08\x00\x00\x00\x00\x00\x00\x03\xcb\x48\xcd\xc9\xc9\x57\x28\xcf\x2f'
			. '\xca\x49\x01\x00\x85\x11\x4a\x0d\x0b\x00\x00\x00",
	];

	private const SECTIONS = [
		[
			'toclevel' => 0,
			'line' => 'heading_1',
			'level' => 1,
			'number' => '1.0',
			'index' => 'T-1',
			'fromtitle' => '',
			'byteoffset' => null,
			'anchor' => 'heading_1',
			'linkAnchor' => '#heading_1',
		],
		[
			'toclevel' => 1,
			'line' => 'heading_2',
			'level' => 2,
			'number' => '2.0',
			'index' => 'T-2',
			'fromtitle' => '',
			'byteoffset' => null,
			'anchor' => 'heading_2',
			'linkAnchor' => '#heading_2'
		],
	];

	private const CACHE_TIME = '20010419042521';

	/**
	 * Get acceptance test cases for CacheTime class.
	 * @see SerializationTestTrait::getTestInstancesAndAssertions()
	 * @return array[]
	 */
	public static function getCacheTimeTestCases(): array {
		$cacheTimeWithUsedOptions = new CacheTime();
		$cacheTimeWithUsedOptions->recordOptions( [ 'optA', 'optX' ] );

		$cacheTimeWithTime = new CacheTime();
		$cacheTimeWithTime->setCacheTime( self::CACHE_TIME );

		$cacheExpiry = 10;
		$cacheTimeWithExpiry = new CacheTime();
		$cacheTimeWithExpiry->updateCacheExpiry( $cacheExpiry );

		$cacheRevisionId = 1234;
		$cacheTimeWithRevId = new CacheTime();
		$cacheTimeWithRevId->setCacheRevisionId( $cacheRevisionId );

		$cacheTimeWithExpirySource = new CacheTime();
		$cacheTimeWithExpirySource->updateCacheExpiry( 10, 'source_test' );

		return [
			'empty' => [
				'instance' => new CacheTime(),
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, CacheTime $object ) {
					$testCase->assertSame( self::FAKE_CACHE_EXPIRY, $object->getCacheExpiry() );
					$testCase->assertNull( $object->getCacheRevisionId() );
					$testCase->assertSame(
						MWTimestamp::convert( TS::MW, self::FAKE_TIME ),
						$object->getCacheTime()
					);
					// When the cacheRevisionId is not set, this method always returns true.
					$testCase->assertFalse( $object->isDifferentRevision( 29 ) );
					$testCase->assertFalse( $object->isDifferentRevision( 31 ) );
					$testCase->assertTrue( $object->isCacheable() );
					$testCase->assertSame(
						$object->getCacheTime(),
						MWTimestamp::convert( TS::MW, self::FAKE_TIME )
					);
				}
			],
			'usedOptions' => [
				'instance' => $cacheTimeWithUsedOptions,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, CacheTime $object ) {
					$testCase->assertArrayEquals( [ 'optA', 'optX' ], $object->getUsedOptions() );
				}
			],
			'cacheTime' => [
				'instance' => $cacheTimeWithTime,
				'assertions' => static function (
					MediaWikiIntegrationTestCase $testCase, CacheTime $object
				) {
					$testCase->assertSame( self::CACHE_TIME, $object->getCacheTime() );
				}
			],
			'cacheExpiry' => [
				'instance' => $cacheTimeWithExpiry,
				'assertions' => static function (
					MediaWikiIntegrationTestCase $testCase, CacheTime $object
				) use ( $cacheExpiry ) {
					$testCase->assertSame( $cacheExpiry, $object->getCacheExpiry() );
				}
			],
			'cacheExpiryWithSource' => [
				'instance' => $cacheTimeWithExpirySource,
				'assertions' => static function (
					MediaWikiIntegrationTestCase $testCase, CacheTime $object
				) {
					$testCase->assertSame( 10, $object->getCacheExpiry() );
					$testCase->assertSame( 'source_test', $object->getCacheExpirySource() );
				}
			],
			'cacheRevisionId' => [
				'instance' => $cacheTimeWithRevId,
				'assertions' => static function (
					MediaWikiIntegrationTestCase $testCase, CacheTime $object
				) use ( $cacheRevisionId ) {
					$testCase->assertSame( $cacheRevisionId, $object->getCacheRevisionId() );
				}
			]
		];
	}

	/**
	 * This matches PagePropsTable::encodeValue() and represents how
	 * page properties are actually stored in the database.
	 * @param mixed $v
	 * @return int|float|string
	 */
	public static function pagePropEncode( $v ) {
		if ( is_int( $v ) || is_float( $v ) || is_string( $v ) ) {
			return $v;
		}
		if ( is_bool( $v ) ) {
			return (int)$v;
		}
		if ( $v === null ) {
			return '';
		}
		if ( is_array( $v ) ) {
			// strval on an array yield 'Array' plus a warning.
			return 'Array';
		}
		return strval( $v );
	}

	/**
	 * Assert equality in terms of semantically equivalent page property
	 * values.
	 * @param MediaWikiIntegrationTestCase $testCase
	 * @param mixed $expected
	 * @param mixed $actual
	 */
	public static function assertPagePropSame( MediaWikiIntegrationTestCase $testCase, $expected, $actual ): void {
		$testCase->assertSame(
			self::pagePropEncode( $expected ),
			$actual
		);
	}

	/**
	 * Get acceptance test cases for ParserOutput class.
	 * @see SerializationTestTrait::getTestInstancesAndAssertions()
	 * @return array[]
	 */
	public static function getParserOutputTestCases() {
		MWDebug::filterDeprecationForTest( '/::getWarnings/' );
		MWDebug::filterDeprecationForTest( '/::setOutputFlag with non-standard flag/' );
		$parserOutputWithCacheTimeProps = new ParserOutput( 'CacheTime' );
		$parserOutputWithCacheTimeProps->setCacheTime( self::CACHE_TIME );
		$parserOutputWithCacheTimeProps->updateCacheExpiry( 10 );
		$parserOutputWithCacheTimeProps->setCacheRevisionId( 42 );

		$parserOutputWithUsedOptions = new ParserOutput( 'Dummy' );
		$parserOutputWithUsedOptions->recordOption( 'optA' );
		$parserOutputWithUsedOptions->recordOption( 'optX' );

		$parserOutputWithExtensionData = new ParserOutput( '' );
		foreach ( self::MOCK_EXT_DATA as $key => $value ) {
			$parserOutputWithExtensionData->setExtensionData( $key, $value );
		}

		$parserOutputWithCodecableExtensionData = new ParserOutput( '' );
		$parserOutputWithCodecableExtensionData->setExtensionData(
			'map',
			[
				'a' => new JsonDeserializableSubClass( 'super', 'sub' ),
				'b' => (object)[ 'r' => 2, 'd' => '2' ],
			]
		);

		$parserOutputWithProperties = new ParserOutput( '' );
		foreach ( self::MOCK_EXT_DATA as $key => $value ) {
			$value = self::pagePropEncode( $value );
			if ( is_int( $value ) || is_float( $value ) ) {
				$parserOutputWithProperties->setNumericPageProperty( $key, $value );
			} else {
				$parserOutputWithProperties->setUnsortedPageProperty( $key, $value );
			}
		}

		$parserOutputWithFalsyProperties = new ParserOutput( '' );
		foreach ( self::MOCK_FALSY_PROPERTIES as $key => $value ) {
			$value = self::pagePropEncode( $value );
			if ( is_int( $value ) || is_float( $value ) ) {
				$parserOutputWithFalsyProperties->setNumericPageProperty( $key, $value );
			} else {
				$parserOutputWithFalsyProperties->setUnsortedPageProperty( $key, $value );
			}
		}

		$parserOutputWithBinaryProperties = new ParserOutput( '' );
		foreach ( self::MOCK_BINARY_PROPERTIES as $key => $value ) {
			$parserOutputWithBinaryProperties->setUnsortedPageProperty( $key, $value );
		}

		$parserOutputWithMetadata = new ParserOutput( '' );
		$parserOutputWithMetadata->setSpeculativeRevIdUsed( 42 );
		$parserOutputWithMetadata->addLanguageLink( Title::makeTitle( NS_MAIN, 'link1', '', 'm' ) );
		$parserOutputWithMetadata->addLanguageLink( Title::makeTitle( NS_MAIN, 'link2', '', 'mw' ) );
		$parserOutputWithMetadata->addInterwikiLink( Title::makeTitle( NS_MAIN, 'interwiki1', '', 'enwiki' ) );
		$parserOutputWithMetadata->addInterwikiLink( Title::makeTitle( NS_MAIN, 'interwiki2', '', 'enwiki' ) );
		$parserOutputWithMetadata->addCategory( Title::makeTitle( NS_CATEGORY, 'category2' ), '1' );
		$parserOutputWithMetadata->addCategory( Title::makeTitle( NS_CATEGORY, 'category1' ), '2' );
		$parserOutputWithMetadata->setIndicator( 'indicator1', 'indicator1_value' );
		$parserOutputWithMetadata->setTitleText( 'title_text1' );
		$parserOutputWithMetadata->setSections( self::SECTIONS );
		$parserOutputWithMetadata->addLink( Title::makeTitle( NS_MAIN, 'Link1' ), 42 );
		$parserOutputWithMetadata->addLink( Title::makeTitle( NS_USER, 'Link2' ), 43 );
		$parserOutputWithMetadata->addTemplate(
			Title::makeTitle( NS_TEMPLATE, 'Template1' ),
			42,
			4242
		);
		$parserOutputWithMetadata->addImage(
			new TitleValue( NS_FILE, 'Image1' ),
			MWTimestamp::convert( TS::MW, 123456789 ),
			'test_sha1'
		);
		$parserOutputWithMetadata->addExternalLink( 'https://test.org' );
		$parserOutputWithMetadata->addHeadItem( 'head_item1', 'tag1' );
		$parserOutputWithMetadata->addModules( [ 'module1' ] );
		$parserOutputWithMetadata->addModuleStyles( [ 'module_style1' ] );
		$parserOutputWithMetadata->setJsConfigVar( 'key1', 'value1' );
		$parserOutputWithMetadata->addWarningMsg( 'rawmessage', 'warning1' );
		$parserOutputWithMetadata->setIndexPolicy( 'noindex' );
		$parserOutputWithMetadata->setRevisionTimestamp( MWTimestamp::convert( TS::MW, 987654321 ) );
		$parserOutputWithMetadata->setLimitReportData( 'limit_report_key1', 'value1' );
		$parserOutputWithMetadata->setEnableOOUI( true );
		$parserOutputWithMetadata->setHideNewSection( true );
		$parserOutputWithMetadata->setNewSection( true );
		$parserOutputWithMetadata->setOutputFlag( ParserOutputFlags::VARY_REVISION_ID );

		// Maps keyed by namespace ID with only NS_MAIN, which json_encode() writes as a JSON list (T441424)
		$parserOutputWithMainNamespaceLinks = new ParserOutput( '' );
		$parserOutputWithMainNamespaceLinks->addLink( Title::makeTitle( NS_MAIN, 'Link1' ), 42 );
		$parserOutputWithMainNamespaceLinks->addTemplate( Title::makeTitle( NS_MAIN, 'Template1' ), 43, 4343 );
		$parserOutputWithMainNamespaceLinks->addExistenceDependency( Title::makeTitle( NS_MAIN, 'Link2' ) );

		$parserOutputWithMetadataPost1_44 = clone $parserOutputWithMetadata;
		// Non-standard output flags were deprecated in MW 1.45
		$parserOutputWithMetadataPost1_44->setOutputFlag( ParserOutputFlags::VARY_REVISION_ID, false );
		$parserOutputWithMetadataPost1_44->setOutputFlag( 'test' );

		$parserOutputWithSections = new ParserOutput( '' );
		$parserOutputWithSections->setSections( self::SECTIONS );

		$parserOutputWithMetadataPost1_31 = new ParserOutput( '' );
		$parserOutputWithMetadataPost1_31->addWrapperDivClass( 'test_wrapper' );
		$parserOutputWithMetadataPost1_31->setSpeculativePageIdUsed( 4242 );
		$parserOutputWithMetadataPost1_31->setRevisionTimestampUsed(
			MWTimestamp::convert( TS::MW, 123456789 )
		);
		$parserOutputWithMetadataPost1_31->setRevisionUsedSha1Base36( 'test_hash' );
		$parserOutputWithMetadataPost1_31->setNoGallery( true );

		$parserOutputWithMetadataPost1_34 = new ParserOutput( '' );
		$parserOutputWithMetadataPost1_34->addExtraCSPStyleSrc( 'style1' );
		$parserOutputWithMetadataPost1_34->addExtraCSPDefaultSrc( 'default1' );
		$parserOutputWithMetadataPost1_34->addExtraCSPScriptSrc( 'script1' );
		$parserOutputWithMetadataPost1_34->addLink( Title::makeTitle( NS_SPECIAL, 'Link3' ) );

		$parserOutputWithEmptyToC = new ParserOutput( '' );
		$parserOutputWithEmptyToC->setSections( [] );

		$parserOutputPageBundleOnly = self::getStubPageBundleParserOutputConverter()
			->parserOutputFromPageBundle(
				new HtmlPageBundle( html: 'hello', contentVersion: "1.2.3" ),
				isParsoidContent: true,
			);
		$parserOutputPageBundleOnly->setContentHolderText( null );

		MWDebug::clearDeprecationFilters();

		$siteConfig = new MockSiteConfig( [] );

		$testCases = [
			'empty' => [
				'instance' => new ParserOutput( '' ),
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					MWDebug::filterDeprecationForTest( '/::getWarnings was deprecated/' );
					// Empty CacheTime assertions
					self::getCacheTimeTestCases()['empty']['assertions']( $testCase, $object );
					// Empty string text is counted as having text.
					$testCase->assertTrue( $object->hasText() );

					$testCase->assertSame( '', $object->getContentHolderText() );
					$testCase->assertSame( '', $object->getWrapperDivClass() );
					$testCase->assertNull( $object->getSpeculativeRevIdUsed() );
					$testCase->assertNull( $object->getSpeculativePageIdUsed() );
					$testCase->assertNull( $object->getRevisionTimestampUsed() );
					$testCase->assertNull( $object->getRevisionUsedSha1Base36() );
					$testCase->assertArrayEquals( [], $object->getLinkList( ParserOutputLinkTypes::LANGUAGE ) );
					$testCase->assertArrayEquals( [], $object->getLinkList( ParserOutputLinkTypes::INTERWIKI ) );
					$testCase->assertArrayEquals( [], $object->getCategoryNames() );
					$testCase->assertArrayEquals( [], $object->getCategoryMap() );
					$testCase->assertArrayEquals( [], $object->getIndicators() );
					$testCase->assertSame( '', $object->getTitleText() );
					$testCase->assertArrayEquals( [], $object->getSections() );
					$testCase->assertNull( $object->getTOCData() );
					$testCase->assertArrayEquals( [], $object->getLinkList( ParserOutputLinkTypes::LOCAL ) );
					$testCase->assertArrayEquals( [], $object->getLinkList( ParserOutputLinkTypes::SPECIAL ) );
					$testCase->assertArrayEquals( [], $object->getLinkList( ParserOutputLinkTypes::TEMPLATE ) );
					$testCase->assertArrayEquals( [], $object->getLinkList( ParserOutputLinkTypes::MEDIA ) );
					$testCase->assertArrayEquals( [], $object->getExternalLinks() );
					$testCase->assertFalse( $object->getNoGallery() );
					$testCase->assertArrayEquals( [], $object->getHeadItems() );
					$testCase->assertArrayEquals( [], $object->getModules() );
					$testCase->assertArrayEquals( [], $object->getModuleStyles() );
					$testCase->assertArrayEquals( [], $object->getJsConfigVars() );
					$testCase->assertArrayEquals( [], $object->getWarnings() );
					$testCase->assertArrayEquals( [], $object->getWarningMsgs() );
					$testCase->assertSame( '', $object->getIndexPolicy() );
					$testCase->assertNull( $object->getRevisionTimestamp() );
					$testCase->assertArrayEquals( [], $object->getLimitReportData() );
					$testCase->assertArrayEquals( [], $object->getLimitReportJSData() );
					$testCase->assertFalse( $object->getEnableOOUI() );
					$testCase->assertArrayEquals( [], $object->getExtraCSPDefaultSrcs() );
					$testCase->assertArrayEquals( [], $object->getExtraCSPScriptSrcs() );
					$testCase->assertArrayEquals( [], $object->getExtraCSPStyleSrcs() );
					$testCase->assertFalse( $object->getHideNewSection() );
					$testCase->assertFalse( $object->getNewSection() );
					$testCase->assertFalse( $object->getDisplayTitle() );
					$testCase->assertFalse( $object->getOutputFlag( 'test' ) );
					$testCase->assertArrayEquals( [], $object->getAllFlags() );
					$testCase->assertNull( $object->getPageProperty( 'test_prop' ) );
					$testCase->assertArrayEquals( [], $object->getPageProperties() );
					$testCase->assertArrayEquals( [], $object->getUsedOptions() );
					$testCase->assertNull( $object->getExtensionData( 'test_ext_data' ) );
					$testCase->assertNull( $object->getTimeProfile( 'wall' ) );
				}
			],
			'cacheTime' => [
				'instance' => $parserOutputWithCacheTimeProps,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertSame( self::CACHE_TIME, $object->getCacheTime() );
					$testCase->assertSame( 10, $object->getCacheExpiry() );
					$testCase->assertSame( 42, $object->getCacheRevisionId() );
				}
			],
			'text' => [
				'instance' => new ParserOutput( 'Lorem Ipsum' ),
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertTrue( $object->hasText() );
					$testCase->assertSame( 'Lorem Ipsum', $object->getContentHolderText() );
				}
			],
			'usedOptions' => [
				'instance' => $parserOutputWithUsedOptions,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertArrayEquals( [ 'optA', 'optX' ], $object->getUsedOptions() );
				}
			],
			'extensionData' => [
				'instance' => $parserOutputWithExtensionData,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertSame( self::MOCK_EXT_DATA['boolean'], $object->getExtensionData( 'boolean' ) );
					$testCase->assertSame( self::MOCK_EXT_DATA['null'], $object->getExtensionData( 'null' ) );
					$testCase->assertSame( self::MOCK_EXT_DATA['number'], $object->getExtensionData( 'number' ) );
					$testCase->assertSame( self::MOCK_EXT_DATA['string'], $object->getExtensionData( 'string' ) );
					$testCase->assertArrayEquals( self::MOCK_EXT_DATA['array'], $object->getExtensionData( 'array' ) );
					$testCase->assertSame( self::MOCK_EXT_DATA['map'], $object->getExtensionData( 'map' ) );
				}
			],
			'codecableExtensionData' => [
				'instance' => $parserOutputWithCodecableExtensionData,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$actual = $object->getExtensionData( 'map' );
					$testCase->assertIsArray( $actual );
					$testCase->assertArrayHasKey( 'a', $actual );
					$testCase->assertInstanceOf(
						JsonDeserializableSubClass::class, $actual['a']
					);
					$testCase->assertSame( 'super', $actual['a']->getSuperClassField() );
					$testCase->assertSame( 'sub', $actual['a']->getSubClassField() );
					$testCase->assertArrayHasKey( 'b', $actual );
					$testCase->assertInstanceOf(
						stdClass::class, $actual['b']
					);
					$testCase->assertSame(
						2, $actual['b']->r
					);
					$testCase->assertSame(
						'2', $actual['b']->d
					);
					$testCase->assertCount( 2, (array)$actual['b'] );
					$testCase->assertCount( 2, $actual );
				}
			],
			'pageProperties1_45' => [
				'instance' => $parserOutputWithProperties,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					self::assertPagePropSame( $testCase, self::MOCK_EXT_DATA['boolean'], $object->getPageProperty( 'boolean' ) );
					self::assertPagePropSame( $testCase, self::MOCK_EXT_DATA['null'], $object->getPageProperty( 'null' ) );
					self::assertPagePropSame( $testCase, self::MOCK_EXT_DATA['number'], $object->getPageProperty( 'number' ) );
					self::assertPagePropSame( $testCase, self::MOCK_EXT_DATA['string'], $object->getPageProperty( 'string' ) );
					self::assertPagePropSame( $testCase, self::MOCK_EXT_DATA['array'], $object->getPageProperty( 'array' ) );
					self::assertPagePropSame( $testCase, self::MOCK_EXT_DATA['map'], $object->getPageProperty( 'map' ) );
					$testCase->assertArrayEquals(
						array_map( self::pagePropEncode( ... ), self::MOCK_EXT_DATA ),
						array_map( self::pagePropEncode( ... ), $object->getPageProperties() )
					);
				}
			],
			'binaryPageProperties' => [
				'instance' => $parserOutputWithBinaryProperties,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					self::assertPagePropSame( $testCase, self::MOCK_BINARY_PROPERTIES['empty'], $object->getPageProperty( 'empty' ) );
					self::assertPagePropSame( $testCase, self::MOCK_BINARY_PROPERTIES['\x00'], $object->getPageProperty( '\x00' ) );
					self::assertPagePropSame( $testCase, self::MOCK_BINARY_PROPERTIES['gzip'], $object->getPageProperty( 'gzip' ) );
					$testCase->assertArrayEquals( self::MOCK_BINARY_PROPERTIES, $object->getPageProperties() );
				}
			],
			'withSections' => [
				'instance' => $parserOutputWithSections,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertArrayEquals( self::SECTIONS, $object->getSections() );
					$testCase->assertNotNull( $object->getTOCData() );
				}
			],
			'withMetadataPost1_31' => [
				'instance' => $parserOutputWithMetadataPost1_31,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertSame( 'test_wrapper', $object->getWrapperDivClass() );
					$testCase->assertSame( 4242, $object->getSpeculativePageIdUsed() );
					$testCase->assertSame(
						MWTimestamp::convert( TS::MW, 123456789 ),
						$object->getRevisionTimestampUsed()
					);
					$testCase->assertSame( 'test_hash', $object->getRevisionUsedSha1Base36() );
					$testCase->assertTrue( $object->getNoGallery() );
				}
			],
			'withMetadataPost1_34' => [
				'instance' => $parserOutputWithMetadataPost1_34,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertArrayEquals( [ 'default1' ], $object->getExtraCSPDefaultSrcs() );
					$testCase->assertArrayEquals( [ 'script1' ], $object->getExtraCSPScriptSrcs() );
					$testCase->assertArrayEquals( [ 'style1' ], $object->getExtraCSPStyleSrcs() );
					$testCase->assertEqualsCanonicalizing( [
						'-1:Link3'
					], array_map(
						static fn ( $item ) => strval( $item['link'] ),
						$object->getLinkList( ParserOutputLinkTypes::SPECIAL )
					) );
				}
			],
			'withMetadataPost1_44' => [
				'instance' => $parserOutputWithMetadataPost1_44,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertSame( 42, $object->getSpeculativeRevIdUsed() );
					$testCase->assertEqualsCanonicalizing( [
						'm:0:link1',
						'mw:0:link2',
					], array_map(
						static fn ( $item ) => strval( $item['link'] ),
						$object->getLinkList( ParserOutputLinkTypes::LANGUAGE )
					) );
					$testCase->assertEqualsCanonicalizing( [
						'enwiki:0:interwiki1',
						'enwiki:0:interwiki2',
					], array_map(
						static fn ( $item ) => strval( $item['link'] ),
						$object->getLinkList( ParserOutputLinkTypes::INTERWIKI )
					) );
					$testCase->assertArrayEquals( [ 'category1', 'category2' ], $object->getCategoryNames() );
					$testCase->assertArrayEquals( [
						'category1' => '2',
						'category2' => '1'
					], $object->getCategoryMap() );
					$testCase->assertArrayEquals( [ 'indicator1' => 'indicator1_value' ], $object->getIndicators() );
					$testCase->assertSame( 'title_text1', $object->getTitleText() );
					$testCase->assertArrayEquals( self::SECTIONS, $object->getSections() );
					$testCase->assertNotNull( $object->getTOCData() );
					$testCase->assertEqualsCanonicalizing( [
						[ 'link' => '0:Link1', 'pageid' => 42 ],
						[ 'link' => '2:Link2', 'pageid' => 43 ],
					], array_map(
						static fn ( $item )=>[ 'link' => strval( $item['link'] ) ] + $item,
						$object->getLinkList( ParserOutputLinkTypes::LOCAL )
					) );
					$testCase->assertArrayEquals( [
						[
							'link' => '10:Template1',
							'pageid' => '42',
							'revid' => '4242',
						],
					], array_map(
						static fn ( $item ) => ( [ 'link' => strval( $item['link'] ) ] + $item ),
						$object->getLinkList( ParserOutputLinkTypes::TEMPLATE )
					) );
					$testCase->assertArrayEquals( [
						[
							'link' => '6:Image1',
							'time' => MWTimestamp::convert( TS::MW, 123456789 ),
							'sha1' => 'test_sha1',
						]
					], array_map(
						static fn ( $item ) => ( [ 'link' => strval( $item['link'] ) ] + $item ),
						$object->getLinkList( ParserOutputLinkTypes::MEDIA )
					) );
					$testCase->assertArrayEquals( [ 'https://test.com' => 1 ], $object->getExternalLinks() );
					$testCase->assertArrayEquals( [ 'tag1' => 'head_item1' ], $object->getHeadItems() );
					$testCase->assertArrayEquals( [ 'module1' ], $object->getModules() );
					$testCase->assertArrayEquals( [ 'module_style1' ], $object->getModuleStyles() );
					$testCase->assertArrayEquals( [ 'key1' => 'value1' ], $object->getJsConfigVars() );
					$testCase->assertArrayEquals( [ MessageValue::new( 'rawmessage', [ 'warning1' ] ) ], $object->getWarningMsgs() );
					$testCase->assertSame( 'noindex', $object->getIndexPolicy() );
					$testCase->assertSame( MWTimestamp::convert( TS::MW, 987654321 ), $object->getRevisionTimestamp() );
					$testCase->assertArrayEquals(
						[ 'limit_report_key1' => 'value1' ],
						$object->getLimitReportData()
					);
					$testCase->assertArrayEquals(
						[ 'limit_report_key1' => 'value1' ],
						$object->getLimitReportJSData()
					);
					$testCase->assertTrue( $object->getEnableOOUI() );
					$testCase->assertTrue( $object->getHideNewSection() );
					$testCase->assertTrue( $object->getNewSection() );
					$testCase->assertTrue( $object->getOutputFlag( 'test' ) );
					$testCase->assertEqualsCanonicalizing( [
						'test',
						ParserOutputFlags::ENABLE_OOUI->value,
						ParserOutputFlags::HIDE_NEW_SECTION->value,
						ParserOutputFlags::NEW_SECTION->value,
						ParserOutputFlags::NO_INDEX_POLICY->value,
					], $object->getAllFlags() );
				}
			],
			'withMetadataPost1_45' => [
				'instance' => $parserOutputWithMetadata,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertSame( 42, $object->getSpeculativeRevIdUsed() );
					$testCase->assertEqualsCanonicalizing( [
						'm:0:link1',
						'mw:0:link2',
					], array_map(
						static fn ( $item ) => strval( $item['link'] ),
						$object->getLinkList( ParserOutputLinkTypes::LANGUAGE )
					) );
					$testCase->assertEqualsCanonicalizing( [
						'enwiki:0:interwiki1',
						'enwiki:0:interwiki2',
					], array_map(
						static fn ( $item ) => strval( $item['link'] ),
						$object->getLinkList( ParserOutputLinkTypes::INTERWIKI )
					) );
					$testCase->assertArrayEquals( [ 'category1', 'category2' ], $object->getCategoryNames() );
					$testCase->assertArrayEquals( [
						'category1' => '2',
						'category2' => '1'
					], $object->getCategoryMap() );
					$testCase->assertArrayEquals( [ 'indicator1' => 'indicator1_value' ], $object->getIndicators() );
					$testCase->assertSame( 'title_text1', $object->getTitleText() );
					$testCase->assertArrayEquals( self::SECTIONS, $object->getSections() );
					$testCase->assertNotNull( $object->getTOCData() );
					$testCase->assertEqualsCanonicalizing( [
						[ 'link' => '0:Link1', 'pageid' => 42 ],
						[ 'link' => '2:Link2', 'pageid' => 43 ],
					], array_map(
						static fn ( $item )=>[ 'link' => strval( $item['link'] ) ] + $item,
						$object->getLinkList( ParserOutputLinkTypes::LOCAL )
					) );
					$testCase->assertArrayEquals( [
						[
							'link' => '10:Template1',
							'pageid' => '42',
							'revid' => '4242',
						],
					], array_map(
						static fn ( $item ) => ( [ 'link' => strval( $item['link'] ) ] + $item ),
						$object->getLinkList( ParserOutputLinkTypes::TEMPLATE )
					) );
					$testCase->assertArrayEquals( [
						[
							'link' => '6:Image1',
							'time' => MWTimestamp::convert( TS::MW, 123456789 ),
							'sha1' => 'test_sha1',
						]
					], array_map(
						static fn ( $item ) => ( [ 'link' => strval( $item['link'] ) ] + $item ),
						$object->getLinkList( ParserOutputLinkTypes::MEDIA )
					) );
					$testCase->assertArrayEquals( [ 'https://test.com' => 1 ], $object->getExternalLinks() );
					$testCase->assertArrayEquals( [ 'tag1' => 'head_item1' ], $object->getHeadItems() );
					$testCase->assertArrayEquals( [ 'module1' ], $object->getModules() );
					$testCase->assertArrayEquals( [ 'module_style1' ], $object->getModuleStyles() );
					$testCase->assertArrayEquals( [ 'key1' => 'value1' ], $object->getJsConfigVars() );
					$testCase->assertArrayEquals( [ MessageValue::new( 'rawmessage', [ 'warning1' ] ) ], $object->getWarningMsgs() );
					$testCase->assertSame( 'noindex', $object->getIndexPolicy() );
					$testCase->assertSame( MWTimestamp::convert( TS::MW, 987654321 ), $object->getRevisionTimestamp() );
					$testCase->assertArrayEquals(
						[ 'limit_report_key1' => 'value1' ],
						$object->getLimitReportData()
					);
					$testCase->assertArrayEquals(
						[ 'limit_report_key1' => 'value1' ],
						$object->getLimitReportJSData()
					);
					$testCase->assertTrue( $object->getEnableOOUI() );
					$testCase->assertTrue( $object->getHideNewSection() );
					$testCase->assertTrue( $object->getNewSection() );
					$testCase->assertTrue( $object->getOutputFlag( ParserOutputFlags::VARY_REVISION_ID ) );
					$testCase->assertEqualsCanonicalizing( [
						ParserOutputFlags::VARY_REVISION_ID->value,
						ParserOutputFlags::ENABLE_OOUI->value,
						ParserOutputFlags::HIDE_NEW_SECTION->value,
						ParserOutputFlags::NEW_SECTION->value,
						ParserOutputFlags::NO_INDEX_POLICY->value,
					], $object->getAllFlags() );
				}
			],
			'withFalsyProperties1_45' => [
				'instance' => $parserOutputWithFalsyProperties,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					self::assertPagePropSame( $testCase,
						self::MOCK_FALSY_PROPERTIES['boolean'],
						$object->getPageProperty( 'boolean' )
					);
					self::assertPagePropSame( $testCase,
						self::MOCK_FALSY_PROPERTIES['null'],
						$object->getPageProperty( 'null' )
					);
					self::assertPagePropSame( $testCase,
						self::MOCK_FALSY_PROPERTIES['number'],
						$object->getPageProperty( 'number' )
					);
					self::assertPagePropSame( $testCase,
						self::MOCK_FALSY_PROPERTIES['string'],
						$object->getPageProperty( 'string' )
					);
					self::assertPagePropSame( $testCase,
						self::MOCK_FALSY_PROPERTIES['numstring'],
						$object->getPageProperty( 'numstring' )
					);
					self::assertPagePropSame( $testCase,
						self::MOCK_FALSY_PROPERTIES['array'],
						$object->getPageProperty( 'array' )
					);
				}
			],
			'withEmptyToC' => [
				'instance' => $parserOutputWithEmptyToC,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertArrayEquals( [], $object->getSections() );
					$testCase->assertNotNull( $object->getTOCData() );
				},
			],
			'parsoidEmpty' => [
				'instance' => self::getStubPageBundleParserOutputConverter()
					->parserOutputFromPageBundle( new HtmlPageBundle( '' ), isParsoidContent: true ),
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertTrue( $object->getContentHolder()->isParsoidContent() );
					$testCase->assertEqualsCanonicalizing( $object->getContentHolder()->getBasePageBundle(), new BasePageBundle() );
					$testCase->assertEquals( '', $object->getContentHolder()->getAsHtmlString() );
				}
			],
			'legacyEmpty' => [
				'instance' => new ParserOutput(),
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertFalse( $object->getContentHolder()->isParsoidContent() );
					$testCase->assertNull( $object->getContentHolder()->getAsHtmlString() );
				}
			],
			'parsoidContent' => [
				'instance' => self::getStubPageBundleParserOutputConverter()
					->parserOutputFromPageBundle(
					HtmlPageBundle::fromDomPageBundle(
						DomPageBundle::fromLoadedDocument(
							ContentUtils::createAndLoadDocument(
								"<p data-parsoid='{\"dsr\":[0,5,0,0]}'>hello</p>",
								siteConfig: $siteConfig,
							),
							$siteConfig
						)
					),
					isParsoidContent: true,
				),
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertTrue( $object->getContentHolder()->isParsoidContent() );
					// The page bundle version ("v") depends on the version
					// of Parsoid which wrote the page bundle; ignore it.
					$expected = ( new BasePageBundle(
						parsoid: [ 'ids' => [ 'mwAA' => [ 'dsr' => [ 0, 5, 0, 0 ] ] ] ],
						mw: [ 'ids' => [] ],
						counters: [ 'nodedata' => 0, 'annotation' => 0, 'transclusion' => 1 ],
					) )->toJsonArray();
					$actual = $object->getContentHolder()->getBasePageBundle()->toJsonArray();
					unset( $expected['v'], $actual['v'] );
					$testCase->assertEqualsCanonicalizing( $expected, $actual );
					$testCase->assertEquals( "<p id=\"mwAA\">hello</p>", $object->getContentHolderText() );
				}
			],
			'parsoidBundleOnly' => [
				'instance' => $parserOutputPageBundleOnly,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$testCase->assertNull( $object->getContentHolder()->getAsHtmlString() );
					$testCase->assertEquals( '1.2.3', $object->getContentHolder()->getBasePageBundle()->getContentVersion() );
				}
			],
			'withMainNamespaceLinks' => [
				'instance' => $parserOutputWithMainNamespaceLinks,
				'assertions' => static function ( MediaWikiIntegrationTestCase $testCase, ParserOutput $object ) {
					$linkStrings = static fn ( array $list ) => array_map(
						static fn ( $item ) => [ 'link' => strval( $item['link'] ) ] + $item,
						$list
					);
					$testCase->assertSame(
						[ [ 'link' => '0:Link1', 'pageid' => 42 ] ],
						$linkStrings( $object->getLinkList( ParserOutputLinkTypes::LOCAL ) )
					);
					$testCase->assertSame(
						[ [ 'link' => '0:Template1', 'pageid' => 43, 'revid' => 4343 ] ],
						$linkStrings( $object->getLinkList( ParserOutputLinkTypes::TEMPLATE ) )
					);
					$testCase->assertSame(
						[ [ 'link' => '0:Link2' ] ],
						$linkStrings( $object->getLinkList( ParserOutputLinkTypes::EXISTENCE ) )
					);
				}
			],
		];
		// We don't serialize or restore parseStartTime any more, so
		// ensure that it is cleared in the instances we are going to
		// compare against.
		foreach ( $testCases as $name => $case ) {
			$case['instance']->clearParseStartTime();
		}
		return $testCases;
	}

	/**
	 * @param class-string $class the class name
	 * @return string[][] a list of supported serialization formats info
	 * in the following format:
	 *  'ext' => string file extension for stored serializations
	 *  'serializer' => callable to serialize objects
	 *  'deserializer' => callable to deserialize objects
	 */
	public static function getSupportedSerializationFormats( string $class ): array {
		return [
			[
				'ext' => 'json',
				'serializer' => static function ( $object, MediaWikiServices $services ) {
					return $services->getJsonCodec()->serialize( $object );
				},
				'deserializer' => static function ( $data, MediaWikiServices $services ) {
					MWDebug::filterDeprecationForTest( '/::setOutputFlag with non-standard flag/' );
					MWDebug::filterDeprecationForTest( '/::initFromJson of flag/' );
					return $services->getJsonCodec()->deserialize( $data );
				},
			],
		];
	}

	// Return a stub PageBundleParserOutputConverter suitable for use within
	// data providers and other static contexts
	protected static function getStubPageBundleParserOutputConverter(): PageBundleParserOutputConverter {
		// Without a RevisionLookup or a LanguageFactory we might be
		// missing some content in the <head> for full-document form,
		// but most functionality will be present.
		return new PageBundleParserOutputConverter(
			new MockSiteConfig( [] ),
			null,
			null,
		);
	}
}
