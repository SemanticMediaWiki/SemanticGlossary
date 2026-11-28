<?php

namespace SG\Cache;

use Lingo\LingoParser;
use MediaWiki\Linker\LinkTarget;
use SG\PropertyRegistrationHelper;
use SMW\DataItems\Property;
use SMW\DataItems\WikiPage;
use SMW\SQLStore\ChangeOp\ChangeOp;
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
	 * @var CacheInvalidator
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
		$subjects = $this->findSubjectsWithChangedGlossaryData( $store, $changeOp );

		if ( $subjects === [] ) {
			return true;
		}

		$store->getConnection( 'mw.db' )->onTransactionCommitOrIdle( function () use ( $subjects ) {
			foreach ( $subjects as $subject ) {
				$this->purgeCache( $subject );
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
	 * @return WikiPage[]
	 */
	private function findSubjectsWithChangedGlossaryData( Store $store, ChangeOp $changeOp ): array {
		if ( !method_exists( $store, 'getObjectIds' ) ) {
			return [];
		}

		$entityIdManager = $store->getObjectIds();

		// A property without an id is not used by any data
		$propertyIds = [];

		foreach ( self::GLOSSARY_PROPERTIES as $propertyKey ) {
			$propertyId = $entityIdManager->getSMWPropertyID( new Property( $propertyKey ) );

			if ( $propertyId !== 0 ) {
				$propertyIds[$propertyId] = true;
			}
		}

		if ( $propertyIds === [] ) {
			return [];
		}

		$subjectIds = [];

		foreach ( $changeOp->getOrderedDiffByTable() as $diff ) {
			// The rows of a table that is fixed to a property carry no p_id
			$isGlossaryTable = isset( $diff['property']['p_id'] ) && isset( $propertyIds[ $diff['property']['p_id'] ] );

			foreach ( [ 'insert', 'delete' ] as $operation ) {
				foreach ( $diff[$operation] ?? [] as $row ) {
					if ( isset( $row['s_id'] ) && ( $isGlossaryTable || isset( $propertyIds[ $row['p_id'] ?? 0 ] ) ) ) {
						$subjectIds[ $row['s_id'] ] = true;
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

		return $subjects;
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
