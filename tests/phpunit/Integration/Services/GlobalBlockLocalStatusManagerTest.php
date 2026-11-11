<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\GlobalBlocking\Test\Integration\Services;

use MediaWiki\Extension\GlobalBlocking\GlobalBlock;
use MediaWiki\Extension\GlobalBlocking\GlobalBlockingServices;
use MediaWiki\Extension\GlobalBlocking\Services\GlobalBlockLookup;
use MediaWiki\Linker\LinkTarget;
use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleValue;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\GlobalBlocking\Services\GlobalBlockLocalStatusManager
 * @group Database
 */
class GlobalBlockLocalStatusManagerTest extends MediaWikiIntegrationTestCase {

	private static int $globalBlockId;

	public function setUp(): void {
		ConvertibleTimestamp::setFakeTime( '2021-03-02T22:00:00Z' );
		// We don't want to test specifically the CentralAuth implementation of the CentralIdLookup. As such, force it
		// to be the local provider.
		$this->overrideConfigValue( MainConfigNames::CentralIdLookupProvider, 'local' );
	}

	public static function provideValidTargets(): array {
		return [
			'Target specified via IP address when writing old' => [
				'schemaMigrationStage' => SCHEMA_COMPAT_OLD,
				'targetCallback' => static fn () => '127.0.0.1',
				'globalBlockIdCallback' => static fn () => static::$globalBlockId,
			],
			'Target specified via global block ID when writing old' => [
				'schemaMigrationStage' => SCHEMA_COMPAT_OLD,
				'targetCallback' => static fn () => '#' . static::$globalBlockId,
				'globalBlockIdCallback' => static fn () => static::$globalBlockId,
			],
			'Target specified via IP address when writing old and new' => [
				'schemaMigrationStage' => SCHEMA_COMPAT_OLD | SCHEMA_COMPAT_WRITE_NEW,
				'targetCallback' => static fn () => '127.0.0.1',
				'globalBlockIdCallback' => static fn () => static::$globalBlockId,
			],
			'Target specified via global block ID when writing old and new' => [
				'schemaMigrationStage' => SCHEMA_COMPAT_OLD | SCHEMA_COMPAT_WRITE_NEW,
				'targetCallback' => static fn () => '#' . static::$globalBlockId,
				'globalBlockIdCallback' => static fn () => static::$globalBlockId,
			],
		];
	}

	/** @dataProvider provideValidTargets */
	public function testLocallyDisableBlock(
		int $schemaMigrationStage,
		callable $targetCallback,
		callable $globalBlockIdCallback
	): void {
		// ::truncateTable is needed because ::addDBDataOnce adds a logging row, but we need this cleared between tests
		$this->truncateTable( 'logging' );
		$this->overrideConfigValue( 'GlobalBlockingLocalStatusTableMigrationStage', $schemaMigrationStage );

		$target = $targetCallback();
		// Call the method under test
		$performer = $this->getTestSysop()->getUser();
		$status = GlobalBlockingServices::wrap( $this->getServiceContainer() )->getGlobalBlockLocalStatusManager()
			->locallyDisableBlock( $target, 'test', $performer );
		$this->assertStatusGood( $status, 'The returned status should be good.' );

		if ( $schemaMigrationStage & SCHEMA_COMPAT_WRITE_OLD ) {
			$this->newSelectQueryBuilder()
				->select( [ 'gbw_by', 'gbw_by_text', 'gbw_reason', 'gbw_expiry', 'gbw_id' ] )
				->from( 'global_block_whitelist' )
				->caller( __METHOD__ )
				->assertRowValue( [
					$performer->getId(),
					$performer->getName(),
					'test',
					'infinity',
					$globalBlockIdCallback(),
				] );
		} else {
			$this->newSelectQueryBuilder()
				->select( '1' )
				->from( 'global_block_whitelist' )
				->caller( __METHOD__ )
				->assertEmptyResult();
		}
		if ( $schemaMigrationStage & SCHEMA_COMPAT_WRITE_NEW ) {
			$this->newSelectQueryBuilder()
				->select( [ 'gbls_wiki', 'gbls_by_central_id', 'gbls_reason', 'gbls_gb_id' ] )
				->from( 'global_block_local_status' )
				->caller( __METHOD__ )
				->assertRowValue( [
					WikiMap::getCurrentWikiId(),
					$performer->getId(),
					'test',
					$globalBlockIdCallback(),
				] );
		} else {
			$this->newSelectQueryBuilder()
				->select( '1' )
				->from( 'global_block_local_status' )
				->caller( __METHOD__ )
				->assertEmptyResult();
		}

		// Verify that the local disable caused the correct log entry
		$this->assertThatLogWasAdded(
			$target, 'whitelist',
			'Local disable log entry was not added even though the local disable was successful.'
		);
	}

	/** @dataProvider provideNotBlockedTargets */
	public function testLocallyDisableBlockOnNonexistentBlock( $target, $expectedErrorMessageKey ) {
		$status = GlobalBlockingServices::wrap( $this->getServiceContainer() )->getGlobalBlockLocalStatusManager()
			->locallyDisableBlock( $target, 'test', $this->getTestSysop()->getUser() );
		$this->assertStatusError(
			$expectedErrorMessageKey, $status, 'The returned status did not indicate that no block existed.'
		);
	}

	public static function provideNotBlockedTargets() {
		return [
			'Unblocked IP address' => [ '1.2.3.4', 'globalblocking-notblocked' ],
			'Global block ID which does not exist' => [ '#123456', 'globalblocking-notblocked-id' ],
		];
	}

	public function testLocallyDisableBlockOnAlreadyDisabled() {
		// Call the method under test twice and assert on the second status
		$testSysop = $this->getTestSysop()->getUser();
		GlobalBlockingServices::wrap( $this->getServiceContainer() )->getGlobalBlockLocalStatusManager()
			->locallyDisableBlock( '127.0.0.1', 'test', $testSysop );
		$status = GlobalBlockingServices::wrap( $this->getServiceContainer() )->getGlobalBlockLocalStatusManager()
			->locallyDisableBlock( '127.0.0.1', 'test', $testSysop );
		$this->assertStatusError(
			'globalblocking-local-status-nochange', $status,
			'The returned status did not indicate that the block was already locally disabled.'
		);
	}

	public function testLocallyDisableBlockForUser() {
		$globalBlockingServices = GlobalBlockingServices::wrap( $this->getServiceContainer() );
		$target = $this->getTestUser()->getUser();
		$globalBlockStatus = $globalBlockingServices->getGlobalBlockManager()
			->block( $target->getName(), 'test', 'infinite', $this->getTestSysop()->getUser() );
		$this->assertStatusGood( $globalBlockStatus );
		$globalBlockId = $globalBlockStatus->getValue()['id'];
		$status = $globalBlockingServices->getGlobalBlockLocalStatusManager()
			->locallyDisableBlock( $target->getName(), 'test', $this->getTestSysop()->getUser() );
		$this->assertStatusGood( $status, 'The returned status should be good.' );
		$this->assertNotFalse(
			$this->getDb()->newSelectQueryBuilder()
				->select( '1' )
				->from( 'global_block_whitelist' )
				->where( [ 'gbw_id' => $globalBlockId ] )
				->fetchField(),
			'The GlobalBlockLocalStatusManager did not disable the correct block.'
		);
	}

	/** @dataProvider provideValidTargets */
	public function testLocallyEnableBlock( int $schemaMigrationStage, callable $targetCallback ): void {
		// ::truncateTable is needed because ::addDBDataOnce adds a logging row, but we need this cleared between tests
		$this->truncateTable( 'logging' );
		$this->overrideConfigValue( 'GlobalBlockingLocalStatusTableMigrationStage', $schemaMigrationStage );

		$target = $targetCallback();
		$globalBlockingServices = GlobalBlockingServices::wrap( $this->getServiceContainer() );
		// Disable the block on 127.0.0.1 so that we can re-enable it
		$testSysop = $this->getTestSysop()->getUser();
		$this->assertStatusGood(
			$globalBlockingServices->getGlobalBlockLocalStatusManager()
				->locallyDisableBlock( $target, 'test', $testSysop )
		);

		// Call the method under test to re-enable the block.
		$performer = $this->getTestSysop()->getUser();
		$status = $globalBlockingServices->getGlobalBlockLocalStatusManager()
			->locallyEnableBlock( $target, 'test', $performer );
		$this->assertStatusGood( $status, 'The returned status should be good.' );
		$this->newSelectQueryBuilder()
			->select( '1' )
			->from( 'global_block_whitelist' )
			->caller( __METHOD__ )
			->assertEmptyResult();
		$this->newSelectQueryBuilder()
			->select( '1' )
			->from( 'global_block_local_status' )
			->caller( __METHOD__ )
			->assertEmptyResult();

		// Verify that the local enable caused the correct log entry
		$this->assertThatLogWasAdded(
			$target, 'dwhitelist',
			'Local enable log entry was not added even though the local enable was successful.'
		);
	}

	public function testLocallyEnableBlockOnlyDeletesLocalStatusRowForGivenWiki(): void {
		$this->overrideConfigValue(
			'GlobalBlockingLocalStatusTableMigrationStage',
			SCHEMA_COMPAT_OLD | SCHEMA_COMPAT_WRITE_NEW
		);

		// Add a row for another wiki. Re-enabling the block on this wiki must not remove it.
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'global_block_local_status' )
			->row( [
				'gbls_gb_id' => self::$globalBlockId,
				'gbls_wiki' => 'otherwiki',
				'gbls_by_central_id' => 1,
				'gbls_reason' => 'test',
			] )
			->caller( __METHOD__ )
			->execute();

		$localStatusManager = GlobalBlockingServices::wrap( $this->getServiceContainer() )
			->getGlobalBlockLocalStatusManager();
		$testSysop = $this->getTestSysop()->getUser();
		$this->assertStatusGood(
			$localStatusManager->locallyDisableBlock( '127.0.0.1', 'test', $testSysop ),
			'Locally disabling the block should succeed for the test to work.'
		);
		$this->assertStatusGood(
			$localStatusManager->locallyEnableBlock( '127.0.0.1', 'test', $testSysop ),
			'The returned status should be good.'
		);

		$this->newSelectQueryBuilder()
			->select( 'gbls_wiki' )
			->from( 'global_block_local_status' )
			->caller( __METHOD__ )
			->assertFieldValue( 'otherwiki' );
	}

	/** @dataProvider provideNotBlockedTargets */
	public function testLocallyEnableBlockOnNonexistentBlock( $target, $expectedErrorMessageKey ) {
		$status = GlobalBlockingServices::wrap( $this->getServiceContainer() )->getGlobalBlockLocalStatusManager()
			->locallyEnableBlock( $target, 'test', $this->getTestSysop()->getUser() );
		$this->assertStatusError(
			$expectedErrorMessageKey, $status, 'The returned status did not indicate that no block existed.'
		);
	}

	public function testLocallyEnableBlockOnAlreadyEnabled() {
		$testSysop = $this->getTestSysop()->getUser();
		$status = GlobalBlockingServices::wrap( $this->getServiceContainer() )->getGlobalBlockLocalStatusManager()
			->locallyEnableBlock( '127.0.0.1', 'test', $testSysop );
		$this->assertStatusError(
			'globalblocking-local-status-nochange', $status,
			'The returned status did not indicate that the block was already locally enabled.'
		);
	}

	public function testLocalStatusChangesRunHook() {
		$hookCalls = [];
		$this->setTemporaryHook(
			'GlobalBlockingGlobalBlockLocalStatusChangeAudit',
			static function ( GlobalBlock $globalBlock, bool $isLocallyDisabled, $wikiId ) use ( &$hookCalls ) {
				$hookCalls[] = [ $globalBlock->getId(), $isLocallyDisabled, $wikiId ];
			}
		);

		$localStatusManager = GlobalBlockingServices::wrap( $this->getServiceContainer() )
			->getGlobalBlockLocalStatusManager();
		$testSysop = $this->getTestSysop()->getUser();
		$this->assertStatusGood( $localStatusManager->locallyDisableBlock( '127.0.0.1', 'test', $testSysop ) );
		$this->assertStatusGood( $localStatusManager->locallyEnableBlock( '127.0.0.1', 'test', $testSysop ) );

		$this->assertSame(
			[
				[ self::$globalBlockId, true, false ],
				[ self::$globalBlockId, false, false ],
			],
			$hookCalls
		);
	}

	public function testFailedLocalStatusChangesDoNotRunHook() {
		$this->setTemporaryHook(
			'GlobalBlockingGlobalBlockLocalStatusChangeAudit',
			function () {
				$this->fail( 'The hook should not run when the local status does not change.' );
			}
		);

		$localStatusManager = GlobalBlockingServices::wrap( $this->getServiceContainer() )
			->getGlobalBlockLocalStatusManager();
		$testSysop = $this->getTestSysop()->getUser();
		$this->assertStatusNotGood( $localStatusManager->locallyEnableBlock( '127.0.0.1', 'test', $testSysop ) );
		$this->assertStatusNotGood( $localStatusManager->locallyDisableBlock( '1.2.3.4', 'test', $testSysop ) );
	}

	private function getTargetForLogEntry( string $target ): LinkTarget {
		// We need to use TitleValue::tryNew for block IDs, as the block ID contains a "#" character which
		// causes the title to be rejected by Title::makeTitleSafe. In all other cases we can use Title::makeTitleSafe.
		if ( GlobalBlockLookup::isAGlobalBlockId( $target ) ) {
			return TitleValue::tryNew( NS_USER, $target );
		} else {
			return Title::makeTitleSafe( NS_USER, $target );
		}
	}

	private function assertThatLogWasAdded( $target, $action, $failMessage ) {
		$this->assertSame(
			1,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'COUNT(*)' )
				->from( 'logging' )
				->where( [
					'log_type' => 'gblblock', 'log_action' => $action, 'log_namespace' => NS_USER,
					'log_title' => $this->getTargetForLogEntry( $target )->getDBkey(),
				] )
				->caller( __METHOD__ )
				->fetchField(),
			$failMessage
		);
	}

	public function addDBDataOnce() {
		// Add a block to the database to test with
		$performer = $this->getTestUser( [ 'steward', 'sysop' ] )->getUser();
		$globalBlockStatus = GlobalBlockingServices::wrap( $this->getServiceContainer() )->getGlobalBlockManager()
			->block( '127.0.0.1', 'test', 'infinite', $performer );
		$this->assertStatusGood( $globalBlockStatus );
		self::$globalBlockId = $globalBlockStatus->getValue()['id'];
	}
}
