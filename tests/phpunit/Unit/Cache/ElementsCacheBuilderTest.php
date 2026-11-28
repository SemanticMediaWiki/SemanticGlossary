<?php

namespace SG\Tests\Cache;

use HashBagOStuff;
use Lingo\Element;
use MediaWiki\Title\Title;
use PHPUnit\Framework\TestCase;
use SG\Cache\ElementsCacheBuilder;
use SG\Cache\GlossaryCache;
use SG\PropertyRegistrationHelper;
use SMW\DataItems\Blob;
use SMW\DataItems\WikiPage;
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
	/**
	 * @const int
	 */
	private const BATCH_SIZE = 5;

	/**
	 * @var Store
	 */
	private $storeMock;

	/**
	 * @var GlossaryCache
	 */
	private $glossaryCache;

	/**
	 * @var ElementsCacheBuilder
	 */
	private $instance;

	protected function setUp(): void {
		parent::setUp();

		$this->storeMock = $this->getMockBuilder( Store::class )
			->disableOriginalConstructor()
			->getMockForAbstractClass();

		$this->glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$this->instance = new ElementsCacheBuilder( $this->storeMock, $this->glossaryCache );
	}

	public function testConstructorCreatesValidInstance() {
		$this->assertInstanceOf(
			ElementsCacheBuilder::class,
			$this->instance
		);
	}

	/**
	 * @dataProvider provideNullAndEmptyValues
	 */
	public function testGetElementsReturnsEmptyArrayForNullOrEmptyValues( array $propertyValues ) {
		$page = $this->createMockWikiPage();
		$searchTerms = [ 'test_term' ];

		$this->setupQueryResultMock( $page, 1 );
		$this->setupPropertyValuesMock( $propertyValues );

		$results = $this->instance->getElements( $searchTerms );

		$this->assertSame(
			[],
			$results,
			'Should return empty array when values are null or empty'
		);
	}

	public function testElementsAreServedFromTheCacheUnderTheKeyOfTheirSubject() {
		$page = $this->newPage( 'CachedPage' );

		$firstRun = $this->newCounter();
		$first = $this->newBuilderForPages( [ [ $page ] ], $firstRun );
		$expected = $first->getElements( [ 'cachedpage' ] );

		$this->assertCount( 1, $expected );
		$this->assertNotFalse(
			$this->glossaryCache->getCache()->get( $this->glossaryCache->getKeyForSubject( $page ) ),
			'Elements have to be cached under the key that cache invalidation deletes'
		);

		// A later request finds the page again and must not have to read its values from the store
		$secondRun = $this->newCounter();
		$second = $this->newBuilderForPages( [ [ $page ] ], $secondRun );

		$this->assertEquals( $expected, $second->getElements( [ 'cachedpage' ] ) );
		$this->assertSame( 0, $secondRun->lookups, 'Values of a cached page must not be read again' );
	}

	public function testCacheInvalidationOfASubjectIsEffective() {
		$page = $this->newPage( 'InvalidatedPage' );

		$this->newBuilderForPages( [ [ $page ] ], $this->newCounter() )->getElements( [ 'invalidatedpage' ] );

		$this->glossaryCache->getCache()->delete( $this->glossaryCache->getKeyForSubject( $page ) );

		$run = $this->newCounter();
		$this->newBuilderForPages( [ [ $page ] ], $run )->getElements( [ 'invalidatedpage' ] );

		$this->assertGreaterThan( 0, $run->lookups, 'After the invalidation the values have to be read again' );
	}

	public function testRepeatedCallsWithTheSameSearchTermsReturnTheSameElements() {
		$page = $this->newPage( 'RepeatedPage' );
		$builder = $this->newBuilderForPages( [ [ $page ], [ $page ] ], $this->newCounter() );

		$first = $builder->getElements( [ 'repeatedpage' ] );
		$second = $builder->getElements( [ 'repeatedpage' ] );

		$this->assertCount( 1, $first );
		$this->assertEquals( $first, $second );
	}

	public function testEveryBatchIsQueriedEvenIfTheJoinedTermsOfTwoBatchesAreEqual() {
		// Both batches join to "aaabbbcccdddeee"
		$searchTerms = [ 'aaa', 'bbb', 'ccc', 'ddd', 'eee', 'aaab', 'bbc', 'ccd', 'dde', 'ee' ];

		$counter = $this->newCounter();
		$this->newBuilderForPages( [], $counter )->getElements( $searchTerms );

		$this->assertSame( 2, $counter->queries );
	}

	public function testElementsOfPagesFoundInDifferentBatchesAreAllReturned() {
		$builder = $this->newBuilderForPages(
			[ [ $this->newPage( 'PageA' ) ], [ $this->newPage( 'PageB' ) ] ],
			$this->newCounter()
		);

		$results = $builder->getElements( $this->generateSearchTerms( 6 ) );

		$this->assertSame(
			[ 'PageA', 'PageB' ],
			array_map( static fn ( $element ) => $element[ Element::ELEMENT_TERM ], $results )
		);
	}

	public function testAPageFoundInSeveralBatchesIsReturnedOnce() {
		$page = $this->newPage( 'SeveralBatches' );
		$builder = $this->newBuilderForPages( [ [ $page ], [ $page ] ], $this->newCounter() );

		$this->assertCount( 1, $builder->getElements( $this->generateSearchTerms( 6 ) ) );
	}

	/**
	 * Tests if getElements correctly finds terms using SMW_CMP_LIKE (e.g., containing spaces).
	 */
	public function testGetElementsFindsTermsWithLikeComparison() {
		$page = $this->createMockWikiPage();
		$searchTerm = 'term with space';
		$fullTerm = 'the term with space';
		$definition = 'Test Definition';
		$link = 'Test Link';
		$style = 'Test Style';

		// Expect 1 call to getQueryResult as we only have one search term (no batching needed)
		$this->setupQueryResultMock( $page, 1 );

		// Mock the property values returned for the page
		$this->setupPropertyValuesMock( [
			[ new Blob( $fullTerm ) ],
			[ new Blob( $definition ) ],
			[ new Blob( $link ) ],
			[ new Blob( $style ) ]
		] );

		// Execute the method under test
		$results = $this->instance->getElements( [ $searchTerm ] );

		// Assertions
		$this->assertCount( 1, $results, 'Should return exactly one element' );
		$this->assertLingoElement(
			$fullTerm,
			$definition,
			$link,
			$style,
			$results[0]
		);
	}

	public function testGetElementsReturnsEmptyArrayForEmptySearchTerms() {
		$results = $this->instance->getElements( [] );

		$this->assertSame(
			[],
			$results,
			'Should not return elements when terms list is empty'
		);
	}

	public function testGetElementsSkipsQueriesWhenTermPropertyHasNoId() {
		$store = $this->createStoreWithTermPropertyId( 0 );
		$store->expects( $this->never() )
			->method( 'getQueryResult' );

		$instance = new ElementsCacheBuilder( $store, $this->glossaryCache );

		$this->assertSame(
			[],
			$instance->getElements( $this->generateSearchTerms( 12 ) ),
			'Should not query the store when the wiki has no glossary terms'
		);
	}

	public function testGetElementsQueriesWhenTermPropertyHasId() {
		$store = $this->createStoreWithTermPropertyId( 42 );

		$queryResult = $this->getMockBuilder( stdClass::class )
			->addMethods( [ 'getResults' ] )
			->getMock();
		$queryResult->method( 'getResults' )
			->willReturn( [] );

		// 12 search terms in batches of BATCH_SIZE
		$store->expects( $this->exactly( (int)ceil( 12 / self::BATCH_SIZE ) ) )
			->method( 'getQueryResult' )
			->willReturn( $queryResult );

		$instance = new ElementsCacheBuilder( $store, $this->glossaryCache );
		$instance->getElements( $this->generateSearchTerms( 12 ) );
	}

	/**
	 * @param int $termPropertyId
	 * @return Store
	 */
	private function createStoreWithTermPropertyId( int $termPropertyId ) {
		$entityIdManager = $this->getMockBuilder( stdClass::class )
			->addMethods( [ 'getSMWPropertyID' ] )
			->getMock();
		$entityIdManager->expects( $this->once() )
			->method( 'getSMWPropertyID' )
			->willReturn( $termPropertyId );

		$store = $this->getMockBuilder( Store::class )
			->disableOriginalConstructor()
			->addMethods( [ 'getObjectIds' ] )
			->getMockForAbstractClass();
		$store->method( 'getObjectIds' )
			->willReturn( $entityIdManager );

		return $store;
	}

	/**
	 * @param string $term
	 * @param string $definition
	 * @param string $link
	 * @param string $style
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

	/**
	 * @return array[]
	 */
	public function provideNullAndEmptyValues() {
		return [
			'all empty arrays' => [ [ [], [], [], [] ] ],
			'null values' => [ [ [], [ new Blob( null ) ], [], [] ] ],
			'empty strings' => [ [ [], [], [], [ new Blob( '' ) ] ] ],
		];
	}

	/**
	 * @return WikiPage
	 */
	private function createMockWikiPage() {
		return WikiPage::newFromTitle( Title::newFromText( __METHOD__ ) );
	}

	/**
	 * @param WikiPage $page
	 * @param int $expectedCalls
	 */
	private function setupQueryResultMock( WikiPage $page, $expectedCalls ) {
		$queryResult = $this->getMockBuilder( stdClass::class )
			->addMethods( [ 'getResults' ] )
			->getMock();

		$queryResult->expects( $this->exactly( $expectedCalls ) )
			->method( 'getResults' )
			->willReturn( [ $page ] );

		$this->storeMock->expects( $this->exactly( $expectedCalls ) )
			->method( 'getQueryResult' )
			->willReturn( $queryResult );
	}

	/**
	 * @param array $sequence
	 */
	private function setupPropertyValuesMock( array $sequence ) {
		$this->storeMock->expects( $this->exactly( count( $sequence ) ) )
			->method( 'getPropertyValues' )
			->willReturnCallback( static function () use ( &$sequence ) {
				return array_shift( $sequence );
			} );
	}

	/**
	 * @param int $count
	 * @return array
	 */
	private function generateSearchTerms( $count ) {
		$terms = [];
		for ( $i = 1; $i <= $count; $i++ ) {
			$terms[] = "term{$i}";
		}
		return $terms;
	}

	/**
	 * @param string $dbKey
	 * @return WikiPage
	 */
	private function newPage( string $dbKey ) {
		return WikiPage::newFromTitle( Title::newFromText( $dbKey ) );
	}

	private function newCounter(): stdClass {
		return (object)[ 'queries' => 0, 'lookups' => 0 ];
	}

	/**
	 * A store whose n-th query finds the pages of $pagesPerQuery[n]. The glossary values of a page are
	 * derived from its name: the term is the name, the definition is "Definition of <name>".
	 *
	 * @param array $pagesPerQuery
	 * @param stdClass $counter Counts the queries and the lookups of property values
	 * @return ElementsCacheBuilder
	 */
	private function newBuilderForPages( array $pagesPerQuery, stdClass $counter ): ElementsCacheBuilder {
		$store = $this->getMockBuilder( Store::class )
			->disableOriginalConstructor()
			->getMockForAbstractClass();

		$store->method( 'getQueryResult' )->willReturnCallback(
			function () use ( $pagesPerQuery, $counter ) {
				$result = $this->getMockBuilder( stdClass::class )->addMethods( [ 'getResults' ] )->getMock();
				$result->method( 'getResults' )->willReturn( $pagesPerQuery[ $counter->queries++ ] ?? [] );

				return $result;
			}
		);

		$store->method( 'getPropertyValues' )->willReturnCallback(
			static function ( $subject, $property ) use ( $counter ) {
				$counter->lookups++;
				$name = $subject->getDBkey();

				$values = [
					PropertyRegistrationHelper::SG_TERM => $name,
					PropertyRegistrationHelper::SG_DEFINITION => "Definition of $name",
				];

				return isset( $values[ $property->getKey() ] ) ? [ new Blob( $values[ $property->getKey() ] ) ] : [];
			}
		);

		return new ElementsCacheBuilder( $store, $this->glossaryCache );
	}
}
