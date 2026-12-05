<?php
/**
 * Content sources made in the settings, and how adn_random picks a source.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Sources\CustomSources;
use AdNetwork\Sources\RandomPosts;
use AdNetwork\Sources\Sources;
use Brain\Monkey\Functions;

final class CustomSourcesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Sources::reset();
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn ( $v ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn ( $v ) => trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $v ) ), '-' ) );
		Functions\when( 'post_type_exists' )->alias( static fn ( $t ) => in_array( $t, array( 'post', 'page', 'book' ), true ) );
		Functions\when( 'taxonomy_exists' )->alias( static fn ( $t ) => in_array( $t, array( 'category', 'post_tag' ), true ) );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Sources::reset();
		parent::tearDown();
	}

	public function test_sources_are_cleaned(): void {
		$out = CustomSources::sanitize(
			array(
				array( 'label' => 'Home posts', 'kind' => 'posts', 'post_type' => 'post', 'taxonomy' => 'category', 'terms' => 'News, Tips ,news,', 'date' => 'modified' ),
				array( 'label' => 'Home posts', 'kind' => 'posts', 'post_type' => 'nope', 'taxonomy' => 'nope', 'terms' => 'x', 'date' => 'meta', 'meta_key' => '' ),
				array( 'label' => 'Books', 'post_type' => 'book', 'date' => 'meta', 'meta_key' => 'release date!' ),
				array( 'label' => 'Answers', 'kind' => 'comments', 'post_type' => 'page', 'taxonomy' => 'category', 'terms' => 'news', 'date' => 'meta', 'meta_key' => 'x' ),
				array( 'label' => 'True' ),
				array( 'label' => '' ),
				array( 'key' => 'old', 'label' => 'Gone', 'remove' => '1' ),
			)
		);
		$this->assertSame( array( 'home-posts', 'home-posts-2', 'books', 'answers', 'true-2' ), array_column( $out, 'key' ) );
		$this->assertSame( array( 'news', 'tips' ), $out[0]['terms'], 'Slugs, each once.' );
		$this->assertSame( 'modified', $out[0]['date'] );
		$this->assertSame( array( 'post', '', array(), 'published' ), array( $out[1]['post_type'], $out[1]['taxonomy'], $out[1]['terms'], $out[1]['date'] ), 'Unknown type, taxonomy, and a custom-field date with no field.' );
		$this->assertSame( array( 'meta', 'releasedate' ), array( $out[2]['date'], $out[2]['meta_key'] ) );
		$this->assertSame( array( 'comments', 'page', '', array(), 'published', '' ), array( $out[3]['kind'], $out[3]['post_type'], $out[3]['taxonomy'], $out[3]['terms'], $out[3]['date'], $out[3]['meta_key'] ), 'Comments ignore post-only settings.' );
	}

	public function test_saved_keys_are_kept(): void {
		$out = CustomSources::sanitize( array( array( 'key' => 'home-posts', 'label' => 'Renamed' ) ) );
		$this->assertSame( 'home-posts', $out[0]['key'] );
		$this->assertSame( 'Renamed', $out[0]['label'] );
	}

	public function test_constrain_adds_the_sources_filters(): void {
		$row  = array( 'post_type' => 'book', 'taxonomy' => 'category', 'terms' => array( 'news' ), 'date' => 'meta', 'meta_key' => 'released' );
		$vars = CustomSources::constrain( $row, array( 'tax_query' => array( array( 'taxonomy' => 'post_tag', 'terms' => array( 3 ) ) ) ) );
		$this->assertSame( 'book', $vars['post_type'] );
		$this->assertCount( 2, $vars['tax_query'], 'The loop\'s own taxonomy filter is kept.' );
		$this->assertSame( array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => array( 'news' ) ), $vars['tax_query'][1] );
		$this->assertSame( 'released', $vars['meta_key'] );
		$this->assertSame( array( 'meta_value' => 'DESC', 'ID' => 'DESC' ), $vars['orderby'] );

		$vars = CustomSources::constrain( array( 'post_type' => 'book', 'date' => 'modified' ), array( 'post_type' => 'page' ) );
		$this->assertSame( 'page', $vars['post_type'], 'A post type the loop names wins.' );
		$this->assertSame( array( 'modified' => 'DESC', 'ID' => 'DESC' ), $vars['orderby'] );
	}

	public function test_dates_from_custom_fields(): void {
		$this->assertSame( 1_764_806_400, CustomSources::parseDate( '2025-12-04' ) );
		$this->assertSame( 1_764_806_400, CustomSources::parseDate( '20251204' ) );
		$this->assertSame( 1_764_806_400, CustomSources::parseDate( '1764806400' ) );
		$this->assertSame( 1_764_862_200, CustomSources::parseDate( '2025-12-04 15:30' ) );
		$this->assertNull( CustomSources::parseDate( '' ) );
		$this->assertNull( CustomSources::parseDate( 'not a date at all' ) );
	}

	public function test_adn_random_values_pick_a_source(): void {
		Sources::register( 'home-posts', array( 'items' => static fn (): array => array(), 'render' => static fn (): string => '' ) );
		$this->assertSame( RandomPosts::SOURCE, RandomPosts::sourceFor( true ) );
		$this->assertSame( RandomPosts::SOURCE, RandomPosts::sourceFor( 'yes' ) );
		$this->assertSame( 'home-posts', RandomPosts::sourceFor( 'home-posts' ) );
		$this->assertSame( 'home-posts', RandomPosts::sourceFor( ' Home-Posts ' ) );
		$this->assertSame( RandomPosts::SOURCE, RandomPosts::sourceFor( 'misspelt' ), 'An unknown name still gives random posts.' );
		foreach ( array( null, false, 0, '', '0', 'no', 'false', 'off' ) as $no ) {
			$this->assertNull( RandomPosts::sourceFor( $no ), var_export( $no, true ) );
		}
	}

	public function test_sources_can_say_their_ids_are_posts(): void {
		Sources::register( 'acme/books', array( 'type' => 'posts', 'items' => static fn (): array => array( array( 'id' => 5, 'time' => 1 ) ), 'render' => static fn (): string => '' ) );
		Sources::register( 'acme/other', array( 'items' => static fn (): array => array(), 'render' => static fn (): string => '' ) );
		$this->assertSame( Sources::TYPE_POSTS, Sources::type( 'acme/books' ) );
		$this->assertSame( '', Sources::type( 'acme/other' ) );
		$this->assertSame( array( array( 'id' => 5, 'time' => 1 ) ), Sources::items( 'acme/books', 10 ) );
	}

	public function test_looks_are_cleaned_for_every_source(): void {
		$this->assertSame( 'cards', \AdNetwork\Sources\Looks::clean( ' Cards ' ) );
		$this->assertSame( 'links', \AdNetwork\Sources\Looks::clean( 'carousel' ) );
		Sources::register( 'acme/own', array( 'items' => static fn (): array => array(), 'render' => static fn (): string => '', 'args' => static fn ( array $raw ): array => array( 'n' => (int) ( $raw['n'] ?? 0 ) ) ) );
		Sources::register( 'plain', array( 'items' => static fn (): array => array(), 'render' => static fn (): string => '' ) );
		$this->assertSame( array( 'n' => 2, 'look' => 'excerpts' ), Sources::cleanArgs( 'acme/own', array( 'n' => '2', 'look' => 'excerpts', 'evil' => 'x' ) ) );
		$this->assertSame( array( 'look' => 'links' ), Sources::cleanArgs( 'plain', array( 'look' => '<script>' ) ) );
		$this->assertSame( array(), Sources::cleanArgs( 'plain', array( 'other' => 1 ) ), 'No look asked for, none added.' );
	}
}
