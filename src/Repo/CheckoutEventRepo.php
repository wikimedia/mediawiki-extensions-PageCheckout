<?php

namespace MediaWiki\Extension\PageCheckout\Repo;

use DateTime;
use MediaWiki\Extension\PageCheckout\Entity\CheckoutEntity;
use MediaWiki\Extension\PageCheckout\Entity\CheckoutEvent;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\UserFactory;
use Wikimedia\Rdbms\ILoadBalancer;

class CheckoutEventRepo {
	public function __construct(
		private readonly ILoadBalancer $loadBalancer,
		private readonly UserFactory $userFactory,
		private readonly ActorNormalization $actorNormalization,
	) {
	}

	/**
	 * @param Title $title
	 * @param int|null $revisionId
	 * @return CheckoutEvent[]
	 */
	public function getForPage( Title $title, $revisionId = null ): array {
		$db = $this->loadBalancer->getConnection( DB_REPLICA );

		$conds = [
			'pce_page_id' => $title->getArticleID(),
		];
		if ( $revisionId ) {
			$conds['pce_revision_id'] = $revisionId;
		}
		$res = $db->select(
			[ 'page_checkout_event', 'actor' ],
			[ 'page_checkout_event.*', 'actor_user', 'actor_name' ],
			$conds,
			__METHOD__,
			[],
			[ 'actor' => [ 'INNER JOIN', 'actor_id = pce_actor' ] ]
		);

		$events = [];
		foreach ( $res as $row ) {
			$user = $this->userFactory->newFromAnyId( $row->actor_user, $row->actor_name, $row->pce_actor );
			$entity = $this->entityFromBlob( $row->pce_lock );

			$events[] = new CheckoutEvent(
				$entity,
				$row->pce_action,
				$user,
				(int)$row->pce_revision_id,
				DateTime::createFromFormat( 'YmdHis', wfTimestamp( TS_MW, $row->pce_timestamp ) ),
				$row->pce_comment ?? ''
			);
		}

		return $events;
	}

	public function save( CheckoutEvent $event ): bool {
		$db = $this->loadBalancer->getConnection( DB_PRIMARY );
		$actor = $event->getActor();

		return $db->insert(
			'page_checkout_event',
			[
				'pce_action' => $event->getAction(),
				// Legacy column, holds the user ID despite its name
				'pce_actor_id' => $actor->getId(),
				'pce_actor' => $actor->isRegistered() ? $this->actorNormalization->acquireActorId( $actor, $db ) : 0,
				'pce_page_id' => $event->getEntity()->getTitle()->getArticleID(),
				'pce_revision_id' => $event->getRevision(),
				'pce_timestamp' => $db->timestamp( $event->getTime()->format( 'YmdHis' ) ),
				'pce_comment' => $event->getComment(),
				'pce_lock' => json_encode( $event->getEntity() ),
			],
			__METHOD__
		);
	}

	/**
	 * @param string $entityBlob
	 * @return CheckoutEntity|null
	 */
	private function entityFromBlob( $entityBlob ): ?CheckoutEntity {
		$entityData = json_decode( $entityBlob );
		if ( !$entityData ) {
			return null;
		}

		return new CheckoutEntity(
			(int)$entityData['id'],
			Title::newFromText( $entityData['title'] ),
			$this->userFactory->newFromName( $entityData['user'] ),
			$entityData['payload']
		);
	}
}
