<?php
/**
 * Admin CRUD Page for Licensed Software Products (Plugins, Themes, Apps & Bundles) & SDK Snippets.
 *
 * @package KMBKLicenseEngine\Admin
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Admin;

use KMBKLicenseEngine\Database\CategoryRepository;
use KMBKLicenseEngine\Database\ProductRepository;
use KMBKLicenseEngine\Database\ProductTypeRepository;
use KMBKLicenseEngine\Sdk\SdkGenerator;
use KMBKLicenseEngine\Security\CryptoSigner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ProductsPage {

	private ProductRepository $products;
	private CategoryRepository $categories;
	private ProductTypeRepository $product_types;

	public function __construct(
		ProductRepository $products,
		?CategoryRepository $categories = null,
		?ProductTypeRepository $product_types = null
	) {
		$this->products      = $products;
		$this->categories    = $categories ?? new CategoryRepository();
		$this->product_types = $product_types ?? new ProductTypeRepository();
	}

	public function handle_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 1-Click Client SDK .php file download.
		if (
			isset( $_GET['kmbkle_download_sdk'], $_GET['_wpnonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'kmbkle_download_sdk' )
		) {
			$sdk_type = sanitize_key( (string) wp_unslash( $_GET['kmbkle_download_sdk'] ) );
			$sdk_map  = array(
				'wp'         => array(
					'source'   => KMBK_LICENSE_ENGINE_PATH . 'sdk/KMBKLicenseEngineClient.php.txt',
					'filename' => 'KMBKLicenseEngineClient.php',
				),
				'standalone' => array(
					'source'   => KMBK_LICENSE_ENGINE_PATH . 'sdk/KMBKLicenseClientStandalone.php.txt',
					'filename' => 'KMBKLicenseClientStandalone.php',
				),
			);

			if ( isset( $sdk_map[ $sdk_type ] ) && is_readable( $sdk_map[ $sdk_type ]['source'] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local plugin SDK template.
				$contents = file_get_contents( $sdk_map[ $sdk_type ]['source'] );
				if ( false !== $contents ) {
					nocache_headers();
					header( 'Content-Type: application/octet-stream; charset=utf-8' );
					header( 'Content-Disposition: attachment; filename="' . $sdk_map[ $sdk_type ]['filename'] . '"' );
					header( 'Content-Length: ' . strlen( $contents ) );
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Streaming raw PHP SDK file download to authenticated administrator.
					echo $contents;
					exit;
				}
			}
		}

		// Per-product namespaced SDK .zip generator.
		if ( ! empty( $_POST['kmbkle_sdk_gen_nonce'] ) ) {
			$pid = absint( $_POST['sdk_product_id'] ?? 0 );
			if ( $pid > 0 && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_sdk_gen_nonce'] ) ), 'kmbkle_generate_sdk_' . $pid ) ) {
				$product = $this->products->find( $pid );
				if ( $product ) {
					$inc_license   = ! empty( $_POST['sdk_include_license'] );
					$inc_telemetry = ! empty( $_POST['sdk_include_telemetry'] );
					$archive       = SdkGenerator::build_zip( $product, $inc_license, $inc_telemetry );
					if ( is_wp_error( $archive ) ) {
						set_transient( 'kmbkle_sdk_err_' . get_current_user_id(), $archive->get_error_message(), 60 );
						wp_safe_redirect(
							add_query_arg(
								array(
									'page'       => 'kmbk-license-engine-products',
									'action'     => 'edit',
									'product_id' => $pid,
									'kmbkle_msg' => 'sdk_error',
								),
								admin_url( 'admin.php' )
							) . '#kmbkle-sdk-generator'
						);
						exit;
					}
					SdkGenerator::stream_and_cleanup( $archive );
				}
			}
		}

		// Delete product type.
		if (
			isset( $_GET['page'], $_GET['action'], $_GET['type_slug'], $_GET['_wpnonce'] )
			&& 'kmbk-license-engine-products' === sanitize_key( (string) wp_unslash( $_GET['page'] ) )
			&& 'delete_type' === sanitize_key( (string) wp_unslash( $_GET['action'] ) )
		) {
			$tslug = sanitize_key( (string) wp_unslash( $_GET['type_slug'] ) );
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'kmbkle_delete_type_' . $tslug ) ) {
				$del  = $this->product_types->delete( $tslug );
				$tmsg = is_wp_error( $del ) ? 'type_error' : 'type_deleted';
				wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-products', 'view' => 'types', 'kmbkle_msg' => $tmsg ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		// Save product type.
		if ( ! empty( $_POST['kmbkle_save_type_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_save_type_nonce'] ) ), 'kmbkle_save_type' ) ) {
				$orig = isset( $_POST['original_slug'] ) ? sanitize_key( (string) wp_unslash( $_POST['original_slug'] ) ) : '';
				$data = array(
					'name'          => sanitize_text_field( (string) wp_unslash( $_POST['type_name'] ?? '' ) ),
					'slug'          => sanitize_key( (string) wp_unslash( $_POST['type_slug'] ?? '' ) ),
					'behavior_mode' => sanitize_key( (string) wp_unslash( $_POST['behavior_mode'] ?? 'standard_app' ) ),
				);
				$res  = $this->product_types->save( $data, '' !== $orig ? $orig : null );
				$tmsg = is_wp_error( $res ) ? 'type_error' : 'type_saved';
				wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-products', 'view' => 'types', 'kmbkle_msg' => $tmsg ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		// Delete category.
		if (
			isset( $_GET['page'], $_GET['action'], $_GET['category_id'], $_GET['_wpnonce'] )
			&& 'kmbk-license-engine-products' === sanitize_key( (string) wp_unslash( $_GET['page'] ) )
			&& 'delete_category' === sanitize_key( (string) wp_unslash( $_GET['action'] ) )
		) {
			$cid = absint( $_GET['category_id'] );
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'kmbkle_delete_category_' . $cid ) ) {
				$this->categories->delete( $cid );
				wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-products', 'view' => 'categories', 'kmbkle_msg' => 'cat_deleted' ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		// Save category.
		if ( ! empty( $_POST['kmbkle_save_category_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_save_category_nonce'] ) ), 'kmbkle_save_category' ) ) {
				$cid  = absint( $_POST['category_id'] ?? 0 );
				$data = array(
					'name'        => sanitize_text_field( (string) wp_unslash( $_POST['cat_name'] ?? '' ) ),
					'slug'        => sanitize_title( (string) wp_unslash( $_POST['cat_slug'] ?? '' ) ),
					'color'       => sanitize_hex_color( (string) wp_unslash( $_POST['cat_color'] ?? '#4f46e5' ) ) ?: '#4f46e5',
					'sort_order'  => (int) ( $_POST['cat_sort_order'] ?? 0 ),
					'description' => sanitize_textarea_field( (string) wp_unslash( $_POST['cat_description'] ?? '' ) ),
				);
				$res  = $cid > 0 ? $this->categories->update( $cid, $data ) : $this->categories->create( $data );
				$cmsg = is_wp_error( $res ) ? 'cat_error' : 'cat_saved';
				wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-products', 'view' => 'categories', 'kmbkle_msg' => $cmsg ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		// Delete product.
		if (
			isset( $_GET['page'], $_GET['action'], $_GET['product_id'], $_GET['_wpnonce'] )
			&& 'kmbk-license-engine-products' === sanitize_key( (string) wp_unslash( $_GET['page'] ) )
			&& 'delete' === sanitize_key( (string) wp_unslash( $_GET['action'] ) )
		) {
			$pid = absint( $_GET['product_id'] );
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'kmbkle_delete_product_' . $pid ) ) {
				$this->products->delete( $pid );
				wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-products', 'kmbkle_msg' => 'deleted' ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		// Save product (core fields + optional Pro fields submitted via hook).
		if ( empty( $_POST['kmbkle_save_product_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_save_product_nonce'] ) ), 'kmbkle_save_product' ) ) {
			return;
		}

		$product_id   = absint( $_POST['product_id'] ?? 0 );
		$default_pref = (string) kmbk_license_engine()->get_setting( 'key_prefix', 'KMBK' );

		$data = array(
			'name'                  => sanitize_text_field( (string) wp_unslash( $_POST['name'] ?? '' ) ),
			'slug'                  => sanitize_title( (string) wp_unslash( $_POST['slug'] ?? '' ) ),
			'category_id'           => absint( $_POST['category_id'] ?? 0 ),
			'product_type'          => sanitize_key( (string) wp_unslash( $_POST['product_type'] ?? 'plugin' ) ),
			'bundle_products'       => sanitize_text_field( (string) wp_unslash( $_POST['bundle_products'] ?? '' ) ),
			'key_prefix'            => sanitize_text_field( (string) wp_unslash( $_POST['key_prefix'] ?? $default_pref ) ),
			'key_format'            => sanitize_text_field( (string) wp_unslash( $_POST['key_format'] ?? '' ) ),
			'default_tier'          => sanitize_key( (string) wp_unslash( $_POST['default_tier'] ?? 'pro' ) ),
			'default_max_sites'     => absint( $_POST['default_max_sites'] ?? 1 ),
			'default_validity_days' => absint( $_POST['default_validity_days'] ?? 365 ),
			'trial_days'            => absint( $_POST['trial_days'] ?? 0 ),
			'entitlements'          => sanitize_text_field( (string) wp_unslash( $_POST['entitlements'] ?? '' ) ),
			'renewal_url'           => esc_url_raw( (string) wp_unslash( $_POST['renewal_url'] ?? '' ) ),
			'upgrade_url'           => esc_url_raw( (string) wp_unslash( $_POST['upgrade_url'] ?? '' ) ),
		);

		// Only update Pro metadata fields if they were submitted (prevents Free saves from wiping Pro values).
		$pro_text_fields = array( 'latest_version', 'requires_wp', 'tested_wp', 'requires_php', 'stripe_price_id' );
		foreach ( $pro_text_fields as $f ) {
			if ( isset( $_POST[ $f ] ) ) {
				$data[ $f ] = sanitize_text_field( (string) wp_unslash( $_POST[ $f ] ) );
			}
		}
		if ( isset( $_POST['description'] ) ) {
			$data['description'] = wp_kses_post( (string) wp_unslash( $_POST['description'] ) );
		}
		if ( isset( $_POST['changelog'] ) ) {
			$data['changelog'] = wp_kses_post( (string) wp_unslash( $_POST['changelog'] ) );
		}
		if ( isset( $_POST['upgrade_notice'] ) ) {
			$data['upgrade_notice'] = sanitize_textarea_field( (string) wp_unslash( $_POST['upgrade_notice'] ) );
		}
		foreach ( array( 'icon_url', 'banner_url', 'homepage_url' ) as $url_field ) {
			if ( isset( $_POST[ $url_field ] ) ) {
				$data[ $url_field ] = esc_url_raw( (string) wp_unslash( $_POST[ $url_field ] ) );
			}
		}
		if ( isset( $_POST['wc_product_id'] ) ) {
			$data['wc_product_id'] = absint( $_POST['wc_product_id'] );
		}
		if ( isset( $_POST['tier_mappings'] ) ) {
			$data['tier_mappings'] = sanitize_textarea_field( (string) wp_unslash( $_POST['tier_mappings'] ) );
		}

		if ( $product_id > 0 ) {
			$result = $this->products->update( $product_id, $data );
		} else {
			$result = $this->products->create( $data );
			if ( ! is_wp_error( $result ) ) {
				$product_id = (int) $result;
			}
		}

		if ( ! is_wp_error( $result ) && $product_id > 0 ) {
			/**
			 * Fired after a product is created or updated in WP Admin.
			 * KMBK License Server Pro hooks here to process uploaded .zip release files & GitHub sync config.
			 *
			 * @param int                  $product_id Saved product ID.
			 * @param array<string, mixed> $data       Sanitized product payload.
			 */
			do_action( 'kmbk_license_engine_product_saved', $product_id, $data );
		}

		$msg = is_wp_error( $result ) ? 'error' : 'saved';
		wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-products', 'kmbkle_msg' => $msg ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = sanitize_key( (string) wp_unslash( $_GET['action'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$pid = absint( $_GET['product_id'] ?? 0 );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view = sanitize_key( (string) wp_unslash( $_GET['view'] ?? 'products' ) );

		if ( 'new' === $action || ( 'edit' === $action && $pid > 0 ) ) {
			$this->render_form( $pid > 0 ? $this->products->find( $pid ) : null );
			return;
		}

		$all_cats  = $this->categories->all();
		$all_types = $this->product_types->all();
		$cat_map   = array();
		foreach ( $all_cats as $cat ) {
			$cat_map[ (int) $cat->id ] = $cat;
		}

		if ( 'categories' === $view ) {
			$this->render_categories_view( $all_cats, $all_types );
			return;
		}

		if ( 'types' === $view ) {
			$this->render_types_view( $all_cats, $all_types );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$has_cat_filter = isset( $_GET['category_id'] ) && '' !== (string) wp_unslash( $_GET['category_id'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter_cat_id = $has_cat_filter ? absint( $_GET['category_id'] ) : null;
		$items         = $this->products->all( $filter_cat_id );
		$has_rel       = kmbk_license_engine()->has_feature( 'releases' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = sanitize_key( (string) wp_unslash( $_GET['kmbkle_msg'] ?? '' ) );
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php
			AdminMenu::render_header(
				$has_rel ? __( 'Products & Releases', 'kmbk-license-engine' ) : __( 'Products', 'kmbk-license-engine' ),
				$has_rel
					? __( 'Define plugins, themes, apps, or all-access bundles, organize categories, map WooCommerce variations, and publish protected .zip releases.', 'kmbk-license-engine' )
					: __( 'Define your software products, organize categories, bundles, key formats, trials, and feature flags.', 'kmbk-license-engine' )
			);
			?>

			<div class="kmbkle-segmented-wrap">
				<nav class="kmbkle-tabs kmbkle-segmented" aria-label="<?php esc_attr_e( 'Products Views', 'kmbk-license-engine' ); ?>">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products' ) ); ?>" class="kmbkle-tab is-active">
						<?php esc_html_e( 'Products', 'kmbk-license-engine' ); ?>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=categories' ) ); ?>" class="kmbkle-tab">
						<?php
						/* translators: %d: number of categories */
						printf( esc_html__( 'Categories (%d)', 'kmbk-license-engine' ), count( $all_cats ) );
						?>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=types' ) ); ?>" class="kmbkle-tab">
						<?php
						/* translators: %d: number of product types */
						printf( esc_html__( 'Product Types (%d)', 'kmbk-license-engine' ), count( $all_types ) );
						?>
					</a>
				</nav>
			</div>

			<?php if ( 'saved' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Product saved.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'deleted' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Product deleted.', 'kmbk-license-engine' ); ?></p></div>
			<?php endif; ?>

			<div style="display:flex;gap:8px;align-items:center;justify-content:space-between;flex-wrap:wrap;margin:12px 0;">
				<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&action=new' ) ); ?>" class="button button-primary">
						+ <?php esc_html_e( 'Add New Product', 'kmbk-license-engine' ); ?>
					</a>
					<?php
					/**
					 * Allow Pro add-on to render extra toolbar buttons (e.g. Import WooCommerce Products).
					 *
					 * @param array<int, object> $items Existing License Engine products.
					 */
					do_action( 'kmbk_license_engine_products_toolbar_extra', $items );
					?>
				</div>
				<?php if ( ! empty( $all_cats ) ) : ?>
					<form method="get" style="display:flex;gap:6px;align-items:center;">
						<input type="hidden" name="page" value="kmbk-license-engine-products" />
						<label for="kmbkle_filter_cat" class="screen-reader-text"><?php esc_html_e( 'Filter by Category', 'kmbk-license-engine' ); ?></label>
						<select id="kmbkle_filter_cat" name="category_id" onchange="this.form.submit()">
							<option value=""><?php esc_html_e( 'All Categories', 'kmbk-license-engine' ); ?></option>
							<option value="0" <?php selected( $filter_cat_id, 0 ); ?>><?php esc_html_e( 'Uncategorized', 'kmbk-license-engine' ); ?></option>
							<?php foreach ( $all_cats as $cat ) : ?>
								<option value="<?php echo esc_attr( (string) $cat->id ); ?>" <?php selected( $filter_cat_id, (int) $cat->id ); ?>>
									<?php echo esc_html( $cat->name ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php if ( null !== $filter_cat_id ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products' ) ); ?>" class="button button-secondary"><?php esc_html_e( 'Reset', 'kmbk-license-engine' ); ?></a>
						<?php endif; ?>
					</form>
				<?php endif; ?>
			</div>

			<?php
			/**
			 * Allow Pro add-on to render panels above the Products table (e.g. WooCommerce importer drawer).
			 *
			 * @param array<int, object> $items Existing License Engine products.
			 */
			do_action( 'kmbk_license_engine_products_before_table', $items );
			?>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Product', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Slug / Type', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Category', 'kmbk-license-engine' ); ?></th>
						<?php do_action( 'kmbk_license_engine_products_table_header_extra' ); ?>
						<th><?php esc_html_e( 'Defaults', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'kmbk-license-engine' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $items ) ) : ?>
						<tr><td colspan="<?php echo $has_rel ? '7' : '5'; ?>"><?php esc_html_e( 'No products found. Add your first plugin, theme, app, or bundle!', 'kmbk-license-engine' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $items as $p ) : ?>
							<?php $cat = isset( $cat_map[ (int) $p->category_id ] ) ? $cat_map[ (int) $p->category_id ] : null; ?>
							<?php $type_obj = $all_types[ (string) $p->product_type ] ?? null; ?>
							<tr>
								<td>
									<strong><?php echo esc_html( $p->name ); ?></strong>
									<?php if ( 'bundle' === ( $p->behavior_mode ?? $p->product_type ) && ! empty( $p->bundle_products ) ) : ?>
										<div class="kmbkle-muted" style="font-size:11px;margin-top:2px;">
											<?php esc_html_e( 'Unlocks:', 'kmbk-license-engine' ); ?> <code><?php echo esc_html( implode( ', ', $p->bundle_products ) ); ?></code>
										</div>
									<?php endif; ?>
								</td>
								<td>
									<code><?php echo esc_html( $p->slug ); ?></code><br />
									<span class="kmbkle-badge"><?php echo esc_html( $type_obj ? $type_obj->name : strtoupper( (string) $p->product_type ) ); ?></span>
									<?php if ( (int) $p->trial_days > 0 ) : ?>
										<span class="kmbkle-badge kmbkle-badge--warn"><?php echo esc_html( $p->trial_days . 'd trial' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( $cat ) : ?>
										<span class="kmbkle-badge" style="background:<?php echo esc_attr( $cat->color ); ?>1a;color:<?php echo esc_attr( $cat->color ); ?>;border:1px solid <?php echo esc_attr( $cat->color ); ?>40;">
											<?php echo esc_html( $cat->name ); ?>
										</span>
									<?php else : ?>
										<span class="kmbkle-muted">&mdash;</span>
									<?php endif; ?>
								</td>
								<?php do_action( 'kmbk_license_engine_products_table_cell_extra', $p ); ?>
								<td>
									<?php
									echo esc_html(
										strtoupper( $p->default_tier ) . ' • '
										. ( $p->default_max_sites > 0 ? $p->default_max_sites . ' site(s)' : 'Unlimited' ) . ' • '
										. ( $p->default_validity_days > 0 ? $p->default_validity_days . 'd' : 'Lifetime' )
									);
									?>
								</td>
								<td>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&action=edit&product_id=' . $p->id ) ); ?>"><?php echo $has_rel ? esc_html__( 'Edit / Release', 'kmbk-license-engine' ) : esc_html__( 'Edit', 'kmbk-license-engine' ); ?></a> |
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&action=edit&product_id=' . $p->id ) . '#kmbkle-sdk-generator' ); ?>"><?php esc_html_e( 'Generate SDK', 'kmbk-license-engine' ); ?></a> |
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-products&action=delete&product_id=' . $p->id ), 'kmbkle_delete_product_' . $p->id ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this product?', 'kmbk-license-engine' ) ); ?>');" style="color:#b91c1c;"><?php esc_html_e( 'Delete', 'kmbk-license-engine' ); ?></a>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the Product Categories management view.
	 *
	 * @param array<int, object>    $all_cats  All categories.
	 * @param array<string, object> $all_types All product types.
	 */
	private function render_categories_view( array $all_cats, array $all_types = array() ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit_id  = absint( $_GET['edit_category'] ?? 0 );
		$editing  = $edit_id > 0 ? $this->categories->find( $edit_id ) : null;
		$counts   = $this->categories->product_counts();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg      = sanitize_key( (string) wp_unslash( $_GET['kmbkle_msg'] ?? '' ) );
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php
			AdminMenu::render_header(
				__( 'Product Categories', 'kmbk-license-engine' ),
				__( 'Organize your plugins, themes, apps, and bundles into color-coded categories.', 'kmbk-license-engine' )
			);
			?>

			<div class="kmbkle-segmented-wrap">
				<nav class="kmbkle-tabs kmbkle-segmented" aria-label="<?php esc_attr_e( 'Products Views', 'kmbk-license-engine' ); ?>">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products' ) ); ?>" class="kmbkle-tab">
						<?php esc_html_e( 'Products', 'kmbk-license-engine' ); ?>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=categories' ) ); ?>" class="kmbkle-tab is-active">
						<?php
						/* translators: %d: number of categories */
						printf( esc_html__( 'Categories (%d)', 'kmbk-license-engine' ), count( $all_cats ) );
						?>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=types' ) ); ?>" class="kmbkle-tab">
						<?php
						/* translators: %d: number of product types */
						printf( esc_html__( 'Product Types (%d)', 'kmbk-license-engine' ), count( $all_types ) );
						?>
					</a>
				</nav>
			</div>

			<?php if ( 'cat_saved' === $msg ) : ?>
				<div class="kmbkle-toast kmbkle-toast--success" role="status"><?php esc_html_e( 'Category saved.', 'kmbk-license-engine' ); ?></div>
			<?php elseif ( 'cat_deleted' === $msg ) : ?>
				<div class="kmbkle-toast kmbkle-toast--success" role="status"><?php esc_html_e( 'Category deleted.', 'kmbk-license-engine' ); ?></div>
			<?php elseif ( 'cat_error' === $msg ) : ?>
				<div class="kmbkle-toast kmbkle-toast--warning" role="status"><?php esc_html_e( 'Could not save category. Please ensure a valid name is provided.', 'kmbk-license-engine' ); ?></div>
			<?php endif; ?>

			<div class="kmbkle-settings-grid">
				<section class="kmbkle-card">
					<div class="kmbkle-card-head">
						<span class="kmbkle-card-icon" aria-hidden="true">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"></path><line x1="7" y1="7" x2="7.01" y2="7"></line></svg>
						</span>
						<div>
							<h2><?php echo $editing ? esc_html__( 'Edit Category', 'kmbk-license-engine' ) : esc_html__( 'Add New Category', 'kmbk-license-engine' ); ?></h2>
							<p class="kmbkle-card-desc"><?php esc_html_e( 'Group related products for easier filtering and organization.', 'kmbk-license-engine' ); ?></p>
						</div>
					</div>

					<form method="post">
						<?php wp_nonce_field( 'kmbkle_save_category', 'kmbkle_save_category_nonce' ); ?>
						<input type="hidden" name="category_id" value="<?php echo esc_attr( (string) ( $editing ? $editing->id : 0 ) ); ?>" />

						<div class="kmbkle-field">
							<label for="kmbkle_cat_name"><?php esc_html_e( 'Category Name', 'kmbk-license-engine' ); ?> *</label>
							<input type="text" id="kmbkle_cat_name" name="cat_name" value="<?php echo esc_attr( $editing ? $editing->name : '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. WordPress Plugins', 'kmbk-license-engine' ); ?>" required />
						</div>

						<div class="kmbkle-field-row">
							<div class="kmbkle-field">
								<label for="kmbkle_cat_slug"><?php esc_html_e( 'Slug', 'kmbk-license-engine' ); ?></label>
								<input type="text" id="kmbkle_cat_slug" name="cat_slug" value="<?php echo esc_attr( $editing ? $editing->slug : '' ); ?>" placeholder="<?php esc_attr_e( 'auto-generated', 'kmbk-license-engine' ); ?>" />
							</div>
							<div class="kmbkle-field">
								<label for="kmbkle_cat_color"><?php esc_html_e( 'Badge Color', 'kmbk-license-engine' ); ?></label>
								<input type="color" id="kmbkle_cat_color" name="cat_color" value="<?php echo esc_attr( $editing ? $editing->color : '#4f46e5' ); ?>" style="height:38px;padding:2px 4px;width:100%;" />
							</div>
							<div class="kmbkle-field">
								<label for="kmbkle_cat_sort"><?php esc_html_e( 'Sort Order', 'kmbk-license-engine' ); ?></label>
								<input type="number" id="kmbkle_cat_sort" name="cat_sort_order" value="<?php echo esc_attr( (string) ( $editing ? $editing->sort_order : 0 ) ); ?>" />
							</div>
						</div>

						<div class="kmbkle-field">
							<label for="kmbkle_cat_desc"><?php esc_html_e( 'Description', 'kmbk-license-engine' ); ?></label>
							<textarea id="kmbkle_cat_desc" name="cat_description" rows="2" placeholder="<?php esc_attr_e( 'Optional description...', 'kmbk-license-engine' ); ?>"><?php echo esc_textarea( $editing ? $editing->description : '' ); ?></textarea>
						</div>

						<div class="kmbkle-card-actions" style="display:flex;gap:8px;align-items:center;">
							<button type="submit" class="kmbkle-btn kmbkle-btn-primary">
								<?php echo $editing ? esc_html__( 'Update Category', 'kmbk-license-engine' ) : esc_html__( 'Create Category', 'kmbk-license-engine' ); ?>
							</button>
							<?php if ( $editing ) : ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=categories' ) ); ?>" class="kmbkle-btn kmbkle-btn-outline"><?php esc_html_e( 'Cancel', 'kmbk-license-engine' ); ?></a>
							<?php endif; ?>
						</div>
					</form>
				</section>

				<section class="kmbkle-card">
					<div class="kmbkle-card-head">
						<span class="kmbkle-card-icon" aria-hidden="true">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line></svg>
						</span>
						<div>
							<h2><?php esc_html_e( 'Existing Categories', 'kmbk-license-engine' ); ?></h2>
							<p class="kmbkle-card-desc"><?php esc_html_e( 'Deleting a category unassigns its products without deleting any products or licenses.', 'kmbk-license-engine' ); ?></p>
						</div>
					</div>

					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Category', 'kmbk-license-engine' ); ?></th>
								<th><?php esc_html_e( 'Slug', 'kmbk-license-engine' ); ?></th>
								<th style="width:80px;"><?php esc_html_e( 'Products', 'kmbk-license-engine' ); ?></th>
								<th style="width:120px;"><?php esc_html_e( 'Actions', 'kmbk-license-engine' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $all_cats ) ) : ?>
								<tr><td colspan="4"><?php esc_html_e( 'No categories yet. Create your first category on the left.', 'kmbk-license-engine' ); ?></td></tr>
							<?php else : ?>
								<?php foreach ( $all_cats as $cat ) : ?>
									<?php $cnt = (int) ( $counts[ (int) $cat->id ] ?? 0 ); ?>
									<tr>
										<td>
											<span class="kmbkle-badge" style="background:<?php echo esc_attr( $cat->color ); ?>1a;color:<?php echo esc_attr( $cat->color ); ?>;border:1px solid <?php echo esc_attr( $cat->color ); ?>40;">
												<?php echo esc_html( $cat->name ); ?>
											</span>
											<?php if ( '' !== $cat->description ) : ?>
												<div class="kmbkle-muted" style="font-size:11px;margin-top:3px;"><?php echo esc_html( $cat->description ); ?></div>
											<?php endif; ?>
										</td>
										<td><code><?php echo esc_html( $cat->slug ); ?></code></td>
										<td>
											<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&category_id=' . $cat->id ) ); ?>">
												<?php echo esc_html( (string) $cnt ); ?>
											</a>
										</td>
										<td>
											<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=categories&edit_category=' . $cat->id ) ); ?>"><?php esc_html_e( 'Edit', 'kmbk-license-engine' ); ?></a> |
											<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-products&action=delete_category&category_id=' . $cat->id ), 'kmbkle_delete_category_' . $cat->id ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this category? Products in it will become uncategorized.', 'kmbk-license-engine' ) ); ?>');" style="color:#b91c1c;"><?php esc_html_e( 'Delete', 'kmbk-license-engine' ); ?></a>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</section>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Product Types management view.
	 *
	 * @param array<int, object>    $all_cats  All categories.
	 * @param array<string, object> $all_types All product types.
	 */
	private function render_types_view( array $all_cats, array $all_types ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit_slug = sanitize_key( (string) wp_unslash( $_GET['edit_type'] ?? '' ) );
		$editing   = '' !== $edit_slug ? $this->product_types->find( $edit_slug ) : null;
		$counts    = $this->product_types->product_counts();
		$modes     = ProductTypeRepository::behavior_mode_labels();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg       = sanitize_key( (string) wp_unslash( $_GET['kmbkle_msg'] ?? '' ) );
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php
			AdminMenu::render_header(
				__( 'Product Types', 'kmbk-license-engine' ),
				__( 'Add or customize product types (e.g. Minecraft Plugin, Desktop App) and map each to its licensing behavior.', 'kmbk-license-engine' )
			);
			?>

			<div class="kmbkle-segmented-wrap">
				<nav class="kmbkle-tabs kmbkle-segmented" aria-label="<?php esc_attr_e( 'Products Views', 'kmbk-license-engine' ); ?>">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products' ) ); ?>" class="kmbkle-tab">
						<?php esc_html_e( 'Products', 'kmbk-license-engine' ); ?>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=categories' ) ); ?>" class="kmbkle-tab">
						<?php
						/* translators: %d: number of categories */
						printf( esc_html__( 'Categories (%d)', 'kmbk-license-engine' ), count( $all_cats ) );
						?>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=types' ) ); ?>" class="kmbkle-tab is-active">
						<?php
						/* translators: %d: number of product types */
						printf( esc_html__( 'Product Types (%d)', 'kmbk-license-engine' ), count( $all_types ) );
						?>
					</a>
				</nav>
			</div>

			<?php if ( 'type_saved' === $msg ) : ?>
				<div class="kmbkle-toast kmbkle-toast--success" role="status"><?php esc_html_e( 'Product type saved.', 'kmbk-license-engine' ); ?></div>
			<?php elseif ( 'type_deleted' === $msg ) : ?>
				<div class="kmbkle-toast kmbkle-toast--success" role="status"><?php esc_html_e( 'Product type deleted.', 'kmbk-license-engine' ); ?></div>
			<?php elseif ( 'type_error' === $msg ) : ?>
				<div class="kmbkle-toast kmbkle-toast--warning" role="status"><?php esc_html_e( 'Could not update product type.', 'kmbk-license-engine' ); ?></div>
			<?php endif; ?>

			<div class="kmbkle-settings-grid">
				<section class="kmbkle-card">
					<div class="kmbkle-card-head">
						<span class="kmbkle-card-icon" aria-hidden="true">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>
						</span>
						<div>
							<h2><?php echo $editing ? esc_html__( 'Edit Product Type', 'kmbk-license-engine' ) : esc_html__( 'Add Product Type', 'kmbk-license-engine' ); ?></h2>
							<p class="kmbkle-card-desc"><?php esc_html_e( 'Map non-WordPress types (like Minecraft Plugin or Desktop App) to Standard App behavior.', 'kmbk-license-engine' ); ?></p>
						</div>
					</div>

					<form method="post">
						<?php wp_nonce_field( 'kmbkle_save_type', 'kmbkle_save_type_nonce' ); ?>
						<input type="hidden" name="original_slug" value="<?php echo esc_attr( $editing ? $editing->slug : '' ); ?>" />

						<div class="kmbkle-field">
							<label for="kmbkle_type_name"><?php esc_html_e( 'Type Name', 'kmbk-license-engine' ); ?> <span class="kmbkle-required">*</span></label>
							<input type="text" id="kmbkle_type_name" name="type_name" value="<?php echo esc_attr( $editing ? $editing->name : '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. Minecraft Plugin', 'kmbk-license-engine' ); ?>" required />
						</div>

						<div class="kmbkle-field">
							<label for="kmbkle_type_slug"><?php esc_html_e( 'Slug', 'kmbk-license-engine' ); ?></label>
							<input type="text" id="kmbkle_type_slug" name="type_slug" value="<?php echo esc_attr( $editing ? $editing->slug : '' ); ?>" placeholder="<?php esc_attr_e( 'auto-generated (e.g. minecraft_plugin)', 'kmbk-license-engine' ); ?>" <?php echo ( $editing && ! empty( $editing->is_system ) ) ? 'readonly' : ''; ?> />
						</div>

						<div class="kmbkle-field">
							<label for="kmbkle_behavior_mode"><?php esc_html_e( 'Behavior Mode', 'kmbk-license-engine' ); ?></label>
							<select id="kmbkle_behavior_mode" name="behavior_mode">
								<?php $sel_mode = $editing ? (string) $editing->behavior_mode : 'standard_app'; ?>
								<?php foreach ( $modes as $m_key => $m_label ) : ?>
									<option value="<?php echo esc_attr( $m_key ); ?>" <?php selected( $sel_mode, $m_key ); ?>>
										<?php echo esc_html( $m_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</div>

						<div class="kmbkle-card-actions" style="display:flex;gap:8px;align-items:center;">
							<button type="submit" class="kmbkle-btn kmbkle-btn-primary">
								<?php echo $editing ? esc_html__( 'Update Product Type', 'kmbk-license-engine' ) : esc_html__( 'Add Product Type', 'kmbk-license-engine' ); ?>
							</button>
							<?php if ( $editing ) : ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=types' ) ); ?>" class="kmbkle-btn kmbkle-btn-outline"><?php esc_html_e( 'Cancel', 'kmbk-license-engine' ); ?></a>
							<?php endif; ?>
						</div>
					</form>
				</section>

				<section class="kmbkle-card">
					<div class="kmbkle-card-head">
						<span class="kmbkle-card-icon" aria-hidden="true">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line></svg>
						</span>
						<div>
							<h2><?php esc_html_e( 'Configured Product Types', 'kmbk-license-engine' ); ?></h2>
							<p class="kmbkle-card-desc"><?php esc_html_e( 'Deleting a type reassigns its products to Standard App without deleting any products.', 'kmbk-license-engine' ); ?></p>
						</div>
					</div>

					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Type', 'kmbk-license-engine' ); ?></th>
								<th><?php esc_html_e( 'Behavior Mode', 'kmbk-license-engine' ); ?></th>
								<th style="width:80px;"><?php esc_html_e( 'Products', 'kmbk-license-engine' ); ?></th>
								<th style="width:120px;"><?php esc_html_e( 'Actions', 'kmbk-license-engine' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $all_types as $t ) : ?>
								<?php $cnt = (int) ( $counts[ $t->slug ] ?? 0 ); ?>
								<tr>
									<td>
										<strong><?php echo esc_html( $t->name ); ?></strong><br />
										<code><?php echo esc_html( $t->slug ); ?></code>
									</td>
									<td><span class="kmbkle-badge"><?php echo esc_html( (string) $t->behavior_mode ); ?></span></td>
									<td><?php echo esc_html( (string) $cnt ); ?></td>
									<td>
										<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=types&edit_type=' . $t->slug ) ); ?>"><?php esc_html_e( 'Edit', 'kmbk-license-engine' ); ?></a>
										<?php if ( empty( $t->is_system ) ) : ?>
											| <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-products&action=delete_type&type_slug=' . $t->slug ), 'kmbkle_delete_type_' . $t->slug ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this product type?', 'kmbk-license-engine' ) ); ?>');" style="color:#fb7185;"><?php esc_html_e( 'Delete', 'kmbk-license-engine' ); ?></a>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</section>
			</div>
		</div>
		<?php
	}

	private function render_form( ?object $p ): void {
		$default_prefix = strtoupper( (string) kmbk_license_engine()->get_setting( 'key_prefix', 'KMBK' ) ) ?: 'KMBK';
		$pub_key        = CryptoSigner::get_public_key();
		$ptype          = $p ? (string) $p->product_type : 'plugin';
		$all_cats       = $this->categories->all();
		$all_types      = $this->product_types->all();
		$selected_cat   = $p ? (int) $p->category_id : 0;
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php AdminMenu::render_header( $p ? __( 'Edit Product', 'kmbk-license-engine' ) : __( 'Add New Product', 'kmbk-license-engine' ) ); ?>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products' ) ); ?>">&larr; <?php esc_html_e( 'Back to Products', 'kmbk-license-engine' ); ?></a></p>

			<form method="post" enctype="multipart/form-data" class="kmbkle-panel">
				<?php wp_nonce_field( 'kmbkle_save_product', 'kmbkle_save_product_nonce' ); ?>
				<input type="hidden" name="product_id" value="<?php echo esc_attr( (string) ( $p ? $p->id : 0 ) ); ?>" />

				<table class="form-table">
					<tr>
						<th><label for="kmbkle_name"><?php esc_html_e( 'Product Name', 'kmbk-license-engine' ); ?> <span class="kmbkle-required">*</span></label></th>
						<td><input type="text" id="kmbkle_name" name="name" class="regular-text" value="<?php echo esc_attr( $p ? $p->name : '' ); ?>" placeholder="<?php esc_attr_e( 'My Plugin Pro', 'kmbk-license-engine' ); ?>" required /></td>
					</tr>
					<tr>
						<th><label for="kmbkle_category_id"><?php esc_html_e( 'Category', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<select id="kmbkle_category_id" name="category_id" class="regular-text">
								<option value="0"><?php esc_html_e( '— Uncategorized —', 'kmbk-license-engine' ); ?></option>
								<?php foreach ( $all_cats as $cat ) : ?>
									<option value="<?php echo esc_attr( (string) $cat->id ); ?>" <?php selected( $selected_cat, (int) $cat->id ); ?>>
										<?php echo esc_html( $cat->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=categories' ) ); ?>" style="margin-left:8px;"><?php esc_html_e( 'Manage Categories', 'kmbk-license-engine' ); ?> &rarr;</a>
						</td>
					</tr>
					<tr>
						<th><label for="kmbkle_slug"><?php esc_html_e( 'Product Slug & Type', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<input type="text" id="kmbkle_slug" name="slug" class="regular-text" value="<?php echo esc_attr( $p ? $p->slug : '' ); ?>" placeholder="my-plugin-pro" />
							<select id="kmbkle_product_type" name="product_type" style="margin-left:8px;">
								<?php foreach ( $all_types as $t ) : ?>
									<option value="<?php echo esc_attr( $t->slug ); ?>" data-behavior="<?php echo esc_attr( $t->behavior_mode ); ?>" <?php selected( $ptype, $t->slug ); ?>>
										<?php echo esc_html( $t->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&view=types' ) ); ?>" style="margin-left:8px;"><?php esc_html_e( 'Manage Types', 'kmbk-license-engine' ); ?> &rarr;</a>
							<p class="description"><?php esc_html_e( 'Slug must match the product slug passed to KMBKLicenseEngineClient.', 'kmbk-license-engine' ); ?></p>
						</td>
					</tr>
					<script>
					(function(){
						var sel = document.getElementById('kmbkle_product_type');
						if (!sel) return;
						function syncTypeRows() {
							var opt = sel.options[sel.selectedIndex];
							var mode = opt ? (opt.getAttribute('data-behavior') || 'standard_app') : 'standard_app';
							var isWp = (mode === 'wp_plugin' || mode === 'wp_theme');
							document.querySelectorAll('.kmbkle-wp-only-row').forEach(function(row){
								row.style.display = isWp ? '' : 'none';
							});
						}
						sel.addEventListener('change', syncTypeRows);
						syncTypeRows();
					})();
					</script>
					<tr>
						<th><label for="kmbkle_bundle_products"><?php esc_html_e( 'Bundle / All-Access Covered Slugs', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<input type="text" id="kmbkle_bundle_products" name="bundle_products" class="large-text" value="<?php echo esc_attr( $p ? implode( ', ', $p->bundle_products ) : '' ); ?>" placeholder="my-plugin-a, my-plugin-b (or * for all products)" />
							<p class="description"><?php esc_html_e( 'Optional. Comma-separated product slugs that keys for this product can also activate (use * for an All-Access Pass).', 'kmbk-license-engine' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="kmbkle_prefix"><?php esc_html_e( 'License Key Prefix & Format', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<input type="text" id="kmbkle_prefix" name="key_prefix" value="<?php echo esc_attr( $p ? $p->key_prefix : $default_prefix ); ?>" style="width:110px;text-transform:uppercase;" maxlength="12" placeholder="KMBK" />
							<input type="text" name="key_format" value="<?php echo esc_attr( $p ? $p->key_format : '' ); ?>" style="width:280px;margin-left:8px;font-family:monospace;" placeholder="{PREFIX}-XXXX-XXXX-XXXX-XXXX" />
							<p class="description"><?php esc_html_e( 'Optional custom format: {PREFIX} = prefix, X = alphanumeric, A = letter, 9 = digit.', 'kmbk-license-engine' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="kmbkle_tier"><?php esc_html_e( 'Default Tier, Seats, Validity & Trials', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<input type="text" id="kmbkle_tier" name="default_tier" value="<?php echo esc_attr( $p ? $p->default_tier : 'pro' ); ?>" style="width:110px;" placeholder="pro" />
							<label style="margin-left:10px;"><?php esc_html_e( 'Max Sites (0 = ∞):', 'kmbk-license-engine' ); ?>
								<input type="number" name="default_max_sites" min="0" value="<?php echo esc_attr( (string) ( $p ? $p->default_max_sites : 1 ) ); ?>" style="width:72px;" />
							</label>
							<label style="margin-left:10px;"><?php esc_html_e( 'Days (0 = lifetime):', 'kmbk-license-engine' ); ?>
								<input type="number" name="default_validity_days" min="0" value="<?php echo esc_attr( (string) ( $p ? $p->default_validity_days : 365 ) ); ?>" style="width:80px;" />
							</label>
							<label style="margin-left:10px;"><?php esc_html_e( 'Free Trial Days (0 = off):', 'kmbk-license-engine' ); ?>
								<input type="number" name="trial_days" min="0" value="<?php echo esc_attr( (string) ( $p ? $p->trial_days : 0 ) ); ?>" style="width:72px;" />
							</label>
						</td>
					</tr>
					<tr>
						<th><label for="kmbkle_entitlements"><?php esc_html_e( 'Feature Flags (Entitlements)', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<input type="text" id="kmbkle_entitlements" name="entitlements" class="large-text" value="<?php echo esc_attr( $p ? implode( ', ', $p->entitlements ) : 'pro' ); ?>" placeholder="pro, analytics, webhooks, priority_support" />
							<p class="description"><?php esc_html_e( 'Comma-separated feature keys returned by /verify so your plugin or app can toggle Pro features cleanly.', 'kmbk-license-engine' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Renewal & Upgrade Checkout URLs', 'kmbk-license-engine' ); ?></th>
						<td>
							<input type="url" name="renewal_url" class="regular-text" value="<?php echo esc_attr( $p ? $p->renewal_url : '' ); ?>" placeholder="https://yoursite.com/checkout/?renew=1" />
							<input type="url" name="upgrade_url" class="regular-text" style="margin-left:8px;" value="<?php echo esc_attr( $p ? $p->upgrade_url : '' ); ?>" placeholder="https://yoursite.com/pricing/" />
							<p class="description"><?php esc_html_e( 'Shown in expiry reminder emails, Customer Portal buttons, and API responses (license_key is appended automatically).', 'kmbk-license-engine' ); ?></p>
						</td>
					</tr>
					<?php
					/**
					 * Allow KMBK License Server Pro to render protected .zip Release, History, Compatibility,
					 * Icons/Banners, GitHub Sync, and WooCommerce Variation / Stripe Tier Mapping fields.
					 *
					 * @param object|null $p Product object when editing, or null for new product.
					 */
					do_action( 'kmbk_license_engine_product_form_fields', $p );
					?>
				</table>

				<?php submit_button( $p ? __( 'Save Product', 'kmbk-license-engine' ) : __( 'Create Product', 'kmbk-license-engine' ) ); ?>
			</form>

			<?php if ( $p ) : ?>
				<?php
				$sdk_namespace    = SdkGenerator::derive_namespace( (string) $p->slug );
				$sdk_folder       = 'kmbk-sdk-' . sanitize_title( (string) $p->slug );
				$fallback_ver     = ! empty( $p->latest_version ) ? (string) $p->latest_version : '1.0.0';
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flash notice.
				$sdk_msg          = sanitize_key( (string) wp_unslash( $_GET['kmbkle_msg'] ?? '' ) );
				$sdk_err          = 'sdk_error' === $sdk_msg ? (string) get_transient( 'kmbkle_sdk_err_' . get_current_user_id() ) : '';
				if ( '' !== $sdk_err ) {
					delete_transient( 'kmbkle_sdk_err_' . get_current_user_id() );
				}
				?>
				<div id="kmbkle-sdk-generator" class="kmbkle-panel" style="margin-top:20px;">
					<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
						<div>
							<h2 style="margin:0;"><?php esc_html_e( 'Unified Per-Product SDK (.zip) Generator', 'kmbk-license-engine' ); ?></h2>
							<p class="description" style="margin:4px 0 0;">
								<?php esc_html_e( 'Generates a pre-configured, uniquely namespaced SDK archive with automatic plugin version detection — zero class collisions across plugins.', 'kmbk-license-engine' ); ?>
							</p>
						</div>
						<div style="display:flex;gap:8px;flex-wrap:wrap;">
							<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => 'kmbk-license-engine-products', 'kmbkle_download_sdk' => 'wp' ), admin_url( 'admin.php' ) ), 'kmbkle_download_sdk' ) ); ?>" class="button button-secondary">
								<?php esc_html_e( 'Raw WP SDK (.php)', 'kmbk-license-engine' ); ?>
							</a>
							<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => 'kmbk-license-engine-products', 'kmbkle_download_sdk' => 'standalone' ), admin_url( 'admin.php' ) ), 'kmbkle_download_sdk' ) ); ?>" class="button button-secondary">
								<?php esc_html_e( 'Standalone PHP SDK', 'kmbk-license-engine' ); ?>
							</a>
						</div>
					</div>

					<?php if ( '' !== $sdk_err ) : ?>
						<div class="notice notice-error inline" style="margin:10px 0;"><p><?php echo esc_html( $sdk_err ); ?></p></div>
					<?php endif; ?>

					<form method="post" onsubmit="if (!this.sdk_include_license.checked && !this.sdk_include_telemetry.checked) { alert('<?php echo esc_js( __( 'Please select at least one SDK module.', 'kmbk-license-engine' ) ); ?>'); return false; }">
						<?php wp_nonce_field( 'kmbkle_generate_sdk_' . $p->id, 'kmbkle_sdk_gen_nonce' ); ?>
						<input type="hidden" name="sdk_product_id" value="<?php echo esc_attr( (string) $p->id ); ?>" />

						<table class="form-table" style="margin-top:0;">
							<tr>
								<th><?php esc_html_e( 'Auto-Configured Metadata', 'kmbk-license-engine' ); ?></th>
								<td>
									<p style="margin:0 0 4px;">
										<strong><?php esc_html_e( 'Namespace:', 'kmbk-license-engine' ); ?></strong> <code><?php echo esc_html( $sdk_namespace ); ?></code>
										&middot; <strong><?php esc_html_e( 'Product:', 'kmbk-license-engine' ); ?></strong> <code><?php echo esc_html( $p->slug ); ?></code>
										&middot; <strong><?php esc_html_e( 'Version:', 'kmbk-license-engine' ); ?></strong> <code>get_file_data()</code> <span class="description">(<?php echo esc_html( sprintf( /* translators: %s: fallback version */ __( 'fallback: %s', 'kmbk-license-engine' ), $fallback_ver ) ); ?>)</span>
									</p>
									<p class="description" style="margin:0;">
										<strong><?php esc_html_e( 'API Base:', 'kmbk-license-engine' ); ?></strong> <code><?php echo esc_html( rest_url( 'kmbk-license-engine/v1/' ) ); ?></code>
									</p>
								</td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Select SDK Modules', 'kmbk-license-engine' ); ?></th>
								<td>
									<fieldset>
										<label style="display:block;margin-bottom:6px;">
											<input type="checkbox" name="sdk_include_license" value="1" checked />
											<strong><?php esc_html_e( 'License Manager & Auto-Updater', 'kmbk-license-engine' ); ?></strong>
											<span class="description">— <?php esc_html_e( 'For Pro / self-hosted plugins (activation, verification, Ed25519 signature check & WP auto-updates).', 'kmbk-license-engine' ); ?></span>
										</label>
										<label style="display:block;">
											<input type="checkbox" name="sdk_include_telemetry" value="1" checked />
											<strong><?php esc_html_e( 'Opt-In Telemetry Client', 'kmbk-license-engine' ); ?></strong>
											<span class="description">— <?php esc_html_e( 'For Free or Pro plugins (strictly opt-in, WordPress.org compliant, zero PII).', 'kmbk-license-engine' ); ?></span>
										</label>
									</fieldset>
								</td>
							</tr>
						</table>

						<p style="margin:10px 0 14px;">
							<button type="submit" class="button button-primary">
								<?php echo esc_html( sprintf( /* translators: %s: zip filename */ __( 'Download Namespaced SDK (%s.zip)', 'kmbk-license-engine' ), $sdk_folder ) ); ?>
							</button>
						</p>
					</form>

					<p class="description" style="margin-bottom:6px;"><strong><?php esc_html_e( '1-Line Integration (after extracting into your plugin):', 'kmbk-license-engine' ); ?></strong></p>
					<pre class="kmbkle-code-block"><?php echo esc_html( "require_once __DIR__ . '/includes/" . $sdk_folder . "/kmbk-sdk-init.php';\n\$kmbk_sdk = \\" . $sdk_namespace . "\\init( __FILE__ );\n\n// Gate Pro features (when License Manager is included):\nif ( isset( \$kmbk_sdk['license'] ) && \$kmbk_sdk['license']->is_pro() ) {\n\t// Load Pro modules\n}" ); ?></pre>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
