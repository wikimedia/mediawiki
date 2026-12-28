<?php

use MediaWiki\MainConfigNames;
use MediaWiki\Media\FormatMetadata;
use Wikimedia\TestingAccessWrapper;

/**
 * @group Media
 * @requires extension exif
 * @covers \MediaWiki\Media\FormatMetadata
 */
class FormatMetadataTest extends MediaWikiMediaTestCase {

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			MainConfigNames::LanguageCode => 'en',
			MainConfigNames::ShowEXIF => true,
		] );
	}

	/**
	 * @covers \MediaWiki\FileRepo\File\File::formatMetadata
	 */
	public function testInvalidDate() {
		$file = $this->dataFile( 'broken_exif_date.jpg', 'image/jpeg' );

		// Throws an error if bug hit
		$meta = $file->formatMetadata();
		$this->assertIsArray( $meta, 'Valid metadata extracted' );

		// Find date exif entry
		$this->assertArrayHasKey( 'visible', $meta );
		$dateIndex = null;
		foreach ( $meta['visible'] as $i => $data ) {
			if ( $data['id'] == 'exif-datetimeoriginal' ) {
				$dateIndex = $i;
			}
		}
		$this->assertNotNull( $dateIndex, 'Date entry exists in metadata' );
		$this->assertSame( '0000:01:00 00:02:27',
			$meta['visible'][$dateIndex]['value'],
			'File with invalid date metadata (T31471)' );
	}

	/**
	 * Check for correct formatting of division by zero.
	 * This is not reachable from user input since such fractions are rejected
	 * by Exif::isRational()
	 */
	public function testDivisionByZero() {
		$formatted = FormatMetadata::getFormattedData( [ 'FNumber' => '1/0' ] );
		$this->assertSame( [ 'FNumber' => 'f/1/0' ], $formatted );
	}

	/**
	 * @dataProvider providePanasonicInvalidGps
	 */
	public function testPanasonicInvalidGps( string $tag, float $value ) {
		$formatted = FormatMetadata::getFormattedData( [ $tag => $value ] );
		$this->assertSame(
			wfMessage( 'exif-gps-invalid-panasonic' )->text(),
			$formatted[$tag]
		);
	}

	public static function providePanasonicInvalidGps() {
		return [
			'GPSLatitude positive' => [ 'GPSLatitude', 17056881.853375 ],
			'GPSLatitude negative' => [ 'GPSLatitude', -17056881.853375 ],
			'GPSLongitude positive' => [ 'GPSLongitude', 17056881.853375 ],
			'GPSLongitude negative' => [ 'GPSLongitude', -17056881.853375 ],
			'GPSDestLatitude' => [ 'GPSDestLatitude', 17056881.853375 ],
			'GPSDestLongitude' => [ 'GPSDestLongitude', 17056881.853375 ],
		];
	}

	/**
	 * @dataProvider provideResolveMultivalueValue
	 */
	public function testResolveMultivalueValue( $input, $output ) {
		/** @var FormatMetadata $formatMetadata */
		$formatMetadata = TestingAccessWrapper::newFromObject( new FormatMetadata() );
		$actualInput = $formatMetadata->resolveMultivalueValue( $input );
		$this->assertEquals( $output, $actualInput );
	}

	public static function provideResolveMultivalueValue() {
		return [
			'nonArray' => [
				'foo',
				'foo'
			],
			'multiValue' => [
				[ 'first', 'second', 'third', '_type' => 'ol' ],
				'first'
			],
			'noType' => [
				[ 'first', 'second', 'third' ],
				'first'
			],
			'typeFirst' => [
				[ '_type' => 'ol', 'first', 'second', 'third' ],
				'first'
			],
			'multilang' => [
				[
					'en' => 'first',
					'de' => 'Erste',
					'_type' => 'lang'
				],
				[
					'en' => 'first',
					'de' => 'Erste',
					'_type' => 'lang'
				],
			],
			'multilang-multivalue' => [
				[
					'en' => [ 'first', 'second' ],
					'de' => [ 'Erste', 'Zweite' ],
					'_type' => 'lang'
				],
				[
					'en' => 'first',
					'de' => 'Erste',
					'_type' => 'lang'
				],
			],
		];
	}

	/**
	 * @dataProvider provideGetFormattedData
	 */
	public function testGetFormattedData( $input, $output ) {
		$this->assertEquals( $output, FormatMetadata::getFormattedData( $input ) );
	}

	public static function provideGetFormattedData() {
		return [
			[
				[ 'Software' => 'Adobe Photoshop CS6 (Macintosh)' ],
				[ 'Software' => 'Adobe Photoshop CS6 (Macintosh)' ],
			],
			[
				[ 'Software' => [ 'FotoWare FotoStation' ] ],
				[ 'Software' => 'FotoWare FotoStation' ],
			],
			[
				[ 'Software' => [ [ 'Capture One PRO', '3.7.7' ] ] ],
				[ 'Software' => 'Capture One PRO (Version 3.7.7)' ],
			],
			[
				[ 'Software' => [ [ 'FotoWare ColorFactory', '' ] ] ],
				[ 'Software' => 'FotoWare ColorFactory (Version )' ],
			],
			[
				[ 'Software' => [ 'x-default' => 'paint.net 4.0.12', '_type' => 'lang' ] ],
				[ 'Software' => '<ul class="metadata-langlist">' .
						'<li class="mw-metadata-lang-default">' .
							'<span class="mw-metadata-lang-value">paint.net 4.0.12</span>' .
						"</li>\n" .
					'</ul>'
				],
			],
			[
				// https://phabricator.wikimedia.org/T178130
				// WebMHandler.php turns both 'muxingapp' & 'writingapp' to 'Software'
				[ 'Software' => [ [ 'Lavf57.25.100' ], [ 'Lavf57.25.100' ] ] ],
				[ 'Software' => "<ul><li>Lavf57.25.100</li>\n<li>Lavf57.25.100</li></ul>" ],
			],
			[
				// https://phabricator.wikimedia.org/T428305
				// Model with _type:lang (as PNGs produce via PNGMetadataExtractor)
				// should not double-escape the formatted value.
				// Value contains '&' which literal() turns into '&amp;' once;
				// a second literal() call would produce '&amp;amp;'.
				[ 'Model' => [ 'x-default' => 'AT&T Test Camera', '_type' => 'lang' ] ],
				[ 'Model' => '<ul class="metadata-langlist">' .
						'<li class="mw-metadata-lang-default">' .
							'<span class="mw-metadata-lang-value">AT&amp;T Test Camera</span>' .
						"</li>\n" .
					'</ul>'
				],
			],
		];
	}

	/**
	 * @dataProvider provideGetPriorityLanguagesData
	 * @param string $language
	 * @param string[] $expected
	 */
	public function testGetPriorityLanguagesInternal_language_expect(
		string $language,
		array $expected
	): void {
		$formatMetadata = TestingAccessWrapper::newFromObject( new FormatMetadata() );
		$context = $formatMetadata->getContext();
		$context->setLanguage( $this->getServiceContainer()->getLanguageFactory()->getLanguage( $language ) );

		$x = $formatMetadata->getPriorityLanguages();
		$this->assertSame( $expected, $x );
	}

	public static function provideGetPriorityLanguagesData() {
		return [
			'LanguageMl' => [
				'ml',
				[ 'ml', 'en' ],
			],
			'LanguageEn' => [
				'en',
				[ 'en', 'en' ],
			],
			'LanguageQqx' => [
				'qqx',
				[ 'qqx', 'en' ],
			],
		];
	}

	public static function provideIptcUrgency() {
		return [
			[ '0', 'User-defined priority (0)' ],
			[ '1', 'High (1)' ],
			[ '2', 'High (2)' ],
			[ '3', 'High (3)' ],
			[ '4', 'High (4)' ],
			[ '5', 'Normal (5)' ],
			[ '6', 'Low (6)' ],
			[ '7', 'Low (7)' ],
			[ '8', 'Low (8)' ],
			[ '9', 'User-defined priority (9)' ],
			[ '<script></script>', '&lt;script&gt;&lt;/script&gt;' ],
		];
	}

	/**
	 * @dataProvider provideIptcUrgency
	 */
	public function testIptcUrgency( string $urgency, string $expected ) {
		$result = FormatMetadata::getFormattedData( [ 'Urgency' => $urgency ] );
		$this->assertSame( $expected, $result['Urgency'] );
	}

	public function testIptcUrgencyIntegrated() {
		$file = $this->dataFile( 'iptc-urgency.jpg', 'image/jpeg' );
		$meta = $file->formatMetadata();
		$this->assertSame(
			[
				'visible' => [],
				'collapsed' => [ [
					'id' => 'exif-urgency',
					'name' => 'Urgency',
					'value' => 'High (1)',
				] ]
			],
			$meta
		);
	}

}
