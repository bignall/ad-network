<?php
/**
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Integrations\LinkCloaker;
use Brain\Monkey\Functions;

/**
 * The link plugin under its old and new names. Separate processes, as each defines constants and classes.
 */
final class LinkCloakerTest extends TestCase {

	private static function fake( string $namespace, string $post_type ): void {
		eval( "namespace {$namespace}; final class Links { const POST_TYPE = '{$post_type}'; static function cloakedUrl( int \$id, string \$subid = '' ): string { return \"/go/{\$id}/{\$subid}\"; } static function isDead( int \$id ): bool { return 9 === \$id; } }" ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
	}

	public function test_without_the_plugin(): void {
		Functions\when( 'post_type_exists' )->justReturn( false );
		$this->assertFalse( LinkCloaker::available() );
		$this->assertSame( '', LinkCloaker::url( 5 ) );
		$this->assertFalse( LinkCloaker::isDead( 9 ) );
		$this->assertSame( array(), LinkCloaker::choices() );
		$this->assertSame( 'bignall_ol_link', LinkCloaker::shortcode() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_offer_links(): void {
		self::fake( 'BignallOL', 'bignall_ol_link' );
		define( 'BIGNALL_OL_FILE', __FILE__ );
		$this->assertWorks( 'bignall_ol_link', 'bignall_ol_link' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_offer_link_cloaker(): void {
		self::fake( 'AffLinkCloaker', 'alc_link' );
		define( 'ALC_FILE', __FILE__ );
		$this->assertWorks( 'alc_link', 'alc_link' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_offer_links_waiting_for_the_old_plugin(): void {
		self::fake( 'BignallOL', 'bignall_ol_link' );
		self::fake( 'AffLinkCloaker', 'alc_link' );
		define( 'ALC_FILE', __FILE__ );
		$this->assertWorks( 'alc_link', 'alc_link' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_choices_list_every_link_and_keep_the_ads_own(): void {
		self::fake( 'BignallOL', 'bignall_ol_link' );
		define( 'BIGNALL_OL_FILE', __FILE__ );
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\when( 'get_the_title' )->alias( static fn ( int $id ): string => 'A &amp; ' . $id );
		Functions\when( 'get_post_type' )->alias( static fn ( int $id ) => array( 900 => 'bignall_ol_link', 901 => 'page' )[ $id ] ?? false );
		Functions\expect( 'get_posts' )->with( \Mockery::on( static fn ( array $args ): bool => -1 === $args['numberposts'] && 'publish' === $args['post_status'] ) )->andReturn( array( (object) array( 'ID' => 5 ), (object) array( 'ID' => 7 ) ) );

		$all = array( 5 => 'A & 5', 7 => 'A & 7' );
		$this->assertSame( $all, LinkCloaker::choices() );
		$this->assertSame( $all, LinkCloaker::choices( 7 ) );
		$this->assertSame( array( 900 => 'A & 900 (not published)' ) + $all, LinkCloaker::choices( 900 ), 'Its own link stays when unpublished.' );
		$this->assertSame( $all, LinkCloaker::choices( 901 ), 'Not a link.' );
		$this->assertSame( $all, LinkCloaker::choices( 902 ), 'Deleted.' );
	}

	private function assertWorks( string $post_type, string $shortcode ): void {
		Functions\when( 'post_type_exists' )->alias( static fn ( string $type ): bool => $type === $post_type );
		Functions\when( 'get_post_status' )->alias( static fn ( int $id ): string => 6 === $id ? 'draft' : 'publish' );
		$this->assertTrue( LinkCloaker::available() );
		$this->assertSame( $post_type, LinkCloaker::postType() );
		$this->assertSame( $shortcode, LinkCloaker::shortcode() );
		$this->assertSame( '/go/5/adn-1', LinkCloaker::url( 5, 'adn-1' ) );
		$this->assertSame( '', LinkCloaker::url( 6 ) );
		$this->assertTrue( LinkCloaker::isDead( 9 ) );
		$this->assertFalse( LinkCloaker::isDead( 5 ) );
	}
}
