<?php

declare( strict_types=1 );

namespace SG\Tests\Cache;

use HashBagOStuff;
use MediaWiki\Title\Title;
use PHPUnit\Framework\TestCase;
use SG\Cache\GlossaryCache;
use SG\Cache\TermIndex;
use SMW\DataItems\Blob;
use SMW\DataItems\WikiPage;
use SMW\Store;
use stdClass;
use Wikimedia\ObjectCache\EmptyBagOStuff;

/**
 * @covers \SG\Cache\TermIndex
 *
 * @group SG
 * @group SGExtension
 * @group extension-semantic-glossary
 *
 * @license GPL-2.0-or-later
 */
class TermIndexTest extends TestCase {

	public function testFindsTheSubjectsOfTermsStartingWithAWordOfTheText() {
		$index = $this->newIndex( new GlossaryCache( new HashBagOStuff() ), [
			'Quasar' => [ 'Entry-Quasar' ],
			'Workflow Schema' => [ 'Entry-Workflow' ],
			'Pulsar' => [ 'Entry-Pulsar' ],
		] );

		$this->assertSame(
			[ 'Entry-Quasar', 'Entry-Workflow' ],
			$this->dbKeys( $index->findSubjects( [ 'The', 'quasar', 'and', 'WORKFLOW' ] ) )
		);
	}

	public function testFindsNothingForWordsThatStartNoTerm() {
		$index = $this->newIndex( new GlossaryCache( new HashBagOStuff() ), [ 'Workflow Schema' => [ 'Entry' ] ] );

		$this->assertSame( [], $index->findSubjects( [ 'Schema', 'Work', 'flow' ] ) );
	}

	public function testFindsAllSubjectsOfATermAndEachOnlyOnce() {
		$index = $this->newIndex( new GlossaryCache( new HashBagOStuff() ), [
			'Shared' => [ 'Entry-A', 'Entry-B' ],
			'Shared thing' => [ 'Entry-B', 'Entry-C' ],
		] );

		$this->assertSame( [ 'Entry-A', 'Entry-B', 'Entry-C' ], $this->dbKeys( $index->findSubjects( [ 'Shared' ] ) ) );
	}

	public function testReadsTheTermsOnlyOnceForSeveralTexts() {
		$counter = $this->newCounter();
		$index = $this->newIndex( new GlossaryCache( new HashBagOStuff() ), [ 'Quasar' => [ 'Entry' ] ], $counter );

		$index->findSubjects( [ 'Quasar' ] );
		$index->findSubjects( [ 'Nothing' ] );
		$index->findSubjects( [ 'Quasar', 'again' ] );

		$this->assertSame( 1, $counter->termReads );
	}

	public function testALaterRequestNeedsNeitherTheTermsNorTheirSubjectsFromTheStore() {
		$cache = new GlossaryCache( new HashBagOStuff() );
		$glossary = [ 'Quasar' => [ 'Entry-Quasar' ], 'Pulsar' => [ 'Entry-Pulsar' ] ];

		$expected = $this->dbKeys( $this->newIndex( $cache, $glossary )->findSubjects( [ 'Quasar', 'Pulsar' ] ) );

		$counter = $this->newCounter();
		$later = $this->newIndex( new GlossaryCache( $cache->getCache() ), $glossary, $counter );

		$this->assertSame( $expected, $this->dbKeys( $later->findSubjects( [ 'Quasar', 'Pulsar' ] ) ) );
		$this->assertSame( 0, $counter->termReads );
		$this->assertSame( 0, $counter->subjectLookups );
	}

	public function testLooksUpSubjectsOnlyForTheTermsOfTheText() {
		$counter = $this->newCounter();
		$glossary = [];

		for ( $i = 0; $i < 100; $i++ ) {
			$glossary["Term$i"] = [ "Entry$i" ];
		}

		$index = $this->newIndex( new GlossaryCache( new HashBagOStuff() ), $glossary, $counter );

		$this->assertCount( 2, $index->findSubjects( [ 'Term3', 'Term77', 'Term100', 'other' ] ) );
		$this->assertSame( 2, $counter->subjectLookups );
	}

	public function testTouchingTheTermsMakesTheNextRequestReadThemAgain() {
		$cache = new GlossaryCache( new HashBagOStuff() );
		$glossary = [ 'Quasar' => [ 'Entry' ] ];
		$this->newIndex( $cache, $glossary )->findSubjects( [ 'Quasar' ] );

		$cache->touchTerms();

		$counter = $this->newCounter();
		$subjects = $this->newIndex( new GlossaryCache( $cache->getCache() ), $glossary, $counter )
			->findSubjects( [ 'Quasar' ] );

		$this->assertCount( 1, $subjects );
		$this->assertSame( 1, $counter->termReads );
		$this->assertSame( 1, $counter->subjectLookups );
	}

	public function testSeesATermAddedAfterTheIndexWasCached() {
		$cache = new GlossaryCache( new HashBagOStuff() );
		$this->newIndex( $cache, [ 'Quasar' => [ 'Entry-Quasar' ] ] )->findSubjects( [ 'Quasar', 'Pulsar' ] );

		$cache->touchTerms();

		$index = $this->newIndex( $cache, [ 'Quasar' => [ 'Entry-Quasar' ], 'Pulsar' => [ 'Entry-Pulsar' ] ] );

		$subjects = $index->findSubjects( [ 'Quasar', 'Pulsar' ] );

		$this->assertSame( [ 'Entry-Pulsar', 'Entry-Quasar' ], $this->dbKeys( $subjects ) );
	}

	public function testDoesNotSeeATermRemovedAfterTheTouch() {
		$cache = new GlossaryCache( new HashBagOStuff() );
		$this->newIndex( $cache, [ 'Quasar' => [ 'Entry-Quasar' ] ] )->findSubjects( [ 'Quasar' ] );

		$cache->touchTerms();

		$this->assertSame( [], $this->newIndex( $cache, [] )->findSubjects( [ 'Quasar' ] ) );
	}

	public function testWorksWithoutACacheBackend() {
		$counter = $this->newCounter();
		$index = $this->newIndex( new GlossaryCache( new EmptyBagOStuff() ), [ 'Quasar' => [ 'Entry' ] ], $counter );

		$first = $index->findSubjects( [ 'Quasar' ] );
		$second = $index->findSubjects( [ 'Quasar' ] );

		$this->assertCount( 1, $first );
		$this->assertCount( 1, $second );
	}

	public function testFindsNothingWithoutWords() {
		$counter = $this->newCounter();
		$index = $this->newIndex( new GlossaryCache( new HashBagOStuff() ), [ 'Quasar' => [ 'Entry' ] ], $counter );

		$this->assertSame( [], $index->findSubjects( [] ) );
		$this->assertSame( 0, $counter->termReads );
	}

	/**
	 * @param WikiPage[] $subjects
	 * @return string[]
	 */
	private function dbKeys( array $subjects ): array {
		$keys = array_map( static fn ( WikiPage $subject ) => $subject->getDBkey(), $subjects );
		sort( $keys );

		return $keys;
	}

	private function newCounter(): stdClass {
		return (object)[ 'termReads' => 0, 'subjectLookups' => 0 ];
	}

	/**
	 * @param GlossaryCache $cache
	 * @param array<string,string[]> $glossary The titles of the pages defining a term, by term
	 * @param stdClass|null $counter Counts the calls to the store
	 * @return TermIndex
	 */
	private function newIndex( GlossaryCache $cache, array $glossary, ?stdClass $counter = null ): TermIndex {
		$counter ??= $this->newCounter();

		$store = $this->getMockBuilder( Store::class )
			->disableOriginalConstructor()
			->getMockForAbstractClass();

		$store->method( 'getPropertyValues' )->willReturnCallback(
			static function ( $subject ) use ( $glossary, $counter ) {
				$counter->termReads++;

				return array_map( static fn ( $term ) => new Blob( (string)$term ), array_keys( $glossary ) );
			}
		);

		$store->method( 'getPropertySubjects' )->willReturnCallback(
			static function ( $property, $value ) use ( $glossary, $counter ) {
				$counter->subjectLookups++;

				return array_map(
					static fn ( $title ) => WikiPage::newFromTitle( Title::newFromText( $title ) ),
					$glossary[ $value->getString() ] ?? []
				);
			}
		);

		return new TermIndex( $store, $cache );
	}

}
