<?php

namespace SG\Tests;

use SG\LingoBackendAdapter;
use Lingo\MessageLog;
use SG\Cache\ElementsCacheBuilder;

/**
 * @covers \SG\LingoBackendAdapter
 *
 * @ingroup Test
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
class LingoBackendAdapterTest extends \PHPUnit\Framework\TestCase {

	private ?MessageLog $lingoMessageLog = null;
	private ?ElementsCacheBuilder $elementsCacheBuilder = null;
	private ?LingoBackendAdapter $lingoBackendAdapter = null;

	public function setUp(): void {
		parent::setUp();

		$this->lingoMessageLog = $this->getMockBuilder( '\Lingo\MessageLog' )
			->disableOriginalConstructor()
			->getMock();

		$this->elementsCacheBuilder = $this->getMockBuilder( '\SG\Cache\ElementsCacheBuilder' )
			->disableOriginalConstructor()
			->getMock();

		$this->lingoBackendAdapter = new LingoBackendAdapter(
			$this->lingoMessageLog,
			$this->elementsCacheBuilder
		);
	}

	public function testCanConstruct() {
		$this->assertInstanceOf(
			'\SG\LingoBackendAdapter',
			new LingoBackendAdapter()
		);
	}

	public function testUseCache() {
		$this->assertFalse( $this->lingoBackendAdapter->useCache() );
	}

	public function testNextOnEmptyElementsResult() {
		$this->elementsCacheBuilder->expects( $this->once() )
			->method( 'getElements' )
			->willReturn( [] );

		$this->assertNull( $this->lingoBackendAdapter->next() );
	}

	public function testSetSearchTermsKeepsAllTermsEvenVeryShortOnes() {
		$searchTerms = [ 'a', 'ab', 'abc', 'abcd', 'UK' ];

		// A glossary may define terms of one or two characters, e.g. abbreviations
		$this->lingoBackendAdapter->setSearchTerms( $searchTerms );

		$this->assertSame( $searchTerms, $this->lingoBackendAdapter->getSearchTerms() );
	}

	public function testNextDeliversElementsOfNewSearchTermsAfterAnEarlierRunWasExhausted() {
		$alpha = [ 'alpha', 'Definition of alpha', null, null ];
		$beta = [ 'beta', 'Definition of beta', null, null ];

		$this->elementsCacheBuilder->expects( $this->exactly( 2 ) )
			->method( 'getElements' )
			->willReturnOnConsecutiveCalls( [ $alpha ], [ $beta ] );

		$this->lingoBackendAdapter->setSearchTerms( [ 'alpha' ] );
		$this->assertSame( $alpha, $this->lingoBackendAdapter->next() );
		$this->assertNull( $this->lingoBackendAdapter->next() );

		// Lingo's contract: the search terms apply to the following calls of next()
		$this->lingoBackendAdapter->setSearchTerms( [ 'beta' ] );
		$this->assertSame( $beta, $this->lingoBackendAdapter->next() );
	}

}
