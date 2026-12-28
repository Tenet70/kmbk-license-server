<?php
/**
 * KMBK License Engine Admin Telemetry Page.
 *
 * Displays privacy-first, opt-in bStats-style active install counts and
 * Plugin / PHP (major.minor) / WordPress version breakdowns, plus a
 * copyable Client SDK integration snippet and Pro extension hooks.
 *
 * @package KMBKLicenseEngine\Admin
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Admin;

use KMBKLicenseEngine\Database\ProductRepository;
use KMBKLicenseEngine\Database\TelemetryRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TelemetryPage {

	private ProductRepository $products;
	private TelemetryRepository $telemetry;

	public function __construct( ProductRepository $products, TelemetryRepository $telemetry ) {
		$this->products  = $products;
		$this->telemetry = $telemetry;
	}

	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_slug = sanitize_title( (string) wp_unslash( $_GET['product_slug'] ?? '' ) );

		$product_options = $this->build_product_options();
		$summary         = $this->telemetry->get_summary( $selected_slug, 14 );
		$plugin_versions = $this->telemetry->get_plugin_version_breakdown( $selected_slug );
		$php_versions    = $this->telemetry->get_php_version_breakdown( $selected_slug );
		$wp_versions     = $this->telemetry->get_wp_version_breakdown( $selected_slug );

		$endpoint_url = rest_url( 'kmbk-license/v1/telemetry' );
		$snippet_slug = '' !== $selected_slug ? $selected_slug : 'my-plugin-slug';
		$sdk_snippet  = $this->build_sdk_snippet( $snippet_slug, $endpoint_url );
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php
			AdminMenu::render_header(
				__( 'Plugin Telemetry', 'kmbk-license-engine' ),
				__( 'Privacy-first, opt-in active install counts and environment version stats (zero PII).', 'kmbk-license-engine' )
			);
			?>

			<div class="kmbkle-toolbar">
				<form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
					<input type="hidden" name="page" value="kmbk-license-engine-telemetry" />
					<label for="kmbkle-telemetry-product" class="screen-reader-text"><?php esc_html_e( 'Select Product', 'kmbk-license-engine' ); ?></label>
					<select id="kmbkle-telemetry-product" name="product_slug">
						<option value=""><?php esc_html_e( 'All Products', 'kmbk-license-engine' ); ?></option>
						<?php foreach ( $product_options as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $selected_slug, $slug ); ?>>
								<?php echo esc_html( $label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="kmbkle-btn kmbkle-btn-secondary"><?php esc_html_e( 'Filter', 'kmbk-license-engine' ); ?></button>
				</form>
			</div>

			<div class="kmbkle-stats">
				<div class="kmbkle-stat-card">
					<span class="kmbkle-stat-label"><?php esc_html_e( 'Active Installs (14d)', 'kmbk-license-engine' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $summary['active_installs'] ) ); ?></strong>
					<span class="kmbkle-stat-meta"><?php esc_html_e( 'Pinged within last 14 days', 'kmbk-license-engine' ); ?></span>
				</div>
				<div class="kmbkle-stat-card">
					<span class="kmbkle-stat-label"><?php esc_html_e( 'Total Tracked Sites', 'kmbk-license-engine' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $summary['total_sites'] ) ); ?></strong>
					<span class="kmbkle-stat-meta"><?php esc_html_e( 'All-time unique site hashes', 'kmbk-license-engine' ); ?></span>
				</div>
				<div class="kmbkle-stat-card">
					<span class="kmbkle-stat-label"><?php esc_html_e( 'Most Popular Plugin Version', 'kmbk-license-engine' ); ?></span>
					<strong><?php echo esc_html( $summary['top_plugin_version'] ); ?></strong>
				</div>
				<div class="kmbkle-stat-card">
					<span class="kmbkle-stat-label"><?php esc_html_e( 'Most Common PHP Version', 'kmbk-license-engine' ); ?></span>
					<strong><?php echo esc_html( $summary['top_php_version'] ); ?></strong>
				</div>
			</div>

			<div class="kmbkle-grid-2" style="margin-bottom:20px;">
				<?php $this->render_breakdown_panel( __( 'Plugin Version', 'kmbk-license-engine' ), $plugin_versions, 'v' ); ?>
				<?php $this->render_breakdown_panel( __( 'PHP Version (major.minor)', 'kmbk-license-engine' ), $php_versions, 'PHP ' ); ?>
			</div>

			<div class="kmbkle-grid-2" style="margin-bottom:20px;">
				<?php $this->render_breakdown_panel( __( 'WordPress Version', 'kmbk-license-engine' ), $wp_versions, 'WP ' ); ?>

				<div class="kmbkle-panel">
					<div class="kmbkle-panel-header">
						<div>
							<h2 style="margin:0 0 2px;"><?php esc_html_e( 'Copy Client SDK', 'kmbk-license-engine' ); ?></h2>
							<p class="kmbkle-muted" style="margin:0;">
								<?php esc_html_e( 'Drop-in zero-dependency client:', 'kmbk-license-engine' ); ?>
								<code>includes/sdk/class-kmbk-telemetry-client.php</code>
							</p>
						</div>
						<button type="button" class="kmbkle-btn kmbkle-btn-secondary kmbkle-copy-btn" data-copy-target="kmbkle-telemetry-sdk-snippet">
							<span><?php esc_html_e( 'Copy Snippet', 'kmbk-license-engine' ); ?></span>
						</button>
					</div>

					<p class="description" style="margin-bottom:10px;">
						<strong><?php esc_html_e( 'Product Slug:', 'kmbk-license-engine' ); ?></strong>
						<code><?php echo esc_html( $snippet_slug ); ?></code>
						&nbsp;|&nbsp;
						<strong><?php esc_html_e( 'Endpoint:', 'kmbk-license-engine' ); ?></strong>
						<code id="kmbkle-telemetry-endpoint"><?php echo esc_html( $endpoint_url ); ?></code>
					</p>

					<pre id="kmbkle-telemetry-sdk-snippet" style="margin:0;padding:12px;border-radius:8px;background:var(--kmbkle-bg-subtle);border:1px solid var(--kmbkle-border);overflow:auto;font-size:12px;line-height:1.5;"><?php echo esc_html( $sdk_snippet ); ?></pre>
				</div>
			</div>

			<?php
			/**
			 * Fires after the core telemetry breakdown charts.
			 *
			 * KMBK License Engine Pro uses this hook to render custom metric charts,
			 * historical 30/90/365-day snapshots, deactivation reason logs, and CSV/JSON export.
			 *
			 * @param string               $selected_slug Currently filtered product slug (empty = all).
			 * @param array<string, mixed> $summary       Summary counts for the current filter.
			 */
			do_action( 'kmbk_telemetry_after_charts', $selected_slug, $summary );
			?>
		</div>
		<?php
	}

	/**
	 * Merge registered products with any distinct product_slugs present in telemetry.
	 *
	 * @return array<string, string> Map of slug => display label.
	 */
	private function build_product_options(): array {
		$options = array();
		foreach ( $this->products->all() as $product ) {
			$options[ (string) $product->slug ] = sprintf( '%s (%s)', (string) $product->name, (string) $product->slug );
		}
		foreach ( $this->telemetry->get_tracked_product_slugs() as $slug ) {
			if ( ! isset( $options[ $slug ] ) ) {
				$options[ $slug ] = $slug;
			}
		}
		ksort( $options );
		return $options;
	}

	/**
	 * Render a breakdown panel with horizontal percentage bars and a compact count table.
	 *
	 * @param string             $title  Panel heading.
	 * @param array<int, object> $rows   Rows with `label` and `total` properties.
	 * @param string             $prefix Optional display prefix for labels.
	 */
	private function render_breakdown_panel( string $title, array $rows, string $prefix = '' ): void {
		$sum = 0;
		foreach ( $rows as $row ) {
			$sum += (int) $row->total;
		}
		?>
		<div class="kmbkle-panel">
			<h2 style="margin-top:0;"><?php echo esc_html( $title ); ?></h2>
			<?php if ( empty( $rows ) ) : ?>
				<p class="description"><?php esc_html_e( 'No telemetry pings recorded yet for this selection.', 'kmbk-license-engine' ); ?></p>
			<?php else : ?>
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$count = (int) $row->total;
					$pct   = $sum > 0 ? round( ( $count / $sum ) * 100, 1 ) : 0.0;
					?>
					<div class="kmbkle-bar-row">
						<div class="kmbkle-bar-head">
							<span><code><?php echo esc_html( $prefix . (string) $row->label ); ?></code></span>
							<span><?php echo esc_html( sprintf( '%s (%s%%)', number_format_i18n( $count ), (string) $pct ) ); ?></span>
						</div>
						<div class="kmbkle-bar-track">
							<div class="kmbkle-bar-fill" style="width:<?php echo esc_attr( (string) min( 100, $pct ) ); ?>%;"></div>
						</div>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private function build_sdk_snippet( string $product_slug, string $endpoint_url ): string {
		return sprintf(
			"require_once __DIR__ . '/includes/sdk/class-kmbk-telemetry-client.php';\n\n"
			. "\$telemetry = new KMBK_Telemetry_Client( array(\n"
			. "\t'product_slug'   => '%s',\n"
			. "\t'plugin_version' => '1.0.0',\n"
			. "\t'endpoint_url'   => '%s',\n"
			. "\t'plugin_name'    => 'My Plugin',\n"
			. ") );\n"
			. "\$telemetry->init();\n\n"
			. "// On plugin deactivation:\n"
			. "register_deactivation_hook( __FILE__, static function () {\n"
			. "\tKMBK_Telemetry_Client::deactivate( '%s' );\n"
			. "} );",
			esc_js( $product_slug ),
			esc_js( $endpoint_url ),
			esc_js( $product_slug )
		);
	}
}
