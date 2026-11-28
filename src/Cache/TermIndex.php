<?php

namespace SG\Cache;

use Lingo\LingoParser;
use SG\PropertyRegistrationHelper;
use SMW\DataItems\Blob;
use SMW\DataItems\Property;
use SMW\DataItems\WikiPage;
use SMW\DataValueFactory;
use SMW\DataValues\DataValue;
use SMW\Store;

/**
 * Finds the glossary pages that can be relevant for a text: those with a term that starts with one
 * of the words of the text.
 *
 * Lingo finds a term in a text only if the first word of the term is a word of the text, so this
 * never leaves out a page that Lingo would use. The terms of the glossary are read with a single
 * call and kept as an index by their first word, and which pages define a term is remembered per
 * term, both in the glossary cache and valid for one generation of the terms. Without a cache they
 * are read again for every text, which is slower but not different.
 *
 * @ingroup SG
 * @ingroup SemanticGlossary
 *
 * @license GPL-2.0-or-later
 * @since 7.1.0
 */
class TermIndex {

	/**
	 * How Lingo splits text and terms into the words it compares; used if Lingo does not tell.
	 */
	private const LEXEME_REGEX = '/[\p{L}\p{N}]+|[^\p{L}\p{N}]/u';

	/**
	 * A safety net only: the generation takes care of changes.
	 */
	private const LIFETIME = 86400;

	private Store $store;

	private GlossaryCache $glossaryCache;

	private ?Property $termProperty = null;

	private ?DataValue $termValue = null;

	/**
	 * @var array<string,array<string,string[]>> The index by generation
	 */
	private array $indexes = [];

	public function __construct( Store $store, GlossaryCache $glossaryCache ) {
		$this->store = $store;
		$this->glossaryCache = $glossaryCache;
	}

	/**
	 * @param string[] $words The words of the text
	 *
	 * @return WikiPage[] The pages defining a term that starts with one of the words, in the order of
	 *  their terms. The words are compared independent of case, which may find more than Lingo
	 *  would use, but never less.
	 */
	public function findSubjects( array $words ): array {
		if ( $words === [] ) {
			return [];
		}

		$generation = $this->glossaryCache->getGeneration();

		return $this->findSubjectsOfTerms( $generation, $this->findTerms( $this->getIndex( $generation ), $words ) );
	}

	/**
	 * @param array<string,string[]> $index
	 * @param string[] $words
	 *
	 * @return string[]
	 */
	private function findTerms( array $index, array $words ): array {
		$terms = [];

		foreach ( $words as $word ) {
			$firstWord = mb_strtolower( (string)$word );

			if ( isset( $index[$firstWord] ) ) {
				$terms[] = $index[$firstWord];
			}
		}

		$terms = $terms === [] ? [] : array_unique( array_merge( ...$terms ) );
		sort( $terms, SORT_STRING );

		return $terms;
	}

	/**
	 * @param string $generation
	 *
	 * @return array<string,string[]> The terms as stored, by their first word in lower case
	 */
	private function getIndex( string $generation ): array {
		if ( isset( $this->indexes[$generation] ) ) {
			return $this->indexes[$generation];
		}

		$cache = $this->glossaryCache->getCache();
		$key = $this->glossaryCache->getKeyForTermIndex( $generation );
		$index = $cache->get( $key );

		if ( !is_array( $index ) ) {
			$index = $this->buildIndex();
			$cache->set( $key, $index, self::LIFETIME );
		}

		$this->indexes = [ $generation => $index ];

		return $index;
	}

	/**
	 * @return array<string,string[]>
	 */
	private function buildIndex(): array {
		$this->initTermProperty();

		$regex = LingoParser::getInstance()->regex ?: self::LEXEME_REGEX;
		$index = [];

		foreach ( $this->store->getPropertyValues( null, $this->termProperty ) as $value ) {
			$this->termValue->setDataItem( $value );

			if ( preg_match( $regex, trim( $this->termValue->getShortWikiText() ), $firstWord ) === 1 ) {
				$index[ mb_strtolower( $firstWord[0] ) ][] = $value->getString();
			}
		}

		return $index;
	}

	/**
	 * @param string $generation
	 * @param string[] $terms
	 *
	 * @return WikiPage[]
	 */
	private function findSubjectsOfTerms( string $generation, array $terms ): array {
		if ( $terms === [] ) {
			return [];
		}

		$this->initTermProperty();

		$cache = $this->glossaryCache->getCache();
		$keys = [];

		foreach ( $terms as $term ) {
			$keys[$term] = $this->glossaryCache->getKeyForTerm( $generation, $term );
		}

		$cached = $cache->getMulti( array_values( $keys ) );
		$subjects = [];

		foreach ( $keys as $term => $key ) {
			$termSubjects = $cached[$key] ?? false;

			if ( !is_array( $termSubjects ) ) {
				$termSubjects = [];
				$definingSubjects = $this->store->getPropertySubjects( $this->termProperty, new Blob( (string)$term ) );

				foreach ( $definingSubjects as $subject ) {
					$termSubjects[] = $subject;
				}

				$cache->set( $key, $termSubjects, self::LIFETIME );
			}

			foreach ( $termSubjects as $subject ) {
				$subjects[ $subject->getHash() ] = $subject;
			}
		}

		return array_values( $subjects );
	}

	private function initTermProperty(): void {
		if ( $this->termProperty === null ) {
			$this->termProperty = new Property( PropertyRegistrationHelper::SG_TERM );
			$this->termValue = DataValueFactory::getInstance()->newDataValueByType( '_txt' );
			$this->termValue->setProperty( $this->termProperty );
		}
	}

}
