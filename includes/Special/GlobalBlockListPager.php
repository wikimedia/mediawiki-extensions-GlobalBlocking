<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\GlobalBlocking\Special;

use InvalidArgumentException;
use MediaWiki\CommentFormatter\CommentFormatter;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\GlobalBlocking\Services\GlobalBlockingConnectionProvider;
use MediaWiki\Extension\GlobalBlocking\Services\GlobalBlockingGlobalBlockDetailsRenderer;
use MediaWiki\Extension\GlobalBlocking\Services\GlobalBlockingLinkBuilder;
use MediaWiki\Extension\GlobalBlocking\Services\GlobalBlockingUserVisibilityLookup;
use MediaWiki\Extension\GlobalBlocking\Services\GlobalBlockLookup;
use MediaWiki\Html\Html;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Pager\IndexPager;
use MediaWiki\Pager\TablePager;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\UserIdentityLookup;
use MediaWiki\User\UserIdentityValue;

class GlobalBlockListPager extends TablePager {
	private array $queryConds;

	public function __construct(
		IContextSource $context,
		array $conds,
		LinkRenderer $linkRenderer,
		private readonly CommentFormatter $commentFormatter,
		private readonly LinkBatchFactory $linkBatchFactory,
		private readonly CentralIdLookup $centralIdLookup,
		private readonly UserIdentityLookup $userIdentityLookup,
		private readonly GlobalBlockingLinkBuilder $globalBlockingLinkBuilder,
		GlobalBlockingConnectionProvider $globalBlockingConnectionProvider,
		private readonly GlobalBlockingGlobalBlockDetailsRenderer $globalBlockDetailsRenderer,
		private readonly GlobalBlockingUserVisibilityLookup $globalBlockingUserVisibilityLookup,
	) {
		// Set database before parent constructor so that the DB that has the globalblocks table is used
		// over the local database which may not be the same database.
		$this->mDb = $globalBlockingConnectionProvider->getReplicaGlobalBlockingDatabase();
		parent::__construct( $context, $linkRenderer );
		$this->queryConds = $conds;

		$this->getOutput()->addModuleStyles( [ 'mediawiki.interface.helpers.styles', 'ext.globalBlocking.styles' ] );
		$this->mDefaultDirection = IndexPager::DIR_DESCENDING;
	}

	/** @inheritDoc */
	protected function getFieldNames() {
		return [
			'gb_timestamp' => $this->msg( 'globalblocking-list-table-heading-timestamp' )->text(),
			'target' => $this->msg( 'globalblocking-list-table-heading-target' )->text(),
			'gb_expiry' => $this->msg( 'globalblocking-list-table-heading-expiry' )->text(),
			'by' => $this->msg( 'globalblocking-list-table-heading-by' )->text(),
			'params' => $this->msg( 'globalblocking-list-table-heading-params' )->text(),
			'gb_reason' => $this->msg( 'globalblocking-list-table-heading-reason' )->text(),
		];
	}

	/**
	 * @param string $name
	 * @param string|null $value
	 * @return string
	 */
	public function formatValue( $name, $value ) {
		$row = $this->mCurrentRow;

		switch ( $name ) {
			case 'gb_timestamp':
				// Link the timestamp to the block ID. This allows users without permissions to change blocks
				// to be able to generate a link to a specific block.
				return $this->getLinkRenderer()->makeKnownLink(
					SpecialPage::getTitleFor( 'GlobalBlockList' ),
					$this->getLanguage()->userTimeAndDate( $value, $this->getUser() ),
					[],
					[ 'target' => "#{$row->gb_id}" ],
				);
			case 'target':
				return $this->globalBlockDetailsRenderer->formatTargetForDisplay( $row, $this->getContext() );
			case 'gb_expiry':
				$targetForUrl = $row->gb_address;
				if ( $row->gb_autoblock_parent_id ) {
					$targetForUrl = '#' . $row->gb_id;
				} elseif ( $row->gb_target_central_id ) {
					$targetName = $this->centralIdLookup->nameFromCentralId(
						$row->gb_target_central_id,
						CentralIdLookup::AUDIENCE_RAW
					) ?? '';
					$targetUserVisible = $this->globalBlockingUserVisibilityLookup->checkAuthorityCanSeeUser(
						$targetName,
						$this->getAuthority()
					);
					if ( !$targetUserVisible ) {
						$targetForUrl = '#' . $row->gb_id;
					}
				}
				$actionLinks = Html::rawElement(
					'span',
					[ 'class' => 'mw-globalblocking-globalblocklist-actions' ],
					$this->globalBlockingLinkBuilder->getActionLinks(
						$this->getAuthority(), $targetForUrl, $this->getContext()
					)
				);
				return $this->msg( 'globalblocking-list-table-cell-expiry' )
					->expiryParams( $value )
					->rawParams( $actionLinks )
					->parse();
			case 'by':
				return $this->globalBlockDetailsRenderer->getPerformerForDisplay( $row, $this->getContext() );
			case 'gb_reason':
				return $this->commentFormatter->format( $value );
			case 'params':
				$options = $this->globalBlockDetailsRenderer->getBlockOptionsForDisplay( $row, $this->getContext() );

				// Wrap the options in <li> HTML tags to make the options into a list.
				$options = array_map( static function ( $prop ) {
					return Html::rawElement( 'li', [], $prop );
				}, $options );

				return Html::rawElement( 'ul', [], implode( '', $options ) );
			default:
				throw new InvalidArgumentException( "Unable to format $name" );
		}
	}

	/** @inheritDoc */
	public function getQueryInfo() {
		return [
			'tables' => 'globalblocks',
			'fields' => GlobalBlockLookup::selectFields(),
			'conds' => $this->queryConds,
		];
	}

	/** @inheritDoc */
	protected function doBatchLookups(): void {
		$linkBatch = $this->linkBatchFactory->newLinkBatch()->setCaller( __METHOD__ );

		// Preload the userpage and toollinks for the targets displayed in the pager
		$targetCentralIds = [];
		foreach ( $this->mResult as $row ) {
			// No need to preload the target if not displaying the target
			if ( $row->gb_autoblock_parent_id ) {
				continue;
			}

			if ( $row->gb_target_central_id ) {
				$targetCentralIds[] = $row->gb_target_central_id;
			} else {
				$linkBatch->addUser( UserIdentityValue::newAnonymous( $row->gb_address ) );
			}
		}

		if ( $targetCentralIds ) {
			$usernames = $this->centralIdLookup->namesFromCentralIds(
				$targetCentralIds,
				CentralIdLookup::AUDIENCE_RAW
			);

			if ( $usernames ) {
				// For users with local accounts, get a UserIdentity for them and add these to the link batch.
				// Users without local accounts will be added to the link batch as an UserIdentity without an ID.
				$localUserIdentities = $this->userIdentityLookup->newSelectQueryBuilder()
					->whereUserNames( $usernames )
					->caller( __METHOD__ )
					->fetchUserIdentities();

				$usernamesHandled = [];
				foreach ( $localUserIdentities as $userIdentity ) {
					$linkBatch->addUser( $userIdentity );
					$usernamesHandled[] = $userIdentity->getName();
				}

				foreach ( array_diff( $usernames, $usernamesHandled ) as $username ) {
					$linkBatch->addUser( UserIdentityValue::newAnonymous( $username ) );
				}
			}
		}

		$linkBatch->execute();
	}

	/** @inheritDoc */
	public function getIndexField() {
		return 'gb_timestamp';
	}

	/** @inheritDoc */
	protected function getTableClass() {
		return parent::getTableClass() . ' mw-globalblocking-globalblocklist';
	}

	/** @inheritDoc */
	public function getDefaultSort() {
		return '';
	}

	/** @inheritDoc */
	protected function isFieldSortable( $name ) {
		return false;
	}
}
