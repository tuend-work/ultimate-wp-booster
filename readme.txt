=== Ultimate WP Booster ===
Contributors: tuend-work
Tags: cache, speed, optimization, database, cdn, preload, static cache, page cache, redis, memcached, cloudflare, s3
Requires at least: 5.8
Tested up to: 6.4
Requires PHP: 7.4
Stable tag: 5.4.42
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Ultra-fast Static Cache, Database Optimization, CDN Offload, and Sitemap Preloader for WordPress. High-compatibility with rocket-nginx.

== Description ==

Ultimate WP Booster is a comprehensive WordPress performance plugin designed to drastically improve page speed, reduce server response times (TTFB), and optimize core web vitals.

= Key Features =
* **Static Page Caching**: Fast file-based caching serving HTML immediately.
* **Database Optimizer**: Safely cleans revisions, spam comments, transients, and optimizes database tables.
* **CDN Offload**: Seamlessly offloads media files to Cloudflare R2 or Amazon S3.
* **Runtime Plugin Manager**: Selectively disable plugins on a per-request basis for optimal performance.
* **Critical CSS & Above-the-Fold Image Optimization**: Improves FCP and LCP scores.
* **Preloader**: Sitemap crawling preloader to warm cache before visitors arrive.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/ultimate-wp-booster` directory, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Configure the settings under the 'WP Booster' menu in your WordPress dashboard.

== Changelog ==

= 5.4.42 =
* Fix: Guard WordPress core conditional/query functions (`is_search()`, `is_admin()`, `is_feed()`, `is_trackback()`, `is_robots()`, `is_404()`, `wp_using_ext_object_cache()`) and fatal error shutdowns in `advanced-cache.php` (`uwb_advanced_cache_shutdown()`) to prevent fatal errors when WordPress exits early before `wp-includes/query.php` is loaded, and initialize `$logged_in_segment` and `$is_litespeed_server_only` across all branches.

= 5.4.41 =
* Feat: Add HTTP 103 Early Hints support (`EarlyHints` engine) emitting `Link:` preload/preconnect headers (and `headers_send(103)` when supported) for both dynamic PHP responses and static cache hits in `advanced-cache.php`, configurable under Page Optimization -> HTML.

= 5.4.40 =
* UI: Unify `.uwb-form-group` styling and full width (`max-width: 100%`, `box-sizing: border-box`) across `select`, `input[type="password"]`, `input[type="url"]`, `input[type="text"]`, `input[type="number"]`, and `textarea` to fix inconsistent field widths in Admin UI.

= 5.4.39 =
* Feat: Integrate toggleable Google reCAPTCHA v2 (Checkbox) and v3 (Invisible score-based) into Anti-Bot & DDoS Shield (`uwb_antibot_captcha_mode`, Site/Secret Key, v3 score threshold) with automatic fallback to built-in JS Challenge if keys are unset.

= 5.4.38 =
* UI/UX: Move Verified Human Cookie TTL to the top of Anti-Bot & DDoS Shield settings, switch unit to minutes (`uwb_antibot_cookie_ttl_minutes`, default 60), and add quick-select preset buttons (1m, 10m, 15m, 30m, 1h, 24h).

= 5.4.37 =
* Fix/UI: Guarantee JS Challenge & 403 block responses are never cached (`$GLOBALS['uwb_do_not_cache']`, `DONOTCACHEPAGE`, `X-LiteSpeed-Cache-Control: no-cache`), set recommended Anti-Bot defaults (`uwb_antibot_enabled=0`, sub-toggles ON, threshold `2`, rate limit `5`, 404 limit `10`, TTL `1`h), and align Anti-Bot & DDoS Shield UI layout, typography, and show/hide toggles with Cache Module.

= 5.4.36 =
* Security: Add `wp-login.php` protection (`uwb_antibot_protect_login`, enabled by default when Anti-Bot Shield is active) — serves JS Challenge on `GET` and blocks direct `POST` brute-force without a valid signed human cookie.

= 5.4.35 =
* Feat: Add 404 flood protection in `AntiBotProtection` — triggers JS Challenge when an unverified IP hits too many 404 URLs within 60 seconds (configurable `uwb_antibot_404_enabled` and `uwb_antibot_404_max`, default 10), blocking subsequent requests early at `plugins_loaded` priority 1.

= 5.4.34 =
* Perf: Replace `wp_options` transient rate limiter in `AntiBotProtection` with external Object Cache -> APCu -> lock-free 1-byte `FILE_APPEND` counters in `wp-content/cache/uwb-ratelimit/` (zero `flock()` contention and zero `wp_options` bloat).

= 5.4.33 =
* Security/Compat: Verify `REMOTE_ADDR` against official Cloudflare IPv4/IPv6 CIDR ranges (and trusted local proxy CIDRs) before trusting `CF-Connecting-IP` / `X-Forwarded-For` in `AntiBotProtection`, prevent loopback header spoofing, and add `data-cfasync="false"` to the JS Challenge script for Cloudflare Rocket Loader compatibility.

= 5.4.32 =
* Feat: Add SEO-safe Anti-Bot & L7 DDoS Shield (`AntiBotProtection`) running at `plugins_loaded` priority 1 with HMAC-signed JS Challenge (HTTP 429 + `noindex`), per-IP burst rate limiter, bad bot blocker, FCrDNS search crawler verification (Googlebot, Bingbot, Applebot, YandexBot, IPv4 & IPv6), CIDR/path exclusions, and Admin UI under Advanced & Tools -> Anti-Bot & DDoS.

= 5.4.31 =
* Fix: Resolve `Undefined variable $host` warning in `advanced-cache.php` Anti-DDoS 404 whitelist handler before `$host` is normalized later in the request.

= 5.4.30 =
* Fix: Guard `Options::generate_redis_prefix()` with `method_exists()` and fallback in `Activation.php` so in-process GitHub self-updates never fail when an older `Options` class is already loaded in memory.

= 5.4.29 =
* UI/Cleanup: Remove unused `uwb_auto_collect_params` and `uwb_collected_params` options, shorten `Serve Cache for Strange Query Strings` select labels to prevent truncation, and show `Ignored Query Parameters` only when strange query string caching is disabled.

= 5.4.28 =
* Feat: Auto-generate default Redis Key Prefix / Salt (`uwb_redis_prefix`) in `{first_5_domain_chars}_{5_random_chars}` format.

= 5.4.27 =
* Fix: Resolve `ultimate_wp_render_dashboard` callback in `Ultimate_WP_Booster\Engine\Admin` namespace when registering the parent admin menu page.

= 5.4.26 =
* Fix: Skip standalone options (such as `uwb_collected_params`) in `pre_update_option_*` batching hook during `options.php` save to prevent infinite recursion.

= 5.4.25 =
* Perf: Consolidate plugin settings into a single autoloaded `uwb_settings` record via `Options` manager (`Options::get/set/set_many/delete`), eliminating 180+ per-option `SELECT` queries per request.
* Feat: Add automatic one-time legacy `uwb_*` option migration on activation/upgrade and batch `options.php` settings saves into a single DB write.

= 5.4.24 =
* Fix: Prevent infinite recursion and 2GB memory exhaustion in RuntimeOptimizer Analyzer when profiling hooks (remove raw DB query inside `get_plugin_from_filepath`, add re-entrancy guard in `record_callback_time_with_hook`, skip wrapping `all`/`query` hooks, and cap callback cache).

= 5.4.23 =
* Fix: Strictly adhere to configured Cache Lifespan (minutes to seconds conversion) in LiteSpeed Cache-Control headers across CacheSubscriber and advanced-cache.php.
* Fix: Support dedicated XML sitemaps and PHP page lifespans for LiteSpeed Web Server.
* UI: Display exact active Page Cache Lifespan on Admin Dashboard cache pipeline card.

= 5.4.22 =
* Feature: LiteSpeed Server-Only Cache Storage mode — bypasses writing static HTML cache files to wp-content/cache/ on LiteSpeed/OpenLiteSpeed web servers, eliminating disk space and inode consumption while delivering sub-5ms cached responses directly from LiteSpeed server RAM/swap.
* Fix: Restore missing rules and marker definitions in update_litespeed_htaccess.
* Fix: Ensure unlimited cache lifespan (0) sends long-duration max-age instead of no-cache to LiteSpeed.

= 5.4.21 =
* Fix: Strictly isolate .htaccess edits to plugin block and preserve other rewrite blocks.

= 5.4.20 =
* Fix: Prevent wiping out .htaccess rewrite rules and eliminate race condition during file writes.

= 5.4.19 =
* Fix: Prevent duplicate HTML output on bypassed pages by silencing early buffer flush in advanced-cache.php callback.

= 5.4.18 =
* Fix: Add missing log() method to Preloader to prevent fatal errors during server load throttling.

= 5.4.17 =
* Fix: Replace error_log calls in advanced-cache.php with dedicated log file when debug mode is enabled.

= 5.4.16 =
* Fix: Do not write cache purge logs to default error_log.

= 5.4.15 =
* Fix PHP Fatal Error: move namespace declarations to the top of all dependency files.

= 5.4.14 =
* Keep CDN rewriting enabled for all media and favicon links while preventing blank favicon overrides.

= 5.4.13 =
* Fix: Prevent blank favicon injection from overriding site favicons.

= 5.4.12 =
* Secure input sanitization in AJAX endpoints.
* Fixed SSL verification for API security.
* General compatibility fixes and cleanups.
