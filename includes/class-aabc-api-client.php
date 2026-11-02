<?php
/**
 * HTTP client for the AntiAdBlock Core plugin API (/api/plugin/v1).
 *
 * Every call is server-to-server (PHP -> antiadblockcore.com) through the
 * WordPress HTTP API, with TLS verification on, no redirects and a 15 s
 * timeout. The site token never reaches the browser.
 *
 * @package AntiAdBlockCore
 */

defined( 'ABSPATH' ) || exit;

class AABC_Api_Client {

	const TIMEOUT = 15;

	/**
	 * Delivery changes and first-party checks reserve or look up the subdomain at the
	 * certificate service, which can take several seconds. Kept under the usual
	 * 30-second PHP limit of the request that waits for them.
	 */
	const DELIVERY_TIMEOUT = 25;

	/**
	 * Perform a request against the plugin API.
	 *
	 * @param string      $method GET or POST.
	 * @param string      $path   Path under /api/plugin/v1, starting with "/".
	 * @param array|null  $body   JSON body for POST.
	 * @param string|null $token   Site token for authenticated calls.
	 * @param int         $timeout Seconds to wait for the answer.
	 * @return array {ok:bool, status:int, data:array, code:string|null, error:string|null}
	 */
	public static function request( $method, $path, $body = null, $token = null, $timeout = self::TIMEOUT ) {
		$url  = self::base() . '/api/plugin/v1' . $path;
		$args = array(
			'method'      => $method,
			'timeout'     => (int) $timeout,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array(
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
				'X-Aabc-Plugin' => AABC_VERSION,
			),
		);
		if ( $token ) {
			$args['headers']['Authorization'] = 'Bearer ' . $token;
		}
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'data'   => array(),
				'code'   => 'network',
				'error'  => $res->get_error_message(),
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $res );
		$raw    = wp_remote_retrieve_body( $res );
		$data   = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		$code = isset( $data['code'] ) && is_string( $data['code'] ) ? $data['code'] : null;
		return array(
			'ok'     => $status >= 200 && $status < 300,
			'status' => $status,
			'data'   => $data,
			'code'   => $code,
			'error'  => isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : null,
		);
	}

	/** Service base URL (production, unless a dev build overrides it). */
	public static function base() {
		$base = untrailingslashit( AABC_API_BASE );
		/**
		 * Filters the service base URL. Only meaningful for development builds.
		 *
		 * @param string $base
		 */
		return apply_filters( 'antiadblock_core_api_base', $base );
	}

	public static function connect_start( array $payload ) {
		return self::request( 'POST', '/connect/start', $payload );
	}

	public static function connect_poll( $device_code ) {
		return self::request( 'POST', '/connect/poll', array( 'device_code' => $device_code ) );
	}

	public static function site( $token ) {
		return self::request( 'GET', '/site', null, $token );
	}

	public static function verify( $token, $preferred_host ) {
		return self::request( 'POST', '/site/verify', array( 'preferredHost' => $preferred_host ), $token );
	}

	/** Switch the delivery mode (FIRST_PARTY | THIRD_PARTY). Servers without the endpoint answer 404. */
	public static function set_delivery( $token, $mode ) {
		return self::request( 'POST', '/site/delivery', array( 'mode' => $mode ), $token, self::DELIVERY_TIMEOUT );
	}

	/** Check the first-party DNS record right now instead of waiting for the next status read. */
	public static function check_delivery( $token ) {
		return self::request( 'POST', '/site/delivery', array( 'action' => 'check' ), $token, self::DELIVERY_TIMEOUT );
	}

	/**
	 * Maximum detection (enable | check | disable). "check" makes the service call this WordPress back, so it waits longer.
	 *
	 * @param string $token  Site token.
	 * @param string $action enable|check|disable.
	 */
	public static function max( $token, $action ) {
		return self::request( 'POST', '/site/max', array( 'action' => $action ), $token, 'check' === $action ? 70 : self::DELIVERY_TIMEOUT );
	}

	public static function disconnect( $token ) {
		return self::request( 'POST', '/disconnect', array(), $token );
	}
}
