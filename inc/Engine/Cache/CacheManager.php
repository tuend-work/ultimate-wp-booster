<?php
namespace Ultimate_WP_Booster\Engine\Cache;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

class CacheManager {

    public static function log_cache_purge( $action, $details = '' ) {
        $debug_mode = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_debug_mode', 0 ) ) === 1 || ( defined( 'WP_DEBUG' ) && WP_DEBUG );
        if ( ! $debug_mode ) {
            $config_path = WP_CONTENT_DIR . '/cache/ultimate-wp-booster-config.php';
            if ( file_exists( $config_path ) ) {
                $config = @include $config_path;
                if ( is_array( $config ) && ! empty( $config['debug_mode'] ) ) {
                    $debug_mode = true;
                }
            }
        }

        if ( ! $debug_mode ) {
            return;
        }

        $timestamp = date( 'Y-m-d H:i:s' );
        $bt = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 3 );
        $caller = isset( $bt[1]['function'] ) ? $bt[1]['function'] : 'unknown';
        if ( isset( $bt[2]['function'] ) ) {
            $caller = $bt[2]['function'] . ' -> ' . $caller;
        }

        $uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : 'CLI/Cron';
        $log_line = "[{$timestamp}] [UWB Cache Purge] Action: {$action} | Details: {$details} | Called by: {$caller} | URI: {$uri}";

        $log_dir = WP_CONTENT_DIR . '/cache';
        if ( ! file_exists( $log_dir ) ) {
            @mkdir( $log_dir, 0755, true );
        }
        $log_file = $log_dir . '/uwb-cache-purge.log';
        @file_put_contents( $log_file, $log_line . "\n", FILE_APPEND );

        if ( file_exists( $log_file ) && filesize( $log_file ) > 200000 ) {
            $lines = @file( $log_file );
            if ( is_array( $lines ) && count( $lines ) > 500 ) {
                $trimmed = array_slice( $lines, -500 );
                @file_put_contents( $log_file, implode( '', $trimmed ) );
            }
        }
    }

    public static function get_cache_dir() {
        return WP_CONTENT_DIR . '/cache/wp-rocket';
    }

    public function purge_all() {
        self::log_cache_purge( 'PURGE ALL', 'Purged all static page cache & minified assets' );
        $cache_dir = self::get_cache_dir();
        if ( file_exists( $cache_dir ) ) {
            $this->recursive_delete( $cache_dir, false );
        } else {
            @mkdir( $cache_dir, 0755, true );
        }

        if ( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_enabled', 0 ) && \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_auto_purge_minified', 1 ) ) {
            \Ultimate_WP_Booster\Engine\CDN\CDNManager::purge_cache_files_from_cdn();
        }

        if ( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cf_enabled', 0 ) && \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cf_auto_purge_on_clear', 1 ) && \Ultimate_WP_Booster\Engine\CDN\CloudflareAPI::is_configured() ) {
            \Ultimate_WP_Booster\Engine\CDN\CloudflareAPI::purge_everything();
        }

        if ( LiteSpeedEngine::is_litespeed_server() ) {
            LiteSpeedEngine::purge_all();
            LiteSpeedEngine::touch_htaccess();
        }

        $minify_dir = WP_CONTENT_DIR . '/cache/ultimate-wp-booster/minify';
        if ( file_exists( $minify_dir ) ) {
            $this->recursive_delete( $minify_dir, true );
        }

        $combine_dir = WP_CONTENT_DIR . '/cache/ultimate-wp-booster/combine';
        if ( file_exists( $combine_dir ) ) {
            $this->recursive_delete( $combine_dir, true );
        }

        if ( class_exists( 'Ultimate_WP_Booster\Engine\Optimization\CSS\CriticalCSS' ) ) {
            \Ultimate_WP_Booster\Engine\Optimization\CSS\CriticalCSS::purge_cache();
        }
    }

    public function purge_url( $url ) {
        self::log_cache_purge( 'PURGE URL', 'URL: ' . $url );
        if ( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cf_enabled', 0 ) && \Ultimate_WP_Booster\Engine\CDN\CloudflareAPI::is_configured() ) {
            \Ultimate_WP_Booster\Engine\CDN\CloudflareAPI::purge_urls( array( $url ) );
        }

        if ( LiteSpeedEngine::is_litespeed_server() ) {
            LiteSpeedEngine::purge_url( $url );
        }

        $host = wp_parse_url( $url, PHP_URL_HOST );
        $path = wp_parse_url( $url, PHP_URL_PATH );
        
        if ( empty( $host ) ) {
            return;
        }

        $host = strtolower( $host );
        $normalized_path = trim( $path, '/' );

        $dir_path = self::get_cache_dir() . '/' . $host . '/' . $normalized_path;
        if ( $normalized_path === '' ) {
            $dir_path = self::get_cache_dir() . '/' . $host;
        }

        if ( file_exists( $dir_path ) && is_dir( $dir_path ) ) {
            $files_to_delete = glob( $dir_path . '/index*.html*' );
            if ( is_array( $files_to_delete ) ) {
                foreach ( $files_to_delete as $file_path ) {
                    if ( file_exists( $file_path ) ) {
                        @unlink( $file_path );
                    }
                }
            }

            $subdirs = glob( $dir_path . '/user-*', GLOB_ONLYDIR );
            if ( is_array( $subdirs ) ) {
                foreach ( $subdirs as $subdir ) {
                    $user_files = glob( $subdir . '/index*.html*' );
                    if ( is_array( $user_files ) ) {
                        foreach ( $user_files as $file_path ) {
                            if ( file_exists( $file_path ) ) {
                                @unlink( $file_path );
                            }
                        }
                    }
                    $this->remove_empty_dirs( $subdir );
                }
            }

            $this->remove_empty_dirs( $dir_path );
        }
    }

    public function purge_post_cache( $post_id, $post = null, $update = null ) {
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
            return;
        }

        if ( ! $post ) {
            $post = get_post( $post_id );
        }

        if ( ! $post || $post->post_status !== 'publish' ) {
            return;
        }

        self::log_cache_purge( 'PURGE POST', "Post ID: {$post_id} (" . get_the_title( $post_id ) . ")" );

        $permalink = get_permalink( $post_id );
        if ( $permalink ) {
            $this->purge_url( $permalink );
        }

        $this->purge_url( home_url( '/' ) );
        \Ultimate_WP_Booster\Engine\Preload\Preloader::invalidate_homepage_links_cache();

        if ( LiteSpeedEngine::is_litespeed_server() ) {
            LiteSpeedEngine::purge_post_tag( $post_id );
        }

        if ( $post->post_parent ) {
            $parent_permalink = get_permalink( $post->post_parent );
            if ( $parent_permalink ) {
                $this->purge_url( $parent_permalink );
            }
        }

        $author_link = get_author_posts_url( $post->post_author );
        if ( $author_link ) {
            $this->purge_url( $author_link );
        }

        $taxonomies = get_object_taxonomies( $post->post_type );
        foreach ( $taxonomies as $taxonomy ) {
            $terms = wp_get_post_terms( $post_id, $taxonomy );
            if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
                foreach ( $terms as $term ) {
                    $term_link = get_term_link( $term );
                    if ( ! is_wp_error( $term_link ) ) {
                        $this->purge_url( $term_link );
                    }
                }
            }
        }

        $archive_link = get_post_type_archive_link( $post->post_type );
        if ( $archive_link ) {
            $this->purge_url( $archive_link );
        }

        $always_purge_raw = \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_always_purge_urls', '' );
        if ( ! empty( $always_purge_raw ) ) {
            $always_purge_lines = array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", "", $always_purge_raw ) ) ) );
            foreach ( $always_purge_lines as $url_line ) {
                if ( empty( $url_line ) ) {
                    continue;
                }
                if ( strpos( $url_line, 'http://' ) !== 0 && strpos( $url_line, 'https://' ) !== 0 ) {
                    $url_line = home_url( '/' . ltrim( $url_line, '/' ) );
                }
                $this->purge_url( $url_line );
            }
        }
    }

    public function clean_expired_cache() {
        $lifespan_minutes = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_lifespan', 0 ) );
        $lifespan_seconds = $lifespan_minutes * 60;
        $cache_dir = self::get_cache_dir();

        if ( file_exists( $cache_dir ) && is_dir( $cache_dir ) ) {
            $this->delete_expired_files_recursive( $cache_dir, $lifespan_seconds );
        }
    }

    private function delete_expired_files_recursive( $dir, $lifespan_seconds ) {
        if ( ! is_dir( $dir ) ) {
            return;
        }

        $now = time();
        $items = scandir( $dir );
        foreach ( $items as $item ) {
            if ( $item === '.' || $item === '..' ) {
                continue;
            }

            $path = $dir . '/' . $item;
            if ( is_dir( $path ) ) {
                $this->delete_expired_files_recursive( $path, $lifespan_seconds );
            } else {
                $filename = basename( $path );
                $is_cache_file = ( strpos( $filename, 'index' ) === 0 ) && 
                                 ( substr( $filename, -5 ) === '.html' || substr( $filename, -10 ) === '.html_gzip' );

                if ( $is_cache_file ) {
                    $parent_folder = basename( dirname( $path ) );
                    $is_user_cache = ( strpos( $parent_folder, 'user-' ) === 0 );
                    $is_xml_cache = ( stripos( $path, '.xml/' ) !== false || stripos( $path, '.xml\\' ) !== false );
                    $is_php_cache = ( stripos( $path, '.php/' ) !== false || stripos( $path, '.php\\' ) !== false );

                    if ( $is_user_cache ) {
                        $user_lifespan_mins = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_logged_in_lifespan', 10 ) );
                        $file_lifespan = $user_lifespan_mins * 60;
                    } elseif ( $is_xml_cache ) {
                        $xml_lifespan_minutes = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_xml_sitemaps_lifespan', 10 ) );
                        $file_lifespan = $xml_lifespan_minutes * 60;
                    } elseif ( $is_php_cache ) {
                        $php_lifespan_minutes = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_php_lifespan', 10 ) );
                        $file_lifespan = $php_lifespan_minutes * 60;
                    } else {
                        $file_lifespan = $lifespan_seconds;
                    }

                    if ( $file_lifespan > 0 ) {
                        $file_time = @filemtime( $path );
                        if ( $file_time && ( $now - $file_time ) >= $file_lifespan ) {
                            @unlink( $path );
                        }
                    }
                }
            }
        }

        $this->remove_empty_dirs( $dir );
    }

    public static function write_config_file( $purge_cache = false ) {
        $cache_dir = WP_CONTENT_DIR . '/cache';
        if ( ! file_exists( $cache_dir ) ) {
            @mkdir( $cache_dir, 0755, true );
        }
        $wp_rocket_dir = $cache_dir . '/wp-rocket';
        if ( ! file_exists( $wp_rocket_dir ) ) {
            @mkdir( $wp_rocket_dir, 0755, true );
        }

        \Ultimate_WP_Booster\Engine\Activation\Activation::write_htaccess_protection();

        $config_path = $cache_dir . '/ultimate-wp-booster-config.php';
        
        $lifespan_minutes = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_lifespan', 0 ) );
        $lifespan_seconds = $lifespan_minutes * 60;

        $exclusions_raw = \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_excluded_urls', '' );
        $exclusions = array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", "", $exclusions_raw ) ) ) );

        $timezone = get_option( 'timezone_string' );
        if ( empty( $timezone ) ) {
            $timezone = get_option( 'gmt_offset', 0 );
        }

        $browser_cache_minutes = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_browser_cache_html_lifespan', 525600 ) );
        $browser_cache_seconds = $browser_cache_minutes * 60;

        $ignored_query_raw = \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_ignored_query', "utm_source\nutm_medium\nutm_campaign\nfbclid\ngclid\nage-verified" );
        $ignored_queries = array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", "", $ignored_query_raw ) ) ) );
        if ( ! in_array( 'uwb_preload_key', $ignored_queries, true ) ) {
            $ignored_queries[] = 'uwb_preload_key';
        }

        $exclude_cookies_raw = \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_exclude_cookies', '' );
        $exclude_cookies = array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", "", $exclude_cookies_raw ) ) ) );

        $exclude_uas_raw = \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_exclude_user_agents', '' );
        $exclude_uas = array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", "", $exclude_uas_raw ) ) ) );

        $always_purge_raw = \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_always_purge_urls', '' );
        $always_purges = array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", "", $always_purge_raw ) ) ) );

        $cache_qs_raw = \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_query_strings', '' );
        $cache_qs = array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", "", $cache_qs_raw ) ) ) );

        $bypass_queries = array( 'wc-ajax', 'add-to-cart', 'pay_for_order', 'change_payment_method', 'logout', 'wc-api', 'magic_login', 'app', 'uxbuilder', 'uxbuilder_action', 'uxbuilder_iframe', 'uxb_iframe', 'post_id', 'elementor-preview', 'et_fb', 'vc_editable', 'ct_builder', 'bricks', 'fl_builder' );

        $xml_lifespan_minutes = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_xml_sitemaps_lifespan', 10 ) );
        $xml_lifespan_seconds = $xml_lifespan_minutes * 60;

        $php_lifespan_minutes = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_php_lifespan', 10 ) );
        $php_lifespan_seconds = $php_lifespan_minutes * 60;

        $config = array(
            'plugin_dir'               => defined( 'UWB_PLUGIN_DIR' ) ? UWB_PLUGIN_DIR : '',
            'cache_page_enabled'       => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_page_enabled', 1 ) ),
            'litespeed_server_only_cache' => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_litespeed_server_only_cache', 1 ) ),
            'cache_lifespan'           => $lifespan_seconds,
            'cache_logged_in'          => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_logged_in', 0 ) ),
            'cache_logged_in_lifespan' => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_logged_in_lifespan', 10 ) ) * 60,
            'optimize_logged_in'       => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_optimize_logged_in', 0 ) ),
            'browser_cache_enabled'    => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_browser_cache_html', 1 ) ) && intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_browser_cache_enabled', 1 ) ),
            'browser_cache_lifespan'   => $browser_cache_seconds,
            'excluded_urls'            => array_values( $exclusions ),
            'ignored_query'            => array_values( $ignored_queries ),
            'exclude_cookies'          => array_values( $exclude_cookies ),
            'exclude_user_agents'      => array_values( $exclude_uas ),
            'always_purge_urls'        => array_values( $always_purges ),
            'cache_query_strings'      => array_values( $cache_qs ),
            'bypass_query_params'      => array_values( $bypass_queries ),
            'cache_xml_sitemaps'       => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_xml_sitemaps', 0 ) ),
            'cache_xml_sitemaps_lifespan' => $xml_lifespan_seconds,
            'cache_php'                => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_php', 0 ) ),
            'cache_php_lifespan'       => $php_lifespan_seconds,
            'timezone'                 => $timezone,
            'cache_404'                => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_404', 0 ) ),
            'redis_enabled'            => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_redis_enabled', 0 ) ),
            'redis_conn_type'          => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_redis_conn_type', 'tcp' ),
            'redis_host'               => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_redis_host', '127.0.0.1' ),
            'redis_port'               => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_redis_port', 6379 ) ),
            'redis_socket'             => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_redis_socket', '/var/run/redis/redis.sock' ),
            'redis_password'           => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_redis_password', '' ),
            'redis_db'                 => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_redis_db', 0 ) ),
            'redis_prefix'             => \Ultimate_WP_Booster\Engine\Options\Options::get_or_init_redis_prefix(),
            'html_minify'                 => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_html_minify', 0 ) ),
            'html_remove_qs'              => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_html_remove_qs', 0 ) ),
            'html_remove_gfonts'          => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_html_remove_gfonts', 0 ) ),
            'html_remove_emoji'           => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_html_remove_emoji', 0 ) ),
            'html_remove_noscript'        => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_html_remove_noscript', 0 ) ),
            'html_lazy_load_elements_enabled' => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_html_lazy_load_elements_enabled', 0 ) ),
            'html_lazy_load_elements'     => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_html_lazy_load_elements', '' ),
            'html_lazy_load_elements_excludes' => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_html_lazy_load_elements_excludes', '' ),
            'media_lazy_load_images'      => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_media_lazy_load_images', 0 ) ),
            'media_lazy_load_iframes'     => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_media_lazy_load_iframes', 0 ) ),
            'media_lazy_load_excludes'    => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_media_lazy_load_excludes', '' ),
            'media_lazy_load_class_excludes' => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_media_lazy_load_class_excludes', '' ),
            'media_image_placeholder'     => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_media_image_placeholder', 0 ) ),
            'media_add_missing_sizes'     => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_media_add_missing_sizes', 0 ) ),
            'css_minify'                  => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_css_minify', 0 ) ),
            'css_combine'                 => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_css_combine', 0 ) ),
            'css_combine_ext_inline'      => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_css_combine_ext_inline', 0 ) ),
            'css_load_async'              => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_css_load_async', 0 ) ),
            'css_font_display_opt'        => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_css_font_display_opt', 1 ) ),
            'js_minify'                   => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_js_minify', 0 ) ),
            'js_combine'                  => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_js_combine', 0 ) ),
            'js_combine_ext_inline'       => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_js_combine_ext_inline', 0 ) ),
            'js_load_defer'               => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_js_load_defer', 0 ) ),
            'tuning_critical_css'         => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_tuning_critical_css', '' ),
            'auto_critical_css'           => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_auto_critical_css', 1 ) ),
            'tuning_css_excludes'         => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_tuning_css_excludes', '' ),
            'tuning_js_excludes'          => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_tuning_js_excludes', "jquery.js\njquery.min.js\njquery-migrate\nflatsomeVars\nwp-i18n\nwp-hooks\nwp-polyfill" ),
            'tuning_js_defer_excludes'    => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_tuning_js_defer_excludes', "jquery.js\njquery.min.js\njquery-migrate\nflatsomeVars\nwp-i18n\nwp-hooks\nwp-polyfill" ),
            'ignore_all_query_strings'    => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_ignore_all_query_strings', 1 ) ),
            'debug_mode'                  => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_debug_mode', 0 ) ),
            'preconnect_domains'          => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_preconnect_domains', '' ),
            'preload_fonts'               => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_preload_fonts', '' ),
            'early_hints_enabled'         => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_early_hints_enabled', 0 ) ),
            'early_hints_links'           => \Ultimate_WP_Booster\Engine\Optimization\EarlyHints::build_link_headers(),
            'delay_js'                    => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_delay_js', 0 ) ),
            'delay_js_exclusions'         => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_delay_js_exclusions', "jquery.js\njquery.min.js\njquery-migrate\nflatsomeVars\nwp-i18n\nwp-hooks\nwp-polyfill\nnoscript\nuwb-lazy" ),
            'preload_secret_key'          => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_preload_secret_key', '' ),
            'cdn_enabled'                 => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_enabled', 0 ) ),
            'cdn_provider'                => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_provider', 'cloudflare_r2' ),
            'cdn_custom_domain'           => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_custom_domain', '' ),
            'cdn_media_custom_domain'     => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_media_custom_domain', '' ),
            'cdn_file_types_images'       => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_file_types_images', 1 ) ),
            'cdn_file_types_css'          => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_file_types_css', 1 ) ),
            'cdn_file_types_js'           => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_file_types_js', 1 ) ),
            'cdn_file_types_fonts'        => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_file_types_fonts', 1 ) ),
            'cdn_file_types_media'        => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_file_types_media', 0 ) ),
            'cdn_distribute_css'          => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_distribute_css', 0 ) ),
            'cdn_distribute_js'           => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_distribute_js', 0 ) ),
            'cdn_distribute_media'        => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_distribute_media', 0 ) ),
            'cdn_distribute_html'         => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_distribute_html', 0 ) ),
            'cdn_distribute_font'         => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cdn_distribute_font', 0 ) ),
            'general_disable_emojis'                  => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_emojis', 0 ) ),
            'general_disable_dashicons'               => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_dashicons', 0 ) ),
            'general_disable_embeds'                  => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_embeds', 0 ) ),
            'general_disable_xmlrpc'                  => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_xmlrpc', 0 ) ),
            'general_remove_jquery_migrate'           => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_remove_jquery_migrate', 0 ) ),
            'general_hide_wp_version'                 => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_hide_wp_version', 0 ) ),
            'general_remove_wlwmanifest'              => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_remove_wlwmanifest', 0 ) ),
            'general_remove_rsd'                      => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_remove_rsd', 0 ) ),
            'general_remove_shortlink'                => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_remove_shortlink', 0 ) ),
            'general_disable_rss_feeds'               => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_rss_feeds', 0 ) ),
            'general_remove_rss_feed_links'           => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_remove_rss_feed_links', 0 ) ),
            'general_disable_self_pingbacks'          => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_self_pingbacks', 0 ) ),
            'general_disable_rest_api'                => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_rest_api', 'default' ),
            'general_remove_rest_api_links'           => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_remove_rest_api_links', 0 ) ),
            'general_disable_google_maps'             => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_google_maps', 0 ) ),
            'general_disable_password_strength_meter' => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_password_strength_meter', 0 ) ),
            'general_disable_comments'                => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_comments', 0 ) ),
            'general_remove_comment_urls'             => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_remove_comment_urls', 0 ) ),
            'general_add_blank_favicon'               => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_add_blank_favicon', 0 ) ),
            'general_remove_global_styles'            => intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_remove_global_styles', 0 ) ),
            'general_disable_heartbeat'               => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_disable_heartbeat', 'default' ),
            'general_heartbeat_frequency'             => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_heartbeat_frequency', 'default' ),
            'general_limit_post_revisions'            => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_limit_post_revisions', 'default' ),
            'general_autosave_interval'               => \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_general_autosave_interval', 'default' ),
        );

        // Apply Module Enable/Disable flags to config (If parent/sub tab mẹ/con is disabled, force its options to 0)
        
        // 1. Parent Cache Module
        if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_module_cache_enabled', 1 ) ) {
            $config['cache_page_enabled']    = 0;
            $config['browser_cache_enabled'] = 0;
            $config['redis_enabled']         = 0;
        } else {
            // Subtabs under Cache Module
            if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_browser_cache_enabled', 1 ) ) {
                $config['browser_cache_enabled'] = 0;
            }
            if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_page_enabled', 1 ) ) {
                $config['cache_page_enabled'] = 0;
            }
            if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_module_object_cache_enabled', 1 ) ) {
                $config['redis_enabled'] = 0;
            }
        }

        // 2. Parent Optimizer Module
        if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_module_optimizer_enabled', 1 ) ) {
            $config['html_minify']                     = 0;
            $config['html_remove_qs']                  = 0;
            $config['html_remove_gfonts']              = 0;
            $config['html_remove_emoji']               = 0;
            $config['html_remove_noscript']            = 0;
            $config['html_lazy_load_elements_enabled'] = 0;
            $config['media_lazy_load_images']          = 0;
            $config['media_lazy_load_iframes']         = 0;
            $config['media_add_missing_sizes']         = 0;
            $config['css_minify']                      = 0;
            $config['css_combine']                     = 0;
            $config['css_combine_ext_inline']          = 0;
            $config['css_load_async']                  = 0;
            $config['js_minify']                       = 0;
            $config['js_combine']                      = 0;
            $config['js_combine_ext_inline']           = 0;
            $config['js_load_defer']                   = 0;
            $config['delay_js']                        = 0;
            
            // General WP Tweaks
            $config['general_disable_emojis']                  = 0;
            $config['general_disable_dashicons']               = 0;
            $config['general_disable_embeds']                  = 0;
            $config['general_disable_xmlrpc']                  = 0;
            $config['general_remove_jquery_migrate']           = 0;
            $config['general_hide_wp_version']                 = 0;
            $config['general_remove_wlwmanifest']              = 0;
            $config['general_remove_rsd']                      = 0;
            $config['general_remove_shortlink']                = 0;
            $config['general_disable_rss_feeds']               = 0;
            $config['general_remove_rss_feed_links']           = 0;
            $config['general_disable_self_pingbacks']          = 0;
            $config['general_disable_rest_api']                = 'default';
            $config['general_remove_rest_api_links']           = 0;
            $config['general_disable_google_maps']             = 0;
            $config['general_disable_password_strength_meter'] = 0;
            $config['general_disable_comments']                = 0;
            $config['general_remove_comment_urls']             = 0;
            $config['general_add_blank_favicon']               = 0;
            $config['general_remove_global_styles']            = 0;
            $config['general_disable_heartbeat']               = 'default';
            $config['general_heartbeat_frequency']             = 'default';
            $config['general_limit_post_revisions']            = 'default';
            $config['general_autosave_interval']               = 'default';
        } else {
            // Subtabs under Optimizer Module
            // General
            if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_module_general_enabled', 1 ) ) {
                $config['general_disable_emojis']                  = 0;
                $config['general_disable_dashicons']               = 0;
                $config['general_disable_embeds']                  = 0;
                $config['general_disable_xmlrpc']                  = 0;
                $config['general_remove_jquery_migrate']           = 0;
                $config['general_hide_wp_version']                 = 0;
                $config['general_remove_wlwmanifest']              = 0;
                $config['general_remove_rsd']                      = 0;
                $config['general_remove_shortlink']                = 0;
                $config['general_disable_rss_feeds']               = 0;
                $config['general_remove_rss_feed_links']           = 0;
                $config['general_disable_self_pingbacks']          = 0;
                $config['general_disable_rest_api']                = 'default';
                $config['general_remove_rest_api_links']           = 0;
                $config['general_disable_google_maps']             = 0;
                $config['general_disable_password_strength_meter'] = 0;
                $config['general_disable_comments']                = 0;
                $config['general_remove_comment_urls']             = 0;
                $config['general_add_blank_favicon']               = 0;
                $config['general_remove_global_styles']            = 0;
                $config['general_disable_heartbeat']               = 'default';
                $config['general_heartbeat_frequency']             = 'default';
                $config['general_limit_post_revisions']            = 'default';
                $config['general_autosave_interval']               = 'default';
            }
            // HTML
            if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_module_html_enabled', 1 ) ) {
                $config['html_minify']                     = 0;
                $config['html_remove_qs']                  = 0;
                $config['html_remove_noscript']            = 0;
                $config['html_lazy_load_elements_enabled'] = 0;
            }
            // CSS
            if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_module_css_enabled', 1 ) ) {
                $config['css_minify']             = 0;
                $config['css_combine']            = 0;
                $config['css_combine_ext_inline'] = 0;
                $config['css_load_async']         = 0;
            }
            // JS
            if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_module_js_enabled', 1 ) ) {
                $config['js_minify']             = 0;
                $config['js_combine']            = 0;
                $config['js_combine_ext_inline'] = 0;
                $config['js_load_defer']         = 0;
                $config['delay_js']              = 0;
            }
            // Media (Image Optimizer)
            if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_module_media_opt_enabled', 1 ) ) {
                $config['media_lazy_load_images']  = 0;
                $config['media_lazy_load_iframes'] = 0;
                $config['media_add_missing_sizes'] = 0;
            }
            // Font
            if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_module_font_enabled', 1 ) ) {
                $config['html_remove_gfonts']   = 0;
                $config['css_font_display_opt'] = 0;
                $config['preload_fonts']        = '';
                $config['preconnect_domains']   = '';
            }
        }

        // 3. Parent CDN Module
        if ( ! (int) \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_module_cdn_enabled', 1 ) ) {
            $config['cdn_enabled']          = 0;
            $config['cdn_distribute_css']   = 0;
            $config['cdn_distribute_js']    = 0;
            $config['cdn_distribute_media'] = 0;
            $config['cdn_distribute_html']  = 0;
            $config['cdn_distribute_font']  = 0;
        }

        $config_content = "<?php\n" .
                           "defined( 'ABSPATH' ) or die( 'Forbidden' );\n" .
                           "return " . var_export( $config, true ) . ";\n";

        // Only rewrite the file if content actually changed (avoid disk I/O and opcache churn)
        $existing = @file_get_contents( $config_path );
        if ( $existing !== $config_content ) {
            @file_put_contents( $config_path, $config_content );
            if ( function_exists( 'opcache_invalidate' ) ) {
                @opcache_invalidate( $config_path, true );
            }
        }

        \Ultimate_WP_Booster\Engine\Activation\Activation::copy_advanced_cache_dropin();
        if ( ! empty( $config['redis_enabled'] ) ) {
            \Ultimate_WP_Booster\Engine\Activation\Activation::copy_object_cache_dropin();
        } else {
            \Ultimate_WP_Booster\Engine\Activation\Activation::remove_object_cache_dropin();
        }

        self::write_valid_post_ids_json();

        if ( $purge_cache ) {
            $cm = new self();
            $cm->purge_all();
        }
    }

    public static function write_valid_post_ids_json() {
        // Guard: only rebuild at most once every 5 minutes to avoid heavy queries on every admin request
        $transient_key = 'uwb_post_ids_written';
        if ( get_transient( $transient_key ) ) {
            return;
        }

        global $wpdb;
        $cache_dir = self::get_cache_dir();
        if ( ! file_exists( $cache_dir ) ) {
            @mkdir( $cache_dir, 0755, true );
        }

        $json_path = dirname( $cache_dir ) . '/uwb-valid-post-ids.json';
        $ids = $wpdb->get_col(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_status = 'publish'
               AND post_type NOT IN ('revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request')"
        );

        if ( ! is_array( $ids ) ) {
            $ids = array();
        }

        $ids = array_map( 'intval', $ids );
        @file_put_contents( $json_path, json_encode( $ids ) );

        // Mark as written — expire after 5 minutes
        set_transient( $transient_key, 1, 5 * MINUTE_IN_SECONDS );
    }

    private function recursive_delete( $dir, $delete_self = true ) {
        if ( ! file_exists( $dir ) ) {
            return;
        }

        if ( ! is_dir( $dir ) ) {
            @unlink( $dir );
            return;
        }

        $items = scandir( $dir );
        foreach ( $items as $item ) {
            if ( $item === '.' || $item === '..' ) {
                continue;
            }

            $path = $dir . '/' . $item;
            if ( is_dir( $path ) ) {
                $this->recursive_delete( $path, true );
            } else {
                @unlink( $path );
            }
        }

        if ( $delete_self ) {
            @rmdir( $dir );
        }
    }

    private function remove_empty_dirs( $dir ) {
        $cache_dir = self::get_cache_dir();
        if ( strpos( $dir, $cache_dir ) !== 0 || $dir === $cache_dir ) {
            return;
        }

        if ( is_dir( $dir ) ) {
            $items = array_diff( scandir( $dir ), array( '.', '..' ) );
            if ( empty( $items ) ) {
                if ( @rmdir( $dir ) ) {
                    $parent = dirname( $dir );
                    $this->remove_empty_dirs( $parent );
                }
            }
        }
    }
}
