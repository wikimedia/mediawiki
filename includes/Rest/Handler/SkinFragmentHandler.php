<?php

namespace MediaWiki\Rest\Handler;

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Html\Html;
use MediaWiki\Output\OutputStrategy;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Rest\Handler;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\Validator\Validator;
use MediaWiki\Session\SessionManagerInterface;
use MediaWiki\Skin\Fragments\SkinSupportingFragments;
use MediaWiki\Skin\Skin;
use MediaWiki\Skin\SkinException;
use MediaWiki\Skin\SkinFactory;
use MediaWiki\Title\Title;
use Wikimedia\Message\MessageValue;
use Wikimedia\ParamValidator\ParamValidator;

/**
 * Serves HTML fragments.
 * e.g. view-source:http://localhost:8111//w/rest.php/fragments/v0-internal/user_bar?user_id=123
 * includes/Rest/Handler/UserBarFragment
 *
 * @unstable Experimental feature, part of the fragments/v0-internal module.
 */
class SkinFragmentHandler extends FragmentHandler {
	public function __construct(
		private readonly SkinFactory $skinFactory,
		private readonly OutputStrategy $outputStrategy,
		private readonly SessionManagerInterface $sessionManager
	) {
	}

	/**
	 * @inheritDoc
	 */
	public function getParamSettings() {
		return [
			'skin' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
				Handler::PARAM_SOURCE => 'path',
				Handler::PARAM_DESCRIPTION => new MessageValue( 'rest-param-desc-skin-name' ),
				Handler::PARAM_EXAMPLE => 'minerva',
			],
			'fragment' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
				Handler::PARAM_SOURCE => 'path',
				Handler::PARAM_DESCRIPTION => new MessageValue( 'rest-param-desc-skin-fragment-name' ),
				Handler::PARAM_EXAMPLE => 'Header',
			],
		];
	}

	/**
	 * Build Skin object with sanitized IContext
	 * @return Skin
	 */
	private function getSkin( string $skinName ) {
		try {
			$skin = $this->skinFactory->makeSkin( $skinName );
		} catch ( SkinException ) {
			throw new HttpException( 'Unknown skin.', 404 );
		}
		$skin->setOutputStrategy( $this->outputStrategy );

		$context = new DerivativeContext( $skin->getContext() );
		$request = $context->getRequest();
		$queryParams = $request->getQueryValues();

		// Remove subject identifier so that it is not included in login and other links
		unset( $queryParams['user_id'] );
		$context->setRequest( new DerivativeRequest( $request, $queryParams ) );

		// Fragments cannot vary by title, so if title is used it will always link to main page.
		$title = Title::newMainPage();
		$context->setTitle( $title );
		$context->getOutput()->setTitle( $title );

		$context->setSkin( $skin );
		$skin->setContext( $context );

		return $skin;
	}

	public function validate( Validator $restValidator ) {
		parent::validate( $restValidator );

		// @TODO for local/dev testing do the early exit here
		$queryParams = $this->getRequest()->getQueryParams();
		if ( !array_key_exists( 'user_id', $queryParams ) ) {
			throw new HttpException( 'Missing user id', 400 );
		}
		$currentUser = $this->getSession()->getUser();
		if ( $this->sessionManager->getSubjectIdentifier( $currentUser ) !== $queryParams['user_id'] ) {
			throw new HttpException( 'User id mismatch', 401 );
		}
	}

	/**
	 * @inheritDoc
	 */
	protected function getFragmentHtml(): string {
		$pathParams = $this->getRequest()->getPathParams();
		$skinName = $pathParams['skin'] ?? '';
		$fragmentName = $pathParams['fragment'] ?? '';
		$skin = $this->getSkin( $skinName );

		if ( !$skin instanceof SkinSupportingFragments ) {
			throw new HttpException( 'Skin does not support fragments.', 404 );
		}
		if ( !$this->outputStrategy->areFragmentsEnabled( $skin->getContext() ) ) {
			throw new HttpException( 'Fragments support not available or enabled.', 404 );
		}

		$fragments = $skin->getOptions()['fragments'] ?? [];
		if ( in_array( $fragmentName, $fragments ) ) {
			// Allow skins to define all fragments
			// TODO do we allow them to override internal ones too?
			return $skin->getFragment( $fragmentName, $skin->getTemplateData() );
		}

		switch ( $fragmentName ) {
			case 'HtmlHeader':
				$output = $skin->getContext()->getOutput();
				return Html::htmlHeader( $output->makeHtmlAttributes( $skin ) );
			default:
				throw new HttpException(
					"The skin $skinName does not support ESI for a fragment by this name.", 404 );
		}
	}
}
