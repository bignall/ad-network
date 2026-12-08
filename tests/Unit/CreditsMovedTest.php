<?php
/**
 * Credits moved to the add-on: which settings are put aside, and when the notice shows.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\CreditsMoved;
use Brain\Monkey\Functions;

final class CreditsMovedTest extends TestCase {

	public function test_only_the_moved_settings_are_picked(): void {
		$picked = CreditsMoved::pick(
			array(
				'label'          => 'Advertisement',
				'price_views'    => 5,
				'exchange_on'    => 1,
				'exchange_key'   => 'never kept',
				'review_email'   => 'a@example.com',
			)
		);
		$this->assertSame( array( 'price_views' => 5, 'exchange_on' => 1 ), $picked );
	}

	public function test_a_changed_setting_means_it_was_used(): void {
		$this->assertTrue( CreditsMoved::used( array( 'price_click' => '2' ) ) );
		$this->assertTrue( CreditsMoved::used( array( 'exchange_share' => 50 ) ) );
	}

	public function test_a_joined_exchange_means_it_was_used(): void {
		Functions\when( 'get_option' )->justReturn( array( 'site' => 1 ) );
		$this->assertTrue( CreditsMoved::used( array( 'exchange_share' => 70, 'allowance_every' => 'month' ) ) );
	}
}
