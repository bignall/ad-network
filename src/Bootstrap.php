<?php
/**
 * Plugin definition: lifecycle handled by WP Foundation.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

use AdNetwork\Tracking\DailyTable;
use AdNetwork\Tracking\EventsTable;
use AdNetwork\Tracking\Rollup;
use AdNetwork\Vendor\Bignall\WPFoundation\Plugin;
use AdNetwork\Vendor\Bignall\WPFoundation\Support\Handlers\RemoteRegistrationHandler;
use AdNetwork\Vendor\Bignall\WPFoundation\Support\Support;

final class Bootstrap {

	public const PREFIX = 'adn';

	public const SUPPORT_URL = 'https://rbcreativesolutions.net/support/';

	public const PRIVACY_URL = 'https://rbcreativesolutions.net/privacy-policy/';

	public const REGISTER_URL = 'https://rbcreativesolutions.net/wp-json/rb-registrations/v1/register';

	/**
	 * The support box on the settings screen, with optional free registration. Shared with the
	 * other RB Creative Solutions plugins, so registering once covers them all.
	 */
	public static function support(): Support {
		return Support::make( self::SUPPORT_URL )
			->author( 'RB Creative Solutions' )
			->group( 'rb-creative-solutions' )
			->registration(
				new RemoteRegistrationHandler( self::REGISTER_URL ),
				perks: array(
					__( 'Priority email support', 'ad-network' ),
					__( 'Early access to new versions', 'ad-network' ),
					__( 'Tips for getting more from your ad spots', 'ad-network' ),
				),
				privacyUrl: self::PRIVACY_URL,
				confirmByEmail: true
			)
			->screens( Ads::POST_TYPE . '_page_' . Admin\SettingsPage::SLUG )
			// Not on WordPress.org yet, so no review link in the footer.
			->reviewUrl( '' );
	}

	public static function plugin( string $file ): Plugin {
		$plugin = Plugin::create( $file, self::PREFIX )
			->requires( php: '8.1', wp: '6.4', extensions: array( 'json' ) )
			->settings( Settings::store() )
			->postTypes( Ads::POST_TYPE )
			->taxonomies( Ads::TAXONOMY )
			->task( new Tasks\CleanupTask() )
			// 0.20.0: members who run their own ads (see Members).
			->role(
				Members::ROLE,
				'Advertiser', // Role names are translated where they're shown (translate_user_role()).
				array(
					'read'         => true,
					'upload_files' => true,
				)
			)
			// 0.13.0: ads can have several sizes; existing ads become one-size ads.
			->migration( '0.13.0', static fn () => Ads::convertSingleSize() )
			// 0.25.0: credits and the exchange moved to the Ad Network Credits add-on. Their tables,
			// options and meta stay for it; their settings are put aside for it to take.
			->migration( '0.25.0', static fn () => CreditsMoved::carryOver() )
			// 0.26.0: showing another site's exchange ads is Ad Network's again (the add-on runs exchanges).
			->migration( '0.26.0', static fn () => Exchange\Partner::takeBack() )
			// Connected sites' ads are synced every 15 minutes (nothing to do without connections).
			->cronSchedule( Sharing\Connections::SCHEDULE, Sharing\Connections::INTERVAL, 'Every 15 minutes (Ad Network)' )
			->cron( Sharing\Connections::HOOK, Sharing\Connections::SCHEDULE );

		// Optional features (see Features) only create tables and cron jobs when they're on.
		if ( Features::on( Features::TRACKING ) ) {
			$plugin->tables( new EventsTable(), new DailyTable() )->cron( Rollup::HOOK, 'hourly' );
		}
		if ( Features::on( Features::TODO ) ) {
			$plugin->cron( Integrations\TodoHub::CRON_HOOK, 'daily' );
		}

		return $plugin
			->deactivationSurvey()
			->deleteDataOnUninstall( static fn (): bool => (bool) Settings::get( 'remove_data' ) )
			->onReady( static fn ( Plugin $plugin ) => App::boot( $plugin ) )
			// On init, so its translated text isn't loaded too early.
			->onReady(
				static function ( Plugin $plugin ): void {
					add_action( 'init', static fn () => $plugin->support( self::support() ) );
				}
			);
	}
}
