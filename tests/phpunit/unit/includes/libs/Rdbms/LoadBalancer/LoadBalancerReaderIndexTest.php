<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;
use Wikimedia\Rdbms\LoadBalancer;

/**
 * @covers \Wikimedia\Rdbms\LoadBalancer
 */
class LoadBalancerReaderIndexTest extends MediaWikiUnitTestCase {

	/**
	 * @param array &$requests Receives the getServerConnection() arguments
	 * @return LoadBalancer
	 */
	private function newLoadBalancer( array &$requests ): LoadBalancer {
		$server = [
			'host' => 'localhost',
			'user' => 'wikiuser',
			'password' => '',
			'type' => 'mysql',
			'flags' => DBO_DEFAULT,
		];
		$lb = $this->getMockBuilder( LoadBalancer::class )
			->setConstructorArgs( [ [
				'servers' => [
					[ 'serverName' => 'db-primary', 'load' => 0 ] + $server,
					[ 'serverName' => 'db-replica', 'load' => 1 ] + $server,
				],
				'localDomain' => 'enwiki',
			] ] )
			->onlyMethods( [ 'getServerConnection' ] )
			->getMock();

		$conn = $this->createMock( IDatabase::class );
		$conn->method( 'getLag' )->willReturn( 0 );
		$lb->method( 'getServerConnection' )->willReturnCallback(
			static function ( $i, $domain, $flags = 0 ) use ( &$requests, $conn ) {
				$requests[] = [ $i, $domain, $flags ];
				return $conn;
			}
		);

		return $lb;
	}

	/** Leave out the lag check connections */
	private function getPooledRequests( array $requests ): array {
		return array_values( array_filter(
			$requests,
			static fn ( $request ) => !( $request[2] & ILoadBalancer::CONN_UNTRACKED_GAUGE )
		) );
	}

	public function testReplicaProbeUsesCallerDomain() {
		$requests = [];
		$lb = $this->newLoadBalancer( $requests );

		$lb->getConnectionInternal( ILoadBalancer::DB_REPLICA, [], 'centralauth' );

		$this->assertSame(
			[
				// Probe, then the caller
				[ 1, 'centralauth', ILoadBalancer::CONN_SILENCE_ERRORS ],
				[ 1, 'centralauth', 0 ],
			],
			$this->getPooledRequests( $requests )
		);
	}

	public function testReplicaProbeUsesLocalDomainByDefault() {
		$requests = [];
		$lb = $this->newLoadBalancer( $requests );

		$lb->getConnectionInternal( ILoadBalancer::DB_REPLICA );

		$this->assertSame(
			[
				[ 1, 'enwiki', ILoadBalancer::CONN_SILENCE_ERRORS ],
				[ 1, 'enwiki', 0 ],
			],
			$this->getPooledRequests( $requests )
		);
	}

	public function testGetReaderIndexProbeUsesAnyDomain() {
		$requests = [];
		$lb = $this->newLoadBalancer( $requests );

		$this->assertSame( 1, $lb->getReaderIndex() );
		$this->assertSame(
			[ [ 1, ILoadBalancer::DOMAIN_ANY, ILoadBalancer::CONN_SILENCE_ERRORS ] ],
			$this->getPooledRequests( $requests )
		);
	}
}
