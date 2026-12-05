# Content sources: developer guide

A content source is a list Ad Network shows a random pick from on each page view, with newer
items more likely. Most sites can make the sources they need under **Ads → Settings → Content
sources** without code (posts or comments of any post type, limited to some terms, newest by
published, updated or a custom-field date). This guide is for the cases that need code: data
that isn't posts or comments, a different idea of "newest", items to leave out, or your own
markup.

Requires Ad Network 0.7.0 or later (`adn_source_pick()` 0.5.1+, `type` 0.7.0+, looks 0.8.0+).

## How it works

1. On `init` (priority 20) Ad Network fires `adn_register_sources`. You call
   `adn_register_source()` there.
2. When a page shows the source, Ad Network asks your **items** callback for the newest
   candidates (up to the pool size set on the settings page), weights each one by its age
   (`0.5 ^ (age in days / half-life)`), picks without repeats, and puts the pick in random order
   or newest first, as set on the settings page.
3. Your **render** callback turns the picked IDs into HTML. Ad Network wraps it in a spot and
   puts it in the page, so search engines and visitors without JavaScript see it.
4. If the page came from a cache (it's more than a minute old when it loads), the browser asks
   `/wp-json/adn/v1/serve` for a fresh pick, sending back the args the page was built with.
   **Anything in args comes back from the browser: clean it in your args callback.** If the
   request fails, the first pick stays.
5. In a post loop, `adn_random = your/source` uses the pick directly, if your source says its
   IDs are posts (`'type' => 'posts'`). Your args callback is called with an empty array there,
   so give every arg a default. That pick is made on the server only.

## Registering a source

```php
add_action( 'adn_register_sources', function () {
	adn_register_source( 'acme/recent-reviews', array(
		'label'       => __( 'Recent reviews (Acme)', 'acme' ),   // Shown on the settings page.
		'description' => __( 'The reviews strip on product pages.', 'acme' ),
		'type'        => 'posts',                                 // 'posts', 'comments' or leave out.
		'items'       => 'acme_review_items',                     // Required.
		'render'      => 'acme_review_render',                    // Required.
		'args'        => 'acme_review_args',                      // Optional.
		'defaults'    => array(                                   // Optional.
			'pool'      => 40,     // Pick from the newest 40 (0 = all).
			'half_life' => 10,     // A 10-day-old item is half as likely as a new one (0 = all equal).
			'order'     => 'random', // Or 'newest'.
		),
	) );
} );
```

The key is letters, digits, `_`, `-` and `/`, up to 80 characters. Use your plugin's slug and a
slash (`acme/...`): keys without a slash belong to the sources made on the settings page.

### The callbacks

| Callback | Gets | Returns |
| --- | --- | --- |
| `items( int $pool, array $args )` | how many to return (`0` = all) and the cleaned args | `list<array{id: int\|string, time: int}>`, **newest first**. `time` is a Unix timestamp. |
| `render( array $ids, array $args )` | the picked IDs, in the order to show, and the cleaned args | the whole list's HTML, or `''` for nothing |
| `args( array $raw )` | the args the page passed (or the browser sent back) | the cleaned args: only the keys you expect, with safe values |

Ad Network adds `look` to the cleaned args itself (`links`, `cards` or `excerpts`) when the
page asked for one. Use it or ignore it. It also handles `ads_every`, `ads_category` and
`ads_size` (ads mixed into the list, 0.10.0+): after your render callback, it adds an ad item
after every Nth `<li>` of the first `<ul>`/`<ol>` in your HTML. So draw the items as a list if
you want ads between them; anything else is left as it is.

## Showing a source

```php
echo adn_source_spot( 'acme/recent-reviews', 4, array( 'product' => get_the_ID() ) );
```

returns the spot's HTML, or `''` when the source isn't registered or ads are off for the page
(`adn_show_ads`), so you can fall back to a list of your own:

```php
$html = function_exists( 'adn_source_spot' ) ? adn_source_spot( 'acme/recent-reviews', 4 ) : '';
echo '' !== $html ? $html : acme_newest_reviews_list();
```

The same spot from the editor: `[adn_slot source="acme/recent-reviews" count="4" product="12"]`
(extra attributes go to your args callback), or the **Ad Spot** block with *Show: A content
source*.

To build the markup yourself, get just the IDs:

```php
$ids = adn_source_pick( 'acme/recent-reviews', 4 ); // In the order to show; [] if unavailable.
```

`adn_source_pick()` doesn't check `adn_show_ads` and is safe in `pre_get_posts`. There is no
browser refresh for it, so a cached page keeps its pick.

## A complete example

A must-use plugin (`wp-content/mu-plugins/acme-reviews-source.php`) that shows recent reviews,
a `review` post type with the review date in a `review_date` field (`Y-m-d`), optionally for one
product:

```php
<?php
/**
 * Plugin Name: Acme reviews source
 */

add_action( 'adn_register_sources', function () {
	if ( ! function_exists( 'adn_register_source' ) ) {
		return;
	}
	adn_register_source( 'acme/recent-reviews', array(
		'label'    => 'Recent reviews (Acme)',
		'type'     => 'posts',
		'defaults' => array( 'pool' => 40, 'half_life' => 10 ),

		// Only a product ID, and only if it's a real product.
		'args'     => function ( array $raw ): array {
			$product = absint( $raw['product'] ?? 0 );
			return array( 'product' => $product && 'product' === get_post_type( $product ) ? $product : 0 );
		},

		// The newest reviews, newest first, with their review date.
		'items'    => function ( int $pool, array $args ): array {
			$query = array(
				'post_type'      => 'review',
				'post_status'    => 'publish',
				'posts_per_page' => $pool > 0 ? $pool : -1,
				'meta_key'       => 'review_date',
				'orderby'        => 'meta_value',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			);
			if ( $args['product'] ) {
				$query['post_parent'] = $args['product'];
			}
			$items = array();
			foreach ( get_posts( $query ) as $id ) {
				$date    = get_post_meta( $id, 'review_date', true );
				$items[] = array(
					'id'   => $id,
					'time' => $date ? strtotime( $date . ' 00:00 ' . wp_timezone_string() ) : get_post_time( 'U', true, $id ),
				);
			}
			return $items;
		},

		// The picked reviews, in the order given.
		'render'   => function ( array $ids, array $args ): string {
			$html = '';
			foreach ( $ids as $id ) {
				$html .= sprintf(
					'<li><a href="%s">%s</a> <span>%s</span></li>',
					esc_url( get_permalink( $id ) ),
					esc_html( get_the_title( $id ) ),
					esc_html( get_post_meta( $id, 'review_date', true ) )
				);
			}
			return $html ? '<ul class="acme-reviews">' . $html . '</ul>' : '';
		},
	) );
} );
```

Then:

- **Ads → Settings → Content sources** lists *Recent reviews (Acme)* with its pool, half-life
  and order.
- `[adn_slot source="acme/recent-reviews" count="3" product="42"]` shows three of product 42's
  reviews.
- An Etch WP Query loop with `adn_random = acme/recent-reviews` and `posts_per_page = 3` shows
  three picked reviews in your own loop design (because of `'type' => 'posts'`), and the source
  is offered in the Query Loop block's *Random pick* menu.

A real-world source is in Pulse Question: `src/Front/AdNetworkSources.php` registers its recent
answers (comments) and past questions (posts ordered by the day they were last asked, leaving
out today's question).

## Tips

- **Keep items cheap.** It runs on every page view that shows the source (and every refresh).
  Ask for IDs only, use `no_found_rows`, and respect `$pool`.
- **Return at most `$pool` items** (all of them when it's `0`), newest first. The pool setting
  only works if you respect it.
- **Return `''` from render** when nothing is left to show (say, the picked posts were deleted);
  the spot then stays empty.
- **Translations:** register on `adn_register_sources`, not earlier, so `__()` works.
- **Your plugin without Ad Network:** check `function_exists( 'adn_register_source' )` and
  `function_exists( 'adn_source_spot' )`, and keep your own fallback list.

## Reference

| Function / hook | Since | Purpose |
| --- | --- | --- |
| `adn_register_sources` (action) | 0.5.0 | Register sources here |
| `adn_register_source( $key, $args )` | 0.5.0 | Add a source; returns false if the key or callbacks are invalid |
| `adn_source_spot( $key, $count = 6, $args = [] )` | 0.5.0 | The spot's HTML, or `''` |
| `adn_source_pick( $key, $count = 6, $args = [] )` | 0.5.1 | The picked IDs only |
| `[adn_slot source="" count="" look=""]` | 0.5.0 (`look` 0.8.0) | The spot from a shortcode |
| `ads_every`, `ads_category`, `ads_size` (args / shortcode attributes) | 0.10.0 | Ads mixed into the list, replacing the source's settings |
| `adn_random`, `adn_pool`, `adn_half_life`, `adn_order` (WP_Query args) | 0.6.0 / 0.7.0 | Random picks in post loops |
| Query Loop block: *Random pick (Ad Network)* (stored as `query.adnRandom`) | 0.9.0 | Random picks in the block editor; lists sources with `'type' => 'posts'` |
