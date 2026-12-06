<?php
/**
 * Earning credits: the daily limit, ad earnings and allowance dates.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Credits\Allowance;
use AdNetwork\Credits\Earning;

final class EarningTest extends TestCase {

	public function test_daily_limit(): void {
		$this->assertSame( 5, Earning::underLimit( 5, 0, 0 ), 'No limit.' );
		$this->assertSame( 5, Earning::underLimit( 5, 10, 20 ) );
		$this->assertSame( 2, Earning::underLimit( 5, 18, 20 ), 'Only what fits.' );
		$this->assertSame( 0, Earning::underLimit( 5, 20, 20 ), 'Reached.' );
		$this->assertSame( 0, Earning::underLimit( 5, 25, 20 ), 'Past it (the limit was lowered).' );
	}

	public function test_ad_earnings_carry_fractions(): void {
		$this->assertSame( array( 0, 500 ), Earning::fromAds( 250, 0, 2, 0, 0 ), '250 views at 2 per 1,000 is half a credit.' );
		$this->assertSame( array( 1, 0 ), Earning::fromAds( 250, 0, 2, 0, 500 ), 'The half carried over makes one.' );
		$this->assertSame( array( 11, 400 ), Earning::fromAds( 1200, 3, 2, 3, 0 ), "2.4 from views (0.4 carried) and 9 from clicks." );
		$this->assertSame( array( 6, 0 ), Earning::fromAds( 0, 2, 5, 3, 0 ), 'Clicks only.' );
		$this->assertSame( array( 0, 0 ), Earning::fromAds( 1000, 1, 0, 0, 0 ), 'Off.' );
	}

	private function siteTime( string $when ): \DateTimeImmutable {
		return new \DateTimeImmutable( $when, new \DateTimeZone( 'America/Los_Angeles' ) );
	}

	public function test_allowance_dates(): void {
		$now = $this->siteTime( '2026-12-05 15:30' ); // A Saturday.
		$this->assertSame( '2026-12-06 00:00', Allowance::nextStart( 'day', 0, $now )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2026-12-07 00:00', Allowance::nextStart( 'week', 0, $now, 1 )->format( 'Y-m-d H:i' ), 'Weeks starting Monday.' );
		$this->assertSame( '2026-12-06 00:00', Allowance::nextStart( 'week', 0, $now, 0 )->format( 'Y-m-d H:i' ), 'Weeks starting Sunday.' );
		$this->assertSame( '2026-12-12 00:00', Allowance::nextStart( 'week', 0, $now, 6 )->format( 'Y-m-d H:i' ), 'Today is the first day: next week.' );
		$this->assertSame( '2027-01-01 00:00', Allowance::nextStart( 'month', 0, $now )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2027-01-01 00:00', Allowance::nextStart( 'year', 0, $now )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2026-12-15 00:00', Allowance::nextStart( 'days', 10, $now )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2026-02-01 00:00', Allowance::nextStart( 'month', 0, $this->siteTime( '2026-01-31 08:00' ) )->format( 'Y-m-d H:i' ), 'From the 31st, no month is skipped.' );
		$this->assertSame( 'America/Los_Angeles', Allowance::nextStart( 'day', 0, $now )->getTimezone()->getName(), 'In the site\'s time zone.' );
	}

	public function test_allowance_labels(): void {
		$this->assertSame( 'Monthly allowance', Allowance::label( 'month', 0 ) );
		$this->assertSame( 'Allowance (every 10 days)', Allowance::label( 'days', 10 ) );
	}
}
