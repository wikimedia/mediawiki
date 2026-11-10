<?php

namespace MediaWiki\Tests\Rest\Handler;

use MediaWiki\Output\OutputStrategy;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Rest\Handler\SkinFragmentHandler;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\RequestData;
use MediaWiki\Rest\ResponseInterface;
use MediaWiki\Skin\Components\SkinComponentUtils;
use MediaWiki\Skin\Fragments\SkinSupportingFragments;
use MediaWiki\Skin\Skin;
use MediaWiki\Skin\SkinMustache;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Rest\Handler\SkinFragmentHandler
 * @group Database
 */
class SkinFragmentHandlerTest extends MediaWikiIntegrationTestCase {

	use HandlerTestTrait;
	use TempUserTestTrait;

	private const SKIN = 'test';
	private const FRAGMENT = 'foobar';

	private static string $tempUserName;

	/**
	 * Create one temp account for the whole class. This runs before setUp().
	 */
	public function addDBDataOnce() {
		// Avoid failures if CentralAuth is loaded and configured to use SUL3
		$this->clearHook( 'AuthManagerFilterProviders' );
		$this->enableAutoCreateTempUser();

		$status = $this->getServiceContainer()->getTempUserCreator()
			->create( null, new FauxRequest() );
		$this->assertStatusOK( $status );
		self::$tempUserName = $status->getUser()->getName();
	}

	protected function setUp(): void {
		parent::setUp();

		// Avoid failures if CentralAuth is loaded and configured to use SUL3
		$this->clearHook( 'AuthManagerFilterProviders' );
		$this->enableAutoCreateTempUser();
	}

	/**
	 * A skin with one fragment. The fragment is tests/phpunit/data/templates/foobar.mustache.
	 */
	private function newSkin(): SkinMustache {
		$options = [
			'name' => self::SKIN,
			'templateDirectory' => dirname( __DIR__, 4 ) . '/data/templates',
			'fragments' => [ self::FRAGMENT ],
		];
		return new class( $options ) extends SkinMustache implements SkinSupportingFragments {
			public function getTemplateData() {
				return [];
			}
		};
	}

	/**
	 * @param string|null $mode Value of $wgOutputUseFragments. Null turns fragments off.
	 * @param Skin|null $skin The skin registered under the test skin name. newSkin() by default.
	 */
	private function newHandler(
		?string $mode = OutputStrategy::MODE_ESI,
		?Skin $skin = null
	): SkinFragmentHandler {
		$skinFactory = $this->getServiceContainer()->getSkinFactory();
		$skinFactory->register( self::SKIN, 'Test', fn () => $skin ?? $this->newSkin() );

		return new SkinFragmentHandler(
			$skinFactory,
			new OutputStrategy( $mode ),
			$this->getServiceContainer()->getSessionManager()
		);
	}

	/**
	 * Request the test fragment as the given user (or anonymous by default).
	 */
	private function executeFragmentRequest(
		SkinFragmentHandler $handler,
		array $queryParams,
		?User $user = null,
		string $fragment = self::FRAGMENT,
		string $skinName = self::SKIN
	): ResponseInterface {
		$request = new RequestData( [
			'pathParams' => [ 'skin' => $skinName, 'fragment' => $fragment ],
			'queryParams' => $queryParams,
		] );
		$session = $this->getSession( true );
		$session->method( 'getId' )->willReturn( $session->getSessionId()->getId() );
		$session->method( 'getUser' )->willReturn( $user ?? new User() );
		$this->setRequest( new FauxRequest( $queryParams, false, $session ) );

		return $this->executeHandler( $handler, $request, [], [], [], [], null, $session );
	}

	/**
	 * Request a fragment as the temp account, which sends its own user_id.
	 */
	private function executeAsTempUser(
		SkinFragmentHandler $handler,
		string $fragment = self::FRAGMENT,
		string $skinName = self::SKIN,
		array $queryParams = []
	): ResponseInterface {
		$user = $this->getServiceContainer()->getUserFactory()->newFromName( self::$tempUserName );
		$userId = $this->getServiceContainer()->getSessionManager()->getSubjectIdentifier( $user );

		return $this->executeFragmentRequest(
			$handler, [ 'user_id' => $userId ] + $queryParams, $user, $fragment, $skinName
		);
	}

	public function testMissingUserId() {
		$this->expectExceptionObject( new HttpException( 'Missing user id', 400 ) );

		$this->executeFragmentRequest( $this->newHandler(), [] );
	}

	public function testUserIdMismatch() {
		$this->expectExceptionObject( new HttpException( 'User id mismatch', 401 ) );

		$this->executeFragmentRequest( $this->newHandler(), [ 'user_id' => 'mw:otheruser' ] );
	}

	public function testUnknownSkin() {
		$this->expectExceptionObject( new HttpException( 'Unknown skin.', 404 ) );

		$this->executeAsTempUser( $this->newHandler(), skinName: 'nosuchskin' );
	}

	public function testFragmentsDisabled() {
		$this->expectExceptionObject(
			new HttpException( 'Fragments support not available or enabled.', 404 )
		);

		$this->executeAsTempUser( $this->newHandler( null ) );
	}

	public function testFragmentNotDefinedBySkin() {
		$this->expectExceptionObject( new HttpException(
			'The skin test does not support ESI for a fragment by this name.', 404
		) );

		$this->executeAsTempUser( $this->newHandler(), 'unlisted' );
	}

	public function testSkinWithoutFragmentSupport() {
		$skin = new class extends Skin {
			public function outputPage() {
			}
		};
		$this->expectExceptionObject( new HttpException( 'Skin does not support fragments.', 404 ) );

		$this->executeAsTempUser( $this->newHandler( skin: $skin ) );
	}

	public function testTempUserGetsFragment() {
		$skin = $this->newSkin();
		$response = $this->executeAsTempUser( $this->newHandler( skin: $skin ) );

		$this->assertSame( 200, $response->getStatusCode() );
		$this->assertSame( 'text/html; charset=utf-8', $response->getHeaderLine( 'content-type' ) );
		$this->assertStringContainsString( 'hello world!', (string)$response->getBody() );
		$this->assertSame( self::$tempUserName, $skin->getUser()->getName() );
	}

	public function testAccountLinkParamsExcludeUserId() {
		$skin = $this->newSkin();
		$this->executeAsTempUser( $this->newHandler( skin: $skin ), queryParams: [ 'uselang' => 'en' ] );

		$returnToParams = SkinComponentUtils::getReturnToParam(
			$skin->getTitle(), $skin->getRequest(), $skin->getAuthority()
		);
		$this->assertSame( [
			'returnto' => Title::newMainPage()->getPrefixedText(),
			'returntoquery' => 'uselang=en',
		], $returnToParams );
	}
}
