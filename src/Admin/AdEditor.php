<?php
/**
 * The ad edit screen: its sizes (each an image or HTML), link, star rating, frequency caps, schedule and targeting.
 *
 * Under the title are five tabs (WP Foundation's Tabs): Sizes, Link & rating, Frequency, Schedule
 * and Targeting. Each tab's label shows a short state, and a tab with something to fix gets a
 * mark. The Sizes tab lists every size and version on the left, grouped by size, and edits the
 * chosen one on the right.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Admin;

use AdNetwork\Ads;
use AdNetwork\Caps;
use AdNetwork\Members;
use AdNetwork\Schedule;
use AdNetwork\Targeting;
use AdNetwork\App;
use AdNetwork\Features;
use AdNetwork\Integrations\LinkCloaker;
use AdNetwork\Settings;
use AdNetwork\Vendor\Bignall\WPFoundation\Admin\Tabs;
use AdNetwork\Sizes;
use AdNetwork\Stats\Report;
use AdNetwork\Tracking\Rollup;

final class AdEditor {

	private const NONCE = 'adn_ad_nonce';

	public static function init(): void {
		add_action( 'add_meta_boxes_' . Ads::POST_TYPE, array( self::class, 'metaBoxes' ) );
		add_action( 'edit_form_after_title', array( self::class, 'render' ) );
		add_action( 'save_post_' . Ads::POST_TYPE, array( self::class, 'save' ), 5, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		add_filter( 'enter_title_here', array( self::class, 'titlePlaceholder' ), 10, 2 );
	}

	public static function titlePlaceholder( string $text, \WP_Post $post ): string {
		return Ads::POST_TYPE === $post->post_type ? __( 'Ad name (only you see this)', 'ad-network' ) : $text;
	}

	public static function assets( string $hook ): void {
		$screen = get_current_screen();
		if ( ! $screen || Ads::POST_TYPE !== $screen->post_type || ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		wp_enqueue_media();
		$tabs   = Tabs::enqueue();
		$editor = wp_enqueue_code_editor( array( 'type' => 'text/html' ) );
		wp_enqueue_style( 'adn-admin', App::url( 'assets/admin.css' ), array( $tabs ), App::version() );
		wp_enqueue_script( 'adn-admin', App::url( 'assets/admin.js' ), array( 'jquery', 'wp-api-fetch', $tabs ), App::version(), true );
		wp_localize_script(
			'adn-admin',
			'adnAdmin',
			array(
				'codeEditor' => $editor ? $editor : null,
				'sizes'      => Sizes::all(),
				'i18n'       => array(
					'chooseImage' => __( 'Choose ad image', 'ad-network' ),
					'useImage'    => __( 'Use this image', 'ad-network' ),
					'mismatch'    => __( 'This image is %1$s×%2$s; the size is %3$s×%4$s. It will be scaled to fit.', 'ad-network' ),
					'removeLast'  => __( 'An ad needs at least one size. Choose a different size or image instead.', 'ad-network' ),
					'remove'      => __( 'Remove', 'ad-network' ),
					'noResults'   => __( 'Nothing found.', 'ad-network' ),
					/* translators: %d: version number, e.g. "Version 2". */
					'version'     => __( 'Version %d', 'ad-network' ),
					'noSize'      => __( 'No size chosen', 'ad-network' ),
					'image'       => __( 'Image', 'ad-network' ),
					'html'        => __( 'HTML', 'ad-network' ),
					'missing'     => __( 'Needs a size and an image or HTML', 'ad-network' ),
					'on'          => __( 'on', 'ad-network' ),
					/* translators: %d: star rating, 1 to 5. */
					'stars'       => __( '%d★', 'ad-network' ),
					/* translators: 1: width, 2: height, 3: percent the preview is shrunk to. */
					'previewDims' => __( '%1$s×%2$s, shown at %3$s%%', 'ad-network' ),
				),
			)
		);
	}

	public static function metaBoxes(): void {
		if ( Features::on( Features::STATS ) ) {
			add_meta_box( 'adn-ad-stats', __( 'Performance', 'ad-network' ), array( self::class, 'renderStats' ), Ads::POST_TYPE, 'side' );
		}
	}

	/** The tabs, under the title. */
	public static function render( \WP_Post $post ): void {
		if ( Ads::POST_TYPE !== $post->post_type ) {
			return;
		}
		$id        = $post->ID;
		$creatives = Ads::creatives( $id );
		$caps      = Caps::get( $id );
		$schedule  = Schedule::get( $id );
		$targeting = Targeting::get( $id );
		$link_id   = (int) Ads::meta( $id, 'link_id' );
		$rating    = Ads::rating( $id );
		$status    = Schedule::isEmpty( $schedule ) ? '' : Schedule::status( $schedule, time(), wp_timezone() );
		$problem   = false;
		foreach ( $creatives as $creative ) {
			$problem = $problem || ! Ads::creativeComplete( $id, $creative );
		}
		$dead     = $link_id && LinkCloaker::enabled() && LinkCloaker::isDead( $link_id );
		$reviewer = Members::isReviewer();

		wp_nonce_field( 'adn_save_ad', self::NONCE );
		( new Tabs( 'adn-ad', __( 'Ad sections', 'ad-network' ) ) )
			->tab(
				'adn-tab-sizes',
				__( 'Sizes', 'ad-network' ),
				static function () use ( $id, $creatives ): void {
					self::renderSizes( $id, $creatives );
				},
				badge: $creatives ? (string) count( $creatives ) : '',
				attention: ! $creatives || $problem
			)
			->tab(
				'adn-tab-link',
				$reviewer ? __( 'Link & rating', 'ad-network' ) : __( 'Link', 'ad-network' ),
				static function () use ( $id, $link_id, $rating, $reviewer ): void {
					self::renderLink( $id, $link_id, $rating, $reviewer );
				},
				/* translators: %d: star rating, 1 to 5. */
				badge: $reviewer ? sprintf( __( '%d★', 'ad-network' ), $rating ) : '',
				attention: $dead && $reviewer
			)
			->tab(
				'adn-tab-frequency',
				__( 'Frequency', 'ad-network' ),
				static function () use ( $caps ): void {
					self::renderCaps( $caps );
				},
				badge: $caps ? (string) count( $caps ) : ''
			)
			->tab(
				'adn-tab-schedule',
				__( 'Schedule', 'ad-network' ),
				static function () use ( $id ): void {
					self::renderSchedule( $id );
				},
				badge: Schedule::ENDED === $status ? __( 'ended', 'ad-network' ) : ( '' !== $status || ! Schedule::isEmpty( $schedule ) ? __( 'on', 'ad-network' ) : '' ),
				attention: Schedule::ENDED === $status
			)
			->tab(
				'adn-tab-targeting',
				__( 'Targeting', 'ad-network' ),
				static function () use ( $id ): void {
					self::renderTargeting( $id );
				},
				badge: Targeting::isEmpty( $targeting ) && ! $targeting['missing'] ? '' : __( 'on', 'ad-network' ),
				attention: $targeting['missing']
			)
			->warnOnLeave()
			->render();
		?>
		<p class="description adn-ad-note"><?php esc_html_e( 'Publish the ad to put it in rotation. Switch it to Draft to pause it.', 'ad-network' ); ?></p>
		<?php
	}

	/**
	 * The Sizes tab: every size and version listed on the left, grouped by size, and the chosen
	 * one edited on the right. The list is built by admin.js from the editors; without
	 * JavaScript, the editors are shown one after another.
	 *
	 * @param list<array{id: string, size: string, type: string, image_id: int, alt: string, html: string, third_party: int}> $creatives
	 */
	private static function renderSizes( int $id, array $creatives ): void {
		$can_code = Settings::scriptsAllowed() && current_user_can( 'unfiltered_html' );
		if ( ! $creatives ) {
			$creatives = array( array( 'id' => '', 'size' => '', 'type' => Ads::TYPE_IMAGE, 'image_id' => 0, 'alt' => '', 'html' => '', 'third_party' => 0 ) );
		}
		?>
		<p class="description adn-tab-intro"><?php esc_html_e( 'Give the ad one or more sizes, each an image or HTML. Add a size more than once for different versions of it (three 250×250 images, say): they take turns. The ad can show in spots of any of its sizes, and in "any size" spots for its categories (in one of its versions, at random). It shows at most once on a page. Turn sizes on or off in Ads → Settings.', 'ad-network' ); ?></p>
		<div class="adn-sizes-layout" id="adn-sizes-layout">
			<div class="adn-sizes-nav">
				<ul class="adn-sizes-nav__list" id="adn-sizes-nav" aria-label="<?php esc_attr_e( 'Sizes and versions', 'ad-network' ); ?>"></ul>
				<p><button type="button" class="button" id="adn-size-add"><?php esc_html_e( '+ Add a size', 'ad-network' ); ?></button></p>
			</div>
			<div class="adn-sizes" id="adn-sizes" data-next="<?php echo esc_attr( (string) count( $creatives ) ); ?>">
				<?php
				foreach ( $creatives as $index => $creative ) {
					self::renderSize( (string) $index, $creative, $can_code );
				}
				?>
			</div>
		</div>
		<template id="adn-size-template">
			<?php self::renderSize( '__i__', array( 'id' => '', 'size' => '', 'type' => Ads::TYPE_IMAGE, 'image_id' => 0, 'alt' => '', 'html' => '', 'third_party' => 0 ), $can_code ); ?>
		</template>
		<?php
	}

	/**
	 * The Link & rating tab. Members see only the URL: the rating and cloaked links are the
	 * site's to choose.
	 */
	private static function renderLink( int $id, int $link_id, int $rating, bool $reviewer ): void {
		$cloaker = $reviewer && LinkCloaker::enabled();
		$links   = $cloaker ? LinkCloaker::choices( $link_id ) : array();
		?>
		<table class="form-table adn-ad-form" role="presentation">
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $cloaker ? 'adn-link' : 'adn-url' ); ?>"><?php esc_html_e( 'Link', 'ad-network' ); ?></label></th>
				<td>
					<?php if ( $cloaker ) : ?>
						<select id="adn-link" name="adn[link_id]">
							<option value="0"><?php esc_html_e( '— Use the URL below —', 'ad-network' ); ?></option>
							<?php foreach ( $links as $lid => $title ) : ?>
								<option value="<?php echo esc_attr( (string) $lid ); ?>" <?php selected( $link_id, $lid ); ?>><?php echo esc_html( $title ); ?></option>
							<?php endforeach; ?>
						</select>
						<a href="<?php echo esc_url( LinkCloaker::addUrl() ); ?>" target="_blank"><?php esc_html_e( 'Add a link', 'ad-network' ); ?></a>
						<p class="description"><?php esc_html_e( 'Clicks go through your cloaked link, tagged with this ad\'s sub-ID so the link\'s click log shows which ad sent them.', 'ad-network' ); ?></p>
						<?php if ( $link_id && LinkCloaker::isDead( $link_id ) ) : ?>
							<p class="adn-warning"><?php esc_html_e( 'The affiliate network says this link no longer pays, so the ad is not being shown.', 'ad-network' ); ?></p>
						<?php endif; ?>
						<p><label for="adn-url"><?php esc_html_e( 'Or a direct URL', 'ad-network' ); ?></label></p>
					<?php elseif ( $reviewer && Features::on( Features::LINK_CLOAKER ) ) : ?>
						<p class="description"><?php esc_html_e( 'Install Bignall Offer Links to pick from your cloaked, tracked links.', 'ad-network' ); ?></p>
					<?php endif; ?>
					<input type="url" class="regular-text" id="adn-url" name="adn[url]" value="<?php echo esc_attr( Ads::meta( $id, 'url' ) ); ?>" placeholder="https://">
					<p class="description"><?php esc_html_e( 'Used by all the ad\'s sizes: image sizes need it, and HTML sizes put it wherever they have {{url}}.', 'ad-network' ); ?></p>
				</td>
			</tr>
			<?php if ( $reviewer ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Rating', 'ad-network' ); ?></th>
				<td>
					<fieldset class="adn-stars">
						<legend class="screen-reader-text"><?php esc_html_e( 'Rating', 'ad-network' ); ?></legend>
						<?php for ( $star = Ads::MAX_RATING; $star >= Ads::MIN_RATING; $star-- ) : ?>
							<input type="radio" id="adn-rating-<?php echo esc_attr( (string) $star ); ?>" name="adn[rating]" value="<?php echo esc_attr( (string) $star ); ?>" <?php checked( $rating, $star ); ?>>
							<label for="adn-rating-<?php echo esc_attr( (string) $star ); ?>" title="<?php echo esc_attr( sprintf( /* translators: %d: number of stars */ _n( '%d star', '%d stars', $star, 'ad-network' ), $star ) ); ?>">
								<span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %d: number of stars */ _n( '%d star', '%d stars', $star, 'ad-network' ), $star ) ); ?></span>
							</label>
						<?php endfor; ?>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Higher-rated ads are shown more often. Ads are picked at random, and a 5-star ad comes up five times as often as a 1-star ad in the same spot.', 'ad-network' ); ?></p>
				</td>
			</tr>
			<?php endif; ?>
		</table>
		<?php
	}

	/**
	 * The Frequency tab.
	 *
	 * @param list<array{limit: int, period: string, per: string}> $caps
	 */
	private static function renderCaps( array $caps ): void {
		?>
		<p class="description adn-tab-intro"><?php esc_html_e( 'How often one visitor may see this ad. A view is half the ad on screen for a second. Count across the whole ad, for each of its sizes, or for each version. With no caps, there\'s no limit. Counts are kept in the visitor\'s browser, so clearing browser data starts them again.', 'ad-network' ); ?></p>
		<div class="adn-caps" id="adn-caps" data-next="<?php echo esc_attr( (string) count( $caps ) ); ?>">
			<?php
			foreach ( $caps as $index => $rule ) {
				self::renderCap( (string) $index, $rule );
			}
			?>
		</div>
		<input type="hidden" name="adn[caps_sent]" value="1">
		<p><button type="button" class="button" id="adn-cap-add"><?php esc_html_e( '+ Add a cap', 'ad-network' ); ?></button></p>
		<template id="adn-cap-template">
			<?php self::renderCap( '__i__', array( 'limit' => 3, 'period' => 'day', 'per' => Caps::PER_AD ) ); ?>
		</template>
		<?php
	}

	/** The Targeting section: device, and where the ad only shows and never shows. */
	private static function renderTargeting( int $id ): void {
		$targeting = Targeting::get( $id );
		?>
		<p class="description adn-tab-intro"><?php esc_html_e( 'Where the ad shows. Leave it all blank to show it everywhere. "Only show on" shows it just on pages that match something there; "Never show on" leaves out pages that match anything there. A category covers its child categories, and its archive page.', 'ad-network' ); ?></p>
		<?php if ( $targeting['missing'] ) : ?>
			<p class="adn-warning"><?php esc_html_e( 'This ad came from another site, and the categories or tags it\'s meant to show on aren\'t on this site, so it doesn\'t show. Choose where it should show and update the ad.', 'ad-network' ); ?></p>
		<?php endif; ?>
		<input type="hidden" name="adn[targeting_sent]" value="1">
		<table class="form-table adn-ad-form" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Devices', 'ad-network' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Devices', 'ad-network' ); ?></legend>
						<?php
						$devices = array(
							''                         => __( 'Phones and desktops', 'ad-network' ),
							Targeting::DEVICE_DESKTOP => __( 'Desktops only', 'ad-network' ),
							Targeting::DEVICE_MOBILE  => __( 'Phones only', 'ad-network' ),
						);
						foreach ( $devices as $value => $label ) :
							?>
							<label class="adn-schedule-day"><input type="radio" name="adn[targeting][device]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $targeting['device'], $value ); ?>> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Only show on', 'ad-network' ); ?></th>
				<td><?php self::renderTargetList( 'include', $targeting['include'] ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Never show on', 'ad-network' ); ?></th>
				<td><?php self::renderTargetList( 'exclude', $targeting['exclude'] ); ?></td>
			</tr>
		</table>
		<?php
	}

	/**
	 * One targeting list: kinds of page, categories and tags, and specific posts.
	 *
	 * @param string                                                     $which "include" or "exclude".
	 * @param array{kinds: list<string>, terms: list<int>, posts: list<int>} $list  The list.
	 */
	private static function renderTargetList( string $which, array $list ): void {
		$name = 'adn[targeting][' . $which . ']';
		?>
		<div class="adn-target">
			<details class="adn-target__part" <?php echo $list['kinds'] ? 'open' : ''; ?>>
				<summary><?php esc_html_e( 'Kinds of page', 'ad-network' ); ?><?php echo $list['kinds'] ? ' (' . esc_html( (string) count( $list['kinds'] ) ) . ')' : ''; ?></summary>
				<div class="adn-target__box">
					<?php foreach ( Targeting::kindChoices() as $kind => $label ) : ?>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[kinds][]" value="<?php echo esc_attr( $kind ); ?>" <?php checked( in_array( $kind, $list['kinds'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
				</div>
			</details>
			<?php foreach ( self::targetTaxonomies() as $taxonomy ) : ?>
				<?php
				$terms = get_terms(
					array(
						'taxonomy'   => $taxonomy->name,
						'hide_empty' => false,
						'number'     => 300,
						'orderby'    => 'name',
					)
				);
				if ( ! is_array( $terms ) || ! $terms ) {
					continue;
				}
				$chosen = array_filter( $terms, static fn ( \WP_Term $t ): bool => in_array( (int) $t->term_id, $list['terms'], true ) );
				?>
				<details class="adn-target__part" <?php echo $chosen ? 'open' : ''; ?>>
					<summary><?php echo esc_html( $taxonomy->labels->name ); ?><?php echo $chosen ? ' (' . esc_html( (string) count( $chosen ) ) . ')' : ''; ?></summary>
					<div class="adn-target__box adn-target__box--scroll">
						<?php foreach ( self::termsInOrder( $terms ) as $depth_term ) : ?>
							<?php list( $term, $depth ) = $depth_term; ?>
							<label style="padding-left: <?php echo esc_attr( (string) ( $depth * 16 ) ); ?>px"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[terms][]" value="<?php echo esc_attr( (string) $term->term_id ); ?>" <?php checked( in_array( (int) $term->term_id, $list['terms'], true ) ); ?>> <?php echo esc_html( $term->name ); ?></label>
						<?php endforeach; ?>
					</div>
				</details>
			<?php endforeach; ?>
			<details class="adn-target__part" <?php echo $list['posts'] ? 'open' : ''; ?>>
				<summary><?php esc_html_e( 'Specific posts and pages', 'ad-network' ); ?><?php echo $list['posts'] ? ' (' . esc_html( (string) count( $list['posts'] ) ) . ')' : ''; ?></summary>
				<div class="adn-target__box adn-target-posts" data-name="<?php echo esc_attr( $name ); ?>[posts][]">
					<ul class="adn-target-posts__chosen">
						<?php foreach ( $list['posts'] as $post_id ) : ?>
							<li><input type="hidden" name="<?php echo esc_attr( $name ); ?>[posts][]" value="<?php echo esc_attr( (string) $post_id ); ?>"><?php echo esc_html( get_the_title( $post_id ) ?: '#' . $post_id ); ?> <button type="button" class="button-link button-link-delete adn-target-posts__remove"><?php esc_html_e( 'Remove', 'ad-network' ); ?></button></li>
						<?php endforeach; ?>
					</ul>
					<label class="screen-reader-text" for="adn-target-<?php echo esc_attr( $which ); ?>-search"><?php esc_html_e( 'Find a post or page', 'ad-network' ); ?></label>
					<input type="search" class="regular-text adn-target-posts__search" id="adn-target-<?php echo esc_attr( $which ); ?>-search" placeholder="<?php esc_attr_e( 'Find a post or page…', 'ad-network' ); ?>" autocomplete="off">
					<ul class="adn-target-posts__results"></ul>
				</div>
			</details>
		</div>
		<?php
	}

	/**
	 * Taxonomies an ad can target: public ones with archive pages, other than the ads' own.
	 *
	 * @return list<\WP_Taxonomy>
	 */
	private static function targetTaxonomies(): array {
		$out = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( in_array( $taxonomy->name, array( Ads::TAXONOMY, 'post_format' ), true ) || ! is_taxonomy_viewable( $taxonomy ) ) {
				continue;
			}
			$out[] = $taxonomy;
		}
		return $out;
	}

	/**
	 * Terms with children under their parents, with their depth.
	 *
	 * @param list<\WP_Term> $terms Terms.
	 * @return list<array{0: \WP_Term, 1: int}>
	 */
	private static function termsInOrder( array $terms ): array {
		$children = array();
		$ids      = array();
		foreach ( $terms as $term ) {
			$ids[ (int) $term->term_id ] = true;
		}
		foreach ( $terms as $term ) {
			// A parent outside the list (past the limit): show it at the top level.
			$parent                = isset( $ids[ (int) $term->parent ] ) ? (int) $term->parent : 0;
			$children[ $parent ][] = $term;
		}
		$out  = array();
		$walk = static function ( int $parent, int $depth ) use ( &$walk, &$out, $children ): void {
			foreach ( $children[ $parent ] ?? array() as $term ) {
				$out[] = array( $term, $depth );
				$walk( (int) $term->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		return $out;
	}

	/** The Schedule section: start, end, days and hours. */
	private static function renderSchedule( int $id ): void {
		$schedule = Schedule::get( $id );
		$tz       = wp_timezone();
		$local    = static fn ( int $ts ): string => $ts ? ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( 'Y-m-d\TH:i' ) : '';
		$hours    = $schedule['from'] !== $schedule['to'];
		$status   = self::scheduleStatus( $schedule );
		?>
		<p class="description adn-tab-intro">
			<?php
			printf(
				/* translators: %s: time zone name, e.g. "Europe/London" or "UTC+1". */
				esc_html__( 'When the ad runs. Leave it all blank to run it whenever it\'s published. Times are in the site\'s time zone (%s).', 'ad-network' ),
				esc_html( wp_timezone_string() )
			);
			?>
		</p>
		<table class="form-table adn-ad-form adn-schedule" role="presentation">
			<tr>
				<th scope="row"><label for="adn-schedule-start"><?php esc_html_e( 'Starts', 'ad-network' ); ?></label></th>
				<td><input type="datetime-local" id="adn-schedule-start" name="adn[schedule][start]" value="<?php echo esc_attr( $local( $schedule['start'] ) ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="adn-schedule-end"><?php esc_html_e( 'Ends', 'ad-network' ); ?></label></th>
				<td><input type="datetime-local" id="adn-schedule-end" name="adn[schedule][end]" value="<?php echo esc_attr( $local( $schedule['end'] ) ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Days', 'ad-network' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Days', 'ad-network' ); ?></legend>
						<?php foreach ( Schedule::dayChoices() as $day => $label ) : ?>
							<label class="adn-schedule-day"><input type="checkbox" name="adn[schedule][days][]" value="<?php echo esc_attr( (string) $day ); ?>" <?php checked( ! $schedule['days'] || in_array( $day, $schedule['days'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Hours', 'ad-network' ); ?></th>
				<td>
					<label for="adn-schedule-from"><?php esc_html_e( 'From', 'ad-network' ); ?></label>
					<input type="time" id="adn-schedule-from" name="adn[schedule][from]" value="<?php echo esc_attr( $hours ? Schedule::time( $schedule['from'] ) : '' ); ?>">
					<label for="adn-schedule-to"><?php esc_html_e( 'to', 'ad-network' ); ?></label>
					<input type="time" id="adn-schedule-to" name="adn[schedule][to]" value="<?php echo esc_attr( $hours ? Schedule::time( $schedule['to'] ) : '' ); ?>">
					<p class="description"><?php esc_html_e( 'Leave blank for all day. A later "from" than "to" runs past midnight (22:00 to 02:00).', 'ad-network' ); ?></p>
				</td>
			</tr>
		</table>
		<input type="hidden" name="adn[schedule_sent]" value="1">
		<?php if ( '' !== $status ) : ?>
			<p class="adn-schedule-status"><strong><?php echo esc_html( $status ); ?></strong></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Where the ad's schedule stands now, in words, or '' for no schedule.
	 *
	 * @param array{start: int, end: int, days: list<int>, from: int, to: int} $schedule
	 */
	public static function scheduleStatus( array $schedule ): string {
		if ( Schedule::isEmpty( $schedule ) ) {
			return '';
		}
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		switch ( Schedule::status( $schedule, time(), wp_timezone() ) ) {
			case Schedule::NOT_YET:
				/* translators: %s: date and time */
				return sprintf( __( 'Starts %s.', 'ad-network' ), wp_date( $format, $schedule['start'] ) );
			case Schedule::ENDED:
				/* translators: %s: date and time */
				return sprintf( __( 'Ended %s.', 'ad-network' ), wp_date( $format, $schedule['end'] ) );
			case Schedule::OFF_HOURS:
				return __( 'Outside its days or hours right now.', 'ad-network' );
			default:
				return $schedule['end']
					/* translators: %s: date and time */
					? sprintf( __( 'Running now, until %s.', 'ad-network' ), wp_date( $format, $schedule['end'] ) )
					: __( 'Running now.', 'ad-network' );
		}
	}

	/**
	 * A schedule from the form: local date-times to timestamps, "09:30" to minutes.
	 *
	 * @param array<string, mixed> $in The form's schedule fields.
	 * @return array{start: int, end: int, days: list<int>, from: int, to: int}
	 */
	public static function scheduleFromForm( array $in ): array {
		$tz    = wp_timezone();
		$stamp = static function ( mixed $value ) use ( $tz ): int {
			$date = is_string( $value ) && '' !== $value ? \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $value, $tz ) : false;
			return $date ? $date->getTimestamp() : 0;
		};
		$from = trim( (string) ( $in['from'] ?? '' ) );
		$to   = trim( (string) ( $in['to'] ?? '' ) );
		return Schedule::clean(
			array(
				'start' => $stamp( $in['start'] ?? '' ),
				'end'   => $stamp( $in['end'] ?? '' ),
				// No day ticked would never run: treat it as every day.
				'days'  => is_array( $in['days'] ?? null ) ? $in['days'] : array(),
				// Hours count only when both ends are set.
				'from'  => '' !== $from && '' !== $to ? $from : 0,
				'to'    => '' !== $from && '' !== $to ? $to : 0,
			)
		);
	}

	/**
	 * One frequency cap: "At most [3] times per [day] [for the whole ad]".
	 *
	 * @param string                                       $index Position in the form ('__i__' in the template).
	 * @param array{limit: int, period: string, per: string} $rule  The cap.
	 */
	private static function renderCap( string $index, array $rule ): void {
		$name = 'adn[caps][' . $index . ']';
		$id   = 'adn-cap-' . $index;
		?>
		<p class="adn-cap">
			<label for="<?php echo esc_attr( $id ); ?>-limit"><?php esc_html_e( 'At most', 'ad-network' ); ?></label>
			<input type="number" class="small-text" id="<?php echo esc_attr( $id ); ?>-limit" name="<?php echo esc_attr( $name ); ?>[limit]" min="1" max="<?php echo esc_attr( (string) Caps::MAX_LIMIT ); ?>" value="<?php echo esc_attr( (string) $rule['limit'] ); ?>">
			<label for="<?php echo esc_attr( $id ); ?>-period"><?php esc_html_e( 'times per', 'ad-network' ); ?></label>
			<select id="<?php echo esc_attr( $id ); ?>-period" name="<?php echo esc_attr( $name ); ?>[period]">
				<?php foreach ( Caps::periodChoices() as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $rule['period'], $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="<?php echo esc_attr( $id ); ?>-per"><?php esc_html_e( 'Counted', 'ad-network' ); ?></label>
			<select id="<?php echo esc_attr( $id ); ?>-per" name="<?php echo esc_attr( $name ); ?>[per]">
				<?php foreach ( Caps::perChoices() as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $rule['per'], $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="button" class="button-link button-link-delete adn-cap-remove"><?php esc_html_e( 'Remove', 'ad-network' ); ?></button>
		</p>
		<?php
	}

	/**
	 * One size of the ad: its size, and its image or HTML.
	 *
	 * @param string                                                                                       $index    Position in the form ('__i__' in the template).
	 * @param array{id: string, size: string, type: string, image_id: int, alt: string, html: string, third_party: int} $creative The size.
	 * @param bool                                                                                         $can_code Whether the user may save third-party code.
	 */
	private static function renderSize( string $index, array $creative, bool $can_code ): void {
		$name      = 'adn[sizes][' . $index . ']';
		$id        = 'adn-size-' . $index;
		$size      = $creative['size'];
		$enabled   = Sizes::enabled();
		$image_id  = $creative['image_id'];
		$image_src = $image_id ? wp_get_attachment_image_url( $image_id, 'full' ) : '';
		$image     = $image_id ? wp_get_attachment_metadata( $image_id ) : array();
		$type      = $creative['type'];
		?>
		<div class="adn-size-card" data-index="<?php echo esc_attr( $index ); ?>">
			<div class="adn-size-card__bar">
				<h3 class="adn-size-card__title"></h3>
				<button type="button" class="button-link adn-size-version"><?php esc_html_e( '+ Another version of this size', 'ad-network' ); ?></button>
			</div>
			<div class="adn-size-card__head">
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>[id]" value="<?php echo esc_attr( $creative['id'] ); ?>">
				<label class="screen-reader-text" for="<?php echo esc_attr( $id ); ?>-key"><?php esc_html_e( 'Size', 'ad-network' ); ?></label>
				<select id="<?php echo esc_attr( $id ); ?>-key" name="<?php echo esc_attr( $name ); ?>[size]" class="adn-size-key">
					<option value=""><?php esc_html_e( '— Choose a size —', 'ad-network' ); ?></option>
					<?php foreach ( Sizes::formats() as $format => $format_label ) : ?>
						<?php
						$group = array_filter( Sizes::all(), static fn ( array $s, string $k ): bool => $s['format'] === $format && ( isset( $enabled[ $k ] ) || $k === $size ), ARRAY_FILTER_USE_BOTH );
						if ( ! $group ) {
							continue;
						}
						?>
						<optgroup label="<?php echo esc_attr( $format_label ); ?>">
							<?php foreach ( $group as $key => $s ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $size, $key ); ?>>
									<?php echo esc_html( Sizes::label( $key ) . ( isset( $enabled[ $key ] ) ? '' : ' — ' . __( 'turned off in Settings', 'ad-network' ) ) ); ?>
								</option>
							<?php endforeach; ?>
						</optgroup>
					<?php endforeach; ?>
				</select>
				<span class="adn-size-card__type">
					<label><input type="radio" class="adn-size-type" name="<?php echo esc_attr( $name ); ?>[type]" value="image" <?php checked( $type, Ads::TYPE_IMAGE ); ?>> <?php esc_html_e( 'Image', 'ad-network' ); ?></label>
					<label><input type="radio" class="adn-size-type" name="<?php echo esc_attr( $name ); ?>[type]" value="html" <?php checked( $type, Ads::TYPE_HTML ); ?>> <?php esc_html_e( 'HTML', 'ad-network' ); ?></label>
				</span>
				<button type="button" class="button-link button-link-delete adn-size-remove"><?php esc_html_e( 'Remove this size', 'ad-network' ); ?></button>
			</div>
			<div class="adn-size-card__body adn-type-image">
				<input type="hidden" class="adn-image-id" name="<?php echo esc_attr( $name ); ?>[image_id]" value="<?php echo esc_attr( (string) $image_id ); ?>">
				<div class="adn-image-preview">
					<?php if ( $image_src ) : ?>
						<img src="<?php echo esc_url( $image_src ); ?>" alt="">
					<?php endif; ?>
				</div>
				<p class="adn-warning adn-image-warning" data-width="<?php echo esc_attr( (string) ( $image['width'] ?? '' ) ); ?>" data-height="<?php echo esc_attr( (string) ( $image['height'] ?? '' ) ); ?>"></p>
				<p>
					<button type="button" class="button adn-image-choose"><?php esc_html_e( 'Choose image', 'ad-network' ); ?></button>
					<button type="button" class="button-link button-link-delete adn-image-remove" <?php echo $image_id ? '' : 'hidden'; ?>><?php esc_html_e( 'Remove image', 'ad-network' ); ?></button>
				</p>
				<p>
					<label for="<?php echo esc_attr( $id ); ?>-alt"><?php esc_html_e( 'Alt text', 'ad-network' ); ?></label><br>
					<input type="text" class="regular-text adn-alt" id="<?php echo esc_attr( $id ); ?>-alt" name="<?php echo esc_attr( $name ); ?>[alt]" value="<?php echo esc_attr( $creative['alt'] ); ?>">
				</p>
			</div>
			<div class="adn-size-card__body adn-type-html">
				<label class="screen-reader-text" for="<?php echo esc_attr( $id ); ?>-html"><?php esc_html_e( 'HTML', 'ad-network' ); ?></label>
				<textarea id="<?php echo esc_attr( $id ); ?>-html" name="<?php echo esc_attr( $name ); ?>[html]" rows="10" class="large-text code adn-html"><?php echo esc_textarea( $creative['html'] ); ?></textarea>
				<p class="description">
					<?php
					printf(
						/* translators: 1: {{url}} placeholder, 2: example shortcode */
						esc_html__( 'Use %1$s wherever you want the ad\'s link below, or link to any affiliate link with %2$s.', 'ad-network' ),
						'<code>{{url}}</code>',
						'<code>' . esc_html( sprintf( '[%1$s slug="…"]…[/%1$s]', LinkCloaker::shortcode() ) ) . '</code>'
					);
					?>
				</p>
				<div class="adn-html-preview" hidden>
					<p class="adn-html-preview__label"><?php esc_html_e( 'Preview', 'ad-network' ); ?> <span class="adn-html-preview__dims"></span></p>
					<div class="adn-html-preview__box"><iframe class="adn-html-preview__frame" sandbox="" tabindex="-1" title="<?php esc_attr_e( 'Preview of this version', 'ad-network' ); ?>"></iframe></div>
					<p class="description adn-html-preview__note" hidden><?php esc_html_e( 'Scripts, iframes and other third-party code don\'t run in the preview.', 'ad-network' ); ?></p>
				</div>
				<?php if ( $can_code ) : ?>
					<p class="description"><?php esc_html_e( 'Third-party ad code (scripts, iframes) is allowed. Sizes containing it are served exactly as pasted.', 'ad-network' ); ?></p>
				<?php elseif ( Settings::scriptsAllowed() ) : ?>
					<p class="adn-warning"><?php esc_html_e( 'Your account can\'t save scripts or iframes; they will be removed when you save.', 'ad-network' ); ?></p>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'Scripts, iframes and other third-party ad code are removed on save. An administrator can allow them in Ads → Settings.', 'ad-network' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	public static function renderStats( \WP_Post $post ): void {
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p>' . esc_html__( 'Stats appear once the ad is running.', 'ad-network' ) . '</p>';
			return;
		}
		Rollup::refresh();
		$filter = array( 'ad' => $post->ID );
		$week   = Report::lastDays( 7, $filter )->totals();
		$month  = Report::lastDays( 30, $filter )->totals();
		$rows   = array(
			'serves' => __( 'Served', 'ad-network' ),
			'views'  => __( 'Viewed', 'ad-network' ),
			'clicks' => __( 'Clicks', 'ad-network' ),
		);
		?>
		<table class="widefat striped adn-stats">
			<thead><tr><th></th><th><?php esc_html_e( '7 days', 'ad-network' ); ?></th><th><?php esc_html_e( '30 days', 'ad-network' ); ?></th></tr></thead>
			<tbody>
				<?php foreach ( $rows as $key => $label ) : ?>
					<tr><th><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( number_format_i18n( $week[ $key ] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $month[ $key ] ) ); ?></td></tr>
				<?php endforeach; ?>
				<tr><th><?php esc_html_e( 'CTR', 'ad-network' ); ?></th><td><?php echo esc_html( Report::ctr( $week ) ); ?></td><td><?php echo esc_html( Report::ctr( $month ) ); ?></td></tr>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Viewed: at least half the ad was on screen for a second. CTR is clicks per view.', 'ad-network' ); ?></p>
		<?php if ( current_user_can( StatsPage::CAPABILITY ) ) : ?>
			<p><a href="<?php echo esc_url( StatsPage::url( $filter ) ); ?>"><?php esc_html_e( 'Full stats', 'ad-network' ); ?> &rarr;</a></p>
		<?php endif; ?>
		<?php
	}

	public static function save( int $post_id, \WP_Post $post ): void {
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), 'adn_save_ad' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field by field below.
		$in = isset( $_POST['adn'] ) && is_array( $_POST['adn'] ) ? wp_unslash( $_POST['adn'] ) : array();

		$allow_active = Settings::scriptsAllowed() && current_user_can( 'unfiltered_html' );
		$stripped     = false;
		$creatives    = array();
		foreach ( is_array( $in['sizes'] ?? null ) ? $in['sizes'] : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$size = sanitize_key( (string) ( $row['size'] ?? '' ) );
			if ( ! Sizes::exists( $size ) ) {
				continue; // A size row left blank.
			}
			if ( Ads::TYPE_HTML === ( $row['type'] ?? '' ) ) {
				$raw  = (string) ( $row['html'] ?? '' );
				$html = Ads::sanitizeHtml( $raw, $allow_active );
				if ( $html !== $raw && Ads::containsActiveCode( $raw ) ) {
					$stripped = true;
				}
				$creatives[] = array(
					'id'          => (string) ( $row['id'] ?? '' ),
					'size'        => $size,
					'type'        => Ads::TYPE_HTML,
					'html'        => $html,
					'third_party' => Ads::containsActiveCode( $html ) ? 1 : 0,
				);
			} else {
				$image_id    = absint( $row['image_id'] ?? 0 );
				$creatives[] = array(
					'id'       => (string) ( $row['id'] ?? '' ),
					'size'     => $size,
					'type'     => Ads::TYPE_IMAGE,
					'image_id' => $image_id && wp_attachment_is_image( $image_id ) ? $image_id : 0,
					'alt'      => sanitize_text_field( (string) ( $row['alt'] ?? '' ) ),
				);
			}
		}
		Ads::setCreatives( $post_id, $creatives );
		if ( $stripped ) {
			set_transient( 'adn_stripped_' . get_current_user_id(), 1, MINUTE_IN_SECONDS );
		}

		// The rating and cloaked link are the site's: members' forms don't have them.
		$reviewer = Members::isReviewer();

		// Keep a saved cloaked link while the feature is off; its field isn't on the form.
		if ( $reviewer && LinkCloaker::enabled() ) {
			$link_id = absint( $in['link_id'] ?? 0 );
			Ads::setMeta( $post_id, 'link_id', $link_id && get_post_type( $link_id ) === LinkCloaker::postType() ? $link_id : 0 );
		}

		$url = esc_url_raw( trim( (string) ( $in['url'] ?? '' ) ), array( 'http', 'https' ) );
		Ads::setMeta( $post_id, 'url', $url );

		if ( $reviewer ) {
			Ads::setMeta( $post_id, 'rating', Ads::clampRating( (int) ( $in['rating'] ?? Ads::DEFAULT_RATING ) ) );
		} elseif ( ! metadata_exists( 'post', $post_id, '_adn_rating' ) ) {
			Ads::setMeta( $post_id, 'rating', Ads::DEFAULT_RATING );
		}

		if ( ! empty( $in['targeting_sent'] ) ) {
			// Saving here replaces targeting that came from another site (and its "missing" flag).
			Targeting::set( $post_id, is_array( $in['targeting'] ?? null ) ? $in['targeting'] : array() );
		}

		if ( ! empty( $in['schedule_sent'] ) ) {
			Schedule::set( $post_id, self::scheduleFromForm( is_array( $in['schedule'] ?? null ) ? $in['schedule'] : array() ) );
		}

		if ( ! empty( $in['caps_sent'] ) ) {
			Caps::set( $post_id, is_array( $in['caps'] ?? null ) ? $in['caps'] : array() );
		}

		if ( 'publish' === $post->post_status && ! Ads::isComplete( $post_id ) ) {
			set_transient( 'adn_incomplete_' . get_current_user_id(), 1, MINUTE_IN_SECONDS );
		}
	}

	public static function notices(): void {
		$screen = get_current_screen();
		if ( ! $screen || Ads::POST_TYPE !== $screen->post_type || 'post' !== $screen->base ) {
			return;
		}
		$user = get_current_user_id();
		if ( get_transient( 'adn_stripped_' . $user ) ) {
			delete_transient( 'adn_stripped_' . $user );
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Scripts, iframes or other active code were removed from the HTML because third-party ad code isn\'t allowed (see Ads → Settings) or your account can\'t save it.', 'ad-network' ) . '</p></div>';
		}
		if ( get_transient( 'adn_incomplete_' . $user ) ) {
			delete_transient( 'adn_incomplete_' . $user );
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'This ad is published but won\'t be shown yet: it needs a size and, for image ads, an image and a link.', 'ad-network' ) . '</p></div>';
		}
	}
}
