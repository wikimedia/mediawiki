<?php

namespace MediaWiki\Tests\Api\Vocab;

use MediaWiki\Api\Vocab\VocabFields;
use MediaWiki\Api\Vocab\VocabTerm;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\Page\PageReferenceValue;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Tests\Unit\DummyServicesTrait;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Api\Vocab\VocabFields
 */
class VocabFieldsTest extends MediaWikiUnitTestCase {
	use DummyServicesTrait;

	private function newFields(): VocabFields {
		return new VocabFields( $this->getDummyTitleFormatter(), $this->getDummyUserNameUtils() );
	}

	private function newRevision(): RevisionRecord {
		$revision = $this->createMock( RevisionRecord::class );
		$revision->method( 'getId' )->willReturn( 2 );
		$revision->method( 'getPageId' )->willReturn( 1 );
		return $revision;
	}

	public function testEveryFieldCanBeRead() {
		// A field in FIELDS without a getter would only fail when a dialect renders it
		$terms = [
			VocabTerm::page( PageIdentityValue::localIdentity( 1, NS_MAIN, 'Foo' ) ),
			VocabTerm::revision( $this->newRevision() ),
			VocabTerm::user( new UserIdentityValue( 3, 'Foo' ) ),
			VocabTerm::expiry( '20300101000000' ),
		];
		$fields = $this->newFields();
		foreach ( $terms as $term ) {
			foreach ( VocabFields::FIELDS[$term->kind] as $field ) {
				$this->assertNotNull( $fields->get( $term, $field ), "{$term->kind} $field" );
			}
		}
	}

	public static function provideFacts(): iterable {
		yield 'existing page' => [ VocabTerm::page( PageIdentityValue::localIdentity( 7, NS_TALK, 'Foo_bar' ) ),
			[ 'namespace' => NS_TALK, 'title' => 'Talk:Foo_bar', 'id' => 7, 'unprefixed_title' => 'Foo_bar' ] ];
		yield 'page that does not exist yet' => [ VocabTerm::page( PageIdentityValue::localIdentity( 0, NS_MAIN, 'Foo' ) ),
			[ 'id' => 0 ] ];
		yield 'page reference, never looked up' => [ VocabTerm::pageReference( PageReferenceValue::localReference( NS_MAIN, 'Foo' ) ),
			[ 'id' => null ] ];
		yield 'special page' => [ VocabTerm::pageReference( PageReferenceValue::localReference( NS_SPECIAL, 'Search' ) ),
			[ 'title' => 'Special:Search', 'id' => null ] ];
		yield 'named user' => [ VocabTerm::user( new UserIdentityValue( 5, 'Foo' ) ),
			[ 'name' => 'Foo', 'id' => 5, 'type' => 'named' ] ];
		yield 'anonymous user' => [ VocabTerm::user( new UserIdentityValue( 0, '127.0.0.1' ) ),
			[ 'id' => null, 'type' => 'anonymous' ] ];
		yield 'imported user' => [ VocabTerm::user( new UserIdentityValue( 0, 'imported>Foo' ) ),
			[ 'id' => null, 'type' => 'external' ] ];
		yield 'infinite expiry' => [ VocabTerm::expiry( 'infinity' ),
			[ 'infinite' => true, 'timestamp' => null ] ];
		yield 'expiry' => [ VocabTerm::expiry( '20300101000000' ),
			[ 'infinite' => false, 'timestamp' => '2030-01-01T00:00:00Z' ] ];
	}

	public function testPageThatCannotExistHasNoId() {
		// Like a Title for a special page: an identity, but without an id to ask for
		$page = $this->createMock( PageIdentity::class );
		$page->method( 'canExist' )->willReturn( false );
		$page->expects( $this->never() )->method( 'getId' );
		$this->assertNull( $this->newFields()->get( VocabTerm::page( $page ), 'id' ) );
	}

	/**
	 * @dataProvider provideFacts
	 */
	public function testFacts( VocabTerm $term, array $expected ) {
		$fields = $this->newFields();
		foreach ( $expected as $field => $value ) {
			$this->assertSame( $value, $fields->get( $term, $field ), $field );
		}
	}
}
