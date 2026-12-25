<?php

namespace MediaWiki\Tests\Search;

use MediaWiki\MainConfigNames;
use MediaWiki\Search\SpecialPageSuggester;
use MediaWiki\Title\Title;
use MediaWikiLangTestCase;

/**
 * Unfortunately Special Pages want the database...
 * @group Database
 * @group Search
 * @covers \MediaWiki\Search\SpecialPageSuggester
 */
class SpecialPageSuggesterTest extends MediaWikiLangTestCase {
	protected function setUp(): void {
		parent::setUp();

		// Avoid special pages from extensions interfering with the tests
		$this->overrideConfigValues( [
			MainConfigNames::SpecialPages => [],
			MainConfigNames::Hooks => [],
		] );
	}

	public static function provideSearch(): \Generator {
		yield 'empty search' => [
			'',
			[
				'Special:ActiveUsers',
				'Special:AllMessages',
				'Special:AllPages',
			],
			'en'
		];
		yield 'simple prefix' => [
			'Un',
			[
				'Special:Unblock',
				'Special:UncategorizedCategories',
				'Special:UncategorizedFiles',
			],
			'en'
		];
		yield 'page name' => [ 'EditWatchlist', [], 'en' ];
		yield 'sub pages' => [
			'EditWatchlist/',
			[ 'Special:EditWatchlist/clear', 'Special:EditWatchlist/raw' ],
			'en'
		];
		yield 'prefix on sub pages' => [
			'EditWatchlist/cl',
			[ 'Special:EditWatchlist/clear' ],
			'en'
		];
		yield 'trailing slash on page without sub pages' => [
			'Purge/',
			[ 'Special:Purge' ],
			'en'
		];
		yield 'trailing slash on lowercase page name' => [
			'purge/',
			[ 'Special:Purge' ],
			'en'
		];
		yield 'trailing slash on alias' => [
			'BrokenLinks/',
			[ 'Special:BrokenLinks' ],
			'en'
		];
		yield 'trailing slash on lowercase name of CamelCase page' => [
			'longpages/',
			[ 'Special:LongPages' ],
			'en'
		];
		yield 'trailing slash on uppercase page name' => [
			'LONGPAGES/',
			[ 'Special:LongPages' ],
			'en'
		];
		yield 'trailing slash on lowercase alias' => [
			'brokenlinks/',
			[ 'Special:BrokenLinks' ],
			'en'
		];
		yield 'trailing slash on second alias' => [
			'orphanedPAGES/',
			[ 'Special:OrphanedPages' ],
			'en'
		];
		yield 'unknown page with trailing slash' => [ 'NoSuchSpecialPage/', [], 'en' ];
		yield 'prefix on canonical page' => [
			'ListGroupRight',
			[ 'Special:ListGroupRights' ],
			'sv'
		];
	}

	/**
	 * @dataProvider provideSearch
	 */
	public function testSearch( string $search, array $expected_results, string $lang ): void {
		$this->overrideConfigValue( MainConfigNames::LanguageCode, $lang );
		$specialPageSuggester = new SpecialPageSuggester(
			$this->getServiceContainer()->getSpecialPageFactory(),
			$this->getServiceContainer()->getContentLanguage(),
		);
		$results = $specialPageSuggester->suggest( $search, 3, 0 );
		$title_strings = array_map( static fn ( Title $title ): string => $title->getPrefixedText(), $results );
		$this->assertEquals( $expected_results, $title_strings );
	}

	public function testSearchWithOffset(): void {
		$specialPageSuggester = new SpecialPageSuggester(
			$this->getServiceContainer()->getSpecialPageFactory(),
			$this->getServiceContainer()->getContentLanguage(),
		);
		$results = $specialPageSuggester->suggest( 'Un', 2, 0 );
		$expected_results = [ $results[1] ];
		$results = $specialPageSuggester->suggest( 'Un', 1, 1 );
		$this->assertEquals( $expected_results, $results );
	}

	public function testSearchPageNameAfterSlash(): void {
		$this->editPage( 'Chalk', 'Test page' );
		$specialPageSuggester = new SpecialPageSuggester(
			$this->getServiceContainer()->getSpecialPageFactory(),
			$this->getServiceContainer()->getContentLanguage(),
		);
		$toText = static fn ( Title $title ): string => $title->getPrefixedText();
		$this->assertSame(
			[ 'Special:Purge' ],
			array_map( $toText, $specialPageSuggester->suggest( 'Purge/', 3, 0 ) )
		);
		$this->assertSame(
			[ 'Special:Purge/Chalk' ],
			array_map( $toText, $specialPageSuggester->suggest( 'Purge/Cha', 3, 0 ) )
		);
		$this->assertSame(
			[ 'Special:WhatLinksHere/Chalk' ],
			array_map( $toText, $specialPageSuggester->suggest( 'whatlinkshere/Cha', 3, 0 ) )
		);
	}

}
