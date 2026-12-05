<?php
/**
 * Content sources: weighted sampling and settings.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Sources\ListAds;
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
			$picked = Sources::choose( $items, 5, 3.0, $sampler, $now, Sources::ORDER_NEWEST );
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
				'pulse-question/recent-answers' => array( 'pool' => '30', 'half_life' => '3.5', 'order' => 'newest', 'ads_every' => '4', 'ads_category' => 'In-List', 'ads_size' => 'medium_rectangle' ),
				'pulse-question/past-questions' => array( 'pool' => '30', 'all' => '1', 'half_life' => '-2', 'ads_every' => '999' ),
				'Bad Key!<x>'                   => array( 'pool' => '99999', 'half_life' => '1', 'order' => 'sideways' ),
			),
			array( 'other/source' => array( 'pool' => 10, 'half_life' => 2 ) )
		);
		$this->assertSame( array( 'pool' => 10, 'half_life' => 2.0, 'order' => 'random', 'ads_every' => 0, 'ads_category' => '', 'ads_size' => '' ), $out['other/source'] );
		$this->assertSame( array( 'pool' => 30, 'half_life' => 3.5, 'order' => 'newest', 'ads_every' => 4, 'ads_category' => 'in-list', 'ads_size' => 'medium_rectangle' ), $out['pulse-question/recent-answers'] );
		$this->assertSame( array( 'pool' => 0, 'half_life' => 0.0, 'order' => 'random', 'ads_every' => ListAds::MAX_EVERY, 'ads_category' => '', 'ads_size' => '' ), $out['pulse-question/past-questions'] );
		$this->assertSame( array( 'pool' => Sources::MAX_POOL, 'half_life' => 1.0, 'order' => 'random', 'ads_every' => 0, 'ads_category' => '', 'ads_size' => '' ), $out['badkeyx'] );
	}

	public function test_random_order_mixes_ages(): void {
		$now   = 1_800_000_000;
		$items = array();
		for ( $d = 0; $d < 10; $d++ ) {
			$items[] = array( 'id' => $d, 'time' => $now - $d * DAY_IN_SECONDS );
		}
		$sampler = new WeightedSample();
		$sorted  = 0;
		$firsts  = array();
		for ( $i = 0; $i < 600; $i++ ) {
			$picked = Sources::choose( $items, 10, 0.0, $sampler, $now );
			$copy   = $picked;
			sort( $copy );
			$this->assertSame( range( 0, 9 ), $copy, 'Same items, each once.' );
			$sorted               += $copy === $picked ? 1 : 0;
			$firsts[ $picked[0] ] = ( $firsts[ $picked[0] ] ?? 0 ) + 1;
		}
		$this->assertLessThan( 5, $sorted, 'Hardly ever newest first by chance.' );
		$this->assertCount( 10, $firsts, 'Any item can come first.' );
		$this->assertLessThan( 120, max( $firsts ), 'No item comes first far more than 1 in 10 times.' );
	}

	public function test_shuffle_uses_every_position(): void {
		$sampler = new WeightedSample();
		$seen    = array();
		for ( $i = 0; $i < 2000; $i++ ) {
			$seen[ implode( '', $sampler->shuffle( array( 'a', 'b', 'c' ) ) ) ] = true;
		}
		$this->assertCount( 6, $seen, 'All six orders of three items turn up.' );
	}

	public function test_random_posts_argument_values(): void {
		foreach ( array( true, 1, '1', 'true', 'TRUE', 'yes', 'on' ) as $yes ) {
			$this->assertTrue( \AdNetwork\Sources\RandomPosts::wanted( $yes ), var_export( $yes, true ) );
		}
		foreach ( array( false, 0, '0', '', 'false', 'no', null ) as $no ) {
			$this->assertFalse( \AdNetwork\Sources\RandomPosts::wanted( $no ), var_export( $no, true ) );
		}
	}

	public function test_ads_go_after_every_nth_item_of_the_first_list(): void {
		$ad    = static fn (): string => '<li>AD</li>';
		$cards = '<ul class="cards">' . implode( '', array_map( static fn ( $i ) => "<li>Q$i<ul class=\"cats\"><li>a</li><li>b</li></ul></li>", range( 1, 5 ) ) ) . '</ul><ul><li>later</li><li>list</li></ul>';
		$out   = ListAds::insertAt( $cards, 2, $ad );
		$this->assertSame( 2, substr_count( $out, '<li>AD</li>' ), 'After items 2 and 4 of five; nested and later lists ignored.' );
		$this->assertStringContainsString( '</ul></li><li>AD</li><li>Q3', $out );
		$this->assertSame( '<ol><li>a</li><li>b</li></ol>', ListAds::insertAt( '<ol><li>a</li><li>b</li></ol>', 2, $ad ), 'Never after the last item.' );
		$this->assertSame( '<p>x</p>', ListAds::insertAt( '<p>x</p>', 1, $ad ) );
		$this->assertSame( array(), ListAds::positions( '<ol><li>a</li><li>b</li></ol>', 0 ) );
	}

	public function test_a_spots_ad_settings_replace_the_sources(): void {
		Sources::register( 'acme/list', array( 'items' => static fn (): array => array(), 'render' => static fn (): string => '' ) );
		$this->assertTrue( ListAds::overrides( Sources::cleanArgs( 'acme/list', array( 'ads_every' => '0' ) ) ), 'ads_every 0 turns ads off for the spot.' );
		$this->assertSame( array( 'ads_every' => 3, 'ads_category' => 'hero', 'ads_size' => '' ), Sources::cleanArgs( 'acme/list', array( 'ads_every' => '3', 'ads_category' => 'Hero' ) ) );
		$this->assertSame( array(), Sources::cleanArgs( 'acme/list', array( 'unrelated' => 1 ) ) );
	}
}
