<?php

declare( strict_types=1 );

namespace SG\Tests\Integration;

use Lingo\Lingo;
use Lingo\LingoParser;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Title\Title;
use ReflectionProperty;
use SG\Cache\CacheInvalidator;
use SG\LingoBackendAdapter;
use SG\PropertyRegistrationHelper;
use SG\Setup;
use SMW\DataItems\Blob;
use SMW\DataItems\Property;
use SMW\PropertyRegistry;
use SMW\Tests\SMWIntegrationTestCase;
use SMW\Tests\Utils\UtilityFactory;

/**
 * Tests the interface to Lingo end to end: glossary terms stored in Semantic MediaWiki have to
 * show up as Lingo markup when a page containing the term is rendered.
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
class LingoIntegrationTest extends SMWIntegrationTestCase {

	private const TOOLTIP_CLASS = 'mw-lingo-tooltip';

	/**
	 * @var \SMW\DIWikiPage[]
	 */
	private $subjectsToBeCleared = [];

	/**
	 * @var \SMW\Tests\Utils\SemanticDataFactory
	 */
	private $semanticDataFactory;

	private bool $lingoHooksRegistered = false;

	protected function setUp(): void {
		parent::setUp();

		// Make sure that glossary entries really are cached, otherwise the tests below cannot notice
		// a cache that is not invalidated
		$this->setMwGlobals( 'wgexLingoCacheType', 'hash' );

		// The invalidator is a singleton that would keep the cache of an earlier test
		CacheInvalidator::clear();

		$this->semanticDataFactory = UtilityFactory::getInstance()->newSemanticDataFactory();

		( new PropertyRegistrationHelper( PropertyRegistry::getInstance() ) )->registerProperties();

		$this->resetLingoTree();
	}

	protected function tearDown(): void {
		try {
			foreach ( $this->subjectsToBeCleared as $subject ) {
				$this->getStore()->deleteSubject( $subject->getTitle() );
			}
		} finally {
			$this->resetLingoTree();
			CacheInvalidator::clear();
			parent::tearDown();
		}
	}

	/**
	 * @covers \SG\Setup
	 * @covers \SG\LingoBackendAdapter
	 */
	public function testLingoUsesSemanticGlossaryAsBackend() {
		$property = new ReflectionProperty( LingoParser::class, 'mLingoBackend' );

		$this->assertInstanceOf(
			LingoBackendAdapter::class,
			$property->getValue( LingoParser::getInstance() )
		);
	}

	/**
	 * @covers \SG\LingoBackendAdapter
	 * @covers \SG\Cache\ElementsCacheBuilder
	 */
	public function testGlossaryTermIsMarkedUpWithItsDefinition() {
		$this->storeGlossaryTerm( 'LingoItQuasarAlpha', 'A distant and very bright object' );

		$html = $this->render( 'The LingoItQuasarAlpha is far away.' );

		$this->assertStringContainsString( self::TOOLTIP_CLASS, $html );
		$this->assertStringContainsString( 'A distant and very bright object', $html );
	}

	/**
	 * @covers \SG\Cache\ElementsCacheBuilder
	 */
	public function testLongDefinitionIsDeliveredCompletely() {
		$definition = 'Long definition. ' . trim( str_repeat( 'abcdefghij ', 120 ) ) . ' The end.';
		$this->storeGlossaryTerm( 'LingoItQuasarLong', $definition );

		$this->assertStringContainsString( $definition, $this->render( 'The LingoItQuasarLong is far away.' ) );
	}

	/**
	 * @covers \SG\LingoBackendAdapter
	 */
	public function testTextWithoutGlossaryTermIsLeftUnchanged() {
		$this->storeGlossaryTerm( 'LingoItQuasarBeta', 'Some definition' );

		$html = $this->render( 'Nothing to see in this sentence.' );

		$this->assertStringNotContainsString( self::TOOLTIP_CLASS, $html );
		$this->assertStringContainsString( 'Nothing to see in this sentence.', $html );
	}

	/**
	 * @covers \SG\Cache\CacheInvalidator
	 * @covers \SG\HookRegistry
	 */
	public function testChangedDefinitionIsUsedAfterTheGlossaryPageWasUpdated() {
		$subject = $this->storeGlossaryTerm( 'LingoItQuasarGamma', 'The old definition' );

		$this->assertStringContainsString( 'The old definition', $this->render( 'See LingoItQuasarGamma.' ) );

		$this->storeGlossaryTerm( 'LingoItQuasarGamma', 'The new definition', $subject );

		// A new request starts without Lingo's in-memory tree; the cache invalidation has to take
		// care of everything that survives between requests.
		$this->resetLingoTree();
		$html = $this->render( 'See LingoItQuasarGamma.' );

		$this->assertStringContainsString( 'The new definition', $html );
		$this->assertStringNotContainsString( 'The old definition', $html );
	}

	/**
	 * @covers \SG\Cache\CacheInvalidator
	 * @covers \SG\HookRegistry
	 */
	public function testDeletedGlossaryPageIsNoLongerMarkedUp() {
		$subject = $this->storeGlossaryTerm( 'LingoItQuasarDelta', 'A definition that goes away' );

		$this->assertStringContainsString( self::TOOLTIP_CLASS, $this->render( 'About LingoItQuasarDelta.' ) );

		$this->getStore()->deleteSubject( $subject->getTitle() );

		$this->resetLingoTree();
		$html = $this->render( 'About LingoItQuasarDelta.' );

		$this->assertStringNotContainsString( self::TOOLTIP_CLASS, $html );
		$this->assertStringNotContainsString( 'A definition that goes away', $html );
	}

	/**
	 * Stores a glossary entry and returns its subject.
	 *
	 * @param string $term
	 * @param string $definition
	 * @param \SMW\DIWikiPage|null $subject An existing entry to update instead of creating a new one
	 * @return \SMW\DIWikiPage
	 */
	private function storeGlossaryTerm( string $term, string $definition, $subject = null ) {
		$semanticData = $subject === null
			? $this->semanticDataFactory->setTitle( 'Glossary-' . $term )->newEmptySemanticData()
			: $this->semanticDataFactory->setSubject( $subject )->newEmptySemanticData();

		$semanticData->addPropertyObjectValue(
			new Property( PropertyRegistrationHelper::SG_TERM ),
			new Blob( $term )
		);
		$semanticData->addPropertyObjectValue(
			new Property( PropertyRegistrationHelper::SG_DEFINITION ),
			new Blob( $definition )
		);

		$this->subjectsToBeCleared[] = $semanticData->getSubject();
		$this->getStore()->updateData( $semanticData );

		return $semanticData->getSubject();
	}

	/**
	 * Renders wikitext the way a page view does, so that Lingo's content hook runs.
	 */
	private function render( string $wikitext ): string {
		$this->registerLingoHooks();

		return $this->getServiceContainer()->getContentRenderer()->getParserOutput(
			new WikitextContent( $wikitext ),
			Title::makeTitle( NS_MAIN, 'LingoIntegrationTarget' )
		)->getRawText();
	}

	/**
	 * Lingo registers its hooks at runtime in an extension function, and the test framework starts
	 * every test with a fresh hook container. Run the same extension functions again, in the order
	 * of the real setup: ours first, then Lingo's.
	 */
	private function registerLingoHooks(): void {
		if ( $this->lingoHooksRegistered ) {
			return;
		}

		$functions = $GLOBALS['wgExtensionFunctions'];

		try {
			Lingo::initExtension();
			$lingoFunction = array_pop( $GLOBALS['wgExtensionFunctions'] );
		} finally {
			$GLOBALS['wgExtensionFunctions'] = $functions;
		}

		Setup::onExtensionFunction();
		$lingoFunction();

		$this->lingoHooksRegistered = true;
	}

	/**
	 * Lingo builds its term tree once per request and keeps it in a singleton.
	 */
	private function resetLingoTree(): void {
		( new ReflectionProperty( LingoParser::class, 'mLingoTree' ) )->setValue( LingoParser::getInstance(), null );
	}

}
