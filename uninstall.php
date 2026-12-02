<?php
/**
 * Uninstall: revoke the site token (best-effort) and remove every option and
 * transient the plugin created, on every blog of a multisite network.
 *
 * @package AntiAdBlockCore
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! defined( 'AABC_API_BASE' ) ) {
	define( 'AABC_API_BASE', 'https://antiadblockcore.com' );
}

function aabc_uninstall_blog() {
	$token = get_option( 'antiadblock_core_token', '' );
	if ( is_string( $token ) && '' !== $token ) {
		wp_remote_post(
			untrailingslashit( AABC_API_BASE ) . '/api/plugin/v1/disconnect',
			array(
				'timeout'     => 8,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'X-Aabc-Plugin' => 'uninstall',
				),
				'body'        => '{}',
			)
		);
	}
	foreach ( array( 'token', 'site', 'pending', 'settings', 'state', 'activated_at', 'notice_dismissed', 'max', 'tag_version' ) as $key ) {
		delete_option( 'antiadblock_core_' . $key );
	}
	delete_transient( 'antiadblock_core_site_view' );
	delete_transient( 'antiadblock_core_verify_wait' );
	delete_transient( 'antiadblock_core_max_down' );
	delete_transient( 'antiadblock_core_max_down2' );
	wp_clear_scheduled_hook( 'antiadblock_core_refresh' );
}

if ( is_multisite() ) {
	$aabc_site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
	foreach ( $aabc_site_ids as $aabc_site_id ) {
		switch_to_blog( $aabc_site_id );
		aabc_uninstall_blog();
		restore_current_blog();
	}
} else {
	aabc_uninstall_blog();
}

// Users live outside the blogs: the notification notice each one already opened.
delete_metadata( 'user', 0, 'antiadblock_core_notice_seen', '', true );
