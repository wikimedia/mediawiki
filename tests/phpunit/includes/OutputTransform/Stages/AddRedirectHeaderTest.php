<?php
declare( strict_types = 1 );

namespace MediaWiki\Tests\OutputTransform\Stages;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\OutputTransform\OutputTransformStage;
use MediaWiki\OutputTransform\Stages\AddRedirectHeader;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Tests\OutputTransform\OutputTransformStageTestBase;
use Psr\Log\NullLogger;

/**
 * @covers \MediaWiki\OutputTransform\Stages\AddRedirectHeader
 */
class AddRedirectHeaderTest extends OutputTransformStageTestBase {

	public function createStage(): OutputTransformStage {
		return new AddRedirectHeader(
			new ServiceOptions( [] ),
			new NullLogger(),
		);
	}

	public static function provideShouldRun(): iterable {
		$po = new ParserOutput();
		$po->setRedirectHeader( 'xyz' );
		yield [ $po, ParserOptions::newFromAnon(), [] ];
	}

	public static function provideShouldNotRun(): array {
		return [ [ new ParserOutput(), ParserOptions::newFromAnon(), [] ] ];
	}

	/** @dataProvider provideShouldNotRun */
	public function testShouldNotRun( ParserOutput $parserOutput, ParserOptions $popts, array $options ) {
		$this->assertFalse( $this->createStage()->shouldRun( $parserOutput, $popts, $options ) );
	}

	public static function provideTransform(): array {
		$text = "<h1>header</h1>\n<p>hello world</p>";
		$redirect = '<div class="redirectMsg">REDIRECT</div>';
		$expectedText = <<<EOF
<div class="redirectMsg">REDIRECT</div><h1>header</h1>\n<p>hello world</p>
EOF;

		$po = new ParserOutput( $text );
		$po->setRedirectHeader( $redirect );
		$po->getContentHolder()->setAsHtmlString( 'My Fragment', 'this is just a random fragment' );
		$expected = new ParserOutput( $expectedText );
		$expected->setRedirectHeader( $redirect );
		$expected->getContentHolder()->setAsHtmlString( 'My Fragment', 'this is just a random fragment' );

		// DOM version
		$po2 = clone $po;
		$po2->getContentHolder()->getAsDom();
		return [
			'text' => [ $po, ParserOptions::newFromAnon(), [], $expected ],
			'dom' => [ $po2, ParserOptions::newFromAnon(), [], $expected ],
		];
	}
}
