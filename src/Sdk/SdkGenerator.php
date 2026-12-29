<?php
/**
 * Unified, Namespaced Per-Product SDK (.zip) Generator.
 *
 * Generates a self-contained, zero-collision PHP SDK archive for any product
 * in KMBK License Server with selectable License/Updater and Telemetry modules.
 *
 * @package KMBKLicenseEngine\Sdk
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Sdk;

use KMBKLicenseEngine\Security\CryptoSigner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SdkGenerator {

	/**
	 * Derive a unique, valid PHP namespace from a product slug.
	 *
	 * Example: "kmbk-metric-engine" -> "KMBK_SDK\Kmbk_Metric_Engine"
	 */
	public static function derive_namespace( string $slug ): string {
		$slug  = strtolower( trim( $slug ) );
		$parts = preg_split( '/[^a-z0-9]+/', $slug, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) || empty( $parts ) ) {
			return 'KMBK_SDK\\Product';
		}

		$formatted = array();
		foreach ( $parts as $part ) {
			$formatted[] = ucfirst( $part );
		}

		$suffix = implode( '_', $formatted );
		if ( 1 === preg_match( '/^[0-9]/', $suffix ) ) {
			$suffix = 'P_' . $suffix;
		}

		return 'KMBK_SDK\\' . $suffix;
	}

	/**
	 * Build a temporary .zip archive containing the selected namespaced SDK modules.
	 *
	 * @return array{path: string, filename: string}|\WP_Error
	 */
	public static function build_zip( object $product, bool $include_license, bool $include_telemetry ) {
		if ( ! $include_license && ! $include_telemetry ) {
			return new \WP_Error(
				'kmbkle_sdk_no_modules',
				__( 'Select at least one SDK module (License Manager & Auto-Updater or Opt-In Telemetry Client).', 'kmbk-license-engine' )
			);
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error(
				'kmbkle_sdk_no_zip',
				__( 'PHP ZipArchive extension is required to generate SDK .zip packages.', 'kmbk-license-engine' )
			);
		}

		$slug             = sanitize_title( (string) ( $product->slug ?? 'product' ) );
		$name             = (string) ( $product->name ?? $slug );
		$type             = ( 'wp_theme' === (string) ( $product->behavior_mode ?? '' ) || 'theme' === (string) ( $product->product_type ?? 'plugin' ) ) ? 'theme' : 'plugin';
		$fallback_version = ! empty( $product->latest_version ) ? (string) $product->latest_version : '1.0.0';
		$namespace        = self::derive_namespace( $slug );
		$server_url       = trailingslashit( esc_url_raw( home_url( '/' ) ) );
		$api_base_url     = trailingslashit( esc_url_raw( rest_url( 'kmbk-license-engine/v1/' ) ) );
		$telemetry_url    = esc_url_raw( rest_url( 'kmbk-license/v1/telemetry' ) );
		$public_key       = CryptoSigner::get_public_key();

		$folder   = 'kmbk-sdk-' . $slug;
		$filename = $folder . '.zip';
		$tmp_path = function_exists( 'wp_tempnam' )
			? wp_tempnam( $filename )
			: tempnam( sys_get_temp_dir(), 'kmbk_sdk_' );

		if ( ! $tmp_path ) {
			return new \WP_Error(
				'kmbkle_sdk_tmp_failed',
				__( 'Could not create temporary file for SDK archive.', 'kmbk-license-engine' )
			);
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $tmp_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleaning up temp file.
			@unlink( $tmp_path );
			return new \WP_Error(
				'kmbkle_sdk_zip_open_failed',
				__( 'Could not open temporary .zip archive for writing.', 'kmbk-license-engine' )
			);
		}

		$zip->addFromString(
			$folder . '/kmbk-sdk-init.php',
			self::build_init_file(
				array(
					'namespace'        => $namespace,
					'slug'             => $slug,
					'name'             => $name,
					'type'             => $type,
					'fallback_version' => $fallback_version,
					'server_url'       => $server_url,
					'api_base_url'     => $api_base_url,
					'telemetry_url'    => $telemetry_url,
					'public_key'       => $public_key,
					'include_license'  => $include_license,
					'include_telemetry'=> $include_telemetry,
				)
			)
		);

		if ( $include_license ) {
			$license_src = self::build_license_client_file( $namespace );
			if ( is_wp_error( $license_src ) ) {
				$zip->close();
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleaning up temp file.
				@unlink( $tmp_path );
				return $license_src;
			}
			$zip->addFromString( $folder . '/class-kmbk-license-client.php', $license_src );
			$zip->addFromString( $folder . '/class-kmbk-updater.php', self::build_updater_file( $namespace ) );
		}

		if ( $include_telemetry ) {
			$telemetry_src = self::build_telemetry_file( $namespace );
			if ( is_wp_error( $telemetry_src ) ) {
				$zip->close();
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleaning up temp file.
				@unlink( $tmp_path );
				return $telemetry_src;
			}
			$zip->addFromString( $folder . '/class-kmbk-telemetry.php', $telemetry_src );
		}

		$zip->addFromString(
			$folder . '/README.txt',
			self::build_readme_file( $folder, $namespace, $slug, $include_license, $include_telemetry )
		);

		$zip->close();

		return array(
			'path'     => $tmp_path,
			'filename' => $filename,
		);
	}

	/**
	 * Stream a generated SDK .zip file to the browser and delete the temporary file.
	 *
	 * @param array{path: string, filename: string} $archive Output of build_zip().
	 */
	public static function stream_and_cleanup( array $archive ): void {
		$path     = $archive['path'];
		$filename = $archive['filename'];

		if ( ! is_readable( $path ) ) {
			return;
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming generated SDK zip to authenticated admin.
		readfile( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removing temporary SDK zip after streaming.
		@unlink( $path );
		exit;
	}

	/**
	 * Transform KMBKLicenseEngineClient.php.txt into a uniquely namespaced License_Client class.
	 *
	 * @return string|\WP_Error
	 */
	private static function build_license_client_file( string $namespace ) {
		$src_path = KMBK_LICENSE_ENGINE_PATH . 'sdk/KMBKLicenseEngineClient.php.txt';
		if ( ! is_readable( $src_path ) ) {
			return new \WP_Error( 'kmbkle_sdk_missing_client', __( 'Source file KMBKLicenseEngineClient.php.txt not found.', 'kmbk-license-engine' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local SDK template.
		$src = file_get_contents( $src_path );
		if ( false === $src ) {
			return new \WP_Error( 'kmbkle_sdk_read_failed', __( 'Could not read KMBKLicenseEngineClient.php.txt.', 'kmbk-license-engine' ) );
		}

		$src = str_replace(
			"declare(strict_types=1);\n",
			"declare(strict_types=1);\n\nnamespace {$namespace};\n",
			$src
		);
		$src = str_replace(
			"if ( ! class_exists( 'KMBKLicenseEngineClient' ) ) :",
			"if ( ! class_exists( __NAMESPACE__ . '\\\\License_Client' ) ) :",
			$src
		);
		$src = str_replace(
			'class KMBKLicenseEngineClient {',
			'class License_Client {',
			$src
		);

		return $src;
	}

	/**
	 * Transform class-kmbk-telemetry-client.php into a uniquely namespaced Telemetry_Client class.
	 *
	 * @return string|\WP_Error
	 */
	private static function build_telemetry_file( string $namespace ) {
		$src_path = KMBK_LICENSE_ENGINE_PATH . 'includes/sdk/class-kmbk-telemetry-client.php';
		if ( ! is_readable( $src_path ) ) {
			return new \WP_Error( 'kmbkle_sdk_missing_telemetry', __( 'Source file class-kmbk-telemetry-client.php not found.', 'kmbk-license-engine' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local SDK template.
		$src = file_get_contents( $src_path );
		if ( false === $src ) {
			return new \WP_Error( 'kmbkle_sdk_read_failed', __( 'Could not read class-kmbk-telemetry-client.php.', 'kmbk-license-engine' ) );
		}

		$src = str_replace(
			"if ( ! defined( 'ABSPATH' ) ) {",
			"namespace {$namespace};\n\nif ( ! defined( 'ABSPATH' ) ) {",
			$src
		);
		$src = str_replace(
			"if ( ! class_exists( 'KMBK_Telemetry_Client' ) ) {",
			"if ( ! class_exists( __NAMESPACE__ . '\\\\Telemetry_Client' ) ) {",
			$src
		);
		$src = str_replace(
			'class KMBK_Telemetry_Client {',
			'class Telemetry_Client {',
			$src
		);

		return $src;
	}

	/**
	 * Generate the namespaced class-kmbk-updater.php wrapper.
	 */
	private static function build_updater_file( string $namespace ): string {
		return <<<PHP
<?php
/**
 * WordPress Plugin & Theme Auto-Updater Wrapper.
 *
 * @package {$namespace}
 */

declare(strict_types=1);

namespace {$namespace};

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( __NAMESPACE__ . '\\\\Updater' ) ) {

	class Updater {

		private License_Client \$client;

		public function __construct( License_Client \$client ) {
			\$this->client = \$client;
		}

		/**
		 * Return the underlying License_Client instance.
		 */
		public function get_client(): License_Client {
			return \$this->client;
		}

		/**
		 * Force a fresh license and update status check against the licensing server.
		 *
		 * @return array<string, mixed>|\\WP_Error
		 */
		public function check_for_updates( bool \$force = true ) {
			return \$this->client->verify( \$force );
		}

		/**
		 * Check whether a valid Pro / active license is present.
		 */
		public function is_active(): bool {
			return \$this->client->is_pro();
		}
	}
}
PHP;
	}

	/**
	 * Generate the pre-configured kmbk-sdk-init.php loader with automatic version detection.
	 *
	 * @param array<string, mixed> $cfg Generator configuration.
	 */
	private static function build_init_file( array $cfg ): string {
		$ns               = (string) $cfg['namespace'];
		$slug             = addslashes( (string) $cfg['slug'] );
		$name             = addslashes( (string) $cfg['name'] );
		$type             = addslashes( (string) $cfg['type'] );
		$fallback_version = addslashes( (string) $cfg['fallback_version'] );
		$server_url       = addslashes( (string) $cfg['server_url'] );
		$api_base_url     = addslashes( (string) $cfg['api_base_url'] );
		$telemetry_url    = addslashes( (string) $cfg['telemetry_url'] );
		$public_key       = addslashes( (string) $cfg['public_key'] );
		$inc_license      = ! empty( $cfg['include_license'] );
		$inc_telemetry    = ! empty( $cfg['include_telemetry'] );

		$requires = '';
		if ( $inc_license ) {
			$requires .= "require_once __DIR__ . '/class-kmbk-license-client.php';\n";
			$requires .= "require_once __DIR__ . '/class-kmbk-updater.php';\n";
		}
		if ( $inc_telemetry ) {
			$requires .= "require_once __DIR__ . '/class-kmbk-telemetry.php';\n";
		}

		$license_block = '';
		if ( $inc_license ) {
			$license_block = <<<PHP
	\$license = new License_Client(
		array_merge(
			array(
				'server_url'   => '{$server_url}',
				'api_base_url' => '{$api_base_url}',
				'product'      => '{$slug}',
				'type'         => '{$type}',
				'plugin_file'  => \$plugin_file,
				'theme_slug'   => '{$slug}',
				'version'      => \$version,
				'public_key'   => '{$public_key}',
			),
			\$overrides
		)
	);
	\$updater = new Updater( \$license );
	\$result['license'] = \$license;
	\$result['updater'] = \$updater;

PHP;
		}

		$telemetry_block = '';
		if ( $inc_telemetry ) {
			$telemetry_block = <<<PHP
	\$telemetry = new Telemetry_Client(
		array_merge(
			array(
				'product_slug'   => '{$slug}',
				'plugin_version' => \$version,
				'endpoint_url'   => '{$telemetry_url}',
				'plugin_name'    => '{$name}',
			),
			\$overrides
		)
	);
	\$telemetry->init();
	if ( '' !== \$plugin_file ) {
		register_deactivation_hook(
			\$plugin_file,
			static function () use ( \$slug ): void {
				Telemetry_Client::deactivate( \$slug );
			}
		);
	}
	\$result['telemetry'] = \$telemetry;

PHP;
		}

		$slug_var = $inc_telemetry ? "\t\$slug = '{$slug}';\n" : '';

		return <<<PHP
<?php
/**
 * KMBK License Server Pre-Configured SDK Loader for "{$name}".
 *
 * Generated automatically by KMBK License Server.
 * Namespace: {$ns}
 *
 * @package {$ns}
 */

declare(strict_types=1);

namespace {$ns};

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

{$requires}
/**
 * Initialize the KMBK SDK for {$name}.
 *
 * @param string               \$plugin_file Pass __FILE__ from your main plugin file.
 * @param array<string, mixed> \$overrides   Optional config overrides.
 * @return array{version: string, license?: License_Client, updater?: Updater, telemetry?: Telemetry_Client}
 */
function init( string \$plugin_file = '', array \$overrides = array() ): array {
	\$version = '{$fallback_version}';
	if ( '' !== \$plugin_file && is_readable( \$plugin_file ) ) {
		if ( ! function_exists( 'get_file_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		\$headers = get_file_data( \$plugin_file, array( 'Version' => 'Version' ) );
		if ( ! empty( \$headers['Version'] ) ) {
			\$version = (string) \$headers['Version'];
		}
	}

	\$result = array(
		'version' => \$version,
	);
{$slug_var}
{$license_block}{$telemetry_block}
	return \$result;
}
PHP;
	}

	/**
	 * Generate concise 1-line integration instructions in README.txt.
	 */
	private static function build_readme_file(
		string $folder,
		string $namespace,
		string $slug,
		bool $include_license,
		bool $include_telemetry
	): string {
		$lines = array(
			"=== KMBK SDK for {$slug} ===",
			"Namespace: {$namespace}",
			'',
			'1. Copy this folder (' . $folder . '/) into your plugin (e.g. includes/' . $folder . '/).',
			'2. Add this single loader call to your main plugin file:',
			'',
			"   require_once __DIR__ . '/includes/{$folder}/kmbk-sdk-init.php';",
			"   \$kmbk_sdk = \\{$namespace}\\init( __FILE__ );",
			'',
		);

		if ( $include_license ) {
			$lines[] = 'License & Auto-Updates:';
			$lines[] = '   if ( $kmbk_sdk[\'license\']->is_pro() ) { /* Load Pro features */ }';
			$lines[] = '   $kmbk_sdk[\'license\']->render_license_settings_panel();';
			$lines[] = '';
		}

		if ( $include_telemetry ) {
			$lines[] = 'Opt-In Telemetry:';
			$lines[] = '   Initialized automatically (strictly opt-in, disabled by default).';
			$lines[] = '';
		}

		return implode( "\n", $lines );
	}
}
