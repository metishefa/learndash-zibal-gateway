<?php
/**
 * Multiple course/group items in a single manually created Zibal order.
 * This intentionally does not change the one-product Zibal checkout API.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class LD_Zibal_Manual_Bundle {
    const META = '_ld_zibal_items';

    public static function get_items( $order_id ) {
        $items = get_post_meta( $order_id, self::META, true );
        return is_array( $items ) ? $items : array();
    }

    /** Verify posted product/options and recompute every price server-side. */
    public static function resolve( $raw ) {
        if ( ! is_array( $raw ) || empty( $raw ) || count( $raw ) > 30 ) {
            return new WP_Error( 'invalid_items', 'Please select 1 to 30 course items.' );
        }
        $items = array();
        $seen  = array();
        foreach ( $raw as $entry ) {
            if ( ! is_array( $entry ) ) { return new WP_Error( 'invalid_item', 'Invalid course item.' ); }
            $id = isset( $entry['product_id'] ) ? absint( $entry['product_id'] ) : 0;
            $option = isset( $entry['option'] ) ? sanitize_key( $entry['option'] ) : '';
            $type = LD_Zibal_Enrollment::get_product_type( $id );
            if ( ! $id || ! $type || 'publish' !== get_post_status( $id ) ) {
                return new WP_Error( 'invalid_course', 'One of the selected courses is unavailable.' );
            }
            if ( isset( $seen[ $id ] ) ) {
                return new WP_Error( 'duplicate_course', 'A course can only appear once in an order.' );
            }
            $seen[ $id ] = true;
            $variants = LD_Zibal_Options::get_option_prices( $id, $type );
            $base = LD_Zibal_Enrollment::get_product_price( $id, $type );
            if ( ! in_array( $base['type'], array( 'paynow', 'closed' ), true ) ) {
                return new WP_Error( 'invalid_mode', 'Selected course is not available for purchase.' );
            }
            if ( ! empty( $variants['variable'] ) ) {
                if ( ! isset( $variants['options'][ $option ] ) ) {
                    return new WP_Error( 'invalid_option', 'Select a valid pricing option for each course.' );
                }
                $price = (float) $variants['options'][ $option ]['price'];
            } else {
                if ( '' !== $option ) {
                    return new WP_Error( 'invalid_option', 'This course has no variation options.' );
                }
                $price = (float) $base['price'];
            }
            $rial = LD_Zibal_Settings::price_to_rial( $price );
            if ( $rial <= 0 ) { return new WP_Error( 'unpriced', 'A selected course has no positive price.' ); }
            $items[] = array(
                'product_id' => $id, 'product_type' => $type,
                'option' => $option, 'amount_rial' => $rial,
                'enrolled_by_order' => 0,
            );
        }
        return $items;
    }

    public static function total( $items ) {
        $total = 0;
        foreach ( $items as $item ) {
            $total += (int) $item['amount_rial'];
        }
        return $total;
    }

    public static function enrollment( $order_id, $user_id, $enroll ) {
        $items = self::get_items( $order_id );
        if ( ! $items ) { return null; } // Legacy one-course records use existing logic.
        $all = true;
        foreach ( $items as &$item ) {
            $id = (int) $item['product_id'];
            $type = (string) $item['product_type'];
            if ( $enroll ) {
                $previous = LD_Zibal_Enrollment::user_is_enrolled( $user_id, $id, $type );
                if ( $previous ) {
                    // This order must not claim ownership of an existing enrollment.
                    $confirmed = true;
                } else {
                    $confirmed = LD_Zibal_Enrollment::enroll_user( $user_id, $id, $type, $order_id );
                    if ( $confirmed ) { $item['enrolled_by_order'] = 1; }
                }
                if ( ! $confirmed ) { $all = false; }
            } elseif ( ! empty( $item['enrolled_by_order'] ) ) {
                $confirmed = LD_Zibal_Enrollment::unenroll_user( $user_id, $id, $type );
                if ( $confirmed ) { $item['enrolled_by_order'] = 0; }
                if ( ! $confirmed ) { $all = false; }
            }
        }
        unset( $item );
        update_post_meta( $order_id, self::META, $items );
        return $all;
    }

    public static function render_items( $order_id ) {
        $items = self::get_items( $order_id );
        if ( ! $items ) { return; }
        echo '<h3>Courses in this order</h3><table class="widefat striped"><thead><tr><th>Course / Group</th><th>Option</th><th>Amount</th><th>Enrolled by this order</th></tr></thead><tbody>';
        foreach ( $items as $item ) {
            $option = LD_Zibal_Options::get_option_label( $item['option'] );
            echo '<tr><td>' . esc_html( get_the_title( $item['product_id'] ) ) . '</td><td>' . esc_html( $option ? $option : 'Single price' ) . '</td><td>' . esc_html( number_format_i18n( $item['amount_rial'] ) . ' Rial' ) . '</td><td>' . ( ! empty( $item['enrolled_by_order'] ) ? 'Yes' : 'No' ) . '</td></tr>';
        }
        echo '</tbody><tfoot><tr><th colspan="2">Total</th><th colspan="2">' . esc_html( number_format_i18n( self::total( $items ) ) . ' Rial' ) . '</th></tr></tfoot></table>';
    }
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]