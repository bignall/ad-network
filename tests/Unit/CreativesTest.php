<?php
/**
 * An ad's sizes as stored.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Ads;

final class CreativesTest extends TestCase {

	public function test_sizes_are_cleaned_to_one_entry_per_size(): void {
		$out = Ads::cleanCreatives(
			array(
				array( 'size' => 'Leaderboard', 'type' => 'image', 'image_id' => '12', 'alt' => 'Sale', 'html' => 'ignored' ),
				array( 'size' => 'medium_rectangle', 'type' => 'html', 'html' => '<p>x</p>', 'third_party' => 1, 'image_id' => 5 ),
				array( 'size' => 'leaderboard', 'type' => 'html', 'html' => 'twice' ),
				array( 'size' => '', 'type' => 'html', 'html' => 'no size' ),
				'junk',
			)
		);
		$this->assertSame(
			array(
				array( 'size' => 'leaderboard', 'type' => 'image', 'image_id' => 12, 'alt' => 'Sale', 'html' => '', 'third_party' => 0 ),
				array( 'size' => 'medium_rectangle', 'type' => 'html', 'image_id' => 0, 'alt' => '', 'html' => '<p>x</p>', 'third_party' => 1 ),
			),
			$out
		);
	}

	public function test_at_most_max_sizes(): void {
		$rows = array();
		for ( $i = 0; $i < Ads::MAX_SIZES + 5; $i++ ) {
			$rows[] = array( 'size' => 'size-' . $i, 'type' => 'html', 'html' => 'x' );
		}
		$this->assertCount( Ads::MAX_SIZES, Ads::cleanCreatives( $rows ) );
	}
}
