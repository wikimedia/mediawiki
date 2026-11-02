<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\EditPage\Constraint;

use MediaWiki\Content\Content;
use MediaWiki\Page\PageReference;
use MediaWiki\PageEdit\PageEditAttemptState;
use MediaWiki\PageEdit\PageEditStatus;
use MediaWiki\ShadowPage\ShadowPageLoader;

/**
 * Don't save a new page if it's blank or if it's a page with shadow content
 * equal to the default, although we allow empty pages in this case to
 * disable messages, see T52124.
 *
 * @since 1.36
 * @internal
 * @author DannyS712
 */
class DefaultTextConstraint extends EditConstraint {

	public function __construct(
		private readonly ShadowPageLoader $shadowPageLoader,
		private readonly PageReference $title,
		private readonly Content $userProvidedContent,
		private readonly PageEditAttemptState $editAttemptState,
	) {
	}

	public function checkConstraint(): PageEditStatus {
		$defaultContent = $this->shadowPageLoader->get( $this->title )?->getPreloadContent();
		if ( !$this->editAttemptState->shouldAllowBlankArticle() &&
			// TODO: check whether JSON reserialization causes a mismatch
			( $this->userProvidedContent->equals( $defaultContent ) ||
				( $this->userProvidedContent->isEmpty() && $defaultContent === null ) )
		) {
			$this->editAttemptState->setAllowBlankArticle( true );
			$warning = ( $defaultContent === null || $defaultContent->isEmpty() )
				? 'edit-constraint-defaulttext-blank-warning'
				: 'edit-constraint-defaulttext-default-warning';
			return PageEditStatus::newGood( self::AS_BLANK_ARTICLE )
				->setOK( false )
				->setCanResubmit( true )
				->warning( $warning );
		}
		return PageEditStatus::newGood();
	}

}
