<?php

use MediaWiki\Maintenance\LoggedUpdateMaintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

class PopulatePageCheckoutEventActor extends LoggedUpdateMaintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Populates page_checkout_event.pce_actor from page_checkout_event.pce_actor_id' );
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
		if ( !$dbw->fieldExists( 'page_checkout_event', 'pce_actor', __METHOD__ ) ) {
			$this->output( "Field page_checkout_event.pce_actor does not exist, run update.php first\n" );
			return false;
		}
		$userIdentityLookup = $this->getServiceContainer()->getUserIdentityLookup();
		$actorNormalization = $this->getServiceContainer()->getActorNormalization();

		$updated = 0;
		$unknown = 0;
		$lastUserId = 0;
		while ( true ) {
			$userIds = $dbw->newSelectQueryBuilder()
				->select( 'pce_actor_id' )
				->distinct()
				->from( 'page_checkout_event' )
				->where( [
					'pce_actor' => 0,
					$dbw->expr( 'pce_actor_id', '>', $lastUserId ),
				] )
				->orderBy( 'pce_actor_id' )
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
					->update( 'page_checkout_event' )
					->set( [ 'pce_actor' => $actorId ] )
					->where( [ 'pce_actor_id' => $lastUserId, 'pce_actor' => 0 ] )
					->caller( __METHOD__ )
					->execute();
				$updated += $dbw->affectedRows();
			}
			$this->waitForReplication();
		}

		$this->output( "Populated pce_actor for $updated rows, $unknown unknown user IDs skipped\n" );
		return true;
	}
}

$maintClass = PopulatePageCheckoutEventActor::class;
require_once RUN_MAINTENANCE_IF_MAIN;
