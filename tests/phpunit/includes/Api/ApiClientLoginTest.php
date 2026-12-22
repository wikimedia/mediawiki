<?php

namespace MediaWiki\Tests\Api;

use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentityValue;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group API
 * @group Database
 * @group medium
 *
 * @covers \MediaWiki\Api\ApiClientLogin
 */
class ApiClientLoginTest extends ApiTestCase {

	private function getDBTouched( User $user ): string {
		return wfTimestamp( TS_MW, $this->getDb()->newSelectQueryBuilder()
			->select( 'user_touched' )
			->from( 'user' )
			->where( [ 'user_id' => $user->getId() ] )
			->caller( __METHOD__ )
			->fetchField() );
	}

	private function doClientLogin( string $name, string $password ): array {
		$anon = new UltimateAuthority( new UserIdentityValue( 0, '127.0.0.1' ) );
		$ret = $this->doApiRequest( [
			'action' => 'query',
			'meta' => 'tokens',
			'type' => 'login',
		], null, false, $anon );
		return $this->doApiRequest( [
			'action' => 'clientlogin',
			'logintoken' => $ret[0]['query']['tokens']['logintoken'],
			'username' => $name,
			'password' => $password,
			'loginreturnurl' => 'http://example.org/',
		], $ret[2], false, $anon );
	}

	public function testGoodPassUpdatesTouched() {
		$testUser = $this->getMutableTestUser();
		$user = $testUser->getUser();
		$oldTouched = $this->getDBTouched( $user );
		// Past the debounce period of User::debouncedDBTouch()
		$now = (int)wfTimestamp( TS_UNIX, $oldTouched ) + 86400;
		ConvertibleTimestamp::setFakeTime( $now );

		$ret = $this->doClientLogin( $user->getName(), $testUser->getPassword() );

		$this->assertSame( 'PASS', $ret[0]['clientlogin']['status'] );
		$this->assertGreaterThanOrEqual( wfTimestamp( TS_MW, $now ), $this->getDBTouched( $user ) );
	}

	public function testBadPassDoesNotUpdateTouched() {
		$testUser = $this->getMutableTestUser();
		$user = $testUser->getUser();
		$oldTouched = $this->getDBTouched( $user );
		ConvertibleTimestamp::setFakeTime( (int)wfTimestamp( TS_UNIX, $oldTouched ) + 86400 );

		$ret = $this->doClientLogin( $user->getName(), 'wrong password' );

		$this->assertSame( 'FAIL', $ret[0]['clientlogin']['status'] );
		$this->assertSame( $oldTouched, $this->getDBTouched( $user ) );
	}
}
