<?php

namespace MediaWiki\Extension\PageCheckout\Repo;

use InvalidArgumentException;
use MediaWiki\Extension\PageCheckout\Entity\CheckoutEntity;
use MediaWiki\ObjectCache\ObjectCacheFactory;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IReadableDatabase;

class CheckoutRepo {

	/** @var IConnectionProvider */
	private $connectionProvider;

	/** @var ObjectCacheFactory */
	private $objectCacheFactory;
	/** @var ActorNormalization */
	private $actorNormalization;
	/** @var UserFactory */
	private $userFactory;
	/** @var IDatabase|null */
	private IDatabase|IReadableDatabase $db;

	public function __construct(
		IConnectionProvider $connectionProvider, ObjectCacheFactory $objectCacheFactory,
		ActorNormalization $actorNormalization, UserFactory $userFactory
	) {
		$this->connectionProvider = $connectionProvider;
		$this->objectCacheFactory = $objectCacheFactory;
		$this->actorNormalization = $actorNormalization;
		$this->userFactory = $userFactory;
		$this->db = $this->connectionProvider->getReplicaDatabase();
	}

	public function getForPage( Title $title ): ?CheckoutEntity {
		if ( !$title->exists() ) {
			return null;
		}
		$oc = $this->objectCacheFactory->getLocalServerInstance();
		$cacheKey = $oc->makeKey( 'pagecheckout-page', $title->getArticleID() );
		return $oc->getWithSetCallback(
			$cacheKey,
			$oc::TTL_PROC_SHORT,
			function () use ( $title ) {
				$entities = $this->get( [
					'pcl_page_id' => $title->getArticleID()
				] );

				if ( !empty( $entities ) ) {
					return $entities[0];
				}

				return null;
			}
		);
	}

	public function getForUser( User $user ): array {
		if ( !$user->isRegistered() ) {
			return [];
		}
		$oc = $this->objectCacheFactory->getLocalServerInstance();
		return $oc->getWithSetCallback(
			$oc->makeKey( 'pagecheckout-user-checkouts-', $user->getId() ),
			$oc::TTL_PROC_SHORT,
			function () use ( $user ) {
				$actorId = $this->actorNormalization->findActorId( $user, $this->db );
				if ( $actorId === null ) {
					return [];
				}
				return $this->get( [
					'pcl_actor_id' => $actorId
				] );
			}
		);
	}

	/**
	 * @param CheckoutEntity $entity
	 * @return CheckoutEntity
	 * @throws DBError
	 */
	public function save( CheckoutEntity $entity ): CheckoutEntity {
		$this->db = $this->connectionProvider->getPrimaryDatabase();

		$user = $entity->getUser();
		$data = [
			'pcl_page_id' => $entity->getTitle()->getArticleID(),
			'pcl_user_id' => $user->getId(),
			'pcl_actor_id' => $user->isRegistered() ? $this->actorNormalization->acquireActorId( $user, $this->db ) : 0,
			'pcl_payload' => json_encode( $entity->getPayload() ),
		];

		$res = $this->db->insert(
			'page_checkout_locks',
			$data,
			__METHOD__
		);
		if ( $res ) {
			$id = $this->db->insertId();
		}

		if ( !$res ) {
			throw new DBError( $this->db, 'pagecheckout-error-db-insert' );
		}

		$inserted = $this->get( [ 'pcl_id' => $id ] );
		if ( empty( $inserted ) ) {
			throw new DBError( $this->db, 'pagecheckout-error-db-retrieve-inserted' );
		}

		$entityToReturn = array_shift( $inserted );
		if ( $entityToReturn instanceof CheckoutEntity ) {
			$this->invalidateCacheForEntity( $entityToReturn );
		}
		return $entityToReturn;
	}

	/**
	 * @param CheckoutEntity $entity
	 * @return bool
	 * @throws InvalidArgumentException
	 */
	public function delete( CheckoutEntity $entity ): bool {
		if ( !$entity->getId() ) {
			throw new InvalidArgumentException( 'pagecheckout-error-no-checkout-id' );
		}
		$this->db = $this->connectionProvider->getPrimaryDatabase();
		$res = $this->db->delete( 'page_checkout_locks', [ 'pcl_id' => $entity->getId() ], __METHOD__ );
		$this->invalidateCacheForEntity( $entity );

		return $res;
	}

	/**
	 * @param CheckoutEntity $entity
	 * @return void
	 */
	private function invalidateCacheForEntity( CheckoutEntity $entity ) {
		$oc = $this->objectCacheFactory->getLocalServerInstance();
		$userCC = $oc->makeKey( 'pagecheckout-user-checkouts-', $entity->getUser()->getId() );
		$oc->delete( $userCC );
		$pageCC = $oc->makeKey( 'pagecheckout-page', $entity->getTitle()->getArticleID() );
		$oc->delete( $pageCC );
	}

	/**
	 * @param array|null $conds
	 * @return array
	 */
	private function get( $conds = [] ) {
		$res = $this->db->newSelectQueryBuilder()
			->from( 'page_checkout_locks' )
			->join( 'page', null, 'pcl_page_id = page_id' )
			->join( 'actor', null, 'pcl_actor_id = actor_id' )
			->fields( [
				'pcl_id',
				'pcl_payload',
				'pcl_actor_id',
				'page_namespace',
				'page_title',
				'actor_user',
				'actor_name'
			] )
			->where( $conds )
			->caller( __METHOD__ )
			->fetchResultSet();

		$entities = [];
		foreach ( $res as $row ) {
			$title = Title::newFromRow( $row );
			$user = $this->userFactory->newFromAnyId( $row->actor_user, $row->actor_name, $row->pcl_actor_id );
			$entities[] = new CheckoutEntity(
				$row->pcl_id,
				$title,
				$user,
				json_decode( $row->pcl_payload, 1 ) ?? []
			);
		}

		return $entities;
	}
}
