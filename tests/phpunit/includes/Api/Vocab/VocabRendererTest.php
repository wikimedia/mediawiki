<?php

namespace MediaWiki\Tests\Api\Vocab;

use InvalidArgumentException;
use JsonSchemaAssertionTrait;
use MediaWiki\Api\Vocab\VocabDialect;
use MediaWiki\Api\Vocab\VocabRenderer;
use MediaWiki\Api\Vocab\VocabTerm;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\Page\PageReferenceValue;
use MediaWiki\Revision\MutableRevisionRecord;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Api\Vocab\VocabRenderer
 * @covers \MediaWiki\Api\Vocab\VocabRendererFactory
 * @covers \MediaWiki\Api\Vocab\VocabTerm
 */
class VocabRendererTest extends MediaWikiIntegrationTestCase {
	use JsonSchemaAssertionTrait;
	use TempUserTestTrait;

	private const SCHEMA_FILE = MW_INSTALL_PATH . '/includes/Rest/schemas/vocabulary-v1-beta.json';
	private const SCHEMA_URL =
		'https://schema.wikimedia.org/repositories/mediawiki/api/fragments/vocabulary-v1-beta.json';

	/**
	 * Each case: key, schema definition, term, then the expected output
	 * of the REST and the action API dialects.
	 */
	public static function provideTerms(): iterable {
		yield 'existing page' => [
			'page', 'PageIdentity', VocabTerm::page( PageIdentityValue::localIdentity( 12, NS_TALK, 'John_Doe' ) ),
			[ 'page' => [ 'namespace' => 1, 'title' => 'Talk:John_Doe', 'id' => 12 ] ],
			[ 'ns' => 1, 'title' => 'Talk:John Doe', 'pageid' => 12 ],
		];
		yield 'nonexisting page' => [
			'page', 'PageIdentity', VocabTerm::page( PageIdentityValue::localIdentity( 0, NS_MAIN, 'Yadda_Yadda' ) ),
			[ 'page' => [ 'namespace' => 0, 'title' => 'Yadda_Yadda', 'id' => 0 ] ],
			[ 'ns' => 0, 'title' => 'Yadda Yadda', 'pageid' => 0 ],
		];
		yield 'special page' => [
			'page', 'PageReference', VocabTerm::pageReference( PageReferenceValue::localReference( NS_SPECIAL, 'Search' ) ),
			[ 'page' => [ 'namespace' => -1, 'title' => 'Special:Search' ] ],
			[ 'ns' => -1, 'title' => 'Special:Search', 'pageid' => 0 ],
		];
		yield 'revision' => [
			'revision', 'RevisionReference', VocabTerm::revision( self::newRevision( 1234, 5678 ) ),
			[ 'revision' => [ 'id' => 1234, 'page_id' => 5678 ] ],
			[ 'revid' => 1234, 'pageid' => 5678 ],
		];
		yield 'named user' => [
			'user', 'UserIdentity', VocabTerm::user( new UserIdentityValue( 1234, 'Joan Doe' ) ),
			[ 'user' => [ 'name' => 'Joan Doe', 'id' => 1234, 'type' => 'named' ] ],
			[ 'user' => 'Joan Doe', 'userid' => 1234 ],
		];
		yield 'temp user' => [
			'user', 'UserIdentity', VocabTerm::user( new UserIdentityValue( 5, '~2026-1' ) ),
			[ 'user' => [ 'name' => '~2026-1', 'id' => 5, 'type' => 'temp' ] ],
			[ 'user' => '~2026-1', 'userid' => 5, 'temp' => true ],
		];
		yield 'anonymous user' => [
			'user', 'UserIdentity', VocabTerm::user( new UserIdentityValue( 0, '123.123.123.123' ) ),
			[ 'user' => [ 'name' => '123.123.123.123', 'type' => 'anonymous' ] ],
			[ 'user' => '123.123.123.123', 'userid' => 0, 'anon' => true ],
		];
		yield 'external user' => [
			'user', 'UserIdentity', VocabTerm::user( new UserIdentityValue( 0, 'MediaWiki default' ) ),
			[ 'user' => [ 'name' => 'MediaWiki default', 'type' => 'external' ] ],
			[ 'user' => 'MediaWiki default', 'userid' => 0, 'anon' => true ],
		];
		yield 'expiry' => [
			'expiry', 'Expiry', VocabTerm::expiry( '20261110121314' ),
			[ 'expiry' => '2026-11-10T12:13:14Z' ],
			[ 'expiry' => '2026-11-10T12:13:14Z' ],
		];
		yield 'infinite expiry' => [
			'expiry', 'Expiry', VocabTerm::expiry( 'infinity' ),
			[ 'expiry' => '' ],
			[ 'expiry' => 'infinity' ],
		];
	}

	private static function newRevision( int $revId, int $pageId ): MutableRevisionRecord {
		$revision = new MutableRevisionRecord( PageIdentityValue::localIdentity( $pageId, NS_MAIN, 'Foo' ) );
		$revision->setId( $revId );
		return $revision;
	}

	private function getRenderer( VocabDialect $dialect ): VocabRenderer {
		return $this->getServiceContainer()->getVocabRendererFactory()->getRenderer( $dialect );
	}

	/**
	 * @dataProvider provideTerms
	 */
	public function testRenderTerms( string $key, string $def, VocabTerm $term, array $rest, array $action ) {
		$this->enableAutoCreateTempUser();

		$vals = $this->getRenderer( VocabDialect::Rest26 )->renderTerms( [ $key => $term ] );
		$this->assertSame( $rest, $vals );
		$this->assertMatchesJsonSchema(
			[ '$ref' => self::SCHEMA_URL . '#/$defs/' . $def ],
			json_encode( $vals[$key] ),
			[ self::SCHEMA_URL => self::SCHEMA_FILE ]
		);

		$this->assertSame( $action, $this->getRenderer( VocabDialect::ActionLegacy )->renderTerms( [ $key => $term ] ) );
	}

	public function testFieldOptions() {
		$renderer = $this->getRenderer( VocabDialect::ActionLegacy );
		$page = VocabTerm::page( PageIdentityValue::localIdentity( 12, NS_TALK, 'Foo' ) );
		$legacy = static fn ( array $options ) => $renderer->render(
			$page->withOptionsFor( VocabDialect::ActionLegacy, $options )
		);

		// Fields not mentioned keep the dialect's entry
		$this->assertSame( [ 'pageid' => 12 ], $legacy( [ 'fields' => [ 'namespace' => false, 'title' => false ] ] ) );
		$this->assertSame(
			[ 'fromns' => 1, 'fromtitle' => 'Talk:Foo', 'frompageid' => 12 ],
			$legacy( [ 'prefix' => 'from' ] )
		);
		// A rename keeps the dialect's conversion
		$this->assertSame(
			[ 'ns' => 1, 'name' => 'Talk:Foo', 'id' => 12 ],
			$legacy( [ 'fields' => [ 'title' => 'name', 'id' => 'id' ] ] )
		);
		// A conversion replaces it, or enables a field with a conversion
		$this->assertSame(
			[ 'ns' => 1, 'title' => 'Talk:Foo', 'pageid' => 12, 'text' => 'Foo' ],
			$legacy( [ 'fields' => [ 'unprefixed_title' => [ 'text', 'spaces' ] ] ] )
		);
		$this->assertSame( 'Talk:Foo', $legacy( [ 'pluck' => 'title' ] ) );
		// Options for one dialect do not affect another
		$this->assertSame(
			[ 'namespace' => 1, 'title' => 'Talk:Foo', 'id' => 12, 'unprefixed_title' => 'Foo' ],
			$this->getRenderer( VocabDialect::Rest26 )->render(
				$page->withOptionsFor( VocabDialect::ActionLegacy, [ 'pluck' => 'title' ] )
					->withOptionsFor( VocabDialect::Rest26, [ 'fields' => [ 'unprefixed_title' => true ] ] )
			)
		);
		// Options for the same dialect merge, fields per field
		$twice = $page->withOptionsFor( VocabDialect::ActionLegacy, [ 'fields' => [ 'id' => false ] ] )
			->withOptionsFor( VocabDialect::ActionLegacy, [ 'fields' => [ 'title' => false ] ] );
		$this->assertSame( [ 'ns' => 1 ], $renderer->render( $twice ) );
	}

	public function testUserRenames() {
		// As list=blocks would need for by and byid
		$user = VocabTerm::user( new UserIdentityValue( 0, '127.0.0.1' ) )
			->withOptionsFor( VocabDialect::ActionLegacy, [ 'fields' => [ 'name' => 'by', 'id' => 'byid' ] ] );
		$this->assertSame(
			[ 'by' => '127.0.0.1', 'byid' => 0, 'anon' => true ],
			$this->getRenderer( VocabDialect::ActionLegacy )->render( $user )
		);

		// No flags with a prefix: keys like byanon never existed
		$prefixed = VocabTerm::user( new UserIdentityValue( 0, '127.0.0.1' ) )
			->withOptionsFor( VocabDialect::ActionLegacy, [ 'prefix' => 'by' ] );
		$this->assertSame(
			[ 'byuser' => '127.0.0.1', 'byuserid' => 0 ],
			$this->getRenderer( VocabDialect::ActionLegacy )->render( $prefixed )
		);
	}

	public function testAnonFlagDoesNotNeedTheId() {
		$user = VocabTerm::user( new UserIdentityValue( 5, 'Foo' ) )
			->withOptionsFor( VocabDialect::ActionLegacy, [ 'fields' => [ 'id' => false ] ] );
		// A registered user without the id field is still not anon
		$this->assertSame( [ 'user' => 'Foo' ], $this->getRenderer( VocabDialect::ActionLegacy )->render( $user ) );
	}

	public static function provideInvalidOptions(): iterable {
		yield 'unknown option' => [ [ 'feilds' => [] ] ];
		yield 'unknown field' => [ [ 'fields' => [ 'tilte' => true ] ] ];
		yield 'invalid entry' => [ [ 'fields' => [ 'title' => 42 ] ] ];
		yield 'closure' => [ [ 'fields' => [ 'title' => static fn () => [] ] ] ];
		yield 'unknown conversion' => [ [ 'fields' => [ 'title' => [ 'title', 'nope' ] ] ] ];
		yield 'old callable form' => [ [ 'fields' => [ 'title' => [ VocabRenderer::class, 'spaces', 'title' ] ] ] ];
		yield 'pluck not a key' => [ [ 'pluck' => [ 'title', 'spaces' ] ] ];
	}

	/**
	 * @dataProvider provideInvalidOptions
	 */
	public function testInvalidOptions( array $options ) {
		$this->expectException( InvalidArgumentException::class );
		VocabTerm::pageReference( PageReferenceValue::localReference( NS_MAIN, 'Foo' ) )
			->withOptionsFor( VocabDialect::ActionLegacy, $options );
	}

	public function testFactoryKeepsOneRendererPerDialect() {
		$factory = $this->getServiceContainer()->getVocabRendererFactory();
		$legacy = $factory->getRenderer( VocabDialect::ActionLegacy );
		$this->assertSame( $legacy, $factory->getRenderer( VocabDialect::ActionLegacy ) );
		$this->assertNotSame( $legacy, $factory->getRenderer( VocabDialect::Rest26 ) );
	}

	public function testDialectTables() {
		// Every kind renders in every dialect, so the tables and their conversions are complete
		$terms = [
			VocabTerm::page( PageIdentityValue::localIdentity( 1, NS_MAIN, 'Foo' ) ),
			VocabTerm::revision( self::newRevision( 2, 1 ) ),
			VocabTerm::user( new UserIdentityValue( 3, 'Foo' ) ),
			VocabTerm::expiry( 'infinity' ),
		];
		foreach ( VocabDialect::cases() as $dialect ) {
			foreach ( $terms as $term ) {
				$this->assertNotNull( $this->getRenderer( $dialect )->render( $term ), "{$dialect->value} {$term->kind}" );
			}
		}
	}

	public function testRenderTermsKeepsExplicitKeys() {
		$renderer = $this->getRenderer( VocabDialect::ActionLegacy );
		$data = [
			'rcid' => 1,
			'page' => VocabTerm::pageReference( PageReferenceValue::localReference( NS_MAIN, 'Foo' ) ),
			'title' => 'Rewritten',
		];
		// Spread in place, without overwriting the explicit title
		$this->assertSame(
			[ 'rcid' => 1, 'ns' => 0, 'pageid' => 0, 'title' => 'Rewritten' ],
			$renderer->renderTerms( $data )
		);

		$plain = [ 'a' => 1, 'b' => [ 'c' => 2 ] ];
		$this->assertSame( $plain, $renderer->renderTerms( $plain ) );
	}

	public static function provideDomainObjects(): iterable {
		yield 'Title' => [
			Title::makeTitle( NS_TALK, 'Foo_bar' ),
			'Talk:Foo bar',
			[ 'namespace' => 1, 'title' => 'Talk:Foo_bar' ],
		];
		yield 'PageIdentityValue' => [
			PageIdentityValue::localIdentity( 7, NS_TALK, 'Foo_bar' ),
			'Talk:Foo bar',
			[ 'namespace' => 1, 'title' => 'Talk:Foo_bar', 'id' => 7 ],
		];
		yield 'PageReferenceValue' => [
			PageReferenceValue::localReference( NS_SPECIAL, 'Search' ),
			'Special:Search',
			[ 'namespace' => -1, 'title' => 'Special:Search' ],
		];
		yield 'UserIdentityValue' => [
			new UserIdentityValue( 5, 'Foo' ),
			'Foo',
			[ 'name' => 'Foo', 'id' => 5, 'type' => 'named' ],
		];
	}

	/**
	 * @dataProvider provideDomainObjects
	 */
	public function testDomainObjects( object $value, string $legacy, array $rest ) {
		// In the action API, the string the object has always been cast to
		$this->assertSame( [ 'x' => $legacy ], $this->getRenderer( VocabDialect::ActionLegacy )->renderTerms( [ 'x' => $value ] ) );
		$this->assertSame( [ 'x' => $rest ], $this->getRenderer( VocabDialect::Rest26 )->renderTerms( [ 'x' => $value ] ) );
	}

	public function testDomainObjectsOnlyLoadWhatIsRendered() {
		$user = $this->createNoOpMock( UserIdentity::class, [ 'getName' ] );
		$user->method( 'getName' )->willReturn( 'Foo' );
		$page = $this->createNoOpMock( PageIdentity::class, [ 'getNamespace', 'getDBkey', 'getWikiId', 'assertWiki' ] );
		$page->method( 'getNamespace' )->willReturn( NS_MAIN );
		$page->method( 'getDBkey' )->willReturn( 'Foo_bar' );
		$page->method( 'getWikiId' )->willReturn( PageIdentity::LOCAL );

		$this->assertSame(
			[ 'u' => 'Foo', 'p' => 'Foo bar' ],
			$this->getRenderer( VocabDialect::ActionLegacy )->renderTerms( [ 'u' => $user, 'p' => $page ] )
		);
	}

	public function testPageCopiesATitle() {
		// Asking a Title for its ID may hit the database, so the term never does
		$term = VocabTerm::page( Title::makeTitle( NS_MAIN, 'Foo' ) );
		$this->assertInstanceOf( PageReferenceValue::class, $term->value );
	}

	public function testInterwikiTitleIsNotATerm() {
		$this->assertNull( VocabTerm::fromValue( Title::makeTitle( NS_MAIN, 'Foo', '', 'en' ) ) );
	}

	public function testRenderTree() {
		$data = [ 'items' => [ [ 'page' => PageReferenceValue::localReference( NS_MAIN, 'Foo' ) ] ], 'n' => 1 ];
		$this->assertSame(
			[ 'items' => [ [ 'page' => [ 'namespace' => 0, 'title' => 'Foo' ] ] ], 'n' => 1 ],
			$this->getRenderer( VocabDialect::Rest26 )->renderTree( $data )
		);
	}
}
