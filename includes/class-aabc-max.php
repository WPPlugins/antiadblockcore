<?php
/**
 * Maximum detection (1.2.0): a second way in for the detection script, through this site's own domain.
 *
 * The script normally loads from the site's own subdomain. When a visitor cannot reach that subdomain, the tag tries
 * a short list of addresses under this domain that change every day ("/<6 characters>/<name>"). This class answers
 * those addresses, and only those: it forwards them to the AntiAdBlock Core delivery server through the subdomain
 * (https://<subdomain>/m), signs every forward with this site's key (HMAC-SHA256), and returns the answer. It sets no
 * cookies and forwards none; bodies are capped at 16 KB; if the service does not answer, it gives up quickly and the
 * page loads as usual.
 *
 * It also answers signed orders from the service ("?aabc_max=ping|install|remove", POST), used by the "Check" button
 * to confirm that the addresses reach WordPress and that this server can reach the service.
 *
 * Nothing runs until the administrator turns on Maximum detection in the plugin settings: the configuration (site id,
 * key, public seed of the daily addresses and the forwarding origin) comes from the service at that moment and is
 * removed when it is turned off or the site is disconnected.
 *
 * @package AntiAdBlockCore
 */

defined( 'ABSPATH' ) || exit;

final class AABC_Max {

	const OPT          = 'antiadblock_core_max';
	const VERSION      = 'wp1';
	const MAX_BODY     = 16384;
	const DAY_MS       = 86400000;
	/**
	 * The breaker (1.2.15): its value is the time it ends, checked here, so an object cache that keeps the entry past its
	 * expiry cannot leave the forwarding off. New name: the old entry is never read again.
	 */
	const TR_DOWN      = 'antiadblock_core_max_down2';
	const TR_DOWN_OLD  = 'antiadblock_core_max_down';
	const DOWN_SECS    = 60;
	const PATH_RE      = '#^/([a-z0-9]{6})/([A-Za-z0-9._~-]{1,160}(?:/[A-Za-z0-9._~/-]{0,200})?)$#D';
	/** The shape of the daily addresses (the same rule as the .htaccess of the stand-alone file). */
	const ROUTE_RE     = '^[a-z0-9][0-9][a-z0-9]{2}[0-9][a-z0-9]/(?:[A-Za-z0-9._-]*[0-9a-f]{16}[A-Za-z0-9._-]*|[0-9a-f]{8}(?:/.*)?)$';
	const CF_RANGES    = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
		'190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
		'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32',
		'2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	);

	/** Command nonce echoed in responses. */
	private static $cmd_n = '';

	/**
	 * A request header or server value, unslashed. Callers validate it against strict patterns or pass it on as an
	 * opaque header value (CR/LF removed).
	 *
	 * @param string $k $_SERVER key.
	 * @return string
	 */
	private static function srv( $k ) {
		return isset( $_SERVER[ $k ] ) ? (string) wp_unslash( $_SERVER[ $k ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see the doc comment.
	}

	/**
	 * The stored configuration, validated; null when Maximum detection is not set up on this WordPress.
	 *
	 * @return array|null {site, key, keyId, seed, origin, domain}
	 */
	public static function config() {
		return self::validate( get_option( self::OPT ) );
	}

	/**
	 * A configuration, validated (see config()).
	 *
	 * @param mixed $c Raw configuration.
	 * @return array|null
	 */
	private static function validate( $c ) {
		if ( ! is_array( $c ) ) {
			return null;
		}
		foreach ( array( 'site', 'key', 'keyId', 'seed', 'origin', 'domain' ) as $k ) {
			if ( empty( $c[ $k ] ) || ! is_string( $c[ $k ] ) ) {
				return null;
			}
		}
		if ( ! preg_match( '/^[a-z0-9]{20,40}$/i', $c['site'] ) || ! preg_match( '/^[0-9a-f]{64}$/', $c['key'] ) || ! preg_match( '/^[0-9a-f]{12}$/', $c['seed'] ) ) {
			return null;
		}
		if ( ! preg_match( '#^https://[a-z0-9.-]+/mx?$#', $c['origin'] ) || ! preg_match( '/^[a-z0-9.-]{3,190}$/', $c['domain'] ) ) {
			return null;
		}
		// The forwarding origin is the service's fixed address (https://<service>/mx, since 1.2.2) or, for a configuration
		// from before, the site's own subdomain (https://<subdomain>/m). Never anything else.
		$host    = (string) wp_parse_url( $c['origin'], PHP_URL_HOST );
		$service = strtolower( (string) wp_parse_url( AABC_Api_Client::base(), PHP_URL_HOST ) );
		$fixed   = '' !== $service && $c['origin'] === 'https://' . $service . '/mx';
		$sub     = '/m' === substr( $c['origin'], -2 ) && substr( $host, - ( strlen( $c['domain'] ) + 1 ) ) === '.' . $c['domain'];
		if ( ! $fixed && ! $sub ) {
			return null;
		}
		$bench = defined( 'AABC_MAX_TEST_ORIGIN' ) && is_string( AABC_MAX_TEST_ORIGIN ) && '' !== AABC_MAX_TEST_ORIGIN && 'production' !== wp_get_environment_type();
		// The domain is this WordPress's own (with or without www), never another one the service could name.
		if ( ! $bench ) {
			$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( preg_replace( '/^www\./', '', $home ) !== preg_replace( '/^www\./', '', $c['domain'] ) ) {
				return null;
			}
		}
		// Development benches only (wp-config.php, like AABC_API_BASE, and never in production): a local relay.
		if ( $bench ) {
			$c['origin'] = AABC_MAX_TEST_ORIGIN;
		}
		return $c;
	}

	/**
	 * Save the configuration sent by the service (POST /site/max "enable"). Returns false when it does not validate.
	 *
	 * @param mixed $c Raw configuration.
	 * @return bool
	 */
	public static function save_config( $c ) {
		if ( ! is_array( $c ) ) {
			return false;
		}
		$clean = array();
		foreach ( array( 'site', 'key', 'keyId', 'seed', 'origin', 'domain' ) as $k ) {
			$clean[ $k ] = isset( $c[ $k ] ) && is_string( $c[ $k ] ) ? strtolower( trim( $c[ $k ] ) ) : '';
		}
		$clean['site'] = isset( $c['site'] ) && is_string( $c['site'] ) ? trim( $c['site'] ) : '';
		// Validated BEFORE saving: an invalid answer never replaces a configuration that works.
		if ( null === self::validate( $clean ) ) {
			return false;
		}
		// Autoloaded on purpose: the early check below reads it on requests that may be ours.
		update_option( self::OPT, $clean, true );
		return true;
	}

	/** The stored configuration still forwards through the site's subdomain (saved before 1.2.2). */
	public static function legacy_origin() {
		$c = get_option( self::OPT );
		return is_array( $c ) && isset( $c['origin'] ) && is_string( $c['origin'] ) && '/m' === substr( $c['origin'], -2 );
	}

	public static function forget() {
		delete_option( self::OPT );
		self::breaker_reset();
	}

	/**
	 * Early hook, when the plugin file loads: an order from the service or one of today's addresses is answered here,
	 * before the theme and the rest of WordPress (and exits). Any other request is left alone, at the cost of one
	 * regular expression.
	 */
	public static function maybe_handle() {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared against strict patterns only.
		$cmd = isset( $_GET['aabc_max'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- signed with the site key, verified below.
		$qp  = strpos( $uri, '?' );
		$path = false === $qp ? $uri : substr( $uri, 0, $qp );
		if ( ! $cmd && ! preg_match( '#^/[a-z0-9]{6}/#', $path ) ) {
			return;
		}
		$c = self::config();
		if ( null === $c ) {
			return;
		}
		if ( $cmd ) {
			self::command( $c );
			return;
		}
		self::proxy( $c, $uri, $path );
	}

	// ── Daily addresses (identical to the tag) ───────────────────────────────

	private static function fnv( $s ) {
		$x = 0x811c9dc5;
		$n = strlen( $s );
		for ( $i = 0; $i < $n; $i++ ) {
			$x ^= ord( $s[ $i ] );
			$x  = ( $x * 0x01000193 ) & 0xFFFFFFFF;
		}
		return $x;
	}

	private static function prefix( $seed, $day ) {
		$p    = substr( str_pad( base_convert( (string) self::fnv( $seed . ':p:' . $day ), 10, 36 ), 6, '0', STR_PAD_LEFT ), -6 );
		$p[1] = (string) ( self::fnv( $seed . ':q:' . $day ) % 10 );
		$p[4] = (string) ( self::fnv( $seed . ':r:' . $day ) % 10 );
		return $p;
	}

	private static function h16( $seed, $day ) {
		return sprintf( '%08x%08x', self::fnv( $seed . ':a:' . $day ), self::fnv( $seed . ':b:' . $day ) );
	}

	private static function today() {
		return (int) floor( microtime( true ) * 1000 / self::DAY_MS );
	}

	private static function prefixes( $seed ) {
		$d = self::today();
		return array( self::prefix( $seed, $d - 1 ), self::prefix( $seed, $d ), self::prefix( $seed, $d + 1 ) );
	}

	// ── Visitor, signature, forwarding ───────────────────────────────────────

	private static function in_range( $ip, $cidr ) {
		list( $net, $bits ) = explode( '/', $cidr );
		$a = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is expected and handled.
		$b = @inet_pton( $net ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $a || false === $b || strlen( $a ) !== strlen( $b ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $a, 0, $bytes ) !== substr( $b, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
		return ( $a[ $bytes ] & $mask ) === ( $b[ $bytes ] & $mask );
	}

	/**
	 * Visitor IP and country: from Cloudflare only when the request comes from Cloudflare; behind a local proxy
	 * (private REMOTE_ADDR), the last public address of X-Forwarded-For. Otherwise REMOTE_ADDR.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function visitor() {
		$remote = self::srv( 'REMOTE_ADDR' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated with filter_var.
		// 1.2.8: LiteSpeed (OpenLiteSpeed and Enterprise) by default puts the address from CF-Connecting-IP or
		// X-Forwarded-For in REMOTE_ADDR, whoever sends it, and keeps the real peer in PROXY_REMOTE_ADDR. That peer is used
		// only when it is Cloudflare or private (the cases read below); behind another public CDN (QUIC.cloud, Sucuri...)
		// REMOTE_ADDR stays as LiteSpeed set it, or every visitor would get the CDN node's address.
		$peer = trim( self::srv( 'PROXY_REMOTE_ADDR' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated with filter_var.
		if ( '' !== $peer && filter_var( $peer, FILTER_VALIDATE_IP ) ) {
			$peer_ok = ! filter_var( $peer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
			foreach ( self::CF_RANGES as $range ) {
				if ( ! $peer_ok && self::in_range( $peer, $range ) ) {
					$peer_ok = true;
				}
			}
			if ( $peer_ok ) {
				$remote = $peer;
			}
		}
		$cf     = false;
		foreach ( self::CF_RANGES as $range ) {
			if ( '' !== $remote && self::in_range( $remote, $range ) ) {
				$cf = true;
				break;
			}
		}
		$ip = $remote;
		$cc = '';
		if ( $cf ) {
			$h = trim( self::srv( 'HTTP_CF_CONNECTING_IP' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( '' !== $h && filter_var( $h, FILTER_VALIDATE_IP ) ) {
				$ip = $h;
			}
			$c2 = self::srv( 'HTTP_CF_IPCOUNTRY' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( preg_match( '/^[A-Z0-9]{2}$/', $c2 ) ) {
				$cc = $c2;
			}
		}
		if ( ! $cf && '' !== $remote && filter_var( $remote, FILTER_VALIDATE_IP ) && ! filter_var( $remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$parts = array_reverse( array_map( 'trim', explode( ',', self::srv( 'HTTP_X_FORWARDED_FOR' ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			foreach ( $parts as $p ) {
				if ( filter_var( $p, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
					$ip = $p;
					break;
				}
			}
			// Cloudflare in front and a local proxy behind it: the last public address is Cloudflare's edge, so the
			// visitor is the one Cloudflare names (and its country).
			$cfip = trim( self::srv( 'HTTP_CF_CONNECTING_IP' ) );
			if ( '' !== $cfip && filter_var( $cfip, FILTER_VALIDATE_IP ) ) {
				foreach ( self::CF_RANGES as $range ) {
					if ( self::in_range( $ip, $range ) ) {
						$ip = $cfip;
						$c2 = self::srv( 'HTTP_CF_IPCOUNTRY' );
						$cc = preg_match( '/^[A-Z0-9]{2}$/', $c2 ) ? $c2 : '';
						break;
					}
				}
			}
		}
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$ip = '';
		}
		return array( $ip, $cc );
	}

	private static function nonce() {
		return bin2hex( random_bytes( 12 ) );
	}

	/** Seconds the breaker still has to run (0 = off). A value from another version, or too far ahead, counts as off. */
	private static function down_left() {
		$until = get_transient( self::TR_DOWN );
		if ( ! is_numeric( $until ) ) {
			return 0;
		}
		$left = (int) $until - time();
		return ( $left > 0 && $left <= self::DOWN_SECS ) ? $left : 0;
	}

	private static function trip() {
		set_transient( self::TR_DOWN, time() + self::DOWN_SECS, self::DOWN_SECS );
	}

	private static function breaker_reset() {
		delete_transient( self::TR_DOWN );
		delete_transient( self::TR_DOWN_OLD );
	}

	/**
	 * Signed request to the delivery server. Returns {status, headers, body} or null (unreachable, or 5xx).
	 *
	 * @param array  $c       Configuration.
	 * @param string $method  GET|HEAD|POST.
	 * @param string $path    "/<prefix>/<...>".
	 * @param string $query   Raw query string.
	 * @param string $body    Raw body.
	 * @param string $ip      Visitor IP.
	 * @param string $cc      Visitor country.
	 * @param float  $timeout Seconds.
	 * @param bool   $pass    Pass the visitor's headers along.
	 */
	private static function upstream( array $c, $method, $path, $query, $body, $ip, $cc, $timeout, $pass ) {
		// The breaker spares visitors' requests; the service's check ($pass false) always measures for real.
		if ( $pass && self::down_left() > 0 ) {
			return null;
		}
		$ts      = (string) time();
		$nonce   = self::nonce();
		$msg     = implode( '|', array( 'v1', $c['site'], $ts, $nonce, $ip, $cc, $method, $path, $query, hash( 'sha256', $body ) ) );
		$headers = array(
			'X-Aabc-Max-Site'  => $c['site'],
			'X-Aabc-Max-Ts'    => $ts,
			'X-Aabc-Max-Nonce' => $nonce,
			'X-Aabc-Max-Ip'    => $ip,
			'X-Aabc-Max-Cc'    => $cc,
			'X-Aabc-Max-V'     => self::VERSION,
			'X-Aabc-Max-Sig'   => hash_hmac( 'sha256', $msg, $c['key'] ),
		);
		if ( $pass ) {
			$map = array(
				'User-Agent'      => 'HTTP_USER_AGENT',
				'Accept'          => 'HTTP_ACCEPT',
				'Accept-Language' => 'HTTP_ACCEPT_LANGUAGE',
				'Content-Type'    => 'CONTENT_TYPE',
				'Origin'          => 'HTTP_ORIGIN',
				'X-Aabc-Sig'      => 'HTTP_X_AABC_SIG',
				'X-Aabc-Ts'       => 'HTTP_X_AABC_TS',
				'X-Aabc-Sid'      => 'HTTP_X_AABC_SID',
			);
			foreach ( $map as $name => $k ) {
				if ( '' !== self::srv( $k ) ) {
					$headers[ $name ] = str_replace( array( "\r", "\n" ), '', substr( self::srv( $k ), 0, 1024 ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through as a header value, CR/LF removed.
				}
			}
			if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
				$headers['Referer'] = str_replace( array( "\r", "\n" ), '', substr( (string) preg_replace( '/[?#].*$/s', '', self::srv( 'HTTP_REFERER' ) ), 0, 1024 ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}
		$res = wp_remote_request(
			$c['origin'] . $path . ( '' !== $query ? '?' . $query : '' ),
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => 'POST' === $method ? $body : null,
				'timeout'     => $timeout,
				'redirection' => 0,
				'sslverify'   => true,
				'decompress'  => true,
				'user-agent'  => isset( $headers['User-Agent'] ) ? $headers['User-Agent'] : 'AntiAdBlockCore-WordPress/' . AABC_VERSION,
			)
		);
		if ( is_wp_error( $res ) ) {
			self::trip();
			return null;
		}
		$status = (int) wp_remote_retrieve_response_code( $res );
		if ( $status < 100 || $status >= 500 ) {
			self::trip();
			return null;
		}
		$keep = array( 'content-type', 'cache-control', 'vary', 'access-control-allow-origin', 'access-control-allow-methods', 'access-control-allow-headers', 'access-control-expose-headers', 'access-control-max-age', 'timing-allow-origin' );
		$out  = array();
		foreach ( $keep as $k ) {
			$v = wp_remote_retrieve_header( $res, $k );
			if ( is_array( $v ) ) {
				$v = implode( ', ', $v );
			}
			if ( '' !== (string) $v ) {
				$out[ $k ] = str_replace( array( "\r", "\n" ), '', (string) $v );
			}
		}
		return array( 'status' => $status, 'headers' => $out, 'body' => (string) wp_remote_retrieve_body( $res ) );
	}

	/**
	 * Send a response and stop. No cookies, nothing cached.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $body    Body.
	 * @param array  $headers Extra headers (name => value).
	 */
	private static function out( $status, $body, array $headers ) {
		if ( function_exists( 'header_remove' ) ) {
			header_remove( 'Set-Cookie' );
			header_remove( 'X-Powered-By' );
		}
		status_header( $status );
		header( 'Cache-Control: no-store, private' );
		header( 'CDN-Cache-Control: no-store' );
		header( 'Surrogate-Control: no-store' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'X-Content-Type-Options: nosniff' );
		foreach ( $headers as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page-cache convention.
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the service's script/JSON, passed through as-is with its own content type.
		exit;
	}

	/**
	 * One of today's addresses: forward it, signed. Not ours (another prefix, or a page of the site with the same
	 * shape): left to WordPress.
	 */
	private static function proxy( array $c, $uri, $path ) {
		if ( ! preg_match( self::PATH_RE, $path, $m ) || ! in_array( $m[1], self::prefixes( $c['seed'] ), true ) || false !== strpos( $path, '..' ) ) {
			return;
		}
		// Only the shapes the service serves (a name with this day's 16 hex, or an 8-hex alias): nothing else is forwarded.
		if ( ! preg_match( '#^/' . substr( self::ROUTE_RE, 1 ) . '#D', $path ) ) {
			return;
		}
		// Installation self-test (the plugin's own check, and the service's from outside).
		$self = self::srv( 'HTTP_X_AABC_SELF' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- matched against a strict pattern.
		if ( preg_match( '/^[0-9a-f]{16}$/', $self ) && preg_match( '/\.selftest(\.js)?$/', $path ) ) {
			self::out( 200, 'aabc-self-ok:' . $self, array( 'Content-Type' => 'text/plain' ) );
		}
		$method = ( '' !== self::srv( 'REQUEST_METHOD' ) ? strtoupper( self::srv( 'REQUEST_METHOD' ) ) : 'GET' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( 'OPTIONS' === $method ) {
			self::out(
				204,
				'',
				array(
					'Access-Control-Allow-Origin'  => '*',
					'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
					'Access-Control-Allow-Headers' => 'content-type, x-aabc-sig, x-aabc-ts, x-aabc-sid',
					'Access-Control-Max-Age'       => '86400',
				)
			);
		}
		if ( ! in_array( $method, array( 'GET', 'HEAD', 'POST' ), true ) ) {
			self::out( 405, '', array( 'Allow' => 'GET, HEAD, POST, OPTIONS' ) );
		}
		$qp    = strpos( $uri, '?' );
		$query = false === $qp ? '' : substr( $uri, $qp + 1 );
		if ( strlen( $query ) > 2048 || preg_match( '/[\x00-\x20\x7f]/', $query ) ) {
			self::out( 404, '', array() );
		}
		$body = '';
		if ( 'POST' === $method ) {
			if ( isset( $_SERVER['CONTENT_LENGTH'] ) && (int) $_SERVER['CONTENT_LENGTH'] > self::MAX_BODY ) {
				self::out( 413, '', array() );
			}
			$body = (string) file_get_contents( 'php://input', false, null, 0, self::MAX_BODY + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the raw request body, capped.
			if ( strlen( $body ) > self::MAX_BODY ) {
				self::out( 413, '', array() );
			}
		}
		list( $ip, $cc ) = self::visitor();
		$r = self::upstream( $c, $method, $path, $query, $body, $ip, $cc, 3, true );
		if ( null === $r || 429 === $r['status'] ) {
			// The service does not answer: give up quickly, the page goes on as usual.
			self::out( 503, '', array( 'Retry-After' => '30' ) );
		}
		$headers = array();
		foreach ( $r['headers'] as $k => $v ) {
			$headers[ $k ] = $v;
		}
		$empty = 'HEAD' === $method || 204 === $r['status'] || 304 === $r['status'];
		self::out( $r['status'], $empty ? '' : $r['body'], $headers );
	}

	// ── Signed orders from the service ───────────────────────────────────────

	private static function server_kind() {
		$s = strtolower( self::srv( 'SERVER_SOFTWARE' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( false !== strpos( $s, 'litespeed' ) ) {
			return 'litespeed';
		}
		if ( false !== strpos( $s, 'apache' ) ) {
			return 'apache';
		}
		if ( false !== strpos( $s, 'nginx' ) ) {
			return 'nginx';
		}
		return '' === $s ? 'unknown' : 'other';
	}

	private static function json( array $c, array $arr ) {
		$arr['n']    = self::$cmd_n;
		$arr['time'] = time();
		$arr['int']  = PHP_INT_SIZE;
		$body        = wp_json_encode( $arr );
		self::out( 200, $body, array( 'Content-Type' => 'application/json', 'X-Aabc-Max-Resp' => hash_hmac( 'sha256', 'resp|' . $body, $c['key'] ) ) );
	}

	/**
	 * Loopback self-test of today's address, with a .js name (the kind of address many servers serve directly).
	 *
	 * @return int 999 when the plugin answered it, 0 when the site could not reach itself, else the HTTP status.
	 */
	private static function self_probe( $px, $h, $suffix ) {
		$token = substr( self::nonce(), 0, 16 );
		$res   = wp_remote_get(
			home_url( '/' . $px . '/' . $h . $suffix ),
			array(
				'timeout'     => 6,
				'redirection' => 0,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
				'headers'     => array( 'X-Aabc-Self' => $token ),
				'user-agent'  => 'AntiAdBlockCore-SelfTest/1.0',
			)
		);
		if ( is_wp_error( $res ) ) {
			return 0;
		}
		if ( false !== strpos( (string) wp_remote_retrieve_body( $res ), 'aabc-self-ok:' . $token ) ) {
			return 999;
		}
		return (int) wp_remote_retrieve_response_code( $res );
	}

	private static function command( array $c ) {
		$method = ( '' !== self::srv( 'REQUEST_METHOD' ) ? strtoupper( self::srv( 'REQUEST_METHOD' ) ) : 'GET' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( 'POST' !== $method ) {
			return; // Not an order: a normal page with that parameter.
		}
		$body = (string) file_get_contents( 'php://input', false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the raw signed order, capped.
		$sig  = self::srv( 'HTTP_X_AABC_CMD_SIG' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with hash_equals.
		$cmd  = json_decode( $body, true );
		$ok   = '' !== $sig && hash_equals( hash_hmac( 'sha256', 'cmd|' . $body, $c['key'] ), $sig );
		if ( ! $ok || ! is_array( $cmd ) || ! isset( $cmd['a'], $cmd['ts'], $cmd['n'] ) || abs( time() - (int) $cmd['ts'] ) > 120 ) {
			self::out( 403, 'forbidden', array( 'Content-Type' => 'text/plain' ) );
		}
		self::$cmd_n = (string) preg_replace( '/[^0-9a-f]/', '', (string) $cmd['n'] );
		// An order is answered once (the signature window is 2 minutes).
		$seen = 'antiadblock_core_max_n_' . substr( md5( self::$cmd_n ), 0, 16 );
		if ( '' === self::$cmd_n || get_transient( $seen ) ) {
			self::out( 403, 'forbidden', array( 'Content-Type' => 'text/plain' ) );
		}
		set_transient( $seen, 1, 180 );
		$res         = array( 'ok' => true, 'v' => self::VERSION, 'server' => 'wordpress', 'site' => $c['site'], 'origin' => $c['origin'] );
		if ( 'install' === $cmd['a'] ) {
			$d                = self::today();
			$px               = self::prefix( $c['seed'], $d );
			$up               = self::upstream( $c, 'GET', '/' . $px . '/aabc-ping', '', '', '', '', 4, false );
			$res['outbound']  = null !== $up && 200 === $up['status'] && false !== strpos( $up['body'], '"ok":true' );
			if ( $res['outbound'] ) {
				self::breaker_reset(); // The service answers: visitors' requests go through again now.
			}
			$h                = self::h16( $c['seed'], $d );
			$probe            = self::self_probe( $px, $h, '.selftest.js' );
			$kind             = self::server_kind();
			$plain            = 999 === $probe ? 999 : self::self_probe( $px, $h, '.selftest' );
			// Only the .js address fails (a static-files rule): the loader's address without extension still works.
			$res['mode']      = 999 === $probe || 999 === $plain ? 'full' : 'basic';
			$res['why']       = 999 === $probe ? '' : ( 999 === $plain ? 'static_partial' : ( 0 === $probe ? 'no_loopback' : ( in_array( $probe, array( 403, 404 ), true ) ? 'static' : 'no_route' ) ) );
			$res['probe']     = $probe;
			$res['host']      = $kind;
			$res['pathinfo']  = false;
			$res['lines']     = 0;
		} elseif ( 'remove' === $cmd['a'] ) {
			$res['removed'] = false;
		} elseif ( 'refresh' === $cmd['a'] ) {
			// 1.2.13: the service changed something of this site (the watchdog's style): fetch the site now instead of at the
			// next hourly refresh. refresh_view() purges the page caches when the markup changes.
			$res['refreshed'] = null !== AABC_Connector::instance()->refresh_view( true );
			$st               = self::style();
			$res['salt']      = $st ? substr( $st['salt'], 0, 8 ) : '';
		} elseif ( 'ping' !== $cmd['a'] ) {
			$res['ok']  = false;
			$res['why'] = 'unknown_action';
		}
		$res['down'] = self::down_left(); // 1.2.15: the breaker's state, seen from the service.
		self::json( $c, $res );
	}

	/**
	 * The tag's fallback with Maximum detection on, built here from this site's public seed and domain (never taken from
	 * a response): it tries today's addresses under this domain, in order, the same ones as the dashboard's tag plus one
	 * without a file extension (it gets through servers that answer .js addresses themselves).
	 *
	 * @return string JavaScript for the tag's onerror attribute, or '' when Maximum detection is not set up.
	 */
	public static function loader( $shape = 0 ) {
		$c = self::config();
		if ( null === $c ) {
			return '';
		}
		$q   = static function ( array $a ) {
			return "['" . implode( "','", $a ) . "']";
		};
		$dom = strtolower( $c['domain'] );
		$re  = str_replace( '.', '[.]', $dom );
		// 1.2.9: in shape 2 the names of the breaker key and the once-per-page flag come from this site's seed, and the script
		// element is made with the prototype's method (nothing fixed for a blocker rule to match in the page's text).
		$two  = 2 === $shape;
		$key  = $two ? '_' . self::token( $c, 'k', 4 ) : '_cfx';
		$flag = $two ? '_' . self::token( $c, 'g', 6 ) : '__aabcL';
		$mk   = $two ? "Document.prototype.createElement.call(document,'script')" : "document.createElement('script')";
		// 1.2.7: runs once per page, whichever starts it first (the tag's onerror/onload or the watchdog, see watchdog()).
		return "(function(){try{if(+localStorage.getItem('" . $key . "')>Date.now())return}catch(e){}"
			. 'if(window.' . $flag . ')return;window.' . $flag . '=1;'
			. 'function H(s){var x=2166136261;for(var i=0;i<s.length;i++){x^=s.charCodeAt(i);x=Math.imul(x,16777619)>>>0}return x}'
			. "function X(s){return('0000000'+H(s).toString(16)).slice(-8)}"
			. "var k='" . $c['seed'] . "',d=Math.floor(Date.now()/864e5),p=('00000'+H(k+':p:'+d).toString(36)).slice(-6).split('');"
			. "p[1]=H(k+':q:'+d)%10;p[4]=H(k+':r:'+d)%10;"
			. "var j=H(k+':n:'+d),h=X(k+':a:'+d)+X(k+':b:'+d),v=[H(k+':v:'+d)%9+1,H(k+':w:'+d)%10,H(k+':x:'+d)%10].join('.'),"
			. 'w=' . $q( array( 'app', 'main', 'core', 'site', 'theme', 'common', 'vendor', 'lib' ) ) . ',c=' . $q( array( 'Bundle', 'Main', 'App', 'Core', 'Common', 'Index' ) )
			. ",b='https://'+(/^(www[.])?" . $re . "$/.test(location.host)?location.host:'" . $dom . "')+'/'+p.join('')+'/',"
			. 'u=[b+' . $q( array( '', 'app.', 'main.', 'bundle.', 'chunk.', 'vendor.', 'runtime.', 'index.', 'polyfill.', 'client.' ) ) . "[j%10]+h+'.js?ver='+v,b+w[j%8]+'-'+h+'.min.js?ver='+v,"
			. "b+h+'_'+c[j%6]+'.js?version='+v,b+w[(j>>>4)%8]+'.'+h+'.mjs?src=/cdn-cgi/'+v,b+h+'?ver='+v],i=0;"
			// Every address failed (the service down, or all of them blocked): this browser does not try them again for 10 minutes.
			// An address that loads but does not start the script (an empty file from a blocker's redirect rule fires no
			// onerror) counts as failed too: the script sets window.__tlm as soon as it runs, and window.__tlx when the service
			// stopped it on purpose (paused site, quota...), in which case no other address would serve it either.
			// 1.2.10: in shape 2 the script element gets listeners instead of onerror/onload (a blocker rule that disables timers
			// whose code says "onerror" would also stop the watchdog that wraps this loader, see watchdog()).
			. 'function n(){if(i<u.length){var s=' . $mk . ';s.async=true;'
			. ( $two
				? "s.addEventListener('error',n);s.addEventListener('load',function(){window.__tlm||window.__tlx||n()});"
				: 's.onerror=n;s.onload=function(){window.__tlm||window.__tlx||n()};' )
			. "s.src=u[i++];document.head.appendChild(s)}else{try{localStorage.setItem('" . $key . "',Date.now()+6e5)}catch(e){}}}n()})()";
	}

	/**
	 * 1.2.9: a short name for this site, from its public seed (the same on every page and every day).
	 *
	 * @param array  $c    Configuration.
	 * @param string $what What the name is for.
	 * @param int    $len  Hex characters.
	 * @return string
	 */
	private static function token( array $c, $what, $len ) {
		return substr( hash( 'sha256', 'aabc-shape|' . $what . '|' . $c['seed'] ), 0, $len );
	}

	/**
	 * 1.2.9: the markup shape the service asked for on this site with Maximum detection on: 2 is a custom one, for sites whose
	 * tag an ad blocker targets by name (see AABC_Frontend::script_attributes() and watchdog_html()); 0 is the usual one.
	 *
	 * @return int
	 */
	public static function shape() {
		$site = AABC_Connector::instance()->site();
		if ( ! $site || empty( $site['maxOn'] ) || empty( $site['maxShape'] ) || 2 !== (int) $site['maxShape'] ) {
			return 0;
		}
		return null === self::config() ? 0 : 2;
	}

	/**
	 * 1.2.9: id of the tag element in shape 2, from this site's seed (instead of the handle's). '' when not set up.
	 *
	 * @return string
	 */
	public static function tag_id() {
		$c = self::config();
		if ( null === $c ) {
			return '';
		}
		// 1.2.13: with a style from the service (shape 2), its salt changes the id too (see style()).
		$st = 2 === self::shape() ? self::style() : null;
		return 'c' . ( $st ? substr( hash( 'sha256', 'aabc-shape|id|' . $c['seed'] . '|' . $st['salt'] ), 0, 7 ) : self::token( $c, 'id', 7 ) ) . '-js';
	}

	/**
	 * 1.2.7: a separate inline script, printed after the tag, that starts the same fallback when the tag's own script never
	 * started: some ad blockers remove the tag's onerror/onload attributes before they can run, and the fallback would then
	 * never start. It listens to the tag element itself (removing attributes does not remove listeners): when the tag fails
	 * or loads without starting. It also checks at the page's load event (an async script always runs before it), and after
	 * 6 seconds only if the tag has already finished or cannot be found, so a slow tag that is still loading is never doubled.
	 * It does nothing when the script started (window.__tlm) or the service stopped it on purpose (window.__tlx); the loader
	 * itself runs only once per page.
	 *
	 * @param string $tag_id Id of the tag element.
	 * @return string JavaScript, or '' when Maximum detection is not set up.
	 */
	public static function watchdog( $tag_id = 'antiadblock-core-js', $shape = 0 ) {
		$loader = self::loader( $shape );
		if ( '' === $loader || ! preg_match( '/^[a-z0-9-]{1,64}$/', $tag_id ) ) {
			return '';
		}
		if ( 2 === $shape ) {
			// 1.2.12: see watchdog2(). The code below is the same logic, kept as its reference (1.2.11).
			return self::watchdog2( self::config(), $tag_id, self::today(), self::style() );
		}
		$head = "(function(){var d=0,e=document.getElementById('" . $tag_id . "'),f=!e;"
			. 'function g(){if(d)return;d=1;if(window.__tlm||window.__tlx)return;' . $loader . '}';
		if ( 2 === $shape ) {
			// 1.2.10: in shape 2 the timers get only the native resolve of a promise, never this code: a blocker rule that
			// disables timers by the text of their function (no-setTimeout-if) has nothing to match.
			// 1.2.11: a blocker rule now disables every timer whose function is native ("[native code]"), so each wait is a
			// race of three clocks that start the callback once, whichever ends first: a timeout signal (not setTimeout), an
			// empty Web Animation of that length (the animation clock) and the timer as before. Handlers are set as
			// properties (onabort, onfinish), not with addEventListener. Any of them missing or disabled: the others still run.
			return $head
				. 'function T(m,c){var o=0;function k(){if(!o){o=1;c()}}'
				. 'try{AbortSignal.timeout(m).onabort=k}catch(x){}'
				. 'try{var a=new Animation(new KeyframeEffect(null,null,m),document.timeline);a.onfinish=k;a.play()}catch(x){}'
				. 'new Promise(function(r){setTimeout(r,m)}).then(k)}'
				. "function t(){f=1;T(50,g)}if(e){e.addEventListener('error',t);e.addEventListener('load',t)}"
				. "if(document.readyState==='complete')T(500,g);else window.addEventListener('load',function(){T(500,g)});"
				. 'T(6e3,function(){if(f)g()})})()';
		}
		return $head
			. "function t(){f=1;setTimeout(g,50)}if(e){e.addEventListener('error',t);e.addEventListener('load',t)}"
			. "if(document.readyState==='complete')setTimeout(g,500);else window.addEventListener('load',function(){setTimeout(g,500)});"
			. 'setTimeout(function(){if(f)g()},6000)})()';
	}

	// ── 1.2.12: the shape 2 watchdog, written differently every day ──────────
	//
	// Ad blocker lists removed the shape 2 watchdog by a piece of its text (remove-node-text). Its logic stays the same
	// (watchdog() and loader() with shape 2 above are the reference), but its text is written anew each UTC day and for each
	// site: random names, strings split and spelled with escapes at random, numbers as small sums, every property and global
	// read by its (spelled) name, and functions in random order. Nothing in it is the same from one day to the next, not even
	// this site's seed, so a rule written against one day's text no longer matches the next day. The same site and day always
	// give the same text (page caches keep working); the optimizer exclusions find it by its day's anchor (anchors()).

	/**
	 * 1.2.13: how watchdog2() writes, when the service sends no style: the 1.2.12 values (same text, byte for byte).
	 * lit: % of characters written as they are; split: one cut every N characters on average; run: at most that many plain
	 * characters in a row; glob: words for the global object; iife: spellings of a function that runs at once (0-3); ws:
	 * out of 10, below the first value nothing between statements, below the second a space, else a new line; name: extra
	 * characters of a name after the first (min, max); pad: harmless statements added to vary the structure.
	 */
	const STYLE_DEFAULT = array(
		'salt'  => '',
		'lit'   => 45,
		'split' => 5,
		'run'   => 2,
		'glob'  => array( 'self', 'window' ),
		'iife'  => array( 0, 1, 2, 3 ),
		'ws'    => array( 6, 8 ),
		'name'  => array( 1, 2 ),
		'pad'   => 0,
	);

	/** Style in use while watchdog2() writes. */
	private static $st = self::STYLE_DEFAULT;

	/**
	 * 1.2.13: a style sent by the service (data only, never code), checked against closed ranges. Anything out of place
	 * and the whole style is dropped (null: the default writing). The same ranges as lib/max-style.ts in the service.
	 *
	 * @param mixed $raw Style from the service.
	 * @return array|null
	 */
	public static function normalize_style( $raw ) {
		if ( ! is_array( $raw ) || ! isset( $raw['salt'], $raw['lit'], $raw['split'], $raw['run'], $raw['glob'], $raw['iife'], $raw['ws'], $raw['name'], $raw['pad'] ) ) {
			return null;
		}
		$int = static function ( $x, $lo, $hi ) {
			return is_int( $x ) && $x >= $lo && $x <= $hi;
		};
		$salt = $raw['salt'];
		if ( ! is_string( $salt ) || ! preg_match( '/^[0-9a-f]{16,32}$/D', $salt ) ) {
			return null;
		}
		if ( ! $int( $raw['lit'], 20, 60 ) || ! $int( $raw['split'], 3, 12 ) || ! $int( $raw['run'], 1, 2 ) || ! $int( $raw['pad'], 0, 6 ) ) {
			return null;
		}
		$glob = $raw['glob'];
		if ( ! is_array( $glob ) || array() === $glob || count( $glob ) > 2 || count( array_unique( $glob ) ) !== count( $glob ) ) {
			return null;
		}
		foreach ( $glob as $x ) {
			if ( 'self' !== $x && 'window' !== $x ) {
				return null;
			}
		}
		$iife = $raw['iife'];
		if ( ! is_array( $iife ) || array() === $iife || count( $iife ) > 4 || count( array_unique( $iife ) ) !== count( $iife ) ) {
			return null;
		}
		foreach ( $iife as $x ) {
			if ( ! $int( $x, 0, 3 ) ) {
				return null;
			}
		}
		$ws = $raw['ws'];
		if ( ! is_array( $ws ) || 2 !== count( $ws ) || ! isset( $ws[0], $ws[1] ) || ! $int( $ws[0], 4, 9 ) || ! $int( $ws[1], $ws[0], 9 ) ) {
			return null;
		}
		$name = $raw['name'];
		if ( ! is_array( $name ) || 2 !== count( $name ) || ! isset( $name[0], $name[1] ) || ! $int( $name[0], 1, 3 ) || ! $int( $name[1], $name[0], 4 ) ) {
			return null;
		}
		$out = array(
			'salt'  => $salt,
			'lit'   => $raw['lit'],
			'split' => $raw['split'],
			'run'   => $raw['run'],
			'glob'  => array_values( $glob ),
			'iife'  => array_values( $iife ),
			'ws'    => array( $ws[0], $ws[1] ),
			'name'  => array( $name[0], $name[1] ),
			'pad'   => $raw['pad'],
		);
		// 1.2.14: how the strings are spelled (optional, all three or none). bare: % of the characters that would get an
		// escape written as they are instead, in pieces of at most `run` characters (100: no backslash at all); esc: weights
		// of the \xHH, \uHHHH and \u{H} escapes (0-9 each, at least one above 0); quo: the quotes a piece may use.
		$ext = array( isset( $raw['bare'] ), isset( $raw['esc'] ), isset( $raw['quo'] ) );
		if ( in_array( true, $ext, true ) ) {
			if ( in_array( false, $ext, true ) || ! $int( $raw['bare'], 0, 100 ) ) {
				return null;
			}
			$esc = $raw['esc'];
			if ( ! is_array( $esc ) || 3 !== count( $esc ) || ! isset( $esc[0], $esc[1], $esc[2] ) || ! $int( $esc[0], 0, 9 ) || ! $int( $esc[1], 0, 9 ) || ! $int( $esc[2], 0, 9 ) || 0 === $esc[0] + $esc[1] + $esc[2] ) {
				return null;
			}
			$quo = $raw['quo'];
			if ( ! is_array( $quo ) || array() === $quo || count( $quo ) > 3 || count( array_unique( $quo ) ) !== count( $quo ) ) {
				return null;
			}
			foreach ( $quo as $x ) {
				if ( "'" !== $x && '"' !== $x && '`' !== $x ) {
					return null;
				}
			}
			$out['bare'] = $raw['bare'];
			$out['esc']  = array( $esc[0], $esc[1], $esc[2] );
			$out['quo']  = array_values( $quo );
		}
		return $out;
	}

	/**
	 * 1.2.13: this site's style from the service (kept in the site snapshot by the connector), or null.
	 *
	 * @return array|null
	 */
	public static function style() {
		$site = AABC_Connector::instance()->site();
		return $site && ! empty( $site['maxStyle'] ) ? self::normalize_style( $site['maxStyle'] ) : null;
	}

	/** Random stream of watchdog2() (deterministic per site and day). */
	private static $rk = '';
	private static $rs = '';
	private static $rp = 0;
	private static $rc = 0;

	/**
	 * An integer in [0, $n) from the stream.
	 *
	 * @param int $n Upper bound (at most 2^24).
	 * @return int
	 */
	private static function rn( $n ) {
		if ( self::$rp + 3 > strlen( self::$rs ) ) {
			self::$rs = hash( 'sha256', self::$rk . '|' . ( self::$rc++ ), true );
			self::$rp = 0;
		}
		$v         = ( ord( self::$rs[ self::$rp ] ) << 16 ) | ( ord( self::$rs[ self::$rp + 1 ] ) << 8 ) | ord( self::$rs[ self::$rp + 2 ] );
		self::$rp += 3;
		return $n > 0 ? $v % $n : 0;
	}

	/**
	 * A JavaScript string expression with the value $t: split at random, each piece in random quotes, each character as is
	 * or as a \x / \u escape.
	 *
	 * @param string $t ASCII text.
	 * @return string
	 */
	private static function js_s( $t ) {
		if ( isset( self::$st['bare'] ) ) {
			return self::js_s2( $t );
		}
		if ( '' === $t ) {
			return 0 === self::rn( 2 ) ? "''" : '""';
		}
		$parts = array();
		$cur   = '';
		$run   = 0;
		$n     = strlen( $t );
		for ( $i = 0; $i < $n; $i++ ) {
			$ch = $t[ $i ];
			$o  = ord( $ch );
			$r  = self::rn( 100 );
			// Never more than two characters in a row as they are: no piece of three is ever written plainly.
			if ( $r < self::$st['lit'] && $run < self::$st['run'] && preg_match( '/^[A-Za-z0-9 ._:\/?=-]$/', $ch ) ) {
				$cur .= $ch;
				++$run;
			} elseif ( $r < 75 ) {
				$cur .= '\\x' . ( self::rn( 2 ) ? sprintf( '%02x', $o ) : sprintf( '%02X', $o ) );
				$run  = 0;
			} else {
				$cur .= '\\u' . ( self::rn( 2 ) ? sprintf( '%04x', $o ) : sprintf( '%04X', $o ) );
				$run  = 0;
			}
			if ( $i < $n - 1 && 0 === self::rn( self::$st['split'] ) ) {
				$parts[] = $cur;
				$cur     = '';
				$run     = 0;
			}
		}
		$parts[] = $cur;
		$out     = array();
		foreach ( $parts as $p ) {
			$q     = self::rn( 2 ) ? "'" : '"';
			$out[] = $q . $p . $q;
		}
		return 1 === count( $out ) ? $out[0] : '(' . implode( '+', $out ) . ')';
	}

	/**
	 * 1.2.14: js_s() with the spelling settings of the style (bare, esc, quo). A list rule removed the watchdog by a quote
	 * followed by an escape ('\x): which escapes and which quotes appear, and whether any appears at all, is now data.
	 *
	 * @param string $t ASCII text.
	 * @return string
	 */
	private static function js_s2( $t ) {
		$st  = self::$st;
		$quo = function () use ( $st ) {
			return $st['quo'][ self::rn( count( $st['quo'] ) ) ];
		};
		if ( '' === $t ) {
			$q = $quo();
			return $q . $q;
		}
		$ew    = $st['esc'];
		$parts = array();
		$cur   = '';
		$run   = 0;
		$n     = strlen( $t );
		for ( $i = 0; $i < $n; $i++ ) {
			$ch    = $t[ $i ];
			$o     = ord( $ch );
			$plain = 1 === preg_match( '/^[A-Za-z0-9 ._:\/?=-]$/', $ch );
			if ( $plain && self::rn( 100 ) < $st['lit'] && $run < $st['run'] ) {
				$cur .= $ch;
				++$run;
			} elseif ( $plain && self::rn( 100 ) < $st['bare'] ) {
				// As it is, in a new piece when this one already has `run` plain characters in a row.
				if ( $run >= $st['run'] ) {
					$parts[] = $cur;
					$cur     = '';
					$run     = 0;
				}
				$cur .= $ch;
				++$run;
			} else {
				$r = self::rn( $ew[0] + $ew[1] + $ew[2] );
				if ( $r < $ew[0] ) {
					$cur .= '\\x' . ( self::rn( 2 ) ? sprintf( '%02x', $o ) : sprintf( '%02X', $o ) );
				} elseif ( $r < $ew[0] + $ew[1] ) {
					$cur .= '\\u' . ( self::rn( 2 ) ? sprintf( '%04x', $o ) : sprintf( '%04X', $o ) );
				} else {
					$h    = self::rn( 2 ) ? dechex( $o ) : strtoupper( dechex( $o ) );
					$cur .= '\\u{' . str_repeat( '0', self::rn( 3 ) ) . $h . '}';
				}
				$run = 0;
			}
			if ( $i < $n - 1 && '' !== $cur && 0 === self::rn( $st['split'] ) ) {
				$parts[] = $cur;
				$cur     = '';
				$run     = 0;
			}
		}
		$parts[] = $cur;
		$out     = array();
		foreach ( $parts as $p ) {
			if ( '' === $p ) {
				continue;
			}
			$q     = $quo();
			$out[] = $q . $p . $q;
		}
		return 1 === count( $out ) ? $out[0] : '(' . implode( '+', $out ) . ')';
	}

	/**
	 * A JavaScript number expression with the value $v (0 <= $v < 2^32).
	 *
	 * @param int $v Value.
	 * @return string
	 */
	private static function js_n( $v ) {
		$lit = function ( $x ) {
			return self::rn( 3 ) ? (string) $x : ( self::rn( 2 ) ? '0x' . dechex( $x ) : '0X' . strtoupper( dechex( $x ) ) );
		};
		// A number of 100 or more is never written as itself: always as a sum, a difference or an xor of random parts.
		switch ( $v < 100 ? self::rn( 4 ) : 1 + self::rn( 3 ) ) {
			case 0:
				return $lit( $v );
			case 1:
				$a = self::rn( min( $v, 16777215 ) + 1 );
				return '(' . $lit( $a ) . '+' . $lit( $v - $a ) . ')';
			case 2:
				$a = self::rn( 4096 ) + 1;
				return '(' . $lit( $v + $a ) . '-' . $lit( $a ) . ')';
			default:
				$a = self::rn( 30 ) + 2;
				return '((' . $lit( $v ^ $a ) . '^' . $lit( $a ) . ')>>>' . $lit( 0 ) . ')';
		}
	}

	/**
	 * Random distinct identifiers for the given names (2-3 characters; never a keyword).
	 *
	 * @param string[] $names Names to map.
	 * @param string[] $taken Identifiers already in use.
	 * @return array<string,string>
	 */
	private static function js_names( array $names, array $taken ) {
		$first = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_';
		$rest  = $first . '0123456789';
		$bad   = array( 'do', 'if', 'in', 'for', 'let', 'new', 'try', 'var', 'NaN' );
		$out   = array();
		foreach ( $names as $nm ) {
			do {
				$id = $first[ self::rn( strlen( $first ) ) ];
				$l  = self::$st['name'][0] + self::rn( self::$st['name'][1] - self::$st['name'][0] + 1 );
				for ( $i = 0; $i < $l; $i++ ) {
					$id .= $rest[ self::rn( strlen( $rest ) ) ];
				}
			} while ( in_array( $id, $bad, true ) || in_array( $id, $taken, true ) || in_array( $id, $out, true ) );
			$out[ $nm ] = $id;
		}
		return $out;
	}

	/**
	 * The list in random order.
	 *
	 * @param array $a List.
	 * @return array
	 */
	private static function js_shuffle( array $a ) {
		for ( $i = count( $a ) - 1; $i > 0; $i-- ) {
			$j       = self::rn( $i + 1 );
			$t       = $a[ $i ];
			$a[ $i ] = $a[ $j ];
			$a[ $j ] = $t;
		}
		return $a;
	}

	/**
	 * The anchor of a day's shape 2 watchdog: one of its identifiers (8 letters), unique to this site and day.
	 *
	 * @param string $seed Site seed.
	 * @param int    $day  UTC day number.
	 * @return string
	 */
	private static function anchor( $seed, $day, $salt = '' ) {
		$h = hash( 'sha256', 'aabc-wd2-anchor|' . $seed . '|' . $day . ( '' !== $salt ? '|' . $salt : '' ), true );
		$a = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$a .= chr( 97 + ord( $h[ $i ] ) % 26 );
		}
		// Never one of the 8-letter reserved words.
		return in_array( $a, array( 'abstract', 'continue', 'debugger', 'function', 'volatile' ), true ) ? 'z' . substr( $a, 1 ) : $a;
	}

	/**
	 * 1.2.12: the anchors of the shape 2 watchdog for yesterday, today and tomorrow (a cached page may carry any of them),
	 * for the optimizer exclusions. Empty when Maximum detection is not set up.
	 *
	 * @return string[]
	 */
	public static function anchors() {
		$c = self::config();
		if ( null === $c ) {
			return array();
		}
		$d    = self::today();
		$st   = 2 === self::shape() ? self::style() : null;
		$salt = $st ? $st['salt'] : '';
		return array( self::anchor( $c['seed'], $d - 1, $salt ), self::anchor( $c['seed'], $d, $salt ), self::anchor( $c['seed'], $d + 1, $salt ) );
	}

	/**
	 * 1.2.12: the shape 2 watchdog with its loader, as written on that day (same logic as watchdog() with shape 2).
	 *
	 * @param array|null $c      Configuration.
	 * @param string     $tag_id Id of the tag element (already validated).
	 * @param int        $day    UTC day number.
	 * @param array|null $style  1.2.13: style from the service (normalize_style()), or null for the default writing.
	 * @return string JavaScript, or '' when Maximum detection is not set up.
	 */
	public static function watchdog2( $c, $tag_id, $day, $style = null ) {
		if ( ! is_array( $c ) || empty( $c['seed'] ) || empty( $c['domain'] ) ) {
			return '';
		}
		$style    = null === $style ? null : self::normalize_style( $style );
		self::$st = $style ? $style : self::STYLE_DEFAULT;
		$salt     = self::$st['salt'];
		self::$rk = 'aabc-wd2|' . $c['seed'] . '|' . (int) $day . ( '' !== $salt ? '|' . $salt : '' );
		self::$rs = '';
		self::$rp = 0;
		self::$rc = 0;
		$anchor   = self::anchor( $c['seed'], (int) $day, $salt );
		$v        = self::js_names( array( 'e', 'f', 'g', 'T', 't', 'm', 'c', 'o', 'k', 'a', 'x1', 'x2', 'R', 'y1', 'y2', 'H', 'X', 'sh', 'sx', 'x', 'i1', 'k2', 'd2', 'p', 'j', 'h', 'v', 'w', 'cc', 'b', 'u', 'i', 'n', 's2', 'q' ), array( $anchor ) );
		$d        = $anchor;
		$s        = function ( $t ) {
			return self::js_s( $t );
		};
		$n        = function ( $x ) {
			return self::js_n( $x );
		};
		$p        = function ( $t ) {
			return '[' . self::js_s( $t ) . ']';
		};
		$g        = function ( $t ) {
			return self::$st['glob'][ self::rn( count( self::$st['glob'] ) ) ] . '[' . self::js_s( $t ) . ']';
		};
		// Nothing (mostly), a space or a new line between statements.
		$w        = function () {
			$r = self::rn( 10 );
			return $r < self::$st['ws'][0] ? '' : ( $r < self::$st['ws'][1] ? ' ' : "\n" );
		};
		// A function that runs at once, in one of four spellings.
		$run      = function ( $body ) {
			switch ( self::$st['iife'][ self::rn( count( self::$st['iife'] ) ) ] ) {
				case 0:
					return '(function(){' . $body . '})()';
				case 1:
					return '(function(){' . $body . '}())';
				case 2:
					return '!function(){' . $body . '}()';
				default:
					return 'void function(){' . $body . '}()';
			}
		};
		$dom      = strtolower( $c['domain'] );
		$key      = '_' . self::token( $c, 'k', 4 );
		$flag     = '_' . self::token( $c, 'g', 6 );
		$hs       = function ( $what ) use ( $v, $s ) {
			return $v['H'] . '(' . $v['k2'] . '+' . $s( ':' . $what . ':' ) . '+' . $v['d2'] . ')';
		};
		$arr      = function ( array $a ) use ( $s ) {
			return '[' . implode( ',', array_map( $s, $a ) ) . ']';
		};
		$started  = $g( '__tlm' ) . '||' . $g( '__tlx' );
		// 1.2.13: harmless statements (a variable nobody reads) put among others, to vary the structure. None by default
		// (no draw from the stream either: the default writing stays the 1.2.12 one).
		$pads     = 0 < self::$st['pad'] ? array_values( self::js_names( range( 1, 3 * self::$st['pad'] ), array_merge( array( $anchor ), array_values( $v ) ) ) ) : array();
		$pad      = function ( array $stmts ) use ( &$pads, $n, $s ) {
			if ( 0 === self::$st['pad'] ) {
				return $stmts;
			}
			$words = array( 'data', 'item', 'list', 'node', 'page', 'text', 'view', 'main', 'value', 'state' );
			$k     = self::rn( self::$st['pad'] + 1 );
			for ( $i = 0; $i < $k && array() !== $pads; $i++ ) {
				$stmt = 'var ' . array_shift( $pads ) . '=' . ( self::rn( 2 ) ? $n( self::rn( 100000 ) ) : $s( $words[ self::rn( count( $words ) ) ] ) ) . ';';
				array_splice( $stmts, self::rn( count( $stmts ) + 1 ), 0, array( $stmt ) );
			}
			return $stmts;
		};

		// The loader (loader() with shape 2).
		$fh   = 'function ' . $v['H'] . '(' . $v['sh'] . '){var ' . $v['x'] . '=' . $n( 2166136261 ) . ';for(var ' . $v['i1'] . '=' . $n( 0 ) . ';'
			. $v['i1'] . '<' . $v['sh'] . $p( 'length' ) . ';' . $v['i1'] . '++){' . $v['x'] . '^=' . $v['sh'] . $p( 'charCodeAt' ) . '(' . $v['i1'] . ');'
			. $w() . $v['x'] . '=' . $g( 'Math' ) . $p( 'imul' ) . '(' . $v['x'] . ',' . $n( 16777619 ) . ')>>>' . $n( 0 ) . '}return ' . $v['x'] . '}';
		$fx   = 'function ' . $v['X'] . '(' . $v['sx'] . '){return(' . $s( '0000000' ) . '+' . $v['H'] . '(' . $v['sx'] . ')' . $p( 'toString' ) . '(' . $n( 16 ) . '))'
			. $p( 'slice' ) . '(-' . $n( 8 ) . ')}';
		$vars = 'var ' . $v['k2'] . '=' . $s( $c['seed'] ) . ',' . $v['d2'] . '=' . $g( 'Math' ) . $p( 'floor' ) . '(' . $g( 'Date' ) . $p( 'now' ) . '()/' . $n( self::DAY_MS ) . '),'
			. $v['p'] . '=(' . $s( '00000' ) . '+' . $hs( 'p' ) . $p( 'toString' ) . '(' . $n( 36 ) . '))' . $p( 'slice' ) . '(-' . $n( 6 ) . ')' . $p( 'split' ) . "('');"
			. $v['p'] . '[' . $n( 1 ) . ']=' . $hs( 'q' ) . '%' . $n( 10 ) . ';' . $v['p'] . '[' . $n( 4 ) . ']=' . $hs( 'r' ) . '%' . $n( 10 ) . ';'
			. 'var ' . $v['j'] . '=' . $hs( 'n' ) . ',' . $v['h'] . '=' . $v['X'] . '(' . $v['k2'] . '+' . $s( ':a:' ) . '+' . $v['d2'] . ')+' . $v['X'] . '(' . $v['k2'] . '+' . $s( ':b:' ) . '+' . $v['d2'] . '),'
			. $v['v'] . '=[' . $hs( 'v' ) . '%' . $n( 9 ) . '+' . $n( 1 ) . ',' . $hs( 'w' ) . '%' . $n( 10 ) . ',' . $hs( 'x' ) . '%' . $n( 10 ) . ']' . $p( 'join' ) . '(' . $s( '.' ) . '),'
			. $v['w'] . '=' . $arr( array( 'app', 'main', 'core', 'site', 'theme', 'common', 'vendor', 'lib' ) ) . ','
			. $v['cc'] . '=' . $arr( array( 'Bundle', 'Main', 'App', 'Core', 'Common', 'Index' ) ) . ','
			. $v['q'] . '=' . $g( 'location' ) . $p( 'host' ) . ','
			. $v['b'] . '=' . $s( 'https://' ) . '+(' . $v['q'] . '==' . $s( $dom ) . '||' . $v['q'] . '==' . $s( 'www.' . $dom ) . '?' . $v['q'] . ':' . $s( $dom ) . ')+' . $s( '/' ) . '+'
			. $v['p'] . $p( 'join' ) . "('')+" . $s( '/' ) . ','
			. $v['u'] . '=['
			. $v['b'] . '+' . $arr( array( '', 'app.', 'main.', 'bundle.', 'chunk.', 'vendor.', 'runtime.', 'index.', 'polyfill.', 'client.' ) ) . '[' . $v['j'] . '%' . $n( 10 ) . ']+' . $v['h'] . '+' . $s( '.js?ver=' ) . '+' . $v['v'] . ','
			. $v['b'] . '+' . $v['w'] . '[' . $v['j'] . '%' . $n( 8 ) . ']+' . $s( '-' ) . '+' . $v['h'] . '+' . $s( '.min.js?ver=' ) . '+' . $v['v'] . ','
			. $v['b'] . '+' . $v['h'] . '+' . $s( '_' ) . '+' . $v['cc'] . '[' . $v['j'] . '%' . $n( 6 ) . ']+' . $s( '.js?version=' ) . '+' . $v['v'] . ','
			. $v['b'] . '+' . $v['w'] . '[(' . $v['j'] . '>>>' . $n( 4 ) . ')%' . $n( 8 ) . ']+' . $s( '.' ) . '+' . $v['h'] . '+' . $s( '.mjs?src=/cdn-cgi/' ) . '+' . $v['v'] . ','
			. $v['b'] . '+' . $v['h'] . '+' . $s( '?ver=' ) . '+' . $v['v'] . '],' . $v['i'] . '=' . $n( 0 ) . ';';
		$fn   = 'function ' . $v['n'] . '(){if(' . $v['i'] . '<' . $v['u'] . $p( 'length' ) . '){var ' . $v['s2'] . '=' . $g( 'Document' ) . $p( 'prototype' ) . $p( 'createElement' ) . $p( 'call' )
			. '(document,' . $s( 'script' ) . ');' . $v['s2'] . $p( 'async' ) . '=!' . $n( 0 ) . ';'
			. $v['s2'] . $p( 'addEventListener' ) . '(' . $s( 'error' ) . ',' . $v['n'] . ');'
			. $v['s2'] . $p( 'addEventListener' ) . '(' . $s( 'load' ) . ',function(){' . $started . '||' . $v['n'] . '()});'
			. $v['s2'] . $p( 'src' ) . '=' . $v['u'] . '[' . $v['i'] . '++];document' . $p( 'head' ) . $p( 'appendChild' ) . '(' . $v['s2'] . ')}'
			. 'else{try{' . $g( 'localStorage' ) . $p( 'setItem' ) . '(' . $s( $key ) . ',' . $g( 'Date' ) . $p( 'now' ) . '()+' . $n( 600000 ) . ')}catch(' . $v['y2'] . '){}}}';
		$ld   = $run(
			$w() . 'try{if(+' . $g( 'localStorage' ) . $p( 'getItem' ) . '(' . $s( $key ) . ')>' . $g( 'Date' ) . $p( 'now' ) . '())return}catch(' . $v['y1'] . '){}' . $w()
			. 'if(' . $g( $flag ) . ')return;' . $w() . $g( $flag ) . '=' . $n( 1 ) . ';' . $w()
			. implode( $w(), $pad( self::js_shuffle( array( $fh, $fx, $vars, $fn ) ) ) ) . $w() . $v['n'] . '()'
		);

		// The watchdog (watchdog() with shape 2).
		$clocks = self::js_shuffle(
			array(
				'try{' . $g( 'AbortSignal' ) . $p( 'timeout' ) . '(' . $v['m'] . ')' . $p( 'onabort' ) . '=' . $v['k'] . '}catch(' . $v['x1'] . '){}',
				'try{var ' . $v['a'] . '=new(' . $g( 'Animation' ) . ')(new(' . $g( 'KeyframeEffect' ) . ')(null,null,' . $v['m'] . '),document' . $p( 'timeline' ) . ');'
					. $v['a'] . $p( 'onfinish' ) . '=' . $v['k'] . ';' . $v['a'] . $p( 'play' ) . '()}catch(' . $v['x2'] . '){}',
				'new(' . $g( 'Promise' ) . ')(function(' . $v['R'] . '){' . $g( 'setTimeout' ) . '(' . $v['R'] . ',' . $v['m'] . ')})' . $p( 'then' ) . '(' . $v['k'] . ');',
			)
		);
		$fg     = 'function ' . $v['g'] . '(){' . $w() . 'if(' . $d . ')return;' . $w() . $d . '=' . $n( 1 ) . ';' . $w() . 'if(' . $started . ')return;' . $w() . $ld . '}';
		$ft     = 'function ' . $v['T'] . '(' . $v['m'] . ',' . $v['c'] . '){var ' . $v['o'] . '=' . $n( 0 ) . ';function ' . $v['k'] . '(){if(!' . $v['o'] . '){' . $v['o'] . '=' . $n( 1 ) . ';' . $v['c'] . '()}}'
			. $w() . implode( $w(), $pad( $clocks ) ) . '}';
		$ft2    = 'function ' . $v['t'] . '(){' . $v['f'] . '=' . $n( 1 ) . ';' . $v['T'] . '(' . $n( 50 ) . ',' . $v['g'] . ')}';
		return $run(
			$w() . 'var ' . $d . '=' . $n( 0 ) . ',' . $v['e'] . '=document' . $p( 'getElementById' ) . '(' . $s( $tag_id ) . '),' . $v['f'] . '=!' . $v['e'] . ';' . $w()
			. implode( $w(), $pad( self::js_shuffle( array( $fg, $ft, $ft2 ) ) ) ) . $w()
			. 'if(' . $v['e'] . '){' . $v['e'] . $p( 'addEventListener' ) . '(' . $s( 'error' ) . ',' . $v['t'] . ');' . $v['e'] . $p( 'addEventListener' ) . '(' . $s( 'load' ) . ',' . $v['t'] . ')}'
			. $w() . 'if(document' . $p( 'readyState' ) . '==' . $s( 'complete' ) . ')' . $v['T'] . '(' . $n( 500 ) . ',' . $v['g'] . ');else ' . $g( 'addEventListener' ) . '(' . $s( 'load' ) . ',function(){' . $v['T'] . '(' . $n( 500 ) . ',' . $v['g'] . ')});'
			. $w() . $v['T'] . '(' . $n( 6000 ) . ',function(){if(' . $v['f'] . ')' . $v['g'] . '()})' . $w()
		);
	}

	/**
	 * A piece of the loader that is unique to this site (its public seed), to recognise the inline tag in a page.
	 *
	 * @return string '' when Maximum detection is not set up.
	 */
	public static function loader_marker() {
		$c = self::config();
		// Only the quoted seed: an optimizer may rename the variable around it.
		return null === $c ? '' : "'" . $c['seed'] . "'";
	}

	/**
	 * The tag's onload with Maximum detection: if the script loaded but did not start (an empty file from a blocker's
	 * redirect rule), run the same fallback as the tag's own onerror. Not when the service stopped it on purpose.
	 */
	public static function tag_onload() {
		return 'window.__tlm||window.__tlx||this.onerror()';
	}

	/**
	 * Block for Nginx when its static-files rule answers the daily .js addresses itself (they never reach WordPress):
	 * inside the server block of the site, before that rule.
	 */
	public static function nginx_block() {
		return "# BEGIN AntiAdBlock Core\nlocation ~ \"^/" . substr( self::ROUTE_RE, 1 ) . "\" {\n    try_files \$uri \$uri/ /index.php?\$args;\n}\n# END AntiAdBlock Core";
	}
}
