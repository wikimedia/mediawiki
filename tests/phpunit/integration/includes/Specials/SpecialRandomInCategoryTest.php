<?php

namespace MediaWiki\Tests\Integration\Specials;

use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Specials\SpecialRandomInCategory
 * @group Database
 */
class SpecialRandomInCategoryTest extends MediaWikiIntegrationTestCase {

	public static function providePrefixSearchSubpages() {
		yield 'category name' => [ [ 'Fruit' ], 'Fr' ];
		yield 'with namespace prefix' => [ [ 'Fruit' ], 'Category:Fr' ];
		yield 'other namespace' => [ [], 'Talk:Fr' ];
		yield 'empty' => [ [], '' ];
	}

	/**
	 * @dataProvider providePrefixSearchSubpages
	 */
	public function testPrefixSearchSubpages( array $expected, string $search ) {
		$this->getExistingTestPage( Title::makeTitle( NS_CATEGORY, 'Fruit' ) );
		$this->getExistingTestPage( Title::makeTitle( NS_MAIN, 'Fruity' ) );
		$this->getExistingTestPage( Title::makeTitle( NS_TALK, 'Fruity' ) );

		$page = $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'RandomInCategory' );
		$this->assertSame( $expected, $page->prefixSearchSubpages( $search, 10, 0 ) );
	}
}
