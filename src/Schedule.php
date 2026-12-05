<?php
/**
 * Ad schedules: when a published ad runs.
 *
 * Every part is optional, and an ad with no schedule runs whenever it's published:
 *
 *   - start / end: a date and time (stored as Unix timestamps). The ad runs from start until end.
 *   - days: the days of the week it runs (0 = Sunday ... 6 = Saturday); none means every day.
 *   - from / to: the hours it runs each day, as minutes after midnight, e.g. 540 / 1020 for 9:00 to
 *     17:00. "to" is not included. If "from" is later than "to" the hours run past midnight (22:00
 *     to 02:00); then the day is the day it started, so a Friday 22:00 to 02:00 slot runs into
 *     Saturday morning.
 *
 * Days and hours are in the site's time zone (Settings → General). The schedule is checked each
 * time ads are picked, so an ad starts and stops on time even behind a page cache.
 *
 * Stored in meta _adn_schedule:
 *
 *   { start: 1767225600, end: 0, days: [ 1, 2, 3, 4, 5 ], from: 540, to: 1020 }
 *
 * The checks are pure logic, so they're unit-tested directly.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

final class Schedule {

	public const META = '_adn_schedule';

	/** Minutes in a day. */
	private const DAY_MINUTES = 1440;

	/** When the ad isn't running: not yet, ended, or outside its days or hours. */
	public const NOT_YET   = 'not_yet';
	public const ENDED     = 'ended';
	public const OFF_HOURS = 'off_hours';

	/**
	 * An ad's schedule (empty parts: always).
	 *
	 * @return array{start: int, end: int, days: list<int>, from: int, to: int}
	 */
	public static function get( int $ad_id ): array {
		$row = get_post_meta( $ad_id, self::META, true );
		return self::clean( is_array( $row ) ? $row : array() );
	}

	/**
	 * Save an ad's schedule (an empty one removes it).
	 *
	 * @param array<string, mixed> $row Schedule.
	 */
	public static function set( int $ad_id, array $row ): void {
		$row = self::clean( $row );
		if ( self::isEmpty( $row ) ) {
			delete_post_meta( $ad_id, self::META );
		} else {
			update_post_meta( $ad_id, self::META, $row );
		}
	}

	/**
	 * A schedule in a standard shape. An end before the start is dropped; so are hours that start
	 * and end at the same time (that's all day), and a set of days that has every day.
	 *
	 * @param array<string, mixed> $row Schedule.
	 * @return array{start: int, end: int, days: list<int>, from: int, to: int}
	 */
	public static function clean( array $row ): array {
		$start = max( 0, (int) ( $row['start'] ?? 0 ) );
		$end   = max( 0, (int) ( $row['end'] ?? 0 ) );
		if ( $start && $end && $end <= $start ) {
			$end = 0;
		}
		$days = array();
		foreach ( (array) ( $row['days'] ?? array() ) as $day ) {
			if ( is_numeric( $day ) && (int) $day >= 0 && (int) $day <= 6 ) {
				$days[ (int) $day ] = true;
			}
		}
		ksort( $days );
		$days = 7 === count( $days ) ? array() : array_keys( $days );
		$from = self::minutes( $row['from'] ?? 0 );
		$to   = self::minutes( $row['to'] ?? 0 );
		if ( $from === $to ) {
			$from = 0;
			$to   = 0;
		}
		return array(
			'start' => $start,
			'end'   => $end,
			'days'  => $days,
			'from'  => $from,
			'to'    => $to,
		);
	}

	/**
	 * Whether a schedule leaves the ad running all the time.
	 *
	 * @param array{start: int, end: int, days: list<int>, from: int, to: int} $schedule
	 */
	public static function isEmpty( array $schedule ): bool {
		return ! $schedule['start'] && ! $schedule['end'] && ! $schedule['days'] && $schedule['from'] === $schedule['to'];
	}

	/**
	 * Why the ad isn't running at a moment, or '' if it is.
	 *
	 * @param array{start: int, end: int, days: list<int>, from: int, to: int} $schedule
	 * @param int                                                            $now      Unix time.
	 * @param \DateTimeZone                                                  $tz       The site's time zone.
	 */
	public static function status( array $schedule, int $now, \DateTimeZone $tz ): string {
		if ( $schedule['start'] && $now < $schedule['start'] ) {
			return self::NOT_YET;
		}
		if ( $schedule['end'] && $now >= $schedule['end'] ) {
			return self::ENDED;
		}
		if ( ! $schedule['days'] && $schedule['from'] === $schedule['to'] ) {
			return '';
		}

		$local  = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $tz );
		$day    = (int) $local->format( 'w' );
		$minute = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		$from   = $schedule['from'];
		$to     = $schedule['to'];

		if ( $from === $to ) {
			// Whole days.
			return in_array( $day, $schedule['days'], true ) ? '' : self::OFF_HOURS;
		}
		if ( $from < $to ) {
			$in = $minute >= $from && $minute < $to;
		} elseif ( $minute >= $from ) {
			$in = true; // Past midnight hours, the evening part: today.
		} elseif ( $minute < $to ) {
			$in  = true; // The early morning part: it started yesterday.
			$day = ( $day + 6 ) % 7;
		} else {
			$in = false;
		}
		if ( ! $in ) {
			return self::OFF_HOURS;
		}
		return ! $schedule['days'] || in_array( $day, $schedule['days'], true ) ? '' : self::OFF_HOURS;
	}

	/**
	 * Whether the ad is running at a moment.
	 *
	 * @param array{start: int, end: int, days: list<int>, from: int, to: int} $schedule
	 */
	public static function isRunning( array $schedule, int $now, \DateTimeZone $tz ): bool {
		return '' === self::status( $schedule, $now, $tz );
	}

	/**
	 * "09:30" (or minutes) to minutes after midnight, 0–1439.
	 *
	 * @param mixed $value Time.
	 */
	public static function minutes( mixed $value ): int {
		if ( is_string( $value ) && preg_match( '/^(\d{1,2}):(\d{2})$/', trim( $value ), $m ) ) {
			$value = (int) $m[1] * 60 + (int) $m[2];
		}
		return is_numeric( $value ) ? max( 0, min( self::DAY_MINUTES - 1, (int) $value ) ) : 0;
	}

	/** Minutes after midnight as "09:30". */
	public static function time( int $minutes ): string {
		return sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 );
	}

	/**
	 * Day choices for the editor, starting on the site's first day of the week.
	 *
	 * @return array<int, string>
	 */
	public static function dayChoices(): array {
		global $wp_locale;
		$first = (int) get_option( 'start_of_week', 1 );
		$out   = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$day         = ( $first + $i ) % 7;
			$out[ $day ] = $wp_locale ? $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $day ) ) : (string) $day;
		}
		return $out;
	}
}
