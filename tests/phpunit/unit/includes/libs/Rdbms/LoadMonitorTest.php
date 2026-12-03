<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

use Psr\Log\NullLogger;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\DBConnectionError;
use Wikimedia\Rdbms\FakeResultWrapper;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;
use Wikimedia\Rdbms\LoadMonitor;
use Wikimedia\Stats\StatsFactory;

/**
 * @covers \Wikimedia\Rdbms\LoadMonitor
 */
class LoadMonitorTest extends MediaWikiUnitTestCase {

	public static function provideScaleLoads() {
		// Server 0 is the primary. A connection count of null means the host is down.
		yield 'replicas scaled by open connections' => [
			[ 0, 100, 100, 100, 100 ],
			[ 0, 50, 100, 150, 200 ],
			[ 0, 130.392, 110.784, 91.176, 71.569 ],
		];
		yield 'busy primary keeps a small load for fallback (T446939)' => [
			[ 1, 100 ],
			[ 8, 23 ],
			[ PHP_FLOAT_MIN, 121.671 ],
		];
		yield 'float load remains non-zero for fallback (T446939)' => [
			[ 0.01, 1 ],
			[ 8, 23 ],
			[ PHP_FLOAT_MIN, 1.217 ],
		];
		yield 'down replica gets no load' => [
			[ 0, 100, 100 ],
			[ 0, null, 20 ],
			[ 0, 0, 83.333 ],
		];
		yield 'down primary with weight gets no load' => [
			[ 1, 100 ],
			[ null, 23 ],
			[ 0, 114.803 ],
		];
	}

	/**
	 * @dataProvider provideScaleLoads
	 */
	public function testScaleLoads( array $loads, array $connCounts, array $expected ) {
		$loadMonitor = $this->newLoadMonitor( $loads, $connCounts, [] );

		$weights = $loads;
		$loadMonitor->scaleLoads( $weights );
		$this->assertEqualsWithDelta( $expected, $weights, 0.001 );
		// The delta hides the difference between 0 and a tiny positive weight
		$isPositive = static fn ( $weight ) => $weight > 0;
		$this->assertSame( array_map( $isPositive, $expected ), array_map( $isPositive, $weights ) );
	}

	public function testCircuitBreaking() {
		$loads = [ 0, 100, 100, 100, 100 ];
		$loadMonitor = $this->newLoadMonitor(
			$loads,
			[ 0, 500, 1000, 1500, 2000 ],
			[ 'maxConnCount' => 400 ]
		);

		$this->expectException( DBConnectionError::class );
		$loadMonitor->scaleLoads( $loads );
	}

	private function newLoadMonitor( array $loads, array $connCounts, array $options ): LoadMonitor {
		$dbArray = [];
		$dbs = [];
		foreach ( $loads as $i => $load ) {
			$dbArray[$i] = [
				'serverName' => "db$i",
				'host' => 'localhost',
				'port' => '3306',
				'dbname' => 'wikidb',
				'tablePrefix' => '',
				'user' => 'wikiuser',
				'password' => 'wikidbpassword',
				'type' => 'mysql',
				'flags' => DBO_TRX,
				'load' => $load,
			];
			if ( $connCounts[$i] === null ) {
				$dbs[$i] = null;
				continue;
			}
			$dbMock = $this->createMock( IDatabase::class );
			$dbMock->method( 'getType' )
				->willReturn( 'mysql' );
			$dbMock->method( 'query' )
				->willReturn( new FakeResultWrapper( [ [ 'pcount' => $connCounts[$i] ] ] ) );
			$dbs[$i] = $dbMock;
		}

		$lbMock = $this->createMock( ILoadBalancer::class );
		$lbMock->method( 'getServerInfo' )
			->willReturnCallback( static function ( $i ) use ( $dbArray ) {
				return $dbArray[$i] ?? false;
			} );
		$lbMock->method( 'getServerName' )
			->willReturnCallback( static function ( $i ) use ( $dbArray ) {
				return $dbArray[$i]['serverName'] ?? false;
			} );
		$lbMock->method( 'getServerConnection' )
			->willReturnCallback( static function ( $i ) use ( $dbs ) {
				return $dbs[$i];
			} );
		$lbMock->method( 'getClusterName' )
			->willReturn( 'test-cluster' );

		return new LoadMonitor(
			$lbMock,
			new HashBagOStuff(),
			new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ),
			new NullLogger(),
			StatsFactory::newNull(),
			$options
		);
	}
}
