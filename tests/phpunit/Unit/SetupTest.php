<?php

declare( strict_types=1 );

namespace SG\Tests;

use PHPUnit\Framework\TestCase;
use SG\LingoBackendAdapter;
use SG\Setup;

/**
 * @covers \SG\Setup
 *
 * @group SG
 * @group SGExtension
 * @group extension-semantic-glossary
 *
 * @license GPL-2.0-or-later
 */
class SetupTest extends TestCase {

	private bool $hadBackend;

	private mixed $originalBackend;

	protected function setUp(): void {
		parent::setUp();

		$this->hadBackend = array_key_exists( 'wgexLingoBackend', $GLOBALS );
		$this->originalBackend = $GLOBALS['wgexLingoBackend'] ?? null;
	}

	protected function tearDown(): void {
		if ( $this->hadBackend ) {
			$GLOBALS['wgexLingoBackend'] = $this->originalBackend;
		} else {
			unset( $GLOBALS['wgexLingoBackend'] );
		}

		parent::tearDown();
	}

	public function testRegistersAdapterWhenNoBackendIsConfigured(): void {
		unset( $GLOBALS['wgexLingoBackend'] );

		Setup::onExtensionFunction();

		$this->assertSame( LingoBackendAdapter::class, $GLOBALS['wgexLingoBackend'] );
	}

	public function testRegistersAdapterWhenLingoDefaultBackendIsConfigured(): void {
		$GLOBALS['wgexLingoBackend'] = 'Lingo\\BasicBackend';

		Setup::onExtensionFunction();

		$this->assertSame( LingoBackendAdapter::class, $GLOBALS['wgexLingoBackend'] );
	}

	public function testKeepsBackendChosenInLocalSettings(): void {
		$GLOBALS['wgexLingoBackend'] = 'Some\\Custom\\Backend';

		Setup::onExtensionFunction();

		$this->assertSame( 'Some\\Custom\\Backend', $GLOBALS['wgexLingoBackend'] );
	}

	public function testDefaultBackendNamedInLingoExistsAndIsReplaceable(): void {
		// The literal 'Lingo\BasicBackend' in Setup mirrors Lingo's own default. If Lingo renames or
		// removes that class, Setup would silently stop registering the adapter.
		$this->assertTrue(
			class_exists( 'Lingo\\BasicBackend' ),
			'Lingo\\BasicBackend (the default backend Setup replaces) no longer exists'
		);
	}

	public function testAdapterIsALingoBackend(): void {
		$this->assertTrue( is_subclass_of( LingoBackendAdapter::class, 'Lingo\\Backend' ) );
	}

}
