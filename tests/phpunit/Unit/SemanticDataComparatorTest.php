<?php

namespace SG\Tests;

use SG\SemanticDataComparator;
use SMW\DataItems\Blob;
use SMW\DataItems\Property;
use SMW\DataItems\WikiPage;
use SMW\DataModel\SemanticData;
use SMW\Store;

/**
 * @covers \SG\SemanticDataComparator
 * @group extension-semantic-glossary
 *
 * @license GPL-2.0-or-later
 * @since 1.0
 *
 * @author mwjames
 */
class SemanticDataComparatorTest extends \PHPUnit\Framework\TestCase {

	public function testCanConstruct() {
		$store = $this->getMockBuilder( Store::class )
			->disableOriginalConstructor()
			->getMockForAbstractClass();

		$semanticData = $this->getMockBuilder( SemanticData::class )
			->disableOriginalConstructor()
			->getMock();

		$instance = new SemanticDataComparator(
			$store,
			$semanticData
		);

		$this->assertInstanceOf(
			'\SG\SemanticDataComparator',
			$instance
		);
	}

	/**
	 * @dataProvider propertyIdProvider
	 */
	public function testInspectForEmptyData( $propertyId ) {
		$store = $this->getMockBuilder( Store::class )
			->disableOriginalConstructor()
			->getMockForAbstractClass();

		$store->method( 'getPropertyValues' )
			->willReturn( [] );

		$semanticData = $this->getMockBuilder( SemanticData::class )
			->disableOriginalConstructor()
			->getMock();

		$semanticData->expects( $this->once() )
			->method( 'getProperties' )
			->willReturn( [] );

		$instance = new SemanticDataComparator(
			$store,
			$semanticData
		);

		$this->assertFalse(
			$instance->compareForProperty( $propertyId )
		);
	}

	public function propertyIdProvider() {
		$provider = [
			[ 'Foo' ],
			[ '__Foo' ]
		];

		return $provider;
	}

	/**
	 * @dataProvider valueChangeProvider
	 */
	public function testCompareForPropertyDetectsChangedValues( array $newValues, array $oldValues, bool $expected ) {
		$property = new Property( 'SGComparatorProperty' );
		$subject = new WikiPage( 'ComparatorSubject', NS_MAIN );

		$semanticData = new SemanticData( $subject );

		foreach ( $newValues as $value ) {
			$semanticData->addPropertyObjectValue( $property, new Blob( $value ) );
		}

		$store = $this->getMockBuilder( Store::class )
			->disableOriginalConstructor()
			->getMockForAbstractClass();

		$store->method( 'getPropertyValues' )
			->with( $subject, $property )
			->willReturn( array_map( static fn ( $value ) => new Blob( $value ), $oldValues ) );

		$this->assertSame(
			$expected,
			( new SemanticDataComparator( $store, $semanticData ) )->compareForProperty( 'SGComparatorProperty' )
		);
	}

	public static function valueChangeProvider() {
		return [
			'no values before and after' => [ [], [], false ],
			'value added' => [ [ 'a' ], [], true ],
			'value removed' => [ [], [ 'a' ], true ],
			'same single value' => [ [ 'a' ], [ 'a' ], false ],
			'same values in another order' => [ [ 'a', 'b' ], [ 'b', 'a' ], false ],
			'value replaced' => [ [ 'a' ], [ 'b' ], true ],
			'value added to existing ones' => [ [ 'a', 'b' ], [ 'a' ], true ],
			'value removed from existing ones' => [ [ 'a' ], [ 'a', 'b' ], true ],
			'same number of values but only some match' => [ [ 'a', 'b' ], [ 'a', 'c' ], true ],
		];
	}

	public function testCompareForPropertyIgnoresOtherProperties() {
		$subject = new WikiPage( 'ComparatorSubject', NS_MAIN );

		$semanticData = new SemanticData( $subject );
		$semanticData->addPropertyObjectValue( new Property( 'SGOtherProperty' ), new Blob( 'changed' ) );

		$store = $this->getMockBuilder( Store::class )
			->disableOriginalConstructor()
			->getMockForAbstractClass();

		$store->method( 'getPropertyValues' )->willReturn( [] );

		$this->assertFalse(
			( new SemanticDataComparator( $store, $semanticData ) )->compareForProperty( 'SGComparatorProperty' )
		);
	}

}
