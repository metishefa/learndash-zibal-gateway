<?php
/**
 * Compatibility with LD Dashboard when WooCommerce is disabled.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class LD_Zibal_Compatibility {
    /**
     * LD Dashboard calls wc_get_orders() from this callback without verifying
     * WooCommerce is loaded. Detach only that callback, leaving all other
     * LearnDash enrollment bookkeeping intact.
     */
    public static function guard_dashboard_earnings() {
        if ( function_exists( 'wc_get_orders' ) ) {
            return;
        }
        global $wp_filter;
        $hook = 'learndash_update_course_access';
        if ( empty( $wp_filter[ $hook ] ) || ! ( $wp_filter[ $hook ] instanceof WP_Hook ) ) {
            return;
        }
        foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
            foreach ( $callbacks as $callback ) {
                $fn = $callback['function'];
                if ( ! is_array( $fn ) || count( $fn ) < 2 ||
                    'ld_dashboard_update_author_earning' !== $fn[1] ) {
                    continue;
                }
                $class = is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0];
                if ( 'Ld_Dashboard_Public' === $class ) {
                    remove_action( $hook, $fn, $priority );
                    LD_Zibal_Logger::log( 'Skipped LD Dashboard WooCommerce-only earnings callback because WooCommerce is unavailable.' );
                }
            }
        }
    }

    public static function init() {
        add_filter( 'show_admin_bar', array( __CLASS__, 'hide_student_toolbar' ), 99 );
        add_action( 'admin_init', array( __CLASS__, 'redirect_student_dashboard' ), 1 );
    }

    private static function is_student() {
        if ( ! is_user_logged_in() ) { return false; }
        $user = wp_get_current_user();
        if ( ! $user || ! $user->exists() || user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_options' ) ) {
            return false; // Preserve administrators, instructors, editors and staff.
        }
        return (bool) array_intersect( array( 'customer', 'subscriber' ), (array) $user->roles );
    }

    public static function hide_student_toolbar( $show ) {
        return self::is_student() ? false : $show;
    }

    public static function redirect_student_dashboard() {
        if ( ! self::is_student() || wp_doing_ajax() || wp_doing_cron() ) { return; }
        global $pagenow;
        // Keep AJAX, admin-post, async uploads and other integration endpoints working.
        if ( in_array( $pagenow, array( 'admin-ajax.php', 'admin-post.php', 'async-upload.php' ), true ) ) { return; }
        wp_safe_redirect( home_url( '/' ) );
        exit;
    }
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]