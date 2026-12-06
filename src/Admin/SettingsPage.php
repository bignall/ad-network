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
use AdNetwork\Credits;
use AdNetwork\Features;
use AdNetwork\Members;
use AdNetwork\Placements;
use AdNetwork\Settings;
use AdNetwork\Serving\Selector;
use AdNetwork\Sizes;
use AdNetwork\Sources\CustomSources;
use AdNetwork\Sources\ListAds;
use AdNetwork\Sources\RandomPosts;
use AdNetwork\Sources\Sources;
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
			->tab( 'adn-sizes', __( 'Sizes', 'ad-network' ), array( self::class, 'sizesTab' ) )
			->tab( 'adn-members', __( 'Members', 'ad-network' ), array( self::class, 'membersTab' ) )
			->tab( 'adn-credits', Credits\Credits::title(), array( self::class, 'creditsTab' ) )
			->tab( 'adn-exchange', __( 'Exchange', 'ad-network' ), array( self::class, 'exchangeTab' ) );

		if ( Features::on( Features::TRACKING ) ) {
			$page->tab( 'adn-tracking', __( 'Tracking', 'ad-network' ), array( self::class, 'trackingTab' ) );
		}
		if ( Features::on( Features::TODO ) && function_exists( 'todo_hub_add' ) ) {
			$page->tab( 'adn-todo', __( 'To-do list', 'ad-network' ), array( self::class, 'todoTab' ) );
		}

		$page->tab( 'adn-sources', __( 'Content sources', 'ad-network' ), array( self::class, 'sourcesTab' ) );

		return $page->tab( 'adn-help', __( 'Placing ads', 'ad-network' ), array( self::class, 'helpTab' ) );
	}

	public static function assets( string $hook ): void {
		if ( str_ends_with( $hook, '_page_' . self::SLUG ) ) {
			wp_enqueue_style( 'adn-admin', App::url( 'assets/admin.css' ), array(), App::version() );
			wp_enqueue_script( 'adn-settings', App::url( 'assets/settings.js' ), array(), App::version(), true );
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

	/** Members: who can run their own ads, and where review emails go. */
	public static function membersTab( Fields $f ): void {
		$f->html(
			__( 'Who can advertise', 'ad-network' ),
			static function () use ( $f ): void {
				$s      = $f->settings();
				$chosen = Members::extraRoles();
				$users  = admin_url( 'users.php?role=' . Members::ROLE );
				echo '<p>' . wp_kses(
					sprintf(
						/* translators: %s: link to the users with the Advertiser role */
						__( 'Members are people with an account here who run their own ads. Give someone the <strong>Advertiser</strong> role under Users (<a href="%s">see who has it</a>), or let a whole role advertise:', 'ad-network' ),
						esc_url( $users )
					),
					array(
						'a'      => array( 'href' => true ),
						'strong' => array(),
					)
				) . '</p>';
				echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Roles that can advertise', 'ad-network' ) . '</legend>';
				foreach ( Members::roleChoices() as $role => $name ) {
					printf(
						'<label class="adn-block-label"><input type="checkbox" name="%1$s[]" value="%2$s" %3$s> %4$s</label>',
						esc_attr( $s->field( 'advertiser_roles' ) ),
						esc_attr( $role ),
						checked( in_array( $role, $chosen, true ), true, false ),
						esc_html( $name )
					);
				}
				echo '</fieldset>';
				echo '<p class="description">' . esc_html__( 'Members see a simplified Ads menu with only their own ads and images. They can\'t publish: they submit ads for review, and an ad runs once an editor or administrator approves it. Changes to a running ad are reviewed too, and the ad keeps running as it was meanwhile.', 'ad-network' ) . '</p>';
			}
		);
		$f->text(
			'review_email',
			__( 'Review emails', 'ad-network' ),
			sprintf(
				/* translators: %s: the site's admin email address */
				__( 'Where to send an email when a member submits an ad or changes. Leave empty for the site\'s address (%s).', 'ad-network' ),
				(string) get_option( 'admin_email' )
			),
			placeholder: (string) get_option( 'admin_email' ),
			type: 'email'
		);
	}

	/** Credits: what they're called, how members earn them, and the allowance. */
	public static function creditsTab( Fields $f ): void {
		$name = Credits\Credits::name();
		$f->heading( __( 'Name', 'ad-network' ) );
		$f->text(
			'credit_name',
			__( 'Credits are called', 'ad-network' ),
			__( 'What members collect and spend, e.g. "points" or "coins". Leave empty for "credits".', 'ad-network' ),
			placeholder: __( 'credits', 'ad-network' )
		);
		$f->text(
			'credit_name_one',
			__( 'One of them is a', 'ad-network' ),
			__( 'The same word for just one, e.g. "point". Leave empty for "credit".', 'ad-network' ),
			placeholder: __( 'credit', 'ad-network' )
		);

		$f->heading(
			__( 'Earning from activity', 'ad-network' ),
			/* translators: %s: what credits are called, e.g. "credits" */
			sprintf( __( 'Members earn %s for these. 0 turns one off. Editors and administrators don\'t earn.', 'ad-network' ), $name )
		);
		$f->number( 'earn_signup', __( 'Becoming a member', 'ad-network' ), __( 'Once, when someone gets the Advertiser role or a role ticked under Members.', 'ad-network' ), 0, 1000000, 1, '', $name );
		$f->number( 'earn_visit', __( 'Daily visit', 'ad-network' ), __( 'The first time a member is on the site (or in wp-admin) each day.', 'ad-network' ), 0, 1000000, 1, '', $name );
		$f->number( 'earn_comment', __( 'Approved comment', 'ad-network' ), __( 'Includes Pulse Question answers. Taken back if the comment is unapproved, marked spam or trashed.', 'ad-network' ), 0, 1000000, 1, '', $name );
		$f->number( 'earn_post', __( 'Published post', 'ad-network' ), __( 'The first time a member\'s post is published. Taken back if it\'s trashed.', 'ad-network' ), 0, 1000000, 1, '', $name );
		$f->number(
			'earn_daily_limit',
			__( 'Daily limit', 'ad-network' ),
			/* translators: %s: what credits are called */
			sprintf( __( 'The most %s one member can earn from visits, comments and posts in a day. 0 for no limit.', 'ad-network' ), $name ),
			0,
			1000000,
			1,
			'',
			$name
		);

		$tracking = Features::on( Features::TRACKING );
		$f->heading(
			__( 'Earning from ads on their posts', 'ad-network' ),
			$tracking
				? __( 'When ads are seen or clicked on a post a member wrote. Counted every hour. Views by the post\'s author, and of their own ads, don\'t count.', 'ad-network' )
				: __( 'Needs tracking, which is off on this site: views and clicks aren\'t counted, so nothing is earned from these until tracking is turned on.', 'ad-network' )
		);
		$f->number( 'earn_views', __( 'Per 1,000 views', 'ad-network' ), '', 0, 1000000, 1, '', $name );
		$f->number( 'earn_click', __( 'Per click', 'ad-network' ), '', 0, 1000000, 1, '', $name );

		$f->heading(
			__( 'Spending', 'ad-network' ),
			$tracking
				/* translators: %s: what credits are called */
				? sprintf( __( 'What members pay in %s for views and clicks of their ads. Ads by editors and administrators are free. With both at 0, members\' ads are free too.', 'ad-network' ), $name )
				: __( 'Needs tracking, which is off on this site. While it\'s off and a price is set, members\' ads wait ("Waiting for tracking"), so nothing is shown unpaid.', 'ad-network' )
		);
		$f->number( 'price_views', __( 'Per 1,000 views', 'ad-network' ), '', 0, 1000000, 1, '', $name );
		$f->number( 'price_click', __( 'Per click', 'ad-network' ), '', 0, 1000000, 1, '', $name );
		$f->number(
			'low_balance',
			__( 'Warn when below', 'ad-network' ),
			/* translators: %s: what credits are called */
			sprintf( __( 'Email a member once when their balance falls below this, and again when their ads pause because they\'re out of %s. 0 for only the second email.', 'ad-network' ), $name ),
			0,
			1000000,
			1,
			'',
			$name
		);

		$f->heading(
			__( 'Allowance', 'ad-network' ),
			/* translators: %s: what credits are called */
			sprintf( __( 'Every member gets %s regularly. 0 for no allowance.', 'ad-network' ), $name )
		);
		$f->number( 'allowance_amount', __( 'Amount', 'ad-network' ), '', 0, 1000000, 1, '', $name );
		$f->select(
			'allowance_every',
			__( 'Every', 'ad-network' ),
			array(
				'day'   => __( 'Day (at midnight)', 'ad-network' ),
				'week'  => __( 'Week (on the first day of the week)', 'ad-network' ),
				'month' => __( 'Month (on the 1st)', 'ad-network' ),
				'year'  => __( 'Year (on 1 January)', 'ad-network' ),
				'days'  => __( 'Number of days…', 'ad-network' ),
			)
		);
		$f->number( 'allowance_days', __( 'Number of days', 'ad-network' ), __( 'Used when Every is "Number of days".', 'ad-network' ), 1, 3650, 1, '', __( 'days', 'ad-network' ) );
		$next = Credits\Allowance::nextAt();
		if ( null !== $next ) {
			$f->html(
				__( 'Next payment', 'ad-network' ),
				static function () use ( $next ): void {
					echo '<p>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) ) . '</p>';
					echo '<p class="description">' . esc_html__( 'Changing the amount or how often starts again from the next period.', 'ad-network' ) . '</p>';
				}
			);
		}
	}

	/** Exchange: run one on this site, or show ads from another site's. */
	public static function exchangeTab( Fields $f ): void {
		$name = Credits\Credits::name();

		$f->heading(
			__( 'Run an exchange on this site', 'ad-network' ),
			__( 'Members add their own websites under Ads → Credits. Those sites show members\' ads that are marked "Also show on partner sites", and earn a share of what the advertisers pay.', 'ad-network' )
		);
		$f->checkbox( 'exchange_on', __( 'Exchange', 'ad-network' ), __( 'Run an exchange on this site', 'ad-network' ) );
		if ( ! Features::on( Features::TRACKING ) ) {
			$f->html(
				'',
				static function (): void {
					echo '<p class="description adn-warning">' . esc_html__( 'Needs tracking, which is off on this site: this site counts every view and click on partner sites, so no exchange ads are served until tracking is on.', 'ad-network' ) . '</p>';
				}
			);
		}
		$f->number(
			'exchange_share',
			__( 'Partners earn', 'ad-network' ),
			/* translators: %s: what credits are called */
			sprintf( __( 'The share of what an advertiser pays that goes to the site that showed the ad, in %s. The rest isn\'t paid to anyone.', 'ad-network' ), $name ),
			0,
			100,
			1,
			'',
			'%'
		);
		$sites = \AdNetwork\Exchange\Sites::of();
		if ( $sites ) {
			$f->html(
				__( 'Partner sites', 'ad-network' ),
				static function () use ( $sites ): void {
					echo '<ul class="adn-exchange-sites">';
					foreach ( $sites as $site ) {
						$owner = get_userdata( (int) $site->user_id );
						printf(
							'<li><strong>%1$s</strong> (%2$s), %3$s: %4$s</li>',
							esc_html( (string) $site->name ),
							esc_html( (string) $site->host ),
							esc_html( $owner ? $owner->display_name : '#' . (int) $site->user_id ),
							esc_html( $site->joined_at ? __( 'joined', 'ad-network' ) : __( 'not joined yet', 'ad-network' ) )
						);
					}
					echo '</ul>';
				}
			);
		}

		$f->heading(
			__( 'Show ads from another site\'s exchange', 'ad-network' ),
			__( 'If you\'re a member of a site that runs an exchange, add this site under Ads → Credits there to get a key, then enter it here. What this site earns goes to your balance on that site.', 'ad-network' )
		);
		$joined = \AdNetwork\Exchange\Partner::joined();
		if ( $joined ) {
			$f->html(
				__( 'Joined', 'ad-network' ),
				static function () use ( $joined ): void {
					echo '<p>' . wp_kses(
						sprintf(
							/* translators: 1: link to the exchange site, 2: this site's name there */
							__( 'This site is in the exchange on %1$s as <strong>%2$s</strong>.', 'ad-network' ),
							'<a href="' . esc_url( (string) $joined['hubUrl'] ) . '">' . esc_html( '' !== (string) $joined['hub'] ? (string) $joined['hub'] : (string) $joined['hubUrl'] ) . '</a>',
							esc_html( (string) $joined['name'] )
						),
						array(
							'a'      => array( 'href' => true ),
							'strong' => array(),
						)
					) . '</p>';
				}
			);
			$f->number(
				'exchange_mix',
				__( 'Exchange ads in', 'ad-network' ),
				__( 'Exchange ads always fill spots this site has no ad for. Set a share to also give them that share of the other spots. 0 for only empty spots.', 'ad-network' ),
				0,
				100,
				1,
				'',
				__( '% of spots', 'ad-network' )
			);
			$f->checkbox( 'exchange_leave', __( 'Leave', 'ad-network' ), __( 'Leave the exchange when I save', 'ad-network' ) );
		} else {
			$f->text( 'exchange_hub', __( 'Exchange site', 'ad-network' ), __( 'The address of the site that runs the exchange.', 'ad-network' ), 'https://', 'regular-text', 'url' );
			$f->text( 'exchange_key', __( 'Key', 'ad-network' ), __( 'From Ads → Credits → Your sites on the exchange site. Saving joins.', 'ad-network' ), 'adnx_…', 'regular-text', 'text', true );
		}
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
											<?php if ( array_key_exists( 'every', $config ) ) : ?>
												<label><?php esc_html_e( 'After every', 'ad-network' ); ?>
													<input type="number" min="1" max="50" class="small-text" name="<?php echo esc_attr( $s->field( 'placements', $key, 'every' ) ); ?>" value="<?php echo esc_attr( (string) $config['every'] ); ?>">
													<?php esc_html_e( 'posts', 'ad-network' ); ?>
												</label>
											<?php endif; ?>
											<?php self::floatOptions( $s, $key, $config ); ?>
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

		$f->heading(
			__( 'Custom placements', 'ad-network' ),
			__( 'Your own placements. Set one up here, save, and it appears in the table above to choose its category and sizes. Place it with its shortcode, or pick it in the Ad Spot block or the Ad Slot widget; the automatic ones are also added for you. Change it here and every spot that uses it changes too.', 'ad-network' )
		);
		$f->rows( array( self::class, 'customPlacementRows' ) );
	}

	/**
	 * A sticky bar's or popup's own options in the placements table.
	 *
	 * @param array<string, mixed> $config The placement's settings.
	 */
	private static function floatOptions( Store $s, string $key, array $config ): void {
		$select = static function ( string $field, array $choices, string $label ) use ( $s, $key, $config ): void {
			printf( '<label class="adn-float-option">%s <select name="%s">', esc_html( $label ), esc_attr( $s->field( 'placements', $key, $field ) ) );
			foreach ( $choices as $value => $text ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $value ), selected( (string) $config[ $field ], (string) $value, false ), esc_html( $text ) );
			}
			echo '</select></label>';
		};
		if ( array_key_exists( 'position', $config ) ) {
			$select( 'position', array( 'bottom' => __( 'Bottom of the screen', 'ad-network' ), 'top' => __( 'Top of the screen', 'ad-network' ) ), __( 'Where', 'ad-network' ) );
		}
		if ( array_key_exists( 'trigger', $config ) ) {
			$select( 'trigger', array( 'delay' => __( 'after a delay', 'ad-network' ), 'scroll' => __( 'after scrolling', 'ad-network' ) ), __( 'Opens', 'ad-network' ) );
			printf(
				'<label class="adn-float-option"><input type="number" min="0" max="300" class="small-text" name="%s" value="%s"> %s</label>',
				esc_attr( $s->field( 'placements', $key, 'delay' ) ),
				esc_attr( (string) $config['delay'] ),
				esc_html__( 'seconds in (for a delay)', 'ad-network' )
			);
			printf(
				'<label class="adn-float-option"><input type="number" min="1" max="100" class="small-text" name="%s" value="%s"> %s</label>',
				esc_attr( $s->field( 'placements', $key, 'scroll' ) ),
				esc_attr( (string) $config['scroll'] ),
				esc_html__( '% down the page (for scrolling)', 'ad-network' )
			);
		}
		if ( array_key_exists( 'closed_for', $config ) ) {
			$select( 'closed_for', Placements::closedForChoices(), __( 'Once closed, stays closed for', 'ad-network' ) );
		}
	}

	/**
	 * The custom placements editor: one row per placement plus a blank row to add one.
	 */
	public static function customPlacementRows( Store $s ): void {
		$rows   = Placements::custom();
		$rows[] = array(
			'key'      => '',
			'label'    => '',
			'location' => Placements::LOC_MANUAL,
			'hook'     => '',
			'priority' => Placements::DEFAULT_PRIORITY,
		);
		?>
		<tr>
			<td colspan="2" class="adn-placements-cell">
				<table class="widefat adn-repeater" data-adn-repeater>
					<thead>
						<tr>
							<th><?php esc_html_e( 'Name', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Where', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Hook name and priority', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Shortcode', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Remove', 'ad-network' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $i => $row ) : ?>
							<?php
							$new  = '' === $row['key'];
							$name = static fn ( string $field ): string => $s->field( 'custom_placements', (string) $i, $field );
							?>
							<tr<?php echo $new ? ' data-adn-template' : ''; ?>>
								<td>
									<input type="hidden" name="<?php echo esc_attr( $name( 'key' ) ); ?>" value="<?php echo esc_attr( $row['key'] ); ?>">
									<input type="text" class="regular-text" name="<?php echo esc_attr( $name( 'label' ) ); ?>" value="<?php echo esc_attr( $row['label'] ); ?>" placeholder="<?php echo esc_attr( $new ? __( 'e.g. Homepage hero', 'ad-network' ) : '' ); ?>" aria-label="<?php esc_attr_e( 'Name', 'ad-network' ); ?>">
								</td>
								<td>
									<select name="<?php echo esc_attr( $name( 'location' ) ); ?>" aria-label="<?php esc_attr_e( 'Where', 'ad-network' ); ?>" data-adn-location>
										<?php foreach ( Placements::locations() as $value => $text ) : ?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $row['location'], $value ); ?>><?php echo esc_html( $text ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
								<td>
									<span data-adn-hook-fields>
										<input type="text" class="regular-text code" name="<?php echo esc_attr( $name( 'hook' ) ); ?>" value="<?php echo esc_attr( $row['hook'] ); ?>" placeholder="wp_body_open" aria-label="<?php esc_attr_e( 'Hook name', 'ad-network' ); ?>">
										<input type="number" class="small-text" min="-9999" max="9999" name="<?php echo esc_attr( $name( 'priority' ) ); ?>" value="<?php echo esc_attr( (string) $row['priority'] ); ?>" aria-label="<?php esc_attr_e( 'Priority', 'ad-network' ); ?>">
									</span>
								</td>
								<td><?php echo $new ? '<span class="description">' . esc_html__( 'After saving', 'ad-network' ) . '</span>' : '<code>' . esc_html( sprintf( '[adn_slot placement="%s"]', $row['key'] ) ) . '</code>'; ?></td>
								<td>
									<?php if ( ! $new ) : ?>
										<input type="checkbox" name="<?php echo esc_attr( $name( 'remove' ) ); ?>" value="1" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: placement name */ __( 'Remove %s', 'ad-network' ), $row['label'] ) ); ?>">
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p><button type="button" class="button" data-adn-add-row><?php esc_html_e( 'Add another placement', 'ad-network' ); ?></button></p>
				<p class="description"><?php esc_html_e( 'Between posts: on blog, category, tag and search pages, after every N posts (set N in the table above). Theme hook: the ad is printed wherever the theme or a builder runs that action, e.g. wp_body_open; the priority orders it among other things on the same hook. Hooks that run after the page footer has printed its scripts can\'t show ads.', 'ad-network' ); ?></p>
			</td>
		</tr>
		<?php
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

		$f->heading(
			__( 'Custom sizes', 'ad-network' ),
			__( 'Your own sizes, in pixels. A new size is turned on when you save it, and appears in the lists above and everywhere sizes are chosen. Ads using a size you remove stop showing until you give them another size.', 'ad-network' )
		);
		$f->rows( array( self::class, 'customSizeRows' ) );
	}

	/**
	 * The custom sizes editor: one row per size plus a blank row to add one.
	 */
	public static function customSizeRows( Store $s ): void {
		$rows   = Sizes::custom();
		$rows[] = array(
			'key'    => '',
			'label'  => '',
			'width'  => '',
			'height' => '',
			'format' => Sizes::FORMAT_RECTANGLE,
		);
		?>
		<tr>
			<td colspan="2" class="adn-placements-cell">
				<table class="widefat adn-repeater" data-adn-repeater>
					<thead>
						<tr>
							<th><?php esc_html_e( 'Name', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Width × height (px)', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Type', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Shortcode size', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Remove', 'ad-network' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $i => $row ) : ?>
							<?php
							$new  = '' === $row['key'];
							$name = static fn ( string $field ): string => $s->field( 'custom_sizes', (string) $i, $field );
							?>
							<tr<?php echo $new ? ' data-adn-template' : ''; ?>>
								<td>
									<input type="hidden" name="<?php echo esc_attr( $name( 'key' ) ); ?>" value="<?php echo esc_attr( $row['key'] ); ?>">
									<input type="text" class="regular-text" name="<?php echo esc_attr( $name( 'label' ) ); ?>" value="<?php echo esc_attr( $row['label'] ); ?>" placeholder="<?php echo esc_attr( $new ? __( 'e.g. Hero banner', 'ad-network' ) : '' ); ?>" aria-label="<?php esc_attr_e( 'Name', 'ad-network' ); ?>">
								</td>
								<td class="adn-nowrap">
									<input type="number" class="small-text" min="1" max="<?php echo esc_attr( (string) Sizes::MAX_DIMENSION ); ?>" name="<?php echo esc_attr( $name( 'width' ) ); ?>" value="<?php echo esc_attr( (string) $row['width'] ); ?>" aria-label="<?php esc_attr_e( 'Width', 'ad-network' ); ?>">
									×
									<input type="number" class="small-text" min="1" max="<?php echo esc_attr( (string) Sizes::MAX_DIMENSION ); ?>" name="<?php echo esc_attr( $name( 'height' ) ); ?>" value="<?php echo esc_attr( (string) $row['height'] ); ?>" aria-label="<?php esc_attr_e( 'Height', 'ad-network' ); ?>">
								</td>
								<td>
									<select name="<?php echo esc_attr( $name( 'format' ) ); ?>" aria-label="<?php esc_attr_e( 'Type', 'ad-network' ); ?>">
										<?php foreach ( Sizes::customFormats() as $value => $text ) : ?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $row['format'], $value ); ?>><?php echo esc_html( $text ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
								<td><?php echo $new ? '<span class="description">' . esc_html__( 'After saving', 'ad-network' ) . '</span>' : '<code>' . esc_html( $row['key'] ) . '</code>'; ?></td>
								<td>
									<?php if ( ! $new ) : ?>
										<input type="checkbox" name="<?php echo esc_attr( $name( 'remove' ) ); ?>" value="1" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: size name */ __( 'Remove %s', 'ad-network' ), $row['label'] ) ); ?>">
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p><button type="button" class="button" data-adn-add-row><?php esc_html_e( 'Add another size', 'ad-network' ); ?></button></p>
				<p class="description"><?php esc_html_e( 'The type decides which placements offer the size: banners for the header and footer, squares and rectangles or tall units for the sidebar and in-content. Custom placements and ad spots can use any type.', 'ad-network' ); ?></p>
			</td>
		</tr>
		<?php
	}

	public static function sourcesTab( Fields $f ): void {
		$f->heading(
			__( 'Your content sources', 'ad-network' ),
			sprintf(
				/* translators: 1: example loop argument, 2: example shortcode. */
				__( 'A content source shows a random pick of your posts or comments on each page view, with newer ones more likely. Make one here, save, and set how it picks below. Use it in an Etch WP Query loop (or any post query) with the argument %1$s, or as a list with %2$s.', 'ad-network' ),
				'adn_random = name',
				'[adn_slot source="name" count="3"]'
			)
		);
		$f->rows( array( self::class, 'customSourceRows' ) );

		$f->heading(
			__( 'How each source picks', 'ad-network' ),
			__( 'Each time a page is shown, items are picked at random from the most recent ones, with newer items more likely. Sources from other plugins, such as recent answers, are here too. A loop can change these for itself with adn_pool, adn_half_life and adn_order (random or newest).', 'ad-network' )
		);
		foreach ( Sources::all() as $key => $source ) {
			$f->html(
				$source['label'],
				static function () use ( $key, $source ): void {
					$config = Sources::config( $key );
					$store  = Settings::store();
					$id     = 'adn-source-' . sanitize_html_class( str_replace( '/', '-', $key ) );
					if ( '' !== $source['description'] ) {
						echo '<p class="description">' . esc_html( $source['description'] ) . '</p>';
					}
					?>
					<p>
						<label for="<?php echo esc_attr( $id ); ?>-pool"><?php esc_html_e( 'Pick from the newest', 'ad-network' ); ?></label>
						<input type="number" class="small-text" min="1" max="<?php echo esc_attr( (string) Sources::MAX_POOL ); ?>" id="<?php echo esc_attr( $id ); ?>-pool" name="<?php echo esc_attr( $store->field( 'sources', $key, 'pool' ) ); ?>" value="<?php echo esc_attr( (string) ( $config['pool'] > 0 ? $config['pool'] : $source['defaults']['pool'] ) ); ?>">
						<?php esc_html_e( 'items', 'ad-network' ); ?>
						&nbsp;
						<label><input type="checkbox" name="<?php echo esc_attr( $store->field( 'sources', $key, 'all' ) ); ?>" value="1" <?php checked( 0 === $config['pool'] ); ?>> <?php esc_html_e( 'or from all of them', 'ad-network' ); ?></label>
					</p>
					<p>
						<label for="<?php echo esc_attr( $id ); ?>-half"><?php esc_html_e( 'Newer items are more likely: an item', 'ad-network' ); ?></label>
						<input type="number" class="small-text" min="0" max="3650" step="0.5" id="<?php echo esc_attr( $id ); ?>-half" name="<?php echo esc_attr( $store->field( 'sources', $key, 'half_life' ) ); ?>" value="<?php echo esc_attr( (string) $config['half_life'] ); ?>">
						<?php esc_html_e( 'days old is half as likely to be picked as a brand-new one.', 'ad-network' ); ?>
					</p>
					<p class="description"><?php esc_html_e( 'Use 0 to make every item equally likely. Smaller numbers favour the newest items more strongly.', 'ad-network' ); ?></p>
					<p>
						<label for="<?php echo esc_attr( $id ); ?>-order"><?php esc_html_e( 'Show the picked items', 'ad-network' ); ?></label>
						<select id="<?php echo esc_attr( $id ); ?>-order" name="<?php echo esc_attr( $store->field( 'sources', $key, 'order' ) ); ?>">
							<option value="<?php echo esc_attr( Sources::ORDER_RANDOM ); ?>" <?php selected( Sources::ORDER_RANDOM, $config['order'] ); ?>><?php esc_html_e( 'in random order', 'ad-network' ); ?></option>
							<option value="<?php echo esc_attr( Sources::ORDER_NEWEST ); ?>" <?php selected( Sources::ORDER_NEWEST, $config['order'] ); ?>><?php esc_html_e( 'newest first', 'ad-network' ); ?></option>
						</select>
					</p>
					<p>
						<label for="<?php echo esc_attr( $id ); ?>-ads"><?php esc_html_e( 'Mix in ads: one after every', 'ad-network' ); ?></label>
						<input type="number" class="small-text" min="0" max="<?php echo esc_attr( (string) ListAds::MAX_EVERY ); ?>" id="<?php echo esc_attr( $id ); ?>-ads" name="<?php echo esc_attr( $store->field( 'sources', $key, 'ads_every' ) ); ?>" value="<?php echo esc_attr( (string) $config['ads_every'] ); ?>">
						<?php esc_html_e( 'items, from', 'ad-network' ); ?>
						<select name="<?php echo esc_attr( $store->field( 'sources', $key, 'ads_category' ) ); ?>" aria-label="<?php esc_attr_e( 'Ad category', 'ad-network' ); ?>">
							<option value=""><?php esc_html_e( 'all ads', 'ad-network' ); ?></option>
							<?php foreach ( Ads::categoryChoices() as $slug => $name ) : ?>
								<option value="<?php echo esc_attr( (string) $slug ); ?>" <?php selected( $config['ads_category'], (string) $slug ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php esc_html_e( 'in', 'ad-network' ); ?>
						<select name="<?php echo esc_attr( $store->field( 'sources', $key, 'ads_size' ) ); ?>" aria-label="<?php esc_attr_e( 'Ad size', 'ad-network' ); ?>">
							<option value=""><?php esc_html_e( 'any size (needs a category)', 'ad-network' ); ?></option>
							<?php foreach ( array_keys( Sizes::enabled() ) as $size ) : ?>
								<option value="<?php echo esc_attr( (string) $size ); ?>" <?php selected( $config['ads_size'], (string) $size ); ?>><?php echo esc_html( Sizes::label( (string) $size ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<p class="description"><?php esc_html_e( '0 for no ads. The ads go between the items, never after the last one. A shortcode or Ad Spot block can set its own (ads_every, ads_category, ads_size).', 'ad-network' ); ?></p>
					<?php
				}
			);
		}
	}

	/**
	 * The editor for sources made here: one row per source plus a blank row to add one.
	 */
	public static function customSourceRows( Store $s ): void {
		$rows       = CustomSources::all();
		$rows[]     = array(
			'key'       => '',
			'label'     => '',
			'kind'      => CustomSources::KIND_POSTS,
			'post_type' => 'post',
			'taxonomy'  => '',
			'terms'     => array(),
			'date'      => CustomSources::DATE_PUBLISHED,
			'meta_key'  => '', // phpcs:ignore WordPress.DB.SlowDBQuery
		);
		$types      = array_filter( get_post_types( array( 'public' => true ), 'objects' ), static fn ( $t ): bool => 'attachment' !== $t->name );
		$taxonomies = get_taxonomies( array( 'public' => true ), 'objects' );
		?>
		<tr>
			<td colspan="2" class="adn-placements-cell">
				<table class="widefat adn-repeater adn-sources" data-adn-repeater>
					<thead>
						<tr>
							<th><?php esc_html_e( 'Name', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Pick from', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Only in', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Newest by', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Use it', 'ad-network' ); ?></th>
							<th><?php esc_html_e( 'Remove', 'ad-network' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $i => $row ) : ?>
							<?php
							$new  = '' === $row['key'];
							$name = static fn ( string $field ): string => $s->field( 'custom_sources', (string) $i, $field );
							?>
							<tr<?php echo $new ? ' data-adn-template' : ''; ?>>
								<td>
									<input type="hidden" name="<?php echo esc_attr( $name( 'key' ) ); ?>" value="<?php echo esc_attr( $row['key'] ); ?>">
									<input type="text" class="regular-text" name="<?php echo esc_attr( $name( 'label' ) ); ?>" value="<?php echo esc_attr( $row['label'] ); ?>" placeholder="<?php echo esc_attr( $new ? __( 'e.g. Home posts', 'ad-network' ) : '' ); ?>" aria-label="<?php esc_attr_e( 'Name', 'ad-network' ); ?>">
								</td>
								<td>
									<select name="<?php echo esc_attr( $name( 'post_type' ) ); ?>" aria-label="<?php esc_attr_e( 'Post type', 'ad-network' ); ?>">
										<?php foreach ( $types as $type ) : ?>
											<option value="<?php echo esc_attr( $type->name ); ?>" <?php selected( $row['post_type'], $type->name ); ?>><?php echo esc_html( $type->labels->name ); ?></option>
										<?php endforeach; ?>
									</select>
									<select name="<?php echo esc_attr( $name( 'kind' ) ); ?>" data-adn-toggle="kind" aria-label="<?php esc_attr_e( 'The items themselves or their comments', 'ad-network' ); ?>">
										<?php foreach ( CustomSources::kinds() as $value => $text ) : ?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $row['kind'], $value ); ?>><?php echo esc_html( $text ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
								<td>
									<span data-adn-when="kind=posts">
										<select name="<?php echo esc_attr( $name( 'taxonomy' ) ); ?>" aria-label="<?php esc_attr_e( 'Taxonomy', 'ad-network' ); ?>">
											<option value=""><?php esc_html_e( 'Anywhere', 'ad-network' ); ?></option>
											<?php foreach ( $taxonomies as $taxonomy ) : ?>
												<option value="<?php echo esc_attr( $taxonomy->name ); ?>" <?php selected( $row['taxonomy'], $taxonomy->name ); ?>><?php echo esc_html( $taxonomy->labels->name ); ?></option>
											<?php endforeach; ?>
										</select>
										<input type="text" class="regular-text code" name="<?php echo esc_attr( $name( 'terms' ) ); ?>" value="<?php echo esc_attr( implode( ', ', $row['terms'] ) ); ?>" placeholder="<?php esc_attr_e( 'slugs, comma-separated', 'ad-network' ); ?>" aria-label="<?php esc_attr_e( 'Terms (slugs, comma-separated)', 'ad-network' ); ?>">
									</span>
								</td>
								<td>
									<span data-adn-when="kind=posts">
										<select name="<?php echo esc_attr( $name( 'date' ) ); ?>" data-adn-toggle="date" aria-label="<?php esc_attr_e( 'Newest by', 'ad-network' ); ?>">
											<?php foreach ( CustomSources::dates() as $value => $text ) : ?>
												<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $row['date'], $value ); ?>><?php echo esc_html( $text ); ?></option>
											<?php endforeach; ?>
										</select>
										<input type="text" class="code" size="16" name="<?php echo esc_attr( $name( 'meta_key' ) ); ?>" value="<?php echo esc_attr( $row['meta_key'] ); ?>" placeholder="<?php esc_attr_e( 'field name', 'ad-network' ); ?>" aria-label="<?php esc_attr_e( 'Custom field name', 'ad-network' ); ?>" data-adn-when="date=meta">
									</span>
								</td>
								<td>
									<?php if ( $new ) : ?>
										<span class="description"><?php esc_html_e( 'After saving', 'ad-network' ); ?></span>
									<?php else : ?>
										<?php if ( CustomSources::KIND_POSTS === $row['kind'] ) : ?>
											<code><?php echo esc_html( RandomPosts::QUERY_VAR . ' = ' . $row['key'] ); ?></code><br>
										<?php endif; ?>
										<code><?php echo esc_html( sprintf( '[adn_slot source="%s" count="3"]', $row['key'] ) ); ?></code>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( ! $new ) : ?>
										<input type="checkbox" name="<?php echo esc_attr( $name( 'remove' ) ); ?>" value="1" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: source name */ __( 'Remove %s', 'ad-network' ), $row['label'] ) ); ?>">
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p><button type="button" class="button" data-adn-add-row><?php esc_html_e( 'Add another source', 'ad-network' ); ?></button></p>
				<p class="description"><?php esc_html_e( 'Pick from: choose the kind of content (Posts, Pages, or another type such as Questions), then whether to show those items themselves or the comments on them. Only in: leave the terms empty for all of them. Newest by a custom field: the field holds a date (2026-12-04, 20261204 or a Unix time); posts without it count by their published date. In a loop, the loop\'s own filters (category, author...) still apply on top of the source\'s.', 'ad-network' ); ?></p>
			</td>
		</tr>
		<?php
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
					'[adn_slot placement="sidebar"]'                     => __( 'a placement (built-in or custom), with its settings from the Placements tab', 'ad-network' ),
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
