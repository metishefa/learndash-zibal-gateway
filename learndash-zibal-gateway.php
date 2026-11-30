<?php
/**
 * Plugin Name:       Zibal Payment Gateway for LearnDash
 * Plugin URI:        https://help.zibal.ir/
 * Description:       Accept online payments for LearnDash courses and groups through the Zibal payment gateway. Redirect checkout, server-side verification, automatic enrollment after successful payment.
 * Version:           1.4.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  sfwd-lms
 * Author:            Meti Shefa
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       learndash-zibal-gateway
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LD_ZIBAL_VERSION', '1.4.1' );
define( 'LD_ZIBAL_FILE', __FILE__ );
define( 'LD_ZIBAL_PATH', plugin_dir_path( __FILE__ ) );
define( 'LD_ZIBAL_URL', plugin_dir_url( __FILE__ ) );
define( 'LD_ZIBAL_OPTION', 'ld_zibal_settings' );
define( 'LD_ZIBAL_PAYMENT_CPT', 'ld_zibal_payment' );
define( 'LD_ZIBAL_GATEWAY_ID', 'zibal' );

require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-logger.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-settings.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-api.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-payments.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-orders.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-enrollment.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-options.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-checkout.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-callback.php';

add_action( 'plugins_loaded', 'ld_zibal_init' );

/**
 * Boot the plugin once all plugins are loaded.
 */
function ld_zibal_init() {
	load_plugin_textdomain( 'learndash-zibal-gateway', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

	LD_Zibal_Settings::instance();
	LD_Zibal_Payments::instance();
	LD_Zibal_Orders::instance();
	LD_Zibal_Options::instance();
	LD_Zibal_Checkout::instance();
	LD_Zibal_Callback::instance();

	if ( ! ld_zibal_is_learndash_active() ) {
		add_action( 'admin_notices', 'ld_zibal_missing_learndash_notice' );
		return;
	}

	// Experimental native LearnDash gateway registration. Off by default,
	// guarded by reflection checks. See includes/class-ld-zibal-gateway.php.
	if ( LD_Zibal_Settings::get( 'native_gateway' ) ) {
		require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-gateway.php';
		LD_Zibal_Native_Gateway_Registrar::init();
	}
}

/**
 * Whether LearnDash LMS is active.
 *
 * @return bool
 */
function ld_zibal_is_learndash_active() {
	return defined( 'LEARNDASH_VERSION' )
		|| class_exists( 'SFWD_LMS' )
		|| function_exists( 'learndash_get_course_price' );
}

/**
 * Admin notice shown when LearnDash is not active.
 */
function ld_zibal_missing_learndash_notice() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>'
		. esc_html__( 'Zibal Payment Gateway for LearnDash requires the LearnDash LMS plugin to be installed and active.', 'learndash-zibal-gateway' )
		. '</p></div>';
}

/**
 * Add a Settings link on the Plugins screen.
 *
 * @param array $links Existing action links.
 * @return array
 */
function ld_zibal_plugin_action_links( $links ) {
	$url = admin_url( 'admin.php?page=ld-zibal-settings' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'learndash-zibal-gateway' ) . '</a>' );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'ld_zibal_plugin_action_links' );
