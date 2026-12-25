<?php
/**
 * Plugin Name: M7tawa Draft Rescue
 * Description: Find forgotten drafts, assess their completeness, prioritize recovery, and track rescued content.
 * Version: 1.0.2
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Author: Ayman Abdullah
 * Author URI: https://m7tawa.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: m7tawa-draft-rescue
 */

defined( 'ABSPATH' ) || exit;
define( 'M7DR_VERSION', '1.0.2' );
define( 'M7DR_FILE', __FILE__ );
require_once __DIR__ . '/includes/class-m7dr-core.php';
require_once __DIR__ . '/includes/class-m7dr-admin.php';
M7DR_Core::init();
M7DR_Admin::init();
register_activation_hook( __FILE__, array( 'M7DR_Core', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'M7DR_Core', 'deactivate' ) );
