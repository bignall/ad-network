<?php
/**
 * An ad's sizes as stored.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Ads;
use Brain\Monkey\Functions;

final class CreativesTest extends TestCase {

	public function test_sizes_are_cleaned_and_a_size_can_repeat(): void {
		$out = Ads::cleanCreatives(
			array(
				array( 'id' => 'AB12', 'size' => 'Leaderboard', 'type' => 'image', 'image_id' => '12', 'alt' => 'Sale', 'html' => 'ignored' ),
				array( 'size' => 'medium_rectangle', 'type' => 'html', 'html' => '<p>x</p>', 'third_party' => 1, 'image_id' => 5 ),
				array( 'id' => 'ab12', 'size' => 'leaderboard', 'type' => 'html', 'html' => 'twice' ),
				array( 'size' => '', 'type' => 'html', 'html' => 'no size' ),
				'junk',
			)
		);
		$this->assertSame(
			array(
				array( 'id' => 'ab12', 'size' => 'leaderboard', 'type' => 'image', 'image_id' => 12, 'alt' => 'Sale', 'html' => '', 'third_party' => 0 ),
				array( 'id' => 'c1', 'size' => 'medium_rectangle', 'type' => 'html', 'image_id' => 0, 'alt' => '', 'html' => '<p>x</p>', 'third_party' => 1 ),
				// Same size again: another version. Its repeated id is replaced.
				array( 'id' => 'c2', 'size' => 'leaderboard', 'type' => 'html', 'image_id' => 0, 'alt' => '', 'html' => 'twice', 'third_party' => 0 ),
			),
			$out
		);
	}

	public function test_ids_from_position_are_the_same_on_every_read(): void {
		$rows = array(
			array( 'size' => 'square', 'type' => 'html', 'html' => 'a' ),
			array( 'id' => 'c0', 'size' => 'square', 'type' => 'html', 'html' => 'b' ),
		);
		$first = array_column( Ads::cleanCreatives( $rows ), 'id' );
		$this->assertSame( $first, array_column( Ads::cleanCreatives( $rows ), 'id' ) );
		$this->assertSame( array( 'c0', 'c1' ), $first, 'Each id once.' );
	}

	public function test_at_most_max_sizes(): void {
		$rows = array();
		for ( $i = 0; $i < Ads::MAX_SIZES + 5; $i++ ) {
			$rows[] = array( 'size' => 'size-' . $i, 'type' => 'html', 'html' => 'x' );
		}
		$this->assertCount( Ads::MAX_SIZES, Ads::cleanCreatives( $rows ) );
	}

	public function test_html_ads_keep_display_while_cleaned(): void {
		$during = null;
		Functions\when( 'wp_kses_post' )->alias(
			static function ( string $html ) use ( &$during ): string {
				$during = has_filter( 'safe_style_css', array( Ads::class, 'allowDisplay' ) );
				return $html;
			}
		);
		$this->assertSame( '<a style="display:block">x</a>', Ads::sanitizeHtml( '<a style="display:block">x</a>', false ) );
		$this->assertNotFalse( $during, 'display is allowed while cleaning' );
		$this->assertFalse( has_filter( 'safe_style_css', array( Ads::class, 'allowDisplay' ) ), 'and only then' );
		$this->assertSame( array( 'color', 'display' ), Ads::allowDisplay( array( 'color' ) ) );
	}
}
