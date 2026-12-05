<?php
/**
 * Reading and cleaning ads files and feeds from other sites.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Sharing\Importer;
use Brain\Monkey\Functions;

final class ImporterTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn ( $v ) => trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $v ) ), '-' ) );
		Functions\when( 'sanitize_file_name' )->alias( static fn ( $v ) => preg_replace( '/[^A-Za-z0-9._\-]/', '', (string) $v ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( $v ) => strip_tags( (string) $v ) );
		Functions\when( 'esc_url_raw' )->alias( static fn ( $v ) => preg_match( '#^https?://#', (string) $v ) ? (string) $v : '' );
	}

	public function test_parse_accepts_only_ads_files(): void {
		$this->assertInstanceOf( \WP_Error::class, Importer::parse( 'not json' ) );
		$this->assertInstanceOf( \WP_Error::class, Importer::parse( '{"format":"something-else","ads":[]}' ) );
		$this->assertInstanceOf( \WP_Error::class, Importer::parse( '{"format":"ad-network/ads"}' ), 'No ads list.' );
		$newer = Importer::parse( '{"format":"ad-network/ads","version":99,"ads":[]}' );
		$this->assertInstanceOf( \WP_Error::class, $newer );
		$this->assertSame( 'adn_import_version', $newer->get_error_code() );
		$ok = Importer::parse( '{"format":"ad-network/ads","version":1,"ads":[{"uid":"a:1"}]}' );
		$this->assertIsArray( $ok );
		$this->assertCount( 1, $ok['ads'] );
	}

	public function test_feed_addresses(): void {
		$this->assertSame(
			array( 'https://example.com/blog/wp-json/adn/v1/feed', 'https://example.com/blog/?rest_route=/adn/v1/feed' ),
			Importer::feedUrls( 'https://example.com/blog/' )
		);
	}

	public function test_image_ad_is_cleaned(): void {
		$ad = Importer::clean(
			array(
				'uid'        => 'example.com:42<script>',
				'title'      => 'Banner',
				'type'       => 'image',
				'size'       => array( 'key' => 'Medium_Rectangle!', 'label' => '<b>Medium</b>', 'width' => 300, 'height' => 99999, 'format' => 'rectangle' ),
				'url'        => 'https://shop.example/buy',
				'rating'     => 9,
				'categories' => array( 'Hero', 'hero', '', 'Side Bar' ),
				'image'      => array( 'url' => 'https://example.com/banner.png', 'alt' => 'A <i>banner</i>', 'name' => '../banner.png' ),
			)
		);
		$this->assertNotNull( $ad );
		$this->assertSame( 'example.com:42script', $ad['uid'] );
		$this->assertCount( 1, $ad['sizes'], 'A feed from before 0.13.0: its one size.' );
		$size = $ad['sizes'][0];
		$this->assertSame( array( 'medium_rectangle', 'Medium', 300, 3000 ), array( $size['size']['key'], $size['size']['label'], $size['size']['width'], $size['size']['height'] ) );
		$this->assertSame( 5, $ad['rating'] );
		$this->assertSame( array( 'hero', 'side-bar' ), $ad['categories'] );
		$this->assertSame( array( 'A banner', '..banner.png' ), array( $size['image']['alt'], $size['image']['name'] ) );
	}

	public function test_several_sizes_are_read_and_incomplete_ones_left_out(): void {
		$ad = Importer::clean(
			array(
				'uid'   => 'a:1',
				'url'   => 'https://shop.example',
				// The old fields (the first size) are ignored when sizes are given.
				'type'  => 'image',
				'size'  => array( 'key' => 'leaderboard' ),
				'image' => array( 'url' => 'https://a.example/x.png' ),
				'sizes' => array(
					array( 'id' => '3F9C!', 'size' => array( 'key' => 'leaderboard', 'width' => 728, 'height' => 90 ), 'type' => 'image', 'image' => array( 'url' => 'https://a.example/x.png' ) ),
					array( 'size' => array( 'key' => 'medium_rectangle', 'width' => 300, 'height' => 250 ), 'type' => 'html', 'html' => '<p>Hi</p>', 'third_party' => true ),
					array( 'size' => array( 'key' => 'square' ), 'type' => 'image', 'image' => array() ),
					array( 'size' => array( 'key' => 'leaderboard', 'width' => 728, 'height' => 90 ), 'type' => 'html', 'html' => 'twice' ),
					array( 'size' => array(), 'type' => 'html', 'html' => 'no size' ),
				),
			)
		);
		$this->assertSame( array( 'leaderboard', 'medium_rectangle', 'leaderboard' ), array_map( static fn ( $s ) => $s['size']['key'], $ad['sizes'] ), 'A size can come more than once.' );
		$this->assertSame( array( 'image', 'html', 'html' ), array_column( $ad['sizes'], 'type' ) );
		$this->assertTrue( $ad['sizes'][1]['third_party'] );
		$this->assertSame( array( '3f9c', '', '' ), array_column( $ad['sizes'], 'id' ), 'Version ids kept, cleaned.' );
	}

	public function test_incomplete_ads_are_refused(): void {
		$base = array(
			'uid'   => 'a:1',
			'type'  => 'image',
			'size'  => array( 'key' => 'leaderboard' ),
			'url'   => 'https://shop.example',
			'image' => array( 'url' => 'https://a.example/x.png' ),
		);
		$this->assertNotNull( Importer::clean( $base ) );
		$this->assertNull( Importer::clean( array_merge( $base, array( 'uid' => '' ) ) ), 'No uid.' );
		$this->assertNull( Importer::clean( array_merge( $base, array( 'size' => array() ) ) ), 'No size.' );
		$this->assertNotNull( Importer::clean( array_merge( $base, array( 'size' => array( 'width' => 10, 'height' => 20 ) ) ) ), 'A size by dimensions alone.' );
		$this->assertNull( Importer::clean( array_merge( $base, array( 'url' => 'javascript:alert(1)' ) ) ), 'No usable link.' );
		$this->assertNull( Importer::clean( array_merge( $base, array( 'image' => array() ) ) ), 'No image.' );
		$this->assertNotNull( Importer::clean( array_merge( $base, array( 'image' => array( 'data' => 'iVBORw0KGgo=' ) ) ) ), 'An embedded image.' );
		$this->assertNull( Importer::clean( array_merge( $base, array( 'type' => 'html', 'html' => '  ' ) ) ), 'Empty HTML.' );
		$html = Importer::clean( array_merge( $base, array( 'type' => 'html', 'html' => '<p>Hi</p>', 'url' => '', 'image' => array() ) ) );
		$this->assertSame( 'html', $html['sizes'][0]['type'] ?? null, 'An HTML ad needs no link or image.' );
		$this->assertNull( Importer::clean( array_merge( $base, array( 'sizes' => array() ) ) ), 'No sizes in the list.' );
	}

	public function test_missing_rating_gets_the_default(): void {
		$ad = Importer::clean( array( 'uid' => 'a:1', 'type' => 'html', 'html' => 'x', 'size' => array( 'key' => 'square' ) ) );
		$this->assertSame( 3, $ad['rating'] );
		$this->assertFalse( $ad['sizes'][0]['third_party'] );
	}
}
