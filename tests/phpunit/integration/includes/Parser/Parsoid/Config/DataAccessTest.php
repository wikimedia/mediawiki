<?php
declare( strict_types = 1 );

namespace MediaWiki\Tests\Parser\Parsoid\Config;

use MediaWiki\MainConfigNames;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\TitleValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\Parsoid\Config\PageConfig;

/**
 * @covers \MediaWiki\Parser\Parsoid\Config\DataAccess
 */
class DataAccessTest extends MediaWikiIntegrationTestCase {

	public function testAddTrackingCategory() {
		$this->overrideConfigValue( MainConfigNames::LanguageCode, 'qqx' );
		$pageConfig = $this->createMock( PageConfig::class );
		$pageConfig->method( 'getLinkTarget' )->willReturn(
			TitleValue::tryNew( NS_MAIN, 'Main Page' )
		);
		$dataAccess = $this->getServiceContainer()->getParsoidDataAccess();
		$parserOutput = new ParserOutput();
		$dataAccess->addTrackingCategory( $pageConfig, $parserOutput, 'broken-file-category' );
		$this->assertSame(
			[ '(broken-file-category)' ],
			$parserOutput->getCategoryNames()
		);
	}
}
