<?php

// PHPUnit documents the arguments of with() as arrays, which Phan then holds against every object
// @phan-file-suppress PhanTypeMismatchArgumentProbablyReal

namespace SG\Tests\Cache;

use HashBagOStuff;
use MediaWiki\Title\Title;
use SG\Cache\CacheInvalidator;
use SG\Cache\GlossaryCache;
use SG\PropertyRegistrationHelper;
use SMW\DataItems\Property;
use SMW\DataItems\WikiPage;
use SMW\SQLStore\ChangeOp\ChangeOp;
use SMW\SQLStore\SQLStore;
use SMW\Store;
use stdClass;

/**
 * @covers \SG\Cache\CacheInvalidator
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
class CacheInvalidatorTest extends \PHPUnit\Framework\TestCase {

	private const TERM_ID = 1;

	private const OTHER_ID = 99;

	public function testCanConstruct() {
		CacheInvalidator::clear();

		$this->assertInstanceOf(
			'\SG\Cache\CacheInvalidator',
			CacheInvalidator::getInstance()
		);
	}

	public function testDataUpdateOfAGlossaryPropertyPurgesTheCacheOfTheChangedSubjectOnly() {
		$changed = WikiPage::newFromText( 'ChangedEntry' );
		$unchanged = WikiPage::newFromText( 'UnchangedEntry' );

		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$this->presetCache( $glossaryCache, $changed, $unchanged );

		$store = $this->newStore( [ 10 => $changed, 11 => $unchanged ] );
		$changeOp = $this->newChangeOp( [
			'insert' => [ 'smw_di_blob' => [ [ 's_id' => 10, 'p_id' => self::TERM_ID ] ] ],
			'delete' => [ 'smw_di_blob' => [ [ 's_id' => 11, 'p_id' => self::OTHER_ID ] ] ],
		] );

		$this->newInvalidator( $glossaryCache )->invalidateCacheOnDataUpdate( $store, $changeOp );

		$this->assertFalse( $glossaryCache->getCache()->get( $glossaryCache->getKeyForSubject( $changed ) ) );
		$this->assertNotFalse( $glossaryCache->getCache()->get( $glossaryCache->getKeyForSubject( $unchanged ) ) );
	}

	/**
	 * @dataProvider glossaryPropertyProvider
	 */
	public function testEveryGlossaryPropertyPurgesTheCache( int $propertyId, string $operation ) {
		$subject = WikiPage::newFromText( 'GlossaryEntry' );
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$this->presetCache( $glossaryCache, $subject );

		$changeOp = $this->newChangeOp( [
			$operation => [ 'smw_di_blob' => [ [ 's_id' => 10, 'p_id' => $propertyId ] ] ],
		] );

		$this->newInvalidator( $glossaryCache )
			->invalidateCacheOnDataUpdate( $this->newStore( [ 10 => $subject ] ), $changeOp );

		$this->assertFalse( $glossaryCache->getCache()->get( $glossaryCache->getKeyForSubject( $subject ) ) );
	}

	public static function glossaryPropertyProvider() {
		$provider = [];

		foreach ( [ 'term' => 1, 'definition' => 2, 'link' => 3, 'style' => 4 ] as $name => $id ) {
			$provider["$name inserted"] = [ $id, 'insert' ];
			$provider["$name deleted"] = [ $id, 'delete' ];
		}

		return $provider;
	}

	/**
	 * @dataProvider provideChangesOfTheTermProperty
	 */
	public function testChangeOfATermStartsANewGenerationOfTheTermIndex( array $diff ) {
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$generation = $glossaryCache->getGeneration();

		$changeOp = $this->newChangeOp( $diff );
		$changeOp->addFixedPropertyRecord( 'smw_fpt_glossary', [ 'p_id' => self::TERM_ID ] );

		$this->newInvalidator( $glossaryCache )->invalidateCacheOnDataUpdate(
			$this->newStore( [ 10 => WikiPage::newFromText( 'GlossaryEntry' ) ] ),
			$changeOp
		);

		$this->assertNotSame( $generation, $glossaryCache->getGeneration() );
	}

	public static function provideChangesOfTheTermProperty() {
		return [
			'term inserted' => [ [ 'insert' => [ 'smw_di_blob' => [ [ 's_id' => 10, 'p_id' => self::TERM_ID ] ] ] ] ],
			'term deleted' => [ [ 'delete' => [ 'smw_di_blob' => [ [ 's_id' => 10, 'p_id' => self::TERM_ID ] ] ] ] ],
			'term in a fixed table' => [ [ 'insert' => [ 'smw_fpt_glossary' => [ [ 's_id' => 10 ] ] ] ] ],
		];
	}

	/**
	 * @dataProvider provideChangesOfOtherProperties
	 */
	public function testChangeOfSomethingElseKeepsTheGenerationOfTheTermIndex( int $propertyId ) {
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$generation = $glossaryCache->getGeneration();

		$changeOp = $this->newChangeOp( [
			'insert' => [ 'smw_di_blob' => [ [ 's_id' => 10, 'p_id' => $propertyId ] ] ],
		] );

		$this->newInvalidator( $glossaryCache )->invalidateCacheOnDataUpdate(
			$this->newStore( [ 10 => WikiPage::newFromText( 'GlossaryEntry' ) ] ),
			$changeOp
		);

		$this->assertSame( $generation, $glossaryCache->getGeneration() );
	}

	public static function provideChangesOfOtherProperties() {
		return [
			'definition' => [ 2 ],
			'link' => [ 3 ],
			'style' => [ 4 ],
			'another property' => [ self::OTHER_ID ],
		];
	}

	public function testTheGenerationOfTheTermIndexChangesWhenTheTransactionIsCommitted() {
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$generation = $glossaryCache->getGeneration();

		$commit = [];
		$changeOp = $this->newChangeOp( [
			'insert' => [ 'smw_di_blob' => [ [ 's_id' => 10, 'p_id' => self::TERM_ID ] ] ],
		] );

		$this->newInvalidator( $glossaryCache )->invalidateCacheOnDataUpdate(
			$this->newStore( [ 10 => WikiPage::newFromText( 'GlossaryEntry' ) ], null, $commit ),
			$changeOp
		);

		// Until the commit other requests still read the old terms and could index them again
		$this->assertSame( $generation, $glossaryCache->getGeneration() );

		foreach ( $commit as $callback ) {
			$callback();
		}

		$this->assertNotSame( $generation, $glossaryCache->getGeneration() );
	}

	public function testDeletingAPageStartsANewGenerationOfTheTermIndex() {
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$generation = $glossaryCache->getGeneration();

		$store = $this->getMockBuilder( Store::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'getConnection' ] )
			->getMockForAbstractClass();
		$store->method( 'getProperties' )->willReturn( [] );
		$store->method( 'getConnection' )->willReturn( $this->newCommittingConnection() );

		$this->newInvalidator( $glossaryCache )
			->invalidateCacheOnPageDelete( $store, WikiPage::newFromText( 'GlossaryEntry' ) );

		$this->assertNotSame( $generation, $glossaryCache->getGeneration() );
	}

	public function testMovingAPageStartsANewGenerationOfTheTermIndex() {
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$generation = $glossaryCache->getGeneration();

		$this->newInvalidator( $glossaryCache )->invalidateCacheOnPageMove( Title::newFromText( 'GlossaryEntry' ) );

		$this->assertNotSame( $generation, $glossaryCache->getGeneration() );
	}

	public function testDataUpdateOfOtherPropertiesLeavesTheCacheAlone() {
		$subject = WikiPage::newFromText( 'GlossaryEntry' );
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$this->presetCache( $glossaryCache, $subject );

		$changeOp = $this->newChangeOp( [
			'insert' => [ 'smw_di_blob' => [ [ 's_id' => 10, 'p_id' => self::OTHER_ID ] ] ],
		] );

		$this->assertTrue(
			$this->newInvalidator( $glossaryCache )
				->invalidateCacheOnDataUpdate( $this->newStore( [ 10 => $subject ] ), $changeOp )
		);
		$this->assertNotFalse( $glossaryCache->getCache()->get( $glossaryCache->getKeyForSubject( $subject ) ) );
	}

	public function testDataUpdateInATableFixedToAGlossaryPropertyPurgesTheCache() {
		$subject = WikiPage::newFromText( 'GlossaryEntry' );
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$this->presetCache( $glossaryCache, $subject );

		// The rows of a table that is fixed to a property carry no p_id; the property is noted per table
		$changeOp = $this->newChangeOp( [ 'insert' => [ 'smw_fpt_glossary' => [ [ 's_id' => 10 ] ] ] ] );
		$changeOp->addFixedPropertyRecord( 'smw_fpt_glossary', [ 'p_id' => self::TERM_ID ] );

		$this->newInvalidator( $glossaryCache )
			->invalidateCacheOnDataUpdate( $this->newStore( [ 10 => $subject ] ), $changeOp );

		$this->assertFalse( $glossaryCache->getCache()->get( $glossaryCache->getKeyForSubject( $subject ) ) );
	}

	public function testDataUpdateOfASubobjectPurgesTheCacheOfTheSubobject() {
		$subobject = new WikiPage( 'GlossaryEntry', NS_MAIN, '', '_abc123' );
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$this->presetCache( $glossaryCache, $subobject );

		$changeOp = $this->newChangeOp( [
			'insert' => [ 'smw_di_blob' => [ [ 's_id' => 12, 'p_id' => self::TERM_ID ] ] ],
		] );

		$this->newInvalidator( $glossaryCache )
			->invalidateCacheOnDataUpdate( $this->newStore( [ 12 => $subobject ] ), $changeOp );

		$this->assertFalse( $glossaryCache->getCache()->get( $glossaryCache->getKeyForSubject( $subobject ) ) );
	}

	public function testDataUpdateWithoutAnyGlossaryDataInTheWikiDoesNothing() {
		$subject = WikiPage::newFromText( 'GlossaryEntry' );
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$this->presetCache( $glossaryCache, $subject );

		// The glossary properties have no id yet
		$store = $this->newStore( [ 10 => $subject ], [] );
		$changeOp = $this->newChangeOp( [
			'insert' => [ 'smw_di_blob' => [ [ 's_id' => 10, 'p_id' => 0 ] ] ],
		] );

		$this->assertTrue( $this->newInvalidator( $glossaryCache )->invalidateCacheOnDataUpdate( $store, $changeOp ) );
		$this->assertNotFalse( $glossaryCache->getCache()->get( $glossaryCache->getKeyForSubject( $subject ) ) );
	}

	public function testTheCacheIsPurgedWhenTheTransactionIsCommitted() {
		$subject = WikiPage::newFromText( 'GlossaryEntry' );
		$glossaryCache = new GlossaryCache( new HashBagOStuff() );
		$this->presetCache( $glossaryCache, $subject );

		$commit = [];
		$changeOp = $this->newChangeOp( [
			'insert' => [ 'smw_di_blob' => [ [ 's_id' => 10, 'p_id' => self::TERM_ID ] ] ],
		] );

		$this->newInvalidator( $glossaryCache )->invalidateCacheOnDataUpdate(
			$this->newStore( [ 10 => $subject ], null, $commit ),
			$changeOp
		);

		// Until the commit other requests still read the old data and could cache it again
		$this->assertNotFalse( $glossaryCache->getCache()->get( $glossaryCache->getKeyForSubject( $subject ) ) );

		foreach ( $commit as $callback ) {
			$callback();
		}

		$this->assertFalse( $glossaryCache->getCache()->get( $glossaryCache->getKeyForSubject( $subject ) ) );
	}

	public function testInvalidateOnDeleteWithEmptyData() {
		$subject = WikiPage::newFromTitle( Title::newFromText( __METHOD__ ) );

		$store = $this->getMockBuilder( '\SMW\Store' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'getConnection' ] )
			->getMockForAbstractClass();

		$store->method( 'getConnection' )->willReturn( $this->newCommittingConnection() );

		$store->expects( $this->once() )
			->method( 'getProperties' )
			->with( $subject )
			->willReturn( [] );

		$instance = new CacheInvalidator();
		$instance->setCache( new GlossaryCache( new HashBagOStuff() ) );

		$this->assertTrue( $instance->invalidateCacheOnPageDelete( $store, $subject ) );
	}

	public function testInvalidateOnDeleteWithSubobject() {
		$subobject  = new Property( '_SOBJ' );
		$subject    = WikiPage::newFromTitle( Title::newFromText( __METHOD__ ) );
		$newSubject = WikiPage::newFromTitle( Title::newFromText( 'Subobject' ) );

		$store = $this->getMockBuilder( '\SMW\Store' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'getConnection' ] )
			->getMockForAbstractClass();

		$store->method( 'getConnection' )->willReturn( $this->newCommittingConnection() );

		$store->expects( $this->once() )
			->method( 'getProperties' )
			->with( $subject )
			->willReturn( [ '_SOBJ' => $subobject ] );

		$store->expects( $this->once() )
			->method( 'getPropertyValues' )
			->with( $subject, $subobject )
			->willReturn( $newSubject );

		$glossaryCache = new GlossaryCache( new HashBagOStuff() );

		$itemId = $glossaryCache->getKeyForSubject( $subject );

		$glossaryCache->getCache()->set( $itemId, 'preset.cacheitem' );

		$instance = new CacheInvalidator();
		$instance->setCache( $glossaryCache );

		$this->assertTrue( $instance->invalidateCacheOnPageDelete( $store, $subject ) );

		$this->assertFalse(
			$glossaryCache->getCache()->get( $itemId ),
			'Asserts that the preset item has been removed from cache'
		);
	}

	public function testInvalidateOnMove() {
		$title = Title::newFromText( __METHOD__ );

		$instance = new CacheInvalidator();
		$instance->setCache( new GlossaryCache( new HashBagOStuff() ) );

		$this->assertTrue( $instance->invalidateCacheOnPageMove( $title ) );
	}

	private function newCommittingConnection(): stdClass {
		$connection = $this->getMockBuilder( stdClass::class )
			->addMethods( [ 'onTransactionCommitOrIdle' ] )
			->getMock();
		$connection->method( 'onTransactionCommitOrIdle' )->willReturnCallback(
			static function ( callable $callback ) {
				$callback();
			}
		);

		return $connection;
	}

	private function newInvalidator( GlossaryCache $glossaryCache ): CacheInvalidator {
		$instance = new CacheInvalidator();
		$instance->setCache( $glossaryCache );

		return $instance;
	}

	private function presetCache( GlossaryCache $glossaryCache, WikiPage ...$subjects ): void {
		foreach ( $subjects as $subject ) {
			$glossaryCache->getCache()->set( $glossaryCache->getKeyForSubject( $subject ), 'preset.cacheitem' );
		}
	}

	private function newChangeOp( array $diff ): ChangeOp {
		$changeOp = new ChangeOp( WikiPage::newFromText( 'Subject' ) );
		$changeOp->addDiffOp( $diff['insert'] ?? [], $diff['delete'] ?? [] );

		return $changeOp;
	}

	/**
	 * @param WikiPage[] $pagesById The pages the store knows by their id
	 * @param int[]|null $propertyIds The ids of the term, definition, link and style property; by default
	 *  1 to 4. The id of any other property is 0.
	 * @param callable[]|null &$commitCallbacks Collects the callbacks to run on commit instead of running them
	 * @return Store
	 */
	private function newStore( array $pagesById, ?array $propertyIds = null, ?array &$commitCallbacks = null ): Store {
		$ids = $propertyIds ?? [
			PropertyRegistrationHelper::SG_TERM => self::TERM_ID,
			PropertyRegistrationHelper::SG_DEFINITION => 2,
			PropertyRegistrationHelper::SG_LINK => 3,
			PropertyRegistrationHelper::SG_STYLE => 4,
		];

		$entityIdManager = $this->getMockBuilder( stdClass::class )
			->addMethods( [ 'getSMWPropertyID', 'getDataItemById' ] )
			->getMock();
		$entityIdManager->method( 'getSMWPropertyID' )
			->willReturnCallback( static fn ( Property $property ) => $ids[ $property->getKey() ] ?? 0 );
		$entityIdManager->method( 'getDataItemById' )
			->willReturnCallback( static fn ( $id ) => $pagesById[$id] ?? null );

		$connection = $this->getMockBuilder( stdClass::class )
			->addMethods( [ 'onTransactionCommitOrIdle' ] )
			->getMock();
		$connection->method( 'onTransactionCommitOrIdle' )->willReturnCallback(
			static function ( callable $callback ) use ( &$commitCallbacks ) {
				if ( $commitCallbacks === null ) {
					$callback();
				} else {
					$commitCallbacks[] = $callback;
				}
			}
		);

		$store = $this->getMockBuilder( SQLStore::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'getConnection', 'getObjectIds' ] )
			->getMock();
		$store->method( 'getObjectIds' )->willReturn( $entityIdManager );
		$store->method( 'getConnection' )->willReturn( $connection );

		return $store;
	}

}
