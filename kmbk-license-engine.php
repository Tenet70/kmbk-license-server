<?php
/**
 * Plugin Name:       KMBK License Server
 * Plugin URI:        https://github.com/Tenet70/kmbk-license-server
 * Description:       Self-hosted software licensing server for WordPress plugins, themes, all-access bundles, and PHP apps with staging exemptions, Ed25519 signing, free trials, expiry reminder emails, WP-CLI, and unified MIT SDKs.
 * Version:           1.2.5
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            KMBK License Server
 * License:           Proprietary — All Rights Reserved
 * Text Domain:       kmbk-license-engine
 *
 * @package KMBKLicenseEngine
 * Copyright:         (c) 2026 KMBK Services. All Rights Reserved.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'KMBK_LICENSE_ENGINE_VERSION', '1.2.5' );
define( 'KMBK_LICENSE_ENGINE_DB_VERSION', '1.3.0' );
define( 'KMBK_LICENSE_ENGINE_FILE', __FILE__ );
define( 'KMBK_LICENSE_ENGINE_PATH', plugin_dir_path( __FILE__ ) );
define( 'KMBK_LICENSE_ENGINE_URL', plugin_dir_url( __FILE__ ) );
define( 'KMBK_LICENSE_ENGINE_BASENAME', plugin_basename( __FILE__ ) );

require_once KMBK_LICENSE_ENGINE_PATH . 'src/Autoloader.php';

\KMBKLicenseEngine\Autoloader::register();

register_activation_hook( __FILE__, array( \KMBKLicenseEngine\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \KMBKLicenseEngine\Activator::class, 'deactivate' ) );

/**
 * Return the singleton KMBK License Server instance.
 */
function kmbk_license_engine(): \KMBKLicenseEngine\Plugin {
	return \KMBKLicenseEngine\Plugin::instance();
}

add_action( 'plugins_loaded', static function (): void {
	kmbk_license_engine()->boot();

	if ( file_exists( KMBK_LICENSE_ENGINE_PATH . 'includes/sdk/class-kmbk-telemetry-client.php' ) ) {
		require_once KMBK_LICENSE_ENGINE_PATH . 'includes/sdk/class-kmbk-telemetry-client.php';
		if ( class_exists( 'KMBK_Telemetry_Client' ) ) {
			$telemetry = new \KMBK_Telemetry_Client(
				array(
					'product_slug'   => 'kmbk-license-server',
					'plugin_version' => KMBK_LICENSE_ENGINE_VERSION,
					'endpoint_url'   => 'https://kmbk.ca/wp-json/kmbk-license/v1/telemetry',
					'plugin_name'    => 'KMBK License Server',
				)
			);
			$telemetry->init();
		}
	}
} );
