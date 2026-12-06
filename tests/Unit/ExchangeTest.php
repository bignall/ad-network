<?php
/**
 * The exchange: partners' share, and matching a site to its pages.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Exchange\Hub;
use AdNetwork\Exchange\Sites;
use AdNetwork\Exchange\SitesTable;
use Brain\Monkey\Functions;

final class ExchangeTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	public function test_partner_share(): void {
		$this->assertSame( 3500, Hub::shareOf( 5000, 70 ), '70% of 5 credits.' );
		$this->assertSame( 3, Hub::shareOf( 5, 70 ), 'Thousandths round down: never more than the price.' );
		$this->assertSame( 0, Hub::shareOf( 5000, 0 ) );
		$this->assertSame( 5000, Hub::shareOf( 5000, 150 ), 'At most all of it.' );
	}

	public function test_hosts(): void {
		$this->assertSame( 'example.com', Sites::hostOf( 'https://www.Example.com/blog/' ) );
		$this->assertSame( 'shop.example.com', Sites::hostOf( 'http://shop.example.com' ) );
		$this->assertSame( '', Sites::hostOf( 'not a url' ) );
	}

	public function test_only_the_partners_own_pages_are_answered(): void {
		$this->assertTrue( Hub::originMatches( 'https://www.example.com', 'example.com' ) );
		$this->assertTrue( Hub::originMatches( 'http://example.com', 'example.com' ) );
		$this->assertFalse( Hub::originMatches( 'https://example.com.evil.test', 'example.com' ) );
		$this->assertFalse( Hub::originMatches( 'https://other.test', 'example.com' ) );
		$this->assertFalse( Hub::originMatches( '', 'example.com' ), 'No Origin, no ads.' );
		$this->assertFalse( Hub::originMatches( 'https://example.com', '' ) );
	}

	public function test_table_shape(): void {
		$columns = ( new SitesTable() )->columns();
		$this->assertStringContainsString( 'PRIMARY KEY  (id)', $columns );
		$this->assertStringContainsString( 'key_hash char(64)', $columns );
	}
}
