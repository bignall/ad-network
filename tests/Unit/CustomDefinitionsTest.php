<?php
/**
 * Custom sizes and placements from the settings form.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Placements;
use AdNetwork\Sizes;
use Brain\Monkey\Functions;

final class CustomDefinitionsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn ( $v ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn ( $v ) => trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $v ) ), '-' ) );
	}

	public function test_custom_sizes_are_cleaned(): void {
		$out = Sizes::sanitizeCustom(
			array(
				array( 'label' => 'Hero banner', 'width' => '1200', 'height' => '300', 'format' => 'banner' ),
				array( 'label' => 'Huge', 'width' => '99999', 'height' => '10', 'format' => 'popup' ),
				array( 'label' => '', 'width' => '100', 'height' => '100' ),
				array( 'label' => 'No height', 'width' => '100', 'height' => '0' ),
				array( 'key' => 'old', 'label' => 'Gone', 'width' => '1', 'height' => '1', 'remove' => '1' ),
			)
		);
		$this->assertSame(
			array(
				array( 'key' => 'hero-banner', 'label' => 'Hero banner', 'width' => 1200, 'height' => 300, 'format' => 'banner' ),
				array( 'key' => 'huge', 'label' => 'Huge', 'width' => Sizes::MAX_DIMENSION, 'height' => 10, 'format' => 'rectangle' ),
			),
			$out
		);
	}

	public function test_custom_size_keys_stay_put_and_never_clash(): void {
		$out = Sizes::sanitizeCustom(
			array(
				array( 'key' => 'hero-banner', 'label' => 'Renamed', 'width' => '1', 'height' => '1', 'format' => 'banner' ),
				array( 'label' => 'Hero banner', 'width' => '1', 'height' => '1' ),
				array( 'label' => 'Leaderboard', 'width' => '1', 'height' => '1' ),
				array( 'key' => 'square', 'label' => 'Mine', 'width' => '1', 'height' => '1' ),
			)
		);
		$this->assertSame( array( 'hero-banner', 'hero-banner-2', 'leaderboard-2', 'mine' ), array_column( $out, 'key' ) );
	}

	public function test_custom_placements_are_cleaned(): void {
		$out = Placements::sanitizeCustom(
			array(
				array( 'label' => 'Homepage hero', 'location' => 'manual' ),
				array( 'label' => 'Before footer', 'location' => 'hook', 'hook' => ' etch/before_footer<script> ', 'priority' => '5' ),
				array( 'label' => 'No hook', 'location' => 'hook', 'hook' => '' ),
				array( 'label' => 'Bad place', 'location' => 'somewhere' ),
				array( 'label' => 'Header', 'location' => 'between_posts' ),
				array( 'label' => '', 'location' => 'manual' ),
				array( 'key' => 'x', 'label' => 'Removed', 'remove' => '1' ),
			)
		);
		$this->assertSame( array( 'homepage-hero', 'before-footer', 'no-hook', 'bad-place', 'header-2' ), array_column( $out, 'key' ) );
		$this->assertSame( 'etch/before_footerscript', $out[1]['hook'] );
		$this->assertSame( 5, $out[1]['priority'] );
		$this->assertSame( Placements::LOC_MANUAL, $out[2]['location'], 'A hook placement without a hook falls back to manual.' );
		$this->assertSame( Placements::LOC_MANUAL, $out[3]['location'] );
		$this->assertSame( Placements::LOC_BETWEEN_POSTS, $out[4]['location'] );
		$this->assertSame( '', $out[0]['hook'] );
	}

	public function test_unique_key(): void {
		$this->assertSame( 'a', Sizes::uniqueKey( 'a', array() ) );
		$this->assertSame( 'a-3', Sizes::uniqueKey( 'a', array( 'a' => true, 'a-2' => true ) ) );
		$this->assertSame( 'custom', Sizes::uniqueKey( '', array() ) );
	}
}
