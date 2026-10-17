<?php
/**
 * Suggested privacy policy text (Settings > Privacy > Policy guide).
 *
 * @package AntiAdBlockCore
 */

defined( 'ABSPATH' ) || exit;

class AABC_Privacy {

	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'add_policy_content' ) );
	}

	public static function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p>' . esc_html__( 'This site uses AntiAdBlock Core to detect ad blockers and show a notice asking visitors to allow ads. The detection script loads from antiadblockcore.com or, with first-party delivery, from a subdomain of this site that points to the same service, and reports, for each page view, whether an ad blocker was detected and which kind, together with the page path, the browser type and the country derived from the IP address. It does not read personal data from the page and does not track visitors across sites.', 'antiadblockcore' ) . '</p>' .
			'<p>' . esc_html__( 'To count recoveries correctly, the script keeps a few small entries on this site\'s domain: in the browser\'s local or session storage and, when the site spans several subdomains, in a first-party cookie on this domain. They hold when an ad blocker was last seen and which kind, a few flags for the current visit (such as the page and whether the message was closed) and, for up to 24 hours, reports that could not be sent yet. They contain no identifier of the visitor, are not used for advertising or profiling and are ignored after 30 days; the cookie expires then. The IP address is used in transit to derive the country and to protect the service; it is recorded in the service\'s server access logs, which are deleted automatically after 14 days.', 'antiadblockcore' ) . '</p>' .
			'<p>' . esc_html__( 'The plugin itself sends this site\'s address and name, the WordPress, PHP and plugin versions, the administrator\'s language and whether it is a multisite, a subfolder install or a non-production environment to antiadblockcore.com when the administrator connects it, and afterwards reads the site status from the service (when an administrator opens its settings page and once an hour in the background). No user accounts, emails or content of this site are sent.', 'antiadblockcore' ) . '</p>' .
			'<p><a href="https://antiadblockcore.com/privacy">' . esc_html__( 'AntiAdBlock Core privacy policy', 'antiadblockcore' ) . '</a></p>';
		wp_add_privacy_policy_content( 'AntiAdBlock Core', wp_kses_post( $content ) );
	}
}
