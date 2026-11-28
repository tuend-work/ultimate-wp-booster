<?php
namespace Ultimate_WP_Booster\Engine\Cache;

use Ultimate_WP_Booster\EventManagement\Subscriber_Interface;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

class CacheSubscriber implements Subscriber_Interface {

    private $cache_manager;

    public function __construct() {
        $this->cache_manager = new CacheManager();
    }

    public static function get_subscribed_events() {
        return array(
            'save_post'                     => array(
                array( 'purge_post_cache', 10, 3 ),
                array( 'write_valid_post_ids_json', 20 ),
            ),
            'delete_post'                   => array( 'write_valid_post_ids_json', 20 ),
            'wp_update_nav_menu'            => 'purge_all',
            'switch_theme'                  => 'purge_all',
            'update_option_sidebars_widgets' => 'purge_all',
            'uwb_clean_expired_cache'       => 'clean_expired_cache',
            'init'                          => array(
                array( 'schedule_cleanup_cron', 10 ),
                array( 'sync_logged_in_cookie', 10 ),
            ),
            'wp_headers'                    => 'send_litespeed_headers',
        );
    }

    public function send_litespeed_headers( $headers ) {
        if ( LiteSpeedEngine::is_litespeed_server() ) {
            $lifespan_mins      = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_lifespan', 0 ) );
            $cache_page_enabled = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_page_enabled', 1 ) );
            $is_no_cache        = ( $cache_page_enabled === 0 );

            $uri  = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
            $path = parse_url( $uri, PHP_URL_PATH );
            if ( is_string( $path ) && substr( $path, -4 ) === '.xml' ) {
                $lifespan_mins = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_xml_sitemaps_lifespan', 10 ) );
            } elseif ( is_string( $path ) && substr( $path, -4 ) === '.php' && substr( $path, -9 ) !== 'index.php' ) {
                $lifespan_mins = intval( \Ultimate_WP_Booster\Engine\Options\Options::get( 'uwb_cache_php_lifespan', 10 ) );
            }

            // Strictly adhere to configured Cache Lifespan (convert minutes to seconds for HTTP max-age; 0 = unlimited -> 2592000s / 30 days)
            $lifespan_seconds = ( $lifespan_mins > 0 ) ? ( $lifespan_mins * 60 ) : ( $lifespan_mins === 0 ? 2592000 : 0 );

            LiteSpeedEngine::send_cache_control_headers( $lifespan_seconds, $is_no_cache );
            if ( ! $is_no_cache ) {
                LiteSpeedEngine::send_tag_headers();
            }
        }
        return $headers;
    }

    public function purge_post_cache( $post_id, $post = null, $update = null ) {
        $this->cache_manager->purge_post_cache( $post_id, $post, $update );
    }

    public function purge_all() {
        $this->cache_manager->purge_all();
    }

    public function clean_expired_cache() {
        $this->cache_manager->clean_expired_cache();
    }

    public function write_valid_post_ids_json() {
        CacheManager::write_valid_post_ids_json();
    }

    public function schedule_cleanup_cron() {
        if ( ! wp_next_scheduled( 'uwb_clean_expired_cache' ) ) {
            wp_schedule_event( time(), 'hourly', 'uwb_clean_expired_cache' );
        }
    }

    public function sync_logged_in_cookie() {
        $is_ssl = is_ssl();
        $cookie_path = defined( 'COOKIEPATH' ) ? COOKIEPATH : '/';
        $cookie_domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';

        if ( is_user_logged_in() ) {
            if ( ! isset( $_COOKIE['uwb_logged_in'] ) ) {
                setcookie( 'uwb_logged_in', '1', time() + 2 * 86400, $cookie_path, $cookie_domain, $is_ssl, true );
                $_COOKIE['uwb_logged_in'] = '1';
            }
        } else {
            if ( isset( $_COOKIE['uwb_logged_in'] ) ) {
                setcookie( 'uwb_logged_in', '', time() - 3600, $cookie_path, $cookie_domain, $is_ssl, true );
                unset( $_COOKIE['uwb_logged_in'] );
            }
        }
    }
}
