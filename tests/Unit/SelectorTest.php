<?php
/**
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Serving\Selector;

final class SelectorTest extends TestCase {

	private function ads(): array {
		return array(
			array( 'id' => 1, 'size' => 'leaderboard', 'weight' => 10 ),
			array( 'id' => 2, 'size' => 'leaderboard', 'weight' => 30 ),
			array( 'id' => 3, 'size' => 'medium_rectangle', 'weight' => 10 ),
		);
	}

	public function test_picks_only_matching_size(): void {
		$selector = new Selector( $this->ads() );
		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertSame( 3, $selector->fill( array( 's1' => 'medium_rectangle' ) )['s1'] );
		}
	}

	public function test_empty_when_no_ad_fits(): void {
		$selector = new Selector( $this->ads() );
		$this->assertNull( $selector->fill( array( 's1' => 'half_page' ) )['s1'] );
	}

	public function test_never_repeats_an_ad_on_one_page(): void {
		$selector = new Selector( $this->ads() );
		$result   = $selector->fill( array( 'a' => 'leaderboard', 'b' => 'leaderboard', 'c' => 'leaderboard' ) );
		$this->assertEqualsCanonicalizing( array( 1, 2 ), array( $result['a'], $result['b'] ) );
		$this->assertNull( $result['c'] );
	}

	public function test_respects_excluded_ads(): void {
		$selector = new Selector( $this->ads() );
		$this->assertSame( 1, $selector->fill( array( 's' => 'leaderboard' ), array( 2 ) )['s'] );
	}

	public function test_weight_boundaries(): void {
		// Total weight 40: rolls 1–10 pick ad 1, 11–40 pick ad 2.
		$candidates = array_slice( $this->ads(), 0, 2 );
		$this->assertSame( 1, ( new Selector( array(), static fn () => 1 ) )->pick( $candidates ) );
		$this->assertSame( 1, ( new Selector( array(), static fn () => 10 ) )->pick( $candidates ) );
		$this->assertSame( 2, ( new Selector( array(), static fn () => 11 ) )->pick( $candidates ) );
		$this->assertSame( 2, ( new Selector( array(), static fn () => 40 ) )->pick( $candidates ) );
	}

	public function test_weights_shape_the_distribution(): void {
		$selector = new Selector( $this->ads() );
		$counts   = array( 1 => 0, 2 => 0 );
		for ( $i = 0; $i < 4000; $i++ ) {
			++$counts[ $selector->fill( array( 's' => 'leaderboard' ) )['s'] ];
		}
		// Expect about 1:3. Loose bounds keep the test from flaking.
		$this->assertGreaterThan( 2.2, $counts[2] / $counts[1] );
		$this->assertLessThan( 4.0, $counts[2] / $counts[1] );
	}

	private function categorized(): array {
		return array(
			array( 'id' => 1, 'size' => 'leaderboard', 'weight' => 3, 'categories' => array( 'hero' ) ),
			array( 'id' => 2, 'size' => 'medium_rectangle', 'weight' => 3, 'categories' => array( 'hero', 'footer' ) ),
			array( 'id' => 3, 'size' => 'leaderboard', 'weight' => 3, 'categories' => array( 'footer' ) ),
			array( 'id' => 4, 'size' => 'leaderboard', 'weight' => 3 ),
		);
	}

	public function test_category_any_size_picks_only_that_category(): void {
		$selector = new Selector( $this->categorized() );
		$seen     = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$seen[ $selector->fill( array( 's' => array( 'size' => 'any', 'category' => 'hero' ) ) )['s'] ] = true;
		}
		ksort( $seen );
		$this->assertSame( array( 1, 2 ), array_keys( $seen ) );
	}

	public function test_category_and_size_together(): void {
		$selector = new Selector( $this->categorized() );
		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertSame( 3, $selector->fill( array( 's' => array( 'size' => 'leaderboard', 'category' => 'footer' ) ) )['s'] );
		}
	}

	public function test_empty_size_means_any_size(): void {
		$selector = new Selector( $this->categorized() );
		$this->assertSame( 3, $selector->fill( array( 's' => array( 'size' => '', 'category' => 'footer' ) ), array( 2 ) )['s'] );
	}

	public function test_unknown_category_is_empty(): void {
		$selector = new Selector( $this->categorized() );
		$this->assertNull( $selector->fill( array( 's' => array( 'size' => 'any', 'category' => 'nope' ) ) )['s'] );
	}

	public function test_slot_must_ask_for_size_or_category(): void {
		$selector = new Selector( $this->categorized() );
		$this->assertNull( $selector->fill( array( 's' => array( 'size' => 'any', 'category' => '' ) ) )['s'] );
		$this->assertNull( $selector->fill( array( 's' => '' ) )['s'] );
	}

	public function test_size_only_slot_ignores_categories(): void {
		$selector = new Selector( $this->categorized() );
		$seen     = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$seen[ $selector->fill( array( 's' => 'leaderboard' ) )['s'] ] = true;
		}
		ksort( $seen );
		$this->assertSame( array( 1, 3, 4 ), array_keys( $seen ) );
	}

	public function test_star_ratings_shape_the_distribution(): void {
		// 5 stars vs 1 star in the same category: about five times as often.
		$selector = new Selector(
			array(
				array( 'id' => 1, 'size' => 'square', 'weight' => 1, 'categories' => array( 'c' ) ),
				array( 'id' => 5, 'size' => 'leaderboard', 'weight' => 5, 'categories' => array( 'c' ) ),
			)
		);
		$counts = array( 1 => 0, 5 => 0 );
		for ( $i = 0; $i < 6000; $i++ ) {
			++$counts[ $selector->fill( array( 's' => array( 'size' => 'any', 'category' => 'c' ) ) )['s'] ];
		}
		$this->assertGreaterThan( 4.0, $counts[5] / $counts[1] );
		$this->assertLessThan( 6.2, $counts[5] / $counts[1] );
	}

	public function test_all_ads_category_matches_everything_of_the_size(): void {
		$selector = new Selector( $this->categorized() );
		$seen     = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$seen[ $selector->fill( array( 's' => array( 'size' => 'any', 'category' => Selector::ALL_ADS ) ) )['s'] ] = true;
		}
		ksort( $seen );
		$this->assertSame( array( 1, 2, 3, 4 ), array_keys( $seen ) );
		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertSame( 2, $selector->fill( array( 's' => array( 'size' => 'medium_rectangle', 'category' => Selector::ALL_ADS ) ) )['s'] );
		}
	}
}
