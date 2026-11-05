<?php
declare( strict_types = 1 );

namespace MediaWiki\Tests\OutputTransform\Stages;

use Generator;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\OutputTransform\OutputTransformStage;
use MediaWiki\OutputTransform\Stages\ExpandRelativeAttrs;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Tests\OutputTransform\OutputTransformStageTestBase;
use MediaWiki\Title\Title;
use Psr\Log\NullLogger;
use Wikimedia\Parsoid\Core\HtmlPageBundle;
use Wikimedia\Parsoid\Mocks\MockSiteConfig;

/**
 * @covers \MediaWiki\OutputTransform\Stages\ExpandRelativeAttrs
 */
class ExpandRelativeAttrsTest extends OutputTransformStageTestBase {

	public function createStage(): OutputTransformStage {
		return new ExpandRelativeAttrs(
			new ServiceOptions( [] ),
			new NullLogger(),
			$this->getServiceContainer()->getUrlUtils(),
			new MockSiteConfig( [] ),
			$this->getServiceContainer()->getTitleFormatter(),
			null
		);
	}

	public static function provideShouldRun(): iterable {
		yield [
			self::getStubPageBundleParserOutputConverter()
				->parserOutputFromPageBundle(
					new HtmlPageBundle( '' ),
					isParsoidContent: true,
				),
			ParserOptions::newFromAnon(),
			[],
		];
	}

	public static function provideShouldNotRun(): array {
		return [
			[ new ParserOutput(), ParserOptions::newFromAnon(), [] ],
		];
	}

	/** @dataProvider provideShouldNotRun */
	public function testShouldNotRun( ParserOutput $parserOutput, ParserOptions $popts, array $options ) {
		$this->assertFalse( $this->createStage()->shouldRun( $parserOutput, $popts, $options ) );
	}

	public static function provideTransform(): Generator {
		$testData = [
			[
				"title" => "Foo",
				"body" => "<p><a href=\"./Foo#cite1\">hello</a><a href=\"./Foo/Bar#cite1\">boo</a></p>",
				"result" => "<p><a href=\"#cite1\">hello</a><a href=\"https://my.wiki.example/wikix/Foo/Bar#cite1\">boo</a></p>"
			],
			// hrefs have db-key normalization of titles - test that output isn't tripped by that
			[
				"title" => "Foo_Bar Baz",
				"body" => "<p><a href=\"./Foo_Bar_Baz#cite1\">hello</a></p>",
				"result" => "<p><a href=\"#cite1\">hello</a></p>"
			],
			[
				"title" => "Foo+Bar",
				"body" => "<p><a href=\"./Foo+Bar#cite1\">hello</a></p>",
				"result" => "<p><a href=\"#cite1\">hello</a></p>"
			],
			[
				"title" => "Foo/Bar",
				"body" => "<p><a href=\"./Foo/Bar#cite1\">hello</a></p>",
				"result" => "<p><a href=\"#cite1\">hello</a></p>"
			],
			[
				"title" => "Foo/Bar'Baz",
				"body" => "<p><a href=\"./Foo/Bar'Baz#cite1\">hello</a></p>",
				"result" => "<p><a href=\"#cite1\">hello</a></p>"
			],
			[
				"title" => 'Foo/Bar"Baz',
				"body" => "<p><a href='./Foo/Bar\"Baz#cite1'>hello</a></p>",
				"result" => "<p><a href=\"#cite1\">hello</a></p>"
			],
			// T436914: percent-encoded title
			[
				"title" => "What's up?",
				"body" => "<p><a href=\"./What's_up%3F#cite_note-1\" class=\"mw-selflink-fragment\">hello</a></p>",
				"result" => "<p><a href=\"#cite_note-1\" class=\"mw-selflink-fragment\">hello</a></p>"
			],
			// T441493: localized/gendered user namespace prefix (dewiki's
			// "Benutzerin:" page, linked by Parsoid as "Benutzer:")
			[
				"title" => "User:Andrea014/Reisebüro der DDR",
				"body" => "<p><a href=\"./Benutzer:Andrea014/Reisebüro_der_DDR#cite_note-bpb_1-1\" class=\"mw-selflink-fragment\">hello</a></p>",
				"result" => "<p><a href=\"#cite_note-bpb_1-1\" class=\"mw-selflink-fragment\">hello</a></p>"
			],
			[
				"title" => "Foo/Bar",
				"body" => '<figure typeof="mw:File mw:Extension/imagemap"><span><img resource="./File:Foobar.jpg" src="http://example.com/images/3/3a/Foobar.jpg" usemap="#ImageMap_02c94d3ca4bfc187"></span><map name="ImageMap_02c94d3ca4bfc187"><area href="./Main_Page" shape="poly" coords="10,11,10,30,-30,15"></map><figcaption></figcaption></figure>',
				"result" => "<figure typeof=\"mw:File mw:Extension/imagemap\"><span><img resource=\"https://my.wiki.example/wikix/File:Foobar.jpg\" src=\"http://example.com/images/3/3a/Foobar.jpg\" usemap=\"#ImageMap_02c94d3ca4bfc187\"/></span><map name=\"ImageMap_02c94d3ca4bfc187\"><area href=\"https://my.wiki.example/wikix/Main_Page\" shape=\"poly\" coords=\"10,11,10,30,-30,15\"/></map><figcaption></figcaption></figure>",
			],
		];
		// Set test title and base uri in parser output extension data
		$siteConfig = new MockSiteConfig( [] );
		foreach ( $testData as $label => $t ) {
			$title = Title::newFromText( $t['title'] );
			$docHtml = $t['doc'] ?? $t['body'];
			$poInput = new ParserOutput( $docHtml );
			$poInput->getContentHolder()->addFragment( 'some fragment', $docHtml );
			$poInput->setIndicator( 'foo', $docHtml );
			$poOutput = new ParserOutput( $t['result'] );
			$poOutput->getContentHolder()->addFragment( 'some fragment', $t['result'] );
			$poOutput->setIndicator( 'foo', $t['result'] );
			$poInput->setTitle( $title );
			$poOutput->setTitle( $title );
			// Set base uri in the ParserOutput
			$poInput->setExtensionData( 'core:base-uri', $siteConfig->baseURI() );
			$poOutput->setExtensionData( 'core:base-uri', $siteConfig->baseURI() );
			yield $label => [ $poInput, ParserOptions::newFromAnon(), [], $poOutput ];
		}
	}
}
