<?php

use Wikimedia\Rdbms\IMaintainableDatabase;
use Wikimedia\TestingAccessWrapper;

/**
 * Tests that MediaWikiIntegrationTestCase applies the schema overrides of a test class,
 * and undoes them for the next test class.
 *
 * The test calls setUpSchema() directly, once for a fixture test case that has schema overrides, and once for
 * this test case, which has none. This relies a bit on the internal implementation, but it's possibly the only
 * way to test this using a single test class.
 *
 * @covers \MediaWikiIntegrationTestCase
 * @group Database
 */
class MediaWikiIntegrationTestCaseSchemaTest extends MediaWikiIntegrationTestCase {

	protected function tearDown(): void {
		// Undo the overrides also when an assertion fails, so that they do not
		// stay active for the next test.
		$this->undoFixtureOverrides();
		parent::tearDown();
	}

	/**
	 * Applies the schema overrides of a fixture test case to $this->db, making sure that overrides are read if they
	 * are declared.
	 */
	private function applyFixtureOverrides(): void {
		$fixtureTestCase = new class() extends MediaWikiIntegrationTestCase {
			protected function getSchemaOverrides( IMaintainableDatabase $db ) {
				return [
					'create' => [ 'MediaWikiIntegrationTestCaseTestTable', 'imagelinks' ],
					'drop' => [ 'oldimage' ],
					'alter' => [ 'pagelinks' ],
					'scripts' => [ __DIR__ . '/MediaWikiIntegrationTestCaseSchemaTest.sql' ]
				];
			}
		};
		TestingAccessWrapper::newFromObject( $fixtureTestCase )->setUpSchema( $this->db );
	}

	/**
	 * Undoes the active schema overrides on $this->db, as MediaWikiIntegrationTestCase would do for the next test
	 * class, relying on the fact that this class has no overrides.
	 * This should be called after {@link self::applyFixtureOverrides}.
	 */
	private function undoFixtureOverrides(): void {
		TestingAccessWrapper::newFromObject( $this )->setUpSchema( $this->db );
	}

	public function testOverridesAreApplied() {
		$this->applyFixtureOverrides();

		// Make sure that MediaWikiIntegrationTestCaseTestTable was created
		$this->assertTrue( $this->db->tableExists( 'MediaWikiIntegrationTestCaseTestTable' ) );

		// Make sure that oldimage was dropped
		$this->assertFalse( $this->db->tableExists( 'oldimage' ) );

		// Make sure that imagelinks was overridden
		$this->assertTrue( $this->db->tableExists( 'imagelinks' ) );
		$this->assertTrue( $this->db->fieldExists( 'imagelinks', 'il_frobnitz' ) );
	}

	public function testOverridesAreApplied__alter() {
		// The sql file does ALTER which doesn't exist in sqlite
		$this->markTestSkippedIfDbType( 'sqlite' );
		$this->applyFixtureOverrides();

		// Make sure that pagelinks was altered
		$this->assertTrue( $this->db->tableExists( 'pagelinks' ) );
		$this->assertTrue( $this->db->fieldExists( 'pagelinks', 'pl_frobnitz' ) );
	}

	public function testOverridesAreUndone() {
		$this->applyFixtureOverrides();
		$this->undoFixtureOverrides();

		// Make sure that MediaWikiIntegrationTestCaseTestTable was removed
		$this->assertFalse( $this->db->tableExists( 'MediaWikiIntegrationTestCaseTestTable' ) );

		// Make sure that oldimage was restored
		$this->assertTrue( $this->db->tableExists( 'oldimage' ) );

		// Make sure that imagelinks was restored to the original schema
		$this->assertTrue( $this->db->tableExists( 'imagelinks' ) );
		$this->assertFalse( $this->db->fieldExists( 'imagelinks', 'il_frobnitz' ) );
	}

	public function testOverridesAreUndone__alter() {
		// The sql file does ALTER which doesn't exist in sqlite
		$this->markTestSkippedIfDbType( 'sqlite' );
		$this->applyFixtureOverrides();
		$this->undoFixtureOverrides();

		// Make sure that pagelinks was restored to the original schema
		$this->assertTrue( $this->db->tableExists( 'pagelinks' ) );
		$this->assertFalse( $this->db->fieldExists( 'pagelinks', 'pl_frobnitz' ) );
	}

}
