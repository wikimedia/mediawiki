<?php

namespace MediaWiki\Tests\Maintenance;

use CleanupInvalidDbKeys;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \CleanupInvalidDbKeys
 * @group Database
 */
class CleanupInvalidDbKeysTest extends MaintenanceBaseTestCase {

	/** @var string[] DB keys that the script must leave alone */
	private const VALID_TITLES = [
		'Valid',
		'Valid_title',
		'Has_underscores_in_the_middle',
		'X',
	];

	/** @var string[] DB keys matching /^_|[ \r\n\t]|_$/, which the script must clean up */
	private const INVALID_TITLES = [
		'_Leading_underscore',
		'Trailing_underscore_',
		'Has space',
		"Has\ttab",
		"Has\nnewline",
		"Has\rcarriage_return",
	];

	/** @var string Report written to STDOUT by the script, captured for assertions */
	private string $report = '';

	protected function getMaintenanceClass() {
		return CleanupInvalidDbKeys::class;
	}

	protected function createMaintenance() {
		// The script writes directly to STDOUT and STDERR rather than using
		// Maintenance::output(), so stub those methods to keep the test quiet
		// and capture the report.
		$obj = $this->getMockBuilder( CleanupInvalidDbKeys::class )
			->onlyMethods( [ 'outputStatus', 'writeToReport' ] )
			->getMock();
		$obj->method( 'writeToReport' )->willReturnCallback( function ( $str ) {
			$this->report .= $str;
		} );
		$wrapper = TestingAccessWrapper::newFromObject( $obj );
		$wrapper->isTesting = true;
		return $wrapper;
	}

	private function insertCategoryRows( array $titles ): void {
		$rows = [];
		foreach ( $titles as $title ) {
			$rows[] = [ 'cat_title' => $title ];
		}
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'category' )
			->rows( $rows )
			->caller( __METHOD__ )
			->execute();
	}

	private function insertWatchlistRows( array $titles ): void {
		$rows = [];
		foreach ( $titles as $title ) {
			$rows[] = [
				'wl_user' => 1,
				'wl_namespace' => NS_MAIN,
				'wl_title' => $title,
				'wl_notificationtimestamp' => null,
			];
		}
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'watchlist' )
			->rows( $rows )
			->caller( __METHOD__ )
			->execute();
	}

	private function insertProtectedTitlesRows( array $titles ): void {
		$dbw = $this->getDb();
		$rows = [];
		foreach ( $titles as $title ) {
			$rows[] = [
				'pt_namespace' => NS_MAIN,
				'pt_title' => $title,
				'pt_user' => 1,
				'pt_reason_id' => 1,
				'pt_timestamp' => $dbw->timestamp( '20260101000000' ),
				'pt_expiry' => $dbw->getInfinity(),
				'pt_create_perm' => 'sysop',
			];
		}
		$dbw->newInsertQueryBuilder()
			->insertInto( 'protected_titles' )
			->rows( $rows )
			->caller( __METHOD__ )
			->execute();
	}

	private function insertLoggingRows( array $titles ): void {
		$dbw = $this->getDb();
		$rows = [];
		foreach ( $titles as $title ) {
			$rows[] = [
				'log_type' => 'test',
				'log_action' => 'test',
				'log_timestamp' => $dbw->timestamp( '20260101000000' ),
				'log_actor' => 1,
				'log_namespace' => NS_MAIN,
				'log_title' => $title,
				'log_page' => 0,
				'log_comment_id' => 1,
				'log_params' => '',
			];
		}
		$dbw->newInsertQueryBuilder()
			->insertInto( 'logging' )
			->rows( $rows )
			->caller( __METHOD__ )
			->execute();
	}

	private function getTitles( string $table, string $titleField ): array {
		$titles = $this->getDb()->newSelectQueryBuilder()
			->select( $titleField )
			->from( $table )
			->caller( __METHOD__ )
			->fetchFieldValues();
		sort( $titles );
		return $titles;
	}

	private static function sorted( array $titles ): array {
		sort( $titles );
		return $titles;
	}

	public static function provideDeletingTables() {
		return [
			'category' => [ 'category', 'cat_title', 'insertCategoryRows' ],
			'watchlist' => [ 'watchlist', 'wl_title', 'insertWatchlistRows' ],
			'protected_titles' => [ 'protected_titles', 'pt_title', 'insertProtectedTitlesRows' ],
		];
	}

	/**
	 * Regression test for a bug where the "leading/trailing underscore"
	 * conditions used ISQLPlatform::anyChar() (a LIKE wildcard matching any
	 * character) instead of a literal underscore. That made the script treat
	 * every row as invalid, so running it with --fix deleted every row of
	 * tables such as category, watchlist and protected_titles.
	 *
	 * @dataProvider provideDeletingTables
	 */
	public function testFixDeletesOnlyInvalidRows( string $table, string $titleField, string $insertMethod ) {
		$this->$insertMethod( array_merge( self::VALID_TITLES, self::INVALID_TITLES ) );

		$this->maintenance->setOption( 'table', [ $table ] );
		$this->maintenance->setOption( 'fix', 1 );
		$this->maintenance->execute();

		$this->assertSame(
			self::sorted( self::VALID_TITLES ),
			$this->getTitles( $table, $titleField ),
			"Only rows with invalid titles should be deleted from $table"
		);
	}

	/**
	 * @dataProvider provideDeletingTables
	 */
	public function testFixLeavesTableWithOnlyValidRowsUntouched(
		string $table, string $titleField, string $insertMethod
	) {
		$this->$insertMethod( self::VALID_TITLES );

		$this->maintenance->setOption( 'table', [ $table ] );
		$this->maintenance->setOption( 'fix', 1 );
		$this->maintenance->execute();

		$this->assertSame(
			self::sorted( self::VALID_TITLES ),
			$this->getTitles( $table, $titleField ),
			"No rows should be deleted from $table when every title is valid"
		);
		$this->assertSame( '', $this->report, 'Nothing should be reported as invalid' );
	}

	public function testFixUpdatesOnlyInvalidLoggingRows() {
		$this->insertLoggingRows( array_merge( self::VALID_TITLES, self::INVALID_TITLES ) );

		$this->maintenance->setOption( 'table', [ 'logging' ] );
		$this->maintenance->setOption( 'fix', 1 );
		$this->maintenance->execute();

		$this->assertSame(
			self::sorted( array_merge( self::VALID_TITLES, [
				'Leading_underscore',
				'Trailing_underscore',
				'Has_space',
				'Has_tab',
				'Hasnewline',
				'Hascarriage_return',
			] ) ),
			$this->getTitles( 'logging', 'log_title' )
		);
	}

	public function testDryRunReportsOnlyInvalidRowsAndChangesNothing() {
		$this->insertCategoryRows( array_merge( self::VALID_TITLES, self::INVALID_TITLES ) );

		$this->maintenance->setOption( 'table', [ 'category' ] );
		$this->maintenance->execute();

		$this->assertSame(
			self::sorted( array_merge( self::VALID_TITLES, self::INVALID_TITLES ) ),
			$this->getTitles( 'category', 'cat_title' ),
			'A dry run should not change the database'
		);
		foreach ( self::INVALID_TITLES as $title ) {
			$this->assertStringContainsString( $title, $this->report );
		}
		foreach ( self::VALID_TITLES as $title ) {
			$this->assertDoesNotMatchRegularExpression(
				'/\| ' . preg_quote( $title, '/' ) . '$/m',
				$this->report,
				"Valid title $title should not be reported as invalid"
			);
		}
	}
}
