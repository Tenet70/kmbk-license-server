<?php
/**
 * Repository for Privacy-First Self-Hosted Plugin Telemetry ({$wpdb->prefix}kmbk_telemetry).
 *
 * Stores anonymized site hashes (SHA-256 of home_url()) and environment versions
 * with 12-hour deduplication and zero PII (no raw URLs, IPs, emails, or user agents).
 *
 * @package KMBKLicenseEngine\Database
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TelemetryRepository {

	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kmbk_telemetry';
	}

	/**
	 * Check whether (product_slug, site_hash) was already updated within the deduplication window.
	 */
	public function was_recently_seen( string $product_slug, string $site_hash, int $hours = 12 ): bool {
		global $wpdb;
		$table = $this->table();
		$hours = max( 1, $hours );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE product_slug = %s AND site_hash = %s AND last_seen_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL %d HOUR) LIMIT 1',
				$table,
				$product_slug,
				$site_hash,
				$hours
			)
		);

		return ! empty( $found );
	}

	/**
	 * Insert or update an anonymized telemetry record using INSERT ... ON DUPLICATE KEY UPDATE.
	 */
	public function upsert(
		string $product_slug,
		string $site_hash,
		string $plugin_version,
		string $wp_version,
		string $php_version,
		bool $multisite,
		string $locale,
		?string $custom_data = null
	): bool {
		global $wpdb;
		$table = $this->table();

		if ( null !== $custom_data ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$result = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (product_slug, site_hash, plugin_version, wp_version, php_version, multisite, locale, custom_data, first_seen_at, last_seen_at)
					VALUES (%s, %s, %s, %s, %s, %d, %s, %s, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
					ON DUPLICATE KEY UPDATE
						plugin_version = VALUES(plugin_version),
						wp_version = VALUES(wp_version),
						php_version = VALUES(php_version),
						multisite = VALUES(multisite),
						locale = VALUES(locale),
						custom_data = VALUES(custom_data),
						last_seen_at = CURRENT_TIMESTAMP',
					$table,
					$product_slug,
					$site_hash,
					$plugin_version,
					$wp_version,
					$php_version,
					$multisite ? 1 : 0,
					$locale,
					$custom_data
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$result = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (product_slug, site_hash, plugin_version, wp_version, php_version, multisite, locale, custom_data, first_seen_at, last_seen_at)
					VALUES (%s, %s, %s, %s, %s, %d, %s, NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
					ON DUPLICATE KEY UPDATE
						plugin_version = VALUES(plugin_version),
						wp_version = VALUES(wp_version),
						php_version = VALUES(php_version),
						multisite = VALUES(multisite),
						locale = VALUES(locale),
						last_seen_at = CURRENT_TIMESTAMP',
					$table,
					$product_slug,
					$site_hash,
					$plugin_version,
					$wp_version,
					$php_version,
					$multisite ? 1 : 0,
					$locale
				)
			);
		}

		return false !== $result;
	}

	/**
	 * Return distinct product slugs present in telemetry or registered in products table.
	 *
	 * @return array<int, string>
	 */
	public function get_tracked_product_slugs(): array {
		global $wpdb;
		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
		$rows = $wpdb->get_col(
			$wpdb->prepare( 'SELECT DISTINCT product_slug FROM %i ORDER BY product_slug ASC', $table )
		);

		return is_array( $rows ) ? array_values( array_filter( array_map( 'strval', $rows ) ) ) : array();
	}

	/**
	 * Summary metrics for the Telemetry dashboard cards.
	 *
	 * @return array{active_installs: int, total_sites: int, top_plugin_version: string, top_php_version: string}
	 */
	public function get_summary( string $product_slug = '', int $active_days = 14 ): array {
		global $wpdb;
		$table       = $this->table();
		$active_days = max( 1, $active_days );

		if ( '' !== $product_slug ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$active_installs = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE product_slug = %s AND last_seen_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL %d DAY)',
					$table,
					$product_slug,
					$active_days
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$total_sites = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE product_slug = %s',
					$table,
					$product_slug
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$active_installs = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE last_seen_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL %d DAY)',
					$table,
					$active_days
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$total_sites = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table )
			);
		}

		$plugin_versions = $this->get_plugin_version_breakdown( $product_slug, 1 );
		$php_versions    = $this->get_php_version_breakdown( $product_slug, 1 );

		return array(
			'active_installs'    => $active_installs,
			'total_sites'        => $total_sites,
			'top_plugin_version' => ! empty( $plugin_versions[0]->label ) ? (string) $plugin_versions[0]->label : '—',
			'top_php_version'    => ! empty( $php_versions[0]->label ) ? (string) $php_versions[0]->label : '—',
		);
	}

	/**
	 * Breakdown of plugin versions (active in last 14 days if $active_only, or all tracked).
	 *
	 * @return array<int, object>
	 */
	public function get_plugin_version_breakdown( string $product_slug = '', int $limit = 15 ): array {
		global $wpdb;
		$table = $this->table();
		$limit = max( 1, $limit );

		if ( '' !== $product_slug ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT plugin_version AS label, COUNT(*) AS total FROM %i WHERE product_slug = %s GROUP BY plugin_version ORDER BY total DESC LIMIT %d',
					$table,
					$product_slug,
					$limit
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT plugin_version AS label, COUNT(*) AS total FROM %i GROUP BY plugin_version ORDER BY total DESC LIMIT %d',
					$table,
					$limit
				)
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Breakdown of PHP versions grouped by major.minor (e.g., 8.2, 8.3).
	 *
	 * @return array<int, object>
	 */
	public function get_php_version_breakdown( string $product_slug = '', int $limit = 15 ): array {
		global $wpdb;
		$table = $this->table();
		$limit = max( 1, $limit );

		if ( '' !== $product_slug ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT SUBSTRING_INDEX(php_version, '.', 2) AS label, COUNT(*) AS total FROM %i WHERE product_slug = %s AND php_version != '' GROUP BY label ORDER BY total DESC LIMIT %d",
					$table,
					$product_slug,
					$limit
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT SUBSTRING_INDEX(php_version, '.', 2) AS label, COUNT(*) AS total FROM %i WHERE php_version != '' GROUP BY label ORDER BY total DESC LIMIT %d",
					$table,
					$limit
				)
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Breakdown of WordPress versions.
	 *
	 * @return array<int, object>
	 */
	public function get_wp_version_breakdown( string $product_slug = '', int $limit = 15 ): array {
		global $wpdb;
		$table = $this->table();
		$limit = max( 1, $limit );

		if ( '' !== $product_slug ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT wp_version AS label, COUNT(*) AS total FROM %i WHERE product_slug = %s AND wp_version != '' GROUP BY wp_version ORDER BY total DESC LIMIT %d",
					$table,
					$product_slug,
					$limit
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT wp_version AS label, COUNT(*) AS total FROM %i WHERE wp_version != '' GROUP BY wp_version ORDER BY total DESC LIMIT %d",
					$table,
					$limit
				)
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Historical active install counts for 30/90/365-day windows (used by Pro).
	 *
	 * @return array<int, int>
	 */
	public function get_window_counts( string $product_slug = '' ): array {
		global $wpdb;
		$table   = $this->table();
		$windows = array( 14, 30, 90, 365 );
		$counts  = array();

		foreach ( $windows as $days ) {
			if ( '' !== $product_slug ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
				$counts[ $days ] = (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM %i WHERE product_slug = %s AND last_seen_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL %d DAY)',
						$table,
						$product_slug,
						$days
					)
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
				$counts[ $days ] = (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM %i WHERE last_seen_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL %d DAY)',
						$table,
						$days
					)
				);
			}
		}

		return $counts;
	}

	/**
	 * Fetch rows with custom_data JSON payloads (used by Pro).
	 *
	 * @return array<int, object>
	 */
	public function get_rows_for_export( string $product_slug = '', int $limit = 5000 ): array {
		global $wpdb;
		$table = $this->table();
		$limit = max( 1, min( 50000, $limit ) );

		if ( '' !== $product_slug ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT product_slug, site_hash, plugin_version, wp_version, php_version, multisite, locale, custom_data, first_seen_at, last_seen_at FROM %i WHERE product_slug = %s ORDER BY last_seen_at DESC LIMIT %d',
					$table,
					$product_slug,
					$limit
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom telemetry table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT product_slug, site_hash, plugin_version, wp_version, php_version, multisite, locale, custom_data, first_seen_at, last_seen_at FROM %i ORDER BY last_seen_at DESC LIMIT %d',
					$table,
					$limit
				)
			);
		}

		return is_array( $rows ) ? $rows : array();
	}
}
