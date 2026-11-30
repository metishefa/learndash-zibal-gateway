<?php
/** Private, append-only IPPANEL notification submission archive. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class LD_Zibal_SMS_Reports {
    const TYPE = 'ld_zibal_sms';
    public static function init() {
        add_action( 'init', array( __CLASS__, 'register' ) );
        add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
    }
    public static function register() {
        register_post_type( self::TYPE, array(
            'public' => false, 'publicly_queryable' => false,
            'show_ui' => false, 'exclude_from_search' => true,
            'supports' => array(), 'rewrite' => false,
        ) );
    }
    public static function log( $info ) {
        $id = wp_insert_post( array(
            'post_type' => self::TYPE, 'post_status' => 'private',
            'post_title' => sprintf( 'SMS %s - %s', ld_zibal_jalali_date( current_datetime()->getTimestamp(), true ), sanitize_key( $info['kind'] ) ),
        ), true );
        if ( is_wp_error( $id ) || ! $id ) { return; }
        foreach ( array( 'kind', 'recipient', 'phone', 'status', 'provider_id', 'order_id', 'user_id', 'course_id', 'content', 'http_code', 'mode' ) as $key ) {
            if ( isset( $info[$key] ) ) {
                update_post_meta( $id, '_sms_' . $key, is_numeric( $info[$key] ) ? $info[$key] : sanitize_textarea_field( (string) $info[$key] ) );
            }
        }
        $order = isset( $info['order_id'] ) ? absint( $info['order_id'] ) : 0;
        if ( $order && LD_ZIBAL_PAYMENT_CPT === get_post_type( $order ) ) {
            $who = 'admin' === $info['recipient'] ? 'مدیر' : 'دانشجو';
            $note = sprintf( 'SMS (%s / %s): %s; IPPANEL ref: %s; log #%d', $who, sanitize_key( $info['kind'] ), sanitize_key( $info['status'] ), sanitize_text_field( (string) $info['provider_id'] ), $id );
            LD_Zibal_Payments::add_order_note( $order, $note, 0 );
        }
    }
    public static function menu() {
        add_submenu_page( 'learndash-lms', 'SMS Reports', 'SMS Reports', 'manage_options', 'ld-zibal-sms-reports', array( __CLASS__, 'page' ) );
    }
    public static function page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Access denied' ); }
        $search = isset( $_GET['sms_search'] ) ? sanitize_text_field( wp_unslash( $_GET['sms_search'] ) ) : '';
        $kind = isset( $_GET['sms_kind'] ) ? sanitize_key( $_GET['sms_kind'] ) : '';
        $status = isset( $_GET['sms_status'] ) ? sanitize_key( $_GET['sms_status'] ) : '';
        $page = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
        $meta = array( 'relation' => 'AND' );
        if ( $kind ) { $meta[] = array( 'key' => '_sms_kind', 'value' => $kind ); }
        if ( $status ) { $meta[] = array( 'key' => '_sms_status', 'value' => $status ); }
        if ( $search ) { $meta[] = array( 'key' => '_sms_phone', 'value' => $search, 'compare' => 'LIKE' ); }
        $query = new WP_Query( array(
            'post_type' => self::TYPE, 'post_status' => 'private',
            'posts_per_page' => 30, 'paged' => $page,
            'orderby' => 'date', 'order' => 'DESC',
            'meta_query' => $meta,
        ) );
        echo '<div class="wrap"><h1>IPPANEL SMS Reports</h1><p>Archive of submission attempts. Accepted does not mean delivered.</p>';
        echo '<form method="get"><input type="hidden" name="page" value="ld-zibal-sms-reports">';
        echo '<input name="sms_search" placeholder="Search phone" value="' . esc_attr( $search ) . '"> ';
        echo '<select name="sms_kind"><option value="">All message types</option>';
        foreach ( array( 'enrollment'=>'Enrollment', 'admin_enrollment'=>'Admin enrollment', 'manual_order'=>'Manual order' ) as $k=>$label ) {
            echo '<option value="' . esc_attr( $k ) . '"' . selected( $kind, $k, false ) . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select> <select name="sms_status"><option value="">All statuses</option>';
        foreach ( array( 'accepted', 'failed', 'skipped' ) as $v ) {
            echo '<option value="' . esc_attr( $v ) . '"' . selected( $status, $v, false ) . '>' . esc_html( ucfirst( $v ) ) . '</option>';
        }
        echo '</select> <button class="button">Filter</button></form>';
        echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Type</th><th>Recipient</th><th>Number</th><th>Course</th><th>Order</th><th>Status</th><th>Provider reference</th><th>Message / Pattern</th></tr></thead><tbody>';
        foreach ( $query->posts as $post ) {
            $get = function( $key ) use ( $post ) { return get_post_meta( $post->ID, '_sms_' . $key, true ); };
            $oid = absint( $get('order_id') ); $cid = absint( $get('course_id') );
            echo '<tr><td>' . esc_html( ld_zibal_jalali_date( $post->post_date, true ) ) . '</td><td>' . esc_html( $get('kind') ) . '</td><td>' . esc_html( $get('recipient') ) . '</td><td>' . esc_html( $get('phone') ) . '</td><td>' . esc_html( $cid ? get_the_title($cid) : '-' ) . '</td><td>';
            echo $oid ? '<a href="' . esc_url( get_edit_post_link($oid) ) . '">#' . esc_html($oid) . '</a>' : '—';
            echo '</td><td>' . esc_html( $get('status') ) . '</td><td>' . esc_html( $get('provider_id') ) . '</td><td>' . esc_html( $get('content') ) . '</td></tr>';
        }
        if ( ! $query->have_posts() ) { echo '<tr><td colspan="9">No SMS records.</td></tr>'; }
        echo '</tbody></table>';
        $base = add_query_arg( array( 'page'=>'ld-zibal-sms-reports', 'sms_kind'=>$kind, 'sms_status'=>$status, 'sms_search'=>$search, 'paged'=>'%#%' ), admin_url('admin.php') );
        echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( paginate_links( array( 'base'=>$base, 'current'=>$page, 'total'=>max(1,(int)$query->max_num_pages) ) ) ) . '</div></div></div>';
        wp_reset_postdata();
    }
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]