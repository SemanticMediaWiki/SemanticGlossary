<?php

declare( strict_types=1 );

namespace SG\Tests\Integration;

use HashBagOStuff;
use MediaWiki\Title\Title;
use Lingo\Element;
use SG\Cache\CacheInvalidator;
use SG\Cache\ElementsCacheBuilder;
use SG\Cache\GlossaryCache;
use SG\PropertyRegistrationHelper;
use SMW\DataItems\Blob;
use SMW\DataItems\Property;
use SMW\DataModel\Subobject;
use SMW\PropertyRegistry;
use SMW\Tests\SMWIntegrationTestCase;
use SMW\Tests\Utils\UtilityFactory;

/**
 * Finding glossary entries in the real store, including terms that are hard to look up.
 *
 * @covers \SG\Cache\ElementsCacheBuilder
 *
 * @group SG
 * @group SGExtension
 * @group semantic-mediawiki-integration
 * @group mediawiki-database
 * @group Database
 * @group medium
 *
 * @license GPL-2.0-or-later
 */
class ElementsIntegrationTest extends SMWIntegrationTestCase {

	/**
	 * @var \SMW\Tests\Utils\SemanticDataFactory
	 */
	private $semanticDataFactory;

	private int $entryCount = 0;

	protected function setUp(): void {
		parent::setUp();

		// The cache that the hooks of the extension use, so that its invalidation can be tested
		$this->setMwGlobals( 'wgexLingoCacheType', 'hash' );
		CacheInvalidator::clear();

		$this->semanticDataFactory = UtilityFactory::getInstance()->newSemanticDataFactory();

		( new PropertyRegistrationHelper( PropertyRegistry::getInstance() ) )->registerProperties();
	}

	protected function tearDown(): void {
		try {
			$this->getStore()->clear();
		} finally {
			CacheInvalidator::clear();
			parent::tearDown();
		}
	}

	public function testFindsATermLongerThanTheStoreCanCompareDirectly() {
		// The store keeps long texts apart from the short ones; looking them up by value must still work
		$term = 'Elementslongterm ' . str_repeat( 'with a very long name ', 20 ) . 'end';
		$this->assertGreaterThan( 300, strlen( $term ) );

		$this->storeEntry( 'Elements-Long', [ $term ], 'The definition of the long term' );

		$elements = $this->getElements( [ 'Elementslongterm' ] );

		$this->assertCount( 1, $elements );
		$this->assertSame( trim( $term ), $elements[0][ Element::ELEMENT_TERM ] );
		$this->assertSame( 'The definition of the long term', $elements[0][ Element::ELEMENT_DEFINITION ] );
	}

	/**
	 * @dataProvider provideSpecialTerms
	 */
	public function testFindsTermsWithSpecialCharacters( string $term, string $firstWord ) {
		$this->storeEntry( 'Elements-Special', [ $term ], 'A definition' );

		$elements = $this->getElements( [ $firstWord ] );

		$this->assertCount( 1, $elements );
		$this->assertSame( $term, $elements[0][ Element::ELEMENT_TERM ] );
	}

	public static function provideSpecialTerms() {
		return [
			'plus signs' => [ 'C++', 'C' ],
			'ampersand' => [ 'R&D', 'R' ],
			'apostrophe' => [ "O'Reilly", 'O' ],
			'quotes' => [ '"Quoted" term', '"' ],
			'percent and underscore' => [ '100% real_value', '100' ],
			'wildcards of the old search' => [ 'Star*Term', 'Star' ],
			'accents' => [ 'Éclair au café', 'Éclair' ],
			'german sharp s' => [ 'Straße', 'Straße' ],
			'cyrillic' => [ 'Глоссарий', 'Глоссарий' ],
			'cjk' => [ '用語集', '用語集' ],
			'emoji' => [ 'Smile 😀', 'Smile' ],
			'one character' => [ 'Z', 'Z' ],
			'two characters' => [ 'UK', 'UK' ],
		];
	}

	public function testFindsATermIndependentOfTheCaseOfTheWordOnThePage() {
		$this->storeEntry( 'Elements-Case', [ 'Elementscase' ], 'A definition' );

		$this->assertCount( 1, $this->getElements( [ 'elementscase' ] ) );
		$this->assertCount( 1, $this->getElements( [ 'ELEMENTSCASE' ] ) );
	}

	public function testDeliversTheDefinitionsOfAllPagesDefiningTheSameTerm() {
		$this->storeEntry( 'Elements-First', [ 'Elementsshared' ], 'The first definition' );
		$this->storeEntry( 'Elements-Second', [ 'Elementsshared' ], 'The second definition' );

		$definitions = array_map(
			static fn ( $element ) => $element[ Element::ELEMENT_DEFINITION ],
			$this->getElements( [ 'Elementsshared' ] )
		);

		sort( $definitions );

		$this->assertSame( [ 'The first definition', 'The second definition' ], $definitions );
	}

	public function testFindsATermDefinedOnASubobject() {
		$subject = $this->semanticDataFactory->setTitle( 'Elements-Parent' )->newEmptySemanticData();

		$subobject = new Subobject( Title::makeTitle( NS_MAIN, 'Elements-Parent' ) );
		$subobject->setEmptyContainerForId( '_elementssub' );
		$subobject->getSemanticData()->addPropertyObjectValue(
			new Property( PropertyRegistrationHelper::SG_TERM ),
			new Blob( 'Elementssubterm' )
		);
		$subobject->getSemanticData()->addPropertyObjectValue(
			new Property( PropertyRegistrationHelper::SG_DEFINITION ),
			new Blob( 'Defined on a subobject' )
		);

		$subject->addPropertyObjectValue( $subobject->getProperty(), $subobject->getContainer() );
		$this->getStore()->updateData( $subject );

		$elements = $this->getElements( [ 'Elementssubterm' ] );

		$this->assertCount( 1, $elements );
		$this->assertSame( 'Defined on a subobject', $elements[0][ Element::ELEMENT_DEFINITION ] );
	}

	public function testFindsTermsOfEntriesWithSeveralTerms() {
		$this->storeEntry( 'Elements-Several', [ 'Elementsalpha', 'Elementsbeta' ], 'Two terms, one definition' );

		$terms = array_map(
			static fn ( $element ) => $element[ Element::ELEMENT_TERM ],
			$this->getElements( [ 'Elementsbeta' ] )
		);

		sort( $terms );

		$this->assertSame( [ 'Elementsalpha', 'Elementsbeta' ], $terms );
	}

	public function testReturnsNothingForWordsThatAreNoTerm() {
		$this->storeEntry( 'Elements-Other', [ 'Elementsother' ], 'A definition' );

		$this->assertSame( [], $this->getElements( [ 'Elements', 'other', 'Elementsothers', 'xElementsother' ] ) );
	}

	public function testFindsATermThatWasAddedAfterTheTermsWereCached() {
		$this->storeEntry( 'Elements-Cached-A', [ 'Elementscacheda' ], 'The first definition' );

		$this->assertCount( 1, $this->getElementsFromTheSharedCache( [ 'Elementscacheda', 'Elementscachedb' ] ) );

		$this->storeEntry( 'Elements-Cached-B', [ 'Elementscachedb' ], 'The second definition' );

		$terms = array_map(
			static fn ( $element ) => $element[ Element::ELEMENT_TERM ],
			$this->getElementsFromTheSharedCache( [ 'Elementscacheda', 'Elementscachedb' ] )
		);

		sort( $terms );

		$this->assertSame( [ 'Elementscacheda', 'Elementscachedb' ], $terms );
	}

	public function testFindsASecondPageDefiningATermThatWasAlreadyCached() {
		$this->storeEntry( 'Elements-First-Definition', [ 'Elementstwice' ], 'The first definition' );

		$this->assertCount( 1, $this->getElementsFromTheSharedCache( [ 'Elementstwice' ] ) );

		$this->storeEntry( 'Elements-Second-Definition', [ 'Elementstwice' ], 'The second definition' );

		$definitions = array_map(
			static fn ( $element ) => $element[ Element::ELEMENT_DEFINITION ],
			$this->getElementsFromTheSharedCache( [ 'Elementstwice' ] )
		);

		sort( $definitions );

		$this->assertSame( [ 'The first definition', 'The second definition' ], $definitions );
	}

	public function testNoLongerFindsATermOfADeletedPage() {
		$subject = $this->storeEntry( 'Elements-Deleted', [ 'Elementsdeleted' ], 'A definition' );

		$this->assertCount( 1, $this->getElementsFromTheSharedCache( [ 'Elementsdeleted' ] ) );

		$this->getStore()->deleteSubject( $subject->getTitle() );

		$this->assertSame( [], $this->getElementsFromTheSharedCache( [ 'Elementsdeleted' ] ) );
	}

	public function testFindsTheNewTermAfterATermWasChanged() {
		$subject = $this->storeEntry( 'Elements-Changed', [ 'Elementsold' ], 'A definition' );

		$this->assertCount( 1, $this->getElementsFromTheSharedCache( [ 'Elementsold', 'Elementsnew' ] ) );

		$this->storeEntry( 'Elements-Changed', [ 'Elementsnew' ], 'A definition', $subject );

		$terms = array_map(
			static fn ( $element ) => $element[ Element::ELEMENT_TERM ],
			$this->getElementsFromTheSharedCache( [ 'Elementsold', 'Elementsnew' ] )
		);

		$this->assertSame( [ 'Elementsnew' ], $terms );
	}

	public function testFindsTheNewDefinitionAfterADefinitionWasChanged() {
		$subject = $this->storeEntry( 'Elements-Redefined', [ 'Elementsredefined' ], 'The old definition' );

		$this->assertSame(
			'The old definition',
			$this->getElementsFromTheSharedCache( [ 'Elementsredefined' ] )[0][ Element::ELEMENT_DEFINITION ]
		);

		$this->storeEntry( 'Elements-Redefined', [ 'Elementsredefined' ], 'The new definition', $subject );

		$this->assertSame(
			'The new definition',
			$this->getElementsFromTheSharedCache( [ 'Elementsredefined' ] )[0][ Element::ELEMENT_DEFINITION ]
		);
	}

	/**
	 * The terms are cached for good; a new request has to see what the hooks of the extension changed
	 *
	 * @param string[] $words
	 * @return array
	 */
	private function getElementsFromTheSharedCache( array $words ): array {
		return ( new ElementsCacheBuilder( $this->getStore(), new GlossaryCache() ) )->getElements( $words );
	}

	/**
	 * @param string[] $words
	 * @return array
	 */
	private function getElements( array $words ): array {
		return ( new ElementsCacheBuilder( $this->getStore(), new GlossaryCache( new HashBagOStuff() ) ) )
			->getElements( $words );
	}

	/**
	 * @param string $title
	 * @param string[] $terms
	 * @param string $definition
	 * @param \SMW\DataItems\WikiPage|null $subject An existing entry to update instead of creating a new one
	 * @return \SMW\DataItems\WikiPage
	 */
	private function storeEntry( string $title, array $terms, string $definition, $subject = null ) {
		$semanticData = $subject === null
			? $this->semanticDataFactory->setTitle( $title . ++$this->entryCount )->newEmptySemanticData()
			: $this->semanticDataFactory->setSubject( $subject )->newEmptySemanticData();

		foreach ( $terms as $term ) {
			$semanticData->addPropertyObjectValue(
				new Property( PropertyRegistrationHelper::SG_TERM ),
				new Blob( $term )
			);
		}

		$semanticData->addPropertyObjectValue(
			new Property( PropertyRegistrationHelper::SG_DEFINITION ),
			new Blob( $definition )
		);

		$this->getStore()->updateData( $semanticData );

		return $semanticData->getSubject();
	}

}
