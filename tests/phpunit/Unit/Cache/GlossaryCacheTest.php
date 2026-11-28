<?php

namespace SG\Tests\Cache;

use HashBagOStuff;
use SG\Cache\GlossaryCache;
use SMW\DataItems\WikiPage;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\ObjectCache\EmptyBagOStuff;

/**
 * @covers \SG\Cache\GlossaryCache
 *
 * @ingroup Test
 *
 * @group SG
 * @group SGExtension
 * @group extension-semantic-glossary
 *
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author mwjames
 */
class GlossaryCacheTest extends \PHPUnit\Framework\TestCase {

	public function testGetDefaultCache() {
		$instance = new GlossaryCache();

		$this->assertInstanceOf(
			BagOStuff::class,
			$instance->getCache()
		);
	}

	public function testGetCacheType() {
		$instance = new GlossaryCache();

		$this->assertIsInt(
			$instance->getCacheType()
		);
	}

	public function testGetCacheTypeRespectsLingoCacheType() {
		$instance = new GlossaryCache();

		$previousLingo = $GLOBALS['wgexLingoCacheType'] ?? null;
		$previousMain = $GLOBALS['wgMainCacheType'];

		// Pick a Lingo cache type distinct from the main cache type so the
		// assertion fails if the (formerly mistyped) override is ignored and
		// the main cache type is returned instead.
		$GLOBALS['wgexLingoCacheType'] = CACHE_DB;
		$GLOBALS['wgMainCacheType'] = CACHE_NONE;

		try {
			$this->assertSame(
				CACHE_DB,
				$instance->getCacheType()
			);
		} finally {
			$GLOBALS['wgexLingoCacheType'] = $previousLingo;
			$GLOBALS['wgMainCacheType'] = $previousMain;
		}
	}

	public function testGetKeys() {
		$instance = new GlossaryCache();

		$subject = $this->getMockBuilder( WikiPage::class )
			->disableOriginalConstructor()
			->getMock();

		$subject->expects( $this->once() )
			->method( 'getSerialization' )
			->willReturn( 'Foo' );

		$this->assertIsString(
			$instance->getKeyForSubject( $subject )
		);

		$this->assertIsString(
			$instance->getKeyForLingo()
		);
	}

	public function testGenerationStaysTheSameUntilTheTermsAreTouched() {
		$instance = new GlossaryCache( new HashBagOStuff() );

		$generation = $instance->getGeneration();

		$this->assertNotSame( '', $generation );
		$this->assertSame( $generation, $instance->getGeneration() );
		$this->assertSame( $generation, ( new GlossaryCache( $instance->getCache() ) )->getGeneration() );
	}

	public function testTouchingTheTermsStartsANewGenerationForEveryone() {
		$cache = new HashBagOStuff();
		$reader = new GlossaryCache( $cache );
		$generation = $reader->getGeneration();

		( new GlossaryCache( $cache ) )->touchTerms();

		$this->assertNotSame( $generation, $reader->getGeneration() );
	}

	public function testKeysOfTheTermIndexDependOnTheGeneration() {
		$instance = new GlossaryCache( new HashBagOStuff() );

		$before = [
			$instance->getKeyForTermIndex( $instance->getGeneration() ),
			$instance->getKeyForTerm( $instance->getGeneration(), 'Quasar' ),
		];

		$instance->touchTerms();

		$after = [
			$instance->getKeyForTermIndex( $instance->getGeneration() ),
			$instance->getKeyForTerm( $instance->getGeneration(), 'Quasar' ),
		];

		$this->assertNotSame( $before[0], $after[0] );
		$this->assertNotSame( $before[1], $after[1] );
		$this->assertNotSame( $after[0], $after[1] );
	}

	public function testKeysOfDifferentTermsDiffer() {
		$instance = new GlossaryCache( new HashBagOStuff() );
		$generation = $instance->getGeneration();

		$this->assertNotSame(
			$instance->getKeyForTerm( $generation, 'Quasar' ),
			$instance->getKeyForTerm( $generation, 'quasar' )
		);
		$this->assertSame(
			$instance->getKeyForTerm( $generation, 'Quasar' ),
			$instance->getKeyForTerm( $generation, 'Quasar' )
		);
	}

	public function testWorksWithoutACacheBackend() {
		$instance = new GlossaryCache( new EmptyBagOStuff() );

		$this->assertIsString( $instance->getGeneration() );

		$instance->touchTerms();

		$this->assertIsString( $instance->getKeyForTerm( $instance->getGeneration(), 'Quasar' ) );
	}

}
