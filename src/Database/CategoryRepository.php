<?php
/**
 * Repository for Product Categories.
 *
 * @package KMBKLicenseEngine\Database
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CategoryRepository {

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kmbkle_categories';
	}

	private function products_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kmbkle_products';
	}

	/**
	 * List all product categories ordered by sort_order, name.
	 *
	 * @return array<int, object>
	 */
	public function all(): array {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY sort_order ASC, name ASC, id ASC', $table ) );
		return is_array( $rows ) ? array_map( array( $this, 'hydrate' ), $rows ) : array();
	}

	public function find( int $id ): ?object {
		if ( $id <= 0 ) {
			return null;
		}
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );
		return $row ? $this->hydrate( $row ) : null;
	}

	public function find_by_slug( string $slug ): ?object {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE slug = %s', $table, sanitize_title( $slug ) ) );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Return product counts keyed by category_id (including 0 for uncategorized).
	 *
	 * @return array<int, int>
	 */
	public function product_counts(): array {
		global $wpdb;
		$table = $this->products_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT category_id, COUNT(*) AS cnt FROM %i GROUP BY category_id', $table ) );
		$map  = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$map[ (int) $row->category_id ] = (int) $row->cnt;
			}
		}
		return $map;
	}

	/**
	 * Create a category.
	 *
	 * @param array<string, mixed> $data Category attributes.
	 * @return int|\WP_Error
	 */
	public function create( array $data ) {
		global $wpdb;

		$prepared = $this->sanitize( $data );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$prepared['slug']       = $this->ensure_unique_slug( $prepared['slug'] );
		$prepared['created_at'] = current_time( 'mysql', true );
		$prepared['updated_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table.
		$ok = $wpdb->insert( $this->table(), $prepared );
		if ( false === $ok ) {
			return new \WP_Error( 'kmbkle_db_error', __( 'Could not create category.', 'kmbk-license-engine' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update an existing category.
	 *
	 * @param int                  $id   Category ID.
	 * @param array<string, mixed> $data Updated attributes.
	 * @return bool|\WP_Error
	 */
	public function update( int $id, array $data ) {
		global $wpdb;

		$existing = $this->find( $id );
		if ( ! $existing ) {
			return new \WP_Error( 'kmbkle_not_found', __( 'Category not found.', 'kmbk-license-engine' ) );
		}

		$prepared = $this->sanitize( $data, $existing );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		if ( $prepared['slug'] !== $existing->slug ) {
			$prepared['slug'] = $this->ensure_unique_slug( $prepared['slug'], $id );
		}

		$prepared['updated_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$ok = $wpdb->update( $this->table(), $prepared, array( 'id' => $id ) );
		return false !== $ok ? true : new \WP_Error( 'kmbkle_db_error', __( 'Could not update category.', 'kmbk-license-engine' ) );
	}

	/**
	 * Delete a category and unassign any products referencing it.
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->update( $this->products_table(), array( 'category_id' => 0 ), array( 'category_id' => $id ), array( '%d' ), array( '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * @param array<string, mixed> $data     Raw data.
	 * @param object|null          $existing Existing record.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function sanitize( array $data, ?object $existing = null ) {
		$name = sanitize_text_field( (string) ( $data['name'] ?? ( $existing ? $existing->name : '' ) ) );
		if ( '' === $name ) {
			return new \WP_Error( 'kmbkle_missing_name', __( 'Category name is required.', 'kmbk-license-engine' ) );
		}

		$slug = sanitize_title( (string) ( ! empty( $data['slug'] ) ? $data['slug'] : ( $existing ? $existing->slug : $name ) ) );

		$raw_color = (string) ( $data['color'] ?? ( $existing ? $existing->color : '#4f46e5' ) );
		$color     = sanitize_hex_color( $raw_color );
		if ( ! $color ) {
			$color = '#4f46e5';
		}

		return array(
			'slug'        => $slug ?: 'category',
			'name'        => $name,
			'description' => sanitize_textarea_field( (string) ( $data['description'] ?? ( $existing ? $existing->description : '' ) ) ),
			'color'       => $color,
			'sort_order'  => (int) ( $data['sort_order'] ?? ( $existing ? $existing->sort_order : 0 ) ),
		);
	}

	private function hydrate( object $row ): object {
		$row->id          = (int) $row->id;
		$row->sort_order  = (int) ( $row->sort_order ?? 0 );
		$row->color       = sanitize_hex_color( (string) ( $row->color ?? '' ) ) ?: '#4f46e5';
		$row->description = (string) ( $row->description ?? '' );
		return $row;
	}

	private function ensure_unique_slug( string $slug, int $exclude_id = 0 ): string {
		global $wpdb;
		$table     = $this->table();
		$base      = $slug ?: 'category';
		$candidate = $base;
		$i         = 2;

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
			$found = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT id FROM %i WHERE slug = %s AND id != %d', $table, $candidate, $exclude_id )
			);
			if ( 0 === $found ) {
				return $candidate;
			}
			$candidate = $base . '-' . $i;
			++$i;
		}
	}
}
