<?php
/**
 * Contain classes to list log entries
 *
 * Copyright © 2004 Brooke Vibber <bvibber@wikimedia.org>
 * https://www.mediawiki.org/
 *
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Logging;

use InvalidArgumentException;
use MediaWiki\Block\DatabaseBlockStore;
use MediaWiki\ChangeTags\ChangeTags;
use MediaWiki\ChangeTags\ChangeTagsFormatter;
use MediaWiki\Context\ContextSource;
use MediaWiki\Context\IContextSource;
use MediaWiki\Context\RequestContext;
use MediaWiki\HookContainer\HookRunner;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\Field\HTMLMultiSelectField;
use MediaWiki\HTMLForm\Field\HTMLSelectField;
use MediaWiki\HTMLForm\Field\HTMLTitleTextField;
use MediaWiki\HTMLForm\Field\HTMLUserTextField;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Language\MessageLocalizer;
use MediaWiki\Linker\Linker;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Logging\Pager\LogPager;
use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\Output\OutputPage;
use MediaWiki\Page\PageReference;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\Permissions\Authority;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\Title;
use MediaWiki\User\TempUser\TempUserConfig;
use MediaWiki\User\UserIdentity;
use stdClass;
use UnexpectedValueException;
use Wikimedia\IPUtils;
use Wikimedia\ObjectCache\MapCacheLRU;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;

class LogEventsList extends ContextSource {
	public const NO_ACTION_LINK = 1;
	public const NO_EXTRA_USER_LINKS = 2;
	public const USE_CHECKBOXES = 4;

	/** @var int */
	public $flags;

	/**
	 * @var bool
	 */
	protected $showTagEditUI;

	/**
	 * @var LinkRenderer|null
	 */
	private $linkRenderer;

	/** @var HookRunner */
	private $hookRunner;

	private LogFormatterFactory $logFormatterFactory;

	/** @var MapCacheLRU */
	private $tagsCache;

	private TempUserConfig $tempUserConfig;
	private ChangeTagsFormatter $changeTagsFormatter;

	/**
	 * @param IContextSource $context
	 * @param LinkRenderer|null $linkRenderer
	 * @param int $flags Can be a combination of self::NO_ACTION_LINK,
	 *   self::NO_EXTRA_USER_LINKS or self::USE_CHECKBOXES.
	 */
	public function __construct( $context, $linkRenderer = null, $flags = 0 ) {
		$this->setContext( $context );
		$this->flags = $flags;
		$this->showTagEditUI = ChangeTags::showTagEditingUI( $this->getAuthority() );
		if ( $linkRenderer instanceof LinkRenderer ) {
			$this->linkRenderer = $linkRenderer;
		}
		$services = MediaWikiServices::getInstance();
		$this->hookRunner = new HookRunner( $services->getHookContainer() );
		$this->logFormatterFactory = $services->getLogFormatterFactory();
		$this->tagsCache = new MapCacheLRU( 50 );
		$this->tempUserConfig = $services->getTempUserConfig();
		$this->changeTagsFormatter = $services->getChangeTagsFormatter();
	}

	/**
	 * @since 1.30
	 * @return LinkRenderer
	 */
	protected function getLinkRenderer() {
		if ( $this->linkRenderer !== null ) {
			return $this->linkRenderer;
		} else {
			return MediaWikiServices::getInstance()->getLinkRenderer();
		}
	}

	/**
	 * Show options for the log list
	 *
	 * @param string $type Log type
	 * @param int|string $year Use 0 to start with no year preselected.
	 * @param int|string $month A month in the 1..12 range. Use 0 to start with no month
	 *  preselected.
	 * @param int|string $day A day in the 1..31 range. Use 0 to start with no month
	 *  preselected.
	 * @param string $username Name of the filter-by performer, as typed in the form
	 * @return bool Whether the options are valid
	 */
	public function showOptions( $type = '', $year = 0, $month = 0, $day = 0, $username = '' ) {
		$formDescriptor = [];
		$typesByName = $this->getTypeMenuOptions();

		// Basic selectors
		$formDescriptor['type'] = [
			'class' => HTMLSelectField::class,
			'name' => 'type',
			'options' => array_flip( $typesByName ),
			'default' => '',
		];
		$formDescriptor['user'] = [
			'class' => HTMLUserTextField::class,
			'label-message' => 'specialloguserlabel',
			'name' => 'user',
			'ipallowed' => true,
			'iprange' => true,
			'external' => true,
		];
		$formDescriptor['page'] = [
			'class' => HTMLTitleTextField::class,
			'label-message' => 'speciallogtitlelabel',
			'name' => 'page',
			'required' => false,
		];

		// Title pattern, if allowed
		if ( !$this->getConfig()->get( MainConfigNames::MiserMode ) ) {
			$formDescriptor['pattern'] = [
				'type' => 'check',
				'label-message' => 'log-title-wildcard',
				'name' => 'pattern',
			];
		}

		// Add extra inputs if any
		foreach ( $this->getExtraInputsDesc( $typesByName, $username ) as $key => $field ) {
			$formDescriptor[$key] = $field;
		}

		// Date menu
		$formDescriptor['date'] = [
			'type' => 'date',
			'label-message' => 'date',
			'default' => $year && $month && $day ? sprintf( "%04d-%02d-%02d", $year, $month, $day ) : '',
		];

		// Tag filter
		$formDescriptor['tagfilter'] = [
			'type' => 'tagfilter',
			'name' => 'tagfilter',
			'label-message' => 'tag-filter',
		];
		$formDescriptor['tagInvert'] = [
			'type' => 'check',
			'name' => 'tagInvert',
			'label-message' => 'invert',
			'hide-if' => [ '===', 'tagfilter', '' ],
		];

		// Filter checkboxes to hide single log types
		$formDescriptor['filters'] = $this->getFiltersDesc();

		// Action filters
		$allowedActions = $this->getConfig()->get( MainConfigNames::ActionFilteredLogs );
		foreach ( $typesByName as $type => $_ ) {
			if ( isset( $allowedActions[$type] ) ) {
				$formDescriptor["subtype-$type"] = $this->getActionSelectorDesc( $type, $allowedActions[$type] );
			}
		}

		$htmlForm = HTMLForm::factory( 'ooui', $formDescriptor, $this->getContext() );
		$htmlForm
			->setTitle( SpecialPage::getTitleFor( 'Log' ) ) // Remove subpage
			->setSubmitTextMsg( 'logeventslist-submit' )
			->setMethod( 'GET' )
			->setWrapperLegendMsg( 'log' )
			->setFormIdentifier( 'logeventslist', true ) // T321154
			// Set callback for data validation and log type description.
			->setSubmitCallback( static function ( $formData, $form ) {
				$form->addPreHtml(
					( new LogPage( $formData['type'] ) )->getDescription()
						->setContext( $form->getContext() )->parseAsBlock()
				);
				return true;
			} );

		$result = $htmlForm->prepareForm()->trySubmit();
		$htmlForm->displayForm( $result );
		return $result === true || ( $result instanceof Status && $result->isGood() );
	}

	/**
	 * @return array Form descriptor
	 */
	private function getFiltersDesc() {
		$optionsMsg = [];
		$filters = $this->getConfig()->get( MainConfigNames::FilterLogTypes );
		foreach ( $filters as $type => $val ) {
			$optionsMsg["logeventslist-{$type}-log"] = $type;
		}
		return [
			'class' => HTMLMultiSelectField::class,
			'label-message' => 'logeventslist-more-filters',
			'flatlist' => true,
			'options-messages' => $optionsMsg,
			'default' => array_keys( array_intersect( $filters, [ false ] ) ),
			// Only shown when displaying all logs
			'hide-if-nojs' => [ '!==', 'type', '' ],
		];
	}

	/**
	 * @return array<string,string> Map of log types that the current user can see to their labels
	 */
	private function getTypeMenuOptions() {
		$typesByName = [];
		// Load the log names
		foreach ( LogPage::validTypes() as $type ) {
			$page = new LogPage( $type );
			$pageText = $page->getName()->text();
			if ( in_array( $pageText, $typesByName ) ) {
				LoggerFactory::getInstance( 'translation-problem' )->error(
					'The log type {log_type_one} has the same translation as {log_type_two} for {lang}. ' .
					'{log_type_one} will not be displayed in the drop down menu on Special:Log.',
					[
						'log_type_one' => $type,
						'log_type_two' => array_search( $pageText, $typesByName ),
						'lang' => $this->getLanguage()->getCode(),
					]
				);
				continue;
			}
			if ( $this->getAuthority()->isAllowed( $page->getRestriction() ) ) {
				$typesByName[$type] = $pageText;
			}
		}

		asort( $typesByName );

		// Always put "All public logs" on top
		$public = $typesByName[''];
		unset( $typesByName[''] );
		$typesByName = [ '' => $public ] + $typesByName;

		return $typesByName;
	}

	/**
	 * @param array<string,string> $typesByName Map of log types that the current user can see to their labels
	 * @param string $username The name of the filter-by performer, as typed in the form
	 * @return array Form descriptor
	 */
	private function getExtraInputsDesc( $typesByName, $username ) {
		$formDescriptor = [];

		if ( isset( $typesByName['suppress'] ) ) {
			$formDescriptor['extra-suppress'] = [
				'type' => 'text',
				'label-message' => 'revdelete-offender',
				'name' => 'offender',
				'hide-if-nojs' => [ '!==', 'type', 'suppress' ],
			];
		}

		if ( isset( $typesByName['newusers'] ) ) {
			// Add option to exclude/include temporary account creations in results,
			// excluding them by default.
			if ( $this->tempUserConfig->isKnown() ) {
				$formDescriptor['extra-newusers'] = [
						'type' => 'check',
						'label-message' => 'newusers-excludetempacct',
						'name' => 'excludetempacct',
						'default' => !$this->tempUserConfig->isTempName( $username ),
						'hide-if' => [ 'AND',
							[ '!==', 'type', 'newusers' ],
							[ '!==', 'type', '' ],
						],
					];
			}
		}

		// Allow extensions to add an extra input into the descriptor array.
		// This is a bit weird, because this hook used to be called only for the selected type.
		foreach ( $typesByName as $type => $_ ) {
			$extraInputs = [];
			$unused = ''; // Deprecated since 1.32, removed in 1.41
			$this->hookRunner->onLogEventsListGetExtraInputs( $type, $this, $unused, $extraInputs );
			if ( $extraInputs ) {
				// Single inputs (assoc. array of attributes) and multiple inputs (list of
				// the aforementioned assoc. arrays) are supported.
				if ( !array_is_list( $extraInputs ) ) {
					$extraInputs = [ $extraInputs ];
				}
				foreach ( $extraInputs as $i => $input ) {
					if ( isset( $input['hide-if-nojs'] ) ) {
						$input['hide-if-nojs'] = [ 'OR',
							$input['hide-if-nojs'],
							[ '!==', 'type', $type ]
						];
					} else {
						$input['hide-if-nojs'] = [ '!==', 'type', $type ];
					}
					$formDescriptor["extra-$type-$i"] = $input;
				}
			}
		}

		return $formDescriptor;
	}

	/**
	 * Drop down menu for selection of actions that can be used to filter the log
	 * @param string $type
	 * @param array $actions
	 * @return array Form descriptor
	 */
	private function getActionSelectorDesc( $type, $actions ) {
		$actionOptions = [ 'log-action-filter-all' => '' ];

		foreach ( $actions as $value => $_ ) {
			$msgKey = "log-action-filter-$type-$value";
			$actionOptions[ $msgKey ] = $value;
		}

		return [
			'class' => HTMLSelectField::class,
			'name' => 'subtype',
			'id' => 'mw-log-action-filter-' . $type,
			'options-messages' => $actionOptions,
			'label-message' => 'log-action-filter-' . $type,
			/*
			The form on Special:Log has a very long list of 'hide-if' fields (which allow picking the log
			subtype depending on the selected type), 10 of them just in core, 20+ with some extensions.

			Normally all 'hide-if' fields are shown to no-JS users, but having this many of them is not very
			usable. Hide them all; they will be shown only after selecting a type and submitting the form.

			This also lets us have multiple fields with `'name' => 'subtype',` without breaking form submission,
			since only one of them will be visible and enabled and submitted with the form.
			*/
			'hide-if-nojs' => [ '!==', 'type', $type ],
		];
	}

	/**
	 * @return string
	 */
	public function beginLogEventsList() {
		return "<ul class='mw-logevent-loglines'>\n";
	}

	/**
	 * @return string
	 */
	public function endLogEventsList() {
		return "</ul>\n";
	}

	/**
	 * @param stdClass $row A single row from the result set
	 * @return string Formatted HTML list item
	 */
	public function logLine( $row ) {
		$entry = DatabaseLogEntry::newFromRow( $row );
		$formatter = $this->logFormatterFactory->newFromEntry( $entry );
		$formatter->setContext( $this->getContext() );
		$formatter->setShowUserToolLinks( !( $this->flags & self::NO_EXTRA_USER_LINKS ) );

		$time = $this->getLanguage()->userTimeAndDate(
			$entry->getTimestamp(),
			$this->getUser()
		);
		// Link the time text to the specific log entry, see T207562
		$timeLink = $this->getLinkRenderer()->makeKnownLink(
			SpecialPage::getTitleValueFor( 'Log' ),
			$time,
			[],
			[ 'logid' => $entry->getId() ]
		);

		$action = $formatter->getActionText();

		if ( $this->flags & self::NO_ACTION_LINK ) {
			$revert = '';
		} else {
			$revert = $formatter->getActionLinks();
			if ( $revert != '' ) {
				$revert = '<span class="mw-logevent-actionlink">' . $revert . '</span>';
			}
		}

		$comment = $formatter->getComment();

		// Some user can hide log items and have review links
		$del = $this->getShowHideLinks( $row );

		// Any tags...
		[ $tagDisplay, $newClasses ] = $this->tagsCache->getWithSetCallback(
			$this->tagsCache->makeKey(
				$row->ts_tags ?? '',
				$this->getUser()->getName(),
				$this->getLanguage()->getCode()
			),
			fn () => $this->changeTagsFormatter->formatTagsAsSummaryList(
				$row->ts_tags,
				$this->getContext(),
				$this->getAuthority()
			)
		);
		$classes = [ 'mw-logline-' . $entry->getType(), ...$newClasses ];
		$attribs = [
			'data-mw-logid' => $entry->getId(),
			'data-mw-logaction' => $entry->getFullType(),
		];
		$ret = "$del $timeLink $action $comment $revert $tagDisplay";

		// Let extensions add data
		$ret .= Html::openElement( 'span', [ 'class' => 'mw-logevent-tool' ] );
		// FIXME: this hook assumes that callers will only append to $ret value.
		// In future this hook should be replaced with a new hook: LogTools that has a
		// hook interface consistent with DiffTools and HistoryTools.
		$this->hookRunner->onLogEventsListLineEnding( $this, $ret, $entry, $classes, $attribs );
		$attribs = array_filter( $attribs,
			Sanitizer::isReservedDataAttribute( ... ),
			ARRAY_FILTER_USE_KEY
		);
		$ret .= Html::closeElement( 'span' );
		$attribs['class'] = $classes;

		return Html::rawElement( 'li', $attribs, $ret ) . "\n";
	}

	/**
	 * @param stdClass $row
	 * @return string
	 */
	private function getShowHideLinks( $row ) {
		// We don't want to see the links and
		if ( $this->flags == self::NO_ACTION_LINK ) {
			return '';
		}

		// If change tag editing is available to this user, return the checkbox
		if ( $this->flags & self::USE_CHECKBOXES && $this->showTagEditUI ) {
			return Html::check( 'ids[' . $row->log_id . ']', false );
		}

		// no one can hide items from the suppress log.
		if ( $row->log_type == 'suppress' ) {
			return '';
		}

		$del = '';
		$authority = $this->getAuthority();
		// Don't show useless checkbox to people who cannot hide log entries
		if ( $authority->isAllowed( 'deletedhistory' ) ) {
			$canHide = $authority->isAllowed( 'deletelogentry' );
			$canViewSuppressedOnly = $authority->isAllowed( 'viewsuppressed' ) &&
				!$authority->isAllowed( 'suppressrevision' );
			$entryIsSuppressed = self::isDeleted( $row, LogPage::DELETED_RESTRICTED );
			$canViewThisSuppressedEntry = $canViewSuppressedOnly && $entryIsSuppressed;
			if ( $row->log_deleted || $canHide ) {
				// Show checkboxes instead of links.
				if ( $canHide && $this->flags & self::USE_CHECKBOXES && !$canViewThisSuppressedEntry ) {
					// If event was hidden from sysops
					if ( !self::userCan( $row, LogPage::DELETED_RESTRICTED, $authority ) ) {
						$del = Html::check( 'deleterevisions', false, [ 'disabled' => 'disabled' ] );
					} else {
						$del = Html::check( 'ids[' . $row->log_id . ']', false );
					}
				} else {
					// If event was hidden from sysops
					if ( !self::userCan( $row, LogPage::DELETED_RESTRICTED, $authority ) ) {
						$del = Linker::revDeleteLinkDisabled( $canHide );
					} else {
						$query = [
							'target' => SpecialPage::getTitleFor( 'Log', $row->log_type )->getPrefixedDBkey(),
							'type' => 'logging',
							'ids' => $row->log_id,
						];
						$del = Linker::revDeleteLink(
							$query,
							$entryIsSuppressed,
							$canHide && !$canViewThisSuppressedEntry
						);
					}
				}
			}
		}

		return $del;
	}

	/**
	 * @deprecated since 1.48
	 *
	 * @param stdClass $row
	 * @param string|array $type
	 * @param string|array $action
	 * @return bool
	 */
	public static function typeAction( $row, $type, $action ) {
		wfDeprecated( __METHOD__, '1.48' );
		$match = is_array( $type ) ?
			in_array( $row->log_type, $type ) : $row->log_type == $type;
		if ( $match ) {
			$match = is_array( $action ) ?
				in_array( $row->log_action, $action ) : $row->log_action == $action;
		}

		return $match;
	}

	/**
	 * Determine if the current user is allowed to view a particular
	 * field of this log row, if it's marked as deleted and/or restricted log type.
	 *
	 * @param stdClass $row
	 * @param int $field One of LogPage::DELETED_ACTION, ::DELETED_COMMENT, ::DELETED_USER, ::DELETED_RESTRICTED
	 * @param Authority $performer User to check
	 * @return bool
	 */
	public static function userCan( $row, $field, Authority $performer ) {
		return self::userCanBitfield( $row->log_deleted, $field, $performer ) &&
			self::userCanViewLogType( $row->log_type, $performer );
	}

	/**
	 * Determine if the current user is allowed to view a particular
	 * field of this log row, if it's marked as deleted.
	 *
	 * @param int $bitfield Current field
	 * @param int $field One of LogPage::DELETED_ACTION, ::DELETED_COMMENT, ::DELETED_USER, ::DELETED_RESTRICTED
	 * @param Authority $performer User to check
	 * @return bool
	 */
	public static function userCanBitfield( $bitfield, $field, Authority $performer ) {
		if ( $bitfield & $field ) {
			if ( $bitfield & LogPage::DELETED_RESTRICTED ) {
				return $performer->isAllowedAny( 'suppressrevision', 'viewsuppressed' );
			} else {
				return $performer->isAllowed( 'deletedhistory' );
			}
		}
		return true;
	}

	/**
	 * Determine if the current user is allowed to view a particular
	 * field of this log row, if it's marked as restricted log type.
	 *
	 * @param string $type
	 * @param Authority $performer User to check
	 * @return bool
	 */
	public static function userCanViewLogType( $type, Authority $performer ) {
		$logRestrictions = MediaWikiServices::getInstance()->getMainConfig()->get( MainConfigNames::LogRestrictions );
		if ( isset( $logRestrictions[$type] ) && !$performer->isAllowed( $logRestrictions[$type] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * @param stdClass $row
	 * @param int $field One of LogPage::DELETED_ACTION, ::DELETED_COMMENT, ::DELETED_USER, ::DELETED_RESTRICTED
	 * @return bool
	 */
	public static function isDeleted( $row, $field ) {
		return ( $row->log_deleted & $field ) == $field;
	}

	/**
	 * Show log extract. Either with text and a box (set $msgKey) or without (don't set $msgKey)
	 *
	 * @param OutputPage|string &$out If passed an OutputPage, the log extract is added to its HTML.
	 *   If passed a string (or anything else), the log extract is assigned to it by reference.
	 * @param string|array $types Log types to show
	 * @param string|PageReference|(string|PageReference)[] $pages The page title(s) to show log
	 *   entries for
	 * @param string $user The user who made the log entries
	 * @param array $param Associative Array with the following additional options:
	 * - lim Integer Limit of items to show, default is 50
	 * - conds Array Extra conditions for the query
	 *   (e.g. $dbr->expr( 'log_action', '!=', 'revision' ))
	 * - showIfEmpty boolean Set to false if you don't want any output in case the loglist is empty
	 *   if set to true (default), "No matching items in log" is displayed if loglist is empty
	 * - msgKey Array If you want a nice box with a message, set this to the key of the message.
	 *   First element is the message key, additional optional elements are parameters for the key
	 *   that are processed with wfMessage
	 * - offset Set to overwrite offset parameter in WebRequest
	 *   set to '' to unset offset
	 * - wrap String Wrap the message in html (usually something like "<div ...>$1</div>").
	 * - flags Integer display flags (NO_ACTION_LINK,NO_EXTRA_USER_LINKS)
	 * - useRequestParams boolean Set true to use Pager-related parameters in the WebRequest
	 * - useMaster boolean Use primary DB
	 * - extraUrlParams array|bool Additional url parameters for "full log" link (if it is shown)
	 * - footerHtmlItems: string[] Extra HTML to add as horizontal list items after the
	 *   end of the log
	 * @param ?IContextSource $context Context for message language and permission checks.
	 *   Do not use it when $out is an OutputPage, since OutputPage provides its own context.
	 * @return int Number of total log items (not limited by $lim)
	 */
	public static function showLogExtract(
		&$out, $types = [], $pages = '', $user = '', $param = [], ?IContextSource $context = null
	) {
		$defaultParameters = [
			'lim' => 25,
			'conds' => [],
			'showIfEmpty' => true,
			'msgKey' => [ '' ],
			'wrap' => "$1",
			'flags' => 0,
			'useRequestParams' => false,
			'useMaster' => false,
			'extraUrlParams' => false,
			'footerHtmlItems' => []
		];
		# The + operator appends elements of remaining keys from the right
		# handed array to the left handed, whereas duplicated keys are NOT overwritten.
		$param += $defaultParameters;
		# Convert $param array to individual variables
		$lim = $param['lim'];
		$conds = $param['conds'];
		$showIfEmpty = $param['showIfEmpty'];
		$msgKey = $param['msgKey'];
		$wrap = $param['wrap'];
		$flags = $param['flags'];
		$extraUrlParams = $param['extraUrlParams'];

		$useRequestParams = $param['useRequestParams'];
		if ( !is_array( $msgKey ) ) {
			$msgKey = [ $msgKey ];
		}

		// @phan-suppress-next-line PhanRedundantCondition
		if ( $out instanceof OutputPage ) {
			if ( $context ) {
				throw new InvalidArgumentException( 'When passing $context, do not pass OutputPage as $out' );
			}
			$context = $out->getContext();
		}
		if ( !$context ) {
			$context = RequestContext::getMain();
		}

		$services = MediaWikiServices::getInstance();
		// FIXME: Figure out how to inject this
		$linkRenderer = $services->getLinkRenderer();

		if ( !is_array( $pages ) ) {
			$pages = [ $pages ];
		}

		# Insert list of top 50 (or top $lim) items
		$loglist = new LogEventsList( $context, $linkRenderer, $flags );
		$pager = new LogPager(
			$loglist,
			$types,
			$user,
			$pages,
			false,
			$conds,
			false,
			false,
			false,
			'',
			'',
			0,
			$services->getLinkBatchFactory(),
			$services->getActorNormalization(),
			$services->getLogFormatterFactory()
		);
		if ( !$useRequestParams ) {
			# Reset vars that may have been taken from the request
			$pager->mLimit = 50;
			$pager->mDefaultLimit = 50;
			$pager->mOffset = "";
			$pager->mIsBackwards = false;
		}

		if ( $param['useMaster'] ) {
			$pager->mDb = $services->getConnectionProvider()->getPrimaryDatabase();
		}

		if ( isset( $param['offset'] ) ) { # Tell pager to ignore WebRequest offset
			$pager->setOffset( $param['offset'] );
		}

		if ( $lim > 0 ) {
			$pager->mLimit = $lim;
		}
		// Fetch the log rows and build the HTML if needed
		$logBody = $pager->getBody();
		$numRows = $pager->getNumRows();

		$s = '';
		$footerHtmlItems = [];

		if ( $logBody ) {
			if ( $msgKey[0] ) {
				$msg = $context->msg( ...$msgKey );
				if ( ( $pages[0] ?? null ) instanceof PageReference ) {
					$msg->page( $pages[0] );
				}
				$s .= $msg->parseAsBlock();
			}
			$s .= $loglist->beginLogEventsList() .
				$logBody .
				$loglist->endLogEventsList();
			// add styles for change tags
			$context->getOutput()->addModuleStyles( 'mediawiki.interface.helpers.styles' );
		} elseif ( $showIfEmpty ) {
			$s = Html::rawElement( 'div', [ 'class' => 'mw-warning-logempty' ],
				$context->msg( 'logempty' )->parse() );
		}

		$pageNames = [];
		foreach ( $pages as $page ) {
			if ( $page instanceof PageReference ) {
				$titleFormatter = MediaWikiServices::getInstance()->getTitleFormatter();
				$pageNames[] = $titleFormatter->getPrefixedDBkey( $page );
			} elseif ( $page != '' ) {
				$pageNames[] = $page;
			}
		}

		if ( $numRows > $pager->mLimit ) { # Show "Full log" link
			$urlParam = [];
			if ( $pageNames ) {
				$urlParam['page'] = count( $pageNames ) > 1 ? $pageNames : $pageNames[0];
			}

			if ( $user != '' ) {
				$urlParam['user'] = $user;
			}

			if ( !is_array( $types ) ) { # Make it an array, if it isn't
				$types = [ $types ];
			}

			# If there is exactly one log type, we can link to Special:Log?type=foo
			if ( count( $types ) == 1 ) {
				$urlParam['type'] = $types[0];
			}

			if ( $extraUrlParams !== false ) {
				$urlParam = array_merge( $urlParam, $extraUrlParams );
			}

			$footerHtmlItems[] = $linkRenderer->makeKnownLink(
				SpecialPage::getTitleFor( 'Log' ),
				$context->msg( 'log-fulllog' )->text(),
				[],
				$urlParam
			);
		}
		if ( $param['footerHtmlItems'] ) {
			$footerHtmlItems = array_merge( $footerHtmlItems, $param['footerHtmlItems'] );
		}
		if ( $logBody && $footerHtmlItems ) {
			$s .= '<ul class="mw-logevent-footer">';
			foreach ( $footerHtmlItems as $item ) {
				$s .= Html::rawElement( 'li', [], $item );
			}
			$s .= '</ul>';
		}

		if ( $logBody && $msgKey[0] ) {
			// TODO: The condition above is weird. Should this be done in any other cases?
			// Or is it always true in practice?

			// Mark as interface language (T60685)
			$dir = $context->getLanguage()->getDir();
			$lang = $context->getLanguage()->getHtmlCode();
			$s = Html::rawElement( 'div', [
				'class' => "mw-content-$dir",
				'dir' => $dir,
				'lang' => $lang,
			], $s );

			// Wrap in warning box
			$s = Html::warningBox(
				$s,
				'mw-warning-with-logexcerpt'
			);
			// Add styles for warning box
			$context->getOutput()->addModuleStyles( 'mediawiki.codex.messagebox.styles' );
		}

		if ( $wrap != '' ) { // Wrap message in html
			$s = str_replace( '$1', $s, $wrap );
		}

		/* hook can return false, if we don't want the message to be emitted (Wikia BugId:7093) */
		$hookRunner = new HookRunner( $services->getHookContainer() );
		if ( $hookRunner->onLogEventsListShowLogExtract(
			$s, $types, $pageNames, $user, $param
		) ) {
			// $out can be either an OutputPage object or a String-by-reference
			if ( $out instanceof OutputPage ) {
				$out->addHTML( $s );
			} else {
				$out = $s;
			}
		}

		return $numRows;
	}

	/**
	 * SQL clause to skip forbidden log types for this user
	 *
	 * @param \Wikimedia\Rdbms\IReadableDatabase $db
	 * @param string $audience Public/user
	 * @param Authority|null $performer User to check, required when audience isn't public
	 * @return string|false String on success, false on failure.
	 * @throws InvalidArgumentException
	 */
	public static function getExcludeClause( $db, $audience = 'public', ?Authority $performer = null ) {
		$logRestrictions = MediaWikiServices::getInstance()->getMainConfig()->get( MainConfigNames::LogRestrictions );

		if ( $audience != 'public' && $performer === null ) {
			throw new InvalidArgumentException(
				'A User object must be given when checking for a user audience.'
			);
		}

		// Reset the array, clears extra "where" clauses when $par is used
		$hiddenLogs = [];

		// Don't show private logs to unprivileged users
		foreach ( $logRestrictions as $logType => $right ) {
			if ( $audience == 'public' || !$performer->isAllowed( $right ) ) {
				$hiddenLogs[] = $logType;
			}
		}
		if ( count( $hiddenLogs ) == 1 ) {
			return 'log_type != ' . $db->addQuotes( $hiddenLogs[0] );
		} elseif ( $hiddenLogs ) {
			return 'log_type NOT IN (' . $db->makeList( $hiddenLogs ) . ')';
		}

		return false;
	}

	/**
	 * @internal -- shared code for IntroMessageBuilder, Article::showMissingArticle,
	 * and ContributionsSpecialPage::contributionsSub
	 *
	 * If the user associated with the current page is blocked, get a warning
	 * box with a block log extract in it. Otherwise, return null.
	 *
	 * @param DatabaseBlockStore $blockStore
	 * @param NamespaceInfo $namespaceInfo
	 * @param MessageLocalizer $localizer
	 * @param LinkRenderer $linkRenderer
	 * @param UserIdentity|false|null $user The user identity that may be blocked
	 * @param Title|null $title The title being viewed. Pass null if the box
	 *  should be shown regardless of the title.
	 * @param array|callable $additionalParams Either:
	 * - An array of extra parameters for LogEventsList::showLogExtract, or
	 * - A callback returning such an array.
	 *
	 * When a callback is used, it receives a `$data` array with the following keys:
	 * - `blocks: DatabaseBlock[]` - Active blocks matching the target
	 * - `sitewide: bool` - Whether any of the blocks is sitewide
	 * - `logTargetPages: string[]` - Pages used as log targets
	 * @param ?IContextSource $context Context forwarded to ::showLogExtract().
	 *   When null, ::showLogExtract() falls back to RequestContext::getMain().
	 * @return string|null
	 */
	public static function getBlockLogWarningBox(
		DatabaseBlockStore $blockStore,
		NamespaceInfo $namespaceInfo,
		MessageLocalizer $localizer,
		LinkRenderer $linkRenderer,
		$user,
		?Title $title,
		array|callable $additionalParams = [],
		?IContextSource $context = null
	) {
		if ( !$user ) {
			return null;
		}

		// For IP ranges we must give DatabaseBlock::newFromTarget the CIDR string
		// and not a user object
		$userOrRange = IPUtils::isValidRange( $user->getName() ) ? $user->getName() : $user;
		$blocks = $blockStore->newListFromTarget(
			// Do not expose the autoblocks, since that may lead to a leak of accounts' IPs,
			// and also that will display a totally irrelevant log entry as a current block.
			$userOrRange, $userOrRange, false, DatabaseBlockStore::AUTO_NONE
		);
		if ( !count( $blocks ) ) {
			return null;
		}

		$isAnon = !$user->isRegistered();
		$appliesToTitle = false;
		$logTargetPages = [];
		$sitewide = false;
		$matchingIpFound = false;
		$newestBlockTimestamp = null;
		$blockId = null;
		foreach ( $blocks as $block ) {
			if ( $title === null || $block->appliesToTitle( $title ) ) {
				$appliesToTitle = true;
			}
			$blockTargetName = $block->getTargetName();
			$logTargetPages[] =
				$namespaceInfo->getCanonicalName( NS_USER ) . ':' . $blockTargetName;
			if ( $block->isSitewide() ) {
				$sitewide = true;
			}

			// Track the most recent active block. Prefer newer timestamps; if two blocks
			// share the same timestamp, fall back to the larger block ID to break ties.
			// This avoids issues where overridden blocks may reuse smaller IDs.
			//
			// IP blocks are a bit tricky here:
			// - Prioritize direct blocks where $user and $block share the same IP.
			// - The same IP can be directly blocked multiple times, in which case
			//   the timestamp priority logic should work the same way.
			// Once an exact IP match is found, it takes precedence over range blocks
			// even if the range is newer or has a bigger ID, since it represents a more
			// specific and directly applicable restriction.
			$isExactIpMatch = $isAnon && $user->getName() === $blockTargetName;
			if ( ( $isExactIpMatch || !$matchingIpFound ) && (
				$newestBlockTimestamp === null ||
				$block->getTimestamp() > $newestBlockTimestamp ||
				( $block->getTimestamp() === $newestBlockTimestamp && $block->getId() > $blockId )
			) ) {
				$newestBlockTimestamp = $block->getTimestamp();
				$blockId = $block->getId();

				// If this block is an exact IP match, mark it so future range blocks don't
				// override it, regardless of newer timestamps or bigger IDs
				if ( $isExactIpMatch ) {
					$matchingIpFound = true;
				}
			}
		}

		// Show nothing if no active block applies to the given title
		// (practically, whether the target user is allowed to edit their user/user_talk page)
		if ( !$appliesToTitle ) {
			return null;
		}

		if ( count( $blocks ) === 1 ) {
			if ( $isAnon ) {
				$msgKey = $sitewide ?
					'blocked-notice-logextract-anon' :
					'blocked-notice-logextract-anon-partial';
			} else {
				$msgKey = $sitewide ?
					'blocked-notice-logextract' :
					'blocked-notice-logextract-partial';
			}
		} else {
			if ( $isAnon ) {
				$msgKey = 'blocked-notice-logextract-anon-multi';
			} else {
				$msgKey = 'blocked-notice-logextract-multi';
			}
		}

		// While $blocks already contains only active blocks, LogEventsList::showLogExtract
		// by default fetches the most recent log entries regardless of block status.
		// To ensure the newest ACTIVE block log is shown, add explicit LIKE conditions
		// here to filter block log entries.
		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$orCondsForBlockId = [];
		$orCondsForBlockId[] = $dbr->expr(
			// Before MW 1.44, log_params did not contain blockId. Always include such older
			// log entries for backwards compatibility
			'log_params',
			IExpression::NOT_LIKE,
			new LikeValue( $dbr->anyString(), '"blockId"', $dbr->anyString() )
		);
		if ( $blockId !== null ) {
			// log_params is JSON for new entries and serialized PHP for older ones
			// (see LogEntryBase::makeParamBlob), so match the ID in either format.
			foreach ( [ "\"blockId\";i:$blockId;", "\"blockId\":$blockId,", "\"blockId\":$blockId}" ] as $pattern ) {
				$orCondsForBlockId[] = $dbr->expr(
					'log_params',
					IExpression::LIKE,
					new LikeValue( $dbr->anyString(), $pattern, $dbr->anyString() )
				);
			}
		}
		$conds = [ $dbr->makeList( $orCondsForBlockId, LIST_OR ) ];

		$params = [
			'lim' => 1,
			'conds' => $conds,
			'showIfEmpty' => false,
			'msgKey' => [
				$msgKey,
				$user->getName(), // Support GENDER in $msgKey
				count( $blocks )
			],
			'offset' => '' // Don't use WebRequest parameter offset
		];

		if ( count( $blocks ) > 1 ) {
			$params['footerHtmlItems'] = [
				$linkRenderer->makeKnownLink(
					SpecialPage::getTitleFor( 'BlockList' ),
					$localizer->msg( 'blocked-notice-list-link' )->text(),
					[],
					[ 'wpTarget' => $user->getName() ]
				),
			];
		}

		if ( is_callable( $additionalParams ) ) {
			$extraParams = $additionalParams( [
				// Add values to this callback array depending on the needs
				// Don't forget to also update the method documentation
				'blocks' => $blocks,
				'sitewide' => $sitewide,
				'logTargetPages' => $logTargetPages
			] );
			if ( !is_array( $extraParams ) ) {
				throw new UnexpectedValueException(
					'The callable $additionalParams must return an array, ' . gettype( $extraParams ) . ' given'
				);
			}
			$params += $extraParams;
		} else {
			$params += $additionalParams;
		}

		$outString = '';
		self::showLogExtract( $outString, 'block', $logTargetPages, '', $params, $context );
		return $outString ?: null;
	}
}

/** @deprecated class alias since 1.44 */
class_alias( LogEventsList::class, 'LogEventsList' );
