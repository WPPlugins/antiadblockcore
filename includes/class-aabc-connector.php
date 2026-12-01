<?php
/**
 * Connection state of this WordPress with AntiAdBlock Core.
 *
 * Options (all per blog, prefixed antiadblock_core_):
 *   token     the site token (autoload off; never printed)
 *   site      id, domain, verifyToken, status, verifiedAt, connectedAt, emailMasked,
 *             scriptUrl, delivery, fpHost, fpStatus, fpError, keepThird
 *   pending   device flow in progress (device_code stays server-side in PHP)
 *   settings  skip_logged_in, mode (auto | manual | off), excluded
 *   state     last error, reconnect flag, maintenance flag, last page check
 * Transient antiadblock_core_site_view caches GET /site for 5 minutes.
 *
 * @package AntiAdBlockCore
 */

defined( 'ABSPATH' ) || exit;

class AABC_Connector {

	const OPT_TOKEN    = 'antiadblock_core_token';
	const OPT_SITE     = 'antiadblock_core_site';
	const OPT_PENDING  = 'antiadblock_core_pending';
	const OPT_SETTINGS = 'antiadblock_core_settings';
	const OPT_STATE    = 'antiadblock_core_state';
	const TR_VIEW      = 'antiadblock_core_site_view';
	const TR_VERIFY    = 'antiadblock_core_verify_wait';
	const VIEW_TTL     = 300;
	const CRON_HOOK    = 'antiadblock_core_refresh';
	const MODES        = array( 'auto', 'manual', 'off' );

	/** @var AABC_Connector|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	// ── Readers ──────────────────────────────────────────────────────────────

	public function token() {
		$t = get_option( self::OPT_TOKEN, '' );
		return is_string( $t ) && '' !== $t ? $t : null;
	}

	public function site() {
		$s = get_option( self::OPT_SITE, null );
		return is_array( $s ) && ! empty( $s['id'] ) ? $s : null;
	}

	public function pending() {
		$p = get_option( self::OPT_PENDING, null );
		if ( ! is_array( $p ) || empty( $p['device_code'] ) ) {
			return null;
		}
		if ( ! empty( $p['expires_at'] ) && time() > (int) $p['expires_at'] ) {
			delete_option( self::OPT_PENDING );
			$this->set_state( array( 'last_error' => 'expired' ) );
			return null;
		}
		return $p;
	}

	public function settings() {
		$defaults = array(
			'skip_logged_in' => true,
			'mode'           => 'auto', // auto: the plugin inserts the tag | manual: pasted by hand | off: paused here.
			'excluded'       => array(),
		);
		$s = get_option( self::OPT_SETTINGS, array() );
		$s = array_merge( $defaults, is_array( $s ) ? $s : array() );
		if ( ! in_array( $s['mode'], self::MODES, true ) ) {
			$s['mode'] = 'auto';
		}
		// A corrupted row must never reach is_excluded() as a non-array: that
		// would be a TypeError on every front-end request.
		if ( ! is_array( $s['excluded'] ) ) {
			$s['excluded'] = array();
		}
		return $s;
	}

	public function state() {
		$s = get_option( self::OPT_STATE, array() );
		return is_array( $s ) ? $s : array();
	}

	public function set_state( array $patch ) {
		$s = array_merge( $this->state(), $patch );
		update_option( self::OPT_STATE, $s, false );
		return $s;
	}

	public function is_connected() {
		return null !== $this->token() && null !== $this->site();
	}

	/** Access revoked from the dashboard: nothing is printed on the front end until it reconnects. */
	public function is_revoked() {
		$s = $this->site();
		return $s && ! empty( $s['revoked'] );
	}

	public function is_verified() {
		$site = $this->site();
		return $site && ! empty( $site['verifiedAt'] );
	}

	/** Cached GET /site payload, or null. */
	public function view() {
		$v = get_transient( self::TR_VIEW );
		return is_array( $v ) ? $v : null;
	}

	// ── Site facts sent to the service ──────────────────────────────────────

	public static function home_host() {
		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		return is_string( $host ) ? strtolower( $host ) : '';
	}

	public static function is_subdirectory_install() {
		$path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return is_string( $path ) && '' !== trim( $path, '/' );
	}

	/** True for localhost, IPs, hosts without a public TLD or non-production environments. */
	public static function is_local_host( $host ) {
		if ( '' === $host || false === strpos( $host, '.' ) ) {
			return true;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		$tld = strtolower( substr( strrchr( $host, '.' ), 1 ) );
		if ( in_array( $tld, array( 'local', 'localhost', 'test', 'example', 'invalid', 'internal', 'lan', 'home' ), true ) ) {
			return true;
		}
		return false;
	}

	// ── Device flow ─────────────────────────────────────────────────────────

	/**
	 * Step 1: ask the service for a connection code.
	 *
	 * @return array {ok:bool, code:string|null, pending:array|null, message:string|null}
	 */
	public function start() {
		$host = self::home_host();
		if ( self::is_local_host( $host ) ) {
			return array( 'ok' => false, 'code' => 'local_site' );
		}
		$env = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';

		// A site that redirects to another domain cannot be verified here.
		$head = wp_remote_head( home_url( '/' ), array( 'redirection' => 0, 'timeout' => 8, 'sslverify' => true ) );
		if ( ! is_wp_error( $head ) ) {
			$st = (int) wp_remote_retrieve_response_code( $head );
			if ( $st >= 300 && $st < 400 ) {
				$loc  = wp_remote_retrieve_header( $head, 'location' );
				$lhost = is_string( $loc ) ? strtolower( (string) wp_parse_url( $loc, PHP_URL_HOST ) ) : '';
				if ( '' !== $lhost && $lhost !== $host && ! self::same_site( $lhost, $host ) ) {
					return array( 'ok' => false, 'code' => 'redirects_elsewhere', 'target' => $lhost );
				}
			}
		}

		$payload = array(
			'domain'        => $host,
			'homeUrl'       => home_url( '/' ),
			'siteName'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'wpVersion'     => get_bloginfo( 'version' ),
			'phpVersion'    => PHP_VERSION,
			'pluginVersion' => AABC_VERSION,
			'locale'        => get_user_locale(),
			'multisite'     => is_multisite(),
			'subdirectory'  => self::is_subdirectory_install(),
			'environment'   => $env,
		);
		$res = AABC_Api_Client::connect_start( $payload );
		if ( ! $res['ok'] ) {
			return array( 'ok' => false, 'code' => $this->error_code( $res ), 'status' => $res['status'] );
		}
		$d = $res['data'];
		if ( empty( $d['device_code'] ) || empty( $d['user_code'] ) || '' === self::service_url( isset( $d['verify_url'] ) ? $d['verify_url'] : '' ) ) {
			return array( 'ok' => false, 'code' => 'bad_response' );
		}
		$pending = array(
			'device_code'       => (string) $d['device_code'],
			'user_code'         => (string) $d['user_code'],
			'user_code_display' => isset( $d['user_code_display'] ) ? (string) $d['user_code_display'] : (string) $d['user_code'],
			'verify_url'        => self::service_url( $d['verify_url'] ),
			'interval'          => isset( $d['interval'] ) ? max( 3, (int) $d['interval'] ) : 5,
			'expires_at'        => time() + ( isset( $d['expires_in'] ) ? (int) $d['expires_in'] : 1800 ),
			'started_at'        => time(),
		);
		update_option( self::OPT_PENDING, $pending, false );
		$this->set_state( array( 'last_error' => null, 'last_hint' => null ) );
		return array( 'ok' => true, 'pending' => $this->public_pending( $pending ) );
	}

	/** What the browser may see of a pending request (never the device_code). */
	public function public_pending( $p = null ) {
		$p = $p ? $p : $this->pending();
		if ( ! $p ) {
			return null;
		}
		$register = AABC_Api_Client::base() . '/register?utm_source=wordpress-plugin&utm_medium=plugin&utm_campaign=wp-connect&next=' .
			rawurlencode( '/connect/wordpress?code=' . $p['user_code'] );
		return array(
			'user_code_display' => $p['user_code_display'],
			'verify_url'        => $p['verify_url'],
			'register_url'      => $register,
			'interval'          => (int) $p['interval'],
			'expires_at'        => (int) $p['expires_at'],
			'blocked'           => isset( $p['blocked'] ) && is_array( $p['blocked'] ) ? $p['blocked'] : null,
		);
	}

	/**
	 * Why the service cannot approve the pending request yet, as sent by poll,
	 * reduced to known values. Links are only kept when they point to the service.
	 *
	 * @param mixed $b Raw "blocked" object.
	 * @return array|null {reason, sitesUsed, maxSites, planName, upgradeUrl, sitesUrl}
	 */
	/**
	 * A link sent by the service, only if it points to the service itself (same scheme and host as the API base);
	 * '' otherwise. Every dashboard link the admin page prints goes through here.
	 *
	 * @param mixed $url Raw URL.
	 * @return string
	 */
	public static function service_url( $url ) {
		$url  = is_string( $url ) ? esc_url_raw( $url ) : '';
		$base = AABC_Api_Client::base();
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$ok   = '' !== $host && strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) ) === $host
			&& strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) === strtolower( (string) wp_parse_url( $base, PHP_URL_SCHEME ) );
		return $ok ? $url : '';
	}

	public static function clean_block( $b ) {
		if ( ! is_array( $b ) || empty( $b['reason'] ) || ! in_array( $b['reason'], array( 'site_limit', 'taken' ), true ) ) {
			return null;
		}
		$base    = AABC_Api_Client::base();
		$trusted = function ( $url, $path ) use ( $base ) {
			$url  = is_string( $url ) ? esc_url_raw( $url ) : '';
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$want = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
			$same = '' !== $host && $host === $want && strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) === strtolower( (string) wp_parse_url( $base, PHP_URL_SCHEME ) );
			return $same ? $url : $base . $path;
		};
		return array(
			'reason'     => (string) $b['reason'],
			'sitesUsed'  => isset( $b['sitesUsed'] ) && is_numeric( $b['sitesUsed'] ) ? max( 0, (int) $b['sitesUsed'] ) : null,
			'maxSites'   => isset( $b['maxSites'] ) && is_numeric( $b['maxSites'] ) ? max( 0, (int) $b['maxSites'] ) : null,
			'planName'   => isset( $b['planName'] ) && is_string( $b['planName'] ) ? substr( sanitize_text_field( $b['planName'] ), 0, 60 ) : null,
			'upgradeUrl' => $trusted( isset( $b['upgradeUrl'] ) ? $b['upgradeUrl'] : '', '/dashboard/plan' ),
			'sitesUrl'   => $trusted( isset( $b['sitesUrl'] ) ? $b['sitesUrl'] : '', '/dashboard/sites' ),
		);
	}

	/**
	 * Step 3: poll the service. On approval, stores the token and site.
	 *
	 * @return array {status: pending|approved|denied|expired|error, ...}
	 */
	public function poll() {
		$p = $this->pending();
		if ( ! $p ) {
			return array( 'status' => 'expired' );
		}
		$res = AABC_Api_Client::connect_poll( $p['device_code'] );
		if ( ! $res['ok'] ) {
			if ( 429 === $res['status'] ) {
				return array( 'status' => 'pending' );
			}
			return array( 'status' => 'error', 'code' => $this->error_code( $res ) );
		}
		$d      = $res['data'];
		$status = isset( $d['status'] ) ? (string) $d['status'] : 'expired';
		if ( 'pending' === $status ) {
			// The approval can be stuck on the service side (site limit of the
			// plan, domain in another account): remember it so the page says so.
			$blocked = self::clean_block( isset( $d['blocked'] ) ? $d['blocked'] : null );
			$before  = isset( $p['blocked'] ) ? $p['blocked'] : null;
			if ( $before !== $blocked ) {
				$p['blocked'] = $blocked;
				update_option( self::OPT_PENDING, $p, false );
			}
			return array( 'status' => 'pending', 'blocked' => $blocked ? $blocked['reason'] : null );
		}
		delete_option( self::OPT_PENDING );
		if ( 'approved' !== $status ) {
			$this->set_state( array( 'last_error' => $status ) );
			return array( 'status' => $status );
		}
		$sd = isset( $d['site'] ) && is_array( $d['site'] ) ? $d['site'] : array();
		if ( empty( $d['token'] ) || ! is_string( $d['token'] ) || empty( $sd['id'] ) ) {
			$this->set_state( array( 'last_error' => 'bad_response' ) );
			return array( 'status' => 'error', 'code' => 'bad_response' );
		}
		$this->store_token( $d['token'] );
		$site = array(
			'id'          => sanitize_text_field( (string) $sd['id'] ),
			'domain'      => ! empty( $sd['domain'] ) ? sanitize_text_field( (string) $sd['domain'] ) : self::home_host(),
			'verifyToken' => isset( $sd['verifyToken'] ) ? sanitize_text_field( (string) $sd['verifyToken'] ) : '',
			'status'      => isset( $sd['status'] ) ? sanitize_text_field( (string) $sd['status'] ) : 'PENDING',
			'verifiedAt'  => ! empty( $sd['verifiedAt'] ) ? sanitize_text_field( (string) $sd['verifiedAt'] ) : null,
			'connectedAt' => time(),
			'emailMasked' => isset( $d['account']['emailMasked'] ) ? sanitize_text_field( (string) $d['account']['emailMasked'] ) : '',
			'reused'      => ! empty( $d['reusedSite'] ),
		);
		update_option( self::OPT_SITE, $site, true );
		self::schedule_refresh();
		$this->set_state( array( 'last_error' => null, 'last_hint' => null, 'reconnect_required' => false, 'site_gone' => false ) );
		delete_transient( self::TR_VIEW );
		AABC_Frontend::purge_caches();

		// The META is printed from now on; try to verify straight away.
		if ( empty( $site['verifiedAt'] ) ) {
			$this->verify( false );
		} else {
			$this->refresh_view( true );
		}
		return array( 'status' => 'approved', 'verified' => $this->is_verified() );
	}

	public function cancel_pending() {
		delete_option( self::OPT_PENDING );
		$this->set_state( array( 'last_error' => null ) );
	}

	// ── Verification ────────────────────────────────────────────────────────

	/**
	 * Ask the service to verify the domain (it reads the META we print).
	 *
	 * @param bool $manual True when the administrator clicked "Check now".
	 */
	public function verify( $manual = true ) {
		$token = $this->token();
		$site  = $this->site();
		if ( ! $token || ! $site ) {
			return array( 'ok' => false, 'code' => 'not_connected' );
		}
		if ( ! $manual && get_transient( self::TR_VERIFY ) ) {
			return array( 'ok' => false, 'code' => 'wait' );
		}
		set_transient( self::TR_VERIFY, 1, 120 );
		$res = AABC_Api_Client::verify( $token, self::home_host() );
		if ( $res['ok'] ) {
			$site['verifiedAt'] = gmdate( 'c' );
			// The status is NOT assumed: since the per-plan site limit is applied
			// on verification (server side), a freshly verified site can come back
			// PAUSED. refresh_view() below writes whatever the service reports.
			update_option( self::OPT_SITE, $site, true );
			$this->set_state( array( 'last_error' => null, 'last_hint' => null ) );
			delete_transient( self::TR_VIEW );
			$this->refresh_view( true );
			AABC_Frontend::purge_caches();
			return array( 'ok' => true, 'method' => isset( $res['data']['method'] ) ? $res['data']['method'] : 'META' );
		}
		if ( 422 === $res['status'] ) {
			$hint = isset( $res['data']['hint'] ) ? sanitize_key( (string) $res['data']['hint'] ) : 'meta_not_found';
			$this->set_state( array( 'last_error' => 'verify_failed', 'last_hint' => $hint ) );
			return array( 'ok' => false, 'code' => 'verify_failed', 'hint' => $hint );
		}
		$this->handle_auth_failure( $res );
		return array( 'ok' => false, 'code' => $this->error_code( $res ), 'status' => $res['status'] );
	}

	// ── Status view ─────────────────────────────────────────────────────────

	/** Drops the cached status, so the next visit reads it again from the service. */
	public function forget_view() {
		delete_transient( self::TR_VIEW );
	}

	/**
	 * GET /site, cached 5 minutes. Auth failures update the connection state.
	 */
	public function refresh_view( $force = false ) {
		if ( ! $force ) {
			$cached = $this->view();
			if ( $cached ) {
				return $cached;
			}
		}
		$token = $this->token();
		if ( ! $token ) {
			return null;
		}
		$res = AABC_Api_Client::site( $token );
		if ( $res['ok'] && isset( $res['data']['site'] ) ) {
			$view = $res['data'];
			set_transient( self::TR_VIEW, $view, self::VIEW_TTL );
			$this->set_state( array( 'maintenance' => false, 'network_error' => false ) );
			// Keep the local site snapshot in step with the server.
			$site = $this->site();
			if ( $site ) {
				$was_serving  = self::is_serving( $site );
				$was_url      = isset( $site['scriptUrl'] ) ? (string) $site['scriptUrl'] : '';
				$was_verified = ! empty( $site['verifiedAt'] );
				$site['verifiedAt'] = ! empty( $view['site']['verifiedAt'] ) ? sanitize_text_field( (string) $view['site']['verifiedAt'] ) : null;
				$site['status']     = isset( $view['site']['status'] ) ? sanitize_text_field( (string) $view['site']['status'] ) : $site['status'];
				$site['verifyToken'] = ! empty( $view['site']['verifyToken'] ) ? sanitize_text_field( (string) $view['site']['verifyToken'] ) : $site['verifyToken'];
				// The front end reads the URL from here, not from the 5-minute
				// cache: a first-party site would otherwise fall back to the
				// third-party tag between two visits to the settings page.
				$fresh_url = ! empty( $view['site']['scriptUrl'] ) ? esc_url_raw( (string) $view['site']['scriptUrl'] ) : '';
				$site['scriptUrl'] = AABC_Frontend::is_trusted_script_url( $fresh_url, $site['domain'] ) ? $fresh_url : '';
				$was_delivery      = isset( $site['delivery'] ) ? (string) $site['delivery'] : '';
				$was_fp_status     = isset( $site['fpStatus'] ) ? (string) $site['fpStatus'] : '';
				$site['delivery']  = ! empty( $view['delivery']['mode'] ) ? sanitize_text_field( (string) $view['delivery']['mode'] ) : 'THIRD_PARTY';
				$site['fpHost']    = ! empty( $view['delivery']['host'] ) ? sanitize_text_field( (string) $view['delivery']['host'] ) : null;
				$site['fpStatus']  = ! empty( $view['delivery']['status'] ) ? sanitize_text_field( (string) $view['delivery']['status'] ) : 'NONE';
				$site['fpError']   = ! empty( $view['delivery']['error'] ) ? sanitize_key( (string) $view['delivery']['error'] ) : null;
				$site['fpRetired'] = ! empty( $view['delivery']['retired'] );
				$site['fpTaken']   = ! empty( $view['delivery']['domainTaken'] );
				// 1.2.6: the domain cannot have a subdomain and Maximum detection serves the script through the domain itself.
				$site['fpDomainOnly'] = ! empty( $view['delivery']['domainOnly'] );
				$site['keepThird'] = self::keep_third_after( $site, $was_delivery, $was_fp_status, $was_verified, ! empty( $site['keepThird'] ) );
				// Maximum detection: the tag's fallback through this domain while it is on, and the local configuration
				// kept in step (another technology chosen in the dashboard, or a renewed key).
				$was_on         = ! empty( $site['maxOn'] );
				$mx             = isset( $view['max'] ) && is_array( $view['max'] ) ? $view['max'] : null;
				// Only a flag from the service: the fallback code itself is built here (AABC_Max::loader()).
				$site['maxOn']  = $mx && ! empty( $mx['onerror'] ) && isset( $mx['stack'] ) && 'wp' === $mx['stack'];
				unset( $site['maxOnerror'] );
				// 1.2.9: the markup shape the service asks for on this site (2 = custom, see AABC_Max::shape()); 0 = the usual one.
				$was_shape        = isset( $site['maxShape'] ) ? (int) $site['maxShape'] : 0;
				$site['maxShape'] = $site['maxOn'] && isset( $mx['shape'] ) && 2 === (int) $mx['shape'] ? 2 : 0;
				// 1.2.13: how the shape 2 watchdog is written (data only, checked against closed ranges; see
				// AABC_Max::normalize_style()). Missing or out of place: the default writing.
				$was_style = isset( $site['maxStyle'] ) ? wp_json_encode( $site['maxStyle'] ) : '';
				$style     = 2 === $site['maxShape'] && isset( $mx['style'] ) ? AABC_Max::normalize_style( $mx['style'] ) : null;
				if ( $style ) {
					$site['maxStyle'] = $style;
				} else {
					unset( $site['maxStyle'] );
				}
				$now_style = isset( $site['maxStyle'] ) ? wp_json_encode( $site['maxStyle'] ) : '';
				if ( $mx ) {
					$cfg = AABC_Max::config();
					if ( ! isset( $mx['stack'] ) || 'wp' !== $mx['stack'] ) {
						if ( $cfg ) {
							AABC_Max::forget();
						}
					} elseif ( ! $cfg && isset( $mx['mode'] ) && 'full' === $mx['mode'] ) {
						// On for the service but the local configuration is gone (a cleaned option, a restored database): fetch
						// it again. On a domain without a subdomain nothing else would serve the script.
						$again = AABC_Api_Client::max( $token, 'enable' );
						if ( $again['ok'] && isset( $again['data']['config'] ) ) {
							AABC_Max::save_config( $again['data']['config'] );
						}
					} elseif ( $cfg && ( ( ! empty( $mx['keyId'] ) && $mx['keyId'] !== $cfg['keyId'] ) || AABC_Max::legacy_origin() ) ) {
						// The key or the subdomain was renewed in the dashboard, or the configuration predates the fixed
						// forwarding address (1.2.2): fetch the current one.
						$again = AABC_Api_Client::max( $token, 'enable' );
						if ( $again['ok'] && isset( $again['data']['config'] ) ) {
							AABC_Max::save_config( $again['data']['config'] );
						}
					}
				}
				// The service answered this token: whatever was revoked is over
				// (a reconnection cut short between storing the token and the site).
				$was_revoked = ! empty( $site['revoked'] );
				unset( $site['revoked'] );
				update_option( self::OPT_SITE, $site, true );
				// The markup changed (delivery flipped, the domain has just been
				// verified through DNS, or the tag starts or stops being served):
				// cached pages still carry the old one.
				if ( $was_revoked || $was_on !== $site['maxOn'] || $was_shape !== $site['maxShape'] || $was_style !== $now_style || $was_url !== $site['scriptUrl'] || $was_verified !== ! empty( $site['verifiedAt'] ) || $was_serving !== self::is_serving( $site ) ) {
					AABC_Frontend::purge_caches();
				}
			}
			return $view;
		}
		$this->handle_auth_failure( $res );
		return $this->view();
	}

	// ── Delivery (first-party / third-party) ────────────────────────────────

	/**
	 * Whether the classic third-party tag keeps serving while a first-party
	 * hostname is not active yet.
	 *
	 * A site connected in first-party from the start serves nothing until its
	 * DNS record works: the administrator never chose the third-party tag. A
	 * site that was already serving (third-party, or a first-party host that
	 * stopped answering) keeps the classic tag meanwhile, so it is never left
	 * unprotected. The flag is sticky until first-party is active or the site
	 * goes back to third-party.
	 *
	 * @param array  $site          Site snapshot with the fresh delivery values.
	 * @param string $was_delivery  Delivery mode before this read ('' when unknown).
	 * @param string $was_fp_status First-party status before this read.
	 * @param bool   $was_verified  Whether the domain was verified before this read.
	 * @param bool   $current       Current value of the flag.
	 * @return bool
	 */
	public static function keep_third_after( array $site, $was_delivery, $was_fp_status, $was_verified, $current ) {
		$mode   = isset( $site['delivery'] ) ? (string) $site['delivery'] : 'THIRD_PARTY';
		$status = isset( $site['fpStatus'] ) ? (string) $site['fpStatus'] : 'NONE';
		if ( 'FIRST_PARTY' !== $mode || 'ACTIVE' === $status ) {
			return false;
		}
		if ( $was_verified && ( 'THIRD_PARTY' === $was_delivery || 'ACTIVE' === $was_fp_status ) ) {
			return true;
		}
		return (bool) $current;
	}

	/** Delivery facts of a site snapshot, normalised for the admin page and the front end. */
	public static function delivery_of( $site ) {
		$site   = is_array( $site ) ? $site : array();
		$mode   = isset( $site['delivery'] ) && 'FIRST_PARTY' === $site['delivery'] ? 'FIRST_PARTY' : 'THIRD_PARTY';
		$status = isset( $site['fpStatus'] ) ? (string) $site['fpStatus'] : 'NONE';
		$error  = isset( $site['fpError'] ) ? (string) $site['fpError'] : '';
		// 1.2.6: a domain the certificate provider does not accept never gets its subdomain ("blocked"). With Maximum
		// detection on, the script is served through the domain itself by this plugin ("domain_only"): for every screen
		// and for the front end that is first-party delivery in use, with no subdomain involved.
		$blocked     = 'FIRST_PARTY' === $mode && 'ERROR' === $status && 'cf_blocked' === $error && empty( $site['fpTaken'] );
		$domain_only = $blocked && ! empty( $site['fpDomainOnly'] ) && ! empty( $site['maxOn'] );
		return array(
			'mode'       => $mode,
			'status'     => $status,
			'host'       => isset( $site['fpHost'] ) ? (string) $site['fpHost'] : '',
			'error'      => $error,
			'blocked'     => $blocked,
			'domain_only' => $domain_only,
			'fp_active'  => 'FIRST_PARTY' === $mode && ( 'ACTIVE' === $status || $domain_only ),
			'fp_pending' => 'FIRST_PARTY' === $mode && 'ACTIVE' !== $status && ! $domain_only,
			// Third-party delivery has ended for a retired site: there is no old tag left to keep serving.
			'keep_third' => 'FIRST_PARTY' === $mode && 'ACTIVE' !== $status && ! $domain_only && ! empty( $site['keepThird'] ) && empty( $site['fpRetired'] ),
			'retired'    => 'FIRST_PARTY' === $mode && 'ACTIVE' !== $status && ! empty( $site['fpRetired'] ),
			'taken'      => 'FIRST_PARTY' === $mode && 'ACTIVE' !== $status && ! empty( $site['fpTaken'] ),
		);
	}

	/**
	 * Whether this site has a tag to serve at all (ignoring the local on/off
	 * switch and per-request rules): verified, and either third-party, an
	 * active first-party host, or the classic tag kept during a switch.
	 */
	public static function is_serving( $site ) {
		if ( ! is_array( $site ) || empty( $site['verifiedAt'] ) ) {
			return false;
		}
		$d = self::delivery_of( $site );
		return ! $d['fp_pending'] || $d['keep_third'];
	}

	/** Whether the service behind this install supports a feature (sent in the status read). */
	public function server_supports( $feature ) {
		$view = $this->view();
		return $view && ! empty( $view['api']['features'] ) && is_array( $view['api']['features'] ) && in_array( $feature, $view['api']['features'], true );
	}

	/**
	 * Switch the delivery mode from this WordPress.
	 *
	 * Third-party to first-party: the service reserves the subdomain and the
	 * classic tag keeps serving until the DNS record works. First-party to
	 * third-party: the classic tag takes over straight away.
	 *
	 * @param string $mode FIRST_PARTY or THIRD_PARTY.
	 * @return array {ok:bool, code:string}
	 */
	public function set_delivery( $mode ) {
		$token = $this->token();
		$site  = $this->site();
		if ( ! $token || ! $site ) {
			return array( 'ok' => false, 'code' => 'not_connected' );
		}
		if ( ! in_array( $mode, array( 'FIRST_PARTY', 'THIRD_PARTY' ), true ) ) {
			return array( 'ok' => false, 'code' => 'invalid_input' );
		}
		$serving = self::is_serving( $site );
		$res     = AABC_Api_Client::set_delivery( $token, $mode );
		if ( ! $res['ok'] ) {
			if ( 0 === $res['status'] ) {
				return $this->slow_answer();
			}
			if ( 404 === $res['status'] ) {
				return array( 'ok' => false, 'code' => 'delivery_unsupported' );
			}
			$this->handle_auth_failure( $res );
			return array( 'ok' => false, 'code' => $this->error_code( $res ), 'status' => $res['status'] );
		}
		$d = isset( $res['data']['delivery'] ) && is_array( $res['data']['delivery'] ) ? $res['data']['delivery'] : array();
		$site['delivery']  = ! empty( $d['mode'] ) ? sanitize_text_field( (string) $d['mode'] ) : $mode;
		$site['fpHost']    = ! empty( $d['host'] ) ? sanitize_text_field( (string) $d['host'] ) : ( isset( $site['fpHost'] ) ? $site['fpHost'] : null );
		$site['fpStatus']  = ! empty( $d['status'] ) ? sanitize_text_field( (string) $d['status'] ) : ( 'THIRD_PARTY' === $mode ? 'NONE' : 'PENDING_DNS' );
		$site['fpError']   = ! empty( $d['error'] ) ? sanitize_key( (string) $d['error'] ) : null;
		$site['fpRetired'] = ! empty( $d['retired'] );
		$site['fpTaken']   = ! empty( $d['domainTaken'] );
		// Decided here and not left to the next status read: the switch was made
		// from this page, so we know whether a tag was being served before it.
		$site['keepThird'] = 'FIRST_PARTY' === $site['delivery'] && 'ACTIVE' !== $site['fpStatus'] && $serving;
		update_option( self::OPT_SITE, $site, true );
		delete_transient( self::TR_VIEW );
		$this->refresh_view( true );
		AABC_Frontend::purge_caches();
		$after = self::delivery_of( $this->site() );
		if ( 'FIRST_PARTY' === $mode && $after['fp_pending'] && 'expired' === $after['error'] ) {
			return array( 'ok' => false, 'code' => 'reserve_failed' );
		}
		if ( 'FIRST_PARTY' === $mode && $after['taken'] ) {
			return array( 'ok' => false, 'code' => 'hint_domain_taken' );
		}
		// The record was still in place: reserving the subdomain activated it at once.
		if ( 'FIRST_PARTY' === $mode && $after['fp_active'] ) {
			return array( 'ok' => true, 'code' => 'check_fp_active' );
		}
		return array( 'ok' => true, 'code' => 'FIRST_PARTY' === $mode ? 'delivery_first' : 'delivery_third' );
	}

	/**
	 * "Check" button: checks a pending first-party record right now (or the
	 * domain, when it is still unverified) and reads the status again.
	 *
	 * @return array {ok:bool, code:string}
	 */
	public function check_now() {
		$token = $this->token();
		$site  = $this->site();
		if ( ! $token || ! $site ) {
			return array( 'ok' => false, 'code' => 'not_connected' );
		}
		$d = self::delivery_of( $site );
		if ( $d['fp_pending'] ) {
			$res = AABC_Api_Client::check_delivery( $token );
			if ( 0 === $res['status'] ) {
				return $this->slow_answer();
			}
			if ( ! $res['ok'] && 404 !== $res['status'] && 429 !== $res['status'] ) {
				$this->handle_auth_failure( $res );
				if ( 401 === $res['status'] || 0 === $res['status'] ) {
					return array( 'ok' => false, 'code' => $this->error_code( $res ) );
				}
			}
		} elseif ( empty( $site['verifiedAt'] ) ) {
			$this->verify( true );
		}
		$view = $this->refresh_view( true );
		if ( null === $view || ! $this->is_connected() ) {
			$state = $this->state();
			return array( 'ok' => false, 'code' => ! empty( $state['last_error'] ) ? $state['last_error'] : 'network' );
		}
		$after = self::delivery_of( $this->site() );
		if ( $d['fp_pending'] && $after['fp_active'] ) {
			return array( 'ok' => true, 'code' => 'check_fp_active' );
		}
		if ( $after['fp_pending'] && 'expired' === $after['error'] ) {
			return array( 'ok' => false, 'code' => 'check_fp_expired' );
		}
		if ( $after['taken'] ) {
			return array( 'ok' => false, 'code' => 'hint_domain_taken' );
		}
		// A subdomain that was not there before the check (a released one comes
		// back this way) and whose record is still to be created.
		if ( $after['fp_pending'] && 'PENDING_DNS' === $after['status'] && '' !== $after['host'] && $after['host'] !== $d['host'] ) {
			return array( 'ok' => true, 'code' => 'check_fp_reserved' );
		}
		if ( $after['fp_pending'] ) {
			return array( 'ok' => true, 'code' => 'PENDING_SSL' === $after['status'] ? 'check_fp_ssl' : 'check_fp_dns' );
		}
		return array( 'ok' => true, 'code' => 'check_done' );
	}

	/** Protection switch: on inserts the tag again (auto or manual, as before), off stops it here. */
	public function set_protection( $on ) {
		return $on ? $this->resume() : $this->pause();
	}

	// ── Maximum detection (1.2.0) ───────────────────────────────────────────

	/** The "max" block of the last status read (null on servers without it). */
	public function max_view() {
		$v = $this->view();
		return $v && isset( $v['max'] ) && is_array( $v['max'] ) ? $v['max'] : null;
	}

	/** Shared handling of a failed POST /site/max. */
	private function max_failure( array $res ) {
		if ( 0 === $res['status'] ) {
			return $this->slow_answer();
		}
		if ( 404 === $res['status'] ) {
			return array( 'ok' => false, 'code' => 'max_unsupported' );
		}
		$this->handle_auth_failure( $res );
		if ( 401 === $res['status'] ) {
			return array( 'ok' => false, 'code' => $this->error_code( $res ) );
		}
		$code = isset( $res['data']['error'] ) && is_string( $res['data']['error'] ) ? sanitize_key( $res['data']['error'] ) : $this->error_code( $res );
		return array( 'ok' => false, 'code' => 'max_failed', 'error' => $code );
	}

	/**
	 * Turn on Maximum detection: the service sends this site's configuration (its key included), the plugin stores it
	 * and then runs the check (the service calls this WordPress back to confirm that today's addresses reach it).
	 *
	 * @return array {ok:bool, code:string, error?:string}
	 */
	public function max_enable() {
		$token = $this->token();
		if ( ! $token || ! $this->site() ) {
			return array( 'ok' => false, 'code' => 'not_connected' );
		}
		$res = AABC_Api_Client::max( $token, 'enable' );
		if ( ! $res['ok'] ) {
			return $this->max_failure( $res );
		}
		if ( ! AABC_Max::save_config( isset( $res['data']['config'] ) ? $res['data']['config'] : null ) ) {
			return array( 'ok' => false, 'code' => 'max_failed', 'error' => 'bad_config' );
		}
		return $this->max_check();
	}

	/**
	 * "Check": the service confirms the route end to end; the result is in the next status read.
	 *
	 * @param bool $retried Internal: already retried with a fresh configuration.
	 */
	public function max_check( $retried = false ) {
		$token = $this->token();
		if ( ! $token || ! $this->site() ) {
			return array( 'ok' => false, 'code' => 'not_connected' );
		}
		if ( null === AABC_Max::config() ) {
			return $this->max_enable();
		}
		$res = AABC_Api_Client::max( $token, 'check' );
		if ( ! $res['ok'] ) {
			return $this->max_failure( $res );
		}
		$m = isset( $res['data']['max'] ) && is_array( $res['data']['max'] ) ? $res['data']['max'] : array();
		// The key changed in the dashboard (or a stale copy): fetch the configuration again and check once more.
		if ( ! $retried && isset( $m['error'] ) && 'old_file' === $m['error'] ) {
			$again = AABC_Api_Client::max( $token, 'enable' );
			if ( $again['ok'] && AABC_Max::save_config( isset( $again['data']['config'] ) ? $again['data']['config'] : null ) ) {
				return $this->max_check( true );
			}
		}
		// refresh_view() purges the page caches when the tag changes.
		$this->refresh_view( true );
		if ( isset( $m['mode'] ) && 'full' === $m['mode'] && empty( $m['error'] ) ) {
			return array( 'ok' => true, 'code' => 'max_on' );
		}
		return array( 'ok' => false, 'code' => 'max_failed', 'error' => isset( $m['error'] ) && is_string( $m['error'] ) ? sanitize_key( $m['error'] ) : 'unknown' );
	}

	/** Back to Standard: the service stops using the route on this domain and the plugin forgets its configuration. */
	public function max_disable() {
		$token = $this->token();
		if ( ! $token || ! $this->site() ) {
			return array( 'ok' => false, 'code' => 'not_connected' );
		}
		$res = AABC_Api_Client::max( $token, 'disable' );
		if ( ! $res['ok'] ) {
			return $this->max_failure( $res );
		}
		AABC_Max::forget();
		$this->refresh_view( true );
		AABC_Frontend::purge_caches();
		return array( 'ok' => true, 'code' => 'max_off' );
	}

	/** Translate 401/503/network failures into persistent state flags. */
	private function handle_auth_failure( array $res ) {
		if ( 0 === $res['status'] ) {
			$this->set_state( array( 'network_error' => true ) );
			return;
		}
		if ( 503 === $res['status'] && 'plugin_api_disabled' === $res['code'] ) {
			$this->set_state( array( 'maintenance' => true ) );
			return;
		}
		if ( 401 !== $res['status'] ) {
			return;
		}
		switch ( $res['code'] ) {
			case 'revoked':
				// Disconnected on purpose from the dashboard: the script and the
				// META stop here until the administrator reconnects. The site is
				// kept so the settings page can offer to reconnect it, and the
				// mark lives in it because that option is autoloaded: the front
				// end reads it on every page view without an extra query.
				delete_option( self::OPT_TOKEN );
				delete_transient( self::TR_VIEW );
				$site = $this->site();
				if ( $site ) {
					$site['revoked'] = true;
					update_option( self::OPT_SITE, $site, true );
				}
				$this->set_state( array( 'reconnect_required' => true, 'last_error' => 'revoked' ) );
				AABC_Frontend::purge_caches();
				break;
			case 'reconnect_required':
			case 'invalid_token':
				// The token is dead (password changed, replaced by another
				// connection of this WordPress...): the site and its META stay so
				// the tag keeps serving while the administrator reconnects.
				delete_option( self::OPT_TOKEN );
				delete_transient( self::TR_VIEW );
				$this->set_state( array( 'reconnect_required' => true, 'last_error' => $res['code'] ) );
				break;
			case 'site_gone':
				delete_option( self::OPT_TOKEN );
				delete_option( self::OPT_SITE );
				delete_transient( self::TR_VIEW );
				$this->set_state( array( 'site_gone' => true, 'reconnect_required' => false, 'last_error' => 'site_gone' ) );
				AABC_Frontend::purge_caches();
				break;
			case 'account_inactive':
				$this->set_state( array( 'last_error' => 'account_inactive' ) );
				break;
		}
	}

	// ── Disconnect ──────────────────────────────────────────────────────────

	public function disconnect() {
		$token = $this->token();
		if ( $token && null !== AABC_Max::config() ) {
			AABC_Api_Client::max( $token, 'disable' ); // best-effort: the service also does it when the token is revoked.
		}
		if ( $token ) {
			AABC_Api_Client::disconnect( $token ); // best-effort
		}
		$this->forget( false );
		AABC_Frontend::purge_caches();
		return array( 'ok' => true );
	}

	/** Remove the connection locally. $all also drops settings and the activation stamp. */
	public function forget( $all = false ) {
		self::unschedule_refresh();
		AABC_Max::forget();
		delete_option( self::OPT_TOKEN );
		delete_option( self::OPT_SITE );
		delete_option( self::OPT_PENDING );
		delete_option( self::OPT_STATE );
		delete_transient( self::TR_VIEW );
		delete_transient( self::TR_VERIFY );
		if ( $all ) {
			delete_option( self::OPT_SETTINGS );
			delete_option( 'antiadblock_core_activated_at' );
			delete_option( 'antiadblock_core_notice_dismissed' );
		}
	}

	/** Local pause: the tag stops being inserted on this WordPress only. */
	public function pause() {
		return $this->save_settings( array( 'mode' => 'off' ) );
	}

	public function resume() {
		$s    = $this->settings();
		$back = isset( $s['mode_before_off'] ) && 'manual' === $s['mode_before_off'] ? 'manual' : 'auto';
		return $this->save_settings( array( 'mode' => $back ) );
	}

	// ── Page check ──────────────────────────────────────────────────────────

	const CHECK_MAX_INCLUDED = 7;
	const CHECK_MAX_EXCLUDED = 3;

	/**
	 * Pages the check opens: the home page, the latest posts and pages, and a
	 * few pages matching the exclusion rules (to confirm the tag stays off them).
	 *
	 * @param array $excluded Exclusion rules from the settings.
	 * @return array[] {url, label, excluded}
	 */
	public static function check_targets( array $excluded ) {
		$seen    = array();
		$targets = array();
		$add     = function ( $url, $label ) use ( &$seen, &$targets, $excluded ) {
			$url = (string) $url;
			if ( '' === $url || isset( $seen[ $url ] ) ) {
				return;
			}
			$seen[ $url ] = true;
			$targets[]    = array(
				'url'      => $url,
				'label'    => (string) $label,
				'excluded' => self::url_is_excluded( $url, $excluded ),
			);
		};
		// The label is translated when the results are painted: the check runs
		// over REST, where the administrator's language is not loaded.
		$add( home_url( '/' ), '' );
		$posts = get_posts(
			array(
				'post_type'        => array( 'post', 'page' ),
				'post_status'      => 'publish',
				'has_password'     => false,
				'numberposts'      => 12,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => false,
			)
		);
		foreach ( $posts as $p ) {
			$add( get_permalink( $p ), get_the_title( $p ) );
		}
		// Pages named by the exclusion rules, so the check shows they stay clean.
		foreach ( $excluded as $rule ) {
			$rule = (string) $rule;
			if ( '' === $rule || false !== strpos( $rule, '*' ) ) {
				continue;
			}
			if ( '/' === $rule[0] ) {
				$add( home_url( $rule ), $rule );
				continue;
			}
			$page = get_page_by_path( $rule, OBJECT, array( 'page', 'post' ) );
			if ( $page && 'publish' === $page->post_status ) {
				$add( get_permalink( $page ), get_the_title( $page ) );
			}
		}
		$included = array_slice( array_values( array_filter( $targets, function ( $t ) { return ! $t['excluded']; } ) ), 0, self::CHECK_MAX_INCLUDED );
		$skipped  = array_slice( array_values( array_filter( $targets, function ( $t ) { return $t['excluded']; } ) ), 0, self::CHECK_MAX_EXCLUDED );
		return array_merge( $included, $skipped );
	}

	/** Same rules as the front end (path prefix or page/post slug), applied to a URL. */
	public static function url_is_excluded( $url, array $rules ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = '' === $path ? '/' : $path;
		$slug = '';
		foreach ( $rules as $rule ) {
			$rule = (string) $rule;
			if ( '' === $rule ) {
				continue;
			}
			if ( '/' === $rule[0] ) {
				$prefix = rtrim( $rule, '*' );
				if ( '' === $prefix || 0 === strpos( $path, $prefix ) ) {
					return true;
				}
				continue;
			}
			if ( '' === $slug ) {
				$id   = url_to_postid( $url );
				$slug = $id ? (string) get_post_field( 'post_name', $id ) : '-';
			}
			if ( $slug === $rule ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Open the site's pages as an anonymous visitor and look for the tag on
	 * each one. Manual action only; requests run in parallel (up to 10 URLs).
	 *
	 * @return array {ok:bool, code:string}
	 */
	public function check_pages() {
		$site = $this->site();
		if ( ! $this->is_connected() || ! $site ) {
			return array( 'ok' => false, 'code' => 'not_connected' );
		}
		$settings = $this->settings();
		if ( 'off' === $settings['mode'] ) {
			return array( 'ok' => false, 'code' => 'tag_off' );
		}
		if ( ! self::is_serving( $site ) ) {
			return array( 'ok' => false, 'code' => 'tag_not_ready' );
		}
		$expected = AABC_Frontend::expected_fragment();
		$markers  = AABC_Frontend::tag_markers( $site );
		$targets  = self::check_targets( $settings['excluded'] );
		$bodies   = self::fetch_many( wp_list_pluck( $targets, 'url' ) );
		$rows     = array();
		$counts   = array( 'present' => 0, 'missing' => 0, 'old' => 0, 'excluded' => 0, 'excluded_tag' => 0, 'error' => 0 );
		foreach ( $targets as $i => $t ) {
			$r      = $bodies[ $i ];
			$result = 'error';
			if ( null !== $r['body'] && 200 === $r['status'] ) {
				$has_expected = '' !== $expected && false !== strpos( $r['body'], $expected );
				$has_any      = $has_expected;
				foreach ( $markers as $m ) {
					if ( ! $has_any && false !== strpos( $r['body'], $m ) ) {
						$has_any = true;
					}
				}
				if ( $t['excluded'] ) {
					$result = $has_any ? 'excluded_tag' : 'excluded';
				} else {
					$result = $has_expected ? 'present' : ( $has_any ? 'old' : 'missing' );
				}
			}
			if ( $t['excluded'] && 'error' === $result ) {
				// An exclusion rule that is not a real page (404, redirect loop):
				// nothing to confirm there, and not a problem of the installation.
				continue;
			}
			++$counts[ $result ];
			$rows[] = array(
				'url'    => esc_url_raw( $t['url'] ),
				'label'  => wp_strip_all_tags( $t['label'] ),
				'result' => $result,
				'status' => (int) $r['status'],
			);
		}
		$ok = 0 === $counts['missing'] + $counts['old'] + $counts['excluded_tag'] + $counts['error'];
		$this->set_state(
			array(
				'page_check' => array(
					'at'     => time(),
					'rows'   => $rows,
					'counts' => $counts,
					'ok'     => $ok,
					'manual' => 'manual' === $settings['mode'],
				),
			)
		);
		return array( 'ok' => $ok, 'code' => $ok ? 'pages_ok' : 'pages_issues' );
	}

	/**
	 * GET several URLs at once. Uses the parallel transport bundled with
	 * WordPress when available and falls back to one request after another.
	 *
	 * @param string[] $urls URLs to fetch.
	 * @return array[] {status:int, body:string|null}, same order as $urls.
	 */
	private static function fetch_many( array $urls ) {
		$ua  = 'AntiAdBlockCore-Plugin/' . AABC_VERSION . ' (page check)';
		$out = array_fill( 0, count( $urls ), array( 'status' => 0, 'body' => null ) );
		if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
			$requests = array();
			foreach ( $urls as $i => $url ) {
				$requests[ $i ] = array(
					'url'     => $url,
					'type'    => 'GET',
					'headers' => array( 'Cache-Control' => 'no-cache' ),
				);
			}
			$options = array(
				'timeout'          => 12,
				'connect_timeout'  => 8,
				'useragent'        => $ua,
				'follow_redirects' => true,
				'redirects'        => 3,
				'verify'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
			);
			$proxy = new WP_HTTP_Proxy();
			if ( $proxy->is_enabled() ) {
				$options['proxy'] = $proxy->use_authentication()
					? array( $proxy->host() . ':' . $proxy->port(), $proxy->username(), $proxy->password() )
					: $proxy->host() . ':' . $proxy->port();
			}
			try {
				$responses = \WpOrg\Requests\Requests::request_multiple( $requests, $options );
				foreach ( $responses as $i => $resp ) {
					if ( $resp instanceof \WpOrg\Requests\Response ) {
						$out[ $i ] = array( 'status' => (int) $resp->status_code, 'body' => (string) $resp->body );
					}
				}
				return $out;
			} catch ( \Exception $e ) {
				// Fall through to sequential requests.
				unset( $e );
			}
		}
		foreach ( $urls as $i => $url ) {
			$res = wp_remote_get(
				$url,
				array(
					'timeout'     => 8,
					'redirection' => 3,
					'sslverify'   => true,
					'user-agent'  => $ua,
					'headers'     => array( 'Cache-Control' => 'no-cache' ),
				)
			);
			if ( ! is_wp_error( $res ) ) {
				$out[ $i ] = array( 'status' => (int) wp_remote_retrieve_response_code( $res ), 'body' => (string) wp_remote_retrieve_body( $res ) );
			}
		}
		return $out;
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	private function store_token( $token ) {
		delete_option( self::OPT_TOKEN );
		add_option( self::OPT_TOKEN, $token, '', 'no' );
	}

	/**
	 * No answer in time to a delivery change or check. The service may still have
	 * done it, so the next page load reads the status again instead of the cache.
	 */
	private function slow_answer() {
		delete_transient( self::TR_VIEW );
		return array( 'ok' => false, 'code' => 'slow_service' );
	}

	private function error_code( array $res ) {
		if ( $res['code'] ) {
			return $res['code'];
		}
		if ( 0 === $res['status'] ) {
			return 'network';
		}
		if ( 429 === $res['status'] ) {
			return 'rate_limited';
		}
		return 'server_error';
	}

	// ── Background refresh ──────────────────────────────────────────────────

	/**
	 * Hourly status read. Without it the plugin only learns about a change
	 * (first-party host activated, domain verified through DNS, plan, quota)
	 * when an administrator opens the settings page, and the front end would
	 * keep serving the previous tag.
	 */
	public static function schedule_refresh() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	public static function unschedule_refresh() {
		$ts = wp_next_scheduled( self::CRON_HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_HOOK );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	public static function cron_refresh() {
		$c = self::instance();
		if ( $c->is_connected() ) {
			$c->refresh_view( true );
		}
		self::ensure_autoload();
		// 1.2.7: after an update that changes the tag's markup, cached pages would keep the old one until they expire.
		if ( AABC_VERSION !== get_option( 'antiadblock_core_tag_version', '' ) ) {
			if ( $c->is_connected() ) {
				AABC_Frontend::purge_caches();
			}
			update_option( 'antiadblock_core_tag_version', AABC_VERSION, false );
		}
	}

	/**
	 * The site snapshot and the settings are read on every front-end request,
	 * so they belong in the autoloaded set: otherwise each page view pays two
	 * extra queries. Installs that predate this are migrated here and on
	 * activation. The token is never autoloaded.
	 */
	public static function ensure_autoload() {
		if ( ! function_exists( 'wp_set_option_autoload' ) ) {
			return; // WordPress < 6.4: the values migrate as they get rewritten.
		}
		wp_set_option_autoload( self::OPT_SITE, true );
		wp_set_option_autoload( self::OPT_SETTINGS, true );
	}

	public static function same_site( $host, $site_host ) {
		$a = preg_replace( '/^www\./', '', $host );
		$b = preg_replace( '/^www\./', '', $site_host );
		return $a === $b || substr( $a, -strlen( '.' . $b ) ) === '.' . $b;
	}

	public function save_settings( array $input ) {
		// Partial saves are allowed (pause/resume only send the mode): a key that
		// is absent keeps its stored value. The settings form sends every key.
		$current = $this->settings();
		if ( array_key_exists( 'skip_logged_in', $input ) ) {
			$current['skip_logged_in'] = ! empty( $input['skip_logged_in'] );
		}
		// Insertion method from the settings form: while protection is off it
		// only changes where the switch comes back to.
		if ( isset( $input['insertion'] ) && in_array( $input['insertion'], array( 'auto', 'manual' ), true ) ) {
			if ( 'off' === $current['mode'] ) {
				$current['mode_before_off'] = $input['insertion'];
			} else {
				$current['mode'] = $input['insertion'];
			}
		}
		// Going "off" remembers where to come back to (auto or manual).
		if ( isset( $input['mode'] ) && in_array( $input['mode'], self::MODES, true ) ) {
			if ( 'off' === $input['mode'] && 'off' !== $current['mode'] ) {
				$current['mode_before_off'] = $current['mode'];
			}
			$current['mode'] = $input['mode'];
		}
		if ( array_key_exists( 'excluded', $input ) ) {
			$lines = array();
			$raw   = is_array( $input['excluded'] ) ? implode( "\n", $input['excluded'] ) : (string) $input['excluded'];
			foreach ( preg_split( '/[\r\n,]+/', $raw ) as $line ) {
				$line = trim( sanitize_text_field( $line ) );
				if ( '' !== $line && strlen( $line ) <= 200 ) {
					$lines[] = $line;
				}
			}
			$current['excluded'] = array_values( array_unique( array_slice( $lines, 0, 100 ) ) );
		}
		update_option( self::OPT_SETTINGS, $current, true );
		AABC_Frontend::purge_caches();
		return $current;
	}
}
