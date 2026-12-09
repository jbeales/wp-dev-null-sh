<?php
/**
 * Plugin Name:       WP dev-null.sh
 * Description:       Syndicates WordPress posts to dev-null.sh
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            John Beales
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-dev-null-sh
 *
 * @package WP_Dev_Null_SH
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WP_DEV_NULL_SH_VERSION', '0.1.0' );
define( 'WP_DEV_NULL_SH_FILE', __FILE__ );
define( 'WP_DEV_NULL_SH_DIR', plugin_dir_path( __FILE__ ) );
define( 'WP_DEV_NULL_SH_URL', plugin_dir_url( __FILE__ ) );

require_once WP_DEV_NULL_SH_DIR . 'includes/class-keypair.php';
require_once WP_DEV_NULL_SH_DIR . 'includes/class-api.php';
require_once WP_DEV_NULL_SH_DIR . 'includes/class-images.php';
require_once WP_DEV_NULL_SH_DIR . 'includes/class-composer.php';
require_once WP_DEV_NULL_SH_DIR . 'includes/class-syndicator.php';
require_once WP_DEV_NULL_SH_DIR . 'includes/class-reactions.php';
require_once WP_DEV_NULL_SH_DIR . 'includes/class-settings.php';

WP_Dev_Null_SH\Settings::init();
WP_Dev_Null_SH\Syndicator::init();
WP_Dev_Null_SH\Reactions::init();

register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( WP_Dev_Null_SH\Reactions::CRON_HOOK );
	}
);
