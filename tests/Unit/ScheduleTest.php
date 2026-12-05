<?php
/**
 * Ad schedules: cleaning, and whether an ad runs at a moment.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Rest;
use AdNetwork\Schedule;

final class ScheduleTest extends TestCase {

	private static function tz(): \DateTimeZone {
		return new \DateTimeZone( 'America/New_York' );
	}

	/** Unix time of a local date and time in the test time zone. */
	private static function local( string $local ): int {
		return ( new \DateTimeImmutable( $local, self::tz() ) )->getTimestamp();
	}

	private static function schedule( array $row ): array {
		return Schedule::clean( $row );
	}

	public function test_schedules_are_cleaned(): void {
		$this->assertSame(
			array( 'start' => 100, 'end' => 0, 'days' => array( 1, 5 ), 'from' => 570, 'to' => 1020 ),
			Schedule::clean( array( 'start' => '100', 'end' => 50, 'days' => array( 5, '1', 9, -1, 'x', 1 ), 'from' => '09:30', 'to' => 1020 ) ),
			'An end before the start is dropped; odd days are dropped.'
		);
		$this->assertSame(
			array( 'start' => 0, 'end' => 0, 'days' => array(), 'from' => 0, 'to' => 0 ),
			Schedule::clean( array( 'days' => range( 0, 6 ), 'from' => '10:00', 'to' => '10:00' ) ),
			'Every day is no days; the same from and to is all day.'
		);
		$this->assertTrue( Schedule::isEmpty( Schedule::clean( array() ) ) );
		$this->assertFalse( Schedule::isEmpty( Schedule::clean( array( 'days' => array( 1 ) ) ) ) );
	}

	public function test_minutes_and_time(): void {
		$this->assertSame( 570, Schedule::minutes( '9:30' ) );
		$this->assertSame( 1439, Schedule::minutes( 5000 ) );
		$this->assertSame( 0, Schedule::minutes( 'noon' ) );
		$this->assertSame( '09:05', Schedule::time( 545 ) );
	}

	public function test_start_and_end(): void {
		$s = self::schedule( array( 'start' => self::local( '2026-12-01 09:00' ), 'end' => self::local( '2026-12-25 00:00' ) ) );
		$this->assertSame( Schedule::NOT_YET, Schedule::status( $s, self::local( '2026-12-01 08:59' ), self::tz() ) );
		$this->assertSame( '', Schedule::status( $s, self::local( '2026-12-01 09:00' ), self::tz() ) );
		$this->assertSame( '', Schedule::status( $s, self::local( '2026-12-24 23:59' ), self::tz() ) );
		$this->assertSame( Schedule::ENDED, Schedule::status( $s, self::local( '2026-12-25 00:00' ), self::tz() ), 'The end is not included.' );
	}

	public function test_days_of_the_week_in_the_sites_time_zone(): void {
		$weekdays = self::schedule( array( 'days' => array( 1, 2, 3, 4, 5 ) ) );
		$this->assertTrue( Schedule::isRunning( $weekdays, self::local( 'Friday 2026-12-11 23:30' ), self::tz() ) );
		$this->assertFalse( Schedule::isRunning( $weekdays, self::local( 'Saturday 2026-12-12 00:30' ), self::tz() ) );
		$this->assertSame( Schedule::OFF_HOURS, Schedule::status( $weekdays, self::local( '2026-12-13 12:00' ), self::tz() ), 'Sunday.' );
		// 03:00 UTC on Saturday is still Friday evening in New York.
		$this->assertTrue( Schedule::isRunning( $weekdays, ( new \DateTimeImmutable( '2026-12-12 03:00', new \DateTimeZone( 'UTC' ) ) )->getTimestamp(), self::tz() ) );
	}

	public function test_hours(): void {
		$office = self::schedule( array( 'from' => '09:00', 'to' => '17:00' ) );
		$this->assertFalse( Schedule::isRunning( $office, self::local( '2026-12-08 08:59' ), self::tz() ) );
		$this->assertTrue( Schedule::isRunning( $office, self::local( '2026-12-08 09:00' ), self::tz() ) );
		$this->assertTrue( Schedule::isRunning( $office, self::local( '2026-12-08 16:59' ), self::tz() ) );
		$this->assertFalse( Schedule::isRunning( $office, self::local( '2026-12-08 17:00' ), self::tz() ), '"to" is not included.' );
	}

	public function test_hours_past_midnight_belong_to_the_day_they_start(): void {
		$friday_nights = self::schedule( array( 'days' => array( 5 ), 'from' => '22:00', 'to' => '02:00' ) );
		$this->assertFalse( Schedule::isRunning( $friday_nights, self::local( 'Friday 2026-12-11 21:59' ), self::tz() ) );
		$this->assertTrue( Schedule::isRunning( $friday_nights, self::local( 'Friday 2026-12-11 23:00' ), self::tz() ) );
		$this->assertTrue( Schedule::isRunning( $friday_nights, self::local( 'Saturday 2026-12-12 01:30' ), self::tz() ), 'Friday night, after midnight.' );
		$this->assertFalse( Schedule::isRunning( $friday_nights, self::local( 'Saturday 2026-12-12 02:00' ), self::tz() ) );
		$this->assertFalse( Schedule::isRunning( $friday_nights, self::local( 'Saturday 2026-12-12 23:00' ), self::tz() ), 'Saturday night is not a Friday.' );
		$this->assertFalse( Schedule::isRunning( $friday_nights, self::local( 'Friday 2026-12-11 01:00' ), self::tz() ), 'Early Friday belongs to Thursday night.' );
	}

	public function test_no_schedule_always_runs(): void {
		$this->assertTrue( Schedule::isRunning( Schedule::clean( array() ), 0, self::tz() ) );
	}

	public function test_serving_leaves_out_ads_not_running(): void {
		$now = self::local( '2026-12-08 12:00' ); // A Tuesday.
		$ads = array(
			array( 'id' => 1, 'schedule' => array( 'start' => 0, 'end' => 0, 'days' => array(), 'from' => 0, 'to' => 0 ) ),
			array( 'id' => 2, 'schedule' => array( 'start' => 0, 'end' => $now - 1, 'days' => array(), 'from' => 0, 'to' => 0 ) ),
			array( 'id' => 3, 'schedule' => array( 'start' => 0, 'end' => 0, 'days' => array( 2 ), 'from' => 0, 'to' => 0 ) ),
			array( 'id' => 4, 'schedule' => array( 'start' => 0, 'end' => 0, 'days' => array( 6 ), 'from' => 0, 'to' => 0 ) ),
			array( 'id' => 5 ), // Cached before schedules existed.
		);
		$this->assertSame( array( 1, 3, 5 ), array_column( Rest::running( $ads, $now, self::tz() ), 'id' ) );
	}
}
