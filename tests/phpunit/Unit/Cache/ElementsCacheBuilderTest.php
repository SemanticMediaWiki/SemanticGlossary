<?php

namespace SG\Tests\Cache;

use HashBagOStuff;
use Lingo\Element;
use MediaWiki\Title\Title;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use SG\Cache\ElementsCacheBuilder;
use SG\Cache\GlossaryCache;
use SG\PropertyRegistrationHelper;
use SMW\DataItems\Blob;
use SMW\DataItems\WikiPage;
use SMW\SQLStore\SQLStore;
use SMW\Store;
use stdClass;

/**
 * @covers \SG\Cache\ElementsCacheBuilder
 *
 * @group SG
 * @group SGExtension
 * @group extension-semantic-glossary
 *
 * @license GPL-2.0-or-later
 * @since 1.1
 *
 * @author mwjames
 * @author Youri van den Bogert <yvdbogert@archixl.nl>
 */
class ElementsCacheBuilderTest extends TestCase {

	private GlossaryCache $glossaryCache;

	protected function setUp(): void {
		parent::setUp();

		$this->glossaryCache = new GlossaryCache( new HashBagOStuff() );
	}

	public function testConstructorCreatesValidInstance() {
		$this->assertInstanceOf(
			ElementsCacheBuilder::class,
			$this->newBuilder( [] )
		);
	}

	public function testReturnsTheElementsOfAMatchingTerm() {
		$builder = $this->newBuilder( [
			$this->entry( 'Quasar', [ 'Quasar' ], 'A bright object', 'https://example.org/q', 'fancy' ),
			$this->entry( 'Pulsar', [ 'Pulsar' ], 'A spinning star' ),
		] );

		$results = $builder->getElements( [ 'The', 'Quasar', 'is', 'far' ] );

		$this->assertCount( 1, $results );
		$this->assertLingoElement( 'Quasar', 'A bright object', 'https://example.org/q', 'fancy', $results[0] );
	}

	public function testFindsTermsIndependentOfCase() {
		$builder = $this->newBuilder( [ $this->entry( 'Quasar', [ 'Quasar' ], 'A bright object' ) ] );

		// Lingo decides about the exact match; the selection must never be narrower than that
		$this->assertCount( 1, $builder->getElements( [ 'quasar' ] ) );
		$this->assertCount( 1, $builder->getElements( [ 'QUASAR' ] ) );
	}

	public function testFindsATermWithSeveralWordsByItsFirstWord() {
		$builder = $this->newBuilder( [ $this->entry( 'Workflow', [ 'Workflow Schema' ], 'A schema' ) ] );

		$results = $builder->getElements( [ 'Workflow' ] );

		$this->assertCount( 1, $results );
		$this->assertSame( 'Workflow Schema', $results[0][ Element::ELEMENT_TERM ] );
	}

	public function testDoesNotFindATermWhoseFirstWordIsNotOnThePage() {
		$builder = $this->newBuilder( [ $this->entry( 'Workflow', [ 'Workflow Schema' ], 'A schema' ) ] );

		$this->assertSame( [], $builder->getElements( [ 'Schema', 'Work', 'flow' ] ) );
	}

	/**
	 * @dataProvider provideTermsOfAnyKind
	 */
	public function testFindsTermsOfAnyKind( string $term, string $firstWordOnThePage ) {
		$builder = $this->newBuilder( [ $this->entry( 'Entry', [ $term ], 'A definition' ) ] );

		$results = $builder->getElements( [ $firstWordOnThePage ] );

		$this->assertCount( 1, $results );
		$this->assertSame( $term, $results[0][ Element::ELEMENT_TERM ] );
	}

	public static function provideTermsOfAnyKind() {
		return [
			'one character' => [ 'Q', 'Q' ],
			'two characters' => [ 'UK', 'UK' ],
			'with digits' => [ 'Windows 11', 'Windows' ],
			'with punctuation' => [ 'C++', 'C' ],
			'starting with a symbol' => [ '(S)', '(' ],
			'cyrillic' => [ 'Глоссарий', 'Глоссарий' ],
			'cjk' => [ '用語', '用語' ],
			'with accents' => [ 'Éclair au café', 'Éclair' ],
		];
	}

	public function testTrimsTheTerm() {
		$builder = $this->newBuilder( [ $this->entry( 'Padded', [ '  Padded term ' ], 'A definition' ) ] );

		$results = $builder->getElements( [ 'Padded' ] );

		$this->assertCount( 1, $results );
		$this->assertSame( 'Padded term', $results[0][ Element::ELEMENT_TERM ] );
	}

	public function testIgnoresEmptyTerms() {
		$builder = $this->newBuilder( [ $this->entry( 'Empty', [ '' ], 'A definition' ) ] );

		$this->assertSame( [], $builder->getElements( [ 'Empty', '' ] ) );
	}

	public function testReturnsNothingWithoutSearchTermsAndDoesNotAskTheStore() {
		$counter = $this->newCounter();
		$builder = $this->newBuilder( [ $this->entry( 'Quasar', [ 'Quasar' ], 'A bright object' ) ], $counter );

		$this->assertSame( [], $builder->getElements( [] ) );
		$this->assertSame( 0, $counter->allTermsReads );
	}

	public function testSkipsTheStoreWhenTermPropertyHasNoId() {
		$store = $this->createStoreWithTermPropertyId( 0 );
		$store->expects( $this->never() )->method( 'getPropertyValues' );
		$store->expects( $this->never() )->method( 'getPropertySubjects' );

		$builder = new ElementsCacheBuilder( $store, $this->glossaryCache );

		$this->assertSame(
			[],
			$builder->getElements( [ 'Some', 'words' ] ),
			'Should not query the store when the wiki has no glossary terms'
		);
	}

	public function testReadsAllTermsOnceAndLooksUpOnlyTheMatchingOnes() {
		$entries = [];

		for ( $i = 0; $i < 200; $i++ ) {
			$entries[] = $this->entry( "Entry$i", [ "Term$i" ], "Definition $i" );
		}

		$counter = $this->newCounter();
		$builder = $this->newBuilder( $entries, $counter );

		$searchTerms = [ 'Term7', 'Term42', 'Term199', 'Unknown' ];

		for ( $i = 0; $i < 3000; $i++ ) {
			$searchTerms[] = "filler$i";
		}

		$this->assertCount( 3, $builder->getElements( $searchTerms ) );
		$this->assertSame( 1, $counter->allTermsReads, 'The terms are read with one call, whatever their number' );
		$this->assertSame( 3, $counter->subjectLookups, 'Only the matching terms need their subjects' );
	}

	public function testDeliversTheDefinitionsOfAllPagesDefiningTheSameTerm() {
		$builder = $this->newBuilder( [
			$this->entry( 'First', [ 'Shared' ], 'The first definition' ),
			$this->entry( 'Second', [ 'Shared' ], 'The second definition' ),
		] );

		$definitions = array_map(
			static fn ( $element ) => $element[ Element::ELEMENT_DEFINITION ],
			$builder->getElements( [ 'Shared' ] )
		);

		sort( $definitions );

		$this->assertSame( [ 'The first definition', 'The second definition' ], $definitions );
	}

	public function testDeliversAnIdenticalDefinitionOnce() {
		$builder = $this->newBuilder( [
			$this->entry( 'First', [ 'Shared' ], 'The same definition' ),
			$this->entry( 'Second', [ 'Shared' ], 'The same definition' ),
		] );

		$this->assertCount( 1, $builder->getElements( [ 'Shared' ] ) );
	}

	public function testDeliversAllTermsOfAPage() {
		$builder = $this->newBuilder( [ $this->entry( 'Entry', [ 'Alpha', 'Beta' ], 'Two terms, one definition' ) ] );

		$terms = array_map(
			static fn ( $element ) => $element[ Element::ELEMENT_TERM ],
			$builder->getElements( [ 'Alpha' ] )
		);

		sort( $terms );

		$this->assertSame( [ 'Alpha', 'Beta' ], $terms, 'The page is found by Alpha and delivers all of its terms' );
	}

	public function testDeliversTheElementsInTheOrderOfTheirTerms() {
		$builder = $this->newBuilder( [
			$this->entry( 'C', [ 'Charlie' ], 'c' ),
			$this->entry( 'A', [ 'Alpha' ], 'a' ),
			$this->entry( 'B', [ 'Bravo' ], 'b' ),
		] );

		$terms = array_map(
			static fn ( $element ) => $element[ Element::ELEMENT_TERM ],
			$builder->getElements( [ 'Charlie', 'Bravo', 'Alpha' ] )
		);

		$this->assertSame( [ 'Alpha', 'Bravo', 'Charlie' ], $terms );
	}

	public function testElementsAreServedFromTheCacheUnderTheKeyOfTheirSubject() {
		$entries = [ $this->entry( 'CachedPage', [ 'Cached' ], 'A definition' ) ];

		$first = $this->newBuilder( $entries );
		$expected = $first->getElements( [ 'Cached' ] );

		$this->assertCount( 1, $expected );
		$this->assertNotFalse(
			$this->glossaryCache->getCache()->get(
				$this->glossaryCache->getKeyForSubject( $this->newPage( 'CachedPage' ) )
			),
			'Elements have to be cached under the key that cache invalidation deletes'
		);

		// A later request must not have to read the values of the page again
		$counter = $this->newCounter();
		$second = $this->newBuilder( $entries, $counter );

		$this->assertEquals( $expected, $second->getElements( [ 'Cached' ] ) );
		$this->assertSame( 0, $counter->valueLookups, 'Values of a cached page must not be read again' );
	}

	public function testALaterRequestNeedsNothingFromTheStoreOnceTheGlossaryIsCached() {
		$entries = [
			$this->entry( 'First', [ 'Alpha' ], 'The first definition' ),
			$this->entry( 'Second', [ 'Beta' ], 'The second definition' ),
		];

		$expected = $this->newBuilder( $entries )->getElements( [ 'Alpha', 'Beta' ] );

		$counter = $this->newCounter();

		$this->assertEquals( $expected, $this->newBuilder( $entries, $counter )->getElements( [ 'Alpha', 'Beta' ] ) );
		$this->assertSame( 0, $counter->allTermsReads );
		$this->assertSame( 0, $counter->subjectLookups );
		$this->assertSame( 0, $counter->valueLookups );
	}

	public function testCacheInvalidationOfASubjectIsEffective() {
		$entries = [ $this->entry( 'InvalidatedPage', [ 'Invalidated' ], 'A definition' ) ];

		$this->newBuilder( $entries )->getElements( [ 'Invalidated' ] );

		$this->glossaryCache->getCache()->delete(
			$this->glossaryCache->getKeyForSubject( $this->newPage( 'InvalidatedPage' ) )
		);

		$counter = $this->newCounter();
		$this->newBuilder( $entries, $counter )->getElements( [ 'Invalidated' ] );

		$this->assertGreaterThan( 0, $counter->valueLookups, 'After the invalidation values are read again' );
	}

	public function testRepeatedCallsWithTheSameSearchTermsReturnTheSameElements() {
		$builder = $this->newBuilder( [ $this->entry( 'RepeatedPage', [ 'Repeated' ], 'A definition' ) ] );

		$first = $builder->getElements( [ 'Repeated' ] );
		$second = $builder->getElements( [ 'Repeated' ] );

		$this->assertCount( 1, $first );
		$this->assertEquals( $first, $second );
	}

	/**
	 * @param string $dbKey
	 * @param string[] $terms
	 * @param string $definition
	 * @param string|null $link
	 * @param string|null $style
	 * @return array
	 */
	private function entry(
		string $dbKey,
		array $terms,
		string $definition,
		?string $link = null,
		?string $style = null
	): array {
		return [
			'page' => $this->newPage( $dbKey ),
			PropertyRegistrationHelper::SG_TERM => $terms,
			PropertyRegistrationHelper::SG_DEFINITION => [ $definition ],
			PropertyRegistrationHelper::SG_LINK => $link === null ? [] : [ $link ],
			PropertyRegistrationHelper::SG_STYLE => $style === null ? [] : [ $style ],
		];
	}

	private function newPage( string $dbKey ): WikiPage {
		return WikiPage::newFromTitle( Title::newFromText( $dbKey ) );
	}

	private function newCounter(): stdClass {
		return (object)[ 'allTermsReads' => 0, 'subjectLookups' => 0, 'valueLookups' => 0 ];
	}

	/**
	 * @param array[] $entries Glossary pages as made by entry()
	 * @param stdClass|null $counter Counts the calls to the store
	 * @return ElementsCacheBuilder
	 */
	private function newBuilder( array $entries, ?stdClass $counter = null ): ElementsCacheBuilder {
		$counter ??= $this->newCounter();

		$store = $this->getMockBuilder( Store::class )
			->disableOriginalConstructor()
			->getMockForAbstractClass();

		$store->method( 'getPropertyValues' )->willReturnCallback(
			static function ( $subject, $property ) use ( $entries, $counter ) {
				$key = $property->getKey();

				if ( $subject === null ) {
					// All values of a property, without their subjects
					$counter->allTermsReads++;
					$values = [];

					foreach ( $entries as $entry ) {
						foreach ( $entry[$key] as $value ) {
							$values[$value] = new Blob( $value );
						}
					}

					return array_values( $values );
				}

				$counter->valueLookups++;

				foreach ( $entries as $entry ) {
					if ( $entry['page']->getHash() === $subject->getHash() ) {
						return array_map( static fn ( $value ) => new Blob( $value ), $entry[$key] );
					}
				}

				return [];
			}
		);

		$store->method( 'getPropertySubjects' )->willReturnCallback(
			static function ( $property, $value ) use ( $entries, $counter ) {
				$counter->subjectLookups++;
				$subjects = [];

				foreach ( $entries as $entry ) {
					// Compare the values as the store holds them
					$stored = array_map(
						static fn ( $v ) => ( new Blob( $v ) )->getString(),
						$entry[ $property->getKey() ]
					);

					if ( in_array( $value->getString(), $stored, true ) ) {
						$subjects[] = $entry['page'];
					}
				}

				return $subjects;
			}
		);

		return new ElementsCacheBuilder( $store, $this->glossaryCache );
	}

	/**
	 * @param int $termPropertyId
	 * @return Store&MockObject
	 */
	private function createStoreWithTermPropertyId( int $termPropertyId ) {
		$entityIdManager = $this->getMockBuilder( stdClass::class )
			->addMethods( [ 'getSMWPropertyID' ] )
			->getMock();
		$entityIdManager->expects( $this->once() )
			->method( 'getSMWPropertyID' )
			->willReturn( $termPropertyId );

		$store = $this->getMockBuilder( SQLStore::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'getObjectIds', 'getPropertyValues', 'getPropertySubjects' ] )
			->getMock();
		$store->method( 'getObjectIds' )
			->willReturn( $entityIdManager );

		return $store;
	}

	/**
	 * @param string $term
	 * @param string $definition
	 * @param string|null $link
	 * @param string|null $style
	 * @param array $result
	 */
	private function assertLingoElement( $term, $definition, $link, $style, array $result ) {
		$this->assertEquals( $term, $result[ Element::ELEMENT_TERM ] );
		$this->assertEquals( $definition, $result[ Element::ELEMENT_DEFINITION ] );
		$this->assertEquals( $link, $result[ Element::ELEMENT_LINK ] );
		$this->assertEquals( $style, $result[ Element::ELEMENT_STYLE ] );
		$this->assertInstanceOf(
			WikiPage::class,
			$result[ Element::ELEMENT_SOURCE ]
		);
	}

}
