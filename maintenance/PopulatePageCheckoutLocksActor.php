<?php

use MediaWiki\Maintenance\LoggedUpdateMaintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

class PopulatePageCheckoutLocksActor extends LoggedUpdateMaintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Populates page_checkout_locks.pcl_actor_id from page_checkout_locks.pcl_user_id' );
		$this->setBatchSize( 100 );
		$this->requireExtension( 'PageCheckout' );
	}

	/**
	 * @return string
	 */
	protected function getUpdateKey() {
		return 'PageCheckout-' . __CLASS__;
	}

	/**
	 * @return bool
	 */
	protected function doDBUpdates() {
		$dbw = $this->getPrimaryDB();
		if ( !$dbw->fieldExists( 'page_checkout_locks', 'pcl_actor_id', __METHOD__ ) ) {
			$this->output( "Field page_checkout_locks.pcl_actor_id does not exist, run update.php first\n" );
			return false;
		}
		$userIdentityLookup = $this->getServiceContainer()->getUserIdentityLookup();
		$actorNormalization = $this->getServiceContainer()->getActorNormalization();

		$updated = 0;
		$unknown = 0;
		$lastUserId = 0;
		while ( true ) {
			$userIds = $dbw->newSelectQueryBuilder()
				->select( 'pcl_user_id' )
				->distinct()
				->from( 'page_checkout_locks' )
				->where( [
					'pcl_actor_id' => 0,
					$dbw->expr( 'pcl_user_id', '>', $lastUserId ),
				] )
				->orderBy( 'pcl_user_id' )
				->limit( $this->getBatchSize() )
				->caller( __METHOD__ )
				->fetchFieldValues();
			if ( !$userIds ) {
				break;
			}
			foreach ( $userIds as $userId ) {
				$lastUserId = (int)$userId;
				$user = $userIdentityLookup->getUserIdentityByUserId( $lastUserId );
				if ( !$user ) {
					$this->output( "User with ID $lastUserId does not exist, skipping\n" );
					$unknown++;
					continue;
				}
				$actorId = $actorNormalization->acquireActorId( $user, $dbw );
				$dbw->newUpdateQueryBuilder()
					->update( 'page_checkout_locks' )
					->set( [ 'pcl_actor_id' => $actorId ] )
					->where( [ 'pcl_user_id' => $lastUserId, 'pcl_actor_id' => 0 ] )
					->caller( __METHOD__ )
					->execute();
				$updated += $dbw->affectedRows();
			}
			$this->waitForReplication();
		}

		$this->output( "Populated pcl_actor_id for $updated rows, $unknown unknown user IDs skipped\n" );
		return true;
	}
}

$maintClass = PopulatePageCheckoutLocksActor::class;
require_once RUN_MAINTENANCE_IF_MAIN;
