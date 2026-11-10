<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Skin;

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\Html\Html;
use MediaWiki\Html\TemplateParser;
use MediaWiki\Language\Language;
use MediaWiki\Output\ESIFragmentDecorator;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

/**
 * Generic template for use with Mustache templates.
 * @since 1.35
 */
class SkinMustache extends SkinTemplate {
	/**
	 * @var TemplateParser|null
	 */
	private $templateParser = null;

	/**
	 * Get the template parser, it will be lazily created if not already set.
	 * The template directory is defined in the skin options passed to
	 * the class constructor.
	 *
	 * @return TemplateParser
	 */
	protected function getTemplateParser() {
		if ( $this->templateParser === null ) {
			$this->templateParser = new TemplateParser( $this->options['templateDirectory'] );
			// For table of contents rendering.
			$this->templateParser->enableRecursivePartials( true );
		}
		return $this->templateParser;
	}

	/**
	 * Render a fragment from a named Mustache template.
	 *
	 * @since 1.48
	 * @unstable
	 */
	public function getFragment( string $fragmentName, array $templateData ): string {
		$this->setupTemplateContext();
		$tp = $this->getTemplateParser();
		return $tp->processTemplate( $fragmentName, $templateData );
	}

	/**
	 * @inheritDoc
	 * Render the associated template. The master template is assumed
	 * to be 'skin' unless `template` has been passed in the skin options
	 * to the constructor.
	 */
	public function generateHTML() {
		$originalContext = $this->getContext();
		$renderContext = $originalContext;
		$fragmentsModeEnabled = $this->getOutputStrategy()->areFragmentsEnabled( $originalContext );

		if ( $fragmentsModeEnabled ) {
			// Render pages that contain ESI tags in a derivative context with an anonymous user,
			// since output with ESI tags is cached and cannot vary by user.
			// Using a derivative context (rather than mutating the real RequestContext and
			// restoring it afterwards) avoids invalidating the real context's cached action
			// name, which would otherwise trigger RequestContext::clearActionName()'s warning.
			$renderContext = new DerivativeContext( $originalContext );
			$renderContext->setUser( new User() );
			$this->setContext( $renderContext );
		}

		$this->setupTemplateContext();
		$out = $this->getOutput();
		$tp = $this->getTemplateParser();
		$template = $this->options['template'] ?? 'skin';
		$data = $this->getTemplateData();
		// Append the ESI fragments to the template data so they can be rendered in the template.
		$data += $this->getFragmentsTemplateData(
			$renderContext,
			$this->getOutputStrategy()->getDecorator(),
			$data
		);
		if ( $fragmentsModeEnabled ) {
			// restore the original context after generating the template data
			$this->setContext( $originalContext );
		}
		return $tp->processTemplate( $template, $data );
	}

	/**
	 * @inheritDoc
	 */
	protected function doEditSectionLinksHTML( array $links, Language $lang ) {
		$template = $this->getOptions()['templateSectionLinks'] ?? null;
		if ( !$template ) {
			return parent::doEditSectionLinksHTML( $links, $lang );
		}
		return $this->getTemplateParser()->processTemplate( $template, [
			'class' => 'mw-editsection',
			'array-links' => $links
		] );
	}

	/**
	 * Get the template data for the ESI fragments. This will generate the HTML for each fragment
	 * and return an array of fragment data that can be used in the template.
	 *
	 * @param IContextSource $context
	 * @param ESIFragmentDecorator $decorator Decorate fragment with ESI/SSI directives
	 * @param array $data The data to be used in generating the fragment
	 * @return array The generated fragment data.
	 */
	private function getFragmentsTemplateData(
		IContextSource $context,
		ESIFragmentDecorator $decorator,
		$data
	): array {
		$fragmentData = [];
		$fragments = $this->getOptions()['fragments'];

		foreach ( $fragments as $fragmentName ) {
			$fragmentData['html-fragments-' . $fragmentName] = $decorator->decorate(
				$context,
				fn () => $this->getFragment( $fragmentName, $data ),
				$fragmentName
			);
		}
		return $fragmentData;
	}

	/**
	 * @inheritDoc
	 * @return array Data specific for a mustache template. See parent function for common data.
	 */
	public function getTemplateData() {
		$out = $this->getOutput();
		$printSource = Html::rawElement(
			'div',
			[
				'class' => 'printfooter',
				'data-nosnippet' => ''
			] + $this->getUserLanguageAttributes(),
			$this->printSource()
		);
		$bodyContent = $out->getHTML() . "\n" . $printSource;

		$newTalksHtml = $this->getNewtalks() ?: null;

		$data = parent::getTemplateData() + [
			// Array objects
			'array-indicators' => $this->getIndicatorsData( $out->getIndicators() ),
			// HTML strings
			'html-site-notice' => $this->getSiteNotice() ?: null,
			'html-user-message' => $newTalksHtml ?
				Html::rawElement( 'div', [ 'class' => 'usermessage' ], $newTalksHtml ) : null,
			'html-subtitle' => $this->prepareSubtitle(),
			'html-body-content' => $this->wrapHTML( $out->getTitle(), $bodyContent ),
			'html-categories' => $this->getCategories(),
			'html-after-content' => $this->afterContentHook(),
			'html-undelete-link' => $this->prepareUndeleteLink(),
			'html-user-language-attributes' => $this->prepareUserLanguageAttributes(),

			// links
			'link-mainpage' => Title::newMainPage()->getLocalURL(),
		];

		foreach ( $this->options['messages'] ?? [] as $message ) {
			$data["msg-{$message}"] = $this->msg( $message )->text();
		}
		return $data;
	}
}

/** @deprecated class alias since 1.44 */
class_alias( SkinMustache::class, 'SkinMustache' );
