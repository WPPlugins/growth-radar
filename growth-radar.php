<?php
/**
 * Plugin Name:       Growth Radar
 * Plugin URI:        https://growthradar.app/wordpress
 * Description:       Connects this site to Growth Radar: search and AI visibility fixes you approve from wp-admin, written into Yoast SEO or Rank Math when you use them.
 * Version:           1.0.3
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Growth Radar
 * Author URI:        https://growthradar.app
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       growth-radar
 */

defined( 'ABSPATH' ) || exit;

define( 'GRWP_VERSION', '1.0.3' );
define( 'GRWP_FILE', __FILE__ );
if ( ! defined( 'GRWP_API_BASE' ) ) {
	define( 'GRWP_API_BASE', 'https://growthradar.app' );
}

require_once __DIR__ . '/includes/class-grwp-client.php';
require_once __DIR__ . '/includes/class-grwp-seo.php';
require_once __DIR__ . '/includes/class-grwp-sync.php';
require_once __DIR__ . '/includes/class-grwp-frontend.php';
require_once __DIR__ . '/includes/class-grwp-rest.php';
if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-grwp-admin.php';
}
if ( file_exists( __DIR__ . '/includes/class-grwp-updater.php' ) ) {
	require_once __DIR__ . '/includes/class-grwp-updater.php';
}
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-grwp-cli.php';
}

add_action( 'plugins_loaded', array( 'GRWP_Sync', 'init' ) );
// After Rank Math decides at priority 15 whether it will print anything.
add_action( 'plugins_loaded', array( 'GRWP_Frontend', 'init' ), 20 );
add_action( 'rest_api_init', array( 'GRWP_Rest', 'routes' ) );

register_activation_hook( __FILE__, array( 'GRWP_Sync', 'schedule' ) );
register_deactivation_hook( __FILE__, array( 'GRWP_Sync', 'unschedule' ) );
