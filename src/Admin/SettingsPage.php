<?php
/**
 * Ads → Settings, on WP Foundation's tabbed settings page: general options, the sizes and
 * placements the site uses, optional-feature settings, and how to place ads by hand.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Admin;

use AdNetwork\Ads;
use AdNetwork\App;
use AdNetwork\Features;
use AdNetwork\Placements;
use AdNetwork\Settings;
use AdNetwork\Serving\Selector;
use AdNetwork\Sizes;
use AdNetwork\Vendor\Bignall\WPFoundation\Plugin;
use AdNetwork\Vendor\Bignall\WPFoundation\Settings\Fields;
use AdNetwork\Vendor\Bignall\WPFoundation\Settings\Settings as Store;
use AdNetwork\Vendor\Bignall\WPFoundation\Settings\SettingsPage as Page;

final class SettingsPage {

	public const SLUG = 'adn-settings';

	public static function init( Plugin $plugin ): void {
		// Built on init, not while plugins load, so its labels can be translated.
		add_action( 'init', static fn () => $plugin->settingsPage( self::page() ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'plugin_action_links_' . $plugin->basename(), array( self::class, 'pluginLinks' ) );
	}

	public static function url( string $tab = '' ): string {
		$url = admin_url( 'edit.php?post_type=' . Ads::POST_TYPE . '&page=' . self::SLUG );
		return '' !== $tab ? $url . '#' . rawurlencode( $tab ) : $url;
	}

	public static function page(): Page {
		$page = ( new Page( Settings::store(), self::SLUG, __( 'Ad Network Settings', 'ad-network' ) ) )
			->parent( 'edit.php?post_type=' . Ads::POST_TYPE, __( 'Settings', 'ad-network' ) )
			->tab( 'adn-general', __( 'General', 'ad-network' ), array( self::class, 'generalTab' ) )
			->tab( 'adn-placements', __( 'Placements', 'ad-network' ), array( self::class, 'placementsTab' ) )
			->tab( 'adn-sizes', __( 'Sizes', 'ad-network' ), array( self::class, 'sizesTab' ) );

		if ( Features::on( Features::TRACKING ) ) {
			$page->tab( 'adn-tracking', __( 'Tracking', 'ad-network' ), array( self::class, 'trackingTab' ) );
		}
		if ( Features::on( Features::TODO ) && function_exists( 'todo_hub_add' ) ) {
			$page->tab( 'adn-todo', __( 'To-do list', 'ad-network' ), array( self::class, 'todoTab' ) );
		}

		return $page->tab( 'adn-help', __( 'Placing ads', 'ad-network' ), array( self::class, 'helpTab' ) );
	}

	public static function assets( string $hook ): void {
		if ( str_ends_with( $hook, '_page_' . self::SLUG ) ) {
			wp_enqueue_style( 'adn-admin', App::url( 'assets/admin.css' ), array(), App::version() );
		}
	}

	/**
	 * @param array<string, string> $links Action links.
	 * @return array<string, string>
	 */
	public static function pluginLinks( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'ad-network' ) . '</a>' );
		return $links;
	}

	public static function generalTab( Fields $f ): void {
		$f->text( 'label', __( 'Label above ads', 'ad-network' ), __( 'Shown in small print above each ad, e.g. "Advertisement" or "Sponsored". Leave empty for none.', 'ad-network' ) );
		$f->checkbox( 'new_tab', __( 'Links', 'ad-network' ), __( 'Open image ad links in a new tab', 'ad-network' ) );
		$f->checkbox(
			'unknown_any',
			__( 'Unknown categories', 'ad-network' ),
			__( 'When a spot\'s category doesn\'t exist, show any ad', 'ad-network' ),
			__( 'For a misspelled or deleted category. The spot picks from all ads (of its size, if it has one) instead of staying empty.', 'ad-network' )
		);

		if ( current_user_can( 'unfiltered_html' ) ) {
			$f->checkbox(
				'allow_scripts',
				__( 'Third-party ad code', 'ad-network' ),
				__( 'Allow HTML ads to contain scripts and iframes (e.g. AdSense)', 'ad-network' ),
				__( 'Only users who may post unfiltered HTML can save such code.', 'ad-network' )
			);
		} else {
			$f->html(
				__( 'Third-party ad code', 'ad-network' ),
				static function (): void {
					echo '<p>' . esc_html( Settings::scriptsAllowed() ? __( 'Allowed.', 'ad-network' ) : __( 'Not allowed.', 'ad-network' ) ) . ' ';
					esc_html_e( 'Only users who may post unfiltered HTML can change this.', 'ad-network' );
					echo '</p>';
				}
			);
		}

		$f->checkbox( 'remove_data', __( 'Uninstall', 'ad-network' ), __( 'Delete all ads, ad categories and settings when the plugin is deleted', 'ad-network' ) );
	}

	public static function placementsTab( Fields $f ): void {
		$f->rows(
			static function ( Store $s ): void {
				$categories = Ads::categoryChoices();
				?>
				<tr>
					<td colspan="2" class="adn-placements-cell">
						<p><?php esc_html_e( 'Ads added to the page automatically. Each can show ads from one category, or from all ads of its size. Phones (narrower than 768px) can use a different size or none.', 'ad-network' ); ?></p>
						<p class="description"><?php esc_html_e( '"Any size" shows any ad in the category without reserving space, so the page shifts a little when the ad loads. If you just turned a size on in the Sizes tab, save once before choosing it here.', 'ad-network' ); ?></p>
						<table class="widefat striped adn-placements">
							<thead>
								<tr>
									<th><?php esc_html_e( 'On', 'ad-network' ); ?></th>
									<th><?php esc_html_e( 'Placement', 'ad-network' ); ?></th>
									<th><?php esc_html_e( 'Category', 'ad-network' ); ?></th>
									<th><?php esc_html_e( 'Desktop size', 'ad-network' ); ?></th>
									<th><?php esc_html_e( 'Phone size', 'ad-network' ); ?></th>
									<th><?php esc_html_e( 'Options', 'ad-network' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( Placements::all() as $key => $placement ) : ?>
									<?php
									$config  = (array) Placements::config( $key );
									$choices = Placements::sizeChoices( $key );
									$any     = esc_html__( 'Any size (needs a category)', 'ad-network' );
									?>
									<tr>
										<td><input type="checkbox" name="<?php echo esc_attr( $s->field( 'placements', $key, 'enabled' ) ); ?>" value="1" <?php checked( ! empty( $config['enabled'] ) ); ?> aria-label="<?php echo esc_attr( $placement['label'] ); ?>"></td>
										<td><strong><?php echo esc_html( $placement['label'] ); ?></strong><br><span class="description"><?php echo esc_html( $placement['description'] ); ?></span></td>
										<td>
											<select name="<?php echo esc_attr( $s->field( 'placements', $key, 'category' ) ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: placement */ __( '%s category', 'ad-network' ), $placement['label'] ) ); ?>">
												<option value=""><?php esc_html_e( 'All ads', 'ad-network' ); ?></option>
												<?php foreach ( $categories as $slug => $cat_name ) : ?>
													<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( (string) ( $config['category'] ?? '' ), $slug ); ?>><?php echo esc_html( $cat_name ); ?></option>
												<?php endforeach; ?>
											</select>
										</td>
										<td>
											<select name="<?php echo esc_attr( $s->field( 'placements', $key, 'desktop' ) ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: placement */ __( '%s desktop size', 'ad-network' ), $placement['label'] ) ); ?>">
												<option value="<?php echo esc_attr( Selector::ANY_SIZE ); ?>" <?php selected( $config['desktop'], Selector::ANY_SIZE ); ?>><?php echo $any; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></option>
												<?php foreach ( $choices as $size_key => $size ) : ?>
													<option value="<?php echo esc_attr( $size_key ); ?>" <?php selected( $config['desktop'], $size_key ); ?>><?php echo esc_html( Sizes::label( $size_key ) ); ?></option>
												<?php endforeach; ?>
											</select>
										</td>
										<td>
											<select name="<?php echo esc_attr( $s->field( 'placements', $key, 'mobile' ) ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: placement */ __( '%s phone size', 'ad-network' ), $placement['label'] ) ); ?>">
												<option value=""><?php esc_html_e( 'Hide on phones', 'ad-network' ); ?></option>
												<option value="<?php echo esc_attr( Selector::ANY_SIZE ); ?>" <?php selected( $config['mobile'], Selector::ANY_SIZE ); ?>><?php echo $any; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></option>
												<?php foreach ( $choices as $size_key => $size ) : ?>
													<option value="<?php echo esc_attr( $size_key ); ?>" <?php selected( $config['mobile'], $size_key ); ?>><?php echo esc_html( Sizes::label( $size_key ) ); ?></option>
												<?php endforeach; ?>
											</select>
										</td>
										<td>
											<?php if ( array_key_exists( 'paragraph', $config ) ) : ?>
												<label><?php esc_html_e( 'After paragraph', 'ad-network' ); ?>
													<input type="number" min="1" max="50" class="small-text" name="<?php echo esc_attr( $s->field( 'placements', $key, 'paragraph' ) ); ?>" value="<?php echo esc_attr( (string) $config['paragraph'] ); ?>">
												</label>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</td>
				</tr>
				<?php
			}
		);

		$f->html(
			__( 'In-content ads on', 'ad-network' ),
			static function (): void {
				$on = (array) Settings::get( 'content_types' );
				echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'In-content ads on', 'ad-network' ) . '</legend>';
				foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
					if ( 'attachment' === $type->name ) {
						continue;
					}
					printf(
						'<label><input type="checkbox" name="%1$s[]" value="%2$s" %3$s> %4$s</label><br>',
						esc_attr( Settings::store()->field( 'content_types' ) ),
						esc_attr( $type->name ),
						checked( in_array( $type->name, $on, true ), true, false ),
						esc_html( $type->labels->name )
					);
				}
				echo '</fieldset>';
			}
		);
	}

	public static function sizesTab( Fields $f ): void {
		$f->heading( __( 'Ad sizes', 'ad-network' ), __( 'Choose the sizes this site uses. Ads, placements and ad spots can only use sizes that are on.', 'ad-network' ) );
		$enabled = array_flip( (array) Settings::get( 'sizes' ) );
		foreach ( Sizes::formats() as $format => $format_label ) {
			$f->html(
				$format_label,
				static function () use ( $format, $format_label, $enabled ): void {
					echo '<fieldset><legend class="screen-reader-text">' . esc_html( $format_label ) . '</legend>';
					foreach ( Sizes::all() as $key => $size ) {
						if ( $size['format'] !== $format ) {
							continue;
						}
						printf(
							'<label><input type="checkbox" name="%1$s[]" value="%2$s" %3$s> %4$s</label><br>',
							esc_attr( Settings::store()->field( 'sizes' ) ),
							esc_attr( $key ),
							checked( isset( $enabled[ $key ] ), true, false ),
							esc_html( Sizes::label( $key ) )
						);
					}
					echo '</fieldset>';
					if ( Sizes::FORMAT_POPUP === $format ) {
						echo '<p class="description">' . esc_html__( 'Popup ads are coming in a later version. You can create them now; they aren\'t shown yet.', 'ad-network' ) . '</p>';
					}
				}
			);
		}
	}

	public static function trackingTab( Fields $f ): void {
		$f->checkbox( 'track', __( 'Tracking', 'ad-network' ), __( 'Record ads served, viewed and clicked', 'ad-network' ), __( 'IP addresses are never stored; visitors are told apart by a salted hash that changes every day.', 'ad-network' ) );
		$f->checkbox( 'ignore_bots', __( 'Bots', 'ad-network' ), __( 'Ignore search engines and other bots', 'ad-network' ) );
		$f->checkbox( 'track_admins', __( 'Your team', 'ad-network' ), __( 'Count editors and administrators too', 'ad-network' ) );
		$f->number(
			'retention_days',
			__( 'Keep detailed events for', 'ad-network' ),
			__( 'Daily totals are kept forever. Detailed events (which page, which visitor) are deleted after this, which keeps the database small. Top pages in Stats only cover this period.', 'ad-network' ),
			min: Settings::MIN_RETENTION_DAYS,
			max: 3650,
			after: __( 'days', 'ad-network' )
		);
	}

	public static function todoTab( Fields $f ): void {
		$f->checkbox(
			'todo_tasks',
			__( 'To-do list', 'ad-network' ),
			__( 'Add tasks to To-do Hub when ads need attention', 'ad-network' ),
			__( 'A task for each published ad that won’t show or whose offer no longer pays, and one for placements with no ad to fill them. They’re marked done when fixed. Checked when ads or settings are saved and once a day.', 'ad-network' )
		);
	}

	public static function helpTab( Fields $f ): void {
		$f->html(
			__( 'Block editor', 'ad-network' ),
			static function (): void {
				echo '<p>' . esc_html__( 'Add the Ad Spot block (in Widgets) and choose a category, a size and the phone size in the block settings.', 'ad-network' ) . '</p>';
			}
		);
		$f->html(
			__( 'Shortcodes', 'ad-network' ),
			static function (): void {
				$rows = array(
					'[adn_slot category="hero"]'                         => __( 'a random ad from the category, any size (the page shifts when it loads)', 'ad-network' ),
					'[adn_slot category="hero" size="leaderboard"]'      => __( 'only ads of that size from the category, with the space reserved', 'ad-network' ),
					'[adn_slot placement="sidebar"]'                     => __( 'a placement, with its settings from the Placements tab', 'ad-network' ),
					'[adn_slot size="medium_rectangle"]'                 => __( 'any ad of a size that is on', 'ad-network' ),
					'[adn_slot size="leaderboard" mobile="mobile_banner"]' => __( 'a different size on phones ("none" hides it)', 'ad-network' ),
				);
				echo '<p>' . esc_html__( 'In posts, Etch, widgets or any builder that renders shortcodes:', 'ad-network' ) . '</p><ul class="adn-help">';
				foreach ( $rows as $code => $text ) {
					printf( '<li><code>%1$s</code> — %2$s</li>', esc_html( $code ), esc_html( $text ) );
				}
				echo '</ul>';
			}
		);
		$f->html(
			__( 'Theme templates', 'ad-network' ),
			static function (): void {
				echo '<ul class="adn-help">';
				printf( '<li><code>%s</code></li>', esc_html( "<?php adn_slot( array( 'category' => 'hero' ) ); ?>" ) );
				printf( '<li><code>%s</code></li>', esc_html( "<?php adn_slot( 'sidebar' ); ?>" ) );
				echo '</ul>';
			}
		);
	}
}
