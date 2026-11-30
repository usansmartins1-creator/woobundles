<?php
/**
 * Plugin Name: WooBundles
 * Description: Create fixed product bundles whose price is the sum of their included products.
 * Version: 1.1.0
 * Requires PHP: 7.4
 * Text Domain: woobundles
 */

defined( 'ABSPATH' ) || exit;

define( 'WOOBUNDLES_VERSION', '1.1.0' );
define( 'WOOBUNDLES_PLUGIN_FILE', __FILE__ );
define( 'WOOBUNDLES_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once WOOBUNDLES_PLUGIN_DIR . 'includes/class-wc-bundles.php';

add_action( 'plugins_loaded', array( 'WC_Bundles', 'init' ), 20 );
