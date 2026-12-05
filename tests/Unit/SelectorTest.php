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
			array( 'id' => 1, 'sizes' => array( 'leaderboard' ), 'weight' => 10 ),
			array( 'id' => 2, 'sizes' => array( 'leaderboard' ), 'weight' => 30 ),
			array( 'id' => 3, 'sizes' => array( 'medium_rectangle' ), 'weight' => 10 ),
		);
	}

	public function test_picks_only_matching_size(): void {
		$selector = new Selector( $this->ads() );
		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertSame( 3, $selector->fill( array( 's1' => 'medium_rectangle' ) )['s1']['ad'] );
		}
	}

	public function test_empty_when_no_ad_fits(): void {
		$selector = new Selector( $this->ads() );
		$this->assertNull( $selector->fill( array( 's1' => 'half_page' ) )['s1'] );
	}

	public function test_never_repeats_an_ad_on_one_page(): void {
		$selector = new Selector( $this->ads() );
		$result   = $selector->fill( array( 'a' => 'leaderboard', 'b' => 'leaderboard', 'c' => 'leaderboard' ) );
		$this->assertEqualsCanonicalizing( array( 1, 2 ), array( $result['a']['ad'], $result['b']['ad'] ) );
		$this->assertNull( $result['c'] );
	}

	public function test_respects_excluded_ads(): void {
		$selector = new Selector( $this->ads() );
		$this->assertSame( 1, $selector->fill( array( 's' => 'leaderboard' ), array( 2 ) )['s']['ad'] );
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
			++$counts[ $selector->fill( array( 's' => 'leaderboard' ) )['s']['ad'] ];
		}
		// Expect about 1:3. Loose bounds keep the test from flaking.
		$this->assertGreaterThan( 2.2, $counts[2] / $counts[1] );
		$this->assertLessThan( 4.0, $counts[2] / $counts[1] );
	}

	private function categorized(): array {
		return array(
			array( 'id' => 1, 'sizes' => array( 'leaderboard' ), 'weight' => 3, 'categories' => array( 'hero' ) ),
			array( 'id' => 2, 'sizes' => array( 'medium_rectangle' ), 'weight' => 3, 'categories' => array( 'hero', 'footer' ) ),
			array( 'id' => 3, 'sizes' => array( 'leaderboard' ), 'weight' => 3, 'categories' => array( 'footer' ) ),
			array( 'id' => 4, 'sizes' => array( 'leaderboard' ), 'weight' => 3 ),
		);
	}

	public function test_category_any_size_picks_only_that_category(): void {
		$selector = new Selector( $this->categorized() );
		$seen     = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$seen[ $selector->fill( array( 's' => array( 'size' => 'any', 'category' => 'hero' ) ) )['s']['ad'] ] = true;
		}
		ksort( $seen );
		$this->assertSame( array( 1, 2 ), array_keys( $seen ) );
	}

	public function test_category_and_size_together(): void {
		$selector = new Selector( $this->categorized() );
		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertSame( 3, $selector->fill( array( 's' => array( 'size' => 'leaderboard', 'category' => 'footer' ) ) )['s']['ad'] );
		}
	}

	public function test_empty_size_means_any_size(): void {
		$selector = new Selector( $this->categorized() );
		$this->assertSame( 3, $selector->fill( array( 's' => array( 'size' => '', 'category' => 'footer' ) ), array( 2 ) )['s']['ad'] );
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
			$seen[ $selector->fill( array( 's' => 'leaderboard' ) )['s']['ad'] ] = true;
		}
		ksort( $seen );
		$this->assertSame( array( 1, 3, 4 ), array_keys( $seen ) );
	}

	public function test_star_ratings_shape_the_distribution(): void {
		// 5 stars vs 1 star in the same category: about five times as often.
		$selector = new Selector(
			array(
				array( 'id' => 1, 'sizes' => array( 'square' ), 'weight' => 1, 'categories' => array( 'c' ) ),
				array( 'id' => 5, 'sizes' => array( 'leaderboard' ), 'weight' => 5, 'categories' => array( 'c' ) ),
			)
		);
		$counts = array( 1 => 0, 5 => 0 );
		for ( $i = 0; $i < 6000; $i++ ) {
			++$counts[ $selector->fill( array( 's' => array( 'size' => 'any', 'category' => 'c' ) ) )['s']['ad'] ];
		}
		$this->assertGreaterThan( 4.0, $counts[5] / $counts[1] );
		$this->assertLessThan( 6.2, $counts[5] / $counts[1] );
	}

	public function test_all_ads_category_matches_everything_of_the_size(): void {
		$selector = new Selector( $this->categorized() );
		$seen     = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$seen[ $selector->fill( array( 's' => array( 'size' => 'any', 'category' => Selector::ALL_ADS ) ) )['s']['ad'] ] = true;
		}
		ksort( $seen );
		$this->assertSame( array( 1, 2, 3, 4 ), array_keys( $seen ) );
		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertSame( 2, $selector->fill( array( 's' => array( 'size' => 'medium_rectangle', 'category' => Selector::ALL_ADS ) ) )['s']['ad'] );
		}
	}

	public function test_an_ad_with_several_sizes_fits_each_of_them(): void {
		$selector = new Selector(
			array(
				array( 'id' => 7, 'sizes' => array( 'leaderboard', 'medium_rectangle' ), 'weight' => 3 ),
			)
		);
		$this->assertSame( array( 'ad' => 7, 'size' => 'medium_rectangle', 'creative' => '' ), $selector->fill( array( 's' => 'medium_rectangle' ) )['s'] );
		$this->assertSame( array( 'ad' => 7, 'size' => 'leaderboard', 'creative' => '' ), $selector->fill( array( 's' => 'leaderboard' ) )['s'] );
		$this->assertNull( $selector->fill( array( 's' => 'square' ) )['s'] );
	}

	public function test_an_ad_shows_once_per_page_whatever_the_size(): void {
		$selector = new Selector(
			array(
				array( 'id' => 7, 'sizes' => array( 'leaderboard', 'medium_rectangle' ), 'weight' => 3 ),
				array( 'id' => 8, 'sizes' => array( 'medium_rectangle' ), 'weight' => 3 ),
			)
		);
		$result = $selector->fill( array( 'top' => 'leaderboard', 'side' => 'medium_rectangle' ) );
		$this->assertSame( 7, $result['top']['ad'] );
		$this->assertSame( 8, $result['side']['ad'], 'Ad 7 is already on the page.' );
		$this->assertNull( $selector->fill( array( 's' => 'leaderboard' ), array( 7 ) )['s'] );
	}

	public function test_any_size_slot_shows_one_of_the_ads_sizes_at_random(): void {
		$selector = new Selector(
			array(
				array( 'id' => 7, 'sizes' => array( 'leaderboard', 'medium_rectangle', 'square' ), 'weight' => 3, 'categories' => array( 'hero' ) ),
			)
		);
		$seen = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$pick                  = $selector->fill( array( 's' => array( 'size' => 'any', 'category' => 'hero' ) ) )['s'];
			$seen[ $pick['size'] ] = true;
		}
		ksort( $seen );
		$this->assertSame( array( 'leaderboard', 'medium_rectangle', 'square' ), array_keys( $seen ) );
	}

	/** Three 250×250 versions and one 728×90. */
	private function versioned(): array {
		return array(
			array(
				'id'         => 7,
				'sizes'      => array( 'square', 'leaderboard' ),
				'creatives'  => array(
					array( 'id' => 'a', 'size' => 'square' ),
					array( 'id' => 'b', 'size' => 'square' ),
					array( 'id' => 'c', 'size' => 'leaderboard' ),
					array( 'id' => 'd', 'size' => 'square' ),
				),
				'weight'     => 3,
				'categories' => array( 'hero' ),
			),
		);
	}

	public function test_a_size_with_several_versions_shows_each_of_them(): void {
		$selector = new Selector( $this->versioned() );
		$seen     = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$pick = $selector->fill( array( 's' => 'square' ) )['s'];
			$this->assertSame( 'square', $pick['size'] );
			$seen[ $pick['creative'] ] = true;
		}
		ksort( $seen );
		$this->assertSame( array( 'a', 'b', 'd' ), array_keys( $seen ), 'Only the square versions, all of them.' );
		$this->assertSame( array( 'ad' => 7, 'size' => 'leaderboard', 'creative' => 'c' ), $selector->fill( array( 's' => 'leaderboard' ) )['s'] );
	}

	public function test_any_size_slot_picks_from_all_versions(): void {
		$selector = new Selector( $this->versioned() );
		$seen     = array();
		for ( $i = 0; $i < 400; $i++ ) {
			$pick                      = $selector->fill( array( 's' => array( 'size' => 'any', 'category' => 'hero' ) ) )['s'];
			$seen[ $pick['creative'] ] = $pick['size'];
		}
		ksort( $seen );
		$this->assertSame( array( 'a' => 'square', 'b' => 'square', 'c' => 'leaderboard', 'd' => 'square' ), $seen );
	}

	public function test_versions_of_one_ad_still_show_once_per_page(): void {
		$result = ( new Selector( $this->versioned() ) )->fill( array( 'one' => 'square', 'two' => 'square' ) );
		$this->assertSame( 7, $result['one']['ad'] );
		$this->assertNull( $result['two'] );
	}
}
