<?php

namespace MediaWiki\Tests\Unit\RecentChanges\ChangesListQuery;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\MainConfigNames;
use MediaWiki\RecentChanges\ChangesListQuery\ChangesListQuery;
use MediaWiki\RecentChanges\ChangesListQuery\QueryBackend;
use MediaWiki\RecentChanges\ChangesListQuery\TableStatsProvider;
use MediaWiki\Tests\Unit\MockServiceDependenciesTrait;
use Wikimedia\TestingAccessWrapper;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use Wikimedia\Timestamp\TimestampFormat as TS;

/**
 * @covers \MediaWiki\RecentChanges\ChangesListQuery\ChangesListQuery
 */
class ChangesListQueryUnitTest extends \MediaWikiUnitTestCase {
	use MockServiceDependenciesTrait;

	public static function provideSortAndTruncate() {
		return [
			'empty' => [
				10,
				[],
				[]
			],
			'ordering with duplicate timestamps' => [
				10,
				[
					(object)[ 'rc_timestamp' => '20250101000000', 'rc_id' => 3 ],
					(object)[ 'rc_timestamp' => '20250101000000', 'rc_id' => 4 ],
					(object)[ 'rc_timestamp' => '20250102000000', 'rc_id' => 1 ],
					(object)[ 'rc_timestamp' => '20250102000000', 'rc_id' => 2 ],
				],
				[ 2, 1, 4, 3 ],
			],
			'duplicates and truncation' => [
				2,
				[
					(object)[ 'rc_timestamp' => '20250101000000', 'rc_id' => 2 ],
					(object)[ 'rc_timestamp' => '20250101000000', 'rc_id' => 3 ],
					(object)[ 'rc_timestamp' => '20250102000000', 'rc_id' => 1 ],
					(object)[ 'rc_timestamp' => '20250102000000', 'rc_id' => 1 ],
				],
				[ 1, 3 ],
			]
		];
	}

	/**
	 * @dataProvider provideSortAndTruncate
	 * @param int|null $limit
	 * @param \stdClass[] $rows
	 * @param int[] $expected
	 */
	public function testSortAndTruncate( $limit, $rows, $expected ) {
		$config = $this->createMock( \MediaWiki\Config\ServiceOptions::class );
		$config->method( 'get' )->willReturnMap( [
			[ MainConfigNames::WatchlistExpiry, true ],
			[ MainConfigNames::MiserMode, false ],
			[ MainConfigNames::RCMaxAge, 7776000 ],
			[ MainConfigNames::EnableChangesListQueryPartitioning, false ],
			[ MainConfigNames::VirtualDomainsMapping, [] ],
			[ MainConfigNames::LearnerMemberSince, 0 ],
			[ MainConfigNames::ExperiencedUserMemberSince, 0 ],
			[ MainConfigNames::LearnerEdits, 0 ],
			[ MainConfigNames::ExperiencedUserEdits, 0 ],
		] );

		$query = $this->newServiceInstance( ChangesListQuery::class, [
			'config' => $config
		] );
		$finalRows = [];
		$query->sortAndTruncate( $rows, $limit, $finalRows );
		$result = [];
		foreach ( $finalRows as $row ) {
			$result[] = $row->rc_id;
		}
		$this->assertSame( $expected, $result );
	}

	public static function provideShouldDoPartitioning() {
		// RCMaxAge is 90 days, the query period 7 days and the density 0.1,
		// so the estimate is idDelta * 0.1 * 7 / 90
		return [
			'below threshold' => [ 1_000_000, false ],
			'above threshold' => [ 2_000_000, true ],
		];
	}

	/**
	 * @dataProvider provideShouldDoPartitioning
	 * @param int $idDelta
	 * @param bool $expected
	 */
	public function testShouldDoPartitioning( $idDelta, $expected ) {
		$now = 1_700_000_000;
		ConvertibleTimestamp::setFakeTime( $now );

		$config = $this->createMock( ServiceOptions::class );
		$config->method( 'get' )->willReturnMap( [
			[ MainConfigNames::WatchlistExpiry, true ],
			[ MainConfigNames::MiserMode, false ],
			[ MainConfigNames::RCMaxAge, 90 * 86400 ],
			[ MainConfigNames::EnableChangesListQueryPartitioning, true ],
			[ MainConfigNames::VirtualDomainsMapping, [] ],
			[ MainConfigNames::LearnerMemberSince, 0 ],
			[ MainConfigNames::ExperiencedUserMemberSince, 0 ],
			[ MainConfigNames::LearnerEdits, 0 ],
			[ MainConfigNames::ExperiencedUserEdits, 0 ],
		] );
		$rcStats = $this->createMock( TableStatsProvider::class );
		$rcStats->method( 'getIdDelta' )->willReturn( $idDelta );

		/** @var ChangesListQuery $query */
		$query = $this->newServiceInstance( ChangesListQuery::class, [
			'config' => $config,
			'rcStats' => $rcStats,
		] );
		$query->limit( 50 )
			->minTimestamp( ConvertibleTimestamp::convert( TS::MW, $now - 7 * 86400 ) )
			->adjustDensity( QueryBackend::DENSITY_WATCHLIST )
			->joinOrderHint( QueryBackend::JOIN_ORDER_OTHER );

		$this->assertSame( $expected,
			TestingAccessWrapper::newFromObject( $query )->shouldDoPartitioning() );
	}
}
