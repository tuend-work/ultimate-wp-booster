<?php
namespace Ultimate_WP_Booster\Engine\Security;

use Ultimate_WP_Booster\Engine\Options\Options;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

/**
 * AntiBotProtection — Lightweight L7 DDoS & Bot Flood Shield with SEO-safe
 * Forward-Confirmed Reverse DNS (FCrDNS) verification for search engine crawlers.
 *
 * Runs at `plugins_loaded` priority 1 before heavy plugins/themes/DB queries load.
 */
class AntiBotProtection {

	private const COOKIE_NAME = 'uwb_human_v1';

	/**
	 * Default abusive scraper / scanner User-Agent tokens (substring match, case-insensitive).
	 */
	public const DEFAULT_BAD_BOTS = "MJ12bot\nSemrushBot\nAhrefsBot\nDotBot\nBLEXBot\nBytespider\nPetalBot\nDataForSeoBot\nSogou\nBarkrowler";

	/**
	 * Supported search engine crawlers for FCrDNS verification.
	 * Maps UA regex => allowed reverse-DNS hostname suffix regex.
	 */
	private const VERIFIED_CRAWLERS = array(
		'/Googlebot|Google-InspectionTool|Storebot-Google|Mediapartners-Google|AdsBot-Google|GoogleOther|Google-Extended/i' => '/\.google(bot)?\.com$/i',
		'/bingbot|msnbot|BingPreview|adidxbot/i' => '/\.search\.msn\.com$/i',
		'/Applebot/i' => '/\.applebot\.apple\.com$/i',
		'/YandexBot|YandexImages|YandexMobileBot/i' => '/\.yandex\.(ru|net|com)$/i',
	);

	/**
	 * Official Cloudflare IPv4 & IPv6 CIDR ranges.
	 */
	private const CLOUDFLARE_CIDRS = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * Private/loopback proxy CIDRs trusted to forward client IP headers.
	 */
	private const TRUSTED_PROXY_CIDRS = array(
		'127.0.0.0/8',
		'10.0.0.0/8',
		'172.16.0.0/12',
		'192.168.0.0/16',
		'::1/128',
		'fc00::/7',
	);

	/**
	 * Entry point hooked to `plugins_loaded` (priority 1).
	 */
	public static function handle_request(): void {
		if ( ! (int) Options::get( 'uwb_antibot_enabled', 0 ) ) {
			return;
		}

		// Handle Google reCAPTCHA v2/v3 verification POST before system bypasses
		if (
			strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) === 'POST'
			&& isset( $_POST['uwb_antibot_verify'] )
			&& $_POST['uwb_antibot_verify'] === '1'
		) {
			self::handle_recaptcha_verification( self::get_client_ip(), $_SERVER['HTTP_USER_AGENT'] ?? '' );
			return;
		}

		if ( self::should_bypass_system_request() ) {
			return;
		}

		$uri        = $_SERVER['REQUEST_URI'] ?? '';
		$query_str  = $_SERVER['QUERY_STRING'] ?? '';
		$client_ip  = self::get_client_ip();
		$user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

		// 1. Whitelisted IPs (admin-configured CIDR/IPs or local server)
		if ( self::is_ip_whitelisted( $client_ip ) ) {
			return;
		}

		// 2. Excluded URL paths
		if ( self::is_path_excluded( $uri ) ) {
			return;
		}

		// 3. Internal UWB Preloader bypass
		if ( self::is_internal_preloader( $user_agent ) ) {
			return;
		}

		// 4. Verify legitimate search engine crawlers (SEO protection via FCrDNS)
		if ( self::is_verified_search_bot( $client_ip, $user_agent ) ) {
			return;
		}

		// 5. Block empty User-Agent or known bad bots / scrapers immediately
		if ( (int) Options::get( 'uwb_antibot_block_bad_bots', 1 ) && self::is_bad_bot( $user_agent ) ) {
			self::send_block_response( 403, 'Access denied.' );
		}

		// 6. Check if the user already holds a valid signed human-pass cookie
		if ( self::has_valid_human_cookie( $client_ip, $user_agent ) ) {
			return;
		}

		// 6.5 Protect wp-login.php: block direct POST brute-force without human cookie, challenge GET
		$is_login_request = (int) Options::get( 'uwb_antibot_protect_login', 1 ) && stripos( $uri, 'wp-login.php' ) !== false;
		if ( $is_login_request && strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) === 'POST' ) {
			self::send_block_response( 403, 'Access denied. Please load the login page in a browser with JavaScript enabled.' );
		}

		// 7. Determine if request targets heavy dynamic URLs, wp-login.php, exceeds L7 burst rate limit, or is flagged for 404 flood
		$is_suspicious = $is_login_request || self::is_suspicious_dynamic_request( $uri, $query_str );
		$rate_exceeded = (int) Options::get( 'uwb_antibot_rate_limit_enabled', 1 )
			&& self::is_rate_limit_exceeded( $client_ip );
		$flood_404     = (int) Options::get( 'uwb_antibot_404_enabled', 1 )
			&& self::is_404_limit_exceeded( $client_ip, false );

		if ( ! $is_suspicious && ! $rate_exceeded && ! $flood_404 ) {
			return;
		}

		// 8. Serve SEO-safe JS Challenge (HTTP 429 + noindex so bots never index challenge HTML)
		self::serve_js_challenge( $client_ip, $user_agent );
	}

	/**
	 * Track 404 responses on `template_redirect` (priority 1) and trigger JS Challenge
	 * when an IP hits too many 404 URLs within 60 seconds.
	 */
	public static function handle_template_redirect(): void {
		if ( ! function_exists( 'is_404' ) || ! is_404() ) {
			return;
		}

		if ( ! (int) Options::get( 'uwb_antibot_enabled', 0 ) || ! (int) Options::get( 'uwb_antibot_404_enabled', 1 ) ) {
			return;
		}

		if ( self::should_bypass_system_request() ) {
			return;
		}

		$uri        = $_SERVER['REQUEST_URI'] ?? '';
		$client_ip  = self::get_client_ip();
		$user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

		if ( self::is_ip_whitelisted( $client_ip ) || self::is_path_excluded( $uri ) || self::is_internal_preloader( $user_agent ) ) {
			return;
		}

		if ( self::is_verified_search_bot( $client_ip, $user_agent ) || self::has_valid_human_cookie( $client_ip, $user_agent ) ) {
			return;
		}

		if ( self::is_404_limit_exceeded( $client_ip, true ) ) {
			self::serve_js_challenge( $client_ip, $user_agent );
		}
	}

	/**
	 * Bypass admin, AJAX, REST, CRON, CLI, POST, logged-in users, robots.txt, and XML sitemaps.
	 */
	private static function should_bypass_system_request(): bool {
		if ( PHP_SAPI === 'cli' || defined( 'WP_CLI' ) || defined( 'DOING_CRON' ) || defined( 'DOING_AJAX' ) ) {
			return true;
		}

		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return true;
		}

		$uri = $_SERVER['REQUEST_URI'] ?? '';

		// Allow POST requests except wp-login.php when login protection is enabled
		$is_login_protected = (int) Options::get( 'uwb_antibot_protect_login', 1 ) && stripos( $uri, 'wp-login.php' ) !== false;
		if ( strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) === 'POST' && ! $is_login_protected ) {
			return true;
		}

		// Check WP logged-in cookie early (is_user_logged_in() isn't always reliable before init)
		foreach ( $_COOKIE as $c_name => $c_val ) {
			if ( strpos( $c_name, 'wordpress_logged_in_' ) === 0 && ! empty( $c_val ) ) {
				return true;
			}
		}

		$system_paths = array( 'wp-admin', 'wp-cron.php', 'wp-json', 'wc-ajax', 'xmlrpc.php', 'admin-ajax.php', 'robots.txt', 'ads.txt', '.well-known/' );
		if ( ! $is_login_protected ) {
			$system_paths[] = 'wp-login.php';
		}
		foreach ( $system_paths as $path ) {
			if ( stripos( $uri, $path ) !== false ) {
				return true;
			}
		}

		// Always allow XML sitemaps & XSL stylesheets for SEO
		if ( preg_match( '/sitemap[^\/]*\.(xml|xsl)(\?|$)/i', $uri ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Extract real client IP, trusting Cloudflare/proxy headers only when REMOTE_ADDR
	 * belongs to Cloudflare's IP ranges or a local/private reverse proxy.
	 */
	public static function get_client_ip(): string {
		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
		if ( ! filter_var( $remote_addr, FILTER_VALIDATE_IP ) ) {
			return '';
		}

		$is_cf_or_proxy = self::ip_matches_cidrs( $remote_addr, self::CLOUDFLARE_CIDRS )
			|| self::ip_matches_cidrs( $remote_addr, self::TRUSTED_PROXY_CIDRS );

		if ( $is_cf_or_proxy && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$cf_ip = trim( explode( ',', (string) $_SERVER['HTTP_CF_CONNECTING_IP'] )[0] );
			if ( filter_var( $cf_ip, FILTER_VALIDATE_IP ) ) {
				return $cf_ip;
			}
		}

		if ( self::ip_matches_cidrs( $remote_addr, self::TRUSTED_PROXY_CIDRS ) ) {
			foreach ( array( 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) as $header ) {
				if ( empty( $_SERVER[ $header ] ) ) {
					continue;
				}
				$ip = trim( explode( ',', (string) $_SERVER[ $header ] )[0] );
				if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					return $ip;
				}
			}
		}

		return $remote_addr;
	}

	/**
	 * Check whether an IP falls within any CIDR in the given list.
	 */
	private static function ip_matches_cidrs( string $ip, array $cidrs ): bool {
		foreach ( $cidrs as $cidr ) {
			if ( self::ip_in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check if the IP matches loopback (only when REMOTE_ADDR itself is loopback)
	 * or admin-configured whitelist (supports CIDR).
	 */
	private static function is_ip_whitelisted( string $ip ): bool {
		if ( $ip === '' ) {
			return true;
		}

		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
		if ( ( $ip === '127.0.0.1' || $ip === '::1' ) && ( $remote_addr === '127.0.0.1' || $remote_addr === '::1' ) ) {
			return true;
		}

		if ( ! empty( $_SERVER['SERVER_ADDR'] ) && $ip === $_SERVER['SERVER_ADDR'] && $remote_addr === $_SERVER['SERVER_ADDR'] ) {
			return true;
		}

		$raw = (string) Options::get( 'uwb_antibot_whitelist_ips', '' );
		if ( $raw === '' ) {
			return false;
		}

		$lines = array_filter( array_map( 'trim', explode( "\n", $raw ) ) );
		foreach ( $lines as $rule ) {
			if ( strpos( $rule, '/' ) !== false ) {
				if ( self::ip_in_cidr( $ip, $rule ) ) {
					return true;
				}
			} elseif ( $ip === $rule ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * IPv4/IPv6 CIDR matching.
	 */
	private static function ip_in_cidr( string $ip, string $cidr ): bool {
		list( $subnet, $bits ) = array_pad( explode( '/', $cidr, 2 ), 2, null );
		$ip_bin     = @inet_pton( $ip );
		$subnet_bin = @inet_pton( $subnet );
		if ( $ip_bin === false || $subnet_bin === false || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
			return false;
		}

		$bits = (int) $bits;
		$max  = strlen( $ip_bin ) * 8;
		if ( $bits < 0 || $bits > $max ) {
			return false;
		}

		$bytes = intdiv( $bits, 8 );
		$rem   = $bits % 8;

		if ( $bytes > 0 && substr( $ip_bin, 0, $bytes ) !== substr( $subnet_bin, 0, $bytes ) ) {
			return false;
		}
		if ( $rem > 0 ) {
			$mask = ( 0xFF << ( 8 - $rem ) ) & 0xFF;
			if ( ( ord( $ip_bin[ $bytes ] ) & $mask ) !== ( ord( $subnet_bin[ $bytes ] ) & $mask ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Check excluded URI paths configured by admin.
	 */
	private static function is_path_excluded( string $uri ): bool {
		$raw = (string) Options::get( 'uwb_antibot_exclude_paths', '' );
		if ( $raw === '' ) {
			return false;
		}
		$lines = array_filter( array_map( 'trim', explode( "\n", $raw ) ) );
		foreach ( $lines as $pattern ) {
			if ( $pattern !== '' && stripos( $uri, $pattern ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Allow UWB's own Sitemap Preloader requests.
	 */
	private static function is_internal_preloader( string $user_agent ): bool {
		if ( isset( $_SERVER['HTTP_X_UWB_PRELOAD'] ) ) {
			$secret = (string) Options::get( 'uwb_preload_secret_key', '' );
			if ( $secret !== '' && hash_equals( $secret, (string) $_SERVER['HTTP_X_UWB_PRELOAD'] ) ) {
				return true;
			}
		}
		return stripos( $user_agent, 'UWB-Preloader' ) !== false;
	}

	/**
	 * Verify search engine crawlers using Forward-Confirmed Reverse DNS (FCrDNS)
	 * supporting both IPv4 (A) and IPv6 (AAAA) records, cached via transients.
	 */
	public static function is_verified_search_bot( string $ip, string $user_agent ): bool {
		if ( $ip === '' || $user_agent === '' ) {
			return false;
		}

		$expected_host_regex = null;
		foreach ( self::VERIFIED_CRAWLERS as $ua_regex => $host_regex ) {
			if ( preg_match( $ua_regex, $user_agent ) ) {
				$expected_host_regex = $host_regex;
				break;
			}
		}

		if ( $expected_host_regex === null ) {
			return false;
		}

		$cache_key = 'uwb_vbot_' . md5( $ip );
		$cached    = get_transient( $cache_key );
		if ( $cached !== false ) {
			return ( $cached === 'yes' );
		}

		// Step 1: Reverse DNS lookup
		$hostname = @gethostbyaddr( $ip );
		if ( ! $hostname || $hostname === $ip || ! preg_match( $expected_host_regex, $hostname ) ) {
			set_transient( $cache_key, 'no', 6 * HOUR_IN_SECONDS );
			return false;
		}

		// Step 2: Forward DNS lookup (supports multiple A and AAAA records)
		$matched = false;
		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $hostname, DNS_A | DNS_AAAA );
			if ( is_array( $records ) ) {
				foreach ( $records as $rec ) {
					$rec_ip = $rec['ip'] ?? $rec['ipv6'] ?? '';
					if ( $rec_ip !== '' && strcasecmp( $rec_ip, $ip ) === 0 ) {
						$matched = true;
						break;
					}
				}
			}
		}

		if ( ! $matched ) {
			$resolved = @gethostbyname( $hostname );
			if ( $resolved && strcasecmp( $resolved, $ip ) === 0 ) {
				$matched = true;
			}
		}

		set_transient( $cache_key, $matched ? 'yes' : 'no', ( $matched ? 24 : 6 ) * HOUR_IN_SECONDS );
		return $matched;
	}

	/**
	 * Detect empty User-Agent or known abusive scrapers.
	 */
	private static function is_bad_bot( string $user_agent ): bool {
		$ua = trim( $user_agent );
		if ( $ua === '' ) {
			return true;
		}

		$list = (string) Options::get( 'uwb_antibot_bad_bots_list', self::DEFAULT_BAD_BOTS );
		$bots = array_filter( array_map( 'trim', explode( "\n", $list ) ) );
		foreach ( $bots as $bot ) {
			if ( $bot !== '' && stripos( $ua, $bot ) !== false ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if the current request hits resource-heavy dynamic endpoints.
	 */
	private static function is_suspicious_dynamic_request( string $uri, string $query_str ): bool {
		// A. Site search (?s=)
		if ( (int) Options::get( 'uwb_antibot_challenge_search', 1 ) && isset( $_GET['s'] ) ) {
			return true;
		}

		// B. Heavy product/attribute filters (WooCommerce, YITH, pa_*, min_price, etc.)
		if ( (int) Options::get( 'uwb_antibot_challenge_filters', 1 ) ) {
			if ( isset( $_GET['yith_wcan'] ) || preg_match( '/(^|&)(filter_|query_type_|pa_|min_price=|max_price=|rating_filter=|yith_)/i', $query_str ) ) {
				return true;
			}
		}

		// C. Deep pagination (/page/2+, ?paged=2+)
		if ( (int) Options::get( 'uwb_antibot_challenge_deep_page', 1 ) ) {
			$threshold = max( 2, (int) Options::get( 'uwb_antibot_deep_page_threshold', 2 ) );
			if ( preg_match( '#/page/([0-9]+)/?#', $uri, $m ) && (int) $m[1] >= $threshold ) {
				return true;
			}
			if ( isset( $_GET['paged'] ) && (int) $_GET['paged'] >= $threshold ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Lightweight 10-second rate limiter per IP.
	 * Uses external Object Cache or APCu when available; otherwise uses lock-free
	 * atomic 1-byte O_APPEND files in `wp-content/cache/uwb-ratelimit/` (never writes to wp_options).
	 */
	private static function is_rate_limit_exceeded( string $ip ): bool {
		if ( $ip === '' ) {
			return false;
		}

		$max_req = max( 5, (int) Options::get( 'uwb_antibot_rate_limit_max', 5 ) );
		$window  = 10; // seconds
		$bucket  = (int) floor( time() / $window );
		$key     = 'uwb_rl_' . md5( $ip . '_' . $bucket );

		// 1. External Object Cache (Redis / Memcached)
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			if ( wp_cache_add( $key, 1, 'uwb_rl', $window + 2 ) ) {
				return false;
			}
			$count = (int) wp_cache_incr( $key, 1, 'uwb_rl' );
			return $count > $max_req;
		}

		// 2. APCu in-memory atomic increment
		if ( function_exists( 'apcu_inc' ) && function_exists( 'apcu_add' ) ) {
			if ( apcu_add( $key, 1, $window + 2 ) ) {
				return false;
			}
			$count = (int) apcu_inc( $key );
			return $count > $max_req;
		}

		// 3. Lock-free file-based counter in wp-content/cache/uwb-ratelimit/
		return self::file_rate_limit_exceeded( md5( $ip ), $bucket, $max_req );
	}

	/**
	 * Track or check 404 flood count per IP in a 60-second window (Object Cache -> APCu -> lock-free file).
	 */
	private static function is_404_limit_exceeded( string $ip, bool $increment ): bool {
		if ( $ip === '' ) {
			return false;
		}

		$max_404 = max( 3, (int) Options::get( 'uwb_antibot_404_max', 10 ) );
		$window  = 60; // seconds
		$bucket  = (int) floor( time() / $window );
		$key     = 'uwb_404_' . md5( $ip . '_' . $bucket );

		// 1. External Object Cache (Redis / Memcached)
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			if ( ! $increment ) {
				return (int) wp_cache_get( $key, 'uwb_rl' ) > $max_404;
			}
			if ( wp_cache_add( $key, 1, 'uwb_rl', $window + 5 ) ) {
				return false;
			}
			return (int) wp_cache_incr( $key, 1, 'uwb_rl' ) > $max_404;
		}

		// 2. APCu
		if ( function_exists( 'apcu_inc' ) && function_exists( 'apcu_add' ) ) {
			if ( ! $increment ) {
				$val = apcu_fetch( $key );
				return $val !== false && (int) $val > $max_404;
			}
			if ( apcu_add( $key, 1, $window + 5 ) ) {
				return false;
			}
			return (int) apcu_inc( $key ) > $max_404;
		}

		// 3. Lock-free file counter
		return self::file_rate_limit_exceeded( '404_' . md5( $ip ), $bucket, $max_404, $increment );
	}

	/**
	 * Lock-free atomic 1-byte append counter (no flock() contention).
	 */
	private static function file_rate_limit_exceeded( string $ip_hash, int $bucket, int $max_req, bool $increment = true ): bool {
		$dir = ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content' ) . '/cache/uwb-ratelimit';
		if ( ! is_dir( $dir ) ) {
			if ( ! $increment ) {
				return false;
			}
			if ( ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				return false;
			}
			@file_put_contents( $dir . '/.htaccess', "Deny from all\n" );
		}

		$file = $dir . '/' . $ip_hash . '_' . $bucket;

		// Short-circuit if this IP already exceeded the limit in the current bucket
		clearstatcache( true, $file );
		$current = @filesize( $file );
		if ( $current !== false && $current > $max_req ) {
			return true;
		}

		if ( ! $increment ) {
			return false;
		}

		// Atomic O_APPEND without LOCK_EX avoids flock() blocking/deadlocks under DDoS concurrency
		@file_put_contents( $file, '1', FILE_APPEND );
		clearstatcache( true, $file );
		$count = (int) @filesize( $file );

		// Probabilistic lazy cleanup (~0.5% of requests) for expired bucket files (>60s old)
		if ( mt_rand( 1, 200 ) === 1 ) {
			self::cleanup_old_ratelimit_files( $dir );
		}

		return $count > $max_req;
	}

	/**
	 * Remove expired rate-limit bucket files older than 60 seconds.
	 */
	private static function cleanup_old_ratelimit_files( string $dir ): void {
		$cutoff = time() - 60;
		$handle = @opendir( $dir );
		if ( ! $handle ) {
			return;
		}
		$checked = 0;
		while ( ( $entry = readdir( $handle ) ) !== false ) {
			if ( $entry === '.' || $entry === '..' || $entry === '.htaccess' ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( @filemtime( $path ) < $cutoff ) {
				@unlink( $path );
			}
			if ( ++$checked >= 500 ) {
				break; // Cap per-request cleanup work
			}
		}
		closedir( $handle );
	}

	/**
	 * Validate signed human-pass cookie (`{expires}.{hmac}`).
	 */
	private static function has_valid_human_cookie( string $ip, string $user_agent ): bool {
		if ( empty( $_COOKIE[ self::COOKIE_NAME ] ) ) {
			return false;
		}

		$raw   = (string) $_COOKIE[ self::COOKIE_NAME ];
		$parts = explode( '.', $raw, 2 );
		if ( count( $parts ) !== 2 ) {
			return false;
		}

		$expires = (int) $parts[0];
		$sig     = $parts[1];
		if ( $expires < time() ) {
			return false;
		}

		$secret   = self::get_secret();
		$expected = hash_hmac( 'sha256', $ip . '|' . $user_agent . '|' . $expires, $secret );

		return hash_equals( $expected, $sig );
	}

	/**
	 * Return or lazily generate a per-site secret key for HMAC cookie signing.
	 */
	private static function get_secret(): string {
		$secret = (string) Options::get( 'uwb_antibot_secret', '' );
		if ( $secret !== '' ) {
			return $secret;
		}

		$secret = function_exists( 'wp_generate_password' )
			? wp_generate_password( 32, true, true )
			: bin2hex( random_bytes( 16 ) );
		Options::set( 'uwb_antibot_secret', $secret );
		return $secret;
	}

	/**
	 * Mark the current response as non-cacheable across UWB, LiteSpeed, and page cache plugins.
	 */
	private static function prevent_page_caching(): void {
		$GLOBALS['uwb_do_not_cache'] = true;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		header( 'X-LiteSpeed-Cache-Control: no-cache', true );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
	}

	/**
	 * Immediately terminate bad bot requests without loading theme/DB.
	 */
	private static function send_block_response( int $status, string $message ): void {
		self::prevent_page_caching();
		status_header( $status );
		header( 'Content-Type: text/plain; charset=UTF-8', true );
		echo $message;
		exit;
	}

	/**
	 * Compute signed cookie token and TTL in seconds.
	 *
	 * @return array{token: string, max_age: int}
	 */
	private static function build_human_token( string $ip, string $user_agent ): array {
		$ttl_minutes = (int) Options::get( 'uwb_antibot_cookie_ttl_minutes', 0 );
		if ( $ttl_minutes <= 0 ) {
			$legacy_hours = (int) Options::get( 'uwb_antibot_cookie_ttl', 1 );
			$ttl_minutes  = max( 1, $legacy_hours * 60 );
		}
		$ttl_seconds = $ttl_minutes * MINUTE_IN_SECONDS;
		$expires     = time() + $ttl_seconds;
		$sig         = hash_hmac( 'sha256', $ip . '|' . $user_agent . '|' . $expires, self::get_secret() );

		return array(
			'token'   => $expires . '.' . $sig,
			'max_age' => $ttl_seconds,
		);
	}

	/**
	 * Verify Google reCAPTCHA v2/v3 response token, set human cookie, and redirect via PRG.
	 */
	private static function handle_recaptcha_verification( string $ip, string $user_agent ): void {
		$mode       = (string) Options::get( 'uwb_antibot_captcha_mode', 'none' );
		$secret_key = trim( (string) Options::get( 'uwb_antibot_recaptcha_secret_key', '' ) );
		$response   = isset( $_POST['g-recaptcha-response'] ) ? trim( (string) $_POST['g-recaptcha-response'] ) : '';

		if ( ! in_array( $mode, array( 'v2', 'v3' ), true ) || $secret_key === '' ) {
			self::serve_js_challenge( $ip, $user_agent );
			return;
		}

		if ( $response === '' ) {
			self::serve_js_challenge( $ip, $user_agent, 'Vui lòng hoàn thành xác minh reCAPTCHA.' );
			return;
		}

		$verify = wp_remote_post(
			'https://www.google.com/recaptcha/api/siteverify',
			array(
				'timeout' => 8,
				'body'    => array(
					'secret'   => $secret_key,
					'response' => $response,
					'remoteip' => $ip,
				),
			)
		);

		$passed = false;
		if ( ! is_wp_error( $verify ) ) {
			$body = json_decode( wp_remote_retrieve_body( $verify ), true );
			if ( is_array( $body ) && ! empty( $body['success'] ) ) {
				if ( $mode === 'v3' ) {
					$min_score = max( 0.1, min( 0.9, (float) Options::get( 'uwb_antibot_recaptcha_v3_score', 0.5 ) ) );
					$score     = isset( $body['score'] ) ? (float) $body['score'] : 0.0;
					$action    = isset( $body['action'] ) ? (string) $body['action'] : '';
					$passed    = ( $score >= $min_score ) && ( $action === '' || $action === 'uwb_antibot' );
				} else {
					$passed = true;
				}
			}
		}

		if ( ! $passed ) {
			$err = $mode === 'v3'
				? 'Xác minh bảo mật không đạt ngưỡng an toàn (reCAPTCHA v3).'
				: 'Xác minh reCAPTCHA không hợp lệ. Vui lòng thử lại.';
			self::serve_js_challenge( $ip, $user_agent, $err );
			return;
		}

		$token_data = self::build_human_token( $ip, $user_agent );
		$secure     = function_exists( 'is_ssl' ) ? is_ssl() : ( ! empty( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] !== 'off' );
		setcookie(
			self::COOKIE_NAME,
			$token_data['token'],
			array(
				'expires'  => time() + $token_data['max_age'],
				'path'     => '/',
				'secure'   => $secure,
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);

		$redirect_url = $_SERVER['REQUEST_URI'] ?? '/';
		self::prevent_page_caching();
		wp_safe_redirect( $redirect_url, 303 );
		exit;
	}

	/**
	 * Render SEO-safe JS Challenge or Google reCAPTCHA v2/v3 using HTTP 429 + noindex
	 * so search engines never index it, while real browsers verify and reload cleanly.
	 */
	private static function serve_js_challenge( string $ip, string $user_agent, string $error_msg = '' ): void {
		$token_data  = self::build_human_token( $ip, $user_agent );
		$token       = $token_data['token'];
		$cookie_name = self::COOKIE_NAME;
		$max_age     = $token_data['max_age'];

		$mode     = (string) Options::get( 'uwb_antibot_captcha_mode', 'none' );
		$site_key = trim( (string) Options::get( 'uwb_antibot_recaptcha_site_key', '' ) );
		$sec_key  = trim( (string) Options::get( 'uwb_antibot_recaptcha_secret_key', '' ) );
		$use_v2   = ( $mode === 'v2' && $site_key !== '' && $sec_key !== '' );
		$use_v3   = ( $mode === 'v3' && $site_key !== '' && $sec_key !== '' );

		// Split token into two parts so trivial regex scrapers cannot extract it without JS
		$mid   = (int) floor( strlen( $token ) / 2 );
		$part1 = substr( $token, 0, $mid );
		$part2 = substr( $token, $mid );

		self::prevent_page_caching();
		status_header( 429 );
		header( 'Retry-After: 3', true );
		header( 'Content-Type: text/html; charset=UTF-8', true );
		?>
<!DOCTYPE html>
<html lang="vi">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta name="robots" content="noindex, nofollow">
	<title>Đang kiểm tra kết nối...</title>
	<style>
		body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f8fafc; color: #334155; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; padding: 16px; box-sizing: border-box; }
		.box { background: #fff; padding: 30px 36px; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.08); text-align: center; max-width: 420px; width: 100%; }
		.spinner { border: 4px solid #e2e8f0; border-top: 4px solid #2563eb; border-radius: 50%; width: 42px; height: 42px; animation: spin 1s linear infinite; margin: 0 auto 20px; }
		@keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
		h2 { font-size: 1.2rem; margin: 0 0 10px; }
		p { font-size: 0.9rem; color: #64748b; margin: 0; line-height: 1.5; }
		.uwb-err { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; border-radius: 8px; padding: 10px 12px; font-size: 0.85rem; margin-top: 14px; }
		.uwb-recaptcha-wrap { display: flex; justify-content: center; margin-top: 18px; }
	</style>
	<?php if ( $use_v2 ) : ?>
		<script src="https://www.google.com/recaptcha/api.js" async defer data-cfasync="false"></script>
	<?php elseif ( $use_v3 ) : ?>
		<script src="https://www.google.com/recaptcha/api.js?render=<?php echo esc_attr( $site_key ); ?>" data-cfasync="false"></script>
	<?php endif; ?>
</head>
<body>
	<div class="box">
		<?php if ( $use_v2 ) : ?>
			<h2>Xác minh bảo mật</h2>
			<p>Vui lòng xác nhận bạn không phải là robot để tiếp tục truy cập.</p>
			<?php if ( $error_msg !== '' ) : ?>
				<div class="uwb-err"><?php echo esc_html( $error_msg ); ?></div>
			<?php endif; ?>
			<form id="uwb-v2-form" method="post" action="">
				<input type="hidden" name="uwb_antibot_verify" value="1" />
				<div class="uwb-recaptcha-wrap">
					<div class="g-recaptcha" data-sitekey="<?php echo esc_attr( $site_key ); ?>" data-callback="uwbOnRecaptchaV2"></div>
				</div>
			</form>
			<script data-cfasync="false">
				function uwbOnRecaptchaV2() {
					document.getElementById('uwb-v2-form').submit();
				}
			</script>
		<?php elseif ( $use_v3 ) : ?>
			<div class="spinner"></div>
			<h2>Đang kiểm tra trình duyệt</h2>
			<p>Hệ thống đang xác minh kết nối an toàn qua Google reCAPTCHA v3. Vui lòng đợi trong giây lát...</p>
			<?php if ( $error_msg !== '' ) : ?>
				<div class="uwb-err"><?php echo esc_html( $error_msg ); ?></div>
			<?php else : ?>
				<form id="uwb-v3-form" method="post" action="">
					<input type="hidden" name="uwb_antibot_verify" value="1" />
					<input type="hidden" name="g-recaptcha-response" id="uwb-v3-token" value="" />
				</form>
				<script data-cfasync="false">
					grecaptcha.ready(function() {
						grecaptcha.execute(<?php echo wp_json_encode( $site_key ); ?>, { action: 'uwb_antibot' }).then(function(token) {
							document.getElementById('uwb-v3-token').value = token;
							document.getElementById('uwb-v3-form').submit();
						});
					});
				</script>
			<?php endif; ?>
		<?php else : ?>
			<div class="spinner"></div>
			<h2>Đang kiểm tra trình duyệt</h2>
			<p>Hệ thống đang xác minh kết nối an toàn để chống quá tải máy chủ. Vui lòng đợi trong giây lát...</p>
			<script data-cfasync="false">
				(function() {
					var p1 = <?php echo wp_json_encode( $part1 ); ?>;
					var p2 = <?php echo wp_json_encode( $part2 ); ?>;
					var cName = <?php echo wp_json_encode( $cookie_name ); ?>;
					var maxAge = <?php echo (int) $max_age; ?>;
					setTimeout(function() {
						var val = p1 + p2;
						var secure = window.location.protocol === 'https:' ? ';Secure' : '';
						document.cookie = cName + '=' + val + ';Max-Age=' + maxAge + ';path=/;SameSite=Lax' + secure;
						window.location.reload();
					}, 450);
				})();
			</script>
		<?php endif; ?>
	</div>
</body>
</html>
		<?php
		exit;
	}
}
