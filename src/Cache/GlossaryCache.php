<?php

namespace SG\Cache;

use MediaWiki\MediaWikiServices;
use SMW\DataItems\WikiPage;
use Wikimedia\ObjectCache\BagOStuff;

/**
 * @ingroup SG
 * @ingroup SemanticGlossary
 *
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author mwjames
 */
class GlossaryCache {

	/**
	 * @var BagOStuff|null
	 */
	private ?BagOStuff $cache = null;

	/**
	 * @since 1.1
	 *
	 * @param BagOStuff|null $cache
	 */
	public function __construct( ?BagOStuff $cache = null ) {
		$this->cache = $cache;
	}

	/**
	 * @since 1.0
	 *
	 * @return BagOStuff
	 */
	public function getCache() {
		if ( $this->cache === null ) {
			$this->cache = MediaWikiServices::getInstance()
				->getObjectCacheFactory()
				->getInstance( self::getCacheType() );
		}

		return $this->cache;
	}

	/**
	 * @since 1.0
	 *
	 * @param WikiPage $subject
	 *
	 * @return string
	 */
	public function getKeyForSubject( WikiPage $subject ) {
		return $this->getCache()->makeKey( 'ext', 'semanticglossary', $subject->getSerialization() );
	}

	/**
	 * @since 1.1
	 *
	 * @return string
	 */
	public function getKeyForLingo() {
		return $this->getCache()->makeKey( 'ext', 'lingo', 'lingotree' );
	}

	/**
	 * @since 1.0
	 *
	 * @return string
	 */
	public function getCacheType() {
		if ( isset( $GLOBALS['wgexLingoCacheType'] ) && $GLOBALS['wgexLingoCacheType'] !== null ) {
			return $GLOBALS['wgexLingoCacheType'];
		}

		return $GLOBALS['wgMainCacheType'];
	}

	/**
	 * The generation of everything that is derived from the terms of the glossary: the index of the
	 * terms and which pages define a term. It changes whenever the terms change, which makes
	 * everything derived from an earlier generation unreachable at once, and keeps a request that
	 * started before the change from storing its outdated result where a later request would find it.
	 *
	 * @since 7.0.2
	 *
	 * @return string
	 */
	public function getGeneration(): string {
		$cache = $this->getCache();
		$key = $cache->makeKey( 'ext', 'semanticglossary', 'generation' );

		$generation = $cache->get( $key );

		if ( !is_string( $generation ) || $generation === '' ) {
			$generation = $this->newGeneration();

			// If another request was faster, use its generation
			if ( !$cache->add( $key, $generation ) ) {
				$existing = $cache->get( $key );
				$generation = is_string( $existing ) && $existing !== '' ? $existing : $generation;
			}
		}

		return $generation;
	}

	/**
	 * Starts a new generation: the terms of the glossary have changed.
	 *
	 * @since 7.0.2
	 */
	public function touchTerms(): void {
		$cache = $this->getCache();

		$cache->set( $cache->makeKey( 'ext', 'semanticglossary', 'generation' ), $this->newGeneration() );
	}

	/**
	 * @since 7.0.2
	 *
	 * @param string $generation
	 *
	 * @return string
	 */
	public function getKeyForTermIndex( string $generation ): string {
		return $this->getCache()->makeKey( 'ext', 'semanticglossary', 'termindex', $generation );
	}

	/**
	 * @since 7.0.2
	 *
	 * @param string $generation
	 * @param string $term
	 *
	 * @return string
	 */
	public function getKeyForTerm( string $generation, string $term ): string {
		return $this->getCache()->makeKey( 'ext', 'semanticglossary', 'term', $generation, md5( $term ) );
	}

	private function newGeneration(): string {
		return bin2hex( random_bytes( 8 ) );
	}

}
