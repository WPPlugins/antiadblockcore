<?php
/**
 * Front-end output: the verification META and the detection script tag.
 *
 * Nothing is printed until the site is connected; the script tag is only
 * enqueued once the domain is verified and there is a tag to serve (a site
 * set up in first-party waits for its DNS record). The script is enqueued
 * with wp_enqueue_script() (async) and served by antiadblockcore.com or by the
 * site's own first-party subdomain; this plugin never bundles or modifies it.
 *
 * Themes that never call wp_head() (hand-made templates, some builders) still
 * get the tag: the page output is buffered and, when neither the tag nor the
 * verification META made it into the HTML, both are added before </head>.
 *
 * @package AntiAdBlockCore
 */

defined( 'ABSPATH' ) || exit;

class AABC_Frontend {

	const HANDLE = 'antiadblock-core';

	/** @var AABC_Frontend|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function register() {
		add_action( 'wp_head', array( $this, 'print_meta' ), 0 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_tag' ), 1 );
		add_filter( 'wp_script_attributes', array( $this, 'script_attributes' ) );
		add_action( 'template_redirect', array( $this, 'start_fallback_buffer' ), PHP_INT_MAX );
		$this->register_cache_exclusions();
	}

	/** @var array|null What the fallback buffer has to guarantee on this request: {meta, tag, markers}. */
	private $fallback = null;

	/** @var string Output held back until </head> shows up. */
	private $carry = '';

	/** @var bool Whether the head of the page has already been dealt with. */
	private $buffer_done = false;

	/** Output is handed over in chunks of this size, so a large response is never held whole. */
	const BUFFER_CHUNK = 65536;

	/** A document whose </head> has not appeared after this many bytes is passed through untouched. */
	const BUFFER_MAX_HEAD = 524288;

	/**
	 * Theme-independent insertion. Starts an output buffer on front-end HTML
	 * requests; when the page reaches </head> without wp_head() having run
	 * (hand-made templates, some builders), the META and the tag are added
	 * there. Only the head of the page is held back; the rest flows as usual.
	 */
	public function start_fallback_buffer() {
		$c    = AABC_Connector::instance();
		$site = $c->site();
		if ( ! $site || ! self::is_front_html_request() ) {
			return;
		}
		/**
		 * Whether the plugin may buffer the head of the page to add a missing tag (themes without wp_head()).
		 *
		 * @param bool $enabled
		 */
		if ( ! apply_filters( 'antiadblock_core_buffer_fallback', true ) ) {
			return;
		}
		$meta = ! empty( $site['verifyToken'] ) && empty( $site['verifiedAt'] ) && ! $c->is_revoked() ? (string) $site['verifyToken'] : '';
		$inject = $this->should_inject();
		// Domain-only delivery (1.2.6): the tag is the inline loader, recognised in the page by its own marker.
		// Never the script address there: without a subdomain it would be the service's own domain.
		$only   = AABC_Connector::delivery_of( $site )['domain_only'];
		$inline = $inject && $only && self::domain_only();
		$tag    = $inject ? ( $only ? ( $inline ? AABC_Max::loader_marker() : '' ) : self::script_url() ) : '';
		if ( '' === $meta && '' === $tag ) {
			return;
		}
		$this->fallback    = array( 'meta' => $meta, 'tag' => $tag, 'inline' => $inline, 'markers' => self::tag_markers( $site ) );
		$this->carry       = '';
		$this->buffer_done = false;
		ob_start( array( $this, 'fallback_buffer' ), self::BUFFER_CHUNK );
	}

	/**
	 * Output buffer callback (see start_fallback_buffer()).
	 *
	 * @param string $chunk Output handed over by PHP.
	 * @param int    $phase PHP_OUTPUT_HANDLER_* flags.
	 * @return string
	 */
	public function fallback_buffer( $chunk, $phase = PHP_OUTPUT_HANDLER_FINAL ) {
		$chunk = is_string( $chunk ) ? $chunk : '';
		$final = (bool) ( $phase & PHP_OUTPUT_HANDLER_FINAL );
		if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
			// ob_clean()/ob_end_clean(): what was held is being thrown away too.
			$this->carry = '';
			return '';
		}
		if ( $this->buffer_done || null === $this->fallback ) {
			$out         = $this->carry . $chunk;
			$this->carry = '';
			return $out;
		}
		$this->carry .= $chunk;
		$head_end     = stripos( $this->carry, '</head>' );
		if ( false === $head_end ) {
			if ( $final || strlen( $this->carry ) > self::BUFFER_MAX_HEAD ) {
				$out               = $this->carry;
				$this->carry       = '';
				$this->buffer_done = true;
				return $out;
			}
			return '';
		}
		$html              = $this->carry;
		$this->carry       = '';
		$this->buffer_done = true;
		return $this->insert_before_head_end( $html, $head_end );
	}

	/**
	 * Add the missing META and tag right before </head>.
	 *
	 * @param string $html     Output up to (and maybe past) </head>.
	 * @param int    $head_end Offset of </head>.
	 * @return string
	 */
	private function insert_before_head_end( $html, $head_end ) {
		// wp_head() ran: WordPress printed whatever belonged there.
		if ( did_action( 'wp_head' ) ) {
			return $html;
		}
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && false === stripos( $header, 'text/html' ) ) {
				return $html;
			}
		}
		$add = '';
		if ( '' !== $this->fallback['meta'] && false === strpos( $html, 'antiadblockcore-verification' ) ) {
			$add .= '<meta name="antiadblockcore-verification" content="' . esc_attr( $this->fallback['meta'] ) . '">' . "\n";
		}
		if ( '' !== $this->fallback['tag'] ) {
			$present = false !== strpos( $html, $this->fallback['tag'] ) || false !== strpos( $html, 'id="' . self::HANDLE . '-js"' ) || false !== strpos( $html, "id='" . self::HANDLE . "-js'" );
			foreach ( $this->fallback['markers'] as $m ) {
				$present = $present || false !== strpos( $html, $m );
			}
			if ( ! $present ) {
				$add .= ( ! empty( $this->fallback['inline'] ) ? self::inline_tag_html( array( 'data-aabc-inserted' => 'fallback' ) ) : self::tag_html( $this->fallback['tag'], array( 'data-aabc-inserted' => 'fallback' ) ) ) . "\n";
				// 1.2.7: the subdomain tag with Maximum detection also gets its watchdog (the inline tag is the loader itself).
				if ( empty( $this->fallback['inline'] ) ) {
					$wd = self::watchdog_html( array( 'data-aabc-inserted' => 'fallback' ) );
					$add .= '' !== $wd ? $wd . "\n" : '';
				}
				// A theme that skips wp_head() but runs wp_footer() would print the
				// enqueued tag again at the bottom: it is already on the page.
				if ( function_exists( 'wp_scripts' ) ) {
					wp_scripts()->done[] = self::HANDLE;
				}
			}
		}
		if ( '' === $add ) {
			return $html;
		}
		return substr( $html, 0, $head_end ) . $add . substr( $html, $head_end );
	}

	/** Front-end GET/HEAD request that renders an HTML page. */
	private static function is_front_html_request() {
		if ( is_admin() || is_feed() || is_embed() || is_robots() || is_trackback() || is_favicon() ) {
			return false;
		}
		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		if ( ( function_exists( 'amp_is_request' ) && amp_is_request() ) || ( function_exists( 'is_amp_endpoint' ) && is_amp_endpoint() ) ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		return in_array( $method, array( 'GET', 'HEAD' ), true );
	}

	/**
	 * Strings that identify any AntiAdBlock Core tag of this site in a page,
	 * whatever address it uses (classic path, first-party subdomain).
	 *
	 * @param array $site Site snapshot.
	 * @return string[]
	 */
	public static function tag_markers( $site ) {
		$out = array();
		if ( is_array( $site ) && ! empty( $site['id'] ) ) {
			$out[] = '/s/' . $site['id'] . '.js';
			$out[] = 'data-aabc-site="' . $site['id'] . '"';
		}
		if ( is_array( $site ) && ! empty( $site['fpHost'] ) ) {
			$out[] = '//' . $site['fpHost'] . '/';
		}
		// Domain-only delivery: the inline loader of this site (its seed).
		if ( is_array( $site ) && AABC_Connector::delivery_of( $site )['domain_only'] && '' !== AABC_Max::loader_marker() ) {
			$out[] = AABC_Max::loader_marker();
		}
		return $out;
	}

	/**
	 * Domain-only delivery (1.2.6): the domain cannot have a first-party subdomain and Maximum detection is on, so the
	 * tag is not a script address but the loader itself, inline: it goes straight to today's addresses under this
	 * domain, which this plugin serves (AABC_Max). False while the local configuration is missing.
	 */
	public static function domain_only() {
		$site = AABC_Connector::instance()->site();
		return $site && AABC_Connector::delivery_of( $site )['domain_only'] && '' !== AABC_Max::loader();
	}

	/**
	 * Markup of the inline tag of domain-only delivery, built by WordPress with wp_get_inline_script_tag(). The
	 * attributes keep optimizers away from it (Cloudflare Rocket Loader, LiteSpeed Cache, WP Rocket).
	 *
	 * @param array $extra Extra attributes.
	 * @return string
	 */
	public static function inline_tag_html( array $extra = array() ) {
		$attrs = array_merge(
			array(
				'id'               => self::HANDLE . '-js',
				'data-cfasync'     => 'false',
				'data-no-optimize' => '1',
				'data-no-defer'    => '1',
				'data-no-minify'   => '1',
				'nowprocket'       => true,
			),
			$extra
		);
		return wp_get_inline_script_tag( AABC_Max::loader(), $attrs );
	}

	/** Domain-only delivery: the inline tag, in <head> (where the enqueued tag would go). */
	public function print_inline_tag() {
		echo self::inline_tag_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by wp_get_inline_script_tag(); the code comes from AABC_Max::loader(), made only of this site's validated seed and domain.
	}

	/**
	 * What a page must contain for its tag to be the current one: the script address or, with domain-only delivery,
	 * this site's piece of the inline loader.
	 *
	 * @return string
	 */
	public static function expected_fragment() {
		return self::domain_only() ? AABC_Max::loader_marker() : self::script_url();
	}

	/**
	 * Markup of the tag for the fallback insertion (same attributes as the enqueued one),
	 * built by WordPress with wp_get_script_tag().
	 *
	 * @param string $url   Script URL.
	 * @param array  $extra Extra attributes.
	 * @return string
	 */
	private static function tag_html( $url, array $extra = array() ) {
		$attrs = array_merge(
			array(
				'async'        => true,
				'src'          => $url,
				'id'           => self::HANDLE . '-js',
				'crossorigin'  => 'anonymous',
				'data-cfasync' => 'false',
			),
			$extra
		);
		// wp_get_script_tag() runs the wp_script_attributes filter: script_attributes() adds the fallback (or, in shape 2, the
		// site's own id) exactly as on the enqueued tag.
		return wp_get_script_tag( $attrs );
	}

	/** Ownership META, on every front page while a site is linked. */
	public function print_meta() {
		$c    = AABC_Connector::instance();
		$site = $c->site();
		if ( ! $site || empty( $site['verifyToken'] ) || $c->is_revoked() ) {
			return;
		}
		echo '<meta name="antiadblockcore-verification" content="' . esc_attr( $site['verifyToken'] ) . '">' . "\n";
	}

	/** The script URL the service told us to use (falls back to the canonical path). */
	public static function script_url() {
		$c    = AABC_Connector::instance();
		$site = $c->site();
		if ( ! $site ) {
			return '';
		}
		$domain = isset( $site['domain'] ) ? (string) $site['domain'] : '';
		$url    = '';
		// The cached payload is raw service output: it goes through the same
		// trust check as the persisted copy, or an altered response could move
		// the tag or downgrade it to plain HTTP for as long as the cache lives.
		$view = $c->view();
		if ( $view && ! empty( $view['site']['scriptUrl'] ) ) {
			$candidate = (string) $view['site']['scriptUrl'];
			if ( self::is_trusted_script_url( $candidate, $domain ) ) {
				$url = $candidate;
			}
		}
		if ( '' === $url && ! empty( $site['scriptUrl'] ) ) {
			// Validated when it was persisted: survives the cache expiring, so a
			// first-party site never falls back to the third-party tag.
			$url = (string) $site['scriptUrl'];
		}
		if ( '' === $url ) {
			$url = AABC_Api_Client::base() . '/s/' . rawurlencode( $site['id'] ) . '.js';
		}
		/**
		 * Filters the detection script URL.
		 *
		 * @param string $url
		 */
		return apply_filters( 'antiadblock_core_script_url', $url );
	}

	/**
	 * The code an administrator pastes into the template by hand, for the
	 * delivery mode in use. First-party: only once the subdomain is active
	 * (with the same fallback as the dashboard's tag). Third-party: the
	 * classic tag. Empty while there is nothing that would work yet.
	 *
	 * Not printed as markup anywhere: shown escaped in the settings page, for
	 * copy-paste. Built by WordPress with wp_get_script_tag(). With Maximum
	 * detection on, its fallback is the daily-address loader (AABC_Max::loader()).
	 */
	public static function manual_tag() {
		$c    = AABC_Connector::instance();
		$site = $c->site();
		if ( ! $site || empty( $site['verifiedAt'] ) ) {
			return '';
		}
		$d         = AABC_Connector::delivery_of( $site );
		// Domain-only delivery: the inline loader is the whole tag (nothing to load from a subdomain).
		if ( $d['domain_only'] ) {
			return '' !== AABC_Max::loader() ? trim( self::inline_tag_html() ) : '';
		}
		$canonical = AABC_Api_Client::base() . '/s/' . rawurlencode( $site['id'] ) . '.js';
		// First-party not active yet: nothing to paste, unless the third-party tag keeps serving meanwhile (then that one,
		// or a site in Manual during the switch would be left with no script at all).
		if ( $d['fp_pending'] && ! $d['keep_third'] ) {
			return '';
		}
		$url = $d['fp_pending'] ? $canonical : self::script_url();
		if ( '' === $url ) {
			return '';
		}
		$max = self::max_onerror();
		if ( $d['fp_active'] && $url !== $canonical && '' !== $max && 2 === AABC_Max::shape() ) {
			// 1.2.9, shape 2: the same markup as the enqueued tag (see script_attributes() and watchdog_html()).
			$attrs = array(
				'async'        => true,
				'src'          => $url,
				'id'           => AABC_Max::tag_id(),
				'crossorigin'  => 'anonymous',
				'data-cfasync' => 'false',
			);
			return trim( wp_get_script_tag( $attrs ) ) . "\n" . trim( self::watchdog_html() );
		} elseif ( $d['fp_active'] && $url !== $canonical && '' !== $max ) {
			// Maximum detection: the fallback goes through this domain's daily addresses, not the service's domain.
			$attrs = array(
				'async'       => true,
				'src'         => $url,
				'id'          => self::HANDLE . '-js',
				'crossorigin' => 'anonymous',
				'onerror'     => $max,
				'onload'      => AABC_Max::tag_onload(),
			);
			// 1.2.7: the watchdog goes with it (see AABC_Max::watchdog()).
			return trim( wp_get_script_tag( $attrs ) ) . "\n" . trim( self::watchdog_html() );
		} elseif ( $d['fp_active'] && $url !== $canonical ) {
			$attrs = array(
				'async'         => true,
				'src'           => $url,
				'crossorigin'   => 'anonymous',
				'data-fallback' => $canonical,
				'onerror'       => 'var s=document.createElement(this.tagName);s.async=true;s.src=this.dataset.fallback;document.head.appendChild(s)',
			);
		} else {
			$attrs = array(
				'async'          => true,
				'src'            => $url,
				'data-aabc-site' => $site['id'],
				'crossorigin'    => 'anonymous',
			);
		}
		return trim( wp_get_script_tag( $attrs ) );
	}

	/**
	 * Whether a script URL coming from the service can be trusted: HTTPS and
	 * either the service host or this site's own domain (first-party delivery).
	 * Defence in depth, so a wrong or tampered response can never point the tag
	 * somewhere else or downgrade it to plain HTTP.
	 *
	 * @param string $url    URL to check.
	 * @param string $domain Domain registered for this site.
	 * @return bool
	 */
	public static function is_trusted_script_url( $url, $domain ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' !== strtolower( $parts['scheme'] ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		$base = strtolower( (string) wp_parse_url( AABC_Api_Client::base(), PHP_URL_HOST ) );
		if ( '' !== $base && $host === $base ) {
			return true;
		}
		$domain = strtolower( (string) $domain );
		if ( '' === $domain ) {
			return false;
		}
		return $host === $domain || substr( $host, - ( strlen( $domain ) + 1 ) ) === '.' . $domain;
	}

	public function enqueue_tag() {
		if ( ! $this->should_inject() ) {
			return;
		}
		// Domain-only delivery: no script address to enqueue; the inline loader is printed in <head> instead, right
		// before the enqueued scripts (which WordPress prints at priority 9).
		$site = AABC_Connector::instance()->site();
		if ( $site && AABC_Connector::delivery_of( $site )['domain_only'] ) {
			if ( '' !== AABC_Max::loader() ) {
				add_action( 'wp_head', array( $this, 'print_inline_tag' ), 8 );
			}
			return;
		}
		$url = self::script_url();
		if ( '' === $url ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, $url, array(), null, array( 'strategy' => 'async', 'in_footer' => false ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		// 1.2.7: with Maximum detection, the watchdog right after the head scripts (WordPress prints them at priority 9). Not attached to the tag
		// with wp_add_inline_script(): an inline "after" script would make WordPress load the tag without async.
		if ( '' !== self::max_onerror() ) {
			add_action( 'wp_head', array( $this, 'print_watchdog' ), 10 );
		}
	}

	/** 1.2.7: the Maximum detection watchdog (AABC_Max::watchdog()), once per page. */
	public function print_watchdog() {
		echo self::watchdog_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by wp_get_inline_script_tag(); the code comes from AABC_Max::watchdog(), made only of this site's seed and domain.
	}

	/**
	 * Markup of the watchdog, or '' when Maximum detection is off. Same optimizer opt-outs as the inline tag.
	 *
	 * @param array $extra Extra attributes.
	 * @return string
	 */
	public static function watchdog_html( array $extra = array() ) {
		if ( '' === self::max_onerror() ) {
			return '';
		}
		// 1.2.9, shape 2: the watchdog finds the tag by its own id and goes without optimizer attributes (the exclusions of the
		// optimizers are added by its text, see register_cache_exclusions()), so neither its text nor its attributes say what it is.
		if ( 2 === AABC_Max::shape() ) {
			$code = AABC_Max::watchdog( AABC_Max::tag_id(), 2 );
			return '' === $code ? '' : wp_get_inline_script_tag( $code, $extra );
		}
		$code = AABC_Max::watchdog();
		if ( '' === $code ) {
			return '';
		}
		$attrs = array_merge(
			array(
				'data-cfasync'     => 'false',
				'data-no-optimize' => '1',
				'data-no-defer'    => '1',
				'data-no-minify'   => '1',
				'nowprocket'       => true,
			),
			$extra
		);
		return wp_get_inline_script_tag( $code, $attrs );
	}

	/** crossorigin + Cloudflare Rocket Loader opt-out on our tag only; with Maximum detection, its fallback. */
	public function script_attributes( $attributes ) {
		if ( isset( $attributes['id'] ) && self::HANDLE . '-js' === $attributes['id'] ) {
			$attributes['crossorigin']  = 'anonymous';
			$attributes['data-cfasync'] = 'false';
			$onerror                    = self::max_onerror();
			if ( '' !== $onerror && 2 === AABC_Max::shape() ) {
				// 1.2.9, shape 2: an id of this site instead of the handle's, and no onerror/onload (the watchdog listens to the
				// element itself; a blocker that strips those attributes or removes the element by its id finds nothing).
				$attributes['id'] = AABC_Max::tag_id();
			} elseif ( '' !== $onerror ) {
				$attributes['onerror'] = $onerror;
				$attributes['onload']  = AABC_Max::tag_onload();
			}
		}
		return $attributes;
	}

	/**
	 * Maximum detection on (the service says so and this WordPress has its configuration): the tag's fallback through
	 * today's addresses under this domain, built locally (AABC_Max::loader()). Empty otherwise.
	 */
	public static function max_onerror() {
		$site = AABC_Connector::instance()->site();
		if ( ! $site || empty( $site['maxOn'] ) ) {
			return '';
		}
		return AABC_Max::loader();
	}

	/**
	 * Whether the tag belongs on the current request.
	 */
	public function should_inject() {
		$c = AABC_Connector::instance();
		if ( ! $c->site() || ! $c->is_verified() || $c->is_revoked() ) {
			return false;
		}
		// First-party chosen and its subdomain not active yet: nothing to serve,
		// unless the classic tag was already running here before the switch.
		if ( ! AABC_Connector::is_serving( $c->site() ) ) {
			return false;
		}
		if ( is_admin() || is_feed() || is_embed() || is_robots() || is_trackback() || is_preview() ) {
			return false;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return false;
		}
		if ( ( function_exists( 'amp_is_request' ) && amp_is_request() ) || ( function_exists( 'is_amp_endpoint' ) && is_amp_endpoint() ) ) {
			return false;
		}
		$settings = $c->settings();
		if ( 'auto' !== $settings['mode'] ) {
			return false; // Paused on this WordPress, or the administrator pastes the tag by hand.
		}
		if ( ! empty( $settings['skip_logged_in'] ) && is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			return false;
		}
		if ( $this->is_excluded( $settings['excluded'] ) ) {
			return false;
		}
		/**
		 * Last word on whether the detection script loads on this request.
		 *
		 * @param bool $inject
		 */
		return (bool) apply_filters( 'antiadblock_core_should_inject', true );
	}

	private function is_excluded( array $rules ) {
		if ( empty( $rules ) ) {
			return false;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		foreach ( $rules as $rule ) {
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
			if ( is_page( $rule ) || is_single( $rule ) ) {
				return true;
			}
		}
		return false;
	}

	// ── Cache / optimizer plugins ───────────────────────────────────────────

	private function register_cache_exclusions() {
		$site   = AABC_Connector::instance()->site();
		$handle = self::HANDLE;
		// The tag is served either from antiadblockcore.com or, with
		// first-party delivery, from a subdomain of this very site: every
		// optimizer has to skip both forms. The first-party path is unique to
		// each site and has no fixed shape, so the whole subdomain is matched
		// (same marker as tag_markers()).
		$frags = array( 'antiadblockcore.com/s/' );
		$hosts = array( 'antiadblockcore.com' );
		if ( $site && ! empty( $site['id'] ) ) {
			$frags[] = '/s/' . $site['id'] . '.js';
		}
		if ( $site && ! empty( $site['fpHost'] ) ) {
			$frags[] = '//' . $site['fpHost'] . '/';
			$hosts[] = $site['fpHost'];
		}
		// Domain-only delivery: the tag is an inline script; optimizers match inline code by a piece of its text.
		// 1.2.7: with Maximum detection the watchdog is an inline script too (it carries the same loader).
		if ( $site && ( AABC_Connector::delivery_of( $site )['domain_only'] || ! empty( $site['maxOn'] ) ) ) {
			$frags[] = "getItem('_cfx')";
			// 1.2.9, shape 2: the watchdog has no fixed text; this site's piece of it identifies it. 1.2.12: its text changes
			// every day (not even the seed is written plainly): the anchors of yesterday, today and tomorrow identify it.
			if ( 2 === AABC_Max::shape() ) {
				foreach ( AABC_Max::anchors() as $anchor ) {
					$frags[] = $anchor;
				}
			}
		}
		$append = function ( $list ) use ( $frags, $handle ) {
			$list = is_array( $list ) ? $list : array();
			foreach ( $frags as $frag ) {
				$list[] = $frag;
			}
			$list[] = $handle;
			return $list;
		};
		// WP Rocket
		add_filter( 'rocket_exclude_js', $append );
		add_filter( 'rocket_delay_js_exclusions', $append );
		add_filter( 'rocket_exclude_defer_js', $append );
		add_filter( 'rocket_minify_excluded_external_js', function ( $list ) use ( $hosts ) {
			$list = is_array( $list ) ? $list : array();
			foreach ( $hosts as $host ) {
				$list[] = $host;
			}
			return $list;
		} );
		// LiteSpeed Cache
		add_filter( 'litespeed_optimize_js_excludes', $append );
		add_filter( 'litespeed_optm_js_defer_exc', $append );
		add_filter( 'litespeed_optm_gm_js_exc', $append );
		// Autoptimize (comma-separated string)
		add_filter( 'autoptimize_filter_js_exclude', function ( $list ) use ( $frags ) {
			return ( is_string( $list ) && '' !== $list ? $list . ',' : '' ) . implode( ',', $frags );
		} );
		// SiteGround Optimizer
		add_filter( 'sgo_js_minify_exclude', $append );
		add_filter( 'sgo_js_async_exclude', $append );
		// Perfmatters / Flying Press
		add_filter( 'perfmatters_delay_js_exclusions', $append );
		add_filter( 'flying_press_exclude_from_delay', $append );
		// W3 Total Cache
		add_filter( 'w3tc_minify_js_do_tag_minification', function ( $do, $tag, $file ) use ( $frags ) {
			if ( is_string( $file ) ) {
				foreach ( $frags as $frag ) {
					if ( false !== strpos( $file, $frag ) ) {
						return false;
					}
				}
			}
			return $do;
		}, 10, 3 );
	}

	/** Purge page caches of the common cache plugins after a change (best-effort). */
	public static function purge_caches() {
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		// LiteSpeed Cache's own purge hook (third-party name, invoked on purpose).
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}
		// Nothing for Autoptimize: its cache holds optimized CSS and JS, not
		// pages, and our tag is kept out of its aggregation (see above).
		if ( class_exists( 'WpeCommon' ) && method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) {
			WpeCommon::purge_varnish_cache();
		}
		// Deliberately no wp_cache_flush(): every page cache above is purged
		// through its own API, and emptying the whole object cache of somebody
		// else's site over a tag change is not ours to do.
	}
}
