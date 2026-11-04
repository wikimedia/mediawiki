<?php

use MediaWiki\Actions\ActionEntryPoint;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\HttpError;
use MediaWiki\MainConfigNames;
use MediaWiki\Tests\MockEnvironment;
use MediaWiki\Title\Title;
use Wikimedia\TestingAccessWrapper;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Actions\RawAction
 * @group Database
 */
class RawActionTest extends MediaWikiIntegrationTestCase {

	/** @before */
	public function fixtureSetUp(): void {
		new TestUser( 'Exists' );
		$this->assertNotNull( $this->getServiceContainer()->getUserIdentityLookup()->getUserIdentityByName( 'Exists' ) );
		$this->assertNull( $this->getServiceContainer()->getUserIdentityLookup()->getUserIdentityByName( 'Missing' ) );
		ConvertibleTimestamp::setFakeTime( '20110401090000' );
		$this->editPage( 'MediaWiki:Foo.js', 'console.log("Hello world");' );
	}

	public static function provideCacheControl() {
		yield 'Import JS canonical (CDN on)' => [
			// Enable full CDN caching for canonical URLs (T279120).
			'/w/index.php?title=MediaWiki:Foo.js&action=raw&ctype=text/javascript',
			[],
			true,
			200,
			'public, s-maxage=604800, max-age=300'
		];
		yield 'Import JS canonical (If-Modified-Since matches, CDN on)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw&ctype=text/javascript',
			[ 'If-Modified-Since' => '2011-04-01T09:00:00Z' ],
			true,
			304,
			's-maxage=604800, must-revalidate, max-age=0'
		];
		yield 'Import JS canonical (If-Modified-Since matches, CDN off)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw&ctype=text/javascript',
			[ 'If-Modified-Since' => '2011-04-01T09:00:00Z' ],
			false,
			304,
			'private, must-revalidate, max-age=0'
		];
		yield 'Import JS canonical (If-Modified-Since too old, CDN on)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw&ctype=text/javascript',
			[ 'If-Modified-Since' => '2011-04-01T08:00:00Z' ],
			true,
			200,
			'public, s-maxage=604800, max-age=300'
		];
		yield 'Import JS canonical (If-Modified-Since too old, CDN off)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw&ctype=text/javascript',
			[ 'If-Modified-Since' => '2011-04-01T08:00:00Z' ],
			false,
			200,
			'public, s-maxage=3600, max-age=300'
		];
		yield 'Import JS canonical (CDN off)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw&ctype=text/javascript',
			[],
			false,
			200,
			'public, s-maxage=3600, max-age=300'
		];
		yield 'Import JS oldid (CDN on)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw&ctype=text/javascript&oldid=1',
			[],
			true,
			200,
			'public, s-maxage=3600, max-age=300'
		];
		yield 'Import JS oldid (CDN off)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw&ctype=text/javascript&oldid=1',
			[],
			false,
			200,
			'public, s-maxage=3600, max-age=300'
		];
		yield 'Import JS whatever (CDN on)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw&ctype=text/javascript&whatever=1',
			[],
			true,
			200,
			'public, s-maxage=3600, max-age=300'
		];
		yield 'Import JS whatever (CDN off)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw&ctype=text/javascript&whatever=1',
			[],
			false,
			200,
			'public, s-maxage=3600, max-age=300'
		];
		yield 'Import JS from non-existing page (CDN on)' => [
			'/w/index.php?title=MediaWiki:Notfound.js&action=raw&ctype=text/javascript',
			[],
			false,
			200,
			'public, s-maxage=3600, max-age=300'
		];
		yield 'Import JS from unregistered user (CDN on)' => [
			'/w/index.php?title=User:RawActionTestUnreg/some.js&action=raw&ctype=text/javascript',
			[],
			false,
			403,
			'public, s-maxage=3600, max-age=300'
		];
		yield 'Import JS from unprotected namespace (CDN on)' => [
			'/w/index.php?title=Help:RawActionTest.js&action=raw&ctype=text/javascript',
			[],
			false,
			403,
			'public, s-maxage=3600, max-age=300'
		];
		yield 'JS page without ctype (CDN on)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw',
			[],
			true,
			200,
			'public, s-maxage=5, max-age=5'
		];
		yield 'JS page without ctype (CDN off)' => [
			'/w/index.php?title=MediaWiki:Foo.js&action=raw',
			[],
			false,
			200,
			'public, s-maxage=5, max-age=5'
		];
		yield 'JS page non-existing (CDN on)' => [
			'/w/index.php?title=MediaWiki:Notfound.js&action=raw',
			[],
			true,
			404,
			'public, s-maxage=5, max-age=5'
		];
		yield 'JS page from unregistered user (CDN on)' => [
			'/w/index.php?title=User:RawActionTestUnreg/some.js&action=raw',
			[],
			true,
			404,
			'public, s-maxage=5, max-age=5'
		];
		yield 'JS page from unprotected namepace (CDN on)' => [
			'/w/index.php?title=Help:RawActionTest.js&action=raw',
			[],
			true,
			404,
			'public, s-maxage=5, max-age=5'
		];
		yield 'Regular page (CDN on)' => [
			'/w/index.php?title=Help:RawActionTest&action=raw',
			[],
			true,
			404,
			'public, s-maxage=5, max-age=5'
		];
		yield 'Regular page (CDN off)' => [
			'/w/index.php?title=Help:RawActionTest&action=raw',
			[],
			false,
			404,
			'public, s-maxage=5, max-age=5'
		];
	}

	/**
	 * @dataProvider provideCacheControl
	 */
	public function testCacheControl( string $url, array $headers, bool $cdn, int $status, string $cc ) {
		ConvertibleTimestamp::setFakeTime( '20110402090000' );

		$this->overrideConfigValues( [
			MainConfigNames::ScriptPath => '/w',
			MainConfigNames::Script => '/w/index.php',
			MainConfigNames::ArticlePath => '/wiki/$1',
			MainConfigNames::UseCdn => $cdn,
			MainConfigNames::CdnMaxAge => 604800,
			MainConfigNames::CacheEpoch => '20030516000000',
		] );

		$query = wfCgiToArray( parse_url( $url, PHP_URL_QUERY ) );
		$title = Title::newFromText( $query['title'] );
		$context = RequestContext::newExtraneousContext( $title, $query );
		$context->getRequest()->setRequestURL( $url );
		$context->getRequest()->setHeaders( $headers );

		// Simulate via ActionEntryPoint instead of ActionFactory/Action::show,
		// because we ActionEntryPoint::performAction influences the behavior
		// via its setCdnMaxAge call.
		$entryPoint = TestingAccessWrapper::newFromObject( new ActionEntryPoint(
			$context,
			new MockEnvironment( $context->getRequest() ),
			$this->getServiceContainer()
		) );
		$entryPoint->enableOutputCapture();
		try {
			$entryPoint->performRequest();
		} catch ( HttpError $e ) {
			// Simulate MediaWikiEntryPoint::run catching Throwable, and
			// MWExceptionHandler::handleException calling HttpError::report.
			// HttpError::report normally calls header() which we can't test.
			// We'd see 500 without this, set preliminarily by MediaWikiEntryPoint::run.
			$context->getRequest()->response()->statusHeader( $e->getStatusCode() );
		}
		$entryPoint->getCapturedOutput();

		$this->assertSame(
			$status,
			$context->getRequest()->response()->getStatusCode() ?? 200
		);
		$this->assertSame(
			$cc,
			$context->getRequest()->response()->getHeader( 'Cache-Control' )
		);
	}

	public static function provideAllowContentType() {
		$all = [ 'text/javascript', 'text/css', 'application/json' ];
		$allNonJs = [ 'application/json', 'text/css' ];
		$allNonCss = [ 'application/json', 'text/javascript' ];
		$json = [ 'application/json' ];

		// Format: message => [ Page title, Accepted types, Strict accepted types, Protected (yes/no/any) ]
		// * Accepted types: List of `action=raw&ctype=...` values for which we allow a response, no error.
		// * Strict accepted types: List of values for which we allow a response, no error and no warning.
		//   If null, same as accepted types. Cases which warn today could, one day, be upgraded to errors.
		// * Protected: Specify true/false if the result differs depending on whether the page is protected.
		//   If not specified, both cases will be tested. Cases which are allowed if protected today could,
		//   one day, be disallowed.

		// For example: Normal wiki pages today allow all non-JS types if unprotected,
		// and all types including JS if protected, but that emits a warning.

		// phpcs:disable Universal.WhiteSpace, MediaWiki.WhiteSpace
		yield 'Any normal page'             => [ 'Hello',                 $json,      null,       false ];
		yield 'Any normal page (P)'         => [ 'Hello',                 $all,       $json,      true  ];

		yield 'Site JS page'                => [ 'MediaWiki:Foo.js',      $all,       $allNonCss,       ];
		yield 'Site CSS page'               => [ 'MediaWiki:Foo.css',     $all,       $allNonJs,        ];
		yield 'Site JSON page'              => [ 'MediaWiki:Foo.json',    $all,       $json,            ];
		yield 'Site wiki page'              => [ 'MediaWiki:Foo',         $all,       $json,            ];

		yield 'Existing user JS page'       => [ 'User:Exists/foo.js',    $allNonCss, null,       false ];
		yield 'Existing user JS page (P)'   => [ 'User:Exists/foo.js',    $all,       $allNonCss, true  ];
		yield 'Existing user CSS page'      => [ 'User:Exists/foo.css',   $allNonJs,  null,       false ];
		yield 'Existing user CSS page (P)'  => [ 'User:Exists/foo.css',   $all,       $allNonJs,  true  ];
		yield 'Existing user JSON page'     => [ 'User:Exists/foo.json',  $json,      null,       false ];
		yield 'Existing user JSON page (P)' => [ 'User:Exists/foo.json',  $all,       $json,      true  ];
		yield 'Existing user wiki page'     => [ 'User:Exists/foo',       $json,      null,       false ];
		yield 'Existing user wiki page (P)' => [ 'User:Exists/foo',       $all,       $json,      true  ];

		yield 'Missing user JS page'        => [ 'User:Missing/foo.js',   [],         null,             ];
		yield 'Missing user CSS page'       => [ 'User:Missing/foo.css',  [],         null,             ];
		yield 'Missing user JSON page'      => [ 'User:Missing/foo.json', [],         null,             ];
		yield 'Missing user wiki page'      => [ 'User:Missing/foo',      $json,      null,       false ];
		yield 'Missing user wiki page (P)'  => [ 'User:Missing/foo',      $all,       $json,      true  ];
		// phpcs:enable
	}

	/**
	 * @dataProvider provideAllowContentType
	 */
	public function testAllowContentType( string $titleStr, array $validCTypes, ?array $strictValidCTypes = null, ?bool $protected = null ) {
		if ( $protected === null ) {
			$this->testAllowContentType( $titleStr, $validCTypes, $strictValidCTypes, true );
			$this->testAllowContentType( $titleStr, $validCTypes, $strictValidCTypes, false );
			return;
		}
		if ( $strictValidCTypes === $validCTypes ) {
			$this->fail( 'Strict-valid types same as valid types, specify `null` instead' );
		} elseif ( $strictValidCTypes === null ) {
			$strictValidCTypes = $validCTypes;
		}

		static $allCTypes = [ 'text/x-wiki', 'text/javascript', 'text/css', 'application/json', '', ];
		// Always valid
		$validCTypes = [ ...$validCTypes, 'text/x-wiki', '' ];
		$strictValidCTypes = [ ...$strictValidCTypes, 'text/x-wiki', '' ];

		$actualValidCTypes = [];
		$actualStrictValidCTypes = [];

		foreach ( $allCTypes as $ctype ) {
			$query = [ 'action' => 'raw', 'ctype' => $ctype ];
			$title = Title::newFromText( $titleStr );

			$this->assertStatusOK( $this->editPage( $title, '{"test": "test"}' ) );
			$cascade = false;
			if ( $protected ) {
				$this->assertStatusOK( $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title )->doUpdateRestrictions(
					[ 'edit' => 'sysop' ], [],
					$cascade, 'Testing', $this->getTestSysop()->getUserIdentity()
				) );
			} else {
				$this->assertStatusOK( $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title )->doUpdateRestrictions(
					[], [],
					$cascade, 'Testing', $this->getTestSysop()->getUserIdentity()
				) );
			}

			$context = RequestContext::newExtraneousContext( $title, $query );

			$logger = new TestLogger( true );
			$this->setLogger( 'security', $logger );

			/** @var RawAction $action */
			$action = $this->getServiceContainer()->getActionFactory()->getAction( 'raw', $title, $context );
			$actualException = null;
			ob_start();
			try {
				$action->onView();
				$actualValidCTypes[] = $ctype;
			} catch ( HttpError $e ) {
				// Not valid
				$this->assertEquals( 403, $e->getStatusCode() );
			} finally {
				ob_end_clean();
			}

			if ( !$logger->getBuffer() ) {
				$actualStrictValidCTypes[] = $ctype;
			} else {
				$buffer = $logger->getBuffer();
				$this->assertCount( 1, $buffer );
				$this->assertMatchesRegularExpression(
					'/Unsafe|Blocked loading|Did not block loading/',
					$buffer[0][1]
				);
			}
		}

		$protectedStr = " (protected=" . ( $protected ? 'yes' : 'no' ) . ")";
		$this->assertArrayEquals(
			$validCTypes, $actualValidCTypes,
			message: "Accepted correct ctypes for $titleStr$protectedStr"
		);
		$this->assertArrayEquals(
			$strictValidCTypes, $actualStrictValidCTypes,
			message: "Warned about correct ctypes for $titleStr$protectedStr"
		);
	}
}
