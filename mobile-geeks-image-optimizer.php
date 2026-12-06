<?php
/**
 * Plugin Name:       Mobile Geeks Image Optimizer
 * Plugin URI:        https://www.mobilegeeks.pk/image-optimizer/
 * Description:       Compress images on your own server, create WebP and AVIF, and serve them with &lt;picture&gt; tags. Tunes quality per image so Lighthouse "Improve image delivery" passes. No API key, no quota.
 * Version:           1.2.6
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Mobile Geeks
 * Author URI:        https://www.mobilegeeks.pk
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mobile-geeks-image-optimizer
 *
 * @package MGIO
 */

defined( 'ABSPATH' ) || exit;

// The same plugin under its earlier name ("MG Image Optimizer") is active: never run two copies.
if ( defined( 'MGIO_VERSION' ) ) {
	return;
}

define( 'MGIO_VERSION', '1.2.6' );
define( 'MGIO_FILE', __FILE__ );
define( 'MGIO_DIR', plugin_dir_path( __FILE__ ) );
define( 'MGIO_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class ): void {
		if ( ! str_starts_with( $class, 'MGIO\\' ) ) {
			return;
		}
		$path = MGIO_DIR . 'src/' . str_replace( '\\', '/', substr( $class, 5 ) ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

register_activation_hook( __FILE__, [ 'MGIO\\Plugin', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'MGIO\\Plugin', 'deactivate' ] );

add_action( 'plugins_loaded', [ 'MGIO\\Plugin', 'boot' ] );
