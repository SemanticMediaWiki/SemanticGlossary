<?php

namespace SG\Cache;

use Lingo\LingoParser;
use MediaWiki\Linker\LinkTarget;
use SG\PropertyRegistrationHelper;
use SMW\DataItems\Property;
use SMW\DataItems\WikiPage;
use SMW\SQLStore\ChangeOp\ChangeOp;
use SMW\SQLStore\SQLStore;
use SMW\Store;

/**
 * @ingroup SG
 * @ingroup SemanticGlossary
 *
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author Stephan Gambke
 * @author mwjames
 */
class CacheInvalidator {

	private const GLOSSARY_PROPERTIES = [
		PropertyRegistrationHelper::SG_TERM,
		PropertyRegistrationHelper::SG_DEFINITION,
		PropertyRegistrationHelper::SG_LINK,
		PropertyRegistrationHelper::SG_STYLE,
	];

	/**
	 * @var CacheInvalidator|null
	 */
	private static $instance = null;

	/**
	 * @var GlossaryCache
	 */
	private $glossaryCache = null;

	/**
	 * @since 1.0
	 *
	 * @return CacheInvalidator
	 */
	public static function getInstance() {
		if ( self::$instance === null ) {

			$instance = new self();
			$instance->setCache( new GlossaryCache() );

			self::$instance = $instance;
		}

		return self::$instance;
	}

	/**
	 * @since 1.0
	 */
	public static function clear() {
		self::$instance = null;
	}

	/**
	 * @since 1.0
	 *
	 * @param GlossaryCache $glossaryCache
	 */
	public function setCache( GlossaryCache $glossaryCache ) {
		$this->glossaryCache = $glossaryCache;
	}

	/**
	 * Purges the cache of every subject whose glossary data was changed by a store update.
	 *
	 * Runs after the data was written, on the changes the store reports. The cache is purged once
	 * the transaction is committed: until then other requests still read the old data and could
	 * fill the cache with it again.
	 *
	 * @since 7.0.2
	 *
	 * @param Store $store
	 * @param ChangeOp $changeOp
	 *
	 * @return bool
	 */
	public function invalidateCacheOnDataUpdate( Store $store, ChangeOp $changeOp ) {
		$changes = $this->findChangedGlossaryData( $store, $changeOp );

		if ( $changes['subjects'] === [] ) {
			return true;
		}

		$this->onCommit( $store, function () use ( $changes ) {
			foreach ( $changes['subjects'] as $subject ) {
				$this->purgeCache( $subject );
			}

			if ( $changes['terms'] ) {
				$this->glossaryCache->touchTerms();
			}

			LingoParser::purgeCache();
		} );

		return true;
	}

	/**
	 * @since 1.0
	 *
	 * @param Store $store
	 * @param WikiPage $subject
	 * @param bool|true $purgeLingo
	 *
	 * @return bool
	 */
	public function invalidateCacheOnPageDelete( Store $store, WikiPage $subject, $purgeLingo = true ) {
		$this->matchSubobjectsToSubject( $store, $subject );
		$this->purgeCache( $subject );

		if ( $purgeLingo ) {
			LingoParser::purgeCache();
			$this->onCommit( $store, function () {
				$this->glossaryCache->touchTerms();
			} );
		}

		return true;
	}

	/**
	 * @since 1.0
	 *
	 * @param LinkTarget $title
	 *
	 * @return bool
	 */
	public function invalidateCacheOnPageMove( LinkTarget $title ) {
		$this->purgeCache( WikiPage::newFromText( $title->getDBkey(), $title->getNamespace() ) );
		$this->glossaryCache->touchTerms();

		return true;
	}

	/**
	 * @param Store $store
	 * @param WikiPage $subject
	 *
	 * @return void
	 */
	private function matchSubobjectsToSubject( Store $store, WikiPage $subject ) {
		$properties = $store->getProperties( $subject );

		if ( array_key_exists( Property::TYPE_SUBOBJECT, $properties ) ) {
			foreach ( $store->getPropertyValues( $subject, $properties[ Property::TYPE_SUBOBJECT ] ) as $subobject ) {
				$this->invalidateCacheOnPageDelete(
					$store,
					$subobject->getSubject(),
					false
				);
			}
		}
	}

	/**
	 * @param Store $store
	 * @param ChangeOp $changeOp
	 *
	 * @return array{subjects: WikiPage[], terms: bool} The subjects with changed glossary data and
	 *  whether the changes include terms
	 */
	private function findChangedGlossaryData( Store $store, ChangeOp $changeOp ): array {
		$none = [ 'subjects' => [], 'terms' => false ];

		// Only the SQL store has the ids that the changes refer to
		if ( !$store instanceof SQLStore ) {
			return $none;
		}

		$entityIdManager = $store->getObjectIds();

		// A property without an id is not used by any data
		$propertyIds = [];
		$termId = 0;

		foreach ( self::GLOSSARY_PROPERTIES as $propertyKey ) {
			$propertyId = $entityIdManager->getSMWPropertyID( new Property( $propertyKey ) );

			if ( $propertyId !== 0 ) {
				$propertyIds[$propertyId] = true;
			}

			if ( $propertyKey === PropertyRegistrationHelper::SG_TERM ) {
				$termId = $propertyId;
			}
		}

		if ( $propertyIds === [] ) {
			return $none;
		}

		$subjectIds = [];
		$termsChanged = false;

		foreach ( $changeOp->getOrderedDiffByTable() as $diff ) {
			// The rows of a table that is fixed to a property carry no p_id
			$tablePropertyId = $diff['property']['p_id'] ?? 0;

			foreach ( [ 'insert', 'delete' ] as $operation ) {
				foreach ( $diff[$operation] ?? [] as $row ) {
					$propertyId = $tablePropertyId ?: ( $row['p_id'] ?? 0 );

					if ( isset( $row['s_id'] ) && isset( $propertyIds[$propertyId] ) ) {
						$subjectIds[ $row['s_id'] ] = true;
						$termsChanged = $termsChanged || ( $termId !== 0 && $propertyId === $termId );
					}
				}
			}
		}

		$subjects = [];

		foreach ( array_keys( $subjectIds ) as $subjectId ) {
			$subject = $entityIdManager->getDataItemById( $subjectId );

			if ( $subject instanceof WikiPage ) {
				$subjects[] = $subject;
			}
		}

		return [ 'subjects' => $subjects, 'terms' => $termsChanged ];
	}

	/**
	 * Runs the callback once the transaction is committed: until then other requests still read the
	 * old data and could fill the cache with it again.
	 *
	 * @param Store $store
	 * @param callable $callback
	 */
	private function onCommit( Store $store, callable $callback ): void {
		$store->getConnection( 'mw.db' )->onTransactionCommitOrIdle( $callback );
	}

	/**
	 * @param WikiPage $subject
	 *
	 * @return true
	 */
	private function purgeCache( WikiPage $subject ) {
		$this->glossaryCache->getCache()->delete(
			$this->glossaryCache->getKeyForSubject( $subject )
		);

		return true;
	}

}
