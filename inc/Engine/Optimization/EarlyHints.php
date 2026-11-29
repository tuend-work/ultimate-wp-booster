<?php
namespace Ultimate_WP_Booster\Engine\Optimization;

use Ultimate_WP_Booster\Engine\Options\Options;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

/**
 * EarlyHints — Emits HTTP `Link:` headers (consumed by Cloudflare Early Hints,
 * LiteSpeed, Nginx, Apache mod_http2, and FrankenPHP `headers_send(103)`)
 * so browsers start fetching critical fonts, CSS, JS, and preconnects before HTML arrives.
 */
class EarlyHints {

	private const MAX_HEADERS = 12;

	/**
	 * Send Early Hints Link headers on frontend HTML requests.
	 * Hooked to `template_redirect` (priority 5).
	 */
	public static function send_headers(): void {
		if ( ! (int) Options::get( 'uwb_early_hints_enabled', 0 ) ) {
			return;
		}

		if ( self::should_skip() ) {
			return;
		}

		$links = self::build_link_headers();
		if ( empty( $links ) ) {
			return;
		}

		foreach ( $links as $link_header ) {
			header( $link_header, false );
		}

		// Emit true interim HTTP 103 response when the PHP SAPI supports it (e.g. FrankenPHP)
		if ( function_exists( 'headers_send' ) ) {
			@headers_send( 103 );
		}
	}

	/**
	 * Build sanitized `Link:` header strings from plugin settings.
	 * Also used by CacheManager to pre-compile headers into `ultimate-wp-booster-config.php`.
	 *
	 * @return string[]
	 */
	public static function build_link_headers(): array {
		if ( ! (int) Options::get( 'uwb_early_hints_enabled', 0 ) ) {
			return array();
		}

		$headers = array();

		// 1. Preconnect external domains
		if ( (int) Options::get( 'uwb_early_hints_preconnect', 1 ) ) {
			$domains = self::parse_lines( (string) Options::get( 'uwb_preconnect_domains', '' ) );
			foreach ( $domains as $domain ) {
				if ( count( $headers ) >= self::MAX_HEADERS ) {
					break;
				}
				$url = self::normalize_origin( $domain );
				if ( $url !== '' ) {
					$headers[] = 'Link: <' . $url . '>; rel=preconnect; crossorigin';
				}
			}
		}

		// 2. Preload key fonts
		if ( (int) Options::get( 'uwb_early_hints_fonts', 1 ) ) {
			$fonts = self::parse_lines( (string) Options::get( 'uwb_preload_fonts', '' ) );
			foreach ( $fonts as $font_url ) {
				if ( count( $headers ) >= self::MAX_HEADERS ) {
					break;
				}
				$clean = self::sanitize_url( $font_url );
				if ( $clean !== '' ) {
					$headers[] = 'Link: <' . $clean . '>; rel=preload; as=font; crossorigin';
				}
			}
		}

		// 3. Custom Early Hints URLs (CSS, JS, Images, Fonts)
		$custom = self::parse_lines( (string) Options::get( 'uwb_early_hints_custom_urls', '' ) );
		foreach ( $custom as $line ) {
			if ( count( $headers ) >= self::MAX_HEADERS ) {
				break;
			}
			$header = self::format_custom_hint_header( $line );
			if ( $header !== '' ) {
				$headers[] = $header;
			}
		}

		return array_values( array_unique( $headers ) );
	}

	/**
	 * Format a custom URL line into a `Link:` header, inferring `as=` from extension
	 * or optional `|as=style` / `|as=script` / `|as=image` / `|as=font` suffix.
	 */
	private static function format_custom_hint_header( string $line ): string {
		$parts = explode( '|', $line, 2 );
		$url   = self::sanitize_url( trim( $parts[0] ) );
		if ( $url === '' ) {
			return '';
		}

		$as = '';
		if ( isset( $parts[1] ) && preg_match( '/as\s*=\s*(style|script|font|image|fetch)/i', $parts[1], $m ) ) {
			$as = strtolower( $m[1] );
		} else {
			$path = (string) parse_url( $url, PHP_URL_PATH );
			$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			$map  = array(
				'css'   => 'style',
				'js'    => 'script',
				'mjs'   => 'script',
				'woff2' => 'font',
				'woff'  => 'font',
				'ttf'   => 'font',
				'otf'   => 'font',
				'webp'  => 'image',
				'avif'  => 'image',
				'png'   => 'image',
				'jpg'   => 'image',
				'jpeg'  => 'image',
				'svg'   => 'image',
			);
			$as = $map[ $ext ] ?? '';
		}

		if ( $as === '' ) {
			return 'Link: <' . $url . '>; rel=preload';
		}

		$extra = ( $as === 'font' ) ? '; crossorigin' : '';
		return 'Link: <' . $url . '>; rel=preload; as=' . $as . $extra;
	}

	/**
	 * Determine if Early Hints should be skipped on the current request.
	 */
	private static function should_skip(): bool {
		if ( headers_sent() ) {
			return true;
		}
		if ( is_admin() || is_404() || is_feed() || is_trackback() || is_robots() ) {
			return true;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			return true;
		}
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return true;
		}
		$method = strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' );
		if ( $method !== 'GET' && $method !== 'HEAD' ) {
			return true;
		}
		$uri = $_SERVER['REQUEST_URI'] ?? '';
		if ( preg_match( '/sitemap[^\/]*\.(xml|xsl)(\?|$)/i', $uri ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Split textarea value into trimmed non-empty lines.
	 *
	 * @return string[]
	 */
	private static function parse_lines( string $raw ): array {
		if ( $raw === '' ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $raw ) ) ) );
	}

	/**
	 * Strip CR/LF/angle brackets to prevent HTTP header injection.
	 */
	private static function sanitize_url( string $url ): string {
		$url = str_replace( array( "\r", "\n", "\0", '<', '>' ), '', trim( $url ) );
		if ( $url === '' ) {
			return '';
		}
		if ( strpos( $url, '/' ) === 0 || preg_match( '#^https?://#i', $url ) ) {
			return $url;
		}
		return '';
	}

	/**
	 * Normalize a domain or URL into an `https://host` origin for preconnect.
	 */
	private static function normalize_origin( string $domain ): string {
		$domain = str_replace( array( "\r", "\n", "\0", '<', '>' ), '', trim( $domain ) );
		if ( $domain === '' ) {
			return '';
		}
		if ( strpos( $domain, '//' ) === 0 ) {
			$domain = 'https:' . $domain;
		} elseif ( ! preg_match( '#^https?://#i', $domain ) ) {
			$domain = 'https://' . ltrim( $domain, '/' );
		}
		$parsed = parse_url( $domain );
		if ( empty( $parsed['host'] ) ) {
			return '';
		}
		$scheme = ! empty( $parsed['scheme'] ) ? strtolower( $parsed['scheme'] ) : 'https';
		$port   = ! empty( $parsed['port'] ) ? ':' . (int) $parsed['port'] : '';
		return $scheme . '://' . $parsed['host'] . $port;
	}
}
