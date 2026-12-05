<?php
/**
 * Saving connected sites.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Sharing\Connections;
use AdNetwork\Vendor\Bignall\WPFoundation\Settings\Settings as Store;
use Brain\Monkey\Functions;

final class ConnectionsTest extends TestCase {

	/** @var array<string, mixed> */
	private array $saved = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'sanitize_key' )->alias( static fn ( $v ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn ( $v ) => trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $v ) ), '-' ) );
		Functions\when( 'esc_url_raw' )->alias( static fn ( $v ) => preg_match( '#^https?://[^\s<>"]+$#', (string) $v ) ? (string) $v : '' );
		Functions\when( 'wp_parse_url' )->alias( static fn ( $url, $part = -1 ) => parse_url( (string) $url, $part ) );
		Functions\when( 'untrailingslashit' )->alias( static fn ( $v ) => rtrim( (string) $v, '/\\' ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'get_option' )->alias( fn () => $this->saved );
	}

	private function store(): Store {
		return new Store( Connections::OPTION, array( 'connections' => array() ) );
	}

	public function test_site_addresses_are_cleaned(): void {
		$this->assertSame( 'https://example.com', Connections::cleanSite( ' example.com/ ' ) );
		$this->assertSame( 'http://a.test/blog', Connections::cleanSite( 'http://a.test/blog/' ) );
		$this->assertSame( '', Connections::cleanSite( '' ) );
		$this->assertSame( '', Connections::cleanSite( 'not a site' ) );
	}

	public function test_new_sites_get_ids_and_blank_rows_are_ignored(): void {
		$out = Connections::sanitize(
			array(
				'connections' => array(
					array( 'site' => 'https://a.test/', 'key' => ' adn_1 ', 'mode' => 'some', 'categories' => array( 'Hero', 'hero', '' ) ),
					array( 'site' => 'a.test', 'key' => 'adn_2' ),
					array( 'site' => '', 'key' => 'adn_3' ),
					array( 'site' => 'https://b.test', 'key' => 'adn_4', 'remove' => '1' ),
				),
			),
			$this->store()
		)['connections'];
		$this->assertCount( 1, $out, 'The same site once; blank and removed rows dropped.' );
		$this->assertMatchesRegularExpression( '/^c[0-9a-f]{8}$/', $out[0]['id'] );
		$this->assertSame( array( 'https://a.test', 'adn_1', 'some', array( 'hero' ), 1 ), array( $out[0]['site'], $out[0]['key'], $out[0]['mode'], $out[0]['categories'], $out[0]['trusted'] ) );
	}

	public function test_a_blank_key_keeps_the_saved_one(): void {
		$this->saved = array( 'connections' => array( array( 'id' => 'cabc12345', 'site' => 'https://a.test', 'key' => 'adn_saved', 'mode' => 'all', 'categories' => array(), 'trusted' => 0 ) ) );
		$out         = Connections::sanitize( array( 'connections' => array( array( 'id' => 'cabc12345', 'site' => 'https://a.test', 'key' => '', 'mode' => 'nonsense' ) ) ), $this->store() )['connections'];
		$this->assertSame( array( 'cabc12345', 'adn_saved', 'all' ), array( $out[0]['id'], $out[0]['key'], $out[0]['mode'] ) );

		$out = Connections::sanitize( array( 'connections' => array( array( 'id' => 'cabc12345', 'site' => 'https://a.test', 'key' => 'adn_new' ) ) ), $this->store() )['connections'];
		$this->assertSame( 'adn_new', $out[0]['key'] );

		$out = Connections::sanitize( array( 'connections' => array( array( 'id' => 'cforged00', 'site' => 'https://c.test', 'key' => '' ) ) ), $this->store() )['connections'];
		$this->assertNotSame( 'cforged00', $out[0]['id'], 'An unknown id is replaced.' );
		$this->assertSame( '', $out[0]['key'], 'And it gets no saved key.' );
	}

	public function test_scripts_are_trusted_only_when_the_saver_may_post_them(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$out = Connections::sanitize( array( 'connections' => array( array( 'site' => 'https://a.test', 'key' => 'k' ) ) ), $this->store() )['connections'];
		$this->assertSame( 0, $out[0]['trusted'] );
	}
}
