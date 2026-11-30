<?php
/**
 * Payment records.
 *
 * Every checkout attempt is stored as a private custom post type
 * (ld_zibal_payment) with post meta. The stored record is the source of
 * truth at verification time: the gateway response amount and orderId
 * must match it, and a completed record is never processed twice.
 *
 * Statuses: pending, completed, failed, cancelled.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_Payments {

	/**
	 * Meta key prefix.
	 */
	const META_PREFIX = '_ld_zibal_';

	/**
	 * Singleton instance.
	 *
	 * @var LD_Zibal_Payments|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance and hook the post type + admin UI.
	 *
	 * @return LD_Zibal_Payments
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			add_action( 'init', array( self::$instance, 'register_post_type' ) );
			add_filter( 'manage_' . LD_ZIBAL_PAYMENT_CPT . '_posts_columns', array( self::$instance, 'columns' ) );
			add_action( 'manage_' . LD_ZIBAL_PAYMENT_CPT . '_posts_custom_column', array( self::$instance, 'column_content' ), 10, 2 );
		}
		return self::$instance;
	}

	/**
	 * Status labels.
	 *
	 * @return array
	 */
	public static function get_statuses() {
		return array(
			'pending'   => __( 'Pending', 'learndash-zibal-gateway' ),
			'completed' => __( 'Completed', 'learndash-zibal-gateway' ),
			'failed'    => __( 'Failed', 'learndash-zibal-gateway' ),
			'cancelled' => __( 'Cancelled', 'learndash-zibal-gateway' ),
		);
	}

	/**
	 * Register the private payment post type.
	 */
	public function register_post_type() {
		register_post_type(
			LD_ZIBAL_PAYMENT_CPT,
			array(
				'labels'              => array(
					'name'          => __( 'Zibal Payments', 'learndash-zibal-gateway' ),
					'singular_name' => __( 'Zibal Payment', 'learndash-zibal-gateway' ),
					'menu_name'     => __( 'Zibal Payments', 'learndash-zibal-gateway' ),
				),
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => 'learndash-lms',
				'show_in_admin_bar'   => false,
				'show_in_nav_menus'   => false,
				'supports'            => array(),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
				'capabilities'        => array(
					'create_posts' => 'do_not_allow',
				),
				'has_archive'         => false,
				'exclude_from_search' => true,
				'publicly_queryable'  => false,
			)
		);
	}

	/**
	 * Create a pending payment record.
	 *
	 * @param array $args {
	 *     @type int    $user_id       Buyer user ID.
	 *     @type int    $product_id    Course or group ID.
	 *     @type string $product_type  "course" or "group".
	 *     @type int    $amount_rial   Amount in Rial sent to Zibal.
	 *     @type string $order_id      Local order identifier.
	 *     @type string $option        Purchase option slug ('' for single-price).
	 *     @type int    $test_mode     1 for test payments, 0 for live.
	 * }
	 * @return int|WP_Error Post ID, or WP_Error.
	 */
	public static function create_pending( $args ) {
		$post_id = wp_insert_post(
			array(
				'post_type'   => LD_ZIBAL_PAYMENT_CPT,
				'post_status' => 'publish',
				'post_title'  => isset( $args['order_id'] ) ? sanitize_text_field( $args['order_id'] ) : '',
				'post_author' => isset( $args['user_id'] ) ? (int) $args['user_id'] : 0,
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		self::update_meta( $post_id, 'user_id', (int) $args['user_id'] );
		self::update_meta( $post_id, 'product_id', (int) $args['product_id'] );
		self::update_meta( $post_id, 'product_type', $args['product_type'] );
		self::update_meta( $post_id, 'amount_rial', (int) $args['amount_rial'] );
		self::update_meta( $post_id, 'order_id', (string) $args['order_id'] );
		self::update_meta( $post_id, 'option', isset( $args['option'] ) ? sanitize_key( $args['option'] ) : '' );
		self::update_meta( $post_id, 'status', 'pending' );
		self::update_meta( $post_id, 'test_mode', ! empty( $args['test_mode'] ) ? 1 : 0 );
		self::update_meta( $post_id, 'enrolled', 0 );
		self::update_meta( $post_id, 'manual', 0 );

		$note = __( 'Order created. Waiting for payment at the Zibal gateway.', 'learndash-zibal-gateway' );
		if ( ! empty( $args['option'] ) ) {
			$note = sprintf(
				/* translators: %s: purchase option label. */
				__( 'Order created. Option: %s. Waiting for payment at the Zibal gateway.', 'learndash-zibal-gateway' ),
				LD_Zibal_Options::get_option_label( $args['option'] )
			);
		}
		self::add_order_note( $post_id, $note, 0 );

		return $post_id;
	}

	/**
	 * Create an order manually from the admin "Add Order" screen.
	 *
	 * Manual orders never touch the gateway: there is no track ID and no
	 * verification. They exist to record payments taken outside Zibal
	 * (for example a bank transfer) while still enrolling the student
	 * when the order is completed.
	 *
	 * @param array $args {
	 *     @type int    $user_id       Buyer user ID.
	 *     @type int    $product_id    Course or group ID.
	 *     @type string $product_type  "course" or "group".
	 *     @type int    $amount_rial   Amount in Rial.
	 *     @type string $order_id      Local order identifier.
	 *     @type string $option        Purchase option slug ('' for single-price).
	 *     @type string $status        Initial status: "pending" or "completed".
	 *     @type int    $author_id     Admin user creating the order.
	 * }
	 * @return int|WP_Error Post ID, or WP_Error.
	 */
	public static function create_manual( $args ) {
		$post_id = wp_insert_post(
			array(
				'post_type'   => LD_ZIBAL_PAYMENT_CPT,
				'post_status' => 'publish',
				'post_title'  => '',
				'post_author' => isset( $args['author_id'] ) ? (int) $args['author_id'] : 0,
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		self::update_meta( $post_id, 'user_id', (int) $args['user_id'] );
		self::update_meta( $post_id, 'product_id', (int) $args['product_id'] );
		self::update_meta( $post_id, 'product_type', $args['product_type'] );
		self::update_meta( $post_id, 'amount_rial', (int) $args['amount_rial'] );
		self::update_meta( $post_id, 'order_id', (string) $post_id );
		self::update_meta( $post_id, 'option', isset( $args['option'] ) ? sanitize_key( $args['option'] ) : '' );
		self::update_meta( $post_id, 'status', $args['status'] );
		self::update_meta( $post_id, 'test_mode', 0 );
		self::update_meta( $post_id, 'enrolled', 0 );
		self::update_meta( $post_id, 'manual', 1 );

		// Manual orders use the standard WordPress post ID as their order number.
		wp_update_post( array( 'ID' => $post_id, 'post_title' => (string) $post_id ) );

		$note = __( 'Order created manually by an administrator (no gateway payment).', 'learndash-zibal-gateway' );
		if ( ! empty( $args['option'] ) ) {
			$note .= ' ' . sprintf(
				/* translators: %s: purchase option label. */
				__( 'Option: %s.', 'learndash-zibal-gateway' ),
				LD_Zibal_Options::get_option_label( $args['option'] )
			);
		}
		self::add_order_note(
			$post_id,
			$note,
			isset( $args['author_id'] ) ? (int) $args['author_id'] : 0
		);

		return $post_id;
	}

	/**
	 * Get the order notes for a payment, oldest first.
	 *
	 * @param int $post_id Post ID.
	 * @return array List of arrays: time, author (0 = system), note.
	 */
	public static function get_order_notes( $post_id ) {
		$notes = get_post_meta( $post_id, self::META_PREFIX . 'order_notes', true );
		return is_array( $notes ) ? $notes : array();
	}

	/**
	 * Append an order note. Only the most recent 50 notes are kept.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $note      Note text.
	 * @param int    $author_id User ID of the author, 0 for system notes.
	 */
	public static function add_order_note( $post_id, $note, $author_id = 0 ) {
		$notes   = self::get_order_notes( $post_id );
		$notes[] = array(
			'time'   => current_time( 'mysql' ),
			'author' => (int) $author_id,
			'note'   => (string) $note,
		);
		$notes = array_slice( $notes, -50 );
		self::update_meta( $post_id, 'order_notes', $notes );
	}

	/**
	 * Find a payment by Zibal track ID.
	 *
	 * @param int|string $track_id Track ID.
	 * @return WP_Post|null
	 */
	public static function find_by_track_id( $track_id ) {
		$posts = get_posts(
			array(
				'post_type'      => LD_ZIBAL_PAYMENT_CPT,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'meta_key'       => self::META_PREFIX . 'track_id',
				'meta_value'     => (string) $track_id,
			)
		);
		return ! empty( $posts ) ? $posts[0] : null;
	}

	/**
	 * Find a payment by local order ID.
	 *
	 * @param string $order_id Order ID.
	 * @return WP_Post|null
	 */
	public static function find_by_order_id( $order_id ) {
		$posts = get_posts(
			array(
				'post_type'      => LD_ZIBAL_PAYMENT_CPT,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'meta_key'       => self::META_PREFIX . 'order_id',
				'meta_value'     => (string) $order_id,
			)
		);
		return ! empty( $posts ) ? $posts[0] : null;
	}

	/**
	 * Get one payment meta value.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key without prefix.
	 * @return mixed
	 */
	public static function get_meta( $post_id, $key ) {
		return get_post_meta( $post_id, self::META_PREFIX . $key, true );
	}

	/**
	 * Update one payment meta value.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key without prefix.
	 * @param mixed  $value   Value.
	 */
	public static function update_meta( $post_id, $key, $value ) {
		update_post_meta( $post_id, self::META_PREFIX . $key, $value );
	}

	/**
	 * Get the payment status.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function get_status( $post_id ) {
		$status = self::get_meta( $post_id, 'status' );
		return $status ? (string) $status : 'pending';
	}

	/**
	 * Set the payment status.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  New status.
	 */
	public static function set_status( $post_id, $status ) {
		self::update_meta( $post_id, 'status', $status );
	}

	/**
	 * Mark a payment completed with the verify response data.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $verify  Decoded /v1/verify response.
	 */
	public static function mark_completed( $post_id, $verify ) {
		self::set_status( $post_id, 'completed' );
		if ( isset( $verify['refNumber'] ) ) {
			self::update_meta( $post_id, 'ref_number', (string) $verify['refNumber'] );
		}
		if ( isset( $verify['cardNumber'] ) ) {
			self::update_meta( $post_id, 'card_number', (string) $verify['cardNumber'] );
		}
		if ( isset( $verify['paidAt'] ) ) {
			self::update_meta( $post_id, 'paid_at', (string) $verify['paidAt'] );
		}
		if ( isset( $verify['result'] ) ) {
			self::update_meta( $post_id, 'result_code', (int) $verify['result'] );
		}
		self::update_meta( $post_id, 'verify_raw', wp_json_encode( $verify ) );
	}

	/**
	 * Mark a payment failed or cancelled with a reason.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  "failed" or "cancelled".
	 * @param string $reason  Human-readable reason.
	 */
	public static function mark_failed( $post_id, $status, $reason ) {
		self::set_status( $post_id, $status );
		self::update_meta( $post_id, 'failure_reason', (string) $reason );
		self::add_order_note(
			$post_id,
			sprintf(
				/* translators: %s: failure reason. */
				__( 'Payment ended without success: %s', 'learndash-zibal-gateway' ),
				$reason
			),
			0
		);
	}

	/**
	 * Admin list columns.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function columns( $columns ) {
		return array(
			'cb'        => $columns['cb'],
			'title'     => __( 'Order', 'learndash-zibal-gateway' ),
			'user'      => __( 'Student', 'learndash-zibal-gateway' ),
			'product'   => __( 'Course / Group', 'learndash-zibal-gateway' ),
			'option'    => __( 'Option', 'learndash-zibal-gateway' ),
			'amount'    => __( 'Amount', 'learndash-zibal-gateway' ),
			'status'    => __( 'Status', 'learndash-zibal-gateway' ),
			'track_id'  => __( 'Track ID', 'learndash-zibal-gateway' ),
			'date'      => $columns['date'],
		);
	}

	/**
	 * Admin list column content.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 */
	public function column_content( $column, $post_id ) {
		switch ( $column ) {
			case 'user':
				$user_id = (int) self::get_meta( $post_id, 'user_id' );
				$user    = get_user_by( 'id', $user_id );
				if ( $user ) {
					$profile = get_edit_user_link( $user_id );
					echo '<a href="' . esc_url( $profile ) . '">' . esc_html( $user->display_name ) . '</a>';
					echo '<br /><span class="description">' . esc_html( $user->user_email ) . '</span>';
				} else {
					echo '&mdash;';
				}
				break;

			case 'product':
				$product_id = (int) self::get_meta( $post_id, 'product_id' );
				$title      = get_the_title( $product_id );
				$edit_link  = get_edit_post_link( $product_id );
				if ( $title && $edit_link ) {
					echo '<a href="' . esc_url( $edit_link ) . '">' . esc_html( $title ) . '</a>';
				} elseif ( $title ) {
					echo esc_html( $title );
				} else {
					echo '&mdash;';
				}
				break;

			case 'option':
				$option_label = LD_Zibal_Options::get_option_label( (string) self::get_meta( $post_id, 'option' ) );
				echo '' !== $option_label ? esc_html( $option_label ) : '&mdash;';
				break;

			case 'amount':
				$rial = (int) self::get_meta( $post_id, 'amount_rial' );
				echo esc_html( number_format_i18n( $rial ) . ' ' . __( 'Rial', 'learndash-zibal-gateway' ) );
				if ( self::get_meta( $post_id, 'test_mode' ) ) {
					echo ' <span class="description">(' . esc_html__( 'test', 'learndash-zibal-gateway' ) . ')</span>';
				}
				break;

			case 'status':
				$statuses = self::get_statuses();
				$status   = self::get_status( $post_id );
				echo esc_html( isset( $statuses[ $status ] ) ? $statuses[ $status ] : $status );
				if ( 'completed' === $status && ! self::get_meta( $post_id, 'enrolled' ) ) {
					echo '<br /><span style="color:#b32d2e;">' . esc_html__( 'Enrollment needs attention', 'learndash-zibal-gateway' ) . '</span>';
				}
				break;

			case 'track_id':
				$track_id = self::get_meta( $post_id, 'track_id' );
				echo $track_id ? esc_html( $track_id ) : '&mdash;';
				break;
		}
	}
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]