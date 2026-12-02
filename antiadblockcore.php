<?php
/**
 * Plugin Name:       AntiAdBlockCore – AdBlock Recovery
 * Plugin URI:        https://antiadblockcore.com/wordpress-plugin
 * Description:       Recover lost ad revenue by detecting ad blockers and showing customizable anti-adblock messages on your WordPress site.
 * Version:           1.2.15
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            AntiAdBlock Core
 * Author URI:        https://antiadblockcore.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       antiadblockcore
 *
 * @package AntiAdBlockCore
 */

defined( 'ABSPATH' ) || exit;

define( 'AABC_VERSION', '1.2.15' );
define( 'AABC_PLUGIN_FILE', __FILE__ );
define( 'AABC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AABC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'AABC_SLUG', 'antiadblockcore' );

if ( ! defined( 'AABC_API_BASE' ) ) {
	/**
	 * Base URL of the AntiAdBlock Core service. Fixed to the production host;
	 * only a development build may override it from wp-config.php.
	 */
	define( 'AABC_API_BASE', 'https://antiadblockcore.com' );
}

require_once AABC_PLUGIN_DIR . 'includes/class-aabc-api-client.php';
require_once AABC_PLUGIN_DIR . 'includes/class-aabc-connector.php';
require_once AABC_PLUGIN_DIR . 'includes/class-aabc-frontend.php';
require_once AABC_PLUGIN_DIR . 'includes/class-aabc-admin-page.php';
require_once AABC_PLUGIN_DIR . 'includes/class-aabc-privacy.php';
require_once AABC_PLUGIN_DIR . 'includes/class-aabc-max.php';

/*
 * Maximum detection (only when the administrator turned it on): today's addresses of the detection script under this
 * domain, and the service's signed orders, are answered here, before the theme loads. Every other request goes on as
 * usual after one regular expression.
 */
add_action( 'plugins_loaded', array( 'AABC_Max', 'maybe_handle' ), -10000 );

/**
 * Bootstrap.
 */
function aabc_init() {
	// Translations come from translate.wordpress.org: WordPress loads them for the "antiadblockcore" text domain.
	AABC_Frontend::instance()->register();
	if ( is_admin() ) {
		AABC_Admin_Page::instance()->register();
		AABC_Privacy::register();
		// Safety net for installs updated from a build without the background
		// refresh. Kept out of the front end: it would cost a query per view.
		if ( AABC_Connector::instance()->is_connected() ) {
			AABC_Connector::schedule_refresh();
		}
	}
}
add_action( 'init', 'aabc_init' );

/** REST routes of the plugin's own admin UI (nonce-protected). */
add_action( 'rest_api_init', array( 'AABC_Admin_Page', 'register_rest_routes' ) );

/**
 * Hourly status read while the site is connected. It keeps the tag current
 * (first-party delivery becoming active, a domain verified through DNS, plan
 * or quota changes) without anybody opening the settings page.
 */
add_action( 'antiadblock_core_refresh', array( 'AABC_Connector', 'cron_refresh' ) );

/**
 * Activation. Nothing is sent anywhere until the administrator clicks Connect;
 * the only thing to do here is bring back the background refresh of a site that
 * was already connected before being deactivated.
 */
function aabc_activate() {
	AABC_Connector::ensure_autoload();
	if ( AABC_Connector::instance()->is_connected() ) {
		AABC_Connector::schedule_refresh();
	}
}
register_activation_hook( __FILE__, 'aabc_activate' );

/**
 * Deactivation keeps the connection (the site stays in the account and the
 * token remains valid) so a re-activation resumes without a new approval.
 * Only uninstall.php removes everything.
 */
function aabc_deactivate() {
	AABC_Connector::unschedule_refresh();
	AABC_Frontend::purge_caches();
}
register_deactivation_hook( __FILE__, 'aabc_deactivate' );
