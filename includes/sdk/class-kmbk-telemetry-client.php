<?php
/**
 * KMBK Telemetry Client SDK (Drop-In, Zero-Dependency, WordPress.org Compliant).
 *
 * Strictly opt-in (defaults to disabled). Never collects PII (no raw URLs, IPs,
 * emails, or user agents — only a one-way SHA-256 hash of home_url()).
 *
 * Usage:
 *   require_once __DIR__ . '/includes/sdk/class-kmbk-telemetry-client.php';
 *   $telemetry = new KMBK_Telemetry_Client( array(
 *       'product_slug'   => 'my-plugin',
 *       'plugin_version' => '1.0.0',
 *       'endpoint_url'   => 'https://example.com/wp-json/kmbk-license/v1/telemetry',
 *       'plugin_name'    => 'My Plugin',
 *   ) );
 *   $telemetry->init();
 *
 *   register_deactivation_hook( __FILE__, static function () {
 *       KMBK_Telemetry_Client::deactivate( 'my-plugin' );
 *   } );
 *
 * @package KMBKTelemetrySDK
 * @license MIT
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'KMBK_Telemetry_Client' ) ) {

	class KMBK_Telemetry_Client {

		private string $product_slug;
		private string $plugin_version;
		private string $endpoint_url;
		private string $plugin_name;
		private string $option_key;
		private string $dismissed_key;
		private string $cron_hook;
		private string $capability;

		/**
		 * @param array<string, mixed> $config {
		 *     @type string $product_slug   Required. Unique product slug.
		 *     @type string $plugin_version Required. Current plugin version.
		 *     @type string $endpoint_url   Required. Full URL to /wp-json/kmbk-license/v1/telemetry.
		 *     @type string $plugin_name    Optional. Human-readable plugin name for opt-in notice.
		 *     @type string $option_key     Optional. Custom option name for opt-in boolean.
		 *     @type string $capability     Optional. Required capability to opt in. Default 'manage_options'.
		 * }
		 */
		public function __construct( array $config ) {
			$this->product_slug   = sanitize_title( (string) ( $config['product_slug'] ?? '' ) );
			$this->plugin_version = sanitize_text_field( (string) ( $config['plugin_version'] ?? '1.0.0' ) );
			$this->endpoint_url   = esc_url_raw( (string) ( $config['endpoint_url'] ?? '' ) );
			$this->plugin_name    = sanitize_text_field( (string) ( $config['plugin_name'] ?? $this->product_slug ) );
			$this->capability     = sanitize_key( (string) ( $config['capability'] ?? 'manage_options' ) );

			$safe_slug           = str_replace( '-', '_', $this->product_slug );
			$this->option_key    = ! empty( $config['option_key'] )
				? sanitize_key( (string) $config['option_key'] )
				: 'kmbk_telemetry_opt_in_' . $safe_slug;
			$this->dismissed_key = 'kmbk_telemetry_notice_dismissed_' . $safe_slug;
			$this->cron_hook     = self::cron_hook_for( $this->product_slug );
		}

		/**
		 * Register WordPress hooks for weekly cron telemetry and admin opt-in notice.
		 */
		public function init(): void {
			if ( '' === $this->product_slug || '' === $this->endpoint_url ) {
				return;
			}

			add_filter( 'cron_schedules', array( $this, 'ensure_weekly_schedule' ) );
			add_action( $this->cron_hook, array( $this, 'send_telemetry' ) );

			if ( $this->is_opted_in() && ! wp_next_scheduled( $this->cron_hook ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', $this->cron_hook );
			}

			if ( is_admin() ) {
				add_action( 'admin_init', array( $this, 'handle_opt_in_action' ) );
				add_action( 'admin_notices', array( $this, 'maybe_render_opt_in_notice' ) );
			}
		}

		/**
		 * Clear scheduled telemetry cron on plugin deactivation.
		 */
		public static function deactivate( string $product_slug ): void {
			$hook = self::cron_hook_for( sanitize_title( $product_slug ) );
			wp_clear_scheduled_hook( $hook );
		}

		private static function cron_hook_for( string $product_slug ): string {
			return 'kmbk_telemetry_ping_' . str_replace( '-', '_', $product_slug );
		}

		/**
		 * Ensure a 'weekly' cron schedule exists (for older WP compatibility).
		 *
		 * @param array<string, array<string, mixed>> $schedules Existing schedules.
		 * @return array<string, array<string, mixed>>
		 */
		public function ensure_weekly_schedule( array $schedules ): array {
			if ( ! isset( $schedules['weekly'] ) ) {
				$schedules['weekly'] = array(
					'interval' => WEEK_IN_SECONDS,
					'display'  => __( 'Once Weekly', 'kmbk-license-engine' ),
				);
			}
			return $schedules;
		}

		/**
		 * Whether telemetry is enabled (strictly defaults to false).
		 */
		public function is_opted_in(): bool {
			return (bool) get_option( $this->option_key, false );
		}

		/**
		 * Enable or disable telemetry opt-in.
		 */
		public function set_opted_in( bool $enabled ): void {
			update_option( $this->option_key, $enabled ? '1' : '0', false );

			if ( $enabled ) {
				if ( ! wp_next_scheduled( $this->cron_hook ) ) {
					wp_schedule_event( time() + MINUTE_IN_SECONDS, 'weekly', $this->cron_hook );
				}
			} else {
				wp_clear_scheduled_hook( $this->cron_hook );
			}
		}

		/**
		 * Return the option key used for the opt-in setting (for Settings API registration).
		 */
		public function get_option_key(): string {
			return $this->option_key;
		}

		/**
		 * Sanitize callback for register_setting().
		 *
		 * @param mixed $value Submitted value.
		 */
		public function sanitize_opt_in( $value ): string {
			$enabled = ! empty( $value );
			if ( ! $enabled ) {
				wp_clear_scheduled_hook( $this->cron_hook );
			}
			return $enabled ? '1' : '0';
		}

		/**
		 * Render a standard WordPress settings checkbox for plugin settings pages.
		 */
		public function render_settings_checkbox( string $description = '' ): void {
			$checked = $this->is_opted_in();
			if ( '' === $description ) {
				$description = sprintf(
					/* translators: %s: plugin name */
					__( 'Help improve %s by sharing anonymous usage stats (plugin, WordPress, and PHP versions). No personal data, URLs, or IP addresses are ever collected.', 'kmbk-license-engine' ),
					$this->plugin_name
				);
			}
			?>
			<label for="<?php echo esc_attr( $this->option_key ); ?>">
				<input
					type="checkbox"
					id="<?php echo esc_attr( $this->option_key ); ?>"
					name="<?php echo esc_attr( $this->option_key ); ?>"
					value="1"
					<?php checked( $checked ); ?>
				/>
				<?php echo esc_html( $description ); ?>
			</label>
			<?php
		}

		/**
		 * Handle Allow / Dismiss clicks from the admin opt-in notice.
		 */
		public function handle_opt_in_action(): void {
			if ( empty( $_GET['kmbk_telemetry_action'] ) || empty( $_GET['kmbk_telemetry_product'] ) ) {
				return;
			}

			$product = sanitize_title( (string) wp_unslash( $_GET['kmbk_telemetry_product'] ) );
			if ( $product !== $this->product_slug ) {
				return;
			}

			if ( ! current_user_can( $this->capability ) ) {
				return;
			}

			$action = sanitize_key( (string) wp_unslash( $_GET['kmbk_telemetry_action'] ) );
			$nonce  = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['_wpnonce'] ) ) : '';

			if ( ! wp_verify_nonce( $nonce, 'kmbk_telemetry_opt_in_' . $this->product_slug ) ) {
				return;
			}

			if ( 'allow' === $action ) {
				$this->set_opted_in( true );
				update_option( $this->dismissed_key, '1', false );
				$this->send_telemetry();
			} elseif ( 'dismiss' === $action ) {
				$this->set_opted_in( false );
				update_option( $this->dismissed_key, '1', false );
			}

			wp_safe_redirect( remove_query_arg( array( 'kmbk_telemetry_action', 'kmbk_telemetry_product', '_wpnonce' ) ) );
			exit;
		}

		/**
		 * Render a dismissible opt-in admin notice if the user has not yet decided.
		 */
		public function maybe_render_opt_in_notice(): void {
			if ( ! current_user_can( $this->capability ) ) {
				return;
			}

			if ( $this->is_opted_in() || get_option( $this->dismissed_key, false ) ) {
				return;
			}

			$allow_url = wp_nonce_url(
				add_query_arg(
					array(
						'kmbk_telemetry_action'  => 'allow',
						'kmbk_telemetry_product' => $this->product_slug,
					)
				),
				'kmbk_telemetry_opt_in_' . $this->product_slug
			);

			$dismiss_url = wp_nonce_url(
				add_query_arg(
					array(
						'kmbk_telemetry_action'  => 'dismiss',
						'kmbk_telemetry_product' => $this->product_slug,
					)
				),
				'kmbk_telemetry_opt_in_' . $this->product_slug
			);
			?>
			<div class="notice notice-info is-dismissible">
				<p>
					<strong><?php echo esc_html( $this->plugin_name ); ?>:</strong>
					<?php
					echo esc_html(
						__( 'Would you like to help us improve by sharing anonymous environment stats (plugin, WordPress, and PHP versions)? No URLs, IPs, or personal data are ever sent.', 'kmbk-license-engine' )
					);
					?>
				</p>
				<p>
					<a href="<?php echo esc_url( $allow_url ); ?>" class="button button-primary"><?php esc_html_e( 'Allow Anonymous Telemetry', 'kmbk-license-engine' ); ?></a>
					<a href="<?php echo esc_url( $dismiss_url ); ?>" class="button button-secondary"><?php esc_html_e( 'No Thanks', 'kmbk-license-engine' ); ?></a>
				</p>
			</div>
			<?php
		}

		/**
		 * Send a non-blocking telemetry ping if opted in.
		 */
		public function send_telemetry(): bool {
			if ( ! $this->is_opted_in() ) {
				return false;
			}

			$payload = array(
				'product_slug'   => $this->product_slug,
				'site_hash'      => hash( 'sha256', home_url() ),
				'plugin_version' => $this->plugin_version,
				'wp_version'     => (string) get_bloginfo( 'version' ),
				'php_version'    => PHP_VERSION,
				'multisite'      => is_multisite(),
				'locale'         => (string) get_locale(),
			);

			/**
			 * Optional filter for plugins to attach anonymized custom metrics (Pro server).
			 *
			 * @param array<string, mixed> $custom_data Default empty array.
			 */
			$custom_data = apply_filters( 'kmbk_telemetry_custom_data_' . str_replace( '-', '_', $this->product_slug ), array() );
			if ( is_array( $custom_data ) && ! empty( $custom_data ) ) {
				$payload['custom_data'] = $custom_data;
			}

			$response = wp_remote_post(
				$this->endpoint_url,
				array(
					'method'      => 'POST',
					'timeout'     => 5,
					'blocking'    => false,
					'data_format' => 'body',
					'headers'     => array(
						'Content-Type' => 'application/json',
					),
					'body'        => wp_json_encode( $payload ),
				)
			);

			return ! is_wp_error( $response );
		}
	}
}
