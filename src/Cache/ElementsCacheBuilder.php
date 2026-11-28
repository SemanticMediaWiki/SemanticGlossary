<?php

namespace SG\Cache;

use Lingo\Element;
use SG\PropertyRegistrationHelper;
use SMW\DataItems\Property;
use SMW\DataItems\WikiPage;
use SMW\DataValueFactory;
use SMW\DataValues\DataValue;
use SMW\SQLStore\SQLStore;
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
	 * @var TermIndex
	 */
	private $termIndex;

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
		$this->termIndex = new TermIndex( $store, $glossaryCache );
	}

	/**
	 * Returns the Lingo elements of the glossary entries whose terms can occur in a text with the
	 * given words (the search terms Lingo passes).
	 *
	 * A term can only occur in the text if its first word is one of the words of the text, which is
	 * how Lingo finds terms. So the terms of the glossary are read with a single call, the ones
	 * starting with a word of the text are selected, and only for these the glossary pages are looked
	 * up. This does not depend on the number of words of the text, on the size of the glossary or on
	 * the limits of Semantic MediaWiki's query engine.
	 *
	 * Every call is a run of its own: neither the terms found by an earlier call nor anything else is
	 * remembered, so the same search terms deliver the same elements again.
	 *
	 * @param array $searchTerms
	 * @return array
	 * @since 1.1
	 */
	public function getElements( array $searchTerms = [] ) {
		if ( $searchTerms === [] || !$this->hasGlossaryTerms() ) {
			return [];
		}

		$this->initProperties();

		$ret = [];
		$registeredTerms = [];

		foreach ( $this->getElementsOfPages( $this->termIndex->findSubjects( $searchTerms ) ) as $elements ) {
			foreach ( $elements as $element ) {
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

		return $ret;
	}

	/**
	 * The elements of glossary pages, from the cache if possible. They are cached under the key of
	 * the page, which is the key the cache invalidation deletes, and are cached as they are defined by
	 * the page, independent of any other page.
	 *
	 * @param WikiPage[] $pages
	 * @return array[] The elements of each page, in the order of the pages
	 */
	private function getElementsOfPages( array $pages ): array {
		if ( $pages === [] ) {
			return [];
		}

		$cache = $this->glossaryCache->getCache();
		$keys = [];

		foreach ( $pages as $i => $page ) {
			$keys[$i] = $this->glossaryCache->getKeyForSubject( $page );
		}

		$cached = $cache->getMulti( array_values( $keys ) );
		$elementsOfPages = [];

		foreach ( $pages as $i => $page ) {
			$elements = $cached[ $keys[$i] ] ?? false;

			if ( $elements === false || $elements === null ) {
				wfDebug( "Cache miss: Glossary entry {$keys[$i]} not found in cache.\n" );

				$elements = $this->buildElements(
					$this->getTerms( $page ),
					$this->getDefinitionValue( $page ),
					$this->getLinkValue( $page ),
					$this->getStyleValue( $page ),
					$page
				);

				$cache->set( $keys[$i], $elements );
			}

			$elementsOfPages[] = $elements;
		}

		return $elementsOfPages;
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

			if ( $this->store instanceof SQLStore ) {
				$termProperty = new Property( PropertyRegistrationHelper::SG_TERM );
				$this->hasGlossaryTerms = $this->store->getObjectIds()->getSMWPropertyID( $termProperty ) !== 0;
			}
		}

		return $this->hasGlossaryTerms;
	}

	/**
	 * Prepares the data items and data values of the glossary properties
	 */
	private function initProperties(): void {
		if ( $this->mDiTerm !== null ) {
			return;
		}

		$dataValueFactory = DataValueFactory::getInstance();

		foreach ( [
			'Term' => PropertyRegistrationHelper::SG_TERM,
			'Definition' => PropertyRegistrationHelper::SG_DEFINITION,
			'Link' => PropertyRegistrationHelper::SG_LINK,
			'Style' => PropertyRegistrationHelper::SG_STYLE,
		] as $name => $propertyKey ) {
			$property = new Property( $propertyKey );
			$dataValue = $dataValueFactory->newDataValueByType( '_txt' );
			$dataValue->setProperty( $property );

			$this->{"mDi$name"} = $property;
			$this->{"mDv$name"} = $dataValue;
		}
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

		if ( $definitions !== [] ) {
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

		if ( $links !== [] ) {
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

		if ( $styles !== [] ) {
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
