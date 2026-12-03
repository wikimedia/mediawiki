<?php

use MediaWiki\MediaWikiServices;
use MediaWiki\ObjectCache\SqlBagOStuff;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\TestingAccessWrapper;

/**
 * @group BagOStuff
 * @group Database
 * @covers \MediaWiki\ObjectCache\SqlBagOStuff
 */
class SqlBagOStuffServerArrayTest extends BagOStuffTestBase {
	protected function newCacheInstance() {
		// Extract server config from main load balancer
		$lb = MediaWikiServices::getInstance()->getDBLoadBalancer();
		$serverInfo = TestingAccessWrapper::newFromObject( $lb )->serverInfo;
		return $this->getServiceContainer()->getObjectCacheFactory()->newFromParams( [
			'class' => SqlBagOStuff::class,
			'servers' => [ $serverInfo->getServerInfo( 0 ) ]
		] );
	}

	public function testShardConnectionHasClusterName() {
		$lb = MediaWikiServices::getInstance()->getDBLoadBalancer();
		$serverInfo = TestingAccessWrapper::newFromObject( $lb )->serverInfo;
		$cache = $this->getServiceContainer()->getObjectCacheFactory()->newFromParams( [
			'class' => SqlBagOStuff::class,
			'servers' => [ 'pc-test' => $serverInfo->getServerInfo( 0 ) ]
		] );

		$conn = TestingAccessWrapper::newFromObject( $cache )->getConnection( 0 );
		$this->assertSame( 'pc-test', $conn->getLBInfo( IDatabase::LB_CLUSTER_NAME ) );
	}
}
