<?php

namespace MediaWiki\Tests\Api\Query;

use MediaWiki\Api\ApiListRestHelper;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiQuery;
use MediaWiki\Api\ApiQueryLogEvents;
use MediaWiki\Api\ApiRestHelperContext;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Block\BlockUser;
use MediaWiki\MainConfigNames;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Tests\ChangeTags\RestrictedTagTestTrait;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\User\UserIdentityValue;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Api\ApiQueryLogEvents
 * @group API
 * @group Database
 * @group medium
 */
class ApiQueryLogEventsTest extends ApiTestCase {
	use TempUserTestTrait;
	use MockAuthorityTrait;
	use RestrictedTagTestTrait;

	public function testExecute() {
		[ $data ] = $this->doApiRequest( [
			'action' => 'query',
			'list' => 'logevents',
		] );
		$this->assertEquals( [ 'batchcomplete' => true, 'query' => [ 'logevents' => [] ] ], $data );
	}

	/**
	 * @group Database
	 */
	public function testLogEventByTempUser() {
		$this->enableAutoCreateTempUser();
		$tempUser = new UserIdentityValue( 1236764321, '~1' );
		$title = $this->getNonexistingTestPage( 'TestPage1' )->getTitle();
		$this->editPage(
			$title,
			'Some Content',
			'Create Page',
			NS_MAIN,
			new UltimateAuthority( $tempUser )
		);

		[ $result ] = $this->doApiRequest( [
			'action' => 'query',
			'list' => 'logevents',
		] );
		$this->assertArrayHasKey( 'temp', $result['query']['logevents'][0] );
		$this->assertTrue( $result['query']['logevents'][0]['temp'] );
	}

	public function testFilterByLogIds() {
		$this->overrideConfigValue( MainConfigNames::EnableMultiBlocks, true );
		$services = $this->getServiceContainer();
		$sysop = $this->getTestSysop()->getUser();
		$badActor = $this->getTestUser()->getUser();

		$services->getChangeTagsStore()->defineTag( 'test' );

		// Fabricate 3 block log entries and tag the second block,
		// to ensure that `leids` works independently of tag filters
		$fakeTime = 1735689600;
		$blockUserFactory = $services->getBlockUserFactory();
		for ( $i = 1; $i <= 3; $i++ ) {
			ConvertibleTimestamp::setFakeTime( $fakeTime + $i );
			$tags = $i === 2 ? [ 'test' ] : null;
			$blockStatus = $blockUserFactory->newBlockUser(
				$badActor->getName(),
				$sysop,
				'infinity',
				$i,
				[],
				[],
				$tags
			)->placeBlock( BlockUser::CONFLICT_NEW );
			$this->assertStatusGood( $blockStatus, "Block #$i was not placed" );
		}

		// Query without filtering
		[ $result1 ] = $this->doApiRequest( [
			'action' => 'query',
			'list' => 'logevents'
		] );

		// Verify all 3 log entries exist without filtering
		$logIds = array_column( $result1['query']['logevents'], 'logid' );
		$this->assertCount(
			3,
			$logIds,
			'Expected 3 log entries but got ' . count( $logIds )
		);

		// Query with ID-only filtering
		[ $result ] = $this->doApiRequest( [
			'action' => 'query',
			'list' => 'logevents',
			'leids' => implode( '|', $logIds )
		] );

		// Verify all 3 log entries exist when specified
		$logIds = array_column( $result['query']['logevents'], 'logid' );
		$this->assertCount(
			3,
			$logIds,
			'Expected 3 log entries but got ' . count( $logIds )
		);

		// Query with ID- and tag-based filtering
		[ $result2 ] = $this->doApiRequest( [
			'action' => 'query',
			'list' => 'logevents',
			'leids' => implode( '|', $logIds ),
			'letag' => 'test'
		] );
		$result2_logevents = $result2['query']['logevents'];

		// Verify that only the tagged log entry is returned
		$this->assertCount(
			1,
			$result2_logevents,
			'Expected only the tagged log entry to be returned'
		);

		// Verify that the returned log entry is the second block
		$this->assertEquals(
			$logIds[1],
			$result2_logevents[0]['logid'],
			'Expected log ID of the tagged block to be returned'
		);
	}

	/** @dataProvider provideTagFilter */
	public function testTagFilter(
		array $authorityRights,
		string $tagFilter,
		bool $shouldTagFilterFindLogEvent
	): void {
		$title = $this->getNonexistingTestPage()->getTitle();
		$this->assertStatusGood( $this->editPage( $title, 'Some Content' ) );

		$logId = $this->newSelectQueryBuilder()
			->select( 'log_id' )
			->from( 'logging' )
			->where( [ 'log_title' => $title->getDBkey() ] )
			->caller( __METHOD__ )
			->fetchField();

		$this->getServiceContainer()->getChangeTagsStore()->addTags( [ 'mw-private-test' ], null, null, $logId );
		$this->setRestrictedTags( [ 'mw-private-test' => 'patrol' ] );

		$params = [
			'action' => 'query',
			'list' => 'logevents',
			'leprop' => 'ids|tags',
			'letag' => $tagFilter,
		];

		[ $result ] = $this->doApiRequest(
			$params,
			null,
			false,
			$this->mockRegisteredAuthorityWithPermissions( $authorityRights )
		);
		if ( $shouldTagFilterFindLogEvent ) {
			$this->assertCount( 1, $result['query']['logevents'] );
			$this->assertContains(
				'mw-private-test',
				$result['query']['logevents'][0]['tags']
			);
		} else {
			$this->assertCount( 0, $result['query']['logevents'] );
		}
	}

	public static function provideTagFilter(): array {
		return [
			'Filtering for non-existent tag' => [
				'authorityRights' => [ 'patrol' ],
				'tagFilter' => 'mw-test-non-existing-tag',
				'shouldTagFilterFindLogEvent' => false,
			],
			'Filtering for private tag the user cannot see' => [
				'authorityRights' => [],
				'tagFilter' => 'mw-private-test',
				'shouldTagFilterFindLogEvent' => false,
			],
			'Filtering for private tag the user can see' => [
				'authorityRights' => [ 'patrol' ],
				'tagFilter' => 'mw-private-test',
				'shouldTagFilterFindLogEvent' => true,
			],
		];
	}

	private function newLogEventsModule(): ApiQueryLogEvents {
		$main = new ApiMain( new FauxRequest( [] ) );
		/** @var ApiQuery $query */
		$query = $main->getModuleManager()->getModule( 'query' );
		return $query->getModuleManager()->getModule( 'logevents' );
	}

	private function newRestModeLogEventsModule(): ApiQueryLogEvents {
		$module = $this->newLogEventsModule();
		$module->initRestMode( new ApiRestHelperContext( [], [] ) );
		return $module;
	}

	/**
	 * Runs list=logevents with the module in REST mode, as the REST framework does.
	 *
	 * @param array $params Parameters of the module, with the "le" prefix
	 * @return array[] The items of the result
	 */
	private function executeInRestMode( array $params ): array {
		$main = new ApiMain( new FauxRequest( [ 'action' => 'query', 'list' => 'logevents' ] + $params ) );
		/** @var ApiQuery $query */
		$query = $main->getModuleManager()->getModule( 'query' );
		// The module manager caches instances, so the query executes this one.
		$query->getModuleManager()->getModule( 'logevents' )
			->initRestMode( new ApiRestHelperContext( [], [] ) );

		$main->execute();

		return $main->getResult()->getResultData( [ 'query', 'logevents' ], [ 'Strip' => 'all' ] );
	}

	/**
	 * Makes a deletion, which is logged, and returns the ID of its log entry.
	 */
	private function makeLogEntryAndGetId( string $title ): int {
		$page = $this->getExistingTestPage( $title );
		$this->deletePage( $page, 'deleted for the test' );

		return (int)$this->newSelectQueryBuilder()
			->select( 'MAX(log_id)' )
			->from( 'logging' )
			->fetchField();
	}

	public function testInitRestMode_returnsListHelperWithLogEventItemSchema() {
		$helper = $this->newLogEventsModule()->initRestMode( new ApiRestHelperContext( [], [] ) );

		$this->assertInstanceOf( ApiListRestHelper::class, $helper );
		// The essential assertion: the item schema describes log entries.
		$this->assertArrayHasKey( 'logid', $helper->getResponseItemSchema()['properties'] );
	}

	public function testGetAllowedParams_actionMode() {
		$params = $this->newLogEventsModule()->getFinalParams();

		$this->assertArrayNotHasKey( 'id', $params );
	}

	public function testGetAllowedParams_restMode() {
		$params = $this->newRestModeLogEventsModule()->getFinalParams();

		// REST addresses a single log entry by id. The module keeps "ids", which execute()
		// sets from "id"; the routes suppress it.
		$this->assertArrayHasKey( 'id', $params );
		$this->assertArrayNotHasKey( ParamValidator::PARAM_ISMULTI, $params['id'] );
		$this->assertArrayHasKey( 'ids', $params );
	}

	public function testExecute_restModeIdFindsTheEntry() {
		$id = $this->makeLogEntryAndGetId( 'ApiQueryLogEventsRestTestPage1' );
		$this->makeLogEntryAndGetId( 'ApiQueryLogEventsRestTestPage2' );

		$items = $this->executeInRestMode( [ 'leid' => $id ] );

		$this->assertCount( 1, $items );
		$this->assertSame( $id, $items[0]['logid'] );
		$this->assertSame( 'ApiQueryLogEventsRestTestPage1', $items[0]['title'] );
		$this->assertSame( 'delete', $items[0]['type'] );
	}

	public function testExecute_restModeIdOfUnknownEntryHasNoItems() {
		$items = $this->executeInRestMode( [ 'leid' => 2147483000 ] );

		$this->assertSame( [], $items );
	}

	public function testExtractRequestParams_restModeIdBelowOneIsRejected() {
		$main = new ApiMain( new FauxRequest(
			[ 'action' => 'query', 'list' => 'logevents', 'leid' => 0 ]
		) );
		/** @var ApiQuery $query */
		$query = $main->getModuleManager()->getModule( 'query' );
		$module = $query->getModuleManager()->getModule( 'logevents' );
		$module->initRestMode( new ApiRestHelperContext( [], [] ) );

		// Raising it to the minimum would name the entry with id 1 instead.
		$this->expectException( ApiUsageException::class );
		$module->extractRequestParams();
	}
}
