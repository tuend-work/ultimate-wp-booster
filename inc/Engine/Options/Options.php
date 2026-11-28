<?php
namespace Ultimate_WP_Booster\Engine\Options;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

/**
 * Centralized Options manager storing all plugin settings in a single
 * autoloaded `uwb_settings` record to eliminate per-option DB queries.
 */
class Options {

	public const OPTION_NAME = 'uwb_settings';

	/**
	 * Options that remain standalone (large payloads, runtime state, or one-time flags)
	 * rather than being bundled into the autoloaded `uwb_settings` array.
	 */
	public const STANDALONE_OPTIONS = array(
		'uwb_settings',
		'uwb_version',
		'uwb_uro_rules',
		'uwb_uro_dependency_map',
		'uwb_uro_metadata',
		'uwb_cdn_uploaded_assets',
		'uwb_collected_params',
		'uwb_preload_running',
		'uwb_preload_last_run_time',
		'uwb_preload_last_run_urls',
		'uwb_preload_run_duration',
		'uwb_preload_run_interval',
		'uwb_db_priority_migrated_v1',
		'uwb_hours_to_minutes_migrated_v2',
		'uwb_preload_sitemap_defaults_migrated',
	);

	/** @var array|null */
	private static ?array $cache = null;

	/** @var bool */
	private static bool $batching = false;

	/** @var bool */
	private static bool $dirty = false;

	/**
	 * Check whether an option key should stay standalone in wp_options.
	 */
	public static function is_standalone( string $key ): bool {
		return in_array( $key, self::STANDALONE_OPTIONS, true );
	}

	/**
	 * Return all bundled settings as an associative array.
	 */
	public static function all(): array {
		if ( self::$cache !== null ) {
			return self::$cache;
		}

		$raw = get_option( self::OPTION_NAME, null );
		if ( is_array( $raw ) ) {
			self::$cache = $raw;
			return self::$cache;
		}

		// First-time load: migrate any legacy uwb_* rows and ensure uwb_settings exists with autoload=yes.
		self::$cache = self::migrate_from_legacy();
		return self::$cache;
	}

	/**
	 * Get a single option value.
	 *
	 * @param string $key     Option name.
	 * @param mixed  $default Default value if not set.
	 * @return mixed
	 */
	public static function get( string $key, $default = false ) {
		if ( self::is_standalone( $key ) ) {
			return get_option( $key, $default );
		}

		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Set a single option value.
	 *
	 * @param string $key   Option name.
	 * @param mixed  $value Option value.
	 */
	public static function set( string $key, $value ): bool {
		if ( self::is_standalone( $key ) ) {
			return update_option( $key, $value, false );
		}

		$all = self::all();
		if ( array_key_exists( $key, $all ) && $all[ $key ] === $value ) {
			return true;
		}

		$all[ $key ] = $value;
		self::$cache = $all;

		if ( self::$batching ) {
			self::$dirty = true;
			return true;
		}

		return self::save( $all );
	}

	/**
	 * Set multiple option values in a single DB write.
	 */
	public static function set_many( array $values ): bool {
		$all     = self::all();
		$changed = false;

		foreach ( $values as $key => $value ) {
			if ( self::is_standalone( $key ) ) {
				update_option( $key, $value, false );
				continue;
			}
			if ( ! array_key_exists( $key, $all ) || $all[ $key ] !== $value ) {
				$all[ $key ] = $value;
				$changed     = true;
			}
		}

		if ( ! $changed ) {
			return true;
		}

		self::$cache = $all;
		if ( self::$batching ) {
			self::$dirty = true;
			return true;
		}

		return self::save( $all );
	}

	/**
	 * Delete a single option key.
	 */
	public static function delete( string $key ): bool {
		if ( self::is_standalone( $key ) ) {
			return delete_option( $key );
		}

		$all = self::all();
		if ( ! array_key_exists( $key, $all ) ) {
			return true;
		}

		unset( $all[ $key ] );
		self::$cache = $all;

		if ( self::$batching ) {
			self::$dirty = true;
			return true;
		}

		return self::save( $all );
	}

	/**
	 * Defer DB writes until commit_batch() is called.
	 */
	public static function begin_batch(): void {
		self::$batching = true;
		self::$dirty    = false;
	}

	/**
	 * Flush deferred changes to wp_options once.
	 */
	public static function commit_batch(): bool {
		self::$batching = false;
		if ( ! self::$dirty || self::$cache === null ) {
			self::$dirty = false;
			return true;
		}

		self::$dirty = false;
		return self::save( self::$cache );
	}

	/**
	 * Reset in-memory cache (useful after external DB updates).
	 */
	public static function reset_cache(): void {
		self::$cache = null;
	}

	/**
	 * Generate a default Redis key prefix: {first 5 chars of domain without dots}_{5 random chars}.
	 */
	public static function generate_redis_prefix(): string {
		$host = '';
		if ( function_exists( 'home_url' ) && function_exists( 'wp_parse_url' ) ) {
			$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		if ( $host === '' && isset( $_SERVER['HTTP_HOST'] ) ) {
			$host = (string) $_SERVER['HTTP_HOST'];
		}

		$clean_domain = preg_replace( '/[^a-z0-9]/', '', strtolower( str_replace( '.', '', $host ) ) );
		$domain_part  = substr( $clean_domain !== '' ? $clean_domain : 'wpuwb', 0, 5 );

		if ( function_exists( 'wp_generate_password' ) ) {
			$rand_part = strtolower( wp_generate_password( 5, false, false ) );
		} else {
			$rand_part = substr( bin2hex( random_bytes( 3 ) ), 0, 5 );
		}

		return $domain_part . '_' . $rand_part;
	}

	/**
	 * Return the configured Redis key prefix, generating and persisting a default if unset/empty.
	 */
	public static function get_or_init_redis_prefix(): string {
		$val = self::get( 'uwb_redis_prefix', '' );
		if ( is_string( $val ) && $val !== '' ) {
			return $val;
		}

		$generated = self::generate_redis_prefix();
		self::set( 'uwb_redis_prefix', $generated );
		return $generated;
	}

	/**
	 * Migrate legacy individual uwb_* rows from wp_options into `uwb_settings`
	 * and remove the migrated individual rows.
	 */
	public static function migrate_from_legacy(): array {
		global $wpdb;

		$existing = get_option( self::OPTION_NAME, null );
		$merged   = is_array( $existing ) ? $existing : array();

		if ( isset( $wpdb ) && ! empty( $wpdb->options ) ) {
			$like = $wpdb->esc_like( 'uwb_' ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
					$like
				)
			);

			$to_delete = array();
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$name = (string) $row->option_name;
					if ( self::is_standalone( $name ) ) {
						continue;
					}
					if ( ! array_key_exists( $name, $merged ) ) {
						$merged[ $name ] = maybe_unserialize( $row->option_value );
					}
					$to_delete[] = $name;
				}
			}

			self::save( $merged );

			if ( ! empty( $to_delete ) ) {
				$placeholders = implode( ',', array_fill( 0, count( $to_delete ), '%s' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name IN ({$placeholders})",
						$to_delete
					)
				);
				wp_cache_delete( 'alloptions', 'options' );
				foreach ( $to_delete as $deleted_key ) {
					wp_cache_delete( $deleted_key, 'options' );
				}
			}
		} else {
			self::save( $merged );
		}

		self::$cache = $merged;
		return $merged;
	}

	/**
	 * Persist the bundled settings array with autoload enabled.
	 */
	private static function save( array $data ): bool {
		if ( get_option( self::OPTION_NAME, null ) === null ) {
			return add_option( self::OPTION_NAME, $data, '', 'yes' );
		}
		return update_option( self::OPTION_NAME, $data, true );
	}
}
