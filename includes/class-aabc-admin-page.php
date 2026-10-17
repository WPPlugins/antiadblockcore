<?php
/**
 * Settings > AntiAdBlock Core: the single settings page, its REST endpoints
 * (nonce-protected, manage_options only) and the one-time activation notice.
 *
 * Connected layout, top to bottom: header (site, account, delivery, status),
 * first-party setup steps or domain verification while pending, protection
 * switch and page check, this month, dashboard shortcuts, settings (delivery
 * mode, insertion, exclusions) and the "paste it by hand" banner.
 *
 * @package AntiAdBlockCore
 */

defined( 'ABSPATH' ) || exit;

class AABC_Admin_Page {

	const PAGE = 'antiadblock-core';
	const REST_NS = 'antiadblock-core/v1';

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
					'hideCode'          => __( 'Hide code', 'antiadblockcore' ),
					'openingTab'        => __( 'Opening AntiAdBlock Core…', 'antiadblockcore' ),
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
		$routes = array( 'start', 'connect/poll', 'cancel', 'verify', 'refresh', 'check', 'disconnect', 'settings', 'pagecheck', 'pause', 'resume', 'protection', 'delivery' );
		foreach ( $routes as $route ) {
			register_rest_route(
				self::REST_NS,
				'/' . $route,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'rest_' . str_replace( '/', '_', $route ) ),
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

	public static function rest_protection( WP_REST_Request $req ) {
		AABC_Connector::instance()->set_protection( rest_sanitize_boolean( $req->get_param( 'on' ) ) );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function rest_delivery( WP_REST_Request $req ) {
		$mode = strtoupper( sanitize_text_field( (string) $req->get_param( 'mode' ) ) );
		$r    = AABC_Connector::instance()->set_delivery( $mode );
		return rest_ensure_response( array( 'ok' => $r['ok'], 'code' => $r['code'], 'message' => self::message_for( $r['code'], $r ), 'stay' => true ) );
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
		$input = array(
			'skip_logged_in' => $req->get_param( 'skip_logged_in' ),
			'excluded'       => $req->get_param( 'excluded' ),
		);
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
			case 'delivery_third':
				return __( 'Delivery switched to third-party. The plugin now inserts the third-party tag.', 'antiadblockcore' );
			case 'delivery_unsupported':
				return __( 'The delivery mode cannot be changed from here yet. Change it in the site settings of the dashboard.', 'antiadblockcore' );
			case 'site_paused_by_plan':
				return __( 'This site is paused by your plan\'s site limit. Activate it in the dashboard first.', 'antiadblockcore' );
			default:
				return __( 'Something went wrong. Try again in a moment.', 'antiadblockcore' );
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
		echo '<div class="wrap aabc-wrap">';
		echo '<div class="aabc-brand"><h1>AntiAdBlock Core</h1><span class="aabc-version">v' . esc_html( AABC_VERSION ) . '</span></div>';
		echo '<div id="aabc-flash" class="notice" hidden><p></p></div>';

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
		$links    = $view && isset( $view['links'] ) && is_array( $view['links'] ) ? $view['links'] : array();

		$this->section_header( $site, $view, $d, $status, $links );
		$this->notices( $view, $state );

		if ( $d['fp_pending'] ) {
			$this->section_first_party( $site, $view, $d, $links );
		} elseif ( ! $verified ) {
			$this->section_verify( $site, $state );
		}
		if ( AABC_Connector::is_serving( $site ) ) {
			$this->section_protection( $settings, $state );
		}
		if ( $view ) {
			$this->section_stats( $view, $links );
			$this->section_links( $links );
		}
		$this->section_settings( $settings, $d, $links );
		$this->section_manual_code( $site, $d, $verified );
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
		if ( 'paused' === $eff ) {
			return array( 'paused', __( 'Paused', 'antiadblockcore' ), 'warning', __( 'This site is paused in the dashboard (by hand, or because the account holds more sites than the plan allows), so the script is not served.', 'antiadblockcore' ) );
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
		if ( $d['keep_third'] && 'expired' === $d['error'] ) {
			return array( 'switching', __( 'Active · third-party for now', 'antiadblockcore' ), 'warning', __( 'The first-party subdomain expired, so the third-party tag keeps serving. Reserve it again below to finish first-party delivery.', 'antiadblockcore' ) );
		}
		if ( $d['keep_third'] ) {
			return array( 'switching', __( 'Active · third-party for now', 'antiadblockcore' ), 'ok', __( 'The third-party tag keeps serving until the first-party DNS record below is active; then the plugin switches by itself.', 'antiadblockcore' ) );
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

	private function section_header( $site, $view, $d, $status, $links ) {
		if ( $d['fp_active'] ) {
			$delivery = __( 'First-party', 'antiadblockcore' );
			/* translators: %s: hostname */
			$sub = sprintf( __( 'from %s', 'antiadblockcore' ), $d['host'] );
		} elseif ( $d['fp_pending'] ) {
			$delivery = __( 'First-party', 'antiadblockcore' );
			$sub      = __( 'subdomain not active yet', 'antiadblockcore' );
		} else {
			$delivery = __( 'Third-party', 'antiadblockcore' );
			$sub      = __( 'from antiadblockcore.com', 'antiadblockcore' );
		}
		echo '<section class="aabc-card aabc-hero" aria-labelledby="aabc-hero-title">';
		echo '<div class="aabc-hero__bar"><h2 id="aabc-hero-title" class="aabc-eyebrow">' . esc_html__( 'Overview', 'antiadblockcore' ) . '</h2>';
		echo '<div class="aabc-hero__actions">';
		echo '<button type="button" class="button" data-aabc-action="check" data-aabc-busy="' . esc_attr__( 'Checking…', 'antiadblockcore' ) . '">' . esc_html__( 'Check', 'antiadblockcore' ) . '</button>';
		echo '<a class="aabc-guide" href="' . esc_url( self::guide_url( $links ) ) . '" target="_blank" rel="noopener"><span class="aabc-q" aria-hidden="true">?</span> ' . esc_html__( 'Guide', 'antiadblockcore' ) . '</a>';
		echo '</div></div>';
		echo '<dl class="aabc-facts">';
		echo '<div class="aabc-fact"><dt>' . esc_html__( 'Site', 'antiadblockcore' ) . '</dt><dd><strong>' . esc_html( $site['domain'] ) . '</strong></dd></div>';
		echo '<div class="aabc-fact aabc-fact--account"><dt>' . esc_html__( 'Account', 'antiadblockcore' ) . '</dt><dd><code>' . esc_html( $site['emailMasked'] ) . '</code></dd></div>';
		echo '<div class="aabc-fact"><dt>' . esc_html__( 'Delivery', 'antiadblockcore' ) . '</dt><dd><strong>' . esc_html( $delivery ) . '</strong><span class="aabc-fact__sub">' . esc_html( $sub ) . '</span></dd></div>';
		echo '<div class="aabc-fact"><dt>' . esc_html__( 'Status', 'antiadblockcore' ) . '</dt><dd><span class="aabc-pill aabc-pill--' . esc_attr( $status[2] ) . '"><span class="aabc-dot" aria-hidden="true"></span>' . esc_html( $status[1] ) . '</span></dd></div>';
		echo '</dl>';
		echo '<p class="aabc-hero__detail">' . esc_html( $status[3] ) . '</p>';
		echo '</section>';
	}

	private function notices( $view, $state ) {
		if ( ! empty( $state['maintenance'] ) ) {
			echo '<p class="aabc-warn">' . esc_html( self::message_for( 'plugin_api_disabled' ) ) . '</p>';
		} elseif ( ! empty( $state['network_error'] ) ) {
			echo '<p class="aabc-warn">' . esc_html( self::message_for( 'network' ) ) . '</p>';
		} elseif ( 'account_inactive' === ( isset( $state['last_error'] ) ? $state['last_error'] : '' ) ) {
			echo '<p class="aabc-warn">' . esc_html( self::message_for( 'account_inactive' ) ) . '</p>';
		}
		if ( ! $view ) {
			echo '<p class="aabc-muted">' . esc_html__( 'Status not available right now. The detection script keeps working.', 'antiadblockcore' ) . '</p>';
			return;
		}
		if ( ! empty( $view['api']['minPluginVersion'] ) && version_compare( AABC_VERSION, (string) $view['api']['minPluginVersion'], '<' ) ) {
			echo '<p class="aabc-warn">' . esc_html__( 'A newer version of this plugin is required. Update it from the Plugins screen.', 'antiadblockcore' ) . '</p>';
		}
		if ( ! empty( $view['usage']['exhausted'] ) ) {
			echo '<p class="aabc-warn">' . esc_html__( 'The detection quota of this period is used up: the script pauses until the period renews or the plan is upgraded.', 'antiadblockcore' ) . '</p>';
		}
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

		echo '<section class="aabc-card aabc-card--accent" aria-labelledby="aabc-fp-title">';
		echo '<h2 id="aabc-fp-title">' . esc_html__( 'Finish first-party delivery', 'antiadblockcore' ) . '</h2>';
		echo '<p>' . esc_html__( 'With first-party delivery the script loads from a subdomain of your own site, so it stays first-party for ad blockers. It takes one DNS record at your domain provider.', 'antiadblockcore' ) . '</p>';
		if ( $d['keep_third'] ) {
			echo '<p class="aabc-note">' . esc_html__( 'Meanwhile the third-party tag keeps serving, so the site stays protected while you set this up.', 'antiadblockcore' ) . '</p>';
		} else {
			echo '<p class="aabc-note aabc-note--warn">' . esc_html__( 'No script is served until the record is active: first-party was chosen when the site was connected, so the third-party tag is not used.', 'antiadblockcore' ) . '</p>';
		}

		// Terminal: the record was not created in time and the subdomain was released.
		// Asking for first-party again reserves it anew; checking the DNS would not.
		if ( 'expired' === $error ) {
			echo '<p class="aabc-warn">' . esc_html__( 'The subdomain reserved for this site expired because the DNS record was not created in time. Reserve it again to see the record to create.', 'antiadblockcore' ) . '</p>';
			if ( AABC_Connector::instance()->server_supports( 'delivery-switch' ) ) {
				echo '<p class="aabc-actions"><button type="button" class="button button-primary" data-aabc-action="delivery" data-aabc-body="' . esc_attr( wp_json_encode( array( 'mode' => 'FIRST_PARTY' ) ) ) . '">' . esc_html__( 'Reserve the subdomain again', 'antiadblockcore' ) . '</button></p>';
			} elseif ( ! empty( $links['settings'] ) ) {
				echo '<p class="aabc-actions"><a class="button button-primary" href="' . esc_url( $links['settings'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Site settings', 'antiadblockcore' ) . '</a></p>';
			}
			echo '</section>';
			return;
		}

		if ( '' === $host || '' === $name || '' === $target ) {
			echo '<p><span class="aabc-spinner"></span> ' . esc_html__( 'We are reserving the subdomain your script will be served from. Press Check in a moment to see the DNS record to create.', 'antiadblockcore' ) . '</p>';
			echo '<p class="aabc-actions"><button type="button" class="button button-primary" data-aabc-action="check">' . esc_html__( 'Check', 'antiadblockcore' ) . '</button></p>';
			echo '</section>';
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
			$this->grey_cloud_note();
			if ( 'cname_wrong' === $error ) {
				echo '<p class="aabc-warn">' . esc_html__( 'We found a record with that name, but it does not point to the target above. Check the target, and on Cloudflare make sure the record is DNS only (grey cloud).', 'antiadblockcore' ) . '</p>';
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
			echo '<p class="aabc-warn">' . esc_html__( 'This domain cannot use first-party delivery through DNS. Contact support and we will offer you another way; meanwhile you can switch to third-party in the settings below.', 'antiadblockcore' );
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
		echo '</section>';
	}

	private function step_badge( $state ) {
		if ( 'done' === $state ) {
			return '<span class="aabc-badge aabc-badge--ok">' . esc_html__( 'Done', 'antiadblockcore' ) . '</span>';
		}
		if ( 'current' === $state ) {
			return '<span class="aabc-badge aabc-badge--warn">' . esc_html__( 'Pending', 'antiadblockcore' ) . '</span>';
		}
		return '';
	}

	/** Highlighted note: on Cloudflare the record has to be "DNS only" (grey cloud). */
	private function grey_cloud_note() {
		$cloud   = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"></path></svg>';
		$allowed = array(
			'svg'  => array( 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true, 'focusable' => true ),
			'path' => array( 'd' => true ),
		);
		$icon    = wp_kses( $cloud, $allowed );
		echo '<div class="aabc-cf" role="note">';
		echo '<span class="aabc-cf__icon">' . $icon . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $icon ya pasó por wp_kses.
		echo '<div><strong>' . esc_html__( 'Is your DNS on Cloudflare? Set this record to DNS only (grey cloud).', 'antiadblockcore' ) . '</strong>';
		echo esc_html__( 'A proxied record (orange cloud) does not pass the check. Click the orange cloud next to the record until it turns grey, then save.', 'antiadblockcore' );
		echo '<span class="aabc-cf__flow"><span class="aabc-cf__orange">' . $icon . ' ' . esc_html__( 'Proxied', 'antiadblockcore' ) . '</span><span class="aabc-cf__arrow">&rarr;</span><span class="aabc-cf__grey">' . $icon . ' ' . esc_html__( 'DNS only', 'antiadblockcore' ) . '</span></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $icon ya pasó por wp_kses.
		echo '</div></div>';
	}

	private function card_notice( $tone, $title, $body ) {
		echo '<div class="aabc-card aabc-card--' . esc_attr( $tone ) . '"><h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $body ) . '</p></div>';
	}

	/** Small inline icons (stroke, currentColor), escaped through wp_kses() when printed. */
	private static function icon( $name ) {
		$paths = array(
			'plug'      => '<path d="M12 22v-5"></path><path d="M9 8V2"></path><path d="M15 8V2"></path><path d="M18 8v5a4 4 0 0 1-4 4h-4a4 4 0 0 1-4-4V8Z"></path>',
			'user-plus' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M19 8v6"></path><path d="M22 11h-6"></path>',
			'external'  => '<path d="M15 3h6v6"></path><path d="M10 14 21 3"></path><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path>',
			'alert'     => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"></path><path d="M12 9v4"></path><path d="M12 17h.01"></path>',
			'shield'    => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"></path><path d="m9 12 2 2 4-4"></path>',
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
			)
		);
	}

	private function card_connect( $intro ) {
		$host     = AABC_Connector::home_host();
		$local    = AABC_Connector::is_local_host( $host );
		$register = AABC_Api_Client::base() . '/register?utm_source=wordpress-plugin&utm_medium=plugin&utm_campaign=wp-install';
		echo '<div class="aabc-card aabc-connect">';
		if ( $intro ) {
			echo '<h2>' . esc_html__( 'Detect ad blockers and recover your ad revenue', 'antiadblockcore' ) . '</h2>';
			echo '<p>' . esc_html__( 'AntiAdBlock Core detects ad blockers on your pages and shows visitors who use one a message asking them to allow ads. Connect this site with your account: the plugin verifies the domain and installs the script for you. Nothing is sent anywhere until you click the button below.', 'antiadblockcore' ) . '</p>';
			echo '<ol class="aabc-steps"><li>' . esc_html__( 'Click the button below: AntiAdBlock Core opens in a new tab.', 'antiadblockcore' ) . '</li><li>' . esc_html__( 'Sign in (or create your free account, no payment method needed) and approve the connection.', 'antiadblockcore' ) . '</li><li>' . esc_html__( 'Come back here: the plugin verifies your domain and the script goes live on every page.', 'antiadblockcore' ) . '</li></ol>';
		}
		if ( $local ) {
			echo '<p class="aabc-warn">' . esc_html( self::message_for( 'local_site' ) ) . '</p>';
		}
		echo '<div class="aabc-connect__actions">';
		echo '<button type="button" class="button button-primary button-hero aabc-connect__cta" data-aabc-action="start" data-aabc-busy="' . esc_attr__( 'Opening AntiAdBlock Core…', 'antiadblockcore' ) . '"' . ( $local ? ' disabled' : '' ) . '>' . self::icon( 'plug' ) . '<span>' . esc_html__( 'Click here to connect your AntiAdBlock Core account', 'antiadblockcore' ) . '</span></button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes with wp_kses().
		echo '<div class="aabc-signup"><span class="aabc-signup__q">' . esc_html__( 'No account yet?', 'antiadblockcore' ) . '</span>';
		echo '<a class="aabc-btn-soft" href="' . esc_url( $register ) . '" target="_blank" rel="noopener">' . self::icon( 'user-plus' ) . '<span>' . esc_html__( 'Create your free account', 'antiadblockcore' ) . '</span></a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes with wp_kses().
		echo '<span class="aabc-muted">' . esc_html__( 'Free plan, no payment method required', 'antiadblockcore' ) . '</span>';
		echo '<a class="aabc-guide" href="' . esc_url( self::guide_url( array() ) ) . '" target="_blank" rel="noopener"><span class="aabc-q" aria-hidden="true">?</span> ' . esc_html__( 'Guide', 'antiadblockcore' ) . '</a></div>';
		echo '</div>';
		echo '<p class="aabc-muted">' . esc_html__( 'What is sent when you connect: this site\'s address and name, the WordPress, PHP and plugin versions, your admin language and whether the site is a multisite, a subfolder install or a non-production environment. Nothing else.', 'antiadblockcore' ) . ' <a href="' . esc_url( AABC_Api_Client::base() . '/privacy' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Privacy', 'antiadblockcore' ) . '</a></p>';
		echo '</div>';
	}

	private function card_waiting( $p ) {
		$domain  = AABC_Connector::home_host();
		$blocked = isset( $p['blocked'] ) && is_array( $p['blocked'] ) ? $p['blocked'] : null;
		echo '<div class="aabc-card aabc-card--accent aabc-waiting" data-aabc-waiting="1">';
		echo '<h2>' . esc_html__( 'Connect your AntiAdBlock Core account', 'antiadblockcore' ) . '</h2>';
		echo '<p>' . esc_html__( 'Finish in the AntiAdBlock Core tab. This page updates by itself as soon as you approve.', 'antiadblockcore' ) . '</p>';

		if ( $blocked && 'site_limit' === $blocked['reason'] ) {
			$max  = null !== $blocked['maxSites'] ? (int) $blocked['maxSites'] : 1;
			$used = null !== $blocked['sitesUsed'] ? (int) $blocked['sitesUsed'] : $max;
			echo '<div class="aabc-blocked" role="alert"><span class="aabc-blocked__icon">' . self::icon( 'alert' ) . '</span><div class="aabc-blocked__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes with wp_kses().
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
			echo '<p class="aabc-muted">' . esc_html__( 'Then go back to the AntiAdBlock Core tab and connect: this page keeps waiting.', 'antiadblockcore' ) . '</p>';
			echo '<p class="aabc-actions"><a class="button button-primary" href="' . esc_url( $blocked['upgradeUrl'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Upgrade plan', 'antiadblockcore' ) . '</a> ';
			echo '<a class="button" href="' . esc_url( $blocked['sitesUrl'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Manage my sites', 'antiadblockcore' ) . '</a></p>';
			echo '</div></div>';
		} elseif ( $blocked && 'taken' === $blocked['reason'] ) {
			echo '<div class="aabc-blocked" role="alert"><span class="aabc-blocked__icon">' . self::icon( 'alert' ) . '</span><div class="aabc-blocked__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes with wp_kses().
			echo '<strong>' . esc_html__( 'This domain belongs to another AntiAdBlock Core account', 'antiadblockcore' ) . '</strong>';
			/* translators: %s: domain */
			echo '<p>' . esc_html( sprintf( __( '%s is already registered by another account, so it cannot be added to yours. Sign in with the account that owns it, or contact support from your dashboard if the domain is yours.', 'antiadblockcore' ), $domain ) ) . '</p>';
			echo '</div></div>';
		}

		echo '<ol class="aabc-steps-v aabc-steps-v--compact">';
		echo '<li class="aabc-step is-current"><span class="aabc-step__mark" aria-hidden="true"></span><div class="aabc-step__body">';
		echo '<h3>' . esc_html__( 'Open AntiAdBlock Core', 'antiadblockcore' ) . '</h3>';
		echo '<p class="aabc-muted">' . esc_html__( 'If the tab did not open, or you closed it, open it again here:', 'antiadblockcore' ) . '</p>';
		echo '<p><a class="button button-primary aabc-connect__cta" href="' . esc_url( $p['verify_url'] ) . '" target="_blank" rel="noopener">' . self::icon( 'external' ) . '<span>' . esc_html__( 'Click here to connect your AntiAdBlock Core account', 'antiadblockcore' ) . '</span></a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes with wp_kses().
		echo '</div></li>';
		echo '<li class="aabc-step is-current"><span class="aabc-step__mark" aria-hidden="true"></span><div class="aabc-step__body">';
		echo '<h3>' . esc_html__( 'Sign in, or create your free account', 'antiadblockcore' ) . '</h3>';
		echo '<p class="aabc-signup"><span class="aabc-muted">' . esc_html__( 'Use your AntiAdBlock Core account. New here?', 'antiadblockcore' ) . '</span> <a class="aabc-btn-soft" href="' . esc_url( $p['register_url'] ) . '" target="_blank" rel="noopener">' . self::icon( 'user-plus' ) . '<span>' . esc_html__( 'Create your free account', 'antiadblockcore' ) . '</span></a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes with wp_kses().
		echo '</div></li>';
		echo '<li class="aabc-step is-current"><span class="aabc-step__mark" aria-hidden="true"></span><div class="aabc-step__body">';
		echo '<h3>' . esc_html__( 'Approve the connection', 'antiadblockcore' ) . '</h3>';
		echo '<p>' . esc_html__( 'The page shows this same security code. Check it matches and click Connect:', 'antiadblockcore' ) . '</p>';
		echo '<div class="aabc-codechip"><span class="aabc-codechip__icon">' . self::icon( 'shield' ) . '</span><code>' . esc_html( $p['user_code_display'] ) . '</code></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon() escapes with wp_kses().
		echo '<p class="aabc-muted">' . esc_html__( 'You do not need to type it: it only confirms that the request you approve is this one.', 'antiadblockcore' ) . '</p>';
		echo '</div></li>';
		echo '</ol>';

		echo '<p class="aabc-waiting__status"><span class="aabc-spinner"></span> ' . esc_html__( 'Waiting for your approval… The request expires in 30 minutes.', 'antiadblockcore' ) . ' <button type="button" class="button-link aabc-danger" data-aabc-action="cancel">' . esc_html__( 'Cancel', 'antiadblockcore' ) . '</button></p>';
		echo '</div>';
	}

	private function card_reconnect( $site, $state ) {
		// The message follows the mark, not the last error: a revocation noted by
		// an older version (no mark) keeps serving, and a reconnection started and
		// cancelled after a revocation is still stopped.
		$c    = AABC_Connector::instance();
		$code = $c->is_revoked() ? 'revoked' : ( empty( $state['last_error'] ) || 'revoked' === $state['last_error'] ? 'reconnect_required' : $state['last_error'] );
		echo '<div class="aabc-card aabc-card--warning">';
		echo '<h2>' . esc_html__( 'Reconnect required', 'antiadblockcore' ) . '</h2>';
		echo '<p>' . esc_html( self::message_for( $code ) ) . '</p>';
		// The plugin cannot take back a tag pasted by hand into the theme.
		$settings = $c->settings();
		if ( $c->is_revoked() && 'manual' === $settings['mode'] ) {
			echo '<p class="aabc-warn">' . esc_html__( 'The tag you pasted by hand is still in your theme: remove it there too if the script should stop.', 'antiadblockcore' ) . '</p>';
		}
		echo '<p class="aabc-muted">' . esc_html( $site['domain'] ) . '</p>';
		echo '<p class="aabc-actions"><button type="button" class="button button-primary" data-aabc-action="start">' . esc_html__( 'Reconnect', 'antiadblockcore' ) . '</button> <button type="button" class="button-link aabc-danger" data-aabc-action="disconnect">' . esc_html__( 'Forget this connection', 'antiadblockcore' ) . '</button></p>';
		echo '</div>';
	}

	/** Third-party site whose domain is not verified yet. */
	private function section_verify( $site, $state ) {
		$hint = isset( $state['last_hint'] ) ? $state['last_hint'] : null;
		echo '<section class="aabc-card aabc-card--accent" aria-labelledby="aabc-verify-title">';
		echo '<h2 id="aabc-verify-title">' . esc_html__( 'Verifying your domain', 'antiadblockcore' ) . '</h2>';
		echo '<p>' . sprintf(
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
		echo '</section>';
	}

	/** On/off switch and the multi-page check. */
	private function section_protection( $settings, $state ) {
		$on     = 'off' !== $settings['mode'];
		$manual = 'manual' === ( $on ? $settings['mode'] : ( isset( $settings['mode_before_off'] ) ? $settings['mode_before_off'] : 'auto' ) );
		echo '<section class="aabc-card" aria-labelledby="aabc-protection-title">';
		echo '<div class="aabc-row"><div><h2 id="aabc-protection-title">' . esc_html__( 'Ad block protection', 'antiadblockcore' ) . '</h2>';
		echo '<p class="aabc-muted">' . esc_html__( 'Loads the script on every page of this WordPress except the ones excluded in the settings.', 'antiadblockcore' ) . '</p></div>';
		echo '<label class="aabc-switch"><input type="checkbox" role="switch" data-aabc-switch="protection"' . checked( $on, true, false ) . '><span class="aabc-switch__track" aria-hidden="true"></span><span class="aabc-switch__label">' . ( $on ? esc_html__( 'On', 'antiadblockcore' ) : esc_html__( 'Off', 'antiadblockcore' ) ) . '</span></label>';
		echo '</div>';

		if ( ! $on ) {
			echo '<p class="aabc-warn">' . esc_html__( 'Protection is off: the script is not inserted and visitors see no notice. The site stays connected and in your account.', 'antiadblockcore' ) . '</p>';
			echo '</section>';
			return;
		}
		if ( $manual ) {
			echo '<p class="aabc-note">' . esc_html__( 'Manual insertion: this WordPress does not insert the script by itself. The code pasted in your template is the only one running.', 'antiadblockcore' ) . '</p>';
		}

		$check = isset( $state['page_check'] ) && is_array( $state['page_check'] ) ? $state['page_check'] : null;
		echo '<div class="aabc-subsection">';
		echo '<div class="aabc-row"><div><h3>' . esc_html__( 'Installation check', 'antiadblockcore' ) . '</h3>';
		echo '<p class="aabc-muted">' . esc_html__( 'Opens your home page and your latest posts and pages the way an anonymous visitor sees them, and looks for the script on each one. Excluded pages are checked too, to confirm they stay without it.', 'antiadblockcore' ) . '</p></div>';
		echo '<button type="button" class="button" data-aabc-action="pagecheck" data-aabc-busy="' . esc_attr__( 'Checking…', 'antiadblockcore' ) . '">' . esc_html__( 'Check pages', 'antiadblockcore' ) . '</button></div>';
		if ( ! $manual && ! empty( $settings['skip_logged_in'] ) ) {
			$this->logged_in_tip();
		}
		if ( $check && ! empty( $check['rows'] ) ) {
			$counts   = isset( $check['counts'] ) && is_array( $check['counts'] ) ? $check['counts'] : array();
			$included = 0;
			foreach ( array( 'present', 'missing', 'old', 'error' ) as $k ) {
				$included += isset( $counts[ $k ] ) ? (int) $counts[ $k ] : 0;
			}
			$present = isset( $counts['present'] ) ? (int) $counts['present'] : 0;
			$tone    = ! empty( $check['ok'] ) ? 'aabc-ok' : 'aabc-ko';
			echo '<p class="' . esc_attr( $tone ) . ' aabc-check-summary"><strong>' . esc_html(
				sprintf(
					/* translators: 1: pages with the script, 2: pages checked */
					_n( '%1$s of %2$s page has the script.', '%1$s of %2$s pages have the script.', $included, 'antiadblockcore' ),
					number_format_i18n( $present ),
					number_format_i18n( $included )
				)
			) . '</strong> <span class="aabc-muted">' . esc_html(
				/* translators: %s: human time diff */
				sprintf( __( 'Checked %s ago.', 'antiadblockcore' ), human_time_diff( (int) $check['at'] ) )
			) . '</span></p>';
			echo '<div class="aabc-table-wrap"><table class="widefat striped aabc-results"><thead><tr><th>' . esc_html__( 'Page', 'antiadblockcore' ) . '</th><th>' . esc_html__( 'Result', 'antiadblockcore' ) . '</th></tr></thead><tbody>';
			foreach ( $check['rows'] as $row ) {
				list( $label, $class ) = $this->check_result_label( isset( $row['result'] ) ? $row['result'] : 'error', isset( $row['status'] ) ? (int) $row['status'] : 0 );
				$title = ! empty( $row['label'] ) ? $row['label'] : ( untrailingslashit( $row['url'] ) === untrailingslashit( home_url( '/' ) ) ? __( 'Home page', 'antiadblockcore' ) : $row['url'] );
				echo '<tr><td><a href="' . esc_url( $row['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $title ) . '</a><span class="aabc-muted aabc-block">' . esc_html( wp_parse_url( $row['url'], PHP_URL_PATH ) ? wp_parse_url( $row['url'], PHP_URL_PATH ) : '/' ) . '</span></td>';
				echo '<td><span class="aabc-result ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span></td></tr>';
			}
			echo '</tbody></table></div>';
			if ( empty( $check['ok'] ) ) {
				echo '<p class="aabc-muted">' . esc_html__( 'Missing or old address: purge your page cache and check again. Still missing? Your theme or builder may not let the plugin in: use "Not seeing the script?" at the bottom of this page.', 'antiadblockcore' ) . '</p>';
			}
		}
		echo '</div>';
		echo '</section>';
	}

	/** Reminder: with the default settings, a logged-in user who can edit posts never sees the script. */
	private function logged_in_tip() {
		$icon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"></path><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"></path><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"></path><path d="M1 1l22 22"></path></svg>';
		$allowed = array(
			'svg'  => array( 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true, 'focusable' => true ),
			'path' => array( 'd' => true ),
		);
		echo '<div class="aabc-tip" role="note">';
		echo '<span class="aabc-tip__icon">' . wp_kses( $icon, $allowed ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by wp_kses().
		echo '<div class="aabc-tip__body"><strong>' . esc_html__( 'Logged in, you will not see the script', 'antiadblockcore' ) . '</strong>';
		echo '<p>' . esc_html__( 'By default the script does not load for logged-in users who can edit posts (contributors, authors, editors and administrators), so your team never sees the notice and their visits stay out of the stats. You can change it below, in Settings.', 'antiadblockcore' ) . '</p>';
		echo '<p>' . esc_html__( 'To test it yourself, log out or open your site in a private window, with an ad blocker on to see the notice. This check is not affected: it always visits your pages anonymously.', 'antiadblockcore' ) . '</p>';
		echo '<a href="#aabc-skip-logged-in" class="aabc-tip__link" data-aabc-goto="aabc-skip-logged-in">' . esc_html__( 'Go to the setting', 'antiadblockcore' ) . ' &darr;</a>';
		echo '</div></div>';
	}

	/** [label, css class] for a page check result. */
	private function check_result_label( $result, $status ) {
		switch ( $result ) {
			case 'present':
				return array( __( 'Script present', 'antiadblockcore' ), 'is-ok' );
			case 'missing':
				return array( __( 'Script missing', 'antiadblockcore' ), 'is-ko' );
			case 'old':
				return array( __( 'Old address (purge the cache)', 'antiadblockcore' ), 'is-warn' );
			case 'excluded':
				return array( __( 'Excluded, no script (as expected)', 'antiadblockcore' ), 'is-muted' );
			case 'excluded_tag':
				return array( __( 'Excluded, but the script is there', 'antiadblockcore' ), 'is-warn' );
			default:
				return array(
					$status
						/* translators: %d: HTTP status code */
						? sprintf( __( 'Could not check (HTTP %d)', 'antiadblockcore' ), $status )
						: __( 'Could not check (no response)', 'antiadblockcore' ),
					'is-muted',
				);
		}
	}

	private function section_stats( $view, $links ) {
		$s     = isset( $view['site'] ) ? $view['site'] : array();
		$stats = isset( $view['stats']['site'] ) ? $view['stats']['site'] : array();
		$usage = isset( $view['usage'] ) ? $view['usage'] : array();
		$plan  = isset( $view['plan'] ) ? $view['plan'] : array();
		$last_ping = ! empty( $s['lastPingAt'] ) ? strtotime( $s['lastPingAt'] ) : 0;

		echo '<section class="aabc-card" aria-labelledby="aabc-stats-title">';
		echo '<h2 id="aabc-stats-title">' . esc_html__( 'This month', 'antiadblockcore' ) . '</h2>';
		echo '<div class="aabc-grid">';
		echo '<div class="aabc-stat"><span class="aabc-stat__n">' . esc_html( number_format_i18n( isset( $stats['detected'] ) ? (int) $stats['detected'] : 0 ) ) . '</span><span class="aabc-stat__l">' . esc_html__( 'Ad blockers detected', 'antiadblockcore' ) . '</span></div>';
		// A view cached before the update has no recoveries yet: a dash until it refreshes.
		echo '<div class="aabc-stat"><span class="aabc-stat__n">' . ( isset( $stats['recoveries'] ) ? esc_html( number_format_i18n( (int) $stats['recoveries'] ) ) : '–' ) . '</span><span class="aabc-stat__l">' . esc_html__( 'Recoveries', 'antiadblockcore' ) . '</span></div>';
		echo '<div class="aabc-stat"><span class="aabc-stat__n">' . esc_html( number_format_i18n( isset( $stats['requests'] ) ? (int) $stats['requests'] : 0 ) ) . '</span><span class="aabc-stat__l">' . esc_html__( 'Page views checked', 'antiadblockcore' ) . '</span></div>';
		echo '<div class="aabc-stat"><span class="aabc-stat__n">' . ( $last_ping ? esc_html( sprintf( /* translators: %s: human time diff */ __( '%s ago', 'antiadblockcore' ), human_time_diff( $last_ping ) ) ) : '–' ) . '</span><span class="aabc-stat__l">' . esc_html__( 'Last event', 'antiadblockcore' ) . '</span></div>';
		echo '</div>';

		// Quota (account-wide).
		$unlimited = ! empty( $usage['isUnlimited'] );
		$used      = isset( $usage['used'] ) ? (int) $usage['used'] : 0;
		$limit     = isset( $usage['limit'] ) ? (int) $usage['limit'] : 0;
		$pct       = $unlimited ? 0 : min( 100, (int) round( ( isset( $usage['pct'] ) ? (float) $usage['pct'] : 0 ) * 100 ) );
		echo '<div class="aabc-quota"><div class="aabc-quota__row"><span>' . sprintf(
			/* translators: %s: plan name */
			esc_html__( '%s plan', 'antiadblockcore' ),
			esc_html( isset( $plan['name'] ) ? $plan['name'] : '' )
		) . ' · ' . ( $unlimited
			? esc_html__( 'Unlimited detections', 'antiadblockcore' )
			: sprintf( /* translators: 1: used, 2: limit */ esc_html__( '%1$s of %2$s detections this period', 'antiadblockcore' ), esc_html( number_format_i18n( $used ) ), esc_html( number_format_i18n( $limit ) ) )
		) . '</span>';
		if ( ! empty( $plan['upgrade'] ) && ! empty( $links['plan'] ) ) {
			echo '<a class="aabc-link" href="' . esc_url( $links['plan'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Upgrade plan', 'antiadblockcore' ) . '</a>';
		}
		echo '</div>';
		if ( ! $unlimited ) {
			echo '<div class="aabc-bar"><span style="width:' . esc_attr( $pct ) . '%" class="' . ( ! empty( $usage['exhausted'] ) ? 'is-exhausted' : ( ! empty( $usage['warning'] ) ? 'is-warning' : '' ) ) . '"></span></div>';
		}
		echo '</div>';
		echo '</section>';
	}

	private function section_links( $links ) {
		$items = array(
			array( 'stats', __( 'Statistics', 'antiadblockcore' ) ),
			array( 'customize', __( 'Customize the notice', 'antiadblockcore' ) ),
			array( 'settings', __( 'Site settings', 'antiadblockcore' ) ),
			array( 'support', __( 'Support', 'antiadblockcore' ) ),
			array( 'guides', __( 'Help centre', 'antiadblockcore' ) ),
		);
		echo '<section class="aabc-card" aria-labelledby="aabc-links-title">';
		echo '<div class="aabc-row"><div><h2 id="aabc-links-title">' . esc_html__( 'In your AntiAdBlock Core dashboard', 'antiadblockcore' ) . '</h2>';
		echo '<p class="aabc-muted">' . esc_html__( 'Customize the notice, read the statistics and manage the site.', 'antiadblockcore' ) . '</p></div>';
		if ( ! empty( $links['site'] ) ) {
			echo '<a class="button button-primary" href="' . esc_url( $links['site'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Manage site', 'antiadblockcore' ) . '</a>';
		}
		echo '</div>';
		echo '<ul class="aabc-links">';
		foreach ( $items as $it ) {
			if ( empty( $links[ $it[0] ] ) ) {
				continue;
			}
			echo '<li><a href="' . esc_url( $links[ $it[0] ] ) . '" target="_blank" rel="noopener">' . esc_html( $it[1] ) . '</a></li>';
		}
		echo '</ul>';
		echo '</section>';
	}

	private function section_settings( $settings, $d, $links ) {
		$c         = AABC_Connector::instance();
		$insertion = 'off' === $settings['mode'] ? ( isset( $settings['mode_before_off'] ) && 'manual' === $settings['mode_before_off'] ? 'manual' : 'auto' ) : $settings['mode'];
		$can_switch = $c->server_supports( 'delivery-switch' );

		echo '<section class="aabc-card" aria-labelledby="aabc-settings-title">';
		echo '<h2 id="aabc-settings-title">' . esc_html__( 'Settings', 'antiadblockcore' ) . '</h2>';

		// Delivery mode.
		echo '<div class="aabc-subsection aabc-subsection--first"><h3>' . esc_html__( 'Delivery mode', 'antiadblockcore' ) . '</h3>';
		echo '<div class="aabc-options">';
		$current_first = 'FIRST_PARTY' === $d['mode'];
		$this->delivery_option(
			'FIRST_PARTY',
			__( 'First-party', 'antiadblockcore' ),
			__( 'The script loads from a subdomain of your site, so it stays first-party for ad blockers. Needs one DNS record.', 'antiadblockcore' ),
			$current_first,
			true,
			__( 'Switch to first-party', 'antiadblockcore' ),
			__( 'Switch to first-party? The plugin shows you the DNS record to create. The third-party tag keeps serving until the record is active.', 'antiadblockcore' ),
			$can_switch
		);
		$this->delivery_option(
			'THIRD_PARTY',
			__( 'Third-party', 'antiadblockcore' ),
			__( 'The script loads from antiadblockcore.com. Nothing to configure.', 'antiadblockcore' ),
			! $current_first,
			false,
			__( 'Switch to third-party', 'antiadblockcore' ),
			// A released subdomain is not kept: do not promise coming back without DNS.
			'expired' === $d['error'] || ( $d['fp_pending'] && '' === $d['host'] )
				? __( 'Switch to third-party? The plugin starts inserting the tag from antiadblockcore.com right away.', 'antiadblockcore' )
				: __( 'Switch to third-party? The plugin starts inserting the tag from antiadblockcore.com right away. Your subdomain is kept, so you can come back to first-party without touching DNS.', 'antiadblockcore' ),
			$can_switch
		);
		echo '</div>';
		if ( ! $can_switch && ! empty( $links['settings'] ) ) {
			echo '<p class="aabc-muted">' . esc_html__( 'To change the delivery mode, open the site settings in the dashboard.', 'antiadblockcore' ) . ' <a href="' . esc_url( $links['settings'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Site settings', 'antiadblockcore' ) . '</a></p>';
		}
		echo '</div>';

		echo '<form data-aabc-form="settings">';
		$modes = array(
			'auto'   => array( __( 'Automatic (recommended)', 'antiadblockcore' ), __( 'The plugin inserts the script on every page, whatever your theme.', 'antiadblockcore' ) ),
			'manual' => array( __( 'Manual', 'antiadblockcore' ), __( 'You paste the code into your template yourself (see the bottom of this page) and the plugin does not insert it, so it never loads twice.', 'antiadblockcore' ) ),
		);
		echo '<div class="aabc-subsection"><fieldset class="aabc-modes"><legend><h3>' . esc_html__( 'Insertion', 'antiadblockcore' ) . '</h3></legend>';
		foreach ( $modes as $value => $t ) {
			echo '<p><label><input type="radio" name="insertion" value="' . esc_attr( $value ) . '"' . checked( $insertion, $value, false ) . '> <strong>' . esc_html( $t[0] ) . '</strong></label><span class="aabc-muted aabc-block aabc-indent">' . esc_html( $t[1] ) . '</span></p>';
		}
		echo '</fieldset>';
		echo '<p id="aabc-skip-logged-in" class="aabc-target"><label><input type="checkbox" name="skip_logged_in" value="1"' . checked( ! empty( $settings['skip_logged_in'] ), true, false ) . '> ' . esc_html__( 'Do not run for logged-in users who can edit posts', 'antiadblockcore' ) . '</label><span class="aabc-muted aabc-block aabc-indent">' . esc_html__( 'Keeps the notice away from your team while they work and their visits out of the stats.', 'antiadblockcore' ) . '</span></p></div>';

		echo '<div class="aabc-subsection"><h3><label for="aabc-excluded">' . esc_html__( 'Do not run on these pages', 'antiadblockcore' ) . '</label></h3>';
		echo '<textarea id="aabc-excluded" name="excluded" rows="4" class="large-text code" placeholder="/checkout/&#10;privacy-policy">' . esc_textarea( implode( "\n", $settings['excluded'] ) ) . '</textarea>';
		echo '<span class="aabc-muted aabc-block">' . esc_html__( 'One per line: a path prefix such as /checkout/ or a page slug such as privacy-policy. AMP pages and feeds are always skipped.', 'antiadblockcore' ) . '</span></div>';
		echo '<p class="aabc-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Save settings', 'antiadblockcore' ) . '</button> <span class="aabc-saved" hidden>' . esc_html__( 'Saved.', 'antiadblockcore' ) . '</span></p>';
		echo '</form>';
		echo '<p class="aabc-muted">' . esc_html__( 'Caching plugins: the script is excluded from the JavaScript optimization (minification, deferral or delay) of WP Rocket, LiteSpeed Cache, Autoptimize, SiteGround Optimizer, Perfmatters, Flying Press and W3 Total Cache. When you connect, disconnect or save, or when the script address changes, the plugin purges the page cache of WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, SiteGround Optimizer and WP Engine. With any other cache, such as Flying Press or a CDN, purge it yourself after changes.', 'antiadblockcore' ) . '</p>';

		echo '<div class="aabc-subsection aabc-danger-zone"><div class="aabc-row"><div><h3>' . esc_html__( 'Disconnect', 'antiadblockcore' ) . '</h3>';
		echo '<p class="aabc-muted">' . esc_html__( 'Removes the script from this WordPress and revokes the plugin\'s access. The site and its data stay in your account.', 'antiadblockcore' ) . '</p></div>';
		echo '<button type="button" class="button aabc-button-danger" data-aabc-action="disconnect">' . esc_html__( 'Disconnect', 'antiadblockcore' ) . '</button></div></div>';
		echo '</section>';
	}

	private function delivery_option( $mode, $title, $desc, $current, $recommended, $cta, $confirm, $can_switch ) {
		echo '<div class="aabc-option' . ( $current ? ' is-current' : '' ) . '">';
		echo '<div class="aabc-option__head"><strong>' . esc_html( $title ) . '</strong>';
		if ( $recommended ) {
			echo '<span class="aabc-badge">' . esc_html__( 'Recommended', 'antiadblockcore' ) . '</span>';
		}
		if ( $current ) {
			echo '<span class="aabc-badge aabc-badge--ok">' . esc_html__( 'Current', 'antiadblockcore' ) . '</span>';
		}
		echo '</div><p class="aabc-muted">' . esc_html( $desc ) . '</p>';
		if ( ! $current && $can_switch ) {
			echo '<button type="button" class="button" data-aabc-action="delivery" data-aabc-body="' . esc_attr( wp_json_encode( array( 'mode' => $mode ) ) ) . '" data-aabc-confirm="' . esc_attr( $confirm ) . '">' . esc_html( $cta ) . '</button>';
		}
		echo '</div>';
	}

	/** Bottom banner: the code to paste by hand, for the delivery mode in use. */
	private function section_manual_code( $site, $d, $verified ) {
		$tag = AABC_Frontend::manual_tag();
		echo '<section class="aabc-banner-wrap" id="aabc-tag" aria-labelledby="aabc-tag-title">';
		echo '<div class="aabc-banner"><span class="aabc-banner__icon" aria-hidden="true">&lt;/&gt;</span>';
		echo '<div class="aabc-banner__body"><h2 id="aabc-tag-title">' . esc_html__( 'Not seeing the script? Add it to your template by hand', 'antiadblockcore' ) . '</h2>';
		echo '<p>' . esc_html__( 'Some themes, page builders, headless front ends or external caches keep the plugin from adding it. Paste the code into your template instead.', 'antiadblockcore' ) . '</p></div>';
		if ( '' !== $tag ) {
			echo '<button type="button" class="button button-primary aabc-banner__cta" data-aabc-toggle="aabc-code-panel" aria-expanded="false" aria-controls="aabc-code-panel">' . esc_html__( 'Get code', 'antiadblockcore' ) . '</button>';
		} else {
			echo '<button type="button" class="button aabc-banner__cta" disabled>' . esc_html__( 'Get code', 'antiadblockcore' ) . '</button>';
		}
		echo '</div>';
		if ( '' === $tag ) {
			$why = $d['fp_pending']
				? __( 'The first-party code is available once the DNS record is active: before that there is nothing that would load.', 'antiadblockcore' )
				: __( 'The code is available once the domain is verified.', 'antiadblockcore' );
			echo '<p class="aabc-banner__why">' . esc_html( $why ) . '</p>';
		} else {
			$label = $d['fp_active'] ? __( 'First-party code', 'antiadblockcore' ) : __( 'Third-party code', 'antiadblockcore' );
			echo '<div id="aabc-code-panel" class="aabc-code-panel" hidden>';
			echo '<div class="aabc-row"><h3>' . esc_html( $label ) . '</h3><button type="button" class="button" data-aabc-copy="' . esc_attr( $tag ) . '">' . esc_html__( 'Copy code', 'antiadblockcore' ) . '</button></div>';
			echo '<pre class="aabc-pre"><code>' . esc_html( $tag ) . '</code></pre>';
			echo '<ol class="aabc-steps">';
			echo '<li>' . esc_html__( 'Paste it inside <head> of your template, as high as possible, so it runs on every page.', 'antiadblockcore' ) . '</li>';
			echo '<li>' . esc_html__( 'Set Insertion to Manual in the settings above, so the script does not load twice.', 'antiadblockcore' ) . '</li>';
			echo '<li>' . esc_html__( 'Purge your page cache and press Check pages.', 'antiadblockcore' ) . '</li>';
			echo '</ol>';
			echo '<p class="aabc-muted">' . esc_html__( 'If you switch the delivery mode later, the plugin updates its own tag, but not the one you pasted: come back here and replace it.', 'antiadblockcore' ) . '</p>';
			echo '</div>';
		}
		echo '</section>';
	}
}
