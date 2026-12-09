<?php
/**
 * Plugin Name:       WP Social Post Graphics
 * Plugin URI:        https://github.com/example/wp-social-post-graphics
 * Description:       Generates branded social media graphics from WordPress posts.
 * Version:           1.5.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            OmniaTV Collective
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       wp-social-post-graphics
 * Domain Path:       /languages
 *
 * @package WPSocialPostGraphics
 */

defined( 'ABSPATH' ) || exit;

define( 'WPSPG_VERSION', '1.5.2' );
define( 'WPSPG_FILE', __FILE__ );
define( 'WPSPG_PATH', plugin_dir_path( __FILE__ ) );
define( 'WPSPG_URL', plugin_dir_url( __FILE__ ) );

require_once WPSPG_PATH . 'includes/class-plugin.php';
require_once WPSPG_PATH . 'includes/class-updater.php';

add_action( 'plugins_loaded', array( 'WPSocialPostGraphics\\Plugin', 'instance' ) );
add_action( 'plugins_loaded', array( 'WPSocialPostGraphics\\Updater', 'init' ) );
