<?php

namespace MediaWiki\Extension\PageCheckout\Hook;

use MediaWiki\Extension\PageCheckout\CheckoutManager;
use MediaWiki\Message\Message;
use MediaWiki\Permissions\Hook\GetUserPermissionsErrorsHook;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

class ApplyCheckout implements GetUserPermissionsErrorsHook {
	/** @var string[] Permissions to lock */
	private $lockdownRights;

	/** @var CheckoutManager */
	private $manager;

	public function __construct( CheckoutManager $manager ) {
		$this->manager = $manager;
		$this->lockdownRights = ExtensionRegistry::getInstance()->getAttribute( 'PageCheckoutLockdownRights' ) ?? [
			'edit', 'move', 'delete'
		];
	}

	/**
	 * @param Title $title
	 * @param User $user
	 * @param string $action
	 * @param string &$result
	 * @return bool
	 */
	public function onGetUserPermissionsErrors( $title, $user, $action, &$result ) {
		if ( !$this->manager->isPageCheckoutEnabled( $title ) ) {
			return true;
		}
		if ( !in_array( $action, $this->lockdownRights ) ) {
			return true;
		}
		if ( !$this->manager->isCheckedOut( $title ) ) {
			return true;
		}
		$entity = $this->manager->getCheckoutEntity( $title );
		if ( $entity->getUser()->getId() === $user->getId() ) {
			return true;
		}

		$result = Message::newFromKey(
			'pagecheckout-lockdown-reason',
			Message::newFromKey( "right-$action" )->text(),
			$entity->getUser()->getName()
		);
		return false;
	}
}
