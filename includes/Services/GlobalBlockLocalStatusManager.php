<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\GlobalBlocking\Services;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\GlobalBlocking\Hooks\HookRunner;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\Linker\LinkTarget;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleValue;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;
use StatusValue;
use Wikimedia\Rdbms\IConnectionProvider;

class GlobalBlockLocalStatusManager {

	/** @internal Only for use by ServiceWiring.php */
	public const array CONSTRUCTOR_OPTIONS = [
		'GlobalBlockingLocalStatusTableMigrationStage',
	];

	private readonly HookRunner $hookRunner;

	public function __construct(
		private readonly ServiceOptions $options,
		private readonly GlobalBlockLocalStatusLookup $globalBlockLocalStatusLookup,
		private readonly GlobalBlockLookup $globalBlockLookup,
		private readonly GlobalBlockingBlockPurger $globalBlockingBlockPurger,
		private readonly GlobalBlockingConnectionProvider $globalBlockingConnectionProvider,
		private readonly IConnectionProvider $localDbProvider,
		private readonly CentralIdLookup $centralIdLookup,
		HookContainer $hookContainer,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
		$this->hookRunner = new HookRunner( $hookContainer );
	}

	/**
	 * @param string $target
	 * @return string
	 */
	private function getNonExistentTargetMessageKey( string $target ): string {
		$msgKey = 'globalblocking-notblocked';
		if ( GlobalBlockLookup::isAGlobalBlockId( $target ) ) {
			// Generates globalblocking-notblocked-id
			$msgKey .= '-id';
		}
		return $msgKey;
	}

	/**
	 * Disable a global block applying to users on a given wiki.
	 *
	 * @param string $target The specific target of the block being disabled on this wiki. Can be a IP address, range
	 *     username, or global block ID.
	 * @param string $reason The reason for locally disabling the block.
	 * @param UserIdentity $performer The user who is locally disabling the block. The caller of this method is
	 *     responsible for determining if the performer has the necessary rights to perform the action.
	 * @param string|false $wikiId The wiki where the block should be modified. Use false for the local wiki.
	 * @return StatusValue
	 */
	public function locallyDisableBlock(
		string $target, string $reason, UserIdentity $performer, $wikiId = false
	): StatusValue {
		// We need to purge expired blocks so we can be sure that the block we are locally disabling isn't
		// already expired.
		$this->globalBlockingBlockPurger->purgeExpiredBlocks( $target );

		// Check that a block exists on the given $target.
		$globalBlockId = $this->globalBlockLookup->getGlobalBlockId( $target );
		if ( !$globalBlockId ) {
			return StatusValue::newFatal( $this->getNonExistentTargetMessageKey( $target ), $target );
		}

		// Assert that the block is not already locally disabled.
		$localStatusInfo = $this->globalBlockLocalStatusLookup
			->getLocalStatusInfo( $globalBlockId, $wikiId );
		if ( $localStatusInfo !== false ) {
			return StatusValue::newFatal( 'globalblocking-local-status-nochange', $target );
		}

		// Find the expiry of the block. This is important so that we can store it in the
		// global_block_whitelist table, which allows us to purge it when the block has expired.
		$expiry = $this->globalBlockingConnectionProvider->getReplicaGlobalBlockingDatabase()->newSelectQueryBuilder()
			->select( 'gb_expiry' )
			->from( 'globalblocks' )
			->where( [ 'gb_id' => $globalBlockId ] )
			->caller( __METHOD__ )
			->fetchField();

		$this->localDbProvider->getPrimaryDatabase( $wikiId )->newInsertQueryBuilder()
			->insertInto( 'global_block_whitelist' )
			->row( [
				'gbw_by' => $performer->getId(),
				'gbw_by_text' => $performer->getName(),
				'gbw_reason' => trim( $reason ),
				'gbw_expiry' => $expiry,
				'gbw_id' => $globalBlockId
			] )
			->caller( __METHOD__ )
			->execute();

		if ( $this->options->get( 'GlobalBlockingLocalStatusTableMigrationStage' ) & SCHEMA_COMPAT_WRITE_NEW ) {
			$localStatusFields = [
				'gbls_by_central_id' => $this->centralIdLookup->centralIdFromLocalUser(
					$performer,
					CentralIdLookup::AUDIENCE_RAW
				),
				'gbls_reason' => trim( $reason ),
			];

			// Upsert is needed while we may stop writing new and re-enabling could leave the new table in an
			// inconsistent state
			$this->globalBlockingConnectionProvider->getPrimaryGlobalBlockingDatabase()->newInsertQueryBuilder()
				->insertInto( 'global_block_local_status' )
				->row( [
					'gbls_gb_id' => $globalBlockId,
					'gbls_wiki' => $this->getWikiIdForLocalStatusRow( $wikiId ),
				] + $localStatusFields )
				->onDuplicateKeyUpdate()
				->uniqueIndexFields( [ 'gbls_gb_id', 'gbls_wiki' ] )
				->set( $localStatusFields )
				->caller( __METHOD__ )
				->execute();
		}

		$this->addLogEntry( 'whitelist', $target, $reason, $performer );
		$this->runLocalStatusChangeHook( $globalBlockId, true, $wikiId );
		return StatusValue::newGood( [ 'id' => $globalBlockId ] );
	}

	/**
	 * @param string $target The specific target of the block being enabled on this wiki. Can be a IP address, range
	 *      username, or global block ID.
	 * @param string $reason The reason for enabling the block.
	 * @param UserIdentity $performer The user who is locally enabling the block. The caller of this method is
	 *    responsible for determining if the performer has the necessary rights to perform the action.
	 * @param string|false $wikiId The wiki where the block should be modified. Use false for the local wiki.
	 * @return StatusValue
	 */
	public function locallyEnableBlock(
		string $target, string $reason, UserIdentity $performer, $wikiId = false
	): StatusValue {
		// Only allow locally re-enabling a global block if the global block exists.
		$globalBlockId = $this->globalBlockLookup->getGlobalBlockId( $target );
		if ( !$globalBlockId ) {
			return StatusValue::newFatal( $this->getNonExistentTargetMessageKey( $target ), $target );
		}

		// Assert that the block is locally disabled.
		$localStatusInfo = $this->globalBlockLocalStatusLookup
			->getLocalStatusInfo( $globalBlockId, $wikiId );
		if ( $localStatusInfo === false ) {
			return StatusValue::newFatal( 'globalblocking-local-status-nochange', $target );
		}

		$this->localDbProvider->getPrimaryDatabase( $wikiId )->newDeleteQueryBuilder()
			->deleteFrom( 'global_block_whitelist' )
			->where( [ 'gbw_id' => $globalBlockId ] )
			->caller( __METHOD__ )
			->execute();

		if ( $this->options->get( 'GlobalBlockingLocalStatusTableMigrationStage' ) & SCHEMA_COMPAT_WRITE_NEW ) {
			$this->globalBlockingConnectionProvider->getPrimaryGlobalBlockingDatabase()->newDeleteQueryBuilder()
				->deleteFrom( 'global_block_local_status' )
				->where( [
					'gbls_gb_id' => $globalBlockId,
					'gbls_wiki' => $this->getWikiIdForLocalStatusRow( $wikiId ),
				] )
				->caller( __METHOD__ )
				->execute();
		}

		$this->addLogEntry( 'dwhitelist', $target, $reason, $performer );
		$this->runLocalStatusChangeHook( $globalBlockId, false, $wikiId );
		return StatusValue::newGood( [ 'id' => $globalBlockId ] );
	}

	/**
	 * Gets the gbls_wiki value for the given $wikiId.
	 */
	private function getWikiIdForLocalStatusRow( string|false $wikiId ): string {
		return $wikiId === false ? WikiMap::getCurrentWikiId() : $wikiId;
	}

	private function runLocalStatusChangeHook(
		int $globalBlockId, bool $isLocallyDisabled, string|false $wikiId
	): void {
		$globalBlock = $this->globalBlockLookup->newFromId( $globalBlockId );
		if ( $globalBlock !== null ) {
			$this->hookRunner->onGlobalBlockingGlobalBlockLocalStatusChangeAudit(
				$globalBlock, $isLocallyDisabled, $wikiId
			);
		}
	}

	/**
	 * Gets the target for the log entry for a local status change of a global block
	 *
	 * @param string $target The target provided by the user
	 * @return LinkTarget The target to be used for the log entry
	 */
	private function getTargetForLogEntry( string $target ): LinkTarget {
		// We need to use TitleValue::tryNew for block IDs, as the block ID contains a "#" character which
		// causes the title to be rejected by Title::makeTitleSafe. In all other cases we can use Title::makeTitleSafe.
		if ( GlobalBlockLookup::isAGlobalBlockId( $target ) ) {
			return TitleValue::tryNew( NS_USER, $target );
		} else {
			return Title::makeTitleSafe( NS_USER, $target );
		}
	}

	/**
	 * Add a log entry for the change of the local status of a global block.
	 *
	 * @param string $action either 'whitelist' or 'dwhitelist'
	 * @param string $target Target IP, range, username, or global block ID
	 * @param string $reason The reason for the local status change.
	 */
	protected function addLogEntry( string $action, string $target, string $reason, UserIdentity $performer ) {
		$logEntry = new ManualLogEntry( 'gblblock', $action );
		$logEntry->setTarget( $this->getTargetForLogEntry( $target ) );
		$logEntry->setComment( $reason );
		$logEntry->setPerformer( $performer );
		$logId = $logEntry->insert();
		$logEntry->publish( $logId );
	}
}
