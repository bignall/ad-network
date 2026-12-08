<?php
/**
 * Showing another site's exchange ads: the loader's remote server, and taking the settings back
 * from the add-on.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Exchange\Partner;
use AdNetwork\Settings;
use Brain\Monkey\Functions;

final class PartnerTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		$this->options = array();
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'get_option' )->alias( fn ( $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
	}

	public function test_the_exchange_is_the_loaders_remote_server(): void {
		$this->assertNull( Partner::remote( null ) );
		$this->assertSame(
			array(
				'url'    => 'https://hub.example/wp-json/adn/v1/exchange/serve',
				'params' => array( 'site' => 3 ),
				'mix'    => 25,
			),
			Partner::remote( array( 'endpoint' => 'https://hub.example/wp-json/adn/v1/', 'site' => 3, 'mix' => 25 ) )
		);
	}

	public function test_settings_come_back_from_the_addon(): void {
		$this->options['adn_credits_settings'] = array( 'exchange_mix' => 40, 'exchange_hub' => 'https://hub.example/', 'price_views' => 2 );
		$this->options[ Settings::OPTION ]     = array( 'label' => 'Ad' );
		Partner::takeBack();
		$this->assertSame( 40, $this->options[ Settings::OPTION ]['exchange_mix'] );
		$this->assertSame( 'https://hub.example/', $this->options[ Settings::OPTION ]['exchange_hub'] );
		$this->assertArrayNotHasKey( 'price_views', $this->options[ Settings::OPTION ], 'Only the partner settings.' );
	}

	public function test_ad_networks_own_settings_win(): void {
		$this->options['adn_credits_settings'] = array( 'exchange_mix' => 40 );
		$this->options[ Settings::OPTION ]     = array( 'exchange_mix' => 10 );
		Partner::takeBack();
		$this->assertSame( 10, $this->options[ Settings::OPTION ]['exchange_mix'] );
	}
}
