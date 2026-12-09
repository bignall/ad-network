<?php
/**
 * Ad Network's fields on connected sites (the rest is WP Site Sync's, tested there).
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Sharing\AdsReceiver;
use AdNetwork\Sharing\Sync;
use Brain\Monkey\Functions;

final class ConnectionsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'sanitize_title' )->alias( static fn ( $v ) => trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $v ) ), '-' ) );
		Functions\when( 'current_user_can' )->justReturn( true );
	}

	public function test_categories_and_mode_are_cleaned(): void {
		$out = ( new AdsReceiver() )->fields( array( 'mode' => 'some', 'categories' => array( 'Hero', 'hero', '' ) ), null );
		$this->assertSame( array( 'some', array( 'hero' ), 1 ), array( $out['mode'], $out['categories'], $out['trusted'] ) );
		$this->assertSame( 'all', ( new AdsReceiver() )->fields( array( 'mode' => 'nonsense' ), null )['mode'] );
	}

	public function test_scripts_are_trusted_only_when_the_saver_may_post_them(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( 0, ( new AdsReceiver() )->fields( array(), null )['trusted'] );
		$this->assertSame( array( 'trusted' ), ( new AdsReceiver() )->quietFields(), 'Saving as someone else alone doesn\'t sync.' );
	}

	public function test_the_names_ad_network_has_always_used(): void {
		$c = Sync::channel();
		$this->assertSame(
			array( 'adn_share_keys', 'adn_share', 'adn_share_status', 'adn_sync_connections', 'adn_quarter_hour', 'adn_share_allow_local', 'adn_', 'X-ADN-Key', 'adn-share' ),
			array( $c->keysOption(), $c->connectionsOption(), $c->statusOption(), $c->syncHook(), $c->schedule, $c->allowLocalFilter(), $c->keyPrefix(), $c->header(), $c->slug() )
		);
		$this->assertSame( 'https://example.com/wp-json/adn/v1/feed', $c->feedUrls( 'https://example.com/' )[0] );
	}
}
