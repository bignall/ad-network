<?php
/**
 * Content sources: weighted sampling and settings.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Sources\Sources;
use AdNetwork\Sources\WeightedSample;

final class SourcesTest extends TestCase {

	public function test_recency_halves_every_half_life(): void {
		$this->assertSame( 1.0, WeightedSample::recency( 0, 7 ) );
		$this->assertEqualsWithDelta( 0.5, WeightedSample::recency( 7, 7 ), 1e-9 );
		$this->assertEqualsWithDelta( 0.25, WeightedSample::recency( 14, 7 ), 1e-9 );
		$this->assertSame( 1.0, WeightedSample::recency( 100, 0 ), 'Half-life 0 means no preference.' );
		$this->assertSame( 1.0, WeightedSample::recency( -3, 7 ), 'Future items count as new.' );
	}

	public function test_pick_never_repeats_and_respects_count(): void {
		$sampler = new WeightedSample();
		for ( $i = 0; $i < 50; $i++ ) {
			$picked = $sampler->pick( array( 'a' => 1.0, 'b' => 2.0, 'c' => 0.5, 'd' => 0.0 ), 3 );
			$this->assertCount( 3, $picked );
			$this->assertCount( 3, array_unique( $picked ) );
			$this->assertNotContains( 'd', $picked, 'Weight 0 is never picked.' );
		}
		$this->assertSame( array(), $sampler->pick( array( 'a' => 1.0 ), 0 ) );
		$this->assertCount( 1, $sampler->pick( array( 'a' => 1.0 ), 5 ) );
	}

	public function test_weights_shape_the_distribution(): void {
		$sampler = new WeightedSample();
		$counts  = array( 'new' => 0, 'old' => 0 );
		for ( $i = 0; $i < 6000; $i++ ) {
			++$counts[ $sampler->pick( array( 'new' => 1.0, 'old' => 0.25 ), 1 )[0] ];
		}
		// Expect about 4:1.
		$this->assertGreaterThan( 3.3, $counts['new'] / $counts['old'] );
		$this->assertLessThan( 4.9, $counts['new'] / $counts['old'] );
	}

	public function test_choose_orders_newest_first_and_favours_recent(): void {
		$now   = 1_800_000_000;
		$items = array();
		for ( $d = 0; $d < 30; $d++ ) {
			$items[] = array( 'id' => $d, 'time' => $now - $d * DAY_IN_SECONDS );
		}
		$sampler = new WeightedSample();
		$recent  = 0;
		for ( $i = 0; $i < 300; $i++ ) {
			$picked = Sources::choose( $items, 5, 3.0, $sampler, $now );
			$this->assertCount( 5, $picked );
			$sorted = $picked;
			sort( $sorted );
			$this->assertSame( $sorted, $picked, 'Newest (smallest age) first.' );
			$recent += count( array_filter( $picked, static fn ( $id ): bool => $id < 10 ) );
		}
		// With a 3-day half-life almost everything comes from the newest 10 days.
		$this->assertGreaterThan( 0.85, $recent / 1500 );
	}

	public function test_choose_with_no_preference_spreads_out(): void {
		$now   = 1_800_000_000;
		$items = array();
		for ( $d = 0; $d < 30; $d++ ) {
			$items[] = array( 'id' => $d, 'time' => $now - $d * DAY_IN_SECONDS );
		}
		$old = 0;
		for ( $i = 0; $i < 300; $i++ ) {
			$old += count( array_filter( Sources::choose( $items, 5, 0.0, new WeightedSample(), $now ), static fn ( $id ): bool => $id >= 15 ) );
		}
		$this->assertGreaterThan( 0.35, $old / 1500 );
	}

	public function test_settings_are_cleaned_and_unregistered_sources_kept(): void {
		$out = Sources::sanitizeSettings(
			array(
				'pulse-question/recent-answers' => array( 'pool' => '30', 'half_life' => '3.5' ),
				'pulse-question/past-questions' => array( 'pool' => '30', 'all' => '1', 'half_life' => '-2' ),
				'Bad Key!<x>'                   => array( 'pool' => '99999', 'half_life' => '1' ),
			),
			array( 'other/source' => array( 'pool' => 10, 'half_life' => 2 ) )
		);
		$this->assertSame( array( 'pool' => 10, 'half_life' => 2.0 ), $out['other/source'] );
		$this->assertSame( array( 'pool' => 30, 'half_life' => 3.5 ), $out['pulse-question/recent-answers'] );
		$this->assertSame( array( 'pool' => 0, 'half_life' => 0.0 ), $out['pulse-question/past-questions'] );
		$this->assertSame( array( 'pool' => Sources::MAX_POOL, 'half_life' => 1.0 ), $out['badkeyx'] );
	}
}
