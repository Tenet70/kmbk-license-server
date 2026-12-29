<?php
/**
 * Repository for Configurable Product Types & Behavior Modes.
 *
 * Stores product types in `kmbk_license_engine_product_types` option,
 * seeded with the four built-in defaults (plugin, theme, app, bundle).
 * Each type maps to one of four canonical behavior modes:
 *  - `wp_plugin`    : WordPress Plugin (auto-updates, WP compatibility, plugin SDK)
 *  - `wp_theme`     : WordPress Theme (auto-updates, WP compatibility, theme SDK)
 *  - `bundle`       : Product Bundle / All-Access Pass (covers child slugs)
 *  - `standard_app` : Non-WordPress / Standard App (Minecraft, Desktop, SaaS, PHP)
 *
 * @package KMBKLicenseEngine\Database
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ProductTypeRepository {

	public const OPTION_KEY = 'kmbk_license_engine_product_types';

	public const BEHAVIOR_MODES = array(
		'wp_plugin',
		'wp_theme',
		'bundle',
		'standard_app',
	);

	/**
	 * Built-in default product types.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defaults(): array {
		return array(
			'plugin' => array(
				'slug'          => 'plugin',
				'name'          => __( 'WordPress Plugin', 'kmbk-license-engine' ),
				'behavior_mode' => 'wp_plugin',
				'is_system'     => true,
			),
			'theme'  => array(
				'slug'          => 'theme',
				'name'          => __( 'WordPress Theme', 'kmbk-license-engine' ),
				'behavior_mode' => 'wp_theme',
				'is_system'     => true,
			),
			'app'    => array(
				'slug'          => 'app',
				'name'          => __( 'PHP / SaaS App', 'kmbk-license-engine' ),
				'behavior_mode' => 'standard_app',
				'is_system'     => true,
			),
			'bundle' => array(
				'slug'          => 'bundle',
				'name'          => __( 'Product Bundle / All-Access Pass', 'kmbk-license-engine' ),
				'behavior_mode' => 'bundle',
				'is_system'     => true,
			),
		);
	}

	/**
	 * Human-readable labels for the 4 canonical behavior modes.
	 *
	 * @return array<string, string>
	 */
	public static function behavior_mode_labels(): array {
		return array(
			'wp_plugin'    => __( 'WordPress Plugin (Updates & WP Compatibility)', 'kmbk-license-engine' ),
			'wp_theme'     => __( 'WordPress Theme (Updates & WP Compatibility)', 'kmbk-license-engine' ),
			'bundle'       => __( 'Product Bundle / All-Access Pass', 'kmbk-license-engine' ),
			'standard_app' => __( 'Standard App / Non-WordPress (Verification & Entitlements)', 'kmbk-license-engine' ),
		);
	}

	/**
	 * List all configured product types keyed by slug.
	 *
	 * @return array<string, object>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION_KEY, null );
		if ( ! is_array( $stored ) || empty( $stored ) ) {
			$stored = self::defaults();
			update_option( self::OPTION_KEY, $stored, false );
		}

		$out = array();
		foreach ( $stored as $slug => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$clean_slug = sanitize_key( (string) ( $item['slug'] ?? $slug ) );
			if ( '' === $clean_slug ) {
				continue;
			}
			$mode = sanitize_key( (string) ( $item['behavior_mode'] ?? 'standard_app' ) );
			if ( ! in_array( $mode, self::BEHAVIOR_MODES, true ) ) {
				$mode = 'standard_app';
			}
			$out[ $clean_slug ] = (object) array(
				'slug'          => $clean_slug,
				'name'          => sanitize_text_field( (string) ( $item['name'] ?? ucfirst( $clean_slug ) ) ),
				'behavior_mode' => $mode,
				'is_system'     => ! empty( $item['is_system'] ),
			);
		}

		if ( empty( $out ) ) {
			foreach ( self::defaults() as $slug => $item ) {
				$out[ $slug ] = (object) $item;
			}
		}

		return $out;
	}

	public function find( string $slug ): ?object {
		$slug = sanitize_key( $slug );
		$all  = $this->all();
		return $all[ $slug ] ?? null;
	}

	public function exists( string $slug ): bool {
		return null !== $this->find( $slug );
	}

	/**
	 * Resolve the canonical behavior mode for a product_type slug.
	 */
	public function resolve_behavior_mode( string $type_slug ): string {
		$type = $this->find( $type_slug );
		if ( $type ) {
			return (string) $type->behavior_mode;
		}
		switch ( sanitize_key( $type_slug ) ) {
			case 'plugin':
				return 'wp_plugin';
			case 'theme':
				return 'wp_theme';
			case 'bundle':
				return 'bundle';
			default:
				return 'standard_app';
		}
	}

	/**
	 * Create or update a product type.
	 *
	 * @param array<string, mixed> $data          Type attributes (name, slug, behavior_mode).
	 * @param string|null          $original_slug Existing slug when editing.
	 * @return string|\WP_Error Saved slug or WP_Error.
	 */
	public function save( array $data, ?string $original_slug = null ) {
		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( '' === $name ) {
			return new \WP_Error( 'kmbkle_missing_type_name', __( 'Product type name is required.', 'kmbk-license-engine' ) );
		}

		$raw_slug = ! empty( $data['slug'] ) ? (string) $data['slug'] : ( $original_slug ?: $name );
		$slug     = sanitize_key( str_replace( ' ', '_', sanitize_title( $raw_slug ) ) );
		$slug     = substr( $slug ?: 'custom_type', 0, 50 );

		$mode = sanitize_key( (string) ( $data['behavior_mode'] ?? 'standard_app' ) );
		if ( ! in_array( $mode, self::BEHAVIOR_MODES, true ) ) {
			$mode = 'standard_app';
		}

		$all_objs = $this->all();
		$stored   = array();
		foreach ( $all_objs as $k => $obj ) {
			$stored[ $k ] = (array) $obj;
		}

		$orig_clean = null !== $original_slug ? sanitize_key( $original_slug ) : '';
		$is_system  = ( '' !== $orig_clean && ! empty( $stored[ $orig_clean ]['is_system'] ) );

		// If renaming slug on an existing type, migrate products pointing to old slug.
		if ( '' !== $orig_clean && $orig_clean !== $slug && isset( $stored[ $orig_clean ] ) ) {
			unset( $stored[ $orig_clean ] );
			$this->reassign_products_type( $orig_clean, $slug );
		}

		$stored[ $slug ] = array(
			'slug'          => $slug,
			'name'          => $name,
			'behavior_mode' => $mode,
			'is_system'     => $is_system,
		);

		update_option( self::OPTION_KEY, $stored, false );
		return $slug;
	}

	/**
	 * Delete a product type and reassign its products to `app` (or first remaining type).
	 *
	 * @return bool|\WP_Error
	 */
	public function delete( string $slug ) {
		$slug     = sanitize_key( $slug );
		$all_objs = $this->all();
		if ( ! isset( $all_objs[ $slug ] ) ) {
			return new \WP_Error( 'kmbkle_not_found', __( 'Product type not found.', 'kmbk-license-engine' ) );
		}
		if ( count( $all_objs ) <= 1 ) {
			return new \WP_Error( 'kmbkle_last_type', __( 'At least one product type must remain.', 'kmbk-license-engine' ) );
		}

		$stored = array();
		foreach ( $all_objs as $k => $obj ) {
			if ( $k !== $slug ) {
				$stored[ $k ] = (array) $obj;
			}
		}

		$fallback = isset( $stored['app'] ) ? 'app' : (string) array_key_first( $stored );
		$this->reassign_products_type( $slug, $fallback );

		update_option( self::OPTION_KEY, $stored, false );
		return true;
	}

	/**
	 * Return product counts keyed by product_type slug.
	 *
	 * @return array<string, int>
	 */
	public function product_counts(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'kmbkle_products';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT product_type, COUNT(*) AS cnt FROM %i GROUP BY product_type', $table ) );
		$map  = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$map[ (string) $row->product_type ] = (int) $row->cnt;
			}
		}
		return $map;
	}

	private function reassign_products_type( string $from_slug, string $to_slug ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'kmbkle_products';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->update( $table, array( 'product_type' => $to_slug ), array( 'product_type' => $from_slug ), array( '%s' ), array( '%s' ) );
	}
}
