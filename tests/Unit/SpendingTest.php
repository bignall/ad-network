<?php
/**
 * Spending: what views and clicks cost, and when a member's ad pauses.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Credits\Spending;
use AdNetwork\Tracking\Events;

final class SpendingTest extends TestCase {

	public function test_costs_in_thousandths(): void {
		$prices = array( 'views' => 5, 'click' => 2 );
		$this->assertSame( 5, Spending::cost( Events::VIEW, $prices ), '5 per 1,000 views is 5 thousandths each.' );
		$this->assertSame( 2000, Spending::cost( Events::CLICK, $prices ) );
		$this->assertSame( 0, Spending::cost( Events::VIEW, array( 'views' => 0, 'click' => 2 ) ) );
	}

	public function test_runs_with_credits_and_budget_left(): void {
		$this->assertSame( '', Spending::reason( true, 1, 0, 0, 0, 0 ) );
		$this->assertSame( '', Spending::reason( true, 5000, 9999, 10, 49999, 50 ), 'Just under both budgets.' );
	}

	public function test_pauses(): void {
		$this->assertSame( Spending::NO_TRACKING, Spending::reason( false, 5000, 0, 0, 0, 0 ), 'Nothing could be counted.' );
		$this->assertSame( Spending::NO_CREDITS, Spending::reason( true, 0, 0, 0, 0, 0 ) );
		$this->assertSame( Spending::NO_CREDITS, Spending::reason( true, -400, 0, 0, 0, 0 ), 'Owes more than the balance.' );
		$this->assertSame( Spending::DAILY_SPENT, Spending::reason( true, 5000, 10000, 10, 0, 0 ) );
		$this->assertSame( Spending::TOTAL_SPENT, Spending::reason( true, 5000, 10000, 10, 50000, 50 ), 'The total budget wins: it needs the member to act.' );
	}
}
