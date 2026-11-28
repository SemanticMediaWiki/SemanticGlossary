<?php

namespace SG\Cache;

use Lingo\Element;
use SG\PropertyRegistrationHelper;
use SMW\DataItems\Blob;
use SMW\DataItems\Property;
use SMW\DataItems\WikiPage;
use SMW\DataValueFactory;
use SMW\DataValues\DataValue;
use SMW\Query\DescriptionFactory;
use SMW\Query\Language\SomeProperty;
use SMW\Query\Language\ThingDescription;
use SMW\Query\PrintRequest;
use SMW\Query\Query;
use SMW\Store;

/**
 * @ingroup SG
 * @ingroup SemanticGlossary
 *
 * @license GPL-2.0-or-later
 * @since 1.1
 *
 * @author Stephan Gambke
 * @author mwjames
 */
class ElementsCacheBuilder {

	/**
	 * @var Store
	 */
	private $store;

	/**
	 * @var GlossaryCache
	 */
	private $glossaryCache;

	/**
	 * @var Property
	 */
	private $mDiTerm;

	/**
	 * @var Property
	 */
	private $mDiDefinition;

	/**
	 * @var Property
	 */
	private $mDiLink;

	/**
	 * @var Property
	 */
	private $mDiStyle;

	/**
	 * @var DataValue
	 */
	private $mDvTerm;

	/**
	 * @var DataValue
	 */
	private $mDvDefinition;

	/**
	 * @var DataValue
	 */
	private $mDvLink;

	/**
	 * @var DataValue
	 */
	private $mDvStyle;

	/**
	 * @var int
	 */
	private int $batchSize = 5;

	/**
	 * @var bool|null
	 */
	private ?bool $hasGlossaryTerms = null;

	/**
	 * @param Store $store
	 * @param GlossaryCache $glossaryCache
	 * @since  1.1
	 */
	public function __construct( Store $store, GlossaryCache $glossaryCache ) {
		$this->store = $store;
		$this->glossaryCache = $glossaryCache;
	}

	/**
	 * Returns the Lingo elements of all glossary entries that match one of the search terms.
	 *
	 * Every call is a run of its own: neither the query results nor the terms found by an earlier
	 * call are remembered, so the same search terms deliver the same elements again.
	 *
	 * @param array $searchTerms
	 * @return array
	 * @since 1.1
	 */
	public function getElements( array $searchTerms = [] ) {
		$ret = [];

		if ( !$this->hasGlossaryTerms() ) {
			return $ret;
		}

		$registeredTerms = [];

		foreach ( array_chunk( $searchTerms, $this->batchSize ) as $batch ) {
			$query = $this->buildQuery( $batch );

			/**
			 * @var WikiPage $page
			 */
			foreach ( $this->store->getQueryResult( $query )->getResults() as $page ) {
				foreach ( $this->getElementsOfPage( $page ) as $element ) {
					// Different pages may define the same term; deliver it only once
					$id = md5( implode( "\0", [
						$element[ Element::ELEMENT_TERM ],
						$element[ Element::ELEMENT_DEFINITION ],
						$element[ Element::ELEMENT_LINK ]
					] ) );

					if ( isset( $registeredTerms[$id] ) ) {
						continue;
					}

					$registeredTerms[$id] = true;
					$ret[] = $element;
				}
			}
		}

		return $ret;
	}

	/**
	 * The elements of a glossary page, from the cache if possible. They are cached under the key of
	 * the page, which is the key that the cache invalidation deletes, and are cached as they are
	 * defined by the page, independent of any other page.
	 *
	 * @param WikiPage $page
	 * @return array
	 */
	private function getElementsOfPage( WikiPage $page ): array {
		$cachekey = $this->glossaryCache->getKeyForSubject( $page );
		$cachedResult = $this->glossaryCache->getCache()->get( $cachekey );

		if ( $cachedResult !== false && $cachedResult !== null ) {
			wfDebug( "Cache hit: Got glossary entry $cachekey from cache.\n" );
			return $cachedResult;
		}

		wfDebug( "Cache miss: Glossary entry $cachekey not found in cache.\n" );

		$elements = $this->buildElements(
			$this->getTerms( $page ),
			$this->getDefinitionValue( $page ),
			$this->getLinkValue( $page ),
			$this->getStyleValue( $page ),
			$page
		);

		wfDebug( "Cached glossary entry $cachekey.\n" );
		$this->glossaryCache->getCache()->set( $cachekey, $elements );

		return $elements;
	}

	/**
	 * @param string[] $terms
	 * @param string|null $definition
	 * @param string|null $link
	 * @param string|null $style
	 * @param WikiPage $page
	 *
	 * @return array
	 */
	private function buildElements( $terms, $definition, $link, $style, $page ): array {
		$ret = [];

		foreach ( $terms as $term ) {
			$ret[] = [
				Element::ELEMENT_TERM => $term,
				Element::ELEMENT_DEFINITION => $definition,
				Element::ELEMENT_LINK => $link,
				Element::ELEMENT_STYLE => $style,
				Element::ELEMENT_SOURCE => $page
			];
		}

		return $ret;
	}

	/**
	 * Whether the wiki has any glossary term at all. Without one, the term property has no
	 * entity id in the SQLStore and every batch query would return nothing, while each still
	 * costs several database queries (property id lookup, hierarchy lookup, temporary tables).
	 * Other stores have no cheap check, so they keep querying.
	 *
	 * @return bool
	 */
	private function hasGlossaryTerms(): bool {
		if ( $this->hasGlossaryTerms === null ) {
			$this->hasGlossaryTerms = true;

			if ( method_exists( $this->store, 'getObjectIds' ) ) {
				$termProperty = new Property( PropertyRegistrationHelper::SG_TERM );
				$this->hasGlossaryTerms = $this->store->getObjectIds()->getSMWPropertyID( $termProperty ) !== 0;
			}
		}

		return $this->hasGlossaryTerms;
	}

	/**
	 * Build a query to get the glossary elements
	 *
	 * @param array $searchTerms
	 *
	 * @return Query
	 */
	private function buildQuery( array $searchTerms = [] ) {
		$dataValueFactory = DataValueFactory::getInstance();
		$descriptionFactory = new DescriptionFactory();

		// build term data item and data value for later use
		$this->mDiTerm = new Property( PropertyRegistrationHelper::SG_TERM );
		$this->mDvTerm = $dataValueFactory->newDataValueByType( '_txt' );
		$this->mDvTerm->setProperty( $this->mDiTerm );

		$valueDescriptions = [];
		foreach ( $searchTerms as $searchTerm ) {
			$valueDescriptions[] = $descriptionFactory->newSomeProperty(
				$this->mDiTerm,
				$descriptionFactory->newValueDescription(
					new Blob( '*' . $searchTerm . '*' ),
					null,
					SMW_CMP_LIKE
				)
			);
		}

		$pvTerm = $dataValueFactory->newDataValueByType( '__pro' );
		$pvTerm->setDataItem( $this->mDiTerm );
		$prTerm = new PrintRequest( PrintRequest::PRINT_PROP, null, $pvTerm );

		// build definition data item and data value for later use
		$this->mDiDefinition = new Property( PropertyRegistrationHelper::SG_DEFINITION );
		$this->mDvDefinition = $dataValueFactory->newDataValueByType( '_txt' );
		$this->mDvDefinition->setProperty( $this->mDiDefinition );

		$pvDefinition = $dataValueFactory->newDataValueByType( '__pro' );
		$pvDefinition->setDataItem( $this->mDiDefinition );
		$prDefinition = new PrintRequest( PrintRequest::PRINT_PROP, null, $pvDefinition );

		// build link data item and data value for later use
		$this->mDiLink = new Property( PropertyRegistrationHelper::SG_LINK );
		$this->mDvLink = $dataValueFactory->newDataValueByType( '_txt' );
		$this->mDvLink->setProperty( $this->mDiLink );

		$pvLink = $dataValueFactory->newDataValueByType( '__pro' );
		$pvLink->setDataItem( $this->mDiLink );
		$prLink = new PrintRequest( PrintRequest::PRINT_PROP, null, $pvLink );

		// build style data item and data value for later use
		$this->mDiStyle = new Property( PropertyRegistrationHelper::SG_STYLE );
		$this->mDvStyle = $dataValueFactory->newDataValueByType( '_txt' );
		$this->mDvStyle->setProperty( $this->mDiStyle );

		$pvStyle = $dataValueFactory->newDataValueByType( '__pro' );
		$pvStyle->setDataItem( $this->mDiStyle );
		$prStyle = new PrintRequest( PrintRequest::PRINT_PROP, null, $pvStyle );

		// Create query
		$desc = count( $searchTerms ) === 0
			? new SomeProperty( new Property( '___glt' ), new ThingDescription() )
			: $descriptionFactory->newDisjunction( $valueDescriptions );
		$desc->addPrintRequest( $prTerm );
		$desc->addPrintRequest( $prDefinition );
		$desc->addPrintRequest( $prLink );
		$desc->addPrintRequest( $prStyle );

		$query = new Query( $desc, false, false );
		$query->sort = true;
		$query->sortkeys['___glt'] = 'ASC';

		$query->setOption( Query::PROC_CONTEXT, 'SG.ElementsCacheBuilder' );

		return $query;
	}

	/**
	 * Retrieve the definition value from the page
	 *
	 * @param WikiPage $page
	 *
	 * @return string|null
	 */
	private function getDefinitionValue( WikiPage $page ): ?string {
		$definition = null;

		$definitions = $this->store->getPropertyValues( $page, $this->mDiDefinition );

		if ( !empty( $definitions ) ) {
			$this->mDvDefinition->setDataItem( $definitions[0] );
			$definition = trim( $this->mDvDefinition->getShortWikiText() );
		}

		return $definition;
	}

	/**
	 * Retrieve the link value from the page
	 *
	 * @param WikiPage $page
	 *
	 * @return string|null
	 */
	private function getLinkValue( WikiPage $page ): ?string {
		$link = null;

		$links = $this->store->getPropertyValues( $page, $this->mDiLink );

		if ( !empty( $links ) ) {
			$this->mDvLink->setDataItem( $links[0] );
			$link = trim( $this->mDvLink->getShortWikiText() );
		}

		return $link;
	}

	/**
	 * Retrieve the style value from the page
	 *
	 * @param WikiPage $page
	 *
	 * @return string|null
	 */
	private function getStyleValue( WikiPage $page ) {
		$style = null;

		$styles = $this->store->getPropertyValues( $page, $this->mDiStyle );

		if ( !empty( $styles ) ) {
			$this->mDvStyle->setDataItem( $styles[0] );
			$style = trim( $this->mDvStyle->getShortWikiText() );
		}

		return $style;
	}

	/**
	 * Retrieve the terms from the page
	 *
	 * @param WikiPage $page
	 *
	 * @return array
	 */
	private function getTerms( WikiPage $page ) {
		$collectedTerms = [];

		$terms = $this->store->getPropertyValues( $page, $this->mDiTerm );

		if ( $terms !== [] ) {
			foreach ( $terms as $term ) {
				$this->mDvTerm->setDataItem( $term );
				$collectedTerms[] = trim( $this->mDvTerm->getShortWikiText() );
			}
		}

		return $collectedTerms;
	}

}
