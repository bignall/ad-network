<?php
/**
 * The ad editor's preview of an HTML version.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Serving\Renderer;
use Brain\Monkey\Functions;

final class PreviewTest extends TestCase {

	public function test_html_is_cleaned_links_go_nowhere_and_shortcodes_run(): void {
		Functions\when( 'wp_kses_post' )->alias( static fn ( string $h ): string => str_replace( '<script>x</script>', '', $h ) );
		Functions\when( 'do_shortcode' )->alias( static fn ( string $h ): string => str_replace( '[b]', '<b>B</b>', $h ) );

		$out = Renderer::preview( '<a href="{{url}}">Go</a>[b]<script>x</script>', false );

		$this->assertSame( array( 'html' => '<a href="#">Go</a><b>B</b>', 'active' => false ), $out );
	}

	public function test_third_party_code_is_kept_as_pasted_and_flagged(): void {
		Functions\expect( 'do_shortcode' )->never();

		$out = Renderer::preview( '<script src="https://ads.example/x.js"></script>[b]', true );

		$this->assertSame( array( 'html' => '<script src="https://ads.example/x.js"></script>[b]', 'active' => true ), $out );
	}
}
