<?php

namespace MediaWiki\Tests\Api\Query;

use MediaWiki\Logging\LogPage;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Pins the formatted output of list=recentchanges for the props that refer
 * to the changed page and the performing user, so that changes to how the
 * module builds its result can be checked against it. Key order is not part
 * of the output contract, so it is not compared.
 *
 * @group API
 * @group Database
 * @group medium
 *
 * @covers \MediaWiki\Api\ApiQueryRecentChanges
 */
class ApiQueryRecentChangesOutputTest extends ApiTestCase {
	use MockAuthorityTrait;
	use TempUserTestTrait;

	/** Fields per prop. Fields an entry doesn't have are left out. */
	private const PROP_FIELDS = [
		'title' => [ 'ns', 'title' ],
		'ids' => [ 'pageid', 'revid', 'old_revid', 'rcid' ],
		'user' => [ 'user', 'anon', 'temp', 'userhidden' ],
		'userid' => [ 'userid', 'anon', 'temp', 'userhidden' ],
		'timestamp' => [ 'timestamp' ],
	];

	protected function setUp(): void {
		parent::setUp();
		ConvertibleTimestamp::setFakeTime( '20260102030405' );
		$this->disableAutoCreateTempUser();
	}

	/**
	 * Assert the output for the given props, picking the fields of each
	 * expected entry that the props ask for.
	 *
	 * @param string[] $props
	 * @param array[] $entries All fields of each entry, newest first
	 * @param Authority|null $performer
	 */
	private function assertOutput( array $props, array $entries, ?Authority $performer = null ) {
		$fields = [ 'type', 'actionhidden' ];
		foreach ( $props as $prop ) {
			$fields = array_merge( $fields, self::PROP_FIELDS[$prop] );
		}

		$expected = [];
		foreach ( $entries as $entry ) {
			$expected[] = (object)array_intersect_key( $entry, array_flip( $fields ) );
		}

		$this->assertSameJson(
			(object)[
				'batchcomplete' => true,
				'query' => (object)[ 'recentchanges' => $expected ],
			],
			$this->doFormattedApiRequest(
				[ 'action' => 'query', 'list' => 'recentchanges', 'rclimit' => 50, 'rcprop' => implode( '|', $props ) ],
				$performer
			),
			'rcprop=' . implode( '|', $props )
		);
	}

	/**
	 * All fields the props in PROP_FIELDS can produce for a change to the
	 * given page, other than the user fields.
	 *
	 * @param string $type
	 * @param Title $title
	 * @param int $nth Which change, counting from the latest one
	 * @return array
	 */
	private function getEntry( string $type, Title $title, int $nth = 0 ): array {
		$row = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'rc_id', 'rc_cur_id', 'rc_this_oldid', 'rc_last_oldid' ] )
			->from( 'recentchanges' )
			->where( [ 'rc_namespace' => $title->getNamespace(), 'rc_title' => $title->getDBkey() ] )
			->orderBy( 'rc_id', 'DESC' )
			->offset( $nth )
			->caller( __METHOD__ )
			->fetchRow();

		return [
			'type' => $type,
			'ns' => $title->getNamespace(),
			'title' => $title->getPrefixedText(),
			'pageid' => (int)$row->rc_cur_id,
			'revid' => (int)$row->rc_this_oldid,
			'old_revid' => (int)$row->rc_last_oldid,
			'rcid' => (int)$row->rc_id,
			'timestamp' => '2026-01-02T03:04:05Z',
		];
	}

	private static function getUserFields( UserIdentity $user ): array {
		return [ 'user' => $user->getName(), 'userid' => $user->getId() ]
			+ ( $user->isRegistered() ? [] : [ 'anon' => true ] );
	}

	/**
	 * Restrict the visibility of the latest change to the given page.
	 */
	private function setRcDeleted( Title $title, int $bits ): void {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'recentchanges' )
			->set( [ 'rc_deleted' => $bits ] )
			->where( [ 'rc_namespace' => $title->getNamespace(), 'rc_title' => $title->getDBkey() ] )
			->caller( __METHOD__ )
			->execute();
	}

	public static function provideProps() {
		yield 'all' => [ [ 'title', 'ids', 'user', 'userid', 'timestamp' ] ];
		yield 'title only' => [ [ 'title' ] ];
		yield 'ids only' => [ [ 'ids' ] ];
		yield 'user only' => [ [ 'user' ] ];
		yield 'userid only' => [ [ 'userid' ] ];
		yield 'no page or user fields' => [ [ 'timestamp' ] ];
	}

	/**
	 * @dataProvider provideProps
	 */
	public function testOutput_edits( array $props ) {
		$registered = $this->getTestUser()->getUser();
		$anon = $this->getServiceContainer()->getUserFactory()->newAnonymous( '127.0.0.1' );
		$new = Title::makeTitle( NS_TALK, 'AQRCT New' );
		$edited = Title::makeTitle( NS_MAIN, 'AQRCT Edited' );

		$this->editPage( $new, 'x', '', NS_MAIN, $registered );
		$this->editPage( $edited, 'x', '', NS_MAIN, $registered );
		$this->editPage( $edited, 'y', '', NS_MAIN, $anon );

		$this->assertOutput( $props, [
			$this->getEntry( 'edit', $edited ) + self::getUserFields( $anon ),
			$this->getEntry( 'new', $edited, 1 ) + self::getUserFields( $registered ),
			$this->getEntry( 'new', $new ) + self::getUserFields( $registered ),
		] );
	}

	public function testOutput_tempUser() {
		$this->enableAutoCreateTempUser();
		$performer = $this->mockTempUltimateAuthority();
		$title = Title::makeTitle( NS_MAIN, 'AQRCT Temp' );
		$this->editPage( $title, 'x', '', NS_MAIN, $performer );

		$temp = $performer->getUser();
		$this->assertOutput(
			[ 'title', 'user', 'userid' ],
			[ $this->getEntry( 'new', $title ) + [
				'user' => $temp->getName(), 'userid' => $temp->getId(), 'temp' => true,
			] ]
		);
	}

	public function testOutput_hiddenUser() {
		$user = $this->getTestUser()->getUser();
		$title = Title::makeTitle( NS_MAIN, 'AQRCT Hidden' );
		$this->editPage( $title, 'x', '', NS_MAIN, $user );
		$this->setRcDeleted( $title, RevisionRecord::DELETED_USER );
		$entry = $this->getEntry( 'new', $title );

		// Without the right to see it, only the flag is output. The module
		// checks the rights of the context user, so these are real users
		// rather than mock authorities.
		$this->assertOutput(
			[ 'title', 'user', 'userid' ],
			[ $entry + [ 'userhidden' => true ] ],
			$this->getTestUser()->getAuthority()
		);

		// With it, the user is output too.
		$this->assertOutput(
			[ 'title', 'user', 'userid' ],
			[ $entry + [ 'userhidden' => true ] + self::getUserFields( $user ) ],
			$this->getTestSysop()->getAuthority()
		);
	}

	public function testOutput_logs() {
		$user = $this->getTestUser()->getUser();
		$deleted = Title::makeTitle( NS_MAIN, 'AQRCT Deleted' );
		$this->editPage( $deleted, 'x', '', NS_MAIN, $user );
		$this->deletePage( $deleted, '', $user );

		// A log entry about a page that can't exist.
		$special = Title::makeTitle( NS_SPECIAL, 'Badtitle/AQRCT' );
		$logEntry = new ManualLogEntry( 'test', 'test' );
		$logEntry->setPerformer( $user );
		$logEntry->setTarget( $special );
		$logEntry->publish( $logEntry->insert() );

		// The log entry for the deletion is the latest change to the page.
		$deletion = $this->getEntry( 'log', $deleted ) + self::getUserFields( $user );
		$specialEntry = $this->getEntry( 'log', $special ) + self::getUserFields( $user );
		$this->assertOutput( [ 'title', 'ids', 'user', 'userid' ], [ $specialEntry, $deletion ] );

		// With the action hidden, the page and its IDs are only output to
		// those who may see it.
		$this->setRcDeleted( $special, LogPage::DELETED_ACTION );
		$this->assertOutput(
			[ 'title', 'ids' ],
			[
				[ 'type' => 'log', 'actionhidden' => true, 'rcid' => $specialEntry['rcid'] ],
				$deletion,
			],
			$this->getTestUser()->getAuthority()
		);
		$this->assertOutput(
			[ 'title', 'ids' ],
			[ [ 'actionhidden' => true ] + $specialEntry, $deletion ],
			$this->getTestSysop()->getAuthority()
		);
	}
}
