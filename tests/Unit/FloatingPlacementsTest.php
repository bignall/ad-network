<?php
/**
 * Sticky bar and popup options.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Placements;

final class FloatingPlacementsTest extends TestCase {

	public function test_built_in_sticky_and_popup_start_off(): void {
		$built = Placements::builtIn();
		$this->assertSame( 0, $built['sticky']['defaults']['enabled'] );
		$this->assertSame( 0, $built['popup']['defaults']['enabled'] );
		$this->assertSame( 'bottom', $built['sticky']['defaults']['position'] );
		$this->assertSame( 'delay', $built['popup']['defaults']['trigger'] );
	}

	public function test_popup_options_are_cleaned(): void {
		$defaults = Placements::builtIn()['popup']['defaults'];
		$this->assertSame(
			array( 'closed_for' => 'week', 'trigger' => 'scroll', 'delay' => 300, 'scroll' => 1 ),
			Placements::cleanFloat( array( 'closed_for' => 'week', 'trigger' => 'scroll', 'delay' => '9999', 'scroll' => -4, 'position' => 'top' ), $defaults ),
			'Out of range numbers are clamped; a popup has no position.'
		);
		$this->assertSame(
			array( 'closed_for' => 'day', 'trigger' => 'delay', 'delay' => 5, 'scroll' => 50 ),
			Placements::cleanFloat( array( 'closed_for' => 'forever', 'trigger' => 'exit' ), $defaults ),
			'Unknown choices fall back to the defaults.'
		);
	}

	public function test_sticky_options_are_cleaned(): void {
		$defaults = Placements::builtIn()['sticky']['defaults'];
		$this->assertSame( array( 'position' => 'top', 'closed_for' => 'page' ), Placements::cleanFloat( array( 'position' => 'top', 'closed_for' => 'page', 'delay' => 3 ), $defaults ) );
		$this->assertSame( array( 'position' => 'bottom', 'closed_for' => 'visit' ), Placements::cleanFloat( array( 'position' => 'left' ), $defaults ) );
	}

	public function test_other_placements_get_no_float_options(): void {
		$this->assertSame( array(), Placements::cleanFloat( array( 'position' => 'top', 'trigger' => 'delay' ), Placements::builtIn()['header']['defaults'] ) );
	}
}
