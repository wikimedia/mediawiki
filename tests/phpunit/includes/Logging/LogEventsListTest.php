<?php
namespace MediaWiki\Tests\Logging;

use MediaWiki\Block\BlockUser;
use MediaWiki\Block\Restriction\NamespaceRestriction;
use MediaWiki\Context\RequestContext;
use MediaWiki\Logging\LogEntryBase;
use MediaWiki\Logging\LogEventsList;
use MediaWiki\MainConfigNames;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * @group Database
 * @covers \MediaWiki\Logging\LogEventsList::getBlockLogWarningBox
 */
class LogEventsListTest extends MediaWikiIntegrationTestCase {

	/** @var UltimateAuthority */
	private static $admin;
	/** @var User */
	private static $badActor;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			MainConfigNames::LanguageCode => 'qqx',
			MainConfigNames::EnableMultiBlocks => true
		] );
	}

	public function addDBDataOnce(): void {
		self::$admin = new UltimateAuthority( $this->getTestSysop()->getUser() );
		self::$badActor = $this->getTestUser()->getUser();
	}

	private function getBlockNotice(
		?UserIdentity $user,
		?Title $title = null,
		array|callable $additionalParams = []
	): ?string {
		$services = $this->getServiceContainer();
		$context = new RequestContext();
		$context->setLanguage( 'qqx' );

		return LogEventsList::getBlockLogWarningBox(
			$services->getDatabaseBlockStore(),
			$services->getNamespaceInfo(),
			$context,
			$services->getLinkRenderer(),
			$user,
			$title,
			$additionalParams
		);
	}

	public function testBlockNoticeForNoUser() {
		$this->assertNull(
			$this->getBlockNotice( null ),
			'Should return null when no user is passed'
		);
	}

	public function testBlockNoticeForUnblockedUser() {
		$this->assertNull(
			$this->getBlockNotice( self::$badActor ),
			'Should return null for unblocked user'
		);
	}

	public static function provideSitewideBlockData(): array {
		return [
			'Blocked account' => [ static fn () => self::$badActor ],
			'Blocked IP' => [ static fn () => null ],
		];
	}

	/**
	 * @dataProvider provideSitewideBlockData
	 * Covers:
	 * - blocked-notice-logextract
	 * - blocked-notice-logextract-anon
	 */
	public function testBlockNoticeForSitewideBlock( callable $userCallback ) {
		$services = $this->getServiceContainer();
		$user = $userCallback() ?? $services->getUserFactory()->newAnonymous();
		$block = $services->getBlockUserFactory()->newBlockUser(
			$user,
			self::$admin,
			'infinity'
		)->placeBlock();
		$this->assertStatusGood( $block, 'Sitewide block was not placed' );

		$html = $this->getBlockNotice( $user );
		$this->assertNotNull( $html, 'Expected a block notice' );
		if ( $user->isAnon() ) {
			$this->assertMatchesRegularExpression(
				'/blocked-notice-logextract-anon(?!-)/',
				$html,
				'Should contain sitewide anon block message'
			);
		} else {
			$this->assertMatchesRegularExpression(
				'/blocked-notice-logextract(?!-)/',
				$html,
				'Should contain sitewide block message'
			);
		}
	}

	public static function providePartialBlockData(): array {
		return [
			'Account blocked in User NS' => [ static fn () => self::$badActor, NS_USER ],
			'Account blocked in Main NS' => [ static fn () => self::$badActor, NS_MAIN ],
			'IP blocked in User NS' => [ static fn () => null, NS_USER ],
			'IP blocked in Main NS' => [ static fn () => null, NS_MAIN ],
		];
	}

	/**
	 * @dataProvider providePartialBlockData
	 * Covers:
	 * - blocked-notice-logextract-anon-partial
	 * - blocked-notice-logextract-partial
	 */
	public function testBlockNoticeForPartialBlock( callable $userCallback, int $titleNs ) {
		$services = $this->getServiceContainer();
		$user = $userCallback() ?? $services->getUserFactory()->newAnonymous();
		$block = $services->getBlockUserFactory()->newBlockUser(
			$user,
			self::$admin,
			'infinity',
			'',
			[ 'isPartial' => true ],
			[ new NamespaceRestriction( 0, NS_USER ) ]
		)->placeBlock();
		$this->assertStatusGood( $block, 'Partial block was not placed' );

		$html = $this->getBlockNotice(
			$user,
			Title::makeTitle( $titleNs, $user->getName() )
		);
		if ( $titleNs === NS_USER ) {
			$this->assertNotNull( $html, 'Expected a block notice' );
			if ( $user->isAnon() ) {
				$pattern = 'blocked-notice-logextract-anon-partial';
				$error = 'Should contain partial anon block message';
			} else {
				$pattern = 'blocked-notice-logextract-partial';
				$error = 'Should contain partial block message';
			}
			$this->assertStringContainsString( $pattern, $html, $error );
		} else {
			$this->assertNull( $html, 'Expected no block notice' );
		}
	}

	public static function provideLogParamsMigrationStage(): array {
		return [
			'serialized PHP' => [ SCHEMA_COMPAT_OLD, "\"blockId\";i:" ],
			'JSON' => [ SCHEMA_COMPAT_NEW, "\"blockId\":" ],
		];
	}

	/**
	 * The active block's log entry must be found whichever format
	 * $wgLogParamsMigrationStage writes log_params in.
	 *
	 * @dataProvider provideLogParamsMigrationStage
	 */
	public function testBlockNoticeForLogParamsMigrationStage( int $stage, string $expectedFragment ) {
		$this->overrideConfigValue( MainConfigNames::LogParamsMigrationStage, $stage );
		$user = $this->getMutableTestUser()->getUser();
		$reason = 'migration-stage-block-reason';
		$status = $this->getServiceContainer()->getBlockUserFactory()->newBlockUser(
			$user,
			self::$admin,
			'infinity',
			$reason
		)->placeBlock();
		$this->assertStatusGood( $status, 'Block was not placed' );
		$blockId = $status->getValue()->getId();

		$logParams = $this->getDb()->newSelectQueryBuilder()
			->select( 'log_params' )
			->from( 'logging' )
			->where( [ 'log_type' => 'block', 'log_action' => 'block' ] )
			->orderBy( 'log_id', SelectQueryBuilder::SORT_DESC )
			->caller( __METHOD__ )
			->fetchField();
		$this->assertStringContainsString( $expectedFragment . $blockId, $logParams );

		$html = $this->getBlockNotice( $user );
		$this->assertNotNull( $html, 'Expected a block notice' );
		$this->assertStringContainsString( $reason, $html );
	}

	/**
	 * Log entries written before log_params switched to JSON store a serialized
	 * PHP array; the active block's entry must still be found for those.
	 */
	public function testBlockNoticeForLegacySerializedLogParams() {
		$this->overrideConfigValue( MainConfigNames::LogParamsMigrationStage, SCHEMA_COMPAT_NEW );
		$user = $this->getMutableTestUser()->getUser();
		$reason = 'legacy-serialized-block-reason';
		$status = $this->getServiceContainer()->getBlockUserFactory()->newBlockUser(
			$user,
			self::$admin,
			'infinity',
			$reason
		)->placeBlock();
		$this->assertStatusGood( $status, 'Block was not placed' );
		$blockId = $status->getValue()->getId();

		$row = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'log_id', 'log_params' ] )
			->from( 'logging' )
			->where( [ 'log_type' => 'block', 'log_action' => 'block' ] )
			->orderBy( 'log_id', SelectQueryBuilder::SORT_DESC )
			->caller( __METHOD__ )
			->fetchRow();
		$params = LogEntryBase::extractParams( $row->log_params );
		$this->assertSame( $blockId, $params['blockId'] );

		$this->getDb()->newUpdateQueryBuilder()
			->update( 'logging' )
			->set( [ 'log_params' => serialize( $params ) ] )
			->where( [ 'log_id' => $row->log_id ] )
			->caller( __METHOD__ )
			->execute();

		$html = $this->getBlockNotice( $user );
		$this->assertNotNull( $html, 'Expected a block notice' );
		$this->assertStringContainsString( $reason, $html,
			'The block log entry with serialized params is not shown'
		);
	}

	public static function provideMultiBlockData(): array {
		return self::provideSitewideBlockData();
	}

	/**
	 * @dataProvider provideMultiBlockData
	 * Covers:
	 * - blocked-notice-logextract-anon-multi
	 * - blocked-notice-logextract-multi
	 */
	public function testBlockNoticeForMultiBlocks( callable $userCallback ) {
		$services = $this->getServiceContainer();
		$user = $userCallback() ?? $services->getUserFactory()->newAnonymous();
		$blockUserFactory = $services->getBlockUserFactory();
		for ( $i = 1; $i <= 2; $i++ ) {
			$block = $blockUserFactory->newBlockUser(
				$user,
				self::$admin,
				'infinity',
				$i
			)->placeBlock( BlockUser::CONFLICT_NEW );
			$this->assertStatusGood( $block, "Block $i was not placed" );
		}

		$html = $this->getBlockNotice( $user );
		$this->assertNotNull( $html, 'Expected a block notice' );
		if ( $user->isAnon() ) {
			$pattern = 'blocked-notice-logextract-anon-multi';
			$error = 'Should contain anon multi-block message';
		} else {
			$pattern = 'blocked-notice-logextract-multi';
			$error = 'Should contain multi-block message';
		}
		$this->assertStringContainsString( $pattern, $html, $error );
	}

	public static function provideMultiIpBlockData(): array {
		$ip = '255.255.255.255';
		$cidr31 = '255.255.255.254/31';
		$cidr30 = '255.255.255.252/30';
		return [
			'Single direct IP block' => [
				'targets' => [ $ip ],
				'expected' => $ip,
				'blockId' => 1
			],
			'Direct IP + range block (direct preferred)' => [
				'targets' => [ $ip, $cidr31 ],
				'expected' => $ip,
				'blockId' => 1
			],
			'Multiple identical direct IP blocks (latest wins)' => [
				'targets' => [ $ip, $ip, $cidr31 ],
				'expected' => $ip,
				'blockId' => 2
			],
			'Interleaved IP and range blocks (latest direct IP wins)' => [
				'targets' => [ $ip, $cidr31, $ip ],
				'expected' => $ip,
				'blockId' => 3
			],
			'Single range block' => [
				'targets' => [ $cidr31 ],
				'expected' => $cidr31,
				'blockId' => 1
			],
			'Two different ranges (prefer more specific /31)' => [
				'targets' => [ $cidr31, $cidr30 ],
				'expected' => $cidr31,
				'blockId' => 1
			],
			'Duplicate range blocks (latest wins)' => [
				'targets' => [ $cidr31, $cidr31, $cidr30 ],
				'expected' => $cidr31,
				'blockId' => 2
			],
			'Interleaved range blocks (latest /31 wins)' => [
				'targets' => [ $cidr31, $cidr30, $cidr31 ],
				'expected' => $cidr31,
				'blockId' => 3
			],
		];
	}

	/**
	 * @dataProvider provideMultiIpBlockData
	 */
	public function testBlockNoticeForMultiIpBlocks( array $targets, string $expected, int $blockId ) {
		$blockUserFactory = $this->getServiceContainer()->getBlockUserFactory();
		foreach ( $targets as $i => $ipStr ) {
			$id = $i + 1;
			$block = $blockUserFactory->newBlockUser(
				$ipStr,
				self::$admin,
				'infinity',
				$id
			)->placeBlock( BlockUser::CONFLICT_NEW );
			$this->assertStatusGood( $block, "Block #$id for $ipStr was not placed" );
		}

		$html = $this->getBlockNotice( UserIdentityValue::newAnonymous( $expected ) );
		$this->assertNotNull( $html, 'Expected a block notice' );
		if ( count( $targets ) > 1 ) {
			$this->assertStringContainsString( 'blocked-notice-logextract-anon-multi', $html );
		} else {
			$this->assertMatchesRegularExpression( '/blocked-notice-logextract-anon(?!-)/', $html );
		}
		$this->assertStringContainsString( $expected, $html,
			'The block notice does not contain a log for ' . $expected
		);
		$this->assertStringContainsString( "(parentheses: $blockId)", $html,
			"Block log for ID: $blockId not shown"
		);
	}
}
