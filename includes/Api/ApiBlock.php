<?php
/**
 * Copyright © 2007 Roan Kattouw <roan.kattouw@gmail.com>
 *
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Api;

use MediaWiki\Block\AbstractBlock;
use MediaWiki\Block\BlockActionInfo;
use MediaWiki\Block\BlockPermissionCheckerFactory;
use MediaWiki\Block\BlockTarget;
use MediaWiki\Block\BlockTargetFactory;
use MediaWiki\Block\BlockUser;
use MediaWiki\Block\BlockUserFactory;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Block\DatabaseBlockStore;
use MediaWiki\Block\Restriction\ActionRestriction;
use MediaWiki\Block\Restriction\CreatePageNamespaceRestriction;
use MediaWiki\Block\Restriction\NamespaceRestriction;
use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\Block\Restriction\Restriction;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use MediaWiki\ParamValidator\TypeDef\UserDef;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\Options\UserOptionsLookup;
use MediaWiki\User\UserIdentityLookup;
use MediaWiki\Watchlist\WatchedItemStoreInterface;
use MediaWiki\Watchlist\WatchlistManager;
use RuntimeException;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\ParamValidator\TypeDef\ExpiryDef;
use Wikimedia\Timestamp\TimestampFormat as TS;

/**
 * API module that facilitates the blocking of users. Requires API write mode
 * to be enabled.
 *
 * @ingroup API
 */
class ApiBlock extends ApiBase {

	use ApiWatchlistTrait;

	public function __construct(
		ApiMain $main,
		string $action,
		private readonly BlockPermissionCheckerFactory $blockPermissionCheckerFactory,
		private readonly BlockUserFactory $blockUserFactory,
		private readonly UserIdentityLookup $userIdentityLookup,
		WatchedItemStoreInterface $watchedItemStore,
		private readonly BlockTargetFactory $blockTargetFactory,
		private readonly BlockActionInfo $blockActionInfo,
		private readonly DatabaseBlockStore $blockStore,
		WatchlistManager $watchlistManager,
		UserOptionsLookup $userOptionsLookup,
		private readonly TitleFactory $titleFactory,
	) {
		parent::__construct( $main, $action );

		$this->watchedItemStore = $watchedItemStore;

		// Variables needed in ApiWatchlistTrait trait
		$this->watchlistExpiryEnabled = $this->getConfig()->get( MainConfigNames::WatchlistExpiry );
		$this->watchlistMaxDuration =
			$this->getConfig()->get( MainConfigNames::WatchlistExpiryMaxDuration );
		$this->watchlistManager = $watchlistManager;
		$this->userOptionsLookup = $userOptionsLookup;
	}

	/**
	 * Blocks the user specified in the parameters for the given expiry, with the
	 * given reason, and with all other settings provided in the params. If the block
	 * succeeds, produces a result containing the details of the block and notice
	 * of success. If it fails, the result will specify the nature of the error.
	 */
	public function execute() {
		$this->checkUserRightsAny( 'block' );
		$params = $this->extractRequestParams();
		$this->requireOnlyOneParameter( $params, 'id', 'user', 'userid' );
		$this->requireMaxOneParameter( $params, 'newblock', 'reblock' );
		$this->requireNoConflictingParameters( $params,
			'id', [ 'newblock', 'reblock' ] );

		// T282574: Skip page restrictions for pages that do not exist, with a
		// warning, as is done for unknown namespaces, instead of failing the
		// whole request
		if ( $params['pagerestrictions'] ) {
			$params['pagerestrictions'] = array_values( array_filter(
				$params['pagerestrictions'],
				function ( string $page ): bool {
					if ( $this->titleFactory->newFromText( $page )?->exists() ) {
						return true;
					}
					$this->addWarning( [
						'paramvalidator-missingtitle',
						$this->encodeParamName( 'pagerestrictions' ),
						Message::plaintextParam( $page ),
					], 'missingtitle' );
					return false;
				}
			) );
		}

		$additionalBlocksStatuses = [];
		if ( $params['id'] !== null ) {
			$block = $this->blockStore->newFromID(
				$params['id'], true, false, $this->getAuthority()->isAllowed( 'deferredblock' )
			);
			$permissionChecker = $this->blockPermissionCheckerFactory->newChecker( $this->getAuthority() );
			if ( !$block || !$permissionChecker->canSeeBlock( $block ) ) {
				$this->dieWithError(
					[ 'apierror-nosuchblockid', $params['id'] ],
					'nosuchblockid' );
			}
			if ( $block->getType() === AbstractBlock::TYPE_AUTO ) {
				$this->dieWithError( 'apierror-modify-autoblock' );
			}
			$status = $this->updateBlock( $block, $params );
		} else {
			if ( $params['user'] !== null ) {
				$target = $this->blockTargetFactory->newFromUser( $params['user'] );
			} else {
				$query = $this->userIdentityLookup->newSelectQueryBuilder()
					->whereUserIds( $params['userid'] )
					->caller( __METHOD__ );
				if ( !$this->getAuthority()->isAllowed( 'hideuser' ) ) {
					// T441029: a hidden user must look like a missing user
					$query->hidden( false );
				}
				$targetUser = $query->fetchUserIdentity();
				if ( !$targetUser ) {
					$this->dieWithError( [ 'apierror-nosuchuserid', $params['userid'] ], 'nosuchuserid' );
				}
				$target = $this->blockTargetFactory->newUserBlockTarget( $targetUser );
			}
			if ( $params['newblock'] ) {
				$status = $this->insertBlock( $target, $params );

				// Don't allow post-processing if the base block fails
				if ( !$status->isOK() ) {
					$this->dieStatus( $status );
				}

				// Only support additional blocks if multiblocks are enabled
				if ( $this->getConfig()->get( MainConfigNames::EnableMultiBlocks ) ) {
					$targetUserIdentity = $this->userIdentityLookup->getUserIdentityByName( $target->toString() );
					if ( $targetUserIdentity ) {
						$this->getHookRunner()->onApiBlockSucceeded(
							$this,
							$this->getAuthority(),
							$targetUserIdentity,
							$params,
							$additionalBlocksStatuses
						);
					}
				}
			} else {
				// Ignore blocks that the performer cannot see
				$permissionChecker = $this->blockPermissionCheckerFactory->newChecker( $this->getAuthority() );
				$blocks = array_values( array_filter(
					$this->blockStore->newListFromTarget(
						$target, null, false, DatabaseBlockStore::AUTO_NONE, true
					),
					static fn ( DatabaseBlock $block ) => $permissionChecker->canSeeBlock( $block )
				) );
				if ( count( $blocks ) === 0 ) {
					$status = $this->insertBlock( $target, $params );
				} elseif ( count( $blocks ) === 1 ) {
					if ( $params['reblock'] ) {
						$status = $this->updateBlock( $blocks[0], $params );
					} else {
						$status = Status::newFatal( 'ipb_already_blocked', $blocks[0]->getTargetName() );
					}
				} else {
					$this->dieWithError( 'apierror-ambiguous-block', 'ambiguous-block' );
				}
			}
		}

		if ( !$status->isOK() ) {
			$this->dieStatus( $status );
		}

		$block = $status->value;
		if ( !( $block instanceof DatabaseBlock ) ) {
			throw new RuntimeException( "Unexpected block class" );
		}

		$userPage = Title::makeTitle( NS_USER, $block->getTargetName() );
		$watchlistExpiry = $this->getExpiryFromParams( $params, $userPage, $this->getUser() );

		if ( $params['watchuser'] && $block->getType() !== AbstractBlock::TYPE_RANGE ) {
			$this->setWatch( 'watch', $userPage, $this->getUser(), null, $watchlistExpiry );
		}

		$res = [];

		$res['user'] = $block->getTargetName();

		$blockedUser = $block->getTargetUserIdentity();
		$res['userID'] = $blockedUser ? $blockedUser->getId() : 0;

		$res['timestamp'] = wfTimestamp( TS::ISO_8601, $block->getTimestamp() );
		$res['expiry'] = ApiResult::formatExpiry( $block->getExpiry(), 'infinite' );
		$res['id'] = $block->getId();

		$res['reason'] = $params['reason'];
		$res['anononly'] = $params['anononly'];
		$res['nocreate'] = $params['nocreate'];
		$res['autoblock'] = $params['autoblock'];
		$res['noemail'] = $params['noemail'];
		$res['hidename'] = $block->getHideName();
		$res['deferred'] = $block->isDeferred();
		$res['allowusertalk'] = $params['allowusertalk'];
		$res['watchuser'] = $params['watchuser'];
		if ( $watchlistExpiry ) {
			$expiry = $this->getWatchlistExpiry(
				$this->watchedItemStore,
				$userPage,
				$this->getUser()
			);
			$res['watchlistexpiry'] = $expiry;
		}
		$res['partial'] = $params['partial'];
		$res['pagerestrictions'] = $params['pagerestrictions'];
		$res['namespacerestrictions'] = $params['namespacerestrictions'];
		$res['createpagenamespacerestrictions'] = $params['createpagenamespacerestrictions'];
		$res['actionrestrictions'] = $params['actionrestrictions'];
		$res['additionalBlocksStatuses'] = $additionalBlocksStatuses;

		$this->getResult()->addValue( null, $this->getModuleName(), $res );
	}

	/**
	 * Get the block options to be used for an insert or update
	 *
	 * @param array $params
	 * @return array
	 */
	private function getBlockOptions( $params ) {
		return [
			'isCreateAccountBlocked' => $params['nocreate'],
			'isEmailBlocked' => $params['noemail'],
			'isHardBlock' => !$params['anononly'],
			'isAutoblocking' => $params['autoblock'],
			'isUserTalkEditBlocked' => !$params['allowusertalk'],
			'isHideUser' => $params['hidename'],
			'isPartial' => $params['partial'],
			'isDeferred' => $params['deferred'],
		];
	}

	/**
	 * Get the new block restrictions
	 * @param array $params
	 * @return Restriction[]
	 */
	private function getRestrictions( $params ) {
		$restrictions = [];
		if ( $params['partial'] ) {
			$pageRestrictions = array_map(
				PageRestriction::newFromTitle( ... ),
				(array)$params['pagerestrictions']
			);

			$namespaceRestrictions = array_map( static function ( $id ) {
				return new NamespaceRestriction( 0, $id );
			}, (array)$params['namespacerestrictions'] );
			$restrictions = array_merge( $pageRestrictions, $namespaceRestrictions );

			$createPageNamespaceRestrictions = array_map( static function ( $id ) {
				return new CreatePageNamespaceRestriction( 0, $id );
			}, (array)$params['createpagenamespacerestrictions'] );
			$restrictions = array_merge( $restrictions, $createPageNamespaceRestrictions );

			$actionRestrictions = array_map( function ( $action ) {
				return new ActionRestriction( 0, $this->blockActionInfo->getIdFromAction( $action ) );
			}, (array)$params['actionrestrictions'] );
			$restrictions = array_merge( $restrictions, $actionRestrictions );
		}
		return $restrictions;
	}

	/**
	 * Exit with an error if the user wants to block user-to-user email but is not allowed.
	 *
	 * @param array $params
	 */
	private function checkEmailPermissions( $params ) {
		if (
			$params['noemail'] &&
			!$this->blockPermissionCheckerFactory
				->newChecker( $this->getAuthority() )
				->checkEmailPermissions()
		) {
			$this->dieWithError( 'apierror-cantblock-email' );
		}
	}

	/**
	 * Update a block
	 *
	 * @param DatabaseBlock $block
	 * @param array $params
	 * @return Status
	 */
	private function updateBlock( DatabaseBlock $block, $params ) {
		$this->checkEmailPermissions( $params );
		return $this->blockUserFactory->newUpdateBlock(
			$block,
			$this->getAuthority(),
			$params['expiry'],
			$params['reason'],
			$this->getBlockOptions( $params ),
			$this->getRestrictions( $params ),
			$params['tags']
		)->placeBlock();
	}

	/**
	 * Insert a block
	 *
	 * @param BlockTarget $target
	 * @param array $params
	 * @return Status
	 */
	public function insertBlock( $target, $params ) {
		$this->checkEmailPermissions( $params );
		return $this->blockUserFactory->newBlockUser(
			$target,
			$this->getAuthority(),
			$params['expiry'],
			$params['reason'],
			$this->getBlockOptions( $params ),
			$this->getRestrictions( $params ),
			$params['tags']
		)->placeBlock( $params['newblock'] ? BlockUser::CONFLICT_NEW : BlockUser::CONFLICT_FAIL );
	}

	/** @inheritDoc */
	public function mustBePosted() {
		return true;
	}

	/** @inheritDoc */
	public function isWriteMode() {
		return true;
	}

	/** @inheritDoc */
	public function getAllowedParams() {
		$params = [
			'id' => [ ParamValidator::PARAM_TYPE => 'integer' ],
			'user' => [
				ParamValidator::PARAM_TYPE => 'user',
				UserDef::PARAM_ALLOWED_USER_TYPES => [ 'name', 'ip', 'temp', 'cidr', 'id' ],
				UserDef::PARAM_RETURN_OBJECT => true,
			],
			'userid' => [
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_DEPRECATED => true,
			],
			'expiry' => 'never',
			'reason' => '',
			'anononly' => false,
			'nocreate' => false,
			'autoblock' => false,
			'noemail' => false,
			'hidename' => false,
			'deferred' => false,
			'allowusertalk' => false,
			'reblock' => false,
			'newblock' => false,
			'watchuser' => false,
		];

		// Params appear in the docs in the order they are defined,
		// which is why this is here and not at the bottom.
		if ( $this->watchlistExpiryEnabled ) {
			$params += [
				'watchlistexpiry' => [
					ParamValidator::PARAM_TYPE => 'expiry',
					ExpiryDef::PARAM_MAX => $this->watchlistMaxDuration,
					ExpiryDef::PARAM_USE_MAX => true,
				]
			];
		}

		$pageLimit = $this->getConfig()->get( MainConfigNames::EnableMultiBlocks ) ? 50 : 10;

		$params += [
			'tags' => [
				ParamValidator::PARAM_TYPE => 'tags',
				ParamValidator::PARAM_ISMULTI => true,
			],
			'partial' => false,
			'pagerestrictions' => [
				ParamValidator::PARAM_TYPE => 'title',

				// TODO: TitleDef returns instances of TitleValue when PARAM_RETURN_OBJECT is
				// truthy. At the time of writing,
				// MediaWiki\Block\Restriction\PageRestriction::newFromTitle accepts either
				// string or instance of Title.
				//TitleDef::PARAM_RETURN_OBJECT => true,

				ParamValidator::PARAM_ISMULTI => true,
				ParamValidator::PARAM_ISMULTI_LIMIT1 => $pageLimit,
				ParamValidator::PARAM_ISMULTI_LIMIT2 => $pageLimit,
			],
			'namespacerestrictions' => [
				ParamValidator::PARAM_ISMULTI => true,
				ParamValidator::PARAM_TYPE => 'namespace',
			],
			'createpagenamespacerestrictions' => [
				ParamValidator::PARAM_ISMULTI => true,
				ParamValidator::PARAM_TYPE => 'namespace',
			],
			'actionrestrictions' => [
				ParamValidator::PARAM_ISMULTI => true,
				ParamValidator::PARAM_TYPE => array_keys(
					$this->blockActionInfo->getAllBlockActions()
				),
			],
		];

		return $params;
	}

	/** @inheritDoc */
	public function needsToken() {
		return 'csrf';
	}

	/** @inheritDoc */
	protected function getExamplesMessages() {
		// phpcs:disable Generic.Files.LineLength
		return [
			'action=block&user=192.0.2.5&expiry=3%20days&reason=First%20strike&token=123ABC'
				=> 'apihelp-block-example-ip-simple',
			'action=block&user=Vandal&expiry=never&reason=Vandalism&nocreate=&autoblock=&noemail=&token=123ABC'
				=> 'apihelp-block-example-user-complex',
		];
		// phpcs:enable
	}

	/** @inheritDoc */
	public function getHelpUrls() {
		return 'https://www.mediawiki.org/wiki/Special:MyLanguage/API:Block';
	}
}

/** @deprecated class alias since 1.43 */
class_alias( ApiBlock::class, 'ApiBlock' );
