<?php
/**
 * Variable purchase options: "with online support" vs "without support".
 *
 * A course or group can offer two purchase options, each with its own
 * price, set on the course/group edit screen ("Zibal Payment Options"
 * box). When at least one option price is set, the checkout shows the
 * choice and charges the selected option's price; otherwise the plugin
 * keeps its single-price behaviour and charges the LearnDash price.
 *
 * Prices are stored in the currency configured in settings (Toman by
 * default) and converted to Rial at checkout, exactly like the
 * LearnDash price. The chosen option is stored on the payment record
 * and shown on the order screen and in the orders list, so the
 * academy can tell which students bought support.
 *
 * Security note: the option is chosen by the buyer in the checkout
 * form, but the price is never taken from the request. handle_start()
 * re-resolves the price server-side from the stored option prices.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_Options {

	/**
	 * Option slugs.
	 */
	const OPTION_WITHOUT_SUPPORT = 'without_support';
	const OPTION_WITH_SUPPORT    = 'with_support';

	/**
	 * Post meta keys for the per-course option prices, in the
	 * configured currency.
	 */
	const META_WITHOUT_SUPPORT = '_ld_zibal_price_without_support';
	const META_WITH_SUPPORT    = '_ld_zibal_price_with_support';

	/**
	 * Singleton instance.
	 *
	 * @var LD_Zibal_Options|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance and hook the price fields.
	 *
	 * @return LD_Zibal_Options
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			add_action( 'add_meta_boxes', array( self::$instance, 'add_meta_box' ) );
			add_action( 'save_post_sfwd-courses', array( self::$instance, 'save_meta_box' ) );
			add_action( 'save_post_groups', array( self::$instance, 'save_meta_box' ) );
			add_action( 'save_post_sfwd-groups', array( self::$instance, 'save_meta_box' ) );
		}
		return self::$instance;
	}

	/**
	 * The two purchase options, slug => label.
	 *
	 * @return array
	 */
	public static function get_options() {
		return array(
			self::OPTION_WITHOUT_SUPPORT => __( 'بدون پشتیبانی', 'learndash-zibal-gateway' ),
			self::OPTION_WITH_SUPPORT    => __( 'با پشتیبانی آنلاین', 'learndash-zibal-gateway' ),
		);
	}

	/**
	 * Label for one option slug, or an empty string when unknown.
	 *
	 * @param string $option Option slug.
	 * @return string
	 */
	public static function get_option_label( $option ) {
		$options = self::get_options();
		return isset( $options[ $option ] ) ? $options[ $option ] : '';
	}

	/**
	 * Whether a value is one of the two option slugs.
	 *
	 * @param string $option Value to check.
	 * @return bool
	 */
	public static function is_valid_option( $option ) {
		return in_array( $option, array( self::OPTION_WITHOUT_SUPPORT, self::OPTION_WITH_SUPPORT ), true );
	}

	/**
	 * Resolve the purchasable options for a course or group.
	 *
	 * Variable mode is on when at least one option price is set on the
	 * course/group. Each option's price is its own field when set, and
	 * falls back to the LearnDash price otherwise; an option with no
	 * price at all is not offered.
	 *
	 * @param int    $product_id   Course or group ID.
	 * @param string $product_type "course" or "group".
	 * @return array { variable: bool, options: array slug => { label, price } }
	 */
	public static function get_option_prices( $product_id, $product_type ) {
		$base = LD_Zibal_Enrollment::get_product_price( $product_id, $product_type );
		$base_price = (float) $base['price'];

		$stored = array(
			self::OPTION_WITHOUT_SUPPORT => (float) get_post_meta( $product_id, self::META_WITHOUT_SUPPORT, true ),
			self::OPTION_WITH_SUPPORT    => (float) get_post_meta( $product_id, self::META_WITH_SUPPORT, true ),
		);

		$variable = $stored[ self::OPTION_WITHOUT_SUPPORT ] > 0 || $stored[ self::OPTION_WITH_SUPPORT ] > 0;

		$options = array();
		if ( $variable ) {
			foreach ( self::get_options() as $slug => $label ) {
				$price = $stored[ $slug ] > 0 ? $stored[ $slug ] : $base_price;
				if ( $price > 0 ) {
					$options[ $slug ] = array(
						'label' => $label,
						'price' => $price,
					);
				}
			}
			// Both options unpriced (e.g. base price is 0 too): not
			// variable after all; the single-price path handles it.
			if ( empty( $options ) ) {
				$variable = false;
			}
		}

		return array(
			'variable' => $variable,
			'options'  => $options,
		);
	}

	/**
	 * Whether a course or group offers the two-option choice.
	 *
	 * @param int    $product_id   Course or group ID.
	 * @param string $product_type "course" or "group".
	 * @return bool
	 */
	public static function is_variable( $product_id, $product_type ) {
		$resolved = self::get_option_prices( $product_id, $product_type );
		return $resolved['variable'];
	}

	/**
	 * Price of one option in the configured currency, or 0 when the
	 * option is not offered for this product.
	 *
	 * @param int    $product_id   Course or group ID.
	 * @param string $product_type "course" or "group".
	 * @param string $option       Option slug.
	 * @return float
	 */
	public static function get_option_price( $product_id, $product_type, $option ) {
		if ( ! self::is_valid_option( $option ) ) {
			return 0;
		}
		$resolved = self::get_option_prices( $product_id, $product_type );
		return isset( $resolved['options'][ $option ] ) ? (float) $resolved['options'][ $option ]['price'] : 0;
	}

	/**
	 * Currency label for the price fields.
	 *
	 * @return string
	 */
	public static function currency_label() {
		return ( 'IRT' === LD_Zibal_Settings::get( 'price_currency' ) )
			? __( 'Toman', 'learndash-zibal-gateway' )
			: __( 'Rial', 'learndash-zibal-gateway' );
	}

	/**
	 * Register the "Course Variations" box on course/group screens.
	 *
	 * It sits in the main settings column, next to the course's own
	 * price settings, like the Variations tab of a WooCommerce
	 * variable product — not tucked away in the sidebar.
	 */
	public function add_meta_box() {
		add_meta_box(
			'ld-zibal-options',
			__( 'Course Variations', 'learndash-zibal-gateway' ),
			array( $this, 'render_meta_box' ),
			array( 'sfwd-courses', 'groups', 'sfwd-groups' ),
			'normal',
			'high'
		);
	}

	/**
	 * Render the per-course variation prices as a variations table.
	 *
	 * @param WP_Post $post Course or group post.
	 */
	public function render_meta_box( $post ) {
		wp_nonce_field( 'ld_zibal_options_save_' . $post->ID, 'ld_zibal_options_nonce' );

		$type    = LD_Zibal_Enrollment::get_product_type( $post->ID );
		$pricing = $type ? LD_Zibal_Enrollment::get_product_price( $post->ID, $type ) : array( 'price' => 0 );
		$base    = (float) $pricing['price'];
		$label   = self::currency_label();

		echo '<p>' . esc_html__( 'Sell this course in two variations, like a WooCommerce variable product: one price with online support, one without. The buyer picks a variation on the course page and pays its price through Zibal. Leave both empty to charge the single LearnDash price instead.', 'learndash-zibal-gateway' ) . '</p>';
		if ( $base > 0 ) {
			echo '<p>' . sprintf(
				/* translators: %s: LearnDash price with currency label. */
				esc_html__( 'LearnDash price: %s. A variation left empty uses this price.', 'learndash-zibal-gateway' ),
				esc_html( LD_Zibal_Enrollment::format_price( $base ) )
			) . '</p>';
		}

		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Variation', 'learndash-zibal-gateway' ) . '</th><th>' . esc_html__( 'Price', 'learndash-zibal-gateway' ) . ' (' . esc_html( $label ) . ')</th></tr></thead><tbody>';
		foreach ( self::get_options() as $slug => $option_label ) {
			$meta_key = ( self::OPTION_WITH_SUPPORT === $slug ) ? self::META_WITH_SUPPORT : self::META_WITHOUT_SUPPORT;
			$value    = get_post_meta( $post->ID, $meta_key, true );
			$field    = 'ld_zibal_price_' . $slug;
			echo '<tr><td><strong>' . esc_html( $option_label ) . '</strong></td>';
			echo '<td><input type="number" id="' . esc_attr( $field ) . '" name="' . esc_attr( $field ) . '" value="' . esc_attr( $value ) . '" min="0" step="1" style="width:200px;" /></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Save the per-course option prices.
	 *
	 * @param int $post_id Course or group ID.
	 */
	public function save_meta_box( $post_id ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['ld_zibal_options_nonce'] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['ld_zibal_options_nonce'] ) ), 'ld_zibal_options_save_' . $post_id )
		) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$fields = array(
			self::OPTION_WITHOUT_SUPPORT => self::META_WITHOUT_SUPPORT,
			self::OPTION_WITH_SUPPORT    => self::META_WITH_SUPPORT,
		);

		foreach ( $fields as $slug => $meta_key ) {
			$field = 'ld_zibal_price_' . $slug;
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}
			$price = (float) $_POST[ $field ];
			if ( $price > 0 ) {
				update_post_meta( $post_id, $meta_key, $price );
			} else {
				delete_post_meta( $post_id, $meta_key );
			}
		}
	}
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]