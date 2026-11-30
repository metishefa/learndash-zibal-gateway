<?php
/**
 * Plugin Name:       Zibal Payment Gateway for LearnDash
 * Plugin URI:        https://help.zibal.ir/
 * Description:       Accept online payments for LearnDash courses and groups through the Zibal payment gateway. Redirect checkout, server-side verification, automatic enrollment after successful payment.
 * Version:           1.7.3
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

define( 'LD_ZIBAL_VERSION', '1.7.3' );
define( 'LD_ZIBAL_FILE', __FILE__ );
define( 'LD_ZIBAL_PATH', plugin_dir_path( __FILE__ ) );
define( 'LD_ZIBAL_URL', plugin_dir_url( __FILE__ ) );
define( 'LD_ZIBAL_OPTION', 'ld_zibal_settings' );
define( 'LD_ZIBAL_PAYMENT_CPT', 'ld_zibal_payment' );
define( 'LD_ZIBAL_GATEWAY_ID', 'zibal' );

/**
 * Convert a Gregorian date to Jalali and format it using Persian digits.
 *
 * @param int|string $timestamp Unix timestamp or date string.
 * @param bool      $include_time Include hours and minutes.
 * @return string
 */
function ld_zibal_jalali_date( $timestamp, $include_time = false ) {
	if ( ! is_numeric( $timestamp ) ) {
		try {
			$timestamp = ( new DateTimeImmutable( (string) $timestamp, wp_timezone() ) )->getTimestamp();
		} catch ( Exception $e ) {
			return '';
		}
	}
	$timestamp = (int) $timestamp;
	if ( ! $timestamp ) {
		return '';
	}
	$gregorian = wp_date( 'Y-m-d' . ( $include_time ? ' H:i' : '' ), $timestamp );
	$parts = explode( ' ', $gregorian );
	$date_parts = array_map( 'intval', explode( '-', $parts[0] ) );
	$gy = $date_parts[0]; $gm = $date_parts[1]; $gd = $date_parts[2];

	$g_days = array( 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 );
	$gy2 = ( $gm > 2 ) ? $gy + 1 : $gy;
	$day_no = 365 * ( $gy - 1600 ) + (int) floor( ( $gy2 - 1600 + 3 ) / 4 )
		- (int) floor( ( $gy2 - 1600 + 99 ) / 100 ) + (int) floor( ( $gy2 - 1600 + 399 ) / 400 );
	$day_no += $g_days[ $gm - 1 ] + $gd - 1;
	if ( $gm > 2 && ( ( $gy % 4 === 0 && $gy % 100 !== 0 ) || $gy % 400 === 0 ) ) {
		$day_no++;
	}
	$j_day_no = $day_no - 79;
	$j_np = (int) floor( $j_day_no / 12053 );
	$j_day_no %= 12053;
	$jy = 979 + 33 * $j_np + 4 * (int) floor( $j_day_no / 1461 );
	$j_day_no %= 1461;
	if ( $j_day_no >= 366 ) {
		$jy += (int) floor( ( $j_day_no - 1 ) / 365 );
		$j_day_no = ( $j_day_no - 1 ) % 365;
	}
	if ( $j_day_no < 186 ) {
		$jm = 1 + (int) floor( $j_day_no / 31 );
		$jd = 1 + ( $j_day_no % 31 );
	} else {
		$jm = 7 + (int) floor( ( $j_day_no - 186 ) / 30 );
		$jd = 1 + ( ( $j_day_no - 186 ) % 30 );
	}
	$output = sprintf( '%04d/%02d/%02d', $jy, $jm, $jd );
	if ( $include_time && isset( $parts[1] ) ) {
		$output .= ' ' . $parts[1];
	}
	return strtr( $output, array( '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹' ) );
}


require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-logger.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-settings.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-api.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-payments.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-orders.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-compatibility.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-sms.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-sms-reports.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-enrollment.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-manual-bundle.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-options.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-checkout.php';
require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-callback.php';

add_action( 'plugins_loaded', 'ld_zibal_init' );

/**
 * Boot the plugin once all plugins are loaded.
 */
function ld_zibal_init() {
	load_plugin_textdomain( 'learndash-zibal-gateway', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

	LD_Zibal_Compatibility::init();
	LD_Zibal_SMS_Reports::init();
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

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]