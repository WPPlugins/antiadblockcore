<?php
/**
 * Settings > AntiAdBlock Core: the single settings page, its REST endpoints
 * (nonce-protected, manage_options only) and the one-time activation notice.
 *
 * Connected layout: header, navbar of tabs (Home: overview and cycle usage;
 * Configuration: first-party steps or domain check while pending, protection,
 * delivery mode, settings with the code to paste, installation check, "not
 * seeing the script?"; Account and usage; Statistics: cards and chart), and the
 * notification notice under the navbar.
 *
 * @package AntiAdBlockCore
 */

defined( 'ABSPATH' ) || exit;

class AABC_Admin_Page {

	const PAGE = 'antiadblock-core';
	const REST_NS = 'antiadblock-core/v1';
	/** User meta: what the notification notice showed when this user opened it (see rest_notice_seen()). */
	const NOTICE_SEEN_META = 'antiadblock_core_notice_seen';

	/** @var AABC_Admin_Page|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_notices', array( $this, 'activation_notice' ) );
		add_action( 'admin_init', array( $this, 'handle_dismiss' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AABC_PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	public function menu() {
		add_options_page(
			__( 'AntiAdBlock Core', 'antiadblockcore' ),
			__( 'AntiAdBlock Core', 'antiadblockcore' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	public function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'antiadblockcore' ) . '</a>' );
		return $links;
	}

	public static function page_url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	public function assets( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		// The file time joins the version: a rebuilt build never serves stale CSS or JS from the browser cache.
		$ver = static function ( $file ) {
			$mtime = @filemtime( AABC_PLUGIN_DIR . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return AABC_VERSION . ( $mtime ? '.' . $mtime : '' );
		};
		wp_enqueue_style( 'antiadblock-core-admin', AABC_PLUGIN_URL . 'admin/admin.css', array(), $ver( 'admin/admin.css' ) );
		wp_enqueue_script( 'antiadblock-core-admin', AABC_PLUGIN_URL . 'admin/admin.js', array(), $ver( 'admin/admin.js' ), true );
		$c = AABC_Connector::instance();
		wp_localize_script(
			'antiadblock-core-admin',
			'AABC',
			array(
				'restUrl' => esc_url_raw( rest_url( self::REST_NS . '/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'pending' => $c->public_pending(),
				'i18n'    => array(
					'confirmDisconnect' => __( 'Disconnect this site from AntiAdBlock Core? The script stops loading here. The site and its data stay in your account.', 'antiadblockcore' ),
					'confirmOff'        => __( 'Turn protection off? The script stops loading on this WordPress and visitors with an ad blocker see no notice.', 'antiadblockcore' ),
					'working'           => __( 'Working…', 'antiadblockcore' ),
					'checking'          => __( 'Checking…', 'antiadblockcore' ),
					'saved'             => __( 'Settings saved.', 'antiadblockcore' ),
					'networkError'      => __( 'Could not reach WordPress. Reload the page and try again.', 'antiadblockcore' ),
					'copied'            => __( 'Copied', 'antiadblockcore' ),
					'openingTab'        => __( 'Opening AntiAdBlock Core…', 'antiadblockcore' ),
					'slowAnswer'        => self::message_for( 'slow_service' ),
				),
			)
		);
	}

	// ── Activation notice ───────────────────────────────────────────────────

	public function activation_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'settings_page_' . self::PAGE === $screen->id ) {
			return;
		}
		if ( get_option( 'antiadblock_core_notice_dismissed' ) ) {
			return;
		}
		if ( AABC_Connector::instance()->is_connected() ) {
			return;
		}
		$dismiss = wp_nonce_url( add_query_arg( 'aabc-dismiss', '1', self::page_url() ), 'aabc_dismiss' );
		echo '<div class="notice notice-info"><p><strong>AntiAdBlock Core</strong>: ' .
			esc_html__( 'Connect your site to AntiAdBlock Core to start detecting ad blockers.', 'antiadblockcore' ) .
			' <a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Connect now', 'antiadblockcore' ) . '</a>' .
			' <span class="aabc-sep">·</span> <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'antiadblockcore' ) . '</a></p></div>';
	}

	public function handle_dismiss() {
		if ( ! isset( $_GET['aabc-dismiss'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'aabc_dismiss' ) ) {
			return;
		}
		update_option( 'antiadblock_core_notice_dismissed', 1, false );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	// ── REST (admin UI only) ────────────────────────────────────────────────

	public static function can() {
		return current_user_can( 'manage_options' );
	}

	public static function register_rest_routes() {
		$routes = array( 'start', 'connect/poll', 'cancel', 'verify', 'refresh', 'check', 'disconnect', 'settings', 'pagecheck', 'pause', 'resume', 'protection', 'delivery', 'max', 'notice-seen' );
		foreach ( $routes as $route ) {
			register_rest_route(
				self::REST_NS,
				'/' . $route,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'rest_' . str_replace( array( '/', '-' ), '_', $route ) ),
					'permission_callback' => array( __CLASS__, 'can' ),
				)
			);
		}
	}

	public static function rest_start() {
		$r = AABC_Connector::instance()->start();
		if ( ! $r['ok'] ) {
			return rest_ensure_response( array( 'ok' => false, 'code' => $r['code'], 'message' => self::message_for( $r['code'], $r ) ) );
		}
		return rest_ensure_response( array( 'ok' => true, 'pending' => $r['pending'] ) );
	}

	public static function rest_connect_poll() {
		return rest_ensure_response( AABC_Connector::instance()->poll() );
	}

	public static function rest_cancel() {
		AABC_Connector::instance()->cancel_pending();
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function rest_verify() {
		$r = AABC_Connector::instance()->verify( true );
		if ( ! $r['ok'] ) {
			$code = isset( $r['hint'] ) ? 'hint_' . $r['hint'] : $r['code'];
			return rest_ensure_response( array( 'ok' => false, 'code' => $r['code'], 'message' => self::message_for( $code, $r ) ) );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function rest_refresh() {
		$view = AABC_Connector::instance()->refresh_view( true );
		return rest_ensure_response( array( 'ok' => null !== $view ) );
	}

	/** Header "Check" button. */
	public static function rest_check() {
		$r = AABC_Connector::instance()->check_now();
		return rest_ensure_response( array( 'ok' => $r['ok'], 'code' => $r['code'], 'message' => self::message_for( $r['code'], $r ), 'stay' => true ) );
	}

	public static function rest_pause() {
		AABC_Connector::instance()->pause();
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function rest_resume() {
		AABC_Connector::instance()->resume();
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * The notification notice was opened: remember it for this user (the service marks it read when the dashboard
	 * opens, and the 5-minute status cache would bring it back meanwhile) and drop the cache for the next visit.
	 */
	public static function rest_notice_seen( WP_REST_Request $req ) {
		// What the notice showed: "<unread>:<id>,<id>,<id>" (see notification_notice()).
		$id = (string) $req->get_param( 'id' );
		if ( ! preg_match( '/^\d{1,6}:[A-Za-z0-9]{10,40}(?:,[A-Za-z0-9]{10,40}){0,2}$/', $id ) ) {
			return new WP_Error( 'invalid_input', 'invalid_input', array( 'status' => 400 ) );
		}
		update_user_meta( get_current_user_id(), self::NOTICE_SEEN_META, $id );
		AABC_Connector::instance()->forget_view();
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function rest_protection( WP_REST_Request $req ) {
		AABC_Connector::instance()->set_protection( rest_sanitize_boolean( $req->get_param( 'on' ) ) );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function rest_delivery( WP_REST_Request $req ) {
		$mode = strtoupper( sanitize_text_field( (string) $req->get_param( 'mode' ) ) );
		$r    = AABC_Connector::instance()->set_delivery( $mode );
		return rest_ensure_response( array( 'ok' => $r['ok'], 'code' => $r['code'], 'message' => self::message_for( $r['code'], $r ), 'stay' => true ) );
	}

	/**
	 * Maximum detection: turn on, check again or go back to Standard. Turning on and checking wait for the service to
	 * call this WordPress back (up to about a minute), so the request gets more time than PHP's usual 30 s.
	 */
	public static function rest_max( WP_REST_Request $req ) {
		$action = sanitize_key( (string) $req->get_param( 'action' ) );
		if ( ! in_array( $action, array( 'enable', 'check', 'disable' ), true ) ) {
			return new WP_Error( 'invalid_input', 'invalid_input', array( 'status' => 400 ) );
		}
		$c = AABC_Connector::instance();
		if ( 'enable' === $action ) {
			$r = $c->max_enable();
		} elseif ( 'check' === $action ) {
			$r = $c->max_check();
		} else {
			$r = $c->max_disable();
		}
		// Here "not_connected" means this WordPress has no connection (the service's own "not_connected" comes as max_failed).
		$message = 'not_connected' === $r['code'] ? __( 'This WordPress is not connected to AntiAdBlock Core. Connect it first.', 'antiadblockcore' ) : self::message_for( $r['code'], $r );
		return rest_ensure_response( array( 'ok' => $r['ok'], 'code' => $r['code'], 'message' => $message, 'stay' => true ) );
	}

	public static function rest_pagecheck() {
		$r = AABC_Connector::instance()->check_pages();
		if ( in_array( $r['code'], array( 'pages_ok', 'pages_issues' ), true ) ) {
			// The results are painted by the page itself after the reload.
			return rest_ensure_response( array( 'ok' => true ) );
		}
		return rest_ensure_response( array( 'ok' => false, 'code' => $r['code'], 'message' => self::message_for( $r['code'], $r ) ) );
	}

	public static function rest_disconnect() {
		return rest_ensure_response( AABC_Connector::instance()->disconnect() );
	}

	public static function rest_settings( WP_REST_Request $req ) {
		// Only what was sent: a missing key keeps its stored value (save_settings() merges).
		$input = array();
		foreach ( array( 'skip_logged_in', 'excluded' ) as $key ) {
			if ( $req->has_param( $key ) ) {
				$input[ $key ] = $req->get_param( $key );
			}
		}
		if ( $req->has_param( 'insertion' ) ) {
			$input['insertion'] = sanitize_key( (string) $req->get_param( 'insertion' ) );
		}
		if ( $req->has_param( 'mode' ) ) {
			$input['mode'] = sanitize_key( (string) $req->get_param( 'mode' ) );
		}
		$saved = AABC_Connector::instance()->save_settings( $input );
		return rest_ensure_response( array( 'ok' => true, 'settings' => $saved ) );
	}

	// ── Copy ────────────────────────────────────────────────────────────────

	/** Human message for an error code coming from the connector or the service. */
	public static function message_for( $code, array $ctx = array() ) {
		switch ( $code ) {
			case 'local_site':
				return __( 'Connect from your public site. Local or private installs (localhost, .local, .test, IP addresses) cannot be verified.', 'antiadblockcore' );
			case 'redirects_elsewhere':
				/* translators: %s: host name */
				return sprintf( __( 'Your site redirects to %s. Install and connect the plugin on that WordPress instead.', 'antiadblockcore' ), isset( $ctx['target'] ) ? $ctx['target'] : '' );
			case 'rate_limited':
				return __( 'Too many attempts. Wait a few minutes and try again.', 'antiadblockcore' );
			case 'network':
				return __( 'Could not reach antiadblockcore.com from this server. Check outgoing HTTPS connections and try again.', 'antiadblockcore' );
			case 'plugin_api_disabled':
				return __( 'AntiAdBlock Core is under maintenance. Your detection script keeps working; try again in a few minutes.', 'antiadblockcore' );
			case 'invalid_domain':
				return __( 'The service rejected this domain. Make sure the site address is a public domain name.', 'antiadblockcore' );
			case 'wait':
				return __( 'A check ran a moment ago. Wait a minute and try again.', 'antiadblockcore' );
			case 'hint_dns':
				return __( 'The domain does not resolve to a public server yet. If you just changed DNS, wait a few minutes and check again.', 'antiadblockcore' );
			case 'hint_fetch':
				return __( 'The home page could not be fetched. Make sure the site is online and reachable over HTTPS, then check again.', 'antiadblockcore' );
			case 'hint_redirect_other_domain':
				return __( 'The home page redirects to another domain. Install and connect the plugin on that WordPress instead.', 'antiadblockcore' );
			case 'hint_domain_taken':
				return __( 'This domain is already verified on another AntiAdBlock Core account, so it cannot be connected here. If the domain is yours, contact support.', 'antiadblockcore' );
			case 'hint_challenge':
				return __( 'A firewall or a Cloudflare challenge blocked the check. Allow the User-Agent "AntiAdBlockCore-Verifier" (or pause the challenge) for a minute and check again.', 'antiadblockcore' );
			case 'hint_meta_not_found':
				return __( 'The verification tag was not found on your home page. Purge your page cache and check again. If WordPress lives in a subfolder of the domain, use the manual method below.', 'antiadblockcore' );
			case 'revoked':
				return __( 'This WordPress was disconnected from your AntiAdBlock Core dashboard, so the script is no longer added to your pages. Reconnect to turn it back on.', 'antiadblockcore' );
			case 'reconnect_required':
			case 'invalid_token':
				return __( 'This site needs to reconnect (the password of the account changed or the access was revoked). The script keeps working meanwhile.', 'antiadblockcore' );
			case 'account_inactive':
				return __( 'The AntiAdBlock Core account is suspended or pending approval. Sign in to the dashboard for details.', 'antiadblockcore' );
			case 'site_gone':
				return __( 'This site was removed from the AntiAdBlock Core account. Connect it again to create it.', 'antiadblockcore' );
			case 'tag_off':
				return __( 'Protection is off on this WordPress, so the script is not inserted. Turn it on first.', 'antiadblockcore' );
			case 'tag_not_ready':
				return __( 'There is no script to check yet: finish the setup steps above first.', 'antiadblockcore' );
			case 'check_done':
				return __( 'Status updated.', 'antiadblockcore' );
			case 'check_fp_active':
				return __( 'First-party delivery is active: the script is now served from your subdomain.', 'antiadblockcore' );
			case 'check_fp_dns':
				return __( 'The DNS record is not visible yet. If you just created it, give it a few minutes and check again.', 'antiadblockcore' );
			case 'check_fp_ssl':
				return __( 'Record found. The certificate is being issued; this usually takes a few minutes.', 'antiadblockcore' );
			case 'check_fp_reserved':
				return __( 'The subdomain is reserved. Create the DNS record shown in the steps to finish.', 'antiadblockcore' );
			case 'check_fp_expired':
				return __( 'The reserved subdomain expired. Use "Reserve the subdomain again" to get a DNS record to create.', 'antiadblockcore' );
			case 'slow_service':
				return __( 'AntiAdBlock Core did not answer in time. The change may still go through: the page reloads with the latest status. If this keeps happening, check that this server can make outgoing HTTPS connections.', 'antiadblockcore' );
			case 'reserve_failed':
				return __( 'The subdomain could not be reserved again. Try again in a moment, or contact support if it keeps failing.', 'antiadblockcore' );
			case 'delivery_first':
				return __( 'First-party chosen. Create the DNS record shown in the steps to finish.', 'antiadblockcore' );
			case 'delivery_unsupported':
				return __( 'The delivery mode cannot be changed from here yet. Change it in the site settings of the dashboard.', 'antiadblockcore' );
			case 'max_on':
				return __( 'Maximum detection is on: when a visitor cannot reach your subdomain, the script loads through your own domain.', 'antiadblockcore' );
			case 'max_off':
				return 'manual' === AABC_Connector::instance()->settings()['mode']
					? __( 'Back to Standard: the script loads from your subdomain. You paste the tag by hand: copy it again from "Not seeing the script?".', 'antiadblockcore' )
					: __( 'Back to Standard: the script loads from your subdomain.', 'antiadblockcore' );
			case 'max_unsupported':
				return __( 'Maximum detection cannot be turned on from here yet. Try again later or contact support.', 'antiadblockcore' );
			case 'max_failed':
				return self::max_error_text( isset( $ctx['error'] ) ? (string) $ctx['error'] : 'unknown' );
			case 'site_paused_by_plan':
				return __( 'This site is paused by your plan\'s site limit. Activate it in the dashboard first.', 'antiadblockcore' );
			default:
				return __( 'Something went wrong. Try again in a moment.', 'antiadblockcore' );
		}
	}

	/**
	 * Plain explanation of a Maximum detection error code from the service (also the reasons it is not available).
	 *
	 * @param string $code Error or blocked code.
	 * @return string
	 */
	public static function max_error_text( $code ) {
		switch ( $code ) {
			case 'not_found':
				return __( 'WordPress did not answer the check. Is the AntiAdBlock Core plugin active and up to date?', 'antiadblockcore' );
			case 'unreachable':
			case 'dns':
				return __( 'We could not reach your site from outside. Make sure it is online and try again.', 'antiadblockcore' );
			case 'bad_response':
				return __( 'A security plugin or a firewall blocked the check. Allow requests that carry ?aabc_max and check again.', 'antiadblockcore' );
			case 'no_outbound':
				return __( 'Your hosting blocks outgoing HTTPS connections from WordPress. Ask your host to allow them, then check again.', 'antiadblockcore' );
			case 'clock_skew':
				return __( 'The clock of your server is off. Ask your host to sync it (NTP), then check again.', 'antiadblockcore' );
			case 'php32':
				return __( 'Maximum detection needs 64-bit PHP, and this server runs 32-bit PHP. Ask your host to move the site to 64-bit PHP.', 'antiadblockcore' );
			case 'wp_static':
				return __( 'Your server (Nginx) answers .js addresses itself, so they never reach WordPress. Ask whoever manages the server to add the block shown below, then press Check again.', 'antiadblockcore' );
			case 'wp_route':
				return __( 'Today\'s addresses are not reaching WordPress. Check your redirects and the rules of your security plugin or firewall, then check again.', 'antiadblockcore' );
			case 'busy':
				return __( 'A check is already running for this site. Wait a minute and try again.', 'antiadblockcore' );
			case 'firewall':
				return __( 'A firewall answered the check instead of this plugin (Cloudflare, a WAF or a security plugin). Allow POST requests to your home page with ?aabc_max, then press the button again.', 'antiadblockcore' );
			case 'old_file':
				return __( 'The check was refused: a firewall or security plugin may block requests to your home page with ?aabc_max (allow them), or the key was renewed. Press the button again.', 'antiadblockcore' );
			case 'wp_subdir':
				return __( 'This WordPress lives in a subfolder of the domain, and the addresses of Maximum detection go at the root of the domain, outside WordPress. Contact support for another way.', 'antiadblockcore' );
			case 'other_stack':
				return __( 'Maximum detection is set up for this site with a file from the dashboard. Go back to Standard there first.', 'antiadblockcore' );
			case 'paused':
				return __( 'This site is paused in the dashboard. Activate it first.', 'antiadblockcore' );
			case 'not_connected':
				return __( 'Connect your domain first: your subdomain must be active.', 'antiadblockcore' );
			case 'custom_setup':
				return __( 'This site has a custom setup made by our team. Contact support to change it.', 'antiadblockcore' );
			case 'bad_config':
				return __( 'The settings received from AntiAdBlock Core were not valid. Try again in a moment.', 'antiadblockcore' );
			case 'slow_service':
			case 'network':
			case 'rate_limited':
			case 'plugin_api_disabled':
			case 'reconnect_required':
			case 'invalid_token':
			case 'account_inactive':
			case 'site_gone':
				return self::message_for( $code );
			default:
				return __( 'The check did not pass for an unknown reason. Try again in a moment, or contact support if it keeps failing.', 'antiadblockcore' );
		}
	}

	// ── Page ────────────────────────────────────────────────────────────────

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$c       = AABC_Connector::instance();
		$state   = $c->state();
		$pending = $c->pending();
		$site    = $c->site();
		$token   = $c->token();
		$view    = null;
		if ( $token && $site ) {
			$view = $c->refresh_view( false );
			// A refresh may have discovered a dead token: re-read.
			$state = $c->state();
			$token = $c->token();
			$site  = $c->site();
		}
		$dash  = $site && $token && ! $pending;
		$links = $dash && $view && isset( $view['links'] ) && is_array( $view['links'] ) ? array_filter( array_map( array( 'AABC_Connector', 'service_url' ), $view['links'] ) ) : array();
		echo '<div class="wrap aabc-wrap aabc-wrap--dash">';
		$this->page_header( $links );
		if ( ! $dash ) {
			echo '<div id="aabc-flash" class="aabc-flash" role="status" hidden><p></p></div>';
		}

		if ( ! empty( $state['site_gone'] ) && ! $site ) {
			$this->card_notice( 'warning', __( 'Site removed from the account', 'antiadblockcore' ), self::message_for( 'site_gone' ) );
			$this->card_connect( false );
		} elseif ( $site && ! $token && ! $pending ) {
			$this->card_reconnect( $site, $state );
		} elseif ( $pending ) {
			$this->card_waiting( $c->public_pending( $pending ) );
		} elseif ( ! $site || ! $token ) {
			$this->card_connect( true );
		} else {
			$this->render_connected( $site, $view, $state );
		}
		echo '</div>';
	}

	private function render_connected( $site, $view, $state ) {
		$c        = AABC_Connector::instance();
		$settings = $c->settings();
		$d        = AABC_Connector::delivery_of( $site );
		$verified = $c->is_verified();
		$status   = $this->status_info( $site, $view, $settings, $d, $verified );
		// Only links to the service itself (AABC_Connector::service_url()), whatever the response says.
		$links    = $view && isset( $view['links'] ) && is_array( $view['links'] ) ? array_filter( array_map( array( 'AABC_Connector', 'service_url' ), $view['links'] ) ) : array();
		$plan     = $view && isset( $view['plan'] ) && is_array( $view['plan'] ) ? $view['plan'] : array();

		// Home by default; Configuration while the first-party steps or the domain check wait for the user.
		$start = $d['fp_pending'] || ! $verified ? 'settings' : 'home';
		$this->navbar( $settings, $d, $start, AABC_Connector::is_serving( $site ) );
		echo '<div id="aabc-flash" class="aabc-flash" role="status" hidden><p></p></div>';
		$this->notification_notice( $view );

		// Home: the overview, the cycle usage and the notices.
		echo '<div class="aabc-panel" role="tabpanel" id="aabc-panel-home" aria-labelledby="aabc-tab-home" tabindex="0"' . ( 'home' === $start ? '' : ' hidden' ) . '>';
		$this->section_header( $site, $view, $d, $status, $links );
		$this->section_usage( $view, $plan, $links );
		$this->notices( $view, $state );
		echo '</div>';

		// Configuration.
		echo '<div class="aabc-panel" role="tabpanel" id="aabc-panel-settings" aria-labelledby="aabc-tab-settings" tabindex="0"' . ( 'settings' === $start ? '' : ' hidden' ) . '>';
		// A domain that cannot have a subdomain has no DNS step: while it is not verified, the domain check goes first.
		if ( $d['fp_pending'] && ! ( $d['blocked'] && ! $verified && ! $d['keep_third'] ) ) {
			$this->section_first_party( $site, $view, $d, $links );
		} elseif ( ! $verified ) {
			$this->section_verify( $site, $state );
		}
		// Third-party in use: the notice to move to first-party goes first in Configuration (owner, 1-nov-2026).
		if ( 'THIRD_PARTY' === $d['mode'] ) {
			$this->third_party_notice();
		}
		if ( AABC_Connector::is_serving( $site ) ) {
			$this->section_protection( $settings );
		}
		$this->section_delivery( $d, $links );
		// Protection level (Maximum detection): first-party sites with the domain verified, on services that offer it.
		$max = $c->max_view();
		if ( 'FIRST_PARTY' === $d['mode'] && $verified && null !== $max ) {
			$this->section_max( $site, $max, $links );
		}
		$this->section_settings( $settings, $d, $verified );
		if ( AABC_Connector::is_serving( $site ) && 'off' !== $settings['mode'] ) {
			$this->section_check( $settings, $state );
		}
		$this->section_manual_code( $site, $d, $verified );
		echo '</div>';

		// Account.
		echo '<div class="aabc-panel" role="tabpanel" id="aabc-panel-account" aria-labelledby="aabc-tab-account" tabindex="0" hidden>';
		echo '<div class="aabc-cols">';
		$this->section_account( $site, $view, $links );
		if ( $view ) {
			$this->section_links( $links, $view );
		}
		echo '</div>';
		$this->section_disconnect();
		echo '</div>';

		// Statistics.
		echo '<div class="aabc-panel" role="tabpanel" id="aabc-panel-stats" aria-labelledby="aabc-tab-stats" tabindex="0" hidden>';
		if ( $view ) {
			$this->section_stats( $view, $links );
		} else {
			self::ags_open( 'aabc-stats', 'chart', '', __( 'This month', 'antiadblockcore' ) );
			echo '<p class="aabc-desc">' . esc_html__( 'Status not available right now. The detection script keeps working.', 'antiadblockcore' ) . '</p>';
			self::ags_close();
		}
		echo '</div>';
	}

	// ── Dashboard pieces (the AntiAdBlock Core publisher panel) ────────────────

	/**
	 * Opens a glass section, as AdminGlassSection in the dashboard: a glass bar (icon, "kicker › title", controls on the
	 * right, the tone's glow and thin line) and the content in a glass panel under it.
	 *
	 * @param string $id      Element id (the title gets "-title").
	 * @param string $icon    Icon name.
	 * @param string $kicker  First part of the crumb ('' for none).
	 * @param string $title   Title.
	 * @param string $tone    ember|success|warning|alarm|steel|gold|red.
	 * @param string $actions Controls for the bar, already escaped markup.
	 * @param string $class   Extra classes.
	 */
	private static function ags_open( $id, $icon, $kicker, $title, $tone = 'ember', $actions = '', $class = '' ) {
		echo '<section class="aabc-ags aabc-tone--' . esc_attr( $tone ) . ( '' !== $class ? ' ' . esc_attr( $class ) : '' ) . '" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-title">';
		echo '<div class="aabc-ags__bar"><span class="aabc-ags__glow" aria-hidden="true"></span><span class="aabc-ags__line" aria-hidden="true"></span><div class="aabc-ags__crumb">';
		echo '<span class="aabc-ags__icon" aria-hidden="true">' . self::icon( $icon ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		if ( '' !== $kicker ) {
			echo '<span class="aabc-ags__kicker">' . esc_html( $kicker ) . '</span><span class="aabc-ags__chev" aria-hidden="true">' . self::icon( 'chevron' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		}
		echo '<h2 class="aabc-ags__title" id="' . esc_attr( $id ) . '-title">' . esc_html( $title ) . '</h2></div>';
		if ( '' !== $actions ) {
			echo '<div class="aabc-ags__actions">' . $actions . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by the callers from escaped parts.
		}
		echo '</div><div class="aabc-ags__body">';
	}

	/** Closes a glass section. */
	private static function ags_close() {
		echo '</div></section>';
	}

	/**
	 * The dashboard's glass button (.lq-btn): icon in the tone, thin line under it, a light sweep on hover; "on" lights it
	 * up (the action of the box). A link when `href` is given, otherwise a button.
	 *
	 * @param string $label Text.
	 * @param string $icon  Icon name ('' for none).
	 * @param array  $a     href, external (bool), on (bool), tone, attrs (array of data-/aria- attributes), class, id.
	 * @return string
	 */
	private static function lqbtn( $label, $icon, array $a = array() ) {
		$tone  = isset( $a['tone'] ) ? $a['tone'] : 'ember';
		$cls   = 'aabc-lqbtn aabc-tone--' . $tone . ( ! empty( $a['on'] ) ? ' is-on' : '' ) . ( ! empty( $a['class'] ) ? ' ' . $a['class'] : '' );
		$attrs = '';
		if ( ! empty( $a['id'] ) ) {
			$attrs .= ' id="' . esc_attr( $a['id'] ) . '"';
		}
		if ( ! empty( $a['attrs'] ) ) {
			foreach ( $a['attrs'] as $k => $v ) {
				$attrs .= ' ' . esc_attr( $k ) . '="' . esc_attr( $v ) . '"';
			}
		}
		$inner = ( '' !== $icon ? self::icon( $icon ) : '' ) . '<span>' . esc_html( $label ) . '</span>' . ( ! empty( $a['external'] ) ? self::icon( 'external' ) : '' ) . '<span class="aabc-lqbtn__line" aria-hidden="true"></span>';
		if ( ! empty( $a['href'] ) ) {
			$target = ! empty( $a['external'] ) ? ' target="_blank" rel="noopener"' : '';
			return '<a class="' . esc_attr( $cls ) . '" href="' . esc_url( $a['href'] ) . '"' . $target . $attrs . '>' . $inner . '</a>';
		}
		$type = ! empty( $a['submit'] ) ? 'submit' : 'button';
		return '<button type="' . $type . '" class="' . esc_attr( $cls ) . '"' . $attrs . '>' . $inner . '</button>';
	}

	/**
	 * The navbar under the header, as the publisher panel's top bar: a full-width glass bar (the tone's glow on the left,
	 * thin line below) with one glass button per tab, the current one lit. Each tab carries a short mono reading.
	 */
	private function navbar( $settings, $d, $start, $serving ) {
		$conf = __( 'Plugin and script settings', 'antiadblockcore' );
		$tabs = array(
			'home'     => array( __( 'Home', 'antiadblockcore' ), 'home', __( 'Overview and usage', 'antiadblockcore' ) ),
			'settings' => array( __( 'Configuration', 'antiadblockcore' ), 'sliders', $conf ),
			'account'  => array( __( 'Account & usage', 'antiadblockcore' ), 'user', __( 'Plan, sites and dashboard', 'antiadblockcore' ) ),
			'stats'    => array( __( 'Statistics', 'antiadblockcore' ), 'chart', __( 'This month', 'antiadblockcore' ) ),
		);
		echo '<nav class="aabc-nav" aria-label="' . esc_attr__( 'AntiAdBlock Core sections', 'antiadblockcore' ) . '"><span class="aabc-ags__glow" aria-hidden="true"></span><span class="aabc-ags__line" aria-hidden="true"></span>';
		echo '<div class="aabc-nav__row" role="tablist" data-aabc-start="' . esc_attr( $start ) . '">';
		foreach ( $tabs as $key => $t ) {
			$first = $key === $start;
			echo '<button type="button" role="tab" class="aabc-lqbtn aabc-tab" id="aabc-tab-' . esc_attr( $key ) . '" data-aabc-tab="' . esc_attr( $key ) . '" aria-controls="aabc-panel-' . esc_attr( $key ) . '" aria-selected="' . ( $first ? 'true' : 'false' ) . '" tabindex="' . ( $first ? '0' : '-1' ) . '">';
			echo '<span class="aabc-tab__icon">' . self::icon( $t[1] ) . '</span><span class="aabc-tab__text"><span class="aabc-tab__label">' . esc_html( $t[0] ) . '</span><span class="aabc-tab__sub">' . esc_html( $t[2] ) . '</span></span><span class="aabc-lqbtn__line" aria-hidden="true"></span></button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		}
		echo '</div></nav>';
	}

	/** Page header, as the dashboard's capsule (.ahd-frame): the logo, the version, a mono line and the panel buttons. */
	private function page_header( $links ) {
		echo '<header class="aabc-ahd aabc-tone--ember"><span class="aabc-ahd__texture" aria-hidden="true"></span><span class="aabc-ahd__glow" aria-hidden="true"></span><span class="aabc-ahd__line" aria-hidden="true"></span><span class="aabc-ahd__sweep" aria-hidden="true"></span>';
		echo '<div class="aabc-ahd__main"><div class="aabc-ahd__brand"><h1 class="aabc-brand__title">' . self::logo() . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- logo() is static markup.
		echo self::chapa( 'gold', '', 'v' . AABC_VERSION, true ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chapa() escapes.
		echo '<div class="aabc-ahd__actions">';
		echo self::lqbtn( __( 'Guide', 'antiadblockcore' ), 'book', array( 'href' => self::guide_url( $links ), 'external' => true, 'tone' => 'steel' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		if ( ! empty( $links['site'] ) ) {
			echo self::lqbtn( __( 'Open panel on antiadblockcore.com', 'antiadblockcore' ), 'dashboard', array( 'href' => $links['site'], 'external' => true, 'on' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		}
		echo '</div></header><hr class="wp-header-end">';
	}

	/** The overview: the publisher panel's figure cells (.pov-cell) for Site, Account, Delivery type and Status. */
	private function section_header( $site, $view, $d, $status, $links ) {
		$plan  = $view && isset( $view['plan'] ) && is_array( $view['plan'] ) ? $view['plan'] : array();
		$third = ! $d['fp_active'] && ! $d['fp_pending'];
		if ( $d['fp_active'] ) {
			$delivery_tone = 'success';
			$delivery_sub  = __( 'Served from your own domain', 'antiadblockcore' );
			$delivery_mark = self::recommended_chapa();
		} elseif ( $d['fp_pending'] ) {
			$delivery_tone = 'warning';
			$no_record     = $d['taken'] || ( $d['retired'] && '' === $d['host'] ) || ( $d['blocked'] && ! $d['keep_third'] );
			$delivery_sub  = $d['keep_third'] ? __( 'Third-party keeps serving until the DNS record is active', 'antiadblockcore' ) : ( $no_record ? __( 'No script is served', 'antiadblockcore' ) : __( 'Waiting for the DNS record', 'antiadblockcore' ) );
			$delivery_mark = self::pulse( 'warning', $d['taken'] ? __( 'Domain not available', 'antiadblockcore' ) : ( $no_record && ! $d['blocked'] ? __( 'Third-party ended', 'antiadblockcore' ) : __( 'Setup pending', 'antiadblockcore' ) ), true );
		} else {
			$delivery_tone = 'warning';
			$delivery_sub  = __( 'Served from antiadblockcore.com', 'antiadblockcore' );
			$delivery_mark = self::chapa( 'warning', 'alert', __( 'Legacy', 'antiadblockcore' ) );
		}
		$tones = array(
			'ok'      => 'success',
			'warning' => 'warning',
			'error'   => 'red',
			'neutral' => 'ember',
		);
		$tone    = isset( $tones[ $status[2] ] ) ? $tones[ $status[2] ] : 'ember';
		$state   = 'ok' === $status[2] ? self::onoff( true, $status[1] ) : self::pulse( $tone, $status[1], 'neutral' === $status[2] );
		$blog    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$upgrade = self::upgrade_url( $plan, $links );

		$check = self::lqbtn( __( 'Check', 'antiadblockcore' ), 'refresh', array( 'attrs' => array( 'data-aabc-action' => 'check', 'data-aabc-busy' => __( 'Checking…', 'antiadblockcore' ) ) ) );
		self::ags_open( 'aabc-overview', 'activity', 'AntiAdBlock Core', __( 'Overview', 'antiadblockcore' ), 'ember', $check );
		echo '<div class="aabc-povs">';

		// Site.
		echo '<div class="aabc-pov aabc-tone--ember"><div class="aabc-pov__top">' . self::icon( 'globe' ) . '<span class="aabc-pov__l">' . esc_html__( 'Site', 'antiadblockcore' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<div class="aabc-pov__v aabc-pov__v--text" title="' . esc_attr( $site['domain'] ) . '">' . esc_html( $site['domain'] ) . '</div>';
		if ( '' !== $blog ) {
			echo '<p class="aabc-pov__extra">' . esc_html( $blog ) . '</p>';
		}
		echo '<span class="aabc-pov__glow" aria-hidden="true"></span></div>';

		// Account.
		echo '<div class="aabc-pov aabc-tone--ember"><div class="aabc-pov__top">' . self::icon( 'user' ) . '<span class="aabc-pov__l">' . esc_html__( 'Account', 'antiadblockcore' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<div class="aabc-pov__v aabc-pov__v--text" title="' . esc_attr( $site['emailMasked'] ) . '">' . esc_html( $site['emailMasked'] ) . '</div>';
		if ( ! empty( $plan['name'] ) || '' !== $upgrade ) {
			echo '<div class="aabc-pov__marks">';
			if ( ! empty( $plan['name'] ) ) {
				echo self::plan_chapa( $plan ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chapa() escapes.
			}
			if ( '' !== $upgrade ) {
				echo self::lqbtn( __( 'Upgrade plan', 'antiadblockcore' ), 'zap', array( 'href' => $upgrade, 'external' => true, 'on' => true, 'class' => 'aabc-lqbtn--sm' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
			}
			echo '</div>';
		}
		echo '<span class="aabc-pov__glow" aria-hidden="true"></span></div>';

		// Delivery type.
		echo '<div class="aabc-pov aabc-tone--' . esc_attr( $delivery_tone ) . '"><div class="aabc-pov__top">' . self::icon( $third ? 'globe' : 'radio' ) . '<span class="aabc-pov__l">' . esc_html__( 'Delivery type', 'antiadblockcore' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<div class="aabc-pov__marks aabc-pov__marks--lead">' . self::delivery_chapa( $d, true ) . $delivery_mark . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chapa() and pulse() escape.
		echo '<p class="aabc-pov__extra">' . esc_html( $delivery_sub ) . '</p><span class="aabc-pov__glow" aria-hidden="true"></span></div>';

		// Status.
		echo '<div class="aabc-pov aabc-tone--' . esc_attr( $tone ) . '"><div class="aabc-pov__top">' . self::icon( 'activity' ) . '<span class="aabc-pov__l">' . esc_html__( 'Status', 'antiadblockcore' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<div class="aabc-pov__state">' . $state . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- onoff() and pulse() escape.
		echo '<p class="aabc-pov__extra">' . esc_html( $status[3] ) . '</p><span class="aabc-pov__glow" aria-hidden="true"></span></div>';
		echo '</div>';
		self::ags_close();

		// Third-party is legacy: suggest moving to first-party.
		if ( $third ) {
			$can_switch = AABC_Connector::instance()->server_supports( 'delivery-switch' );
			echo '<div class="aabc-notice aabc-tone--warning" role="note"><span class="aabc-ags__glow" aria-hidden="true"></span><span class="aabc-ags__line" aria-hidden="true"></span><span class="aabc-tile">' . self::icon( 'alert' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
			echo '<div class="aabc-notice__body"><strong>' . esc_html__( 'Switch to first-party for maximum detection', 'antiadblockcore' ) . '</strong>';
			echo '<p>' . esc_html__( 'Third-party delivery is legacy: the script loads from antiadblockcore.com, a domain ad blockers can target, so it cannot guarantee maximum detection. Serving it from your own domain keeps it first-party for ad blockers and detects more. It takes one DNS record, and the third-party tag keeps serving until the record is active.', 'antiadblockcore' ) . '</p></div>';
			if ( $can_switch ) {
				echo self::lqbtn( __( 'Switch to first-party', 'antiadblockcore' ), 'radio', array( 'on' => true, 'tone' => 'success', 'attrs' => array( 'data-aabc-action' => 'delivery', 'data-aabc-body' => wp_json_encode( array( 'mode' => 'FIRST_PARTY' ) ), 'data-aabc-confirm' => __( 'Switch to first-party? The plugin shows you the DNS record to create. The third-party tag keeps serving until the record is active.', 'antiadblockcore' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
			} elseif ( ! empty( $links['settings'] ) ) {
				echo self::lqbtn( __( 'Site settings', 'antiadblockcore' ), 'sliders', array( 'href' => $links['settings'], 'external' => true, 'on' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
			}
			echo '</div>';
		}
	}

	/**
	 * Cycle usage, as "Cycle usage" in My plan (a glass section whose tone follows the quota pressure: steel, warning,
	 * alarm): your plan and the upgrade button, the cycle in its gold plate, the count, the instrument bar and what is
	 * left. Unlimited plans get the emerald infinite rail; the API plan, its balance.
	 */
	private function section_usage( $view, $plan, $links ) {
		$u = $view && isset( $view['usage'] ) && is_array( $view['usage'] ) ? $view['usage'] : null;
		if ( ! $u ) {
			return;
		}
		$prepaid   = isset( $u['prepaid'] ) && is_array( $u['prepaid'] ) ? $u['prepaid'] : null;
		$exhausted = ! empty( $u['exhausted'] );
		$warning   = ! empty( $u['warning'] );
		$unlimited = ! $prepaid && ! empty( $u['isUnlimited'] );
		$used      = isset( $u['used'] ) ? max( 0, (int) $u['used'] ) : 0;
		$limit     = isset( $u['limit'] ) ? max( 0, (int) $u['limit'] ) : 0;
		$pct       = isset( $u['pct'] ) ? max( 0.0, min( 1.0, (float) $u['pct'] ) ) : ( $limit > 0 ? min( 1.0, $used / $limit ) : 0.0 );
		$end       = ! empty( $u['windowEnd'] ) ? strtotime( (string) $u['windowEnd'] ) : 0;
		$start     = ! empty( $u['windowStart'] ) ? strtotime( (string) $u['windowStart'] ) : ( $end ? self::month_before( $end ) : 0 );
		$tone      = $exhausted ? 'alarm' : ( $warning && ! $prepaid ? 'warning' : 'steel' );

		$actions = '';
		if ( $prepaid ) {
			if ( $exhausted ) {
				$actions .= self::pulse( 'red', __( 'Out of balance', 'antiadblockcore' ), true );
			}
		} else {
			if ( $warning && ! $exhausted ) {
				/* translators: %s: share of the quota used, e.g. 42% */
				$actions .= self::pulse( 'warning', sprintf( __( '%s used', 'antiadblockcore' ), '80%+' ), true );
			}
			if ( $exhausted ) {
				$actions .= self::pulse( 'red', __( 'Quota reached', 'antiadblockcore' ), true );
			}
		}
		self::ags_open( 'aabc-usage', $prepaid ? 'wallet' : 'gauge', '', $prepaid ? __( 'API plan balance', 'antiadblockcore' ) : __( 'Cycle usage', 'antiadblockcore' ), $tone, $actions, 'aabc-usage' );

		if ( $prepaid ) {
			echo '<div class="aabc-usage__top">';
			$this->usage_plan( $plan, $links );
			echo '</div>';
			$balance = isset( $prepaid['balanceMicros'] ) ? (int) $prepaid['balanceMicros'] : 0;
			$cpmd    = isset( $prepaid['cpmdMicros'] ) ? (int) $prepaid['cpmdMicros'] : 0;
			$dets    = $balance > 0 && $cpmd > 0 ? (int) floor( $balance * 1000 / $cpmd ) : 0;
			/* translators: %s: balance in US dollars, such as "48.25" */
			echo '<div class="aabc-usage__count"><span class="aabc-usage__n">' . esc_html( sprintf( __( '$%s', 'antiadblockcore' ), number_format_i18n( $balance / 1000000, 2 ) ) ) . '</span>';
			/* translators: %s: number of detections the balance pays for */
			echo '<span class="aabc-usage__unit">' . esc_html( sprintf( __( '≈ %s detections', 'antiadblockcore' ), number_format_i18n( $dets ) ) ) . '</span></div>';
			if ( $exhausted ) {
				echo '<p class="aabc-usage__alarm">' . esc_html__( 'Detection is stopped until you top up. Your sites keep working as usual.', 'antiadblockcore' ) . '</p>';
			}
			self::ags_close();
			return;
		}

		echo '<div class="aabc-usage__top">';
		if ( $end ) {
			echo '<div class="aabc-usage__cycle"><span class="aabc-usage__label">' . esc_html__( 'Cycle', 'antiadblockcore' ) . '</span>';
			echo '<span class="aabc-chapa aabc-chapa--gold aabc-chapa--plate"><span class="aabc-chapa__in">' . self::icon( 'calendar' ) . '<span class="aabc-chapa__t">' . esc_html( self::cycle_range( $start, $end ) ) . '</span></span></span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		}
		$this->usage_plan( $plan, $links );
		echo '</div>';

		$count = '<span class="aabc-usage__n" data-aabc-count="' . esc_attr( (string) $used ) . '">' . esc_html( number_format_i18n( $used ) ) . '</span>';
		if ( $unlimited ) {
			echo '<div class="aabc-usage__count aabc-usage__count--unlimited">' . $count; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			echo '<span class="aabc-usage__of aabc-usage__of--inf">/ ' . self::icon( 'infinity' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
			echo '<span class="aabc-usage__unit">' . esc_html__( 'detections this cycle', 'antiadblockcore' ) . '</span></div>';
			echo '<div class="aabc-usage__meter aabc-usage__meter--inf" role="img" aria-label="' . esc_attr__( 'Unlimited detections', 'antiadblockcore' ) . '"><span class="aabc-usage__fill" aria-hidden="true"></span><span class="aabc-usage__sweep" aria-hidden="true"></span><span class="aabc-usage__infmark" aria-hidden="true">' . self::icon( 'infinity' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
			echo '<div class="aabc-usage__foot"><span class="aabc-usage__foot--inf">' . self::icon( 'infinity' ) . ' ' . esc_html__( 'Unlimited detections', 'antiadblockcore' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		} else {
			$remaining = max( 0, $limit - $used );
			echo '<div class="aabc-usage__count">' . $count; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			echo '<span class="aabc-usage__of">/ ' . esc_html( number_format_i18n( $limit ) ) . '</span>';
			echo '<span class="aabc-usage__unit">' . esc_html__( 'detections this cycle', 'antiadblockcore' ) . '</span></div>';
			echo '<div class="aabc-usage__meter" role="meter" aria-valuemin="0" aria-valuemax="' . esc_attr( (string) max( 1, $limit ) ) . '" aria-valuenow="' . esc_attr( (string) min( $used, max( 1, $limit ) ) ) . '" aria-label="' . esc_attr( $used . '/' . $limit ) . '">';
			echo '<span class="aabc-usage__tick" style="left:25%" aria-hidden="true"></span><span class="aabc-usage__tick" style="left:50%" aria-hidden="true"></span><span class="aabc-usage__tick" style="left:75%" aria-hidden="true"></span>';
			echo '<span class="aabc-usage__fill" style="width:' . esc_attr( self::bar_width( $pct ) ) . '"></span>' . ( $pct > 0 ? '<span class="aabc-usage__sweep" aria-hidden="true"></span>' : '' ) . '</div>';
			echo '<div class="aabc-usage__foot">';
			/* translators: %s: detections left in the cycle */
			echo '<span>' . esc_html( sprintf( __( '%s remaining', 'antiadblockcore' ), number_format_i18n( $remaining ) ) ) . '</span>';
			/* translators: %s: share of the quota used, e.g. 42% */
			echo '<span>' . esc_html( sprintf( __( '%s used', 'antiadblockcore' ), self::usage_pct( $pct ) ) ) . '</span>';
			echo '</div>';
		}
		self::ags_close();
	}

	/** "Your plan": the plan's chapa and the dashboard's lit glass "Upgrade plan" button (none on the API plan). */
	private function usage_plan( $plan, $links ) {
		if ( empty( $plan['name'] ) ) {
			return;
		}
		$upgrade = self::upgrade_url( $plan, $links );
		echo '<div class="aabc-usage__plan"><span class="aabc-usage__label">' . esc_html__( 'Your plan', 'antiadblockcore' ) . '</span>';
		echo self::plan_chapa( $plan, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chapa() escapes.
		if ( '' !== $upgrade ) {
			echo self::lqbtn( __( 'Upgrade plan', 'antiadblockcore' ), 'zap', array( 'href' => $upgrade, 'external' => true, 'on' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		}
		echo '</div>';
	}

	/** Notices about the connection, as the dashboard's glass notice boxes. */
	private function notices( $view, $state ) {
		$items = array();
		if ( ! empty( $state['maintenance'] ) ) {
			$items[] = array( 'warning', self::message_for( 'plugin_api_disabled' ) );
		} elseif ( ! empty( $state['network_error'] ) ) {
			$items[] = array( 'warning', self::message_for( 'network' ) );
		} elseif ( 'account_inactive' === ( isset( $state['last_error'] ) ? $state['last_error'] : '' ) ) {
			$items[] = array( 'warning', self::message_for( 'account_inactive' ) );
		}
		if ( ! $view ) {
			$items[] = array( 'steel', __( 'Status not available right now. The detection script keeps working.', 'antiadblockcore' ) );
		} else {
			if ( ! empty( $view['api']['minPluginVersion'] ) && version_compare( AABC_VERSION, (string) $view['api']['minPluginVersion'], '<' ) ) {
				$items[] = array( 'warning', __( 'A newer version of this plugin is required. Update it from the Plugins screen.', 'antiadblockcore' ) );
			}
			if ( ! empty( $view['usage']['exhausted'] ) ) {
				$items[] = ! empty( $view['usage']['prepaid'] )
					? array( 'alarm', __( 'Detection is stopped until you top up. Your sites keep working as usual.', 'antiadblockcore' ) )
					: array( 'alarm', __( 'The detection quota of this period is used up: the script pauses until the period renews or the plan is upgraded.', 'antiadblockcore' ) );
			}
		}
		foreach ( $items as $it ) {
			echo '<div class="aabc-notice aabc-tone--' . esc_attr( $it[0] ) . '" role="note"><span class="aabc-ags__glow" aria-hidden="true"></span><span class="aabc-ags__line" aria-hidden="true"></span><span class="aabc-tile">' . self::icon( 'alert' ) . '</span><div class="aabc-notice__body"><p>' . esc_html( $it[1] ) . '</p></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		}
	}

	/**
	 * Under the navbar, on every tab: the unread notifications of the dashboard bell (active ones only; the service never
	 * sends the team's alerts). One: its title, text and a button to its exact place. Several: how many, and a button to
	 * the account's notifications; when one of them is a support ticket it goes first, with its text and "View the
	 * ticket". Sent by the service from 1.2.0 on; nothing is shown with older services or when everything is read.
	 */
	private function notification_notice( $view ) {
		$n      = $view && isset( $view['notifications'] ) && is_array( $view['notifications'] ) ? $view['notifications'] : array();
		$items  = array();
		foreach ( isset( $n['items'] ) && is_array( $n['items'] ) ? $n['items'] : array() as $it ) {
			if ( is_array( $it ) && ! empty( $it['receiptId'] ) && ! empty( $it['title'] ) && ! empty( $it['open'] ) ) {
				$it['open'] = AABC_Connector::service_url( $it['open'] );
				if ( '' !== $it['open'] ) {
					$items[] = $it;
				}
			}
		}
		$unread = isset( $n['unread'] ) ? (int) $n['unread'] : count( $items );
		if ( ! $items || $unread < 1 ) {
			return;
		}
		$first  = $items[0];
		$ticket = ! empty( $first['ticket'] ) ? $first : null; // The service puts a ticket first.
		$single = 1 === $unread;
		$all    = ! empty( $n['all'] ) ? AABC_Connector::service_url( $n['all'] ) : '';
		// What this notice shows: once a user opens it, it stays closed for them until this changes (one more, one read).
		$sig = $unread . ':' . implode( ',', wp_list_pluck( $items, 'receiptId' ) );
		if ( (string) get_user_meta( get_current_user_id(), self::NOTICE_SEEN_META, true ) === $sig ) {
			return;
		}

		if ( $ticket ) {
			$tone    = 'ember';
			$icon    = 'messages';
			$eyebrow = $single
				? __( 'Update on your support ticket', 'antiadblockcore' )
				/* translators: %s: number of other pending notifications */
				: sprintf( _n( 'Update on your support ticket, plus %s other pending notification', 'Update on your support ticket, plus %s other pending notifications', $unread - 1, 'antiadblockcore' ), number_format_i18n( $unread - 1 ) );
			$title   = (string) $ticket['title'];
			$text    = isset( $ticket['excerpt'] ) ? (string) $ticket['excerpt'] : '';
		} elseif ( $single ) {
			$tones   = array( 'CRITICAL' => 'alarm', 'WARNING' => 'warning', 'SUCCESS' => 'success' );
			$sev     = isset( $first['severity'] ) ? (string) $first['severity'] : 'INFO';
			$tone    = isset( $tones[ $sev ] ) ? $tones[ $sev ] : 'ember';
			$icon    = 'bell';
			$eyebrow = __( 'New notification on your account', 'antiadblockcore' );
			$title   = (string) $first['title'];
			$text    = isset( $first['excerpt'] ) ? (string) $first['excerpt'] : '';
		} else {
			$tone    = 'ember';
			$icon    = 'bell';
			$eyebrow = __( 'Notifications on your account', 'antiadblockcore' );
			/* translators: %s: number of pending notifications */
			$title   = sprintf( _n( 'You have %s pending notification', 'You have %s pending notifications', $unread, 'antiadblockcore' ), number_format_i18n( $unread ) );
			$text    = __( 'You can read them in your AntiAdBlock Core dashboard.', 'antiadblockcore' );
		}

		echo '<section class="aabc-bell aabc-tone--' . esc_attr( $tone ) . '" role="region" aria-labelledby="aabc-bell-title" data-aabc-notice="' . esc_attr( $sig ) . '">';
		echo '<span class="aabc-ags__glow" aria-hidden="true"></span><span class="aabc-ags__line" aria-hidden="true"></span><span class="aabc-bell__sweep" aria-hidden="true"></span>';
		echo '<span class="aabc-orb aabc-bell__orb" aria-hidden="true">' . self::icon( $icon ) . '<span class="aabc-bell__ping"></span></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<div class="aabc-bell__body"><p class="aabc-bell__eyebrow"><span class="aabc-pulse__dot" aria-hidden="true"></span><span>' . esc_html( $eyebrow ) . '</span></p><strong class="aabc-bell__title" id="aabc-bell-title">' . esc_html( $title ) . '</strong>';
		if ( '' !== $text ) {
			echo '<p class="aabc-bell__text">' . esc_html( $text ) . '</p>';
		}
		echo '</div><div class="aabc-bell__actions">';
		$seen = array( 'data-aabc-notice-open' => $sig );
		if ( $ticket ) {
			echo self::lqbtn( __( 'View the ticket', 'antiadblockcore' ), 'messages', array( 'href' => $ticket['open'], 'external' => true, 'on' => true, 'tone' => $tone, 'class' => 'aabc-lqbtn--lg', 'attrs' => $seen ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		} elseif ( $single ) {
			echo self::lqbtn( __( 'View notification', 'antiadblockcore' ), 'bell', array( 'href' => $first['open'], 'external' => true, 'on' => true, 'tone' => $tone, 'class' => 'aabc-lqbtn--lg', 'attrs' => $seen ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		}
		if ( ! $single && '' !== $all ) {
			// Alone (several, no ticket) it is the lit button; next to "View the ticket", the quiet one.
			echo self::lqbtn( __( 'View notifications', 'antiadblockcore' ), 'bell', $ticket ? array( 'href' => $all, 'external' => true, 'tone' => 'steel', 'class' => 'aabc-lqbtn--lg', 'attrs' => $seen ) : array( 'href' => $all, 'external' => true, 'on' => true, 'tone' => $tone, 'class' => 'aabc-lqbtn--lg', 'attrs' => $seen ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		}
		echo '</div></section>';
	}

	/**
	 * Configuration, on top while the site is on third-party delivery: it is the less effective method; for maximum
	 * detection, first-party. The button scrolls to the First-party option of Delivery mode and lights it.
	 */
	private function third_party_notice() {
		echo '<div class="aabc-notice aabc-notice--third aabc-tone--warning" role="note"><span class="aabc-ags__glow" aria-hidden="true"></span><span class="aabc-ags__line" aria-hidden="true"></span><span class="aabc-tile">' . self::icon( 'globe' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<div class="aabc-notice__body"><strong>' . esc_html__( 'You are on third-party delivery', 'antiadblockcore' ) . '</strong>';
		echo '<p>' . esc_html__( 'It is the least effective method: the script loads from antiadblockcore.com, a domain ad blockers can recognise and block. For maximum detection, switch to first-party.', 'antiadblockcore' ) . '</p></div>';
		echo self::lqbtn( __( 'Go to Delivery settings', 'antiadblockcore' ), 'radio', array( 'on' => true, 'tone' => 'warning', 'attrs' => array( 'data-aabc-goto' => 'aabc-delivery-fp' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		echo '</div>';
	}

	/** Protection: the switch in the bar, and what it does. */
	private function section_protection( $settings ) {
		$on     = 'off' !== $settings['mode'];
		$manual = 'manual' === ( $on ? $settings['mode'] : ( isset( $settings['mode_before_off'] ) ? $settings['mode_before_off'] : 'auto' ) );
		$switch = '<label class="aabc-switch"><input type="checkbox" role="switch" data-aabc-switch="protection"' . checked( $on, true, false ) . ' aria-label="' . esc_attr__( 'Ad block protection', 'antiadblockcore' ) . '"><span class="aabc-switch__track" aria-hidden="true"><span class="aabc-switch__knob"></span></span><span class="aabc-switch__label">' . ( $on ? esc_html__( 'On', 'antiadblockcore' ) : esc_html__( 'Off', 'antiadblockcore' ) ) . '</span></label>';
		self::ags_open( 'aabc-protection', 'shield', __( 'Configuration', 'antiadblockcore' ), __( 'Ad block protection', 'antiadblockcore' ), $on ? 'success' : 'warning', $switch );
		echo '<p class="aabc-desc">' . esc_html__( 'Loads the script on every page of this WordPress except the ones excluded in the settings.', 'antiadblockcore' ) . '</p>';
		if ( ! $on ) {
			echo '<div class="aabc-group aabc-tone--warning" data-notice><p>' . esc_html__( 'Protection is off: the script is not inserted and visitors see no notice. The site stays connected and in your account.', 'antiadblockcore' ) . '</p></div>';
		} elseif ( $manual ) {
			echo '<div class="aabc-group aabc-tone--steel" data-notice><p>' . esc_html__( 'Manual insertion: this WordPress does not insert the script by itself. The code pasted in your template is the only one running.', 'antiadblockcore' ) . '</p></div>';
		}
		if ( $on && ! $manual && ! empty( $settings['skip_logged_in'] ) ) {
			$this->logged_in_tip();
		}
		self::ags_close();
	}

	/** Reminder: with the default settings, a logged-in user who can edit posts never sees the script. */
	private function logged_in_tip() {
		echo '<div class="aabc-group aabc-tone--ember aabc-tip" data-notice role="note"><span class="aabc-tile">' . self::icon( 'eye-off' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<p class="aabc-tip__body">' . esc_html__( 'By default the anti-adblock script is not shown to users logged in to your site. You can change it in Settings.', 'antiadblockcore' ) . '</p>';
		echo self::lqbtn( __( 'Change it in Settings', 'antiadblockcore' ), 'sliders', array( 'attrs' => array( 'data-aabc-goto' => 'aabc-skip-logged-in' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		echo '</div>';
	}

	/** Installation check: the button in the bar and the pages as glass rows. */
	private function section_check( $settings, $state ) {
		$check  = isset( $state['page_check'] ) && is_array( $state['page_check'] ) ? $state['page_check'] : null;
		$button = self::lqbtn( __( 'Check pages', 'antiadblockcore' ), 'list-checks', array( 'on' => true, 'attrs' => array( 'data-aabc-action' => 'pagecheck', 'data-aabc-busy' => __( 'Checking…', 'antiadblockcore' ) ) ) );
		self::ags_open( 'aabc-check', 'list-checks', __( 'Configuration', 'antiadblockcore' ), __( 'Installation check', 'antiadblockcore' ), 'ember', $button );
		echo '<p class="aabc-desc">' . esc_html__( 'Check pages looks at whether the script is installed correctly on your latest posts and pages, as an anonymous visitor sees them.', 'antiadblockcore' ) . '</p>';
		if ( $check && ! empty( $check['rows'] ) ) {
			$counts   = isset( $check['counts'] ) && is_array( $check['counts'] ) ? $check['counts'] : array();
			$included = 0;
			foreach ( array( 'present', 'missing', 'old', 'error' ) as $k ) {
				$included += isset( $counts[ $k ] ) ? (int) $counts[ $k ] : 0;
			}
			$this->check_summary( $check );
			echo '<ul class="aabc-rows">';
			foreach ( $check['rows'] as $row ) {
				list( $label, $class ) = $this->check_result_label( isset( $row['result'] ) ? $row['result'] : 'error', isset( $row['status'] ) ? (int) $row['status'] : 0 );
				$title = ! empty( $row['label'] ) ? $row['label'] : ( untrailingslashit( $row['url'] ) === untrailingslashit( home_url( '/' ) ) ? __( 'Home page', 'antiadblockcore' ) : $row['url'] );
				$path  = wp_parse_url( $row['url'], PHP_URL_PATH );
				echo '<li><a class="aabc-row aabc-tone--' . esc_attr( 'muted' === $class ? 'steel' : $class ) . '" href="' . esc_url( $row['url'] ) . '" target="_blank" rel="noopener"><span class="aabc-row__main"><strong>' . esc_html( $title ) . '</strong><span>' . esc_html( $path ? $path : '/' ) . '</span></span>' . self::mark( $class, $label, self::check_result_icon( isset( $row['result'] ) ? $row['result'] : 'error' ) ) . '</a></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- mark() escapes.
			}
			echo '</ul>';
			if ( empty( $check['ok'] ) ) {
				echo '<p class="aabc-desc aabc-desc--after">' . esc_html__( 'Missing or old address: purge your page cache and check again. Still missing? Your theme or builder may not let the plugin in: use "Not seeing the script?" at the bottom of this page.', 'antiadblockcore' ) . '</p>';
			}
		}
		self::ags_close();
	}

	/**
	 * Head of the installation check: one segment per page checked (lit in ember when the script is there, in the order
	 * of the rows below), the count as n/N and, on the right, when the last check ran.
	 */
	private function check_summary( $check ) {
		// Bar and count from the same rows, so they never disagree.
		$segs = array();
		foreach ( $check['rows'] as $row ) {
			$r = isset( $row['result'] ) ? $row['result'] : 'error';
			if ( in_array( $r, array( 'present', 'missing', 'old', 'error' ), true ) ) {
				$segs[] = 'present' === $r;
			}
		}
		$included = count( $segs );
		$present  = count( array_filter( $segs ) );
		$ok       = ! empty( $check['ok'] );
		echo '<div class="aabc-check__sum">';
		if ( $included > 0 ) {
			$this->check_meter( $segs, $present, $included );
		}
		if ( ! empty( $check['at'] ) ) {
			$at = (int) $check['at'];
			echo '<span class="aabc-check__when" title="' . esc_attr( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at ) ) . '">' . self::mark( $ok ? 'success' : 'steel', __( 'Last check', 'antiadblockcore' ), $ok ? 'check' : 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- mark() escapes.
			/* translators: %s: human time diff, such as "2 hours" */
			echo '<span class="aabc-check__ago">' . esc_html( sprintf( __( '%s ago', 'antiadblockcore' ), human_time_diff( $at ) ) ) . '</span></span>';
		}
		echo '</div>';
	}

	/** The pages meter: one segment per page checked (lit in ember with the script), n/N and its label. */
	private function check_meter( $segs, $present, $included ) {
		$label = sprintf(
			/* translators: 1: pages with the script, 2: pages checked */
			_n( '%1$s of %2$s page has the script', '%1$s of %2$s pages have the script', $included, 'antiadblockcore' ),
			number_format_i18n( $present ),
			number_format_i18n( $included )
		);
		echo '<div class="aabc-meter" role="meter" aria-valuemin="0" aria-valuemax="' . esc_attr( (string) $included ) . '" aria-valuenow="' . esc_attr( (string) $present ) . '" aria-label="' . esc_attr( $label ) . '">';
		if ( count( $segs ) <= 10 ) {
			echo '<span class="aabc-meter__segs" aria-hidden="true">';
			foreach ( $segs as $i => $on ) {
				echo '<span class="aabc-meter__seg' . ( $on ? ' is-on" style="animation-delay:' . (int) ( $i * 90 ) . 'ms' : '' ) . '"></span>';
			}
			echo '</span>';
		} else {
			echo '<span class="aabc-meter__track" aria-hidden="true"><span class="aabc-meter__fill" style="width:' . esc_attr( self::bar_width( $included ? $present / $included : 0 ) ) . '"></span></span>';
		}
		echo '<span class="aabc-meter__count aabc-mono" aria-hidden="true"><b>' . esc_html( number_format_i18n( $present ) ) . '</b><span>/' . esc_html( number_format_i18n( $included ) ) . '</span></span>';
		echo '<span class="aabc-meter__label">' . esc_html( _n( 'page with the script', 'pages with the script', $included, 'antiadblockcore' ) ) . '</span>';
		echo '</div>';
	}

	/** Icon of a page check result, for its mark. */
	private static function check_result_icon( $result ) {
		$icons = array(
			'present'      => 'check',
			'missing'      => 'alert',
			'old'          => 'refresh',
			'excluded'     => 'eye-off',
			'excluded_tag' => 'alert',
		);
		return isset( $icons[ $result ] ) ? $icons[ $result ] : 'help';
	}

	/**
	 * A result as the house mark: a small glass square with the icon in the tone (a tick when it is fine) and the text
	 * in mono capitals. Not a pill: the square carries the tone, the text stays plain.
	 */
	private static function mark( $tone, $label, $icon ) {
		return '<span class="aabc-mark aabc-tone--' . esc_attr( 'muted' === $tone ? 'steel' : $tone ) . '"><span class="aabc-mark__box">' . self::icon( $icon ) . '</span><span class="aabc-mark__text">' . esc_html( $label ) . '</span></span>';
	}

	/**
	 * Delivery mode, as the dashboard's DeliveryCard: First-party, lit when in use. Third-party is legacy and is never
	 * offered: a site still on it gets a note and the switch to first-party.
	 */
	private function section_delivery( $d, $links ) {
		$can_switch = AABC_Connector::instance()->server_supports( 'delivery-switch' );
		$current    = 'FIRST_PARTY' === $d['mode'];
		$guide      = self::lqbtn( __( 'Guide', 'antiadblockcore' ), 'book', array( 'href' => self::guide_url( $links ), 'external' => true, 'tone' => 'steel' ) );
		self::ags_open( 'aabc-delivery', $current ? 'radio' : 'globe', __( 'Configuration', 'antiadblockcore' ), __( 'Delivery mode', 'antiadblockcore' ), $current ? 'success' : 'warning', self::delivery_chapa( $d, true ) . $guide );
		if ( ! $current ) {
			echo '<p class="aabc-note aabc-note--warn">' . esc_html__( 'This site uses legacy third-party delivery: the script loads from antiadblockcore.com, a domain ad blockers can target. Switch to first-party to serve it from your own domain.', 'antiadblockcore' ) . '</p>';
		}
		echo '<div class="aabc-options">';
		$this->delivery_option( $current, $can_switch );
		echo '</div>';
		if ( ! $current && ! $can_switch && ! empty( $links['settings'] ) ) {
			echo '<p class="aabc-desc aabc-desc--after">' . esc_html__( 'To change the delivery mode, open the site settings in the dashboard.', 'antiadblockcore' ) . '</p>';
			echo self::lqbtn( __( 'Site settings', 'antiadblockcore' ), 'sliders', array( 'href' => $links['settings'], 'external' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		}
		self::ags_close();
	}

	/**
	 * Whether this site can be served through its own domain with Maximum detection although it cannot have a
	 * subdomain (1.2.6): the service says so in the "max" block of the status read. Only once the domain is verified:
	 * the "Protection level" section is not shown before.
	 */
	private static function max_offered() {
		$c   = AABC_Connector::instance();
		$max = $c->max_view();
		return $c->is_verified() && is_array( $max ) && ! empty( $max['domainOnly'] ) && ( ! empty( $max['eligible'] ) || ( isset( $max['mode'] ) && 'full' === $max['mode'] ) );
	}

	/**
	 * The First-party option: lit in the panel's ember when in use; otherwise (legacy third-party site) with the switch.
	 * It is the target of "Go to Delivery settings" (third_party_notice()).
	 */
	private function delivery_option( $current, $can_switch ) {
		echo '<div id="aabc-delivery-fp" class="aabc-group aabc-option aabc-target aabc-tone--' . ( $current ? 'ember is-lit' : 'steel' ) . '"' . ( $current ? ' aria-current="true"' : '' ) . '>';
		echo '<div class="aabc-option__head">' . self::icon( 'radio' ) . '<strong>' . esc_html__( 'First-party', 'antiadblockcore' ) . '</strong>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo self::recommended_chapa(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chapa() escapes.
		if ( $current ) {
			echo '<span class="aabc-option__now">' . self::onoff( true, __( 'In use', 'antiadblockcore' ), 'ember' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- onoff() escapes.
		}
		$site = AABC_Connector::instance()->site();
		$dlv  = AABC_Connector::delivery_of( $site );
		if ( $dlv['domain_only'] ) {
			$lead = __( 'The script loads through your own domain with Maximum detection, so it stays first-party for ad blockers. No DNS record needed.', 'antiadblockcore' );
		} elseif ( $dlv['blocked'] && self::max_offered() ) {
			$lead = __( 'This domain cannot have a first-party subdomain. With Maximum detection the script loads through your own domain instead, so it stays first-party for ad blockers.', 'antiadblockcore' );
		} else {
			$lead = __( 'The script loads from a subdomain of your site, so it stays first-party for ad blockers. Needs one DNS record.', 'antiadblockcore' );
		}
		echo '</div><p>' . esc_html( $lead ) . '</p>';
		if ( ! $current && $can_switch ) {
			echo self::lqbtn( __( 'Switch to first-party', 'antiadblockcore' ), 'radio', array( 'on' => true, 'tone' => 'success', 'attrs' => array( 'data-aabc-action' => 'delivery', 'data-aabc-body' => wp_json_encode( array( 'mode' => 'FIRST_PARTY' ) ), 'data-aabc-confirm' => __( 'Switch to first-party? The plugin shows you the DNS record to create. The third-party tag keeps serving until the record is active.', 'antiadblockcore' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		}
		echo '</div>';
	}

	/**
	 * Protection level: Standard (the subdomain) or Maximum detection (a second way in through the site's own domain,
	 * served by this plugin: AABC_Max). As Delivery mode: the two options as glass groups, the one in use lit.
	 *
	 * @param array $site  Site snapshot.
	 * @param array $max   AABC_Connector::max_view().
	 * @param array $links Service links.
	 */
	private function section_max( $site, $max, $links ) {
		$mode     = isset( $max['mode'] ) && in_array( $max['mode'], array( 'full', 'basic' ), true ) ? $max['mode'] : null;
		$stack    = isset( $max['stack'] ) && is_string( $max['stack'] ) ? $max['stack'] : '';
		$error    = ! empty( $max['error'] ) && is_string( $max['error'] ) ? sanitize_key( $max['error'] ) : '';
		$blocked  = ! empty( $max['blocked'] ) && is_string( $max['blocked'] ) ? sanitize_key( $max['blocked'] ) : '';
		$eligible = ! empty( $max['eligible'] );
		$seen     = ! empty( $max['firstSeenAt'] ) ? strtotime( (string) $max['firstSeenAt'] ) : 0;
		$checked  = ! empty( $max['checkedAt'] ) ? strtotime( (string) $max['checkedAt'] ) : 0;
		$domain   = isset( $site['domain'] ) ? (string) $site['domain'] : '';
		// WordPress in a subfolder: the daily addresses go at the root of the domain, which is not WordPress.
		if ( '' === $blocked && AABC_Connector::is_subdirectory_install() && 'full' !== $mode ) {
			$blocked  = 'wp_subdir';
			$eligible = false;
		}

		// 1.2.6: the domain cannot have a subdomain, so Standard does not exist for it: Maximum detection is its delivery.
		$domain_only = ! empty( $max['domainOnly'] );

		// Set up with a file from the dashboard (another technology): read only here.
		$other = in_array( $stack, array( 'php', 'next' ), true ) && null !== $mode;
		$on    = 'wp' === $stack && 'full' === $mode && '' === $error;
		// Set up by this plugin (or tried) and the last check did not pass.
		$failed = ! $other && ! $on && '' !== $error && ( null !== $mode || null !== AABC_Max::config() );
		$lit    = $on || $other;
		$tone   = $failed ? 'warning' : ( $lit ? 'success' : 'ember' );

		self::ags_open( 'aabc-max', 'gauge', __( 'Configuration', 'antiadblockcore' ), __( 'Protection level', 'antiadblockcore' ), $tone );
		$settings = AABC_Connector::instance()->settings();
		if ( $on && 'manual' === $settings['mode'] ) {
			// The pasted tag does not update by itself.
			echo '<p class="aabc-hint aabc-hint--warn">' . esc_html( $domain_only ? __( 'You paste the tag by hand: copy it from "Not seeing the script?" below. It loads the script through your domain.', 'antiadblockcore' ) : __( 'You paste the tag by hand: copy it again from "Not seeing the script?" below. It now carries the fallback through your domain.', 'antiadblockcore' ) ) . '</p>';
		}
		echo '<div class="aabc-options">';

		// Default. Not in use (and not on offer) on a domain that cannot have a subdomain.
		$std = ! $lit && ! $domain_only;
		echo '<div class="aabc-group aabc-option aabc-tone--' . ( $std ? 'ember is-lit' : 'steel' ) . '"' . ( $std ? ' aria-current="true"' : '' ) . '>';
		echo '<div class="aabc-option__head">' . self::icon( 'radio' ) . '<strong>' . esc_html__( 'Standard', 'antiadblockcore' ) . '</strong>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		if ( $std ) {
			echo '<span class="aabc-option__now">' . self::onoff( true, __( 'In use', 'antiadblockcore' ), 'ember' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- onoff() escapes.
		}
		echo '</div><p>' . esc_html( $domain_only ? __( 'Not available for this domain: it cannot have a first-party subdomain.', 'antiadblockcore' ) : __( 'The script loads from your subdomain.', 'antiadblockcore' ) ) . '</p></div>';

		// Maximum detection.
		echo '<div id="aabc-max-option" class="aabc-group aabc-option aabc-tone--' . ( $failed ? 'warning' : ( $lit ? 'ember is-lit' : 'steel' ) ) . '"' . ( $lit ? ' aria-current="true"' : '' ) . '>';
		echo '<div class="aabc-option__head">' . self::icon( 'layers' ) . '<strong>' . esc_html__( 'Maximum detection', 'antiadblockcore' ) . '</strong>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		if ( ! $lit ) {
			echo self::recommended_chapa(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chapa() escapes.
		} else {
			echo '<span class="aabc-option__now">' . self::onoff( true, __( 'In use', 'antiadblockcore' ), 'ember' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- onoff() escapes.
		}
		echo '</div><p>' . esc_html(
			sprintf(
				$domain_only
					/* translators: %s: the site's domain, such as example.com */
					? __( 'The script loads through %s, your own domain, with no subdomain and no DNS record.', 'antiadblockcore' )
					/* translators: %s: the site's domain, such as example.com */
					: __( 'Adds a second way in through your own domain: when a visitor cannot reach your subdomain, the script loads through %s instead.', 'antiadblockcore' ),
				$domain
			)
		);
		if ( ! $other ) {
			echo ' ' . esc_html__( 'Nothing to upload: the plugin handles it.', 'antiadblockcore' );
		}
		echo '</p>';

		$busy_on    = __( 'Turning on… up to a minute', 'antiadblockcore' );
		$busy_check = __( 'Checking from outside… up to a minute', 'antiadblockcore' );
		$check_btn  = self::lqbtn( __( 'Check again', 'antiadblockcore' ), 'refresh', array( 'tone' => $failed ? 'warning' : 'steel', 'on' => $failed, 'attrs' => array( 'data-aabc-action' => 'max', 'data-aabc-body' => wp_json_encode( array( 'action' => 'check' ) ), 'data-aabc-busy' => $busy_check ) ) );
		$off_btn    = $domain_only
			? self::lqbtn( __( 'Turn off', 'antiadblockcore' ), 'power', array( 'tone' => 'steel', 'attrs' => array( 'data-aabc-action' => 'max', 'data-aabc-body' => wp_json_encode( array( 'action' => 'disable' ) ), 'data-aabc-confirm' => __( 'Turn off Maximum detection? It is the only way this domain can load the script: detection stops on this site until you turn it on again.', 'antiadblockcore' ) ) ) )
			: self::lqbtn( __( 'Back to Standard', 'antiadblockcore' ), 'undo', array( 'tone' => 'steel', 'attrs' => array( 'data-aabc-action' => 'max', 'data-aabc-body' => wp_json_encode( array( 'action' => 'disable' ) ), 'data-aabc-confirm' => __( 'Go back to Standard? The script keeps loading from your subdomain, without the second way in through your own domain.', 'antiadblockcore' ) ) ) );
		$wait_hint  = '<p class="aabc-hint">' . esc_html__( 'It takes up to a minute: we check from outside that it works.', 'antiadblockcore' ) . '</p>';

		if ( $other ) {
			echo '<p class="aabc-note">' . esc_html__( 'Maximum detection is set up for this site with a file from the dashboard, but the tag this plugin inserts does not use it. To have it here, with no file: go back to Standard in the dashboard, then turn it on in this section.', 'antiadblockcore' ) . '</p>';
			if ( ! empty( $links['settings'] ) ) {
				echo self::lqbtn( __( 'Site settings', 'antiadblockcore' ), 'sliders', array( 'href' => $links['settings'], 'external' => true, 'tone' => 'steel' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
			}
		} elseif ( $on ) {
			echo '<div class="aabc-option__state">' . self::onoff( true, __( 'Active', 'antiadblockcore' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- onoff() escapes.
			$state = $seen
				? self::mark( 'success', __( 'First visit received', 'antiadblockcore' ), 'check' )
				: self::pulse( 'warning', __( 'Waiting for the first visit through your domain', 'antiadblockcore' ), true );
			echo $state; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- mark() and pulse() escape.
			echo '</div>';
			if ( '' !== $blocked ) {
				echo '<p class="aabc-note aabc-note--warn">' . esc_html( self::max_error_text( $blocked ) ) . '</p>';
			}
			echo '<div class="aabc-option__actions">' . $check_btn . $off_btn . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
			$this->max_checked_hint( $checked );
		} elseif ( $failed ) {
			echo '<p class="aabc-warn">' . esc_html( self::max_error_text( $error ) ) . '</p>';
			if ( 'wp_static' === $error ) {
				$this->max_nginx_box();
			}
			echo '<div class="aabc-option__actions">' . $check_btn . $off_btn . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
			echo $wait_hint; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			$this->max_checked_hint( $checked );
		} elseif ( '' !== $blocked ) {
			echo '<p class="aabc-note' . ( 'custom_setup' === $blocked ? '' : ' aabc-note--warn' ) . '">' . esc_html( self::max_error_text( $blocked ) ) . '</p>';
		} elseif ( $eligible ) {
			if ( '' !== $error ) {
				// A first attempt that did not pass (nothing stored here): explain it, the button tries again.
				echo '<p class="aabc-warn">' . esc_html( self::max_error_text( $error ) ) . '</p>';
				if ( 'wp_static' === $error ) {
					$this->max_nginx_box();
				}
			}
			echo self::lqbtn( __( 'Turn on Maximum detection', 'antiadblockcore' ), 'layers', array( 'on' => true, 'tone' => 'success', 'attrs' => array( 'data-aabc-action' => 'max', 'data-aabc-body' => wp_json_encode( array( 'action' => 'enable' ) ), 'data-aabc-busy' => $busy_on ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
			echo $wait_hint; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		} else {
			echo '<p class="aabc-note">' . esc_html__( 'Maximum detection is not available for this site right now.', 'antiadblockcore' ) . '</p>';
		}
		echo '</div>';

		echo '</div>';
		self::ags_close();
	}

	/** "Last check 5 minutes ago" under the Maximum detection buttons. */
	private function max_checked_hint( $checked ) {
		if ( $checked ) {
			/* translators: %s: human time diff, such as "5 minutes" */
			echo '<p class="aabc-hint">' . esc_html( sprintf( __( 'Last check %s ago.', 'antiadblockcore' ), human_time_diff( $checked ) ) ) . '</p>';
		}
	}

	/** The Nginx block to add (error wp_static), in the same code box as the manual code, with copy. */
	private function max_nginx_box() {
		$block = AABC_Max::nginx_block();
		echo '<div class="aabc-group aabc-tone--steel aabc-codebox aabc-codebox--max">';
		echo '<div class="aabc-codebox__head"><div class="aabc-codebox__title"><span class="aabc-label">' . esc_html__( 'Nginx: add inside the server block of this site, before the rule for static files', 'antiadblockcore' ) . '</span></div>';
		echo self::lqbtn( __( 'Copy code', 'antiadblockcore' ), 'copy', array( 'on' => true, 'attrs' => array( 'data-aabc-copy' => $block ) ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		echo '<pre class="aabc-field aabc-pre"><code>' . esc_html( $block ) . '</code></pre>';
		echo '</div>';
	}

	/** Insertion, who it runs for and the pages it skips, as the dashboard's glass form. */
	private function section_settings( $settings, $d, $verified ) {
		$insertion = 'off' === $settings['mode'] ? ( isset( $settings['mode_before_off'] ) && 'manual' === $settings['mode_before_off'] ? 'manual' : 'auto' ) : $settings['mode'];
		self::ags_open( 'aabc-settings', 'sliders', __( 'Configuration', 'antiadblockcore' ), __( 'Settings', 'antiadblockcore' ) );
		echo '<form data-aabc-form="settings" class="aabc-form">';
		$modes = array(
			'auto'   => array( __( 'Automatic (recommended)', 'antiadblockcore' ), __( 'The plugin inserts the script on every page, whatever your theme.', 'antiadblockcore' ) ),
			'manual' => array( __( 'Manual', 'antiadblockcore' ), __( 'You paste the code yourself into the pages or the template where you want it, and the plugin does not insert it, so it never loads twice.', 'antiadblockcore' ) ),
		);
		echo '<fieldset class="aabc-fieldset"><legend class="aabc-label">' . esc_html__( 'Insertion', 'antiadblockcore' ) . '</legend><div class="aabc-choices">';
		foreach ( $modes as $value => $t ) {
			echo '<label class="aabc-group aabc-choice"><input type="radio" name="insertion" value="' . esc_attr( $value ) . '"' . checked( $insertion, $value, false ) . '><span class="aabc-choice__body"><strong>' . esc_html( $t[0] ) . '</strong><span>' . esc_html( $t[1] ) . '</span></span></label>';
		}
		echo '</div>';
		// Manual: the code to paste, right under the choice (shown and hidden as the choice changes).
		echo '<div id="aabc-manual-code" class="aabc-manual-code"' . ( 'manual' === $insertion ? '' : ' hidden' ) . '>';
		$this->code_box( $d, $verified, 'manual' );
		echo '</div></fieldset>';
		echo '<div class="aabc-fieldset"><span class="aabc-label">' . esc_html__( 'Logged-in users', 'antiadblockcore' ) . '</span>';
		echo '<label id="aabc-skip-logged-in" class="aabc-group aabc-choice aabc-target"><input type="checkbox" name="skip_logged_in" value="1"' . checked( ! empty( $settings['skip_logged_in'] ), true, false ) . '><span class="aabc-choice__body"><strong>' . esc_html__( 'Do not run for logged-in users who can edit posts', 'antiadblockcore' ) . '</strong><span>' . esc_html__( 'Keeps the notice away from your team while they work and their visits out of the stats.', 'antiadblockcore' ) . '</span></span></label></div>';
		echo '<div class="aabc-fieldset"><label class="aabc-label" for="aabc-excluded">' . esc_html__( 'Do not run on these pages', 'antiadblockcore' ) . '</label>';
		echo '<textarea id="aabc-excluded" name="excluded" rows="4" class="aabc-field" placeholder="/checkout/&#10;privacy-policy">' . esc_textarea( implode( "\n", $settings['excluded'] ) ) . '</textarea>';
		echo '<p class="aabc-hint">' . esc_html__( 'One per line: a path prefix such as /checkout/ or a page slug such as privacy-policy. AMP pages and feeds are always skipped.', 'antiadblockcore' ) . '</p></div>';
		echo '<div class="aabc-form__save">' . self::lqbtn( __( 'Save settings', 'antiadblockcore' ), 'check', array( 'on' => true, 'submit' => true ) ) . '<span class="aabc-saved" hidden>' . self::onoff( true, __( 'Saved.', 'antiadblockcore' ) ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() and onoff() escape.
		echo '</form>';
		echo '<p class="aabc-hint aabc-hint--block">' . esc_html__( 'Caching plugins: the script is excluded from the JavaScript optimization (minification, deferral or delay) of WP Rocket, LiteSpeed Cache, Autoptimize, SiteGround Optimizer, Perfmatters, Flying Press and W3 Total Cache. When you connect, disconnect or save, or when the script address changes, the plugin purges the page cache of WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, SiteGround Optimizer and WP Engine. With any other cache, such as Flying Press or a CDN, purge it yourself after changes.', 'antiadblockcore' ) . '</p>';
		self::ags_close();
	}

	/**
	 * The code to paste by hand, for the delivery mode in use: the first-party tag once the subdomain is active and the
	 * domain verified, the third-party tag otherwise; and, while there is nothing that would load yet, what is missing.
	 *
	 * @param array  $d        delivery_of().
	 * @param bool   $verified Domain verified.
	 * @param string $variant  'manual' (under the Manual choice) or 'help' ("Not seeing the script?").
	 */
	private function code_box( $d, $verified, $variant ) {
		$tag = AABC_Frontend::manual_tag();
		if ( '' === $tag ) {
			if ( $d['fp_pending'] ) {
				if ( 'expired' === $d['error'] ) {
					$title = __( 'The first-party subdomain expired', 'antiadblockcore' );
					$body  = __( 'The DNS record was not created in time and the subdomain was released. Reserve it again in "Finish first-party delivery" at the top of this tab, create the CNAME record and the first-party code appears here.', 'antiadblockcore' );
				} elseif ( $d['blocked'] && self::max_offered() ) {
					$title = __( 'Turn on Maximum detection first', 'antiadblockcore' );
					$body  = __( 'This domain cannot have a first-party subdomain, so the script is served through your own domain with Maximum detection. Turn it on in "Protection level": the code appears here as soon as it is active.', 'antiadblockcore' );
				} elseif ( 'ERROR' === $d['status'] && 'cf_blocked' === $d['error'] ) {
					$title = __( 'This domain cannot use first-party delivery through DNS', 'antiadblockcore' );
					$body  = __( 'Contact support and we will offer you another way.', 'antiadblockcore' );
				} elseif ( 'PENDING_SSL' === $d['status'] ) {
					$title = __( 'Almost there: issuing the certificate', 'antiadblockcore' );
					$body  = __( 'The CNAME record is in place. As soon as the certificate is issued (usually a few minutes) the first-party code appears here.', 'antiadblockcore' );
				} elseif ( $d['retired'] && '' === $d['host'] ) {
					$title = __( 'Connect your domain first', 'antiadblockcore' );
					$body  = __( 'Third-party delivery has ended, so the old code no longer works. Press "Connect your domain" at the top of this tab and create the DNS record it shows: the first-party code appears here once it is active.', 'antiadblockcore' );
				} else {
					$title = __( 'Add the CNAME record first', 'antiadblockcore' );
					$body  = __( 'You chose first-party delivery, but the CNAME record of your subdomain is not active yet, so the script cannot be served from your own domain. Create the record shown in "Finish first-party delivery" at the top of this tab: the first-party code appears here as soon as it is active.', 'antiadblockcore' );
				}
				$extra = $d['keep_third'] ? __( 'Meanwhile the third-party tag keeps serving on its own: you do not need to paste anything yet.', 'antiadblockcore' ) : '';
				$goto  = 'aabc-fp';
				$cta   = __( 'Go to the first-party steps', 'antiadblockcore' );
				if ( $d['blocked'] && self::max_offered() ) {
					$goto = 'aabc-max';
					$cta  = __( 'Go to Protection level', 'antiadblockcore' );
				}
			} else {
				$title = __( 'Your domain is not verified yet', 'antiadblockcore' );
				$body  = __( 'The code is available once AntiAdBlock Core has verified that the domain is yours. The plugin does it for you; you can also check it now.', 'antiadblockcore' );
				$extra = '';
				$goto  = $verified ? '' : 'aabc-verify';
				$cta   = __( 'Go to the domain check', 'antiadblockcore' );
			}
			echo '<div class="aabc-group aabc-tone--warning aabc-codebox aabc-codebox--wait" data-notice><span class="aabc-tile">' . self::icon( 'alert' ) . '</span><div class="aabc-notice__body"><strong>' . esc_html( $title ) . '</strong><p>' . esc_html( $body ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
			if ( '' !== $extra ) {
				echo '<p>' . esc_html( $extra ) . '</p>';
			}
			echo '</div>';
			if ( '' !== $goto ) {
				echo self::lqbtn( $cta, 'radio', array( 'on' => true, 'tone' => 'warning', 'attrs' => array( 'data-aabc-goto' => $goto ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
			}
			echo '</div>';
			return;
		}
		$fp = $d['fp_active'];
		echo '<div class="aabc-group aabc-tone--' . ( $fp ? 'success' : 'steel' ) . ' aabc-codebox">';
		echo '<div class="aabc-codebox__head"><div class="aabc-codebox__title">' . self::delivery_chapa( $d ) . '<span class="aabc-label">' . esc_html( $fp ? __( 'Your first-party code, served from your own domain', 'antiadblockcore' ) : __( 'Your third-party code, served from antiadblockcore.com', 'antiadblockcore' ) ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chapa() escapes.
		echo self::lqbtn( __( 'Copy code', 'antiadblockcore' ), 'copy', array( 'on' => true, 'attrs' => array( 'data-aabc-copy' => $tag ) ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		// Wrapped by CSS (soft wraps, nothing added to the text): what is selected or copied is the tag on one line.
		echo '<pre class="aabc-field aabc-pre aabc-pre--wrap"><code>' . self::code_html( $tag ) . '</code></pre>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- code_html() escapes every piece.
		$src_host = wp_parse_url( AABC_Frontend::script_url(), PHP_URL_HOST );
		if ( $fp && $src_host && false !== strpos( $tag, 'data-fallback=' ) ) {
			echo '<p class="aabc-codebox__from">' . self::icon( 'radio' ) . '<span>' . sprintf( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses(); the rest is escaped here.
				/* translators: 1: first-party host, 2: data-fallback, 3: antiadblockcore.com */
				esc_html__( 'Loads from %1$s, your own subdomain. %2$s is only the backup: if your subdomain does not answer, the script loads from %3$s.', 'antiadblockcore' ),
				'<code class="is-src">' . esc_html( $src_host ) . '</code>',
				'<code>data-fallback</code>',
				'<code>' . esc_html( (string) wp_parse_url( AABC_Api_Client::base(), PHP_URL_HOST ) ) . '</code>'
			) . '</span></p>';
		}
		echo '<ol class="aabc-steps">';
		if ( 'manual' === $variant ) {
			echo '<li>' . esc_html__( 'Paste it inside <head> of the pages or the template where you want the protection, as high as possible.', 'antiadblockcore' ) . '</li>';
			echo '<li>' . esc_html__( 'Save these settings so the plugin stops inserting it by itself and it never loads twice.', 'antiadblockcore' ) . '</li>';
		} else {
			echo '<li>' . esc_html__( 'Paste it inside <head> of your template, as high as possible, so it runs on every page.', 'antiadblockcore' ) . '</li>';
			echo '<li>' . esc_html__( 'Set Insertion to Manual in the settings above, so the script does not load twice.', 'antiadblockcore' ) . '</li>';
		}
		echo '<li>' . esc_html__( 'Purge your page cache and press Check pages.', 'antiadblockcore' ) . '</li>';
		echo '</ol>';
		if ( $d['keep_third'] ) {
			echo '<p class="aabc-hint aabc-hint--warn">' . esc_html__( 'This is the third-party code, which serves while your first-party record is not active yet. When it is, come back here: the first-party code replaces it.', 'antiadblockcore' ) . '</p>';
		}
		echo '<p class="aabc-hint">' . esc_html__( 'If you switch the delivery mode later, the plugin updates its own tag, but not the one you pasted: come back here and replace it.', 'antiadblockcore' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The tag to paste, escaped and coloured as code: tag, attribute names and values in their own spans, the script
	 * address (src) lit. The text is exactly the tag; if it cannot be split safely, it is shown plain.
	 *
	 * @param string $tag Tag from AABC_Frontend::manual_tag().
	 * @return string Escaped HTML.
	 */
	private static function code_html( $tag ) {
		if ( ! preg_match( '/^<script((?:\s+[a-z][a-z0-9-]*(?:="[^"]*")?)*)><\/script>$/', $tag, $m ) ) {
			return esc_html( $tag );
		}
		preg_match_all( '/(\s+)([a-z][a-z0-9-]*)(?:="([^"]*)")?/', $m[1], $attrs, PREG_SET_ORDER );
		$raw  = '<script';
		$html = '<span class="aabc-tk-t">&lt;script</span>';
		foreach ( $attrs as $a ) {
			$raw  .= $a[0];
			$html .= esc_html( $a[1] ) . '<span class="aabc-tk-a">' . esc_html( $a[2] ) . '</span>';
			if ( isset( $a[3] ) ) {
				$cls   = 'src' === $a[2] ? 'aabc-tk-v is-src' : ( 'data-fallback' === $a[2] ? 'aabc-tk-v is-fallback' : 'aabc-tk-v' );
				$html .= '=<span class="' . $cls . '">"' . esc_html( $a[3] ) . '"</span>';
			}
		}
		$raw  .= '></script>';
		$html .= '<span class="aabc-tk-t">&gt;&lt;/script&gt;</span>';
		return $raw === $tag ? $html : esc_html( $tag );
	}

	/** "Not seeing the script?": the code to paste by hand, shown right away, for the delivery mode in use. */
	private function section_manual_code( $site, $d, $verified ) {
		self::ags_open( 'aabc-tag', 'code', __( 'Configuration', 'antiadblockcore' ), __( 'Not seeing the script? Add it to your template by hand', 'antiadblockcore' ), 'steel' );
		echo '<p class="aabc-desc">' . esc_html__( 'Some themes, page builders, headless front ends or external caches keep the plugin from adding it. Paste the code into your template instead.', 'antiadblockcore' ) . '</p>';
		$this->code_box( $d, $verified, 'help' );
		self::ags_close();
	}

	/**
	 * The dashboard's help "?" (components/ui/help-tip.tsx): a small button that opens a glass note with the title in
	 * mono, the explanation and, when given, the action and the guide.
	 */
	private static function help_tip( $label, $text, $action_href = '', $action_label = '', $guide_href = '' ) {
		$out  = '<details class="aabc-help"><summary aria-label="' . esc_attr( $label ) . '">?</summary><div class="aabc-help__pop" role="note"><span class="aabc-ags__glow" aria-hidden="true"></span><span class="aabc-ags__line" aria-hidden="true"></span>';
		$out .= '<p class="aabc-help__h"><span aria-hidden="true"></span>' . esc_html( $label ) . '</p><p class="aabc-help__t">' . esc_html( $text ) . '</p>';
		if ( '' !== $action_href || '' !== $guide_href ) {
			$out .= '<div class="aabc-help__actions">';
			if ( '' !== $action_href ) {
				$out .= self::lqbtn( $action_label, 'sliders', array( 'href' => $action_href, 'external' => true, 'class' => 'aabc-lqbtn--sm' ) );
			}
			if ( '' !== $guide_href ) {
				$out .= self::lqbtn( __( 'Read the guide', 'antiadblockcore' ), 'book', array( 'href' => $guide_href, 'external' => true, 'tone' => 'steel', 'class' => 'aabc-lqbtn--sm' ) );
			}
			$out .= '</div>';
		}
		return $out . '</div></details>';
	}

	/** Statistics: the cards of the publisher panel's overview and, below, its activity chart (detections vs recoveries). */
	private function section_stats( $view, $links ) {
		$s         = isset( $view['site'] ) ? $view['site'] : array();
		$stats     = isset( $view['stats']['site'] ) ? $view['stats']['site'] : array();
		$daily     = isset( $view['stats']['daily'] ) && is_array( $view['stats']['daily'] ) ? $view['stats']['daily'] : array();
		$last_ping = ! empty( $s['lastPingAt'] ) ? strtotime( $s['lastPingAt'] ) : 0;
		$has_data  = false;
		foreach ( $daily as $day ) {
			if ( ! empty( $day['detected'] ) || ! empty( $day['recoveries'] ) || ! empty( $day['requests'] ) ) {
				$has_data = true;
				break;
			}
		}
		$actions = '';
		if ( $has_data ) {
			// The two series as the bar's buttons: they are the legend (GlassActivityPanel).
			$actions .= self::lqbtn( __( 'Detections', 'antiadblockcore' ), 'radar', array( 'on' => true, 'tone' => 'red', 'class' => 'aabc-series', 'attrs' => array( 'data-aabc-series' => 'detected', 'aria-pressed' => 'true' ) ) );
			$actions .= self::lqbtn( __( 'Recoveries', 'antiadblockcore' ), 'shield', array( 'on' => true, 'tone' => 'success', 'class' => 'aabc-series', 'attrs' => array( 'data-aabc-series' => 'recoveries', 'aria-pressed' => 'true' ) ) );
		}
		if ( ! empty( $links['stats'] ) ) {
			$actions .= self::lqbtn( __( 'See all statistics on antiadblockcore.com', 'antiadblockcore' ), 'chart', array( 'href' => $links['stats'], 'external' => true, 'on' => true ) );
		}
		self::ags_open( 'aabc-stats', 'activity', __( 'Statistics', 'antiadblockcore' ), __( 'This month', 'antiadblockcore' ), 'red', $actions );
		echo '<p class="aabc-desc">' . esc_html__( 'Figures for this site since the first day of the month, as in your dashboard.', 'antiadblockcore' ) . '</p>';

		$requests   = isset( $stats['requests'] ) ? (int) $stats['requests'] : 0;
		$detected   = isset( $stats['detected'] ) ? (int) $stats['detected'] : 0;
		$recoveries = isset( $stats['recoveries'] ) ? (int) $stats['recoveries'] : null;
		// The service sends the panel's own figures (>= 1.2.0); an older service, an approximation of them.
		$share = isset( $stats['detectionRate'] ) ? (float) $stats['detectionRate'] : ( $requests > 0 ? $detected / $requests : 0.0 );
		$rate  = isset( $stats['recoveryRate'] ) ? (float) $stats['recoveryRate'] : ( null !== $recoveries && $detected > 0 ? min( 1, $recoveries / $detected ) : null );
		$net   = isset( $stats['netBlocks'] ) ? (int) $stats['netBlocks'] : null;
		$rec_help    = __( 'Recoveries are a conservative, indicative figure. Detecting a recovery is genuinely hard: we can only count the small share of cases we are able to confirm on our side, so the real figure is typically much higher than what you see here. The true measure is the impressions your ad network reports.', 'antiadblockcore' );
		$net_help    = __( 'Visitors whose ad blocking does not come from an extension they installed, but from their network: their DNS provider (AdGuard DNS, Pi-hole, Android Private DNS) or their carrier blocks ad-network domains for the whole device. Most do not even know they have it and cannot switch it off with one click, so these visits rarely turn into recoveries. Their page views still count as detections. From Manage you choose whether they see the blocking notice or can dismiss it and keep browsing.', 'antiadblockcore' );
		$rec_guide   = ! empty( $links['recoveriesGuide'] ) ? $links['recoveriesGuide'] : '';
		$net_guide   = ! empty( $links['netBlocksGuide'] ) ? $links['netBlocksGuide'] : '';
		$net_manage  = ! empty( $links['netBlockers'] ) ? $links['netBlockers'] : ( ! empty( $links['settings'] ) ? $links['settings'] : '' );

		echo '<div class="aabc-povs aabc-povs--5">';
		// AdBlock detections, with its share of the traffic.
		echo '<div class="aabc-pov aabc-tone--red"><div class="aabc-pov__top">' . self::icon( 'scan-eye' ) . '<span class="aabc-pov__l">' . esc_html__( 'AdBlock detections', 'antiadblockcore' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<div class="aabc-pov__v">' . esc_html( number_format_i18n( $detected ) ) . '</div>';
		echo '<div class="aabc-pov__extra aabc-share"><span class="aabc-share__row"><b>' . esc_html( self::usage_pct( $share ) ) . '</b><span>' . esc_html__( 'of traffic', 'antiadblockcore' ) . '</span></span><span class="aabc-share__bar" aria-hidden="true"><span style="width:' . esc_attr( self::bar_width( min( 1.0, $share ) ) ) . '"></span></span></div>';
		echo '<span class="aabc-pov__glow" aria-hidden="true"></span></div>';
		// Recoveries, with its help.
		echo '<div class="aabc-pov aabc-tone--success aabc-pov--pop"><div class="aabc-pov__top">' . self::icon( 'undo' ) . '<span class="aabc-pov__l">' . esc_html__( 'Recoveries', 'antiadblockcore' ) . '</span>' . self::help_tip( __( 'Recoveries', 'antiadblockcore' ), $rec_help, '', '', $rec_guide ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() and help_tip() escape.
		echo '<div class="aabc-pov__v">' . ( null !== $recoveries ? esc_html( number_format_i18n( $recoveries ) ) : '–' ) . '</div><span class="aabc-pov__glow" aria-hidden="true"></span></div>';
		// Recovery rate, with the same help: it is estimated too.
		echo '<div class="aabc-pov aabc-tone--ember aabc-pov--pop"><div class="aabc-pov__top">' . self::icon( 'percent' ) . '<span class="aabc-pov__l">' . esc_html__( 'Recovery', 'antiadblockcore' ) . '</span>' . self::help_tip( __( 'Recovery', 'antiadblockcore' ), $rec_help, '', '', $rec_guide ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() and help_tip() escape.
		echo '<div class="aabc-pov__v">' . ( null !== $rate ? esc_html( self::usage_pct( $rate ) ) : '–' ) . '</div><span class="aabc-pov__glow" aria-hidden="true"></span></div>';
		// Network blocks, with its help and Manage.
		echo '<div class="aabc-pov aabc-tone--ember-deep aabc-pov--pop"><div class="aabc-pov__top">' . self::icon( 'wifi-off' ) . '<span class="aabc-pov__l">' . esc_html__( 'Network blocks', 'antiadblockcore' ) . '</span>' . self::help_tip( __( 'Network blocks', 'antiadblockcore' ), $net_help, $net_manage, __( 'Manage', 'antiadblockcore' ), $net_guide ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() and help_tip() escape.
		echo '<div class="aabc-pov__v">' . ( null !== $net ? esc_html( number_format_i18n( $net ) ) : '–' ) . '</div>';
		echo '<div class="aabc-pov__extra aabc-pov__extra--row"><span class="aabc-pov__sub">' . esc_html__( 'non-convertible', 'antiadblockcore' ) . '</span>';
		if ( '' !== $net_manage ) {
			echo self::lqbtn( __( 'Manage', 'antiadblockcore' ), 'sliders', array( 'href' => $net_manage, 'external' => true, 'tone' => 'steel', 'class' => 'aabc-lqbtn--sm' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		}
		echo '</div><span class="aabc-pov__glow" aria-hidden="true"></span></div>';
		// Last event.
		echo '<div class="aabc-pov aabc-tone--steel"><div class="aabc-pov__top">' . self::icon( 'clock' ) . '<span class="aabc-pov__l">' . esc_html__( 'Last event', 'antiadblockcore' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<div class="aabc-pov__v aabc-pov__v--text">' . ( $last_ping ? esc_html( sprintf( /* translators: %s: human time diff */ __( '%s ago', 'antiadblockcore' ), human_time_diff( $last_ping ) ) ) : '–' ) . '</div><span class="aabc-pov__glow" aria-hidden="true"></span></div>';
		echo '</div>';
		if ( $daily ) {
			$this->activity_chart( $daily, $has_data );
		}
		self::ags_close();
	}

	/**
	 * The dashboard's activity chart (components/admin/aurora-chart.tsx) without a chart library: an SVG with the two
	 * series as monotone curves (detections in the brand red, recoveries in emerald), areas fading down, a blurred halo
	 * under each line, a fine grid and the "today" line. Labels are HTML so they never stretch; the day tooltip and the
	 * series toggles are in admin.js.
	 *
	 * @param array $daily    Days of the month: date (Y-m-d), requests, detected, recoveries.
	 * @param bool  $has_data Whether any day has activity.
	 */
	private function activity_chart( $daily, $has_data ) {
		$w     = 1000;
		$h     = 240;
		$today = gmdate( 'Y-m-d' );
		$utc   = new DateTimeZone( 'UTC' );
		$n     = count( $daily );
		$det   = array();
		$rec   = array();
		$days  = array();
		$max   = 0;
		foreach ( array_values( $daily ) as $i => $d ) {
			$date   = isset( $d['date'] ) ? (string) $d['date'] : '';
			$future = '' !== $date && $date > $today;
			$a      = $future ? null : max( 0, (int) ( isset( $d['detected'] ) ? $d['detected'] : 0 ) );
			$b      = $future ? null : max( 0, (int) ( isset( $d['recoveries'] ) ? $d['recoveries'] : 0 ) );
			$det[]  = $a;
			$rec[]  = $b;
			$max    = max( $max, (int) $a, (int) $b );
			$ts     = strtotime( $date . ' 00:00:00 UTC' );
			$days[] = array(
				'd' => $ts ? wp_date( self::day_month_format(), $ts, $utc ) : $date,
				'a' => $a,
				'b' => $b,
				't' => $date === $today,
			);
		}
		// Y scale: at least 4, rounded up to a "nice" step so the grid reads in round numbers.
		$top  = max( 4, $max );
		$mag  = pow( 10, floor( log10( $top / 4 ) ) );
		$step = $mag * ( $top / 4 / $mag <= 1 ? 1 : ( $top / 4 / $mag <= 2 ? 2 : ( $top / 4 / $mag <= 5 ? 5 : 10 ) ) );
		$top  = $step * 4;
		$x    = static function ( $i ) use ( $n, $w ) {
			return $n > 1 ? round( 8 + $i * ( ( $w - 16 ) / ( $n - 1 ) ), 2 ) : $w / 2;
		};
		$y    = static function ( $v ) use ( $h, $top ) {
			return round( 8 + ( $h - 16 ) * ( 1 - $v / $top ), 2 );
		};

		echo '<div class="aabc-chart' . ( $has_data ? '' : ' is-empty' ) . '" data-aabc-chart="' . esc_attr( wp_json_encode( array( 'days' => $days, 'top' => $top, 'labels' => array( __( 'Detections', 'antiadblockcore' ), __( 'Recoveries', 'antiadblockcore' ) ) ) ) ) . '">';
		echo '<div class="aabc-chart__plot">';
		// Y ticks (HTML).
		echo '<div class="aabc-chart__y" aria-hidden="true">';
		for ( $k = 4; $k >= 0; $k-- ) {
			echo '<span style="top:' . esc_attr( (string) round( ( 8 + ( $h - 16 ) * ( 1 - $k / 4 ) ) / $h * 100, 3 ) ) . '%">' . esc_html( self::short_number( $step * $k ) ) . '</span>';
		}
		echo '</div><div class="aabc-chart__canvas">';
		echo '<svg class="aabc-chart__svg" viewBox="0 0 ' . (int) $w . ' ' . (int) $h . '" preserveAspectRatio="none" role="img" aria-label="' . esc_attr__( 'Detections and recoveries day by day', 'antiadblockcore' ) . '" focusable="false">';
		echo '<defs><linearGradient id="aabc-fd" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="hsl(18 95% 55%)" stop-opacity=".5"></stop><stop offset="60%" stop-color="hsl(0 88% 55%)" stop-opacity=".1"></stop><stop offset="100%" stop-color="hsl(0 88% 55%)" stop-opacity="0"></stop></linearGradient>';
		echo '<linearGradient id="aabc-fr" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="hsl(152 62% 42%)" stop-opacity=".55"></stop><stop offset="100%" stop-color="hsl(152 62% 42%)" stop-opacity="0"></stop></linearGradient>';
		echo '<linearGradient id="aabc-sd" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="hsl(18 95% 55%)"></stop><stop offset="100%" stop-color="hsl(0 88% 55%)"></stop></linearGradient>';
		echo '<linearGradient id="aabc-sr" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="hsl(170 70% 55%)"></stop><stop offset="100%" stop-color="hsl(152 62% 42%)"></stop></linearGradient></defs>';
		// Grid.
		for ( $k = 0; $k <= 4; $k++ ) {
			$gy = round( 8 + ( $h - 16 ) * ( 1 - $k / 4 ), 2 );
			echo '<line class="aabc-chart__grid' . ( 0 === $k ? ' is-base' : '' ) . '" x1="0" x2="' . (int) $w . '" y1="' . esc_attr( (string) $gy ) . '" y2="' . esc_attr( (string) $gy ) . '"></line>';
		}
		if ( $has_data ) {
			foreach ( array( array( 'detected', $det, 'd' ), array( 'recoveries', $rec, 'r' ) ) as $series ) {
				$pts = array();
				foreach ( $series[1] as $i => $v ) {
					if ( null !== $v ) {
						$pts[] = array( $x( $i ), $y( $v ) );
					}
				}
				if ( ! $pts ) {
					continue;
				}
				$line = self::monotone_path( $pts );
				$last = end( $pts );
				$area = $line . ' L' . $last[0] . ' ' . ( $h - 8 ) . ' L' . $pts[0][0] . ' ' . ( $h - 8 ) . ' Z';
				echo '<g class="aabc-chart__series" data-series="' . esc_attr( $series[0] ) . '">';
				echo '<path class="aabc-chart__area" d="' . esc_attr( $area ) . '" fill="url(#aabc-f' . esc_attr( $series[2] ) . ')"></path>';
				echo '<path class="aabc-chart__halo" d="' . esc_attr( $line ) . '" stroke="url(#aabc-s' . esc_attr( $series[2] ) . ')"></path>';
				echo '<path class="aabc-chart__line" d="' . esc_attr( $line ) . '" stroke="url(#aabc-s' . esc_attr( $series[2] ) . ')"></path>';
				echo '</g>';
			}
		}
		echo '</svg>';
		// Today line (not when today is the last day of the month: the series ends there anyway).
		foreach ( $days as $i => $d ) {
			if ( $d['t'] && $i < $n - 1 ) {
				echo '<span class="aabc-chart__today" style="left:' . esc_attr( (string) round( $x( $i ) / $w * 100, 3 ) ) . '%" aria-hidden="true"><span>' . esc_html__( 'today', 'antiadblockcore' ) . '</span></span>';
			}
		}
		if ( ! $has_data ) {
			echo '<p class="aabc-chart__empty">' . esc_html__( 'No data yet.', 'antiadblockcore' ) . '</p>';
		}
		echo '<span class="aabc-chart__cursor" aria-hidden="true" hidden></span><span class="aabc-chart__dot is-d" aria-hidden="true" hidden></span><span class="aabc-chart__dot is-r" aria-hidden="true" hidden></span><div class="aabc-chart__tip" aria-hidden="true" hidden></div>';
		echo '</div></div>';
		// X labels (HTML), about one every five days, first and last always.
		echo '<div class="aabc-chart__x" aria-hidden="true">';
		$every = max( 1, (int) ceil( $n / 7 ) );
		foreach ( $days as $i => $d ) {
			if ( 0 === $i % $every || $i === $n - 1 ) {
				$label = $d['d'];
				echo '<span style="left:' . esc_attr( (string) round( $x( $i ) / $w * 100, 3 ) ) . '%">' . esc_html( $label ) . '</span>';
			}
		}
		echo '</div></div>';
	}

	/** A monotone cubic curve through the points (no overshoot, as recharts' "monotone"), as an SVG path. */
	private static function monotone_path( $p ) {
		$n = count( $p );
		if ( 1 === $n ) {
			return 'M' . $p[0][0] . ' ' . $p[0][1];
		}
		$dx = array();
		$m  = array();
		for ( $i = 0; $i < $n - 1; $i++ ) {
			$dx[ $i ] = $p[ $i + 1 ][0] - $p[ $i ][0];
			$m[ $i ]  = $dx[ $i ] ? ( $p[ $i + 1 ][1] - $p[ $i ][1] ) / $dx[ $i ] : 0;
		}
		$t       = array();
		$t[0]    = $m[0];
		$t[ $n - 1 ] = $m[ $n - 2 ];
		for ( $i = 1; $i < $n - 1; $i++ ) {
			$t[ $i ] = $m[ $i - 1 ] * $m[ $i ] <= 0 ? 0 : 3 * ( $dx[ $i - 1 ] + $dx[ $i ] ) / ( ( 2 * $dx[ $i ] + $dx[ $i - 1 ] ) / $m[ $i - 1 ] + ( $dx[ $i ] + 2 * $dx[ $i - 1 ] ) / $m[ $i ] );
		}
		$d = 'M' . $p[0][0] . ' ' . $p[0][1];
		for ( $i = 0; $i < $n - 1; $i++ ) {
			$h  = $dx[ $i ] / 3;
			$d .= ' C' . round( $p[ $i ][0] + $h, 2 ) . ' ' . round( $p[ $i ][1] + $h * $t[ $i ], 2 ) . ' ' . round( $p[ $i + 1 ][0] - $h, 2 ) . ' ' . round( $p[ $i + 1 ][1] - $h * $t[ $i + 1 ], 2 ) . ' ' . $p[ $i + 1 ][0] . ' ' . $p[ $i + 1 ][1];
		}
		return $d;
	}

	/** Axis figure: 1.2k / 3.4M above a thousand. */
	private static function short_number( $v ) {
		if ( $v >= 1000000 ) {
			/* translators: %s: a number in millions, such as "1.2" for 1.2M */
			return sprintf( __( '%sM', 'antiadblockcore' ), number_format_i18n( $v / 1000000, ( (int) $v ) % 1000000 ? 1 : 0 ) );
		}
		if ( $v >= 1000 ) {
			/* translators: %s: a number in thousands, such as "4.5" for 4.5k */
			return sprintf( __( '%sk', 'antiadblockcore' ), number_format_i18n( $v / 1000, ( (int) $v ) % 1000 ? 1 : 0 ) );
		}
		return number_format_i18n( $v );
	}

	/**
	 * Account tab: the dashboard's account card (Mi plan): initials orb, name and masked email, plan and "Since" plates,
	 * the sites meter and THIS site as a verified row, and "Talk to sales". Any administrator of this WordPress sees it,
	 * so it never shows the full email or the domains of the other sites in the account, only how many there are.
	 */
	private function section_account( $site, $view, $links ) {
		$plan    = $view && isset( $view['plan'] ) ? $view['plan'] : array();
		$acc     = $view && isset( $view['account'] ) && is_array( $view['account'] ) ? $view['account'] : array();
		$upgrade = self::upgrade_url( $plan, $links );
		$button  = '' !== $upgrade
			? self::lqbtn( __( 'Upgrade plan', 'antiadblockcore' ), 'zap', array( 'href' => $upgrade, 'external' => true, 'on' => true ) )
			: ( ! empty( $links['plan'] ) ? self::lqbtn( __( 'Manage plan', 'antiadblockcore' ), 'layers', array( 'href' => $links['plan'], 'external' => true ) ) : '' );
		self::ags_open( 'aabc-account', 'user', __( 'Account', 'antiadblockcore' ), __( 'Account and plan', 'antiadblockcore' ), 'steel', $button );

		$name  = ! empty( $acc['name'] ) ? (string) $acc['name'] : '';
		$email = ! empty( $site['emailMasked'] ) ? (string) $site['emailMasked'] : ( ! empty( $acc['emailMasked'] ) ? (string) $acc['emailMasked'] : '' );
		echo '<div class="aabc-profile"><span class="aabc-orb aabc-orb--initials" aria-hidden="true">' . esc_html( self::initials( '' !== $name ? $name : $email ) ) . '</span>';
		echo '<div class="aabc-profile__who"><strong>' . esc_html( '' !== $name ? $name : $email ) . '</strong>';
		if ( '' !== $name && '' !== $email ) {
			echo '<span>' . esc_html( $email ) . '</span>';
		}
		echo '</div></div>';
		echo '<div class="aabc-profile__plates">';
		if ( ! empty( $plan['name'] ) ) {
			echo self::plan_chapa( $plan ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chapa() escapes.
		}
		$since = ! empty( $acc['memberSince'] ) ? strtotime( (string) $acc['memberSince'] ) : false;
		if ( $since ) {
			$utc = new DateTimeZone( 'UTC' );
			/* translators: %s: date the account was created, such as "15 May 2026" */
			echo '<span title="' . esc_attr( sprintf( __( 'Member since %s', 'antiadblockcore' ), wp_date( get_option( 'date_format' ), $since, $utc ) ) ) . '">' . self::chapa( 'steel', 'calendar', sprintf( __( 'Since %s', 'antiadblockcore' ), str_replace( '.', '', wp_date( self::day_month_format() . _x( ', Y', 'year after a short date', 'antiadblockcore' ), $since, $utc ) ) ) ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chapa() escapes.
		}
		echo '</div>';

		// Your sites: the plan's capacity and this site; the others only as a count.
		echo '<div class="aabc-sites"><div class="aabc-sites__head"><span class="aabc-eyebrow">' . esc_html__( 'Your sites', 'antiadblockcore' ) . '</span>';
		if ( ! empty( $links['sites'] ) ) {
			echo self::lqbtn( __( 'View all', 'antiadblockcore' ), '', array( 'href' => $links['sites'], 'external' => true, 'tone' => 'steel', 'class' => 'aabc-lqbtn--sm' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		}
		echo '</div>';
		if ( isset( $plan['sitesUsed'] ) ) {
			$used = (int) $plan['sitesUsed'];
			$max  = isset( $plan['maxSites'] ) && null !== $plan['maxSites'] ? (int) $plan['maxSites'] : 0;
			echo self::sites_meter( $used, $max ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sites_meter() escapes.
		}
		$verified = ! empty( $site['verifiedAt'] );
		echo '<ul class="aabc-sites__list"><li>';
		$row_open  = ! empty( $links['site'] ) ? '<a class="aabc-row aabc-row--site aabc-tone--' . ( $verified ? 'success' : 'warning' ) . '" href="' . esc_url( $links['site'] ) . '" target="_blank" rel="noopener">' : '<span class="aabc-row aabc-row--site aabc-tone--' . ( $verified ? 'success' : 'warning' ) . '">';
		$row_close = ! empty( $links['site'] ) ? '</a>' : '</span>';
		echo $row_open . self::icon( 'globe' ) . '<span class="aabc-row__domain">' . esc_html( isset( $site['domain'] ) ? $site['domain'] : '' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts; icon() escapes through wp_kses().
		echo '<span class="aabc-row__state">' . self::icon( $verified ? 'shield' : 'clock' ) . esc_html( $verified ? __( 'Verified', 'antiadblockcore' ) : __( 'Pending verification', 'antiadblockcore' ) ) . '</span>' . $row_close . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses(); $row_close is static.
		if ( isset( $acc['sitesVerifiedOthers'] ) ) {
			$others = (int) $acc['sitesVerifiedOthers'];
			if ( $others > 0 ) {
				/* translators: %s: number of OTHER verified sites in the account (not this one), such as "+2 more verified" */
				echo '<li class="aabc-sites__more">' . esc_html( sprintf( _n( '+%s more verified', '+%s more verified', $others, 'antiadblockcore' ), number_format_i18n( $others ) ) ) . '</li>';
			}
		}
		echo '</ul></div>';

		$sales = ! empty( $links['sales'] ) ? $links['sales'] : ( ! empty( $links['support'] ) ? $links['support'] : '' );
		if ( '' !== $sales ) {
			echo '<div class="aabc-profile__actions">' . self::lqbtn( __( 'Talk to sales', 'antiadblockcore' ), 'messages', array( 'href' => $sales, 'external' => true, 'tone' => 'steel', 'class' => 'aabc-lqbtn--block' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		}
		self::ags_close();
	}

	/** Up to two initials of a name (or the first letter of an email), for the account orb. */
	private static function initials( $text ) {
		$text  = trim( (string) $text );
		$first = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 1 ) : substr( $text, 0, 1 );
		$words = preg_split( '/\s+/u', false !== strpos( $text, '@' ) ? $first : $text );
		$out   = '';
		foreach ( array_slice( array_filter( (array) $words, 'strlen' ), 0, 2 ) as $w ) {
			$out .= function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $w, 0, 1 ) ) : strtoupper( substr( $w, 0, 1 ) );
		}
		return '' !== $out ? $out : '?';
	}

	/**
	 * The dashboard's sites capacity meter (components/dashboard/sites-capacity.tsx): used/max in mono and one slot per
	 * site the plan allows (a continuous bar above 10); ember with a lock when the plan is full; unlimited as a count.
	 */
	private static function sites_meter( $used, $max ) {
		$unit = _n( 'site', 'sites', 0 < $max ? $max : $used, 'antiadblockcore' );
		if ( $max <= 0 ) {
			/* translators: %s: number of sites in the account */
			return '<p class="aabc-capacity--inf aabc-mono"><span class="aabc-pulse__dot" aria-hidden="true"></span>' . esc_html( sprintf( _n( '%s site', '%s sites', $used, 'antiadblockcore' ), number_format_i18n( $used ) ) ) . '<span class="aabc-capacity__inf">' . self::icon( 'infinity' ) . esc_html__( 'Unlimited', 'antiadblockcore' ) . '</span></p>';
		}
		$full = $used >= $max;
		$out  = '<div class="aabc-capacity' . ( $full ? ' is-full' : '' ) . '"><p class="aabc-capacity__count aabc-mono"><b>' . esc_html( number_format_i18n( $used ) ) . '</b><span>/' . esc_html( number_format_i18n( $max ) ) . '</span> ' . esc_html( $unit );
		if ( $full ) {
			$out .= '<span class="aabc-capacity__lock">' . self::icon( 'lock' ) . esc_html__( 'Limit reached', 'antiadblockcore' ) . '</span>';
		}
		/* translators: 1: sites in the account, 2: sites the plan allows */
		$out .= '</p><span class="aabc-meter__segs aabc-capacity__meter" role="meter" aria-valuemin="0" aria-valuemax="' . esc_attr( (string) $max ) . '" aria-valuenow="' . esc_attr( (string) min( $used, $max ) ) . '" aria-label="' . esc_attr( sprintf( _n( '%1$s of %2$s site', '%1$s of %2$s sites', $max, 'antiadblockcore' ), number_format_i18n( $used ), number_format_i18n( $max ) ) ) . '">';
		if ( $max <= 10 ) {
			for ( $i = 0; $i < $max; $i++ ) {
				$out .= '<span class="aabc-meter__seg' . ( $i < $used ? ' is-on" style="animation-delay:' . (int) ( $i * 90 ) . 'ms' : '' ) . '"></span>';
			}
		} else {
			$out .= '<span class="aabc-meter__track"><span class="aabc-meter__fill" style="width:' . esc_attr( self::bar_width( min( 1, $used / $max ) ) ) . '"></span></span>';
		}
		return $out . '</span></div>';
	}

	/** Shortcuts to each important section of antiadblockcore.com, as glass buttons with their icon. */
	private function section_links( $links, $view ) {
		$items = array(
			array( 'site', 'dashboard', __( 'This site', 'antiadblockcore' ) ),
			array( 'stats', 'chart', __( 'Statistics', 'antiadblockcore' ) ),
			array( 'customize', 'brush', __( 'Customize the notice', 'antiadblockcore' ) ),
			array( 'settings', 'sliders', __( 'Site settings', 'antiadblockcore' ) ),
			array( 'netBlockers', 'wifi-off', __( 'Network blocks', 'antiadblockcore' ) ),
			array( 'analytics', 'activity', __( 'Analytics', 'antiadblockcore' ) ),
			array( 'plan', 'layers', __( 'My plan', 'antiadblockcore' ) ),
			array( 'sites', 'globe', __( 'All my sites', 'antiadblockcore' ) ),
			array( 'support', 'help', __( 'Support', 'antiadblockcore' ) ),
			array( 'guides', 'book', __( 'Help centre', 'antiadblockcore' ) ),
		);
		self::ags_open( 'aabc-links', 'external', __( 'Account', 'antiadblockcore' ), __( 'Go to antiadblockcore.com for more details', 'antiadblockcore' ) );
		echo '<p class="aabc-desc">' . esc_html__( 'Each button opens that section of your AntiAdBlock Core dashboard in a new tab.', 'antiadblockcore' ) . '</p>';
		echo '<ul class="aabc-jumps">';
		// Analytics is a paid section: on plans without it the page only offers the upgrade.
		$analytics = $view && ! empty( $view['plan']['capabilities']['canViewDetailedAnalytics'] );
		foreach ( $items as $it ) {
			if ( empty( $links[ $it[0] ] ) || ( 'analytics' === $it[0] && ! $analytics ) ) {
				continue;
			}
			echo '<li>' . self::lqbtn( $it[2], $it[1], array( 'href' => $links[ $it[0] ], 'external' => true, 'tone' => 'ember', 'class' => 'aabc-lqbtn--block' ) ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		}
		echo '</ul>';
		self::ags_close();
	}

	/** Account tab, last: disconnect this WordPress (alarm tone, as the dashboard's danger boxes). */
	private function section_disconnect() {
		$button = self::lqbtn( __( 'Disconnect', 'antiadblockcore' ), 'power', array( 'tone' => 'alarm', 'on' => true, 'attrs' => array( 'data-aabc-action' => 'disconnect' ) ) );
		self::ags_open( 'aabc-disconnect', 'power', __( 'Account', 'antiadblockcore' ), __( 'Disconnect', 'antiadblockcore' ), 'alarm', $button );
		echo '<p class="aabc-desc aabc-desc--last">' . esc_html__( 'Removes the script from this WordPress and revokes the plugin\'s access. The site and its data stay in your account.', 'antiadblockcore' ) . '</p>';
		self::ags_close();
	}

	/**
	 * Status shown in the header: [key, label, tone, detail].
	 *
	 * @return array
	 */
	private function status_info( $site, $view, $settings, $d, $verified ) {
		$eff = $view && ! empty( $view['site']['effective'] ) ? (string) $view['site']['effective'] : ( $verified ? 'waiting' : 'unverified' );
		if ( in_array( $eff, array( 'banned', 'account-suspended', 'disabled-admin' ), true ) ) {
			return array( $eff, self::effective_label( $eff ), 'error', __( 'The script is not served. Open the dashboard or contact support for details.', 'antiadblockcore' ) );
		}
		if ( $d['taken'] ) {
			return array( 'taken', __( 'Domain not available', 'antiadblockcore' ), 'error', __( 'This domain is already verified on another AntiAdBlock Core account, so it cannot be connected here. If the domain is yours, contact support.', 'antiadblockcore' ) );
		}
		if ( $d['retired'] && '' === $d['host'] ) {
			return array( 'retired', __( 'Third-party ended', 'antiadblockcore' ), 'warning', $verified ? __( 'Third-party delivery ended on November 15, 2026, so the script no longer runs on this site. Connect your domain to turn detection back on: it takes one DNS record.', 'antiadblockcore' ) : __( 'Third-party delivery has ended. Connect your domain to start detection: it takes one DNS record, which also verifies the domain.', 'antiadblockcore' ) );
		}
		if ( 'paused' === $eff && ! $d['retired'] ) {
			return array( 'paused', __( 'Paused', 'antiadblockcore' ), 'warning', __( 'This site is paused in the dashboard (by hand, or because the account holds more sites than the plan allows), so the script is not served.', 'antiadblockcore' ) );
		}
		if ( $d['blocked'] && ! $d['domain_only'] && ! $d['keep_third'] ) {
			return self::max_offered()
				? array( 'setup', __( 'Setup pending', 'antiadblockcore' ), 'warning', __( 'This domain cannot have a first-party subdomain. Turn on Maximum detection in Configuration to serve the script through your own domain; until then, no script is served.', 'antiadblockcore' ) )
				: array( 'setup', __( 'Setup pending', 'antiadblockcore' ), 'warning', __( 'This domain cannot use first-party delivery through DNS, so no script is served. Contact support and we will offer you another way.', 'antiadblockcore' ) );
		}
		if ( $d['fp_pending'] && ! $d['keep_third'] ) {
			if ( 'expired' === $d['error'] ) {
				return array( 'expired', __( 'Subdomain expired', 'antiadblockcore' ), 'warning', __( 'The DNS record was not created in time. Reserve the subdomain again below; until its record is active, no script is served.', 'antiadblockcore' ) );
			}
			if ( 'PENDING_SSL' === $d['status'] ) {
				return array( 'ssl', __( 'Issuing certificate', 'antiadblockcore' ), 'neutral', __( 'The DNS record is in place. The certificate usually takes a few minutes; then the script starts serving from your subdomain.', 'antiadblockcore' ) );
			}
			return array( 'setup', __( 'Setup pending', 'antiadblockcore' ), 'warning', __( 'Create the DNS record below to serve the script from your own subdomain. Until it is active, no script is served.', 'antiadblockcore' ) );
		}
		if ( ! $verified ) {
			return array( 'verifying', __( 'Verifying domain', 'antiadblockcore' ), 'neutral', __( 'AntiAdBlock Core has to confirm the domain is yours before serving the script. The plugin does it for you.', 'antiadblockcore' ) );
		}
		if ( 'off' === $settings['mode'] ) {
			return array( 'off', __( 'Protection off', 'antiadblockcore' ), 'warning', __( 'The script is not inserted on this WordPress. Turn protection on below.', 'antiadblockcore' ) );
		}
		if ( $d['keep_third'] && 'manual' === $settings['mode'] ) {
			return array( 'manual', __( 'Active (code pasted by hand)', 'antiadblockcore' ), 'warning', __( 'While first-party is being set up, the code to paste is the third-party one (in Settings). When the first-party record is active, replace it with the first-party code.', 'antiadblockcore' ) );
		}
		if ( $d['keep_third'] && 'expired' === $d['error'] ) {
			return array( 'switching', __( 'Active · third-party for now', 'antiadblockcore' ), 'warning', __( 'The first-party subdomain expired, so the third-party tag keeps serving. Reserve it again below to finish first-party delivery.', 'antiadblockcore' ) );
		}
		if ( $d['keep_third'] ) {
			return array( 'switching', __( 'Active · third-party for now', 'antiadblockcore' ), 'ok', __( 'The third-party tag keeps serving until the first-party DNS record below is active; then the plugin switches by itself.', 'antiadblockcore' ) );
		}
		// Quota used up (or no balance left on the Plan API): the script is paused, whatever the last page views said.
		if ( $view && ! empty( $view['usage']['exhausted'] ) ) {
			return ! empty( $view['usage']['prepaid'] )
				? array( 'exhausted', __( 'Out of balance', 'antiadblockcore' ), 'error', __( 'Detection is stopped until you top up. Your sites keep working as usual.', 'antiadblockcore' ) )
				: array( 'exhausted', __( 'Quota reached', 'antiadblockcore' ), 'error', __( 'The detection quota of this period is used up: the script pauses until the period renews or the plan is upgraded.', 'antiadblockcore' ) );
		}
		switch ( $eff ) {
			case 'live':
				$detail = __( 'Page views are reaching the script.', 'antiadblockcore' );
				break;
			case 'idle':
				$detail = __( 'No page views in the last 10 minutes.', 'antiadblockcore' );
				break;
			default:
				$detail = __( 'Waiting for the first page view.', 'antiadblockcore' );
		}
		if ( 'manual' === $settings['mode'] ) {
			return array( 'manual', __( 'Active (code pasted by hand)', 'antiadblockcore' ), 'ok', $detail );
		}
		return array( 'active', __( 'Active', 'antiadblockcore' ), 'ok', $detail );
	}

	private static function effective_label( $kind ) {
		switch ( $kind ) {
			case 'disabled-admin':
				return __( 'Disabled by the AntiAdBlock Core team', 'antiadblockcore' );
			case 'banned':
				return __( 'Site suspended', 'antiadblockcore' );
			case 'account-suspended':
				return __( 'Account suspended', 'antiadblockcore' );
			default:
				return (string) $kind;
		}
	}

	/** Link to the WordPress plugin guide (falls back to the help centre on older services). */
	private static function guide_url( $links ) {
		if ( ! empty( $links['guide'] ) ) {
			return $links['guide'];
		}
		return AABC_Api_Client::base() . '/dashboard/guides/wordpress-plugin?utm_source=wordpress-plugin&utm_medium=plugin&utm_campaign=guide-wordpress';
	}

	// ── Sections ────────────────────────────────────────────────────────────

	/**
	 * Chapa: the product's instrument plate (two clipped corners, gradient edge in the tone), the same piece as
	 * .plan-badge in the AntiAdBlock Core dashboard. Never a rounded pill.
	 *
	 * @param string $tone success|warning|red|ember|steel|violet|gold|cyan|muted.
	 * @param string $icon Icon name from icon(), or ''.
	 * @param string $text Text (escaped here).
	 * @param bool   $md   Larger size.
	 * @param bool   $spin Spinning icon (pending states).
	 * @return string
	 */
	private static function chapa( $tone, $icon, $text, $md = false, $spin = false ) {
		return '<span class="aabc-chapa aabc-chapa--' . esc_attr( $tone ) . ( $md ? ' aabc-chapa--md' : '' ) . ( $spin ? ' aabc-chapa--spin' : '' ) . '" title="' . esc_attr( $text ) . '"><span class="aabc-chapa__in">' . ( '' !== $icon ? self::icon( $icon ) : '' ) . '<span class="aabc-chapa__t">' . esc_html( $text ) . '</span></span></span>';
	}

	/**
	 * The same UTC day one month before (clamped to the month's last day): the start of a quota window when the service
	 * does not send it. Every quota window of the service is one month long (anchored month, monthly billing period, or
	 * a month inside an annual one).
	 */
	private static function month_before( $ts ) {
		$y = (int) gmdate( 'Y', $ts );
		$m = (int) gmdate( 'n', $ts ) - 1;
		if ( $m < 1 ) {
			$m = 12;
			--$y;
		}
		$d = min( (int) gmdate( 'j', $ts ), (int) gmdate( 't', gmmktime( 0, 0, 0, $m, 1, $y ) ) );
		return gmmktime( (int) gmdate( 'G', $ts ), (int) gmdate( 'i', $ts ), (int) gmdate( 's', $ts ), $m, $d, $y );
	}

	/** Short day and month (PHP date format), translatable: "M j" in English, "j M" in Spanish. */
	private static function day_month_format() {
		/* translators: PHP date format for a short day and month, such as "Oct 14" ("M j"); Spanish uses "j M" (14 oct). */
		return _x( 'M j', 'short day and month', 'antiadblockcore' );
	}

	/** "14 Oct → 14 Nov 2026", as the dashboard prints the cycle (UTC days). Without the start, only the end. */
	private static function cycle_range( $start, $end ) {
		$utc = new DateTimeZone( 'UTC' );
		$dm  = static function ( $ts ) use ( $utc ) {
			return wp_date( self::day_month_format(), $ts, $utc );
		};
		$y   = static function ( $ts ) use ( $utc ) {
			/* translators: PHP date format that follows a day and month to add the year: ", Y" in English, " Y" in Spanish. Keep the leading separator. */
			return wp_date( _x( ', Y', 'year after a short date', 'antiadblockcore' ), $ts, $utc );
		};
		if ( ! $start ) {
			return '→ ' . $dm( $end ) . $y( $end );
		}
		if ( wp_date( 'Y', $start, $utc ) === wp_date( 'Y', $end, $utc ) ) {
			return $dm( $start ) . ' → ' . $dm( $end ) . $y( $end );
		}
		return $dm( $start ) . $y( $start ) . ' → ' . $dm( $end ) . $y( $end );
	}

	/** Share of the quota, never "0%" for real use nor "100%" while some is left (lib/utils.ts fmtUsagePct). */
	private static function usage_pct( $fraction ) {
		if ( $fraction <= 0 ) {
			return '0%';
		}
		$pct = $fraction * 100;
		if ( $pct >= 100 ) {
			return '100%';
		}
		if ( $pct < 0.1 ) {
			return '<0.1%';
		}
		if ( $pct > 99 ) {
			return '>99%';
		}
		if ( $pct < 10 && '10.0' !== number_format( $pct, 1, '.', '' ) ) {
			return number_format_i18n( $pct, 1 ) . '%';
		}
		return number_format_i18n( round( $pct ) ) . '%';
	}

	/** Width of the fill: a minimum when there is real but tiny use (lib/utils.ts barWidth). */
	private static function bar_width( $fraction ) {
		if ( $fraction <= 0 ) {
			return '0%';
		}
		return number_format( min( 100, max( 1.5, $fraction * 100 ) ), 2, '.', '' ) . '%';
	}

	/**
	 * The AntiAdBlock Core logo, as in the dashboard (components/landing/logo.tsx): the clipped A, the name, the dot that
	 * beats between AntiAdBlock and Core and the pulse line under Core, with its spark. Static markup, nothing to escape.
	 */
	private static function logo() {
		$pulse = 'M0 39H40L44 44L48.5 27L53 56L56.5 36L59 39H100';
		return '<span class="aabc-wm" aria-hidden="true"><span class="aabc-wm-a">A</span><span class="aabc-wm-word aabc-wm-name">ntiAdBlock</span>'
			. '<span class="aabc-wm-dot"><i class="aabc-wm-wave"></i><i class="aabc-wm-beat"></i></span>'
			. '<span class="aabc-wm-word aabc-wm-core">Core<span class="aabc-wm-trace">'
			. '<svg viewBox="0 0 100 66" preserveAspectRatio="none" class="aabc-wm-ln" focusable="false"><path d="' . $pulse . '" vector-effect="non-scaling-stroke"></path></svg>'
			. '<svg viewBox="0 0 100 66" preserveAspectRatio="none" class="aabc-wm-sp" focusable="false"><path d="' . $pulse . '" vector-effect="non-scaling-stroke"></path></svg>'
			. '</span></span></span><span class="screen-reader-text">AntiAdBlock Core</span>';
	}

	/**
	 * Where "Upgrade plan" leads: the account's plan page; from Business (the top plan with a quota) straight to the
	 * API plan card under the plans, highlighted. Nothing above the API plan.
	 *
	 * @return string URL, or '' when there is nothing to upgrade to.
	 */
	private static function upgrade_url( $plan, $links ) {
		if ( empty( $links['plan'] ) ) {
			return '';
		}
		$slug = strtolower( isset( $plan['slug'] ) ? (string) $plan['slug'] : '' );
		if ( 'api' === $slug || 0 === strpos( $slug, 'api-' ) ) {
			return '';
		}
		if ( 'business' === $slug || 0 === strpos( $slug, 'business-' ) ) {
			return add_query_arg( 'focus', 'api', $links['plan'] ) . '#api';
		}
		// No public plan above this one (custom, internal or unlimited plans): nothing to upgrade to.
		if ( empty( $plan['upgrade'] ) || ! empty( $plan['isInfinite'] ) ) {
			return '';
		}
		return $links['plan'];
	}

	/** The plan's own chapa: free steel shield, pro ember rocket, max violet gem, business gold crown, api cyan network. */
	private static function plan_chapa( $plan, $md = false ) {
		$slug  = strtolower( isset( $plan['slug'] ) ? (string) $plan['slug'] : '' );
		$name  = isset( $plan['name'] ) ? (string) $plan['name'] : '';
		$known = array(
			'free'     => array( 'steel', 'plan-shield' ),
			'pro'      => array( 'ember', 'rocket' ),
			'max'      => array( 'violet', 'gem' ),
			'business' => array( 'gold', 'crown' ),
			'api'      => array( 'cyan', 'network' ),
		);
		$id    = array( 'steel', 'plan-shield' );
		foreach ( $known as $k => $v ) {
			// A custom plan is a variant of its house plan ("business-trial", "free-15k-...").
			if ( $slug === $k || 0 === strpos( $slug, $k . '-' ) ) {
				$id = $v;
				break;
			}
		}
		return self::chapa( $id[0], $id[1], $name, $md );
	}

	/** Delivery chapa, as in the dashboard: first-party green radio, pending amber spinner, error red, third-party steel globe. */
	private static function delivery_chapa( $d, $md = false ) {
		if ( $d['fp_active'] ) {
			return self::chapa( 'success', 'radio', __( 'First-party', 'antiadblockcore' ), $md );
		}
		if ( $d['fp_pending'] ) {
			return 'ERROR' === $d['status']
				? self::chapa( 'red', 'alert', __( 'First-party', 'antiadblockcore' ), $md )
				: self::chapa( 'warning', 'loader', __( 'First-party', 'antiadblockcore' ), $md, true );
		}
		return self::chapa( 'steel', 'globe', __( 'Third-party', 'antiadblockcore' ), $md );
	}

	/** "Recommended": its own identity, emerald with sparkles. */
	private static function recommended_chapa() {
		return self::chapa( 'success', 'sparkles', __( 'Recommended', 'antiadblockcore' ) );
	}

	/** A state without a box: a dot with a ring that pings while it is live. */
	private static function pulse( $tone, $label, $live = false ) {
		return '<span class="aabc-pulse aabc-pulse--' . esc_attr( $tone ) . ( $live ? '' : ' aabc-pulse--idle' ) . '"><span class="aabc-pulse__dot" aria-hidden="true"></span>' . esc_html( $label ) . '</span>';
	}

	/** On / off as the dashboard's live mini switch (it is not pressed) with its name in mono. */
	private static function onoff( $on, $label, $tone = '' ) {
		$tone = '' !== $tone ? $tone : ( $on ? 'success' : 'muted' );
		return '<span class="aabc-pulse aabc-onoff aabc-pulse--' . esc_attr( $tone ) . ' ' . ( $on ? 'is-on' : 'is-off' ) . '"><span class="aabc-onoff__sw" aria-hidden="true"><span class="aabc-onoff__track"></span><span class="aabc-onoff__knob"></span></span>' . esc_html( $label ) . '</span>';
	}

	/** First-party setup: the three steps, with the one that is missing highlighted. */
	private function section_first_party( $site, $view, $d, $links ) {
		$cname  = $view && isset( $view['delivery']['cname'] ) && is_array( $view['delivery']['cname'] ) ? $view['delivery']['cname'] : array();
		$name   = isset( $cname['name'] ) ? (string) $cname['name'] : '';
		$target = isset( $cname['target'] ) ? (string) $cname['target'] : '';
		$host   = '' !== $d['host'] ? $d['host'] : ( isset( $cname['host'] ) ? (string) $cname['host'] : '' );
		$status = $d['status'];
		$error  = $d['error'];
		$checked = $view && ! empty( $view['delivery']['checkedAt'] ) ? strtotime( (string) $view['delivery']['checkedAt'] ) : 0;

		// 1.2.6: a domain that cannot have a subdomain is served through the domain itself, with Maximum detection.
		if ( $d['blocked'] && ! $d['keep_third'] && self::max_offered() ) {
			self::ags_open( 'aabc-fp', 'radio', __( 'Configuration', 'antiadblockcore' ), __( 'Serve the script through your domain', 'antiadblockcore' ), 'warning' );
			echo '<p class="aabc-desc">' . esc_html__( 'This domain cannot have a first-party subdomain: our certificate provider does not accept it, and no DNS record will change that. Nothing is wrong on your side.', 'antiadblockcore' ) . '</p>';
			echo '<p class="aabc-note aabc-note--warn">' . esc_html__( 'You can still protect this site: turn on Maximum detection and the script loads through your own domain, served by this plugin. Nothing to upload and no DNS record to create. Until then, no script is served.', 'antiadblockcore' ) . '</p>';
			echo self::lqbtn( __( 'Go to Protection level', 'antiadblockcore' ), 'layers', array( 'on' => true, 'tone' => 'warning', 'attrs' => array( 'data-aabc-goto' => 'aabc-max' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
			self::ags_close();
			return;
		}
		self::ags_open( 'aabc-fp', 'radio', __( 'Configuration', 'antiadblockcore' ), __( 'Finish first-party delivery', 'antiadblockcore' ), 'warning' );
		echo '<p class="aabc-desc">' . esc_html__( 'With first-party delivery the script loads from a subdomain of your own site, so it stays first-party for ad blockers. It takes one DNS record at your domain provider.', 'antiadblockcore' ) . '</p>';
		// The domain belongs to another account: no record will change that.
		if ( $d['taken'] ) {
			echo '<p class="aabc-warn">' . esc_html__( 'This domain is already verified on another AntiAdBlock Core account, so it cannot be connected here. If the domain is yours, contact support.', 'antiadblockcore' );
			if ( ! empty( $links['support'] ) ) {
				echo ' <a href="' . esc_url( $links['support'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Contact support', 'antiadblockcore' ) . '</a>';
			}
			echo '</p>';
			self::ags_close();
			return;
		}
		if ( $d['retired'] ) {
			echo '<p class="aabc-note aabc-note--warn">' . esc_html( ! empty( $site['verifiedAt'] ) ? __( 'Third-party delivery ended on November 15, 2026, so the script no longer runs on this site. Connect your domain to turn detection back on: it takes one DNS record.', 'antiadblockcore' ) : __( 'Third-party delivery has ended. Connect your domain to start detection: it takes one DNS record, which also verifies the domain.', 'antiadblockcore' ) ) . '</p>';
			// No subdomain yet: one button reserves it and shows the record, then the usual steps follow.
			if ( '' === $host && AABC_Connector::instance()->server_supports( 'delivery-switch' ) ) {
				echo '<p class="aabc-actions"><button type="button" class="button button-primary" data-aabc-action="delivery" data-aabc-body="' . esc_attr( wp_json_encode( array( 'mode' => 'FIRST_PARTY' ) ) ) . '">' . esc_html__( 'Connect your domain', 'antiadblockcore' ) . '</button></p>';
				self::ags_close();
				return;
			}
		} elseif ( $d['keep_third'] ) {
			echo '<p class="aabc-note">' . esc_html__( 'Meanwhile the third-party tag keeps serving, so the site stays protected while you set this up.', 'antiadblockcore' ) . '</p>';
		} else {
			echo '<p class="aabc-note aabc-note--warn">' . esc_html__( 'No script is served until the record is active: first-party was chosen when the site was connected, so the third-party tag is not used.', 'antiadblockcore' ) . '</p>';
		}

		// Terminal: the record was not created in time and the subdomain was released.
		// Asking for first-party again reserves it anew; checking the DNS would not.
		if ( 'expired' === $error ) {
			echo '<p class="aabc-warn">' . esc_html__( 'The subdomain reserved for this site expired because the DNS record was not created in time. Reserve it again to see the record to create.', 'antiadblockcore' ) . '</p>';
			if ( AABC_Connector::instance()->server_supports( 'delivery-switch' ) ) {
				echo '<p class="aabc-actions"><button type="button" class="button button-primary" data-aabc-action="delivery" data-aabc-body="' . esc_attr( wp_json_encode( array( 'mode' => 'FIRST_PARTY' ) ) ) . '" data-aabc-confirm="' . esc_attr__( 'Reserve the subdomain again? The plugin shows you the new DNS record to create.', 'antiadblockcore' ) . '">' . esc_html__( 'Reserve the subdomain again', 'antiadblockcore' ) . '</button></p>';
			} elseif ( ! empty( $links['settings'] ) ) {
				echo '<p class="aabc-actions"><a class="button button-primary" href="' . esc_url( $links['settings'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Site settings', 'antiadblockcore' ) . '</a></p>';
			}
			self::ags_close();
			return;
		}

		if ( '' === $host || '' === $name || '' === $target ) {
			echo '<p><span class="aabc-spinner"></span> ' . esc_html__( 'We are reserving the subdomain your script will be served from. Press Check in a moment to see the DNS record to create.', 'antiadblockcore' ) . '</p>';
			echo '<p class="aabc-actions"><button type="button" class="button button-primary" data-aabc-action="check">' . esc_html__( 'Check', 'antiadblockcore' ) . '</button></p>';
			self::ags_close();
			return;
		}

		// The service only reports ERROR once the record is visible (certificate
		// service failures) or when the domain cannot use this delivery at all.
		$step1 = in_array( $status, array( 'PENDING_SSL', 'ACTIVE', 'ERROR' ), true ) ? 'done' : 'current';
		$step2 = 'PENDING_SSL' === $status || 'ERROR' === $status ? 'current' : ( 'ACTIVE' === $status ? 'done' : 'todo' );

		echo '<ol class="aabc-steps-v">';

		// Step 1: the record.
		echo '<li class="aabc-step is-' . esc_attr( $step1 ) . '">';
		echo '<span class="aabc-step__mark" aria-hidden="true"></span><div class="aabc-step__body">';
		echo '<h3>' . esc_html__( 'Create the DNS record', 'antiadblockcore' ) . ' ' . $this->step_badge( $step1 ) . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- step_badge() escapes.
		if ( 'current' === $step1 ) {
			echo '<p>' . esc_html__( 'Sign in to the provider where your domain\'s DNS is managed (your registrar, your host or Cloudflare) and add this record:', 'antiadblockcore' ) . '</p>';
			echo '<div class="aabc-dns-wrap"><table class="widefat aabc-dns"><thead><tr><th>' . esc_html__( 'Type', 'antiadblockcore' ) . '</th><th>' . esc_html__( 'Name', 'antiadblockcore' ) . '</th><th>' . esc_html__( 'Target', 'antiadblockcore' ) . '</th></tr></thead><tbody><tr>';
			echo '<td><code>CNAME</code></td>';
			echo '<td><code>' . esc_html( $name ) . '</code> <button type="button" class="button button-small" data-aabc-copy="' . esc_attr( $name ) . '">' . esc_html__( 'Copy', 'antiadblockcore' ) . '</button><span class="aabc-muted aabc-block">' . esc_html( $host ) . '</span></td>';
			echo '<td><code>' . esc_html( $target ) . '</code> <button type="button" class="button button-small" data-aabc-copy="' . esc_attr( $target ) . '">' . esc_html__( 'Copy', 'antiadblockcore' ) . '</button></td>';
			echo '</tr></tbody></table></div>';
			echo '<p class="aabc-muted">' . esc_html__( 'Some providers want the full name in the Name field and some add your domain on their own: if yours adds it, type only the short name.', 'antiadblockcore' ) . '</p>';
			$this->cloudflare_note();
			if ( 'cname_wrong' === $error ) {
				echo '<p class="aabc-warn">' . esc_html__( 'We found a record with that name, but it does not point to the target above. Check that it is a CNAME record with the target above (on Cloudflare, leave the orange cloud on).', 'antiadblockcore' ) . '</p>';
			} elseif ( $checked ) {
				echo '<p class="aabc-ko">' . esc_html__( 'Not visible yet. DNS changes usually show up within minutes.', 'antiadblockcore' ) . '</p>';
			}
		} elseif ( 'cf_blocked' !== $error ) {
			/* translators: %s: hostname */
			echo '<p class="aabc-muted">' . sprintf( esc_html__( 'Found: %s points to AntiAdBlock Core.', 'antiadblockcore' ), '<code>' . esc_html( $host ) . '</code>' ) . '</p>';
		}
		echo '</div></li>';

		// Step 2: detection and certificate.
		echo '<li class="aabc-step is-' . esc_attr( $step2 ) . '">';
		echo '<span class="aabc-step__mark" aria-hidden="true"></span><div class="aabc-step__body">';
		echo '<h3>' . esc_html__( 'We check the record and issue the certificate', 'antiadblockcore' ) . ' ' . $this->step_badge( $step2 ) . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- step_badge() escapes.
		if ( 'ERROR' === $status && 'cf_blocked' === $error ) {
			echo '<p class="aabc-warn">' . esc_html__( 'This domain cannot use first-party delivery through DNS. Contact support and we will offer you another way.', 'antiadblockcore' );
			if ( ! empty( $links['support'] ) ) {
				echo ' <a href="' . esc_url( $links['support'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Contact support', 'antiadblockcore' ) . '</a>';
			}
			echo '</p>';
		} elseif ( 'ERROR' === $status ) {
			echo '<p class="aabc-muted">' . esc_html__( 'We could not reach the certificate service. Nothing to do on your side; we retry automatically.', 'antiadblockcore' ) . '</p>';
		} elseif ( 'current' === $step2 ) {
			echo '<p class="aabc-muted"><span class="aabc-spinner"></span> ' . esc_html__( 'Record found. The certificate is being issued; this usually takes a few minutes.', 'antiadblockcore' ) . '</p>';
		} else {
			echo '<p class="aabc-muted">' . esc_html__( 'Automatic, as soon as the record is visible. Nothing to do on your side.', 'antiadblockcore' ) . '</p>';
		}
		echo '</div></li>';

		// Step 3: live.
		echo '<li class="aabc-step is-todo">';
		echo '<span class="aabc-step__mark" aria-hidden="true"></span><div class="aabc-step__body">';
		echo '<h3>' . esc_html__( 'The script is served from your subdomain', 'antiadblockcore' ) . '</h3>';
		echo '<p class="aabc-muted">' . esc_html__( 'The plugin switches the tag by itself and purges the page caches it knows. The record also verifies the domain, with nothing else for you to do.', 'antiadblockcore' ) . '</p>';
		echo '</div></li>';
		echo '</ol>';

		echo '<p class="aabc-actions"><button type="button" class="button button-primary" data-aabc-action="check" data-aabc-busy="' . esc_attr__( 'Checking…', 'antiadblockcore' ) . '">' . esc_html__( 'Check the record now', 'antiadblockcore' ) . '</button>';
		echo '<span class="aabc-muted">';
		if ( $checked ) {
			/* translators: %s: human time diff */
			echo esc_html( sprintf( __( 'Last check %s ago.', 'antiadblockcore' ), human_time_diff( $checked ) ) ) . ' ';
		}
		echo esc_html__( 'The plugin also checks every hour on its own.', 'antiadblockcore' ) . '</span></p>';
		self::ags_close();
	}

	private function step_badge( $state ) {
		if ( 'done' === $state ) {
			return self::onoff( true, __( 'Done', 'antiadblockcore' ) );
		}
		if ( 'current' === $state ) {
			return self::pulse( 'warning', __( 'Pending', 'antiadblockcore' ), true );
		}
		return '';
	}

	/** Highlighted note: on Cloudflare the CNAME record keeps the proxy on (orange cloud, "Proxied"). */
	private function cloudflare_note() {
		$cloud   = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"></path></svg>';
		$allowed = array(
			'svg'  => array( 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true, 'focusable' => true ),
			'path' => array( 'd' => true ),
		);
		$icon    = wp_kses( $cloud, $allowed );
		echo '<div class="aabc-cf" role="note">';
		echo '<span class="aabc-cf__icon">' . $icon . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $icon ya pasó por wp_kses.
		echo '<div><strong>' . esc_html__( 'Is your DNS on Cloudflare? Leave the orange cloud on (Proxied).', 'antiadblockcore' ) . '</strong>';
		echo esc_html__( 'Create the record as a CNAME and keep the proxy status on Proxied (orange cloud). If Cloudflare turned it grey (DNS only), click the cloud until it turns orange, then save.', 'antiadblockcore' );
		echo '<span class="aabc-cf__flow"><span class="aabc-cf__grey">' . $icon . ' ' . esc_html__( 'DNS only', 'antiadblockcore' ) . '</span><span class="aabc-cf__arrow">&rarr;</span><span class="aabc-cf__orange">' . $icon . ' ' . esc_html__( 'Proxied', 'antiadblockcore' ) . '</span></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $icon ya pasó por wp_kses.
		echo '</div></div>';
	}

	/** Small inline icons (stroke, currentColor), escaped through wp_kses() when printed. */
	private static function icon( $name ) {
		$paths = array(
			'plug'      => '<path d="M12 22v-5"></path><path d="M9 8V2"></path><path d="M15 8V2"></path><path d="M18 8v5a4 4 0 0 1-4 4h-4a4 4 0 0 1-4-4V8Z"></path>',
			'user-plus' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M19 8v6"></path><path d="M22 11h-6"></path>',
			'external'  => '<path d="M15 3h6v6"></path><path d="M10 14 21 3"></path><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path>',
			'alert'     => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"></path><path d="M12 9v4"></path><path d="M12 17h.01"></path>',
			'shield'    => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"></path><path d="m9 12 2 2 4-4"></path>',
			'tag'       => '<path d="M12.59 2.59A2 2 0 0 0 11.17 2H4a2 2 0 0 0-2 2v7.17a2 2 0 0 0 .59 1.42l8.7 8.7a2.43 2.43 0 0 0 3.42 0l6.58-6.58a2.43 2.43 0 0 0 0-3.42z"></path><circle cx="7.5" cy="7.5" r=".5"></circle>',
			'sliders'   => '<path d="M21 4h-7"></path><path d="M10 4H3"></path><path d="M21 12h-9"></path><path d="M8 12H3"></path><path d="M21 20h-5"></path><path d="M12 20H3"></path><path d="M14 2v4"></path><path d="M8 10v4"></path><path d="M16 18v4"></path>',
			'user'      => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle>',
			'chart'     => '<path d="M3 3v16a2 2 0 0 0 2 2h16"></path><path d="M7 16v-3"></path><path d="M12 16V9"></path><path d="M17 16v-6"></path>',
			'refresh'   => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"></path><path d="M21 3v5h-5"></path><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"></path><path d="M8 16H3v5"></path>',
			'book'      => '<path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"></path>',
			'dashboard' => '<path d="M3 3h7v9H3z"></path><path d="M14 3h7v5h-7z"></path><path d="M14 12h7v9h-7z"></path><path d="M3 16h7v5H3z"></path>',
			'globe'     => '<circle cx="12" cy="12" r="10"></circle><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"></path><path d="M2 12h20"></path>',
			'layers'    => '<path d="m12.83 2.18 8.58 3.9a1 1 0 0 1 0 1.83l-8.58 3.9a2 2 0 0 1-1.66 0l-8.58-3.9a1 1 0 0 1 0-1.83l8.58-3.9a2 2 0 0 1 1.66 0Z"></path><path d="m22 17.65-9.17 4.16a2 2 0 0 1-1.66 0L2 17.65"></path><path d="m22 12.65-9.17 4.16a2 2 0 0 1-1.66 0L2 12.65"></path>',
			'check'     => '<path d="M20 6 9 17l-5-5"></path>',
			'messages'  => '<path d="M14 9a2 2 0 0 1-2 2H6l-4 4V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2z"></path><path d="M18 9h2a2 2 0 0 1 2 2v11l-4-4h-6a2 2 0 0 1-2-2v-1"></path>',
			'bell'      => '<path d="M10.268 21a2 2 0 0 0 3.464 0"></path><path d="M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326"></path>',
			'lock'      => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path>',
			'clock'     => '<circle cx="12" cy="12" r="10"></circle><path d="M12 6v6l4 2"></path>',
			'cloud'     => '<path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"></path>',
			'activity'  => '<path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"></path>',
			'eye'       => '<path d="M2.06 12.35a1 1 0 0 1 0-.7 10.75 10.75 0 0 1 19.88 0 1 1 0 0 1 0 .7 10.75 10.75 0 0 1-19.88 0"></path><circle cx="12" cy="12" r="3"></circle>',
			'help'      => '<circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><path d="M12 17h.01"></path>',
			'brush'     => '<path d="m9.06 11.9 8.07-8.06a2.85 2.85 0 1 1 4.03 4.03l-8.06 8.08"></path><path d="M7.07 14.94c-1.66 0-3 1.35-3 3.02 0 1.33-2.5 1.52-2 2.02 1.08 1.1 2.49 2.02 4 2.02 2.2 0 4-1.8 4-4.04a3.01 3.01 0 0 0-3-3.02z"></path>',
			'power'     => '<path d="M12 2v10"></path><path d="M18.4 6.6a9 9 0 1 1-12.77.04"></path>',
			// The dashboard's plan, delivery and "Recommended" glyphs (lucide, as in components/ui/plan-badge.tsx and delivery-badge.tsx).
			'plan-shield' => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"></path>',
			'rocket'    => '<path d="M12 15v5s3.03-.55 4-2c1.08-1.62 0-5 0-5"></path><path d="M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09"></path><path d="M9 12a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.4 22.4 0 0 1-4 2z"></path><path d="M9 12H4s.55-3.03 2-4c1.62-1.08 5 .05 5 .05"></path>',
			'gem'       => '<path d="M10.5 3 8 9l4 13 4-13-2.5-6"></path><path d="M17 3a2 2 0 0 1 1.6.8l3 4a2 2 0 0 1 .013 2.382l-7.99 10.986a2 2 0 0 1-3.247 0l-7.99-10.986A2 2 0 0 1 2.4 7.8l2.998-3.997A2 2 0 0 1 7 3z"></path><path d="M2 9h20"></path>',
			'crown'     => '<path d="M11.562 3.266a.5.5 0 0 1 .876 0L15.39 8.87a1 1 0 0 0 1.516.294L21.183 5.5a.5.5 0 0 1 .798.519l-2.834 10.246a1 1 0 0 1-.956.734H5.81a1 1 0 0 1-.957-.734L2.02 6.02a.5.5 0 0 1 .798-.519l4.276 3.664a1 1 0 0 0 1.516-.294z"></path><path d="M5 21h14"></path>',
			'network'   => '<rect x="16" y="16" width="6" height="6" rx="1"></rect><rect x="2" y="16" width="6" height="6" rx="1"></rect><rect x="9" y="2" width="6" height="6" rx="1"></rect><path d="M5 16v-3a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v3"></path><path d="M12 12V8"></path>',
			'radio'     => '<path d="M16.247 7.761a6 6 0 0 1 0 8.478"></path><path d="M19.075 4.933a10 10 0 0 1 0 14.134"></path><path d="M4.925 19.067a10 10 0 0 1 0-14.134"></path><path d="M7.753 16.239a6 6 0 0 1 0-8.478"></path><circle cx="12" cy="12" r="2"></circle>',
			'loader'    => '<path d="M21 12a9 9 0 1 1-6.219-8.56"></path>',
			'gauge'     => '<path d="m12 14 4-4"></path><path d="M3.34 19a10 10 0 1 1 17.32 0"></path>',
			'calendar'  => '<rect width="18" height="18" x="3" y="4" rx="2"></rect><path d="M16 2v4"></path><path d="M3 10h18"></path><path d="M8 2v4"></path><path d="M17 14h-6"></path><path d="M13 18H7"></path><path d="M7 14h.01"></path><path d="M17 18h.01"></path>',
			'infinity'  => '<path d="M6 16c5 0 7-8 12-8a4 4 0 0 1 0 8c-5 0-7-8-12-8a4 4 0 1 0 0 8"></path>',
			'wallet'    => '<path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"></path><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"></path>',
			'home'      => '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"></path><path d="M3 10a2 2 0 0 1 .709-1.528l7-5.999a2 2 0 0 1 2.582 0l7 5.999A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>',
			'chevron'   => '<path d="m9 18 6-6-6-6"></path>',
			'list-checks' => '<path d="m3 17 2 2 4-4"></path><path d="m3 7 2 2 4-4"></path><path d="M13 6h8"></path><path d="M13 12h8"></path><path d="M13 18h8"></path>',
			'eye-off'   => '<path d="M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.747 10.747 0 0 1-1.444 2.49"></path><path d="M14.084 14.158a3 3 0 0 1-4.242-4.242"></path><path d="M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143"></path><path d="m2 2 20 20"></path>',
			'code'      => '<path d="m16 18 6-6-6-6"></path><path d="m8 6-6 6 6 6"></path>',
			'copy'      => '<rect width="14" height="14" x="8" y="8" rx="2"></rect><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"></path>',
			'radar'     => '<path d="M19.07 4.93A10 10 0 0 0 6.99 3.34"></path><path d="M4 6h.01"></path><path d="M2.29 9.62A10 10 0 1 0 21.31 8.35"></path><path d="M16.24 7.76A6 6 0 1 0 8.23 16.67"></path><path d="M12 18h.01"></path><path d="M17.99 11.66A6 6 0 0 1 15.77 16.67"></path><circle cx="12" cy="12" r="2"></circle><path d="m13.41 10.59 5.66-5.66"></path>',
			'scan-eye'  => '<path d="M3 7V5a2 2 0 0 1 2-2h2"></path><path d="M17 3h2a2 2 0 0 1 2 2v2"></path><path d="M21 17v2a2 2 0 0 1-2 2h-2"></path><path d="M7 21H5a2 2 0 0 1-2-2v-2"></path><circle cx="12" cy="12" r="1"></circle><path d="M18.944 12.33a1 1 0 0 0 0-.66 7.5 7.5 0 0 0-13.888 0 1 1 0 0 0 0 .66 7.5 7.5 0 0 0 13.888 0"></path>',
			'undo'      => '<path d="M9 14 4 9l5-5"></path><path d="M4 9h10.5a5.5 5.5 0 0 1 5.5 5.5a5.5 5.5 0 0 1-5.5 5.5H11"></path>',
			'percent'   => '<line x1="19" x2="5" y1="5" y2="19"></line><circle cx="6.5" cy="6.5" r="2.5"></circle><circle cx="17.5" cy="17.5" r="2.5"></circle>',
			'wifi-off'  => '<path d="M12 20h.01"></path><path d="M8.5 16.429a5 5 0 0 1 7 0"></path><path d="M5 12.859a10 10 0 0 1 5.17-2.69"></path><path d="M19 12.859a10 10 0 0 0-2.007-1.523"></path><path d="M2 8.82a15 15 0 0 1 4.177-2.643"></path><path d="M22 8.82a15 15 0 0 0-11.288-3.764"></path><path d="m2 2 20 20"></path>',
			'zap'       => '<path d="M4 14a1 1 0 0 1-.78-1.63l9.9-10.2a.5.5 0 0 1 .86.46l-1.92 6.02A1 1 0 0 0 13 10h7a1 1 0 0 1 .78 1.63l-9.9 10.2a.5.5 0 0 1-.86-.46l1.92-6.02A1 1 0 0 0 11 14z"></path>',
			'sparkles'  => '<path d="M11.017 2.814a1 1 0 0 1 1.966 0l1.051 5.558a2 2 0 0 0 1.594 1.594l5.558 1.051a1 1 0 0 1 0 1.966l-5.558 1.051a2 2 0 0 0-1.594 1.594l-1.051 5.558a1 1 0 0 1-1.966 0l-1.051-5.558a2 2 0 0 0-1.594-1.594l-5.558-1.051a1 1 0 0 1 0-1.966l5.558-1.051a2 2 0 0 0 1.594-1.594z"></path><path d="M20 2v4"></path><path d="M22 4h-4"></path><circle cx="4" cy="20" r="2"></circle>',
		);
		if ( ! isset( $paths[ $name ] ) ) {
			return '';
		}
		$svg = '<svg class="aabc-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[ $name ] . '</svg>';
		return wp_kses(
			$svg,
			array(
				'svg'    => array( 'class' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true, 'focusable' => true ),
				'path'   => array( 'd' => true ),
				'circle' => array( 'cx' => true, 'cy' => true, 'r' => true ),
				'rect'   => array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true ),
				'line'   => array( 'x1' => true, 'x2' => true, 'y1' => true, 'y2' => true ),
			)
		);
	}

	/** A glass notice box with its title (site removed from the account, and the like). */
	private function card_notice( $tone, $title, $body ) {
		echo '<div class="aabc-notice aabc-tone--' . esc_attr( 'warning' === $tone ? 'warning' : 'steel' ) . '" role="note"><span class="aabc-ags__glow" aria-hidden="true"></span><span class="aabc-ags__line" aria-hidden="true"></span><span class="aabc-tile">' . self::icon( 'alert' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<div class="aabc-notice__body"><strong>' . esc_html( $title ) . '</strong><p>' . esc_html( $body ) . '</p></div></div>';
	}

	/** A numbered step as a glass group: the number in the orb, the title and its content. */
	private static function step_open( $n, $title, $state = 'todo' ) {
		echo '<li class="aabc-group aabc-step-card aabc-tone--' . esc_attr( 'done' === $state ? 'success' : 'ember' ) . ( 'current' === $state ? ' is-lit' : '' ) . '"><span class="aabc-orb aabc-orb--num" aria-hidden="true">' . esc_html( (string) $n ) . '</span><div class="aabc-step-card__body"><h3>' . esc_html( $title ) . '</h3>';
	}

	private static function step_close() {
		echo '</div></li>';
	}

	private function card_connect( $intro ) {
		$host     = AABC_Connector::home_host();
		$local    = AABC_Connector::is_local_host( $host );
		$register = AABC_Api_Client::base() . '/register?utm_source=wordpress-plugin&utm_medium=plugin&utm_campaign=wp-install';
		self::ags_open( 'aabc-connect', 'plug', 'AntiAdBlock Core', $intro ? __( 'Detect ad blockers and recover your ad revenue', 'antiadblockcore' ) : __( 'Connect your AntiAdBlock Core account', 'antiadblockcore' ), 'ember', '', 'aabc-connect' );
		if ( $intro ) {
			echo '<p class="aabc-desc">' . esc_html__( 'AntiAdBlock Core detects ad blockers on your pages and shows visitors who use one a message asking them to allow ads. Connect this site with your account: the plugin verifies the domain and installs the script for you. Nothing is sent anywhere until you click the button below.', 'antiadblockcore' ) . '</p>';
			echo '<ol class="aabc-steps-grid">';
			self::step_open( 1, __( 'Open AntiAdBlock Core', 'antiadblockcore' ) );
			echo '<p>' . esc_html__( 'Click the button below: AntiAdBlock Core opens in a new tab.', 'antiadblockcore' ) . '</p>';
			self::step_close();
			self::step_open( 2, __( 'Sign in, or create your free account', 'antiadblockcore' ) );
			echo '<p>' . esc_html__( 'Sign in (or create your free account, no payment method needed) and approve the connection.', 'antiadblockcore' ) . '</p>';
			self::step_close();
			self::step_open( 3, __( 'Approve the connection', 'antiadblockcore' ) );
			echo '<p>' . esc_html__( 'Come back here: the plugin verifies your domain and the script goes live on every page.', 'antiadblockcore' ) . '</p>';
			self::step_close();
			echo '</ol>';
		}
		if ( $local ) {
			echo '<div class="aabc-group aabc-tone--warning" data-notice><span class="aabc-tile">' . self::icon( 'alert' ) . '</span><p>' . esc_html( self::message_for( 'local_site' ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		}
		$start = array(
			'on'    => true,
			'class' => 'aabc-lqbtn--lg',
			'attrs' => array( 'data-aabc-action' => 'start', 'data-aabc-busy' => __( 'Opening AntiAdBlock Core…', 'antiadblockcore' ) ),
		);
		if ( $local ) {
			$start['attrs']['disabled'] = 'disabled';
		}
		echo '<div class="aabc-connect__cta">' . self::lqbtn( __( 'Click here to connect your AntiAdBlock Core account', 'antiadblockcore' ), 'plug', $start ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		echo '<div class="aabc-connect__signup"><span class="aabc-label">' . esc_html__( 'No account yet?', 'antiadblockcore' ) . '</span>';
		echo self::lqbtn( __( 'Create your free account', 'antiadblockcore' ), 'user-plus', array( 'href' => $register, 'external' => true, 'tone' => 'success' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		echo self::pulse( 'success', __( 'Free plan, no payment method required', 'antiadblockcore' ), false ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pulse() escapes.
		echo '<p class="aabc-hint aabc-hint--block">' . esc_html__( 'What is sent when you connect: this site\'s address and name, the WordPress, PHP and plugin versions, your admin language and whether the site is a multisite, a subfolder install or a non-production environment. Nothing else.', 'antiadblockcore' ) . ' <a href="' . esc_url( AABC_Api_Client::base() . '/privacy' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Privacy', 'antiadblockcore' ) . '</a></p>';
		self::ags_close();
	}

	private function card_waiting( $p ) {
		$domain  = AABC_Connector::home_host();
		$blocked = isset( $p['blocked'] ) && is_array( $p['blocked'] ) ? $p['blocked'] : null;
		$cancel  = self::lqbtn( __( 'Cancel', 'antiadblockcore' ), 'power', array( 'tone' => 'alarm', 'attrs' => array( 'data-aabc-action' => 'cancel' ) ) );
		self::ags_open( 'aabc-waiting', 'plug', 'AntiAdBlock Core', __( 'Connect your AntiAdBlock Core account', 'antiadblockcore' ), 'ember', $cancel, 'aabc-waiting' );
		echo '<div data-aabc-waiting="1">';
		echo '<p class="aabc-desc">' . esc_html__( 'Finish in the AntiAdBlock Core tab. This page updates by itself as soon as you approve.', 'antiadblockcore' ) . '</p>';

		if ( $blocked && 'site_limit' === $blocked['reason'] ) {
			$max  = null !== $blocked['maxSites'] ? (int) $blocked['maxSites'] : 1;
			$used = null !== $blocked['sitesUsed'] ? (int) $blocked['sitesUsed'] : $max;
			echo '<div class="aabc-group aabc-tone--warning aabc-blocked-box" data-notice role="alert"><span class="aabc-tile">' . self::icon( 'alert' ) . '</span><div class="aabc-notice__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
			echo '<strong>' . esc_html__( 'You have reached the site limit of your account', 'antiadblockcore' ) . '</strong>';
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: plan name, 2: sites included in the plan, 3: sites in use, 4: domain */
					_n(
						'Your %1$s plan includes %2$s site and you are already using %3$s. Upgrade your plan to add %4$s, or remove a site you no longer use.',
						'Your %1$s plan includes %2$s sites and you are already using %3$s. Upgrade your plan to add %4$s, or remove a site you no longer use.',
						$max,
						'antiadblockcore'
					),
					! empty( $blocked['planName'] ) ? $blocked['planName'] : __( 'current', 'antiadblockcore' ),
					number_format_i18n( $max ),
					number_format_i18n( $used ),
					$domain
				)
			) . '</p>';
			echo '<p>' . esc_html__( 'Then go back to the AntiAdBlock Core tab and connect: this page keeps waiting.', 'antiadblockcore' ) . '</p>';
			echo '<div class="aabc-blocked-box__actions">' . self::lqbtn( __( 'Upgrade plan', 'antiadblockcore' ), 'zap', array( 'href' => $blocked['upgradeUrl'], 'external' => true, 'on' => true ) ) . self::lqbtn( __( 'Manage my sites', 'antiadblockcore' ), 'globe', array( 'href' => $blocked['sitesUrl'], 'external' => true, 'tone' => 'steel' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
			echo '</div></div>';
		} elseif ( $blocked && 'taken' === $blocked['reason'] ) {
			echo '<div class="aabc-group aabc-tone--warning aabc-blocked-box" data-notice role="alert"><span class="aabc-tile">' . self::icon( 'alert' ) . '</span><div class="aabc-notice__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
			echo '<strong>' . esc_html__( 'This domain belongs to another AntiAdBlock Core account', 'antiadblockcore' ) . '</strong>';
			/* translators: %s: domain */
			echo '<p>' . esc_html( sprintf( __( '%s is already registered by another account, so it cannot be added to yours. Sign in with the account that owns it, or contact support from your dashboard if the domain is yours.', 'antiadblockcore' ), $domain ) ) . '</p>';
			echo '</div></div>';
		}

		echo '<ol class="aabc-steps-grid">';
		self::step_open( 1, __( 'Open AntiAdBlock Core', 'antiadblockcore' ), 'current' );
		echo '<p>' . esc_html__( 'If the tab did not open, or you closed it, open it again here:', 'antiadblockcore' ) . '</p>';
		echo self::lqbtn( __( 'Click here to connect your AntiAdBlock Core account', 'antiadblockcore' ), 'plug', array( 'href' => $p['verify_url'], 'external' => true, 'on' => true, 'class' => 'aabc-lqbtn--wrap' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		self::step_close();
		self::step_open( 2, __( 'Sign in, or create your free account', 'antiadblockcore' ), 'current' );
		echo '<p>' . esc_html__( 'Use your AntiAdBlock Core account. New here?', 'antiadblockcore' ) . '</p>';
		echo self::lqbtn( __( 'Create your free account', 'antiadblockcore' ), 'user-plus', array( 'href' => $p['register_url'], 'external' => true, 'tone' => 'success' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- lqbtn() escapes.
		self::step_close();
		self::step_open( 3, __( 'Approve the connection', 'antiadblockcore' ), 'current' );
		echo '<p>' . esc_html__( 'The page shows this same security code. Check it matches and click Connect:', 'antiadblockcore' ) . '</p>';
		echo '<div class="aabc-codecell"><span class="aabc-tile aabc-tone--success">' . self::icon( 'shield' ) . '</span><code>' . esc_html( $p['user_code_display'] ) . '</code></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		echo '<p class="aabc-hint">' . esc_html__( 'You do not need to type it: it only confirms that the request you approve is this one.', 'antiadblockcore' ) . '</p>';
		self::step_close();
		echo '</ol>';

		echo '<div class="aabc-waiting__status">' . self::pulse( 'ember', __( 'Waiting for your approval… The request expires in 30 minutes.', 'antiadblockcore' ), true ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pulse() escapes.
		echo '</div>';
		self::ags_close();
	}

	private function card_reconnect( $site, $state ) {
		// The message follows the mark, not the last error: a revocation noted by
		// an older version (no mark) keeps serving, and a reconnection started and
		// cancelled after a revocation is still stopped.
		$c       = AABC_Connector::instance();
		$code    = $c->is_revoked() ? 'revoked' : ( empty( $state['last_error'] ) || 'revoked' === $state['last_error'] ? 'reconnect_required' : $state['last_error'] );
		$actions = self::lqbtn( __( 'Forget this connection', 'antiadblockcore' ), 'power', array( 'tone' => 'alarm', 'attrs' => array( 'data-aabc-action' => 'disconnect' ) ) )
			. self::lqbtn( __( 'Reconnect', 'antiadblockcore' ), 'plug', array( 'on' => true, 'attrs' => array( 'data-aabc-action' => 'start' ) ) );
		self::ags_open( 'aabc-reconnect', 'plug', $site['domain'], __( 'Reconnect required', 'antiadblockcore' ), 'warning', $actions );
		echo '<p class="aabc-desc aabc-desc--last">' . esc_html( self::message_for( $code ) ) . '</p>';
		// The plugin cannot take back a tag pasted by hand into the theme.
		$settings = $c->settings();
		if ( $c->is_revoked() && 'manual' === $settings['mode'] ) {
			echo '<div class="aabc-group aabc-tone--warning" data-notice><span class="aabc-tile">' . self::icon( 'alert' ) . '</span><p>' . esc_html__( 'The tag you pasted by hand is still in your theme: remove it there too if the script should stop.', 'antiadblockcore' ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes through wp_kses().
		}
		self::ags_close();
	}

	/** Third-party site whose domain is not verified yet. */
	private function section_verify( $site, $state ) {
		$hint = isset( $state['last_hint'] ) ? $state['last_hint'] : null;
		self::ags_open( 'aabc-verify', 'globe', __( 'Configuration', 'antiadblockcore' ), __( 'Verifying your domain', 'antiadblockcore' ), 'warning' );
		echo '<p class="aabc-desc">' . sprintf(
			/* translators: 1: domain, 2: masked email */
			esc_html__( '%1$s is linked to the account %2$s. The plugin printed the verification tag on your pages; AntiAdBlock Core needs to read it once.', 'antiadblockcore' ),
			'<strong>' . esc_html( $site['domain'] ) . '</strong>',
			'<code>' . esc_html( $site['emailMasked'] ) . '</code>'
		) . '</p>';
		if ( $hint ) {
			echo '<p class="aabc-warn">' . esc_html( self::message_for( 'hint_' . $hint ) ) . '</p>';
		}
		echo '<p class="aabc-actions"><button type="button" class="button button-primary" data-aabc-action="verify">' . esc_html__( 'Check now', 'antiadblockcore' ) . '</button></p>';

		$subdir = AABC_Connector::is_subdirectory_install();
		if ( $subdir || 'meta_not_found' === $hint ) {
			$file = 'antiadblockcore-' . $site['verifyToken'] . '.txt';
			$root = 'https://' . preg_replace( '/^www\./', '', $site['domain'] ) . '/';
			echo '<details class="aabc-manual"' . ( $subdir ? ' open' : '' ) . '><summary>' . esc_html__( 'Manual verification (WordPress in a subfolder)', 'antiadblockcore' ) . '</summary>';
			echo '<p>' . esc_html__( 'The check reads the root of your domain, which is not served by this WordPress. Do one of these and click Check now:', 'antiadblockcore' ) . '</p>';
			echo '<ol><li>' . sprintf(
				/* translators: 1: file name, 2: root URL */
				esc_html__( 'Upload a text file named %1$s to the root of %2$s containing this line:', 'antiadblockcore' ),
				'<code>' . esc_html( $file ) . '</code>',
				'<code>' . esc_html( $root ) . '</code>'
			) . ' <code>' . esc_html( $site['verifyToken'] ) . '</code> <button type="button" class="button button-small" data-aabc-copy="' . esc_attr( $site['verifyToken'] ) . '">' . esc_html__( 'Copy', 'antiadblockcore' ) . '</button></li>';
			$meta = '<meta name="antiadblockcore-verification" content="' . $site['verifyToken'] . '">';
			echo '<li>' . esc_html__( 'Or add this tag inside <head> of the home page served at the root:', 'antiadblockcore' ) . ' <code>' . esc_html( $meta ) . '</code> <button type="button" class="button button-small" data-aabc-copy="' . esc_attr( $meta ) . '">' . esc_html__( 'Copy', 'antiadblockcore' ) . '</button></li></ol>';
			echo '</details>';
		}
		self::ags_close();
	}

	/** [label, css class] for a page check result. */
	private function check_result_label( $result, $status ) {
		switch ( $result ) {
			case 'present':
				return array( __( 'Script detected', 'antiadblockcore' ), 'success' );
			case 'missing':
				return array( __( 'Script missing', 'antiadblockcore' ), 'red' );
			case 'old':
				return array( __( 'Old address (purge the cache)', 'antiadblockcore' ), 'warning' );
			case 'excluded':
				return array( __( 'Excluded, no script (as expected)', 'antiadblockcore' ), 'muted' );
			case 'excluded_tag':
				return array( __( 'Excluded, but the script is there', 'antiadblockcore' ), 'warning' );
			default:
				return array(
					$status
						/* translators: %d: HTTP status code */
						? sprintf( __( 'Could not check (HTTP %d)', 'antiadblockcore' ), $status )
						: __( 'Could not check (no response)', 'antiadblockcore' ),
					'muted',
				);
		}
	}

}
