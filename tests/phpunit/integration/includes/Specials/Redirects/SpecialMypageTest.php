<?php

namespace MediaWiki\Tests\Integration\Specials\Redirects;

use MediaWiki\Context\RequestContext;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;

/**
 * @covers \MediaWiki\Specials\Redirects\SpecialMypage
 * @group Database
 */
class SpecialMypageTest extends RedirectSpecialPageThatRequiresLoginTestBase {
	use MockAuthorityTrait;
	use TempUserTestTrait;

	public function testRawActionNotRedirected(): void {
		$this->disableAutoCreateTempUser();
		[ $html, $response ] = $this->executeSpecialPage(
			'Testing',
			new FauxRequest( [ 'action' => 'raw', 'ctype' => 'text/css' ] ),
			null,
			$this->mockRegisteredNullAuthority()
		);
		$this->assertNull( $response->getHeader( 'LOCATION' ), 'action=raw must not redirect' );
		$this->assertStringContainsString(
			'(special-disallowed-raw-action)',
			$html,
			'The refusal message is shown'
		);
	}

	/** @dataProvider provideRedirectsToSpecialPage */
	public function testRedirectsToSpecialPage( string $sourceSubpage ): void {
		$context = RequestContext::getMain();
		$context->setUser( $this->getTestUser()->getUser() );

		[ $html ] = $this->executeSpecialPage( $sourceSubpage, null, null, null, false, $context );

		$expectedPageTarget = Title::makeTitle(
			NS_USER,
			$sourceSubpage === '' ?
				$context->getUser()->getName() :
				$context->getUser()->getName() . '/' . $sourceSubpage
		);
		$this->assertSame(
			$expectedPageTarget->getFullUrlForRedirect(),
			$context->getOutput()->getRedirect(),
			'Did not redirect to the expected action'
		);
		$this->assertSame( '', $html );
	}

	public static function provideRedirectsToSpecialPage(): array {
		return [
			'Source special page has no subpage' => [ 'sourceSubpage' => '' ],
			'Source special page has subpage' => [ 'sourceSubpage' => '' ],
		];
	}

	/** @inheritDoc */
	protected function newSpecialPage() {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'Mypage' );
	}
}
