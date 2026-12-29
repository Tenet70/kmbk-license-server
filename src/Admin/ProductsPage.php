<?php
/**
 * Admin CRUD Page for Licensed Software Products (Plugins, Themes, Apps & Bundles) & SDK Snippets.
 *
 * @package KMBKLicenseEngine\Admin
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Admin;

use KMBKLicenseEngine\Database\ProductRepository;
use KMBKLicenseEngine\Sdk\SdkGenerator;
use KMBKLicenseEngine\Security\CryptoSigner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ProductsPage {

	private ProductRepository $products;

	public function __construct( ProductRepository $products ) {
		$this->products = $products;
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

		if ( 'new' === $action || ( 'edit' === $action && $pid > 0 ) ) {
			$this->render_form( $pid > 0 ? $this->products->find( $pid ) : null );
			return;
		}

		$items   = $this->products->all();
		$has_rel = kmbk_license_engine()->has_feature( 'releases' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = sanitize_key( (string) wp_unslash( $_GET['kmbkle_msg'] ?? '' ) );
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php
			AdminMenu::render_header(
				$has_rel ? __( 'Products & Releases', 'kmbk-license-engine' ) : __( 'Products', 'kmbk-license-engine' ),
				$has_rel
					? __( 'Define plugins, themes, apps, or all-access bundles, map WooCommerce variations, and publish protected .zip releases.', 'kmbk-license-engine' )
					: __( 'Define your software products, bundles, key formats, trials, and feature flags.', 'kmbk-license-engine' )
			);
			?>

			<?php if ( 'saved' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Product saved.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'deleted' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Product deleted.', 'kmbk-license-engine' ); ?></p></div>
			<?php endif; ?>

			<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:12px 0;">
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
						<?php do_action( 'kmbk_license_engine_products_table_header_extra' ); ?>
						<th><?php esc_html_e( 'Defaults', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'kmbk-license-engine' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $items ) ) : ?>
						<tr><td colspan="<?php echo $has_rel ? '6' : '4'; ?>"><?php esc_html_e( 'No products yet. Add your first plugin, theme, app, or bundle!', 'kmbk-license-engine' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $items as $p ) : ?>
							<tr>
								<td>
									<strong><?php echo esc_html( $p->name ); ?></strong>
									<?php if ( 'bundle' === $p->product_type && ! empty( $p->bundle_products ) ) : ?>
										<div style="font-size:11px;color:#475569;margin-top:2px;">
											<?php esc_html_e( 'Unlocks:', 'kmbk-license-engine' ); ?> <code><?php echo esc_html( implode( ', ', $p->bundle_products ) ); ?></code>
										</div>
									<?php endif; ?>
								</td>
								<td>
									<code><?php echo esc_html( $p->slug ); ?></code><br />
									<span class="kmbkle-badge"><?php echo esc_html( strtoupper( (string) $p->product_type ) ); ?></span>
									<?php if ( (int) $p->trial_days > 0 ) : ?>
										<span class="kmbkle-badge kmbkle-badge--warn"><?php echo esc_html( $p->trial_days . 'd trial' ); ?></span>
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

	private function render_form( ?object $p ): void {
		$default_prefix = strtoupper( (string) kmbk_license_engine()->get_setting( 'key_prefix', 'KMBK' ) ) ?: 'KMBK';
		$pub_key        = CryptoSigner::get_public_key();
		$ptype          = $p ? (string) $p->product_type : 'plugin';
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php AdminMenu::render_header( $p ? __( 'Edit Product', 'kmbk-license-engine' ) : __( 'Add New Product', 'kmbk-license-engine' ) ); ?>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products' ) ); ?>">&larr; <?php esc_html_e( 'Back to Products', 'kmbk-license-engine' ); ?></a></p>

			<form method="post" enctype="multipart/form-data" class="kmbkle-panel">
				<?php wp_nonce_field( 'kmbkle_save_product', 'kmbkle_save_product_nonce' ); ?>
				<input type="hidden" name="product_id" value="<?php echo esc_attr( (string) ( $p ? $p->id : 0 ) ); ?>" />

				<table class="form-table">
					<tr>
						<th><label for="kmbkle_name"><?php esc_html_e( 'Product Name', 'kmbk-license-engine' ); ?> *</label></th>
						<td><input type="text" id="kmbkle_name" name="name" class="regular-text" value="<?php echo esc_attr( $p ? $p->name : '' ); ?>" placeholder="<?php esc_attr_e( 'My Plugin Pro', 'kmbk-license-engine' ); ?>" required /></td>
					</tr>
					<tr>
						<th><label for="kmbkle_slug"><?php esc_html_e( 'Product Slug & Type', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<input type="text" id="kmbkle_slug" name="slug" class="regular-text" value="<?php echo esc_attr( $p ? $p->slug : '' ); ?>" placeholder="my-plugin-pro" />
							<select name="product_type" style="margin-left:8px;">
								<option value="plugin" <?php selected( $ptype, 'plugin' ); ?>><?php esc_html_e( 'WordPress Plugin', 'kmbk-license-engine' ); ?></option>
								<option value="theme" <?php selected( $ptype, 'theme' ); ?>><?php esc_html_e( 'WordPress Theme', 'kmbk-license-engine' ); ?></option>
								<option value="app" <?php selected( $ptype, 'app' ); ?>><?php esc_html_e( 'PHP / SaaS App', 'kmbk-license-engine' ); ?></option>
								<option value="bundle" <?php selected( $ptype, 'bundle' ); ?>><?php esc_html_e( 'Product Bundle / All-Access Pass', 'kmbk-license-engine' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Slug must match the product slug passed to KMBKLicenseEngineClient.', 'kmbk-license-engine' ); ?></p>
						</td>
					</tr>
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
