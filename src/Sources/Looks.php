<?php
/**
 * Built-in looks for lists of posts and comments shown by Ad Network's own content sources
 * (Random posts and the sources made under Ads → Settings → Content sources).
 *
 * A spot picks its look: [adn_slot source="home-posts" look="cards"], or the Ad Spot block.
 *
 *   links     the titles, linked (the default)
 *   cards     featured image, title and date, in a grid
 *   excerpts  title, date and a short excerpt
 *
 * Sources from other plugins draw their own lists and ignore the look. The markup uses adn-post
 * classes and inherits the theme's fonts and colours; style it further in your theme.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sources;

final class Looks {

	public const LINKS    = 'links';
	public const CARDS    = 'cards';
	public const EXCERPTS = 'excerpts';

	/** Words in an excerpt. */
	private const EXCERPT_WORDS = 30;

	/** @return array<string, string> Look => label. */
	public static function all(): array {
		return array(
			self::LINKS    => __( 'Links', 'ad-network' ),
			self::CARDS    => __( 'Cards with image', 'ad-network' ),
			self::EXCERPTS => __( 'Title and excerpt', 'ad-network' ),
		);
	}

	/** A known look, or links. */
	public static function clean( mixed $look ): string {
		$look = strtolower( trim( (string) $look ) );
		return in_array( $look, array( self::LINKS, self::CARDS, self::EXCERPTS ), true ) ? $look : self::LINKS;
	}

	/**
	 * A list of posts in a look.
	 *
	 * @param list<int|string> $ids Posts, in the order to show.
	 */
	public static function posts( array $ids, string $look = self::LINKS ): string {
		$look  = self::clean( $look );
		$items = '';
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
				continue;
			}
			$items .= '<li class="adn-post">' . self::post( $post, $look ) . '</li>';
		}
		return '' !== $items ? '<ul class="adn-posts adn-posts--' . esc_attr( $look ) . '">' . $items . '</ul>' : '';
	}

	private static function post( \WP_Post $post, string $look ): string {
		$url   = esc_url( (string) get_permalink( $post ) );
		$title = esc_html( get_the_title( $post ) );
		if ( self::LINKS === $look ) {
			return '<a class="adn-post__title" href="' . $url . '">' . $title . '</a>';
		}
		$date = sprintf(
			'<time class="adn-post__date" datetime="%1$s">%2$s</time>',
			esc_attr( (string) get_the_date( 'c', $post ) ),
			esc_html( (string) get_the_date( '', $post ) )
		);
		if ( self::CARDS === $look ) {
			$image = has_post_thumbnail( $post )
				? '<span class="adn-post__image">' . get_the_post_thumbnail(
					$post,
					'medium_large',
					array(
						'class'   => 'adn-post__img',
						'loading' => 'lazy',
						'alt'     => '',
					)
				) . '</span>'
				: '<span class="adn-post__image adn-post__image--none" aria-hidden="true"></span>';
			return '<a class="adn-post__link" href="' . $url . '">' . $image . '<span class="adn-post__title">' . $title . '</span></a>' . $date;
		}
		$excerpt = wp_trim_words( wp_strip_all_tags( (string) get_the_excerpt( $post ) ), self::EXCERPT_WORDS );
		return '<a class="adn-post__title" href="' . $url . '">' . $title . '</a>' . $date
			. ( '' !== $excerpt ? '<p class="adn-post__excerpt">' . esc_html( $excerpt ) . '</p>' : '' );
	}

	/**
	 * A list of comments: the start of each, who wrote it and on what.
	 *
	 * @param list<int|string> $ids Comments, in the order to show.
	 */
	public static function comments( array $ids ): string {
		$html = '';
		foreach ( $ids as $id ) {
			$comment = get_comment( (int) $id );
			if ( ! $comment instanceof \WP_Comment || '1' !== (string) $comment->comment_approved ) {
				continue;
			}
			$html .= sprintf(
				'<li class="adn-comment"><a class="adn-comment__link" href="%1$s"><span class="adn-comment__text">%2$s</span> <span class="adn-comment__meta">%3$s</span></a></li>',
				esc_url( (string) get_comment_link( $comment ) ),
				esc_html( wp_trim_words( wp_strip_all_tags( (string) $comment->comment_content ), 20 ) ),
				esc_html(
					sprintf(
						/* translators: 1: comment author, 2: post title. */
						__( '%1$s on %2$s', 'ad-network' ),
						get_comment_author( $comment ),
						get_the_title( (int) $comment->comment_post_ID )
					)
				)
			);
		}
		return '' !== $html ? '<ul class="adn-comments">' . $html . '</ul>' : '';
	}
}
