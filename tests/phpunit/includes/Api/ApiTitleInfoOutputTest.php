<?php

namespace MediaWiki\Tests\Api;

use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Tests\Unit\DummyServicesTrait;
use MediaWiki\Title\Title;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Pins the formatted output of modules that add pages to their result with
 * ApiQueryBase::addTitleInfo(), with or without a prefix, so that changes to
 * how pages are added can be checked against it. Key order is not part of the
 * output contract, so it is not compared.
 *
 * @group API
 * @group Database
 * @group medium
 *
 * @covers \MediaWiki\Api\ApiQueryBase::addTitleInfo
 */
class ApiTitleInfoOutputTest extends ApiTestCase {
	use DummyServicesTrait;

	protected function setUp(): void {
		parent::setUp();
		ConvertibleTimestamp::setFakeTime( '20260102030405' );
	}

	public static function provideFormatVersion() {
		yield 'formatversion=1' => [ 1 ];
		yield 'formatversion=2' => [ 2 ];
	}

	/**
	 * Make an API request and compare its JSON response with the expected one.
	 *
	 * @param array $expected The expected response, as PHP arrays
	 * @param array $params
	 * @param int $formatVersion
	 */
	private function assertApiResponse( array $expected, array $params, int $formatVersion ) {
		$this->assertSameJson(
			// Through JSON, so that lists and objects compare as the client sees them
			json_decode( json_encode( $expected ) ),
			$this->doFormattedApiRequest( $params + [ 'formatversion' => $formatVersion ] )
		);
	}

	/**
	 * A boolean flag, as the given format version outputs it
	 */
	private static function formatFlag( int $formatVersion ): string|bool {
		return $formatVersion === 1 ? '' : true;
	}

	/**
	 * @param Title $title
	 * @return array The fields that addTitleInfo() adds without a prefix
	 */
	private static function getTitleInfo( Title $title ): array {
		return [ 'ns' => $title->getNamespace(), 'title' => $title->getPrefixedText() ];
	}

	/**
	 * Unlike getExistingTestPage(), this sets the content, for links, categories and redirects.
	 */
	private function makePage( int $namespace, string $text, string $content = 'x' ): Title {
		$title = Title::makeTitle( $namespace, $text );
		$this->editPage( $title, $content );
		return Title::newFromDBkey( $title->getPrefixedDBkey() );
	}

	/**
	 * @dataProvider provideFormatVersion
	 * @covers \MediaWiki\Api\ApiQueryBacklinks
	 */
	public function testBacklinks( int $formatVersion ) {
		$target = $this->makePage( NS_MAIN, 'ATIOT Target' );
		$linker = $this->makePage( NS_TALK, 'ATIOT Linker', '[[ATIOT Target]]' );
		$redirect = $this->makePage( NS_MAIN, 'ATIOT Redirect', '#REDIRECT [[ATIOT Target]]' );
		$viaRedirect = $this->makePage( NS_MAIN, 'ATIOT Via redirect', '[[ATIOT Redirect]]' );

		$this->assertApiResponse(
			[
				'batchcomplete' => self::formatFlag( $formatVersion ),
				'query' => [ 'backlinks' => [
					[ 'pageid' => $linker->getId() ] + self::getTitleInfo( $linker ),
					[ 'pageid' => $redirect->getId() ] + self::getTitleInfo( $redirect ) + [
						'redirect' => self::formatFlag( $formatVersion ),
						'redirlinks' => [
							[ 'pageid' => $viaRedirect->getId() ] + self::getTitleInfo( $viaRedirect ),
						],
					],
				] ],
			],
			[
				'action' => 'query', 'list' => 'backlinks', 'bltitle' => $target->getPrefixedText(),
				'blredirect' => 1, 'bllimit' => 50,
			],
			$formatVersion
		);
	}

	/**
	 * @dataProvider provideFormatVersion
	 * @covers \MediaWiki\Api\ApiQueryCategoryMembers
	 */
	public function testCategoryMembers( int $formatVersion ) {
		$page = $this->makePage( NS_MAIN, 'ATIOT Member', '[[Category:ATIOT]]' );
		$subcat = $this->makePage( NS_CATEGORY, 'ATIOT Subcategory', '[[Category:ATIOT|Sub]]' );

		$this->assertApiResponse(
			[
				'batchcomplete' => self::formatFlag( $formatVersion ),
				'query' => [ 'categorymembers' => [
					[ 'pageid' => $page->getId() ] + self::getTitleInfo( $page ) + [ 'type' => 'page' ],
					[ 'pageid' => $subcat->getId() ] + self::getTitleInfo( $subcat ) + [ 'type' => 'subcat' ],
				] ],
			],
			[
				'action' => 'query', 'list' => 'categorymembers', 'cmtitle' => 'Category:ATIOT',
				'cmprop' => 'ids|title|type', 'cmlimit' => 50,
			],
			$formatVersion
		);
	}

	/**
	 * Log parameters of type title are added with the parameter name as prefix.
	 *
	 * @dataProvider provideFormatVersion
	 * @covers \MediaWiki\Api\ApiQueryLogEvents
	 * @covers \MediaWiki\Logging\LogFormatter::formatParametersForApi
	 */
	public function testLogEvents( int $formatVersion ) {
		$this->setService( 'InterwikiLookup', $this->getDummyInterwikiLookup( [ 'acme' ] ) );
		$user = $this->getTestUser()->getUser();
		$from = Title::makeTitle( NS_MAIN, 'ATIOT Moved' );
		$logEntry = new ManualLogEntry( 'move', 'move' );
		$logEntry->setPerformer( $user );
		$logEntry->setTarget( $from );
		$logEntry->setParameters( [ '4::target' => 'Talk:ATIOT Target', '5::noredir' => '1' ] );
		$moveId = $logEntry->insert();

		// A title that is not valid becomes a special page, an interwiki one keeps its prefix
		$logEntry = new ManualLogEntry( 'test', 'test' );
		$logEntry->setPerformer( $user );
		$logEntry->setTarget( Title::makeTitle( NS_PROJECT, 'ATIOT' ) );
		$logEntry->setParameters( [ '4:title:other' => 'ATIOT|invalid', '5:title:elsewhere' => 'acme:ATIOT' ] );
		$testId = $logEntry->insert();

		$this->assertApiResponse(
			[
				'batchcomplete' => self::formatFlag( $formatVersion ),
				'query' => [ 'logevents' => [
					[
						'logid' => $testId,
						'pageid' => 0,
						'logpage' => 0,
						'ns' => NS_PROJECT,
						'title' => Title::makeTitle( NS_PROJECT, 'ATIOT' )->getPrefixedText(),
						'params' => [
							'other_ns' => NS_SPECIAL,
							'other_title' => 'Special:Badtitle/ATIOT|invalid',
							'elsewhere_ns' => NS_MAIN,
							'elsewhere_title' => 'acme:ATIOT',
						],
						'type' => 'test',
						'action' => 'test',
					],
					[
						'logid' => $moveId,
						'pageid' => 0,
						'logpage' => 0,
						'ns' => NS_MAIN,
						'title' => 'ATIOT Moved',
						'params' => [
							'target_ns' => NS_TALK,
							'target_title' => 'Talk:ATIOT Target',
							'suppressredirect' => self::formatFlag( $formatVersion ),
						],
						'type' => 'move',
						'action' => 'move',
					],
				] ],
			],
			[
				'action' => 'query', 'list' => 'logevents', 'leprop' => 'ids|title|type|details',
				'lelimit' => 50,
			],
			$formatVersion
		);
	}

	/**
	 * The pages are added with the prefixes "from" and "to".
	 *
	 * @dataProvider provideFormatVersion
	 * @covers \MediaWiki\Api\ApiComparePages
	 */
	public function testCompare( int $formatVersion ) {
		$from = $this->makePage( NS_MAIN, 'ATIOT From' );
		$to = $this->makePage( NS_HELP, 'ATIOT To', 'y' );

		$output = $this->doFormattedApiRequest( [
			'action' => 'compare', 'fromtitle' => $from->getPrefixedText(),
			'totitle' => $to->getPrefixedText(), 'prop' => 'ids|title',
			'formatversion' => $formatVersion,
		] );

		$this->assertSameJson(
			json_decode( json_encode( [ 'compare' => [
				'fromid' => $from->getId(),
				'fromrevid' => $from->getLatestRevID(),
				'fromns' => NS_MAIN,
				'fromtitle' => 'ATIOT From',
				'toid' => $to->getId(),
				'torevid' => $to->getLatestRevID(),
				'tons' => NS_HELP,
				'totitle' => $to->getPrefixedText(),
			] ] ) ),
			$output
		);
	}

	/**
	 * Missing, invalid and special pages are added by the page set, for modules
	 * that output it with ApiPageSet::getInvalidTitlesAndRevisions().
	 *
	 * @dataProvider provideFormatVersion
	 * @covers \MediaWiki\Api\ApiPageSet::getInvalidTitlesAndRevisions
	 */
	public function testPageSet( int $formatVersion ) {
		$this->setService( 'InterwikiLookup', $this->getDummyInterwikiLookup( [ 'acme' ] ) );
		$existing = $this->makePage( NS_MAIN, 'ATIOT Existing' );
		$missing = Title::makeTitle( NS_MAIN, 'ATIOT Missing' );
		$special = Title::makeTitle( NS_SPECIAL, 'BlankPage' );
		$unknownSpecial = Title::makeTitle( NS_SPECIAL, 'ATIOT' );

		$flag = self::formatFlag( $formatVersion );
		$this->assertApiResponse(
			[
				'batchcomplete' => $flag,
				'purge' => [
					[
						'title' => 'ATIOT<invalid>',
						'invalidreason' => 'The requested page title contains invalid characters: "<".',
						'invalid' => $flag,
					],
					self::getTitleInfo( $unknownSpecial ) + [ 'special' => $flag, 'missing' => $flag ],
					self::getTitleInfo( $special ) + [ 'special' => $flag ],
					self::getTitleInfo( $missing ) + [ 'missing' => $flag ],
					[ 'title' => 'acme:ATIOT', 'iw' => 'acme' ],
					self::getTitleInfo( $existing ) + [ 'purged' => $flag ],
				],
			],
			[
				'action' => 'purge',
				'titles' => 'ATIOT Existing|ATIOT Missing|ATIOT<invalid>|Special:BlankPage|Special:ATIOT|acme:ATIOT',
			],
			$formatVersion
		);
	}
}
