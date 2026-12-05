<?php
/**
 * Unit test bootstrap: Composer autoloader plus Brain Monkey for WordPress functions.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

if ( file_exists( dirname( __DIR__, 2 ) . '/vendor-prefixed/autoload.php' ) ) {
	require_once dirname( __DIR__, 2 ) . '/vendor-prefixed/autoload.php';
}
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/wordpress/' );
}
foreach ( array( 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'WEEK_IN_SECONDS' => 604800 ) as $name => $value ) {
	if ( ! defined( $name ) ) {
		define( $name, $value );
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	class WP_Error {
		public function __construct( public string $code = '', public string $message = '' ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
	}
}
