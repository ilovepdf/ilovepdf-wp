<?php
/**
 * iLovePDF WordPress Plugin
 *
 * @link              https://ilovepdf.com/
 * @since             1.0.0
 * @package           Ilove_Pdf_WP
 *
 * @wordpress-plugin
 * Plugin Name:       iLovePDF
 * Plugin URI:        https://iloveapi.com/
 * Description:       Compress and watermark your PDFs directly in WordPress. Save space, speed up loading, and protect your content all without leaving your site.
 * Version:           3.1.0
 * Requires at least: 6.1
 * Requires PHP:      8.3
 * Author:            iLovePDF
 * Author URI:        https://ilovepdf.com/
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       ilove-pdf
 * Domain Path:       /languages
 */

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
    die;
}

if ( ini_get( 'max_execution_time' ) < 300 ) {
    set_time_limit( 300 );
}

if ( ! defined( 'IPDF_PROCESS_TIMEOUT' ) ) {
    define( 'IPDF_PROCESS_TIMEOUT', 300 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
}

// Keep in sync with the "Version" header above and "Stable tag" in README.txt.
define( 'ILOVE_PDF_VERSION', '3.1.0' );

// Identifies this plugin to the iLovePDF API through the "v" request parameter, as "<plugin-slug>.<version>"
// (e.g. "ilovepdf-wp.3.1.0"), so the API knows which project and plugin version is calling — not the SDK version.
define( 'ILOVE_PDF_API_CLIENT_VERSION', 'ilovepdf-wp.' . ILOVE_PDF_VERSION );

// vendor/ is git-ignored; without it nothing below can load, so show a notice instead of a fatal error.
if ( ! file_exists( plugin_dir_path( __FILE__ ) . 'vendor/autoload.php' ) ) {
    add_action(
        'admin_notices',
        static function () {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                wp_kses_post(
                    sprintf(
                        /* translators: %s: command to run in the plugin directory. */
                        __( 'iLovePDF: the Composer dependencies are missing. Run %s in the plugin directory, then deactivate and reactivate the plugin.', 'ilove-pdf' ),
                        '<code>composer install</code>'
                    )
                )
            );
        }
    );
    return;
}

require_once plugin_dir_path( __FILE__ ) . 'vendor/autoload.php';

use Ilove_Pdf_WP\Activator;
use Ilove_Pdf_WP\Deactivator;
use Ilove_Pdf_WP\Ilove_Pdf_Plugin;

// The SDK processing pipeline (start/upload/process/download) must keep the SDK-native "v".
// Branding "v" on a processing task makes the iLovePDF API accept start/upload/process (200)
// but then refuse the final download ("We can't serve the download"), so we deliberately do
// NOT call Ilovepdf::setClientVersion() here. The plugin version is still reported as
// "v" = ILOVE_PDF_API_CLIENT_VERSION on the register/login/account requests (see User_Auth and
// User_Data), which the API does accept.

register_activation_hook( __FILE__, array( Activator::class, 'activate' ) );

register_deactivation_hook( __FILE__, array( Deactivator::class, 'deactivate' ) );

new Ilove_Pdf_Plugin( ILOVE_PDF_VERSION, plugin_basename( __FILE__ ) );
