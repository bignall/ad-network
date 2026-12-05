<?php
/**
 * Frequency caps: cleaning rules, reading the visitor's views, and which versions are left.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Caps;
use AdNetwork\Rest;

final class CapsTest extends TestCase {

	/** Three 250×250 versions and one 728×90. */
	private const VERSIONS = array(
		array( 'id' => 'a', 'size' => 'square' ),
		array( 'id' => 'b', 'size' => 'square' ),
		array( 'id' => 'c', 'size' => 'square' ),
		array( 'id' => 'd', 'size' => 'leaderboard' ),
	);

	private static function view( int $age, string $size, string $version ): array {
		return array( 'age' => $age, 'size' => $size, 'version' => $version );
	}

	private static function ids( array $versions ): array {
		return array_column( $versions, 'id' );
	}

	public function test_rules_are_cleaned(): void {
		$this->assertSame(
			array(
				array( 'limit' => 3, 'period' => 'day', 'per' => 'ad' ),
				array( 'limit' => 100, 'period' => 'hour', 'per' => 'size' ),
				array( 'limit' => 1, 'period' => 'week', 'per' => 'ad' ),
			),
			Caps::clean(
				array(
					array( 'limit' => '3', 'period' => 'day', 'per' => 'ad' ),
					array( 'limit' => 500, 'period' => 'hour', 'per' => 'size' ),
					array( 'limit' => 3, 'period' => 'day', 'per' => 'ad' ), // The same rule again.
					array( 'limit' => 0, 'period' => 'day', 'per' => 'ad' ),
					array( 'limit' => 2, 'period' => 'year', 'per' => 'ad' ),
					array( 'limit' => 2, 'period' => 'day', 'per' => 'visitor' ),
					array( 'limit' => 1, 'period' => 'week' ), // Counted for the whole ad by default.
					'junk',
				)
			)
		);
	}

	public function test_at_most_max_rules(): void {
		$rows = array();
		for ( $i = 1; $i <= Caps::MAX_RULES + 5; $i++ ) {
			$rows[] = array( 'limit' => $i, 'period' => 'day', 'per' => 'ad' );
		}
		$this->assertCount( Caps::MAX_RULES, Caps::clean( $rows ) );
	}

	public function test_window_is_the_longest_period(): void {
		$this->assertSame( 0, Caps::window( array() ) );
		$this->assertSame(
			WEEK_IN_SECONDS,
			Caps::window(
				array(
					array( 'limit' => 1, 'period' => 'hour', 'per' => 'ad' ),
					array( 'limit' => 5, 'period' => 'week', 'per' => 'size' ),
				)
			)
		);
	}

	public function test_whole_ad_cap_counts_every_view(): void {
		$rules = array( array( 'limit' => 3, 'period' => 'day', 'per' => 'ad' ) );
		$two   = array( self::view( 100, 'square', 'a' ), self::view( 200, 'leaderboard', 'd' ) );
		$this->assertSame( array( 'a', 'b', 'c', 'd' ), self::ids( Caps::allowed( self::VERSIONS, $rules, $two ) ) );
		$three = array_merge( $two, array( self::view( 300, 'square', 'b' ) ) );
		$this->assertSame( array(), Caps::allowed( self::VERSIONS, $rules, $three ), 'Seen 3 times today in any size.' );
	}

	public function test_views_older_than_the_period_dont_count(): void {
		$rules = array( array( 'limit' => 1, 'period' => 'hour', 'per' => 'ad' ) );
		$this->assertCount( 4, Caps::allowed( self::VERSIONS, $rules, array( self::view( HOUR_IN_SECONDS, 'square', 'a' ) ) ) );
		$this->assertCount( 0, Caps::allowed( self::VERSIONS, $rules, array( self::view( HOUR_IN_SECONDS - 1, 'square', 'a' ) ) ) );
	}

	public function test_per_size_cap_leaves_other_sizes(): void {
		$rules = array( array( 'limit' => 2, 'period' => 'day', 'per' => 'size' ) );
		$views = array( self::view( 10, 'square', 'a' ), self::view( 20, 'square', 'b' ) );
		$this->assertSame( array( 'd' ), self::ids( Caps::allowed( self::VERSIONS, $rules, $views ) ), 'Squares seen twice: only the leaderboard is left.' );
	}

	public function test_per_version_cap_leaves_other_versions(): void {
		$rules = array( array( 'limit' => 1, 'period' => 'day', 'per' => 'version' ) );
		$views = array( self::view( 10, 'square', 'a' ), self::view( 20, 'leaderboard', 'd' ) );
		$this->assertSame( array( 'b', 'c' ), self::ids( Caps::allowed( self::VERSIONS, $rules, $views ) ) );
	}

	public function test_every_rule_must_allow_it(): void {
		$rules = array(
			array( 'limit' => 5, 'period' => 'day', 'per' => 'ad' ),
			array( 'limit' => 1, 'period' => 'hour', 'per' => 'size' ),
		);
		$views = array( self::view( 60, 'square', 'a' ) );
		$this->assertSame( array( 'd' ), self::ids( Caps::allowed( self::VERSIONS, $rules, $views ) ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$views[] = self::view( 2 * HOUR_IN_SECONDS + $i, 'leaderboard', 'd' );
		}
		$this->assertSame( array(), Caps::allowed( self::VERSIONS, $rules, $views ), 'Six today: the daily cap is used up.' );
	}

	public function test_no_rules_or_no_views_allow_everything(): void {
		$this->assertSame( self::VERSIONS, Caps::allowed( self::VERSIONS, array(), array( self::view( 1, 'square', 'a' ) ) ) );
		$this->assertSame( self::VERSIONS, Caps::allowed( self::VERSIONS, array( array( 'limit' => 1, 'period' => 'day', 'per' => 'ad' ) ), array() ) );
	}

	public function test_views_from_a_request_are_cleaned(): void {
		$out = Caps::views(
			array(
				'23'  => array( array( 3600, 'square', 'c0' ), array( '-5', 'Bad Size!', 'A-1' ), array( 40 * DAY_IN_SECONDS, 'square', 'c0' ), 'junk', array( 'x' ) ),
				'0'   => array( array( 1, 'square', 'a' ) ),
				'abc' => array( array( 1, 'square', 'a' ) ),
				'7'   => 'junk',
				'8'   => array(),
			)
		);
		$this->assertSame(
			array(
				23 => array(
					array( 'age' => 3600, 'size' => 'square', 'version' => 'c0' ),
					array( 'age' => 0, 'size' => 'badsize', 'version' => 'a1' ),
				),
			),
			$out
		);
		$this->assertSame( array(), Caps::views( 'junk' ) );
	}

	public function test_views_keep_at_most_max_limit_per_ad(): void {
		$views = array();
		for ( $i = 0; $i < Caps::MAX_LIMIT + 50; $i++ ) {
			$views[] = array( $i, 'square', 'a' );
		}
		$this->assertCount( Caps::MAX_LIMIT, Caps::views( array( 5 => $views ) )[5] );
	}

	public function test_serving_leaves_out_capped_versions_and_ads(): void {
		$ads = array(
			array( 'id' => 1, 'sizes' => array( 'square', 'leaderboard' ), 'creatives' => self::VERSIONS, 'weight' => 3, 'caps' => array( array( 'limit' => 1, 'period' => 'day', 'per' => 'size' ) ) ),
			array( 'id' => 2, 'sizes' => array( 'square' ), 'creatives' => array( array( 'id' => 'x', 'size' => 'square' ) ), 'weight' => 3, 'caps' => array( array( 'limit' => 1, 'period' => 'day', 'per' => 'ad' ) ) ),
			array( 'id' => 3, 'sizes' => array( 'square' ), 'creatives' => array( array( 'id' => 'y', 'size' => 'square' ) ), 'weight' => 3, 'caps' => array() ),
		);
		$views = array(
			1 => array( self::view( 10, 'square', 'b' ) ),
			2 => array( self::view( 10, 'square', 'x' ) ),
			3 => array( self::view( 10, 'square', 'y' ) ),
		);
		$out = Rest::underCaps( $ads, $views );
		$this->assertSame( array( 1, 3 ), array_column( $out, 'id' ), 'Ad 2 is used up; ad 3 has no caps.' );
		$this->assertSame( array( 'leaderboard' ), $out[0]['sizes'] );
		$this->assertSame( array( 'd' ), self::ids( $out[0]['creatives'] ) );
	}
}
