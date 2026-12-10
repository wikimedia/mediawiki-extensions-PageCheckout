<?php

namespace MediaWiki\Extension\PageCheckout\Hook;

use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;
use PopulatePageCheckoutEventActor;
use PopulatePageCheckoutLocksActor;

class AddDatabaseTables implements LoadExtensionSchemaUpdatesHook {

	/**
	 * @inheritDoc
	 */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		$dbType = $updater->getDB()->getType();
		$base = dirname( __DIR__, 2 );

		$updater->addExtensionTable(
			'page_checkout_event',
			"$base/db/$dbType/page_checkout_event.sql"
		);
		$updater->addExtensionTable(
			'page_checkout_locks',
			"$base/db/$dbType/page_checkout_locks.sql"
		);

		$updater->addExtensionIndex(
			'page_checkout_locks',
			'pcl_page_id_user_id_index',
			"$base/db/$dbType/page_checkout_locks_index.sql"
		);

		$updater->addExtensionField(
			'page_checkout_locks',
			'pcl_actor_id',
			"$base/db/$dbType/page_checkout_locks_actor_patch.sql"
		);
		$updater->addPostDatabaseUpdateMaintenance( PopulatePageCheckoutLocksActor::class );

		// pce_actor_id historically holds user IDs, so a proper actor column is added
		$updater->addExtensionField(
			'page_checkout_event',
			'pce_actor',
			"$base/db/$dbType/page_checkout_event_actor_patch.sql"
		);
		$updater->addPostDatabaseUpdateMaintenance( PopulatePageCheckoutEventActor::class );

		return true;
	}
}
