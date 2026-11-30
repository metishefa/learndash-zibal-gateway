<?php
/**
 * Order management admin UI for Zibal payments.
 *
 * The payment records (ld_zibal_payment) are managed like WooCommerce
 * orders: an order screen with customer, course, payment and notes
 * boxes, an editable status that stays in sync with LearnDash
 * enrollment, row actions on the list, a status filter, and a manual
 * "Add Order" screen for payments taken outside the gateway.
 *
 * The financial facts of a gateway payment (buyer, course, amount,
 * track ID) are intentionally not editable: they are the values the
 * Zibal verification matched. Status, notes and enrollment actions
 * are editable instead. To correct a wrong amount, trash the order
 * and create a manual one.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_Orders {

	/**
	 * Singleton instance.
	 *
	 * @var LD_Zibal_Orders|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance and hook the order admin UI.
	 *
	 * @return LD_Zibal_Orders
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			add_action( 'add_meta_boxes', array( self::$instance, 'add_meta_boxes' ) );
			add_action( 'save_post_' . LD_ZIBAL_PAYMENT_CPT, array( self::$instance, 'handle_save' ), 10, 3 );
			add_action( 'admin_menu', array( self::$instance, 'add_menu' ) );
			add_action( 'admin_post_ld_zibal_order_action', array( self::$instance, 'handle_order_action' ) );
			add_action( 'admin_post_ld_zibal_add_order', array( self::$instance, 'handle_add_order' ) );
			add_filter( 'post_row_actions', array( self::$instance, 'row_actions' ), 10, 2 );
			add_action( 'restrict_manage_posts', array( self::$instance, 'status_filter' ) );
			add_action( 'pre_get_posts', array( self::$instance, 'filter_query' ) );
			add_action( 'admin_notices', array( self::$instance, 'admin_notices' ) );
		}
		return self::$instance;
	}

	/**
	 * Change an order status, keeping enrollment in sync.
	 *
	 * Moving to "completed" enrolls the student; moving away from
	 * "completed" to failed/cancelled removes the access this order
	 * granted. Every change is written to the order notes.
	 *
	 * @param int    $post_id    Order post ID.
	 * @param string $new_status New status slug.
	 * @param int    $actor_id   User ID performing the change, 0 for system.
	 * @return bool True when the status actually changed.
	 */
	public static function transition_status( $post_id, $new_status, $actor_id = 0 ) {
		$statuses = LD_Zibal_Payments::get_statuses();
		if ( ! isset( $statuses[ $new_status ] ) ) {
			return false;
		}

		$old_status = LD_Zibal_Payments::get_status( $post_id );
		if ( $new_status === $old_status ) {
			return false;
		}

		LD_Zibal_Payments::set_status( $post_id, $new_status );

		$note = sprintf(
			/* translators: 1: old status label, 2: new status label. */
			__( 'Status changed from %1$s to %2$s.', 'learndash-zibal-gateway' ),
			$statuses[ $old_status ],
			$statuses[ $new_status ]
		);

		$user_id      = (int) LD_Zibal_Payments::get_meta( $post_id, 'user_id' );
		$product_id   = (int) LD_Zibal_Payments::get_meta( $post_id, 'product_id' );
		$product_type = (string) LD_Zibal_Payments::get_meta( $post_id, 'product_type' );

		if ( 'completed' === $new_status ) {
			$enrolled = LD_Zibal_Enrollment::enroll_user( $user_id, $product_id, $product_type );
			LD_Zibal_Payments::update_meta( $post_id, 'enrolled', $enrolled ? 1 : 0 );
			$note .= $enrolled
				? ' ' . __( 'Student enrolled.', 'learndash-zibal-gateway' )
				: ' ' . __( 'Enrollment could not be confirmed.', 'learndash-zibal-gateway' );
		} elseif ( 'completed' === $old_status && in_array( $new_status, array( 'failed', 'cancelled' ), true ) ) {
			if ( LD_Zibal_Payments::get_meta( $post_id, 'enrolled' ) ) {
				$removed = LD_Zibal_Enrollment::unenroll_user( $user_id, $product_id, $product_type );
				LD_Zibal_Payments::update_meta( $post_id, 'enrolled', 0 );
				$note .= $removed
					? ' ' . __( 'Course access removed.', 'learndash-zibal-gateway' )
					: ' ' . __( 'Course access could not be removed automatically; check the student profile.', 'learndash-zibal-gateway' );
			}
		}

		LD_Zibal_Payments::add_order_note( $post_id, $note, $actor_id );
		return true;
	}

	/**
	 * Register the order screen meta boxes.
	 */
	public function add_meta_boxes() {
		add_meta_box(
			'ld-zibal-order-details',
			__( 'Order Details', 'learndash-zibal-gateway' ),
			array( $this, 'render_order_details' ),
			LD_ZIBAL_PAYMENT_CPT,
			'normal',
			'high'
		);
		add_meta_box(
			'ld-zibal-order-customer',
			__( 'Customer', 'learndash-zibal-gateway' ),
			array( $this, 'render_customer' ),
			LD_ZIBAL_PAYMENT_CPT,
			'normal',
			'default'
		);
		add_meta_box(
			'ld-zibal-order-product',
			__( 'Course / Group', 'learndash-zibal-gateway' ),
			array( $this, 'render_product' ),
			LD_ZIBAL_PAYMENT_CPT,
			'normal',
			'default'
		);
		add_meta_box(
			'ld-zibal-order-payment',
			__( 'Payment', 'learndash-zibal-gateway' ),
			array( $this, 'render_payment' ),
			LD_ZIBAL_PAYMENT_CPT,
			'normal',
			'default'
		);
		add_meta_box(
			'ld-zibal-order-notes',
			__( 'Order Notes', 'learndash-zibal-gateway' ),
			array( $this, 'render_notes' ),
			LD_ZIBAL_PAYMENT_CPT,
			'normal',
			'default'
		);
		add_meta_box(
			'ld-zibal-order-actions',
			__( 'Order Actions', 'learndash-zibal-gateway' ),
			array( $this, 'render_actions' ),
			LD_ZIBAL_PAYMENT_CPT,
			'side',
			'default'
		);
	}

	/**
	 * Render a label/value table.
	 *
	 * @param array $rows Label => already-escaped HTML value.
	 */
	private static function render_rows( $rows ) {
		echo '<table class="widefat striped"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th style="width:200px;text-align:left;">' . esc_html( $label ) . '</th><td>' . $value . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Order Details box: editable status + order facts.
	 *
	 * @param WP_Post $post Order post.
	 */
	public function render_order_details( $post ) {
		wp_nonce_field( 'ld_zibal_order_save_' . $post->ID, 'ld_zibal_order_nonce' );

		$statuses = LD_Zibal_Payments::get_statuses();
		$status   = LD_Zibal_Payments::get_status( $post->ID );

		echo '<p><label for="ld_zibal_order_status"><strong>' . esc_html__( 'Status', 'learndash-zibal-gateway' ) . '</strong></label><br />';
		echo '<select id="ld_zibal_order_status" name="ld_zibal_order_status">';
		foreach ( $statuses as $slug => $label ) {
			echo '<option value="' . esc_attr( $slug ) . '" ' . selected( $status, $slug, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		echo '<p class="description">' . esc_html__( 'Changing the status to Completed enrolls the student; moving a completed order to Failed or Cancelled removes the access this order granted.', 'learndash-zibal-gateway' ) . '</p>';

		$rial = (int) LD_Zibal_Payments::get_meta( $post->ID, 'amount_rial' );
		$option_label = LD_Zibal_Options::get_option_label( (string) LD_Zibal_Payments::get_meta( $post->ID, 'option' ) );
		self::render_rows(
			array(
				__( 'Order ID', 'learndash-zibal-gateway' )   => esc_html( (string) LD_Zibal_Payments::get_meta( $post->ID, 'order_id' ) ),
				__( 'Date', 'learndash-zibal-gateway' )       => esc_html( get_the_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $post ) ),
				__( 'Gateway', 'learndash-zibal-gateway' )    => esc_html__( 'Zibal', 'learndash-zibal-gateway' ),
				__( 'Option', 'learndash-zibal-gateway' )     => '' !== $option_label ? esc_html( $option_label ) : '&mdash;',
				__( 'Amount', 'learndash-zibal-gateway' )     => esc_html( number_format_i18n( $rial ) . ' ' . __( 'Rial', 'learndash-zibal-gateway' ) . ' (' . number_format_i18n( $rial / 10 ) . ' ' . __( 'Toman', 'learndash-zibal-gateway' ) . ')' ),
				__( 'Test mode', 'learndash-zibal-gateway' )  => LD_Zibal_Payments::get_meta( $post->ID, 'test_mode' ) ? esc_html__( 'Yes', 'learndash-zibal-gateway' ) : esc_html__( 'No', 'learndash-zibal-gateway' ),
				__( 'Manual order', 'learndash-zibal-gateway' ) => LD_Zibal_Payments::get_meta( $post->ID, 'manual' ) ? esc_html__( 'Yes', 'learndash-zibal-gateway' ) : esc_html__( 'No', 'learndash-zibal-gateway' ),
				__( 'Enrolled', 'learndash-zibal-gateway' )   => LD_Zibal_Payments::get_meta( $post->ID, 'enrolled' ) ? esc_html__( 'Yes', 'learndash-zibal-gateway' ) : esc_html__( 'No', 'learndash-zibal-gateway' ),
			)
		);
	}

	/**
	 * Customer box.
	 *
	 * @param WP_Post $post Order post.
	 */
	public function render_customer( $post ) {
		$user_id = (int) LD_Zibal_Payments::get_meta( $post->ID, 'user_id' );
		$user    = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			echo '<p>' . esc_html__( 'The customer account no longer exists.', 'learndash-zibal-gateway' ) . '</p>';
			return;
		}

		$profile = get_edit_user_link( $user_id );
		$mobile  = self::customer_mobile( $user );

		self::render_rows(
			array(
				__( 'Name', 'learndash-zibal-gateway' )       => '<a href="' . esc_url( $profile ) . '">' . esc_html( $user->display_name ) . '</a>',
				__( 'Email', 'learndash-zibal-gateway' )      => '<a href="mailto:' . esc_attr( $user->user_email ) . '">' . esc_html( $user->user_email ) . '</a>',
				__( 'Mobile', 'learndash-zibal-gateway' )     => '' !== $mobile ? esc_html( $mobile ) : '&mdash;',
				__( 'Username', 'learndash-zibal-gateway' )   => esc_html( $user->user_login ),
				__( 'User ID', 'learndash-zibal-gateway' )    => esc_html( (string) $user_id ),
				__( 'Registered', 'learndash-zibal-gateway' ) => esc_html( date_i18n( get_option( 'date_format' ), strtotime( $user->user_registered ) ) ),
			)
		);
	}

	/**
	 * Best-effort mobile number for a user.
	 *
	 * DIGITS-style sites store the phone in user meta or use it as the
	 * login; both are checked. Empty when nothing is found.
	 *
	 * @param WP_User $user User object.
	 * @return string
	 */
	private static function customer_mobile( $user ) {
		foreach ( array( 'digits_phone_no', 'digits_phone', 'billing_phone' ) as $key ) {
			$value = get_user_meta( $user->ID, $key, true );
			if ( '' !== (string) $value ) {
				return (string) $value;
			}
		}
		if ( preg_match( '/^09\d{9}$/', $user->user_login ) ) {
			return $user->user_login;
		}
		return '';
	}

	/**
	 * Course / Group box.
	 *
	 * @param WP_Post $post Order post.
	 */
	public function render_product( $post ) {
		$product_id   = (int) LD_Zibal_Payments::get_meta( $post->ID, 'product_id' );
		$product_type = (string) LD_Zibal_Payments::get_meta( $post->ID, 'product_type' );
		$user_id      = (int) LD_Zibal_Payments::get_meta( $post->ID, 'user_id' );
		$title        = get_the_title( $product_id );

		if ( ! $title ) {
			echo '<p>' . esc_html__( 'The course or group no longer exists.', 'learndash-zibal-gateway' ) . '</p>';
			return;
		}

		$edit_link = get_edit_post_link( $product_id );
		$view_link = get_permalink( $product_id );
		$price     = LD_Zibal_Enrollment::get_product_price( $product_id, $product_type );
		$enrolled  = LD_Zibal_Enrollment::user_is_enrolled( $user_id, $product_id, $product_type );

		$price_display = LD_Zibal_Enrollment::format_price( $price['price'] );
		$option_data   = LD_Zibal_Options::get_option_prices( $product_id, $product_type );
		if ( $option_data['variable'] ) {
			$parts = array();
			foreach ( $option_data['options'] as $option ) {
				$parts[] = $option['label'] . ': ' . LD_Zibal_Enrollment::format_price( $option['price'] );
			}
			$price_display = implode( ' — ', $parts );
		}

		self::render_rows(
			array(
				__( 'Title', 'learndash-zibal-gateway' )       => '<a href="' . esc_url( $edit_link ) . '">' . esc_html( $title ) . '</a>'
					. ( $view_link ? ' (<a href="' . esc_url( $view_link ) . '">' . esc_html__( 'View', 'learndash-zibal-gateway' ) . '</a>)' : '' ),
				__( 'Type', 'learndash-zibal-gateway' )        => esc_html( 'group' === $product_type ? __( 'Group', 'learndash-zibal-gateway' ) : __( 'Course', 'learndash-zibal-gateway' ) ),
				__( 'Current price', 'learndash-zibal-gateway' ) => esc_html( $price_display ),
				__( 'Student enrolled now', 'learndash-zibal-gateway' ) => $enrolled
					? esc_html__( 'Yes', 'learndash-zibal-gateway' )
					: esc_html__( 'No', 'learndash-zibal-gateway' ),
			)
		);
	}

	/**
	 * Payment box: gateway facts + raw verify response.
	 *
	 * @param WP_Post $post Order post.
	 */
	public function render_payment( $post ) {
		$verify_raw = (string) LD_Zibal_Payments::get_meta( $post->ID, 'verify_raw' );

		self::render_rows(
			array(
				__( 'Track ID', 'learndash-zibal-gateway' )    => esc_html( (string) LD_Zibal_Payments::get_meta( $post->ID, 'track_id' ) ),
				__( 'Reference number', 'learndash-zibal-gateway' ) => esc_html( (string) LD_Zibal_Payments::get_meta( $post->ID, 'ref_number' ) ),
				__( 'Card number', 'learndash-zibal-gateway' ) => esc_html( (string) LD_Zibal_Payments::get_meta( $post->ID, 'card_number' ) ),
				__( 'Paid at', 'learndash-zibal-gateway' )     => esc_html( (string) LD_Zibal_Payments::get_meta( $post->ID, 'paid_at' ) ),
				__( 'Result code', 'learndash-zibal-gateway' ) => esc_html( (string) LD_Zibal_Payments::get_meta( $post->ID, 'result_code' ) ),
				__( 'Failure reason', 'learndash-zibal-gateway' ) => esc_html( (string) LD_Zibal_Payments::get_meta( $post->ID, 'failure_reason' ) ),
			)
		);

		if ( '' !== $verify_raw ) {
			$decoded = json_decode( $verify_raw, true );
			$pretty  = is_array( $decoded )
				? wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE )
				: $verify_raw;
			echo '<details><summary>' . esc_html__( 'Zibal verify response', 'learndash-zibal-gateway' ) . '</summary>';
			echo '<pre style="white-space:pre-wrap;word-break:break-word;">' . esc_html( (string) $pretty ) . '</pre></details>';
		}
	}

	/**
	 * Order Notes box: history + add-a-note field.
	 *
	 * @param WP_Post $post Order post.
	 */
	public function render_notes( $post ) {
		$notes = LD_Zibal_Payments::get_order_notes( $post->ID );

		if ( empty( $notes ) ) {
			echo '<p>' . esc_html__( 'No notes yet.', 'learndash-zibal-gateway' ) . '</p>';
		} else {
			echo '<ul>';
			foreach ( array_reverse( $notes ) as $entry ) {
				$author = ! empty( $entry['author'] ) ? get_user_by( 'id', (int) $entry['author'] ) : null;
				$name   = $author ? $author->display_name : __( 'System', 'learndash-zibal-gateway' );
				echo '<li><strong>' . esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $entry['time'] ) ) )
					. ' &mdash; ' . esc_html( $name ) . ':</strong><br />'
					. esc_html( $entry['note'] ) . '</li>';
			}
			echo '</ul>';
		}

		echo '<p><label for="ld_zibal_new_note"><strong>' . esc_html__( 'Add a note', 'learndash-zibal-gateway' ) . '</strong></label><br />';
		echo '<textarea id="ld_zibal_new_note" name="ld_zibal_new_note" rows="3" cols="60" style="width:100%;"></textarea></p>';
		echo '<p class="description">' . esc_html__( 'The note is saved when you click Update.', 'learndash-zibal-gateway' ) . '</p>';
	}

	/**
	 * Order Actions side box.
	 *
	 * @param WP_Post $post Order post.
	 */
	public function render_actions( $post ) {
		$status     = LD_Zibal_Payments::get_status( $post->ID );
		$user_id    = (int) LD_Zibal_Payments::get_meta( $post->ID, 'user_id' );
		$product_id = (int) LD_Zibal_Payments::get_meta( $post->ID, 'product_id' );
		$type       = (string) LD_Zibal_Payments::get_meta( $post->ID, 'product_type' );

		if ( 'pending' === $status && LD_Zibal_Payments::get_meta( $post->ID, 'track_id' ) ) {
			$url = wp_nonce_url(
				admin_url( 'admin-post.php?action=ld_zibal_admin_verify&payment_id=' . $post->ID ),
				'ld_zibal_admin_verify_' . $post->ID
			);
			echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Verify now with Zibal', 'learndash-zibal-gateway' ) . '</a></p>';
		}

		$enrolled = LD_Zibal_Enrollment::user_is_enrolled( $user_id, $product_id, $type );
		$base     = admin_url( 'admin-post.php?action=ld_zibal_order_action&payment_id=' . $post->ID );

		if ( $enrolled ) {
			$url = wp_nonce_url( $base . '&sub=unenroll', 'ld_zibal_order_action_' . $post->ID );
			echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Remove course access', 'learndash-zibal-gateway' ) . '</a></p>';
		} else {
			$url = wp_nonce_url( $base . '&sub=enroll', 'ld_zibal_order_action_' . $post->ID );
			echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Enroll student', 'learndash-zibal-gateway' ) . '</a></p>';
		}

		echo '<p class="description">' . esc_html__( 'Enrollment actions take effect immediately. Status changes and notes are saved with Update.', 'learndash-zibal-gateway' ) . '</p>';
	}

	/**
	 * Save the order screen: status change + new note.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @param bool    $update  Whether this is an update.
	 */
	public function handle_save( $post_id, $post, $update ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['ld_zibal_order_nonce'] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['ld_zibal_order_nonce'] ) ), 'ld_zibal_order_save_' . $post_id )
		) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$actor = get_current_user_id();

		if ( isset( $_POST['ld_zibal_order_status'] ) ) {
			$new_status = sanitize_key( wp_unslash( $_POST['ld_zibal_order_status'] ) );
			self::transition_status( $post_id, $new_status, $actor );
		}

		if ( ! empty( $_POST['ld_zibal_new_note'] ) ) {
			$note = sanitize_textarea_field( wp_unslash( $_POST['ld_zibal_new_note'] ) );
			if ( '' !== $note ) {
				LD_Zibal_Payments::add_order_note( $post_id, $note, $actor );
			}
		}

		// Keep the list title equal to the order ID.
		$order_id = (string) LD_Zibal_Payments::get_meta( $post_id, 'order_id' );
		if ( '' !== $order_id && $post->post_title !== $order_id ) {
			remove_action( 'save_post_' . LD_ZIBAL_PAYMENT_CPT, array( $this, 'handle_save' ), 10 );
			wp_update_post(
				array(
					'ID'         => $post_id,
					'post_title' => $order_id,
				)
			);
			add_action( 'save_post_' . LD_ZIBAL_PAYMENT_CPT, array( $this, 'handle_save' ), 10, 3 );
		}
	}

	/**
	 * Handle order row/side actions: complete, cancel, enroll, unenroll.
	 */
	public function handle_order_action() {
		$payment_id = isset( $_GET['payment_id'] ) ? (int) $_GET['payment_id'] : 0;
		$sub        = isset( $_GET['sub'] ) ? sanitize_key( wp_unslash( $_GET['sub'] ) ) : '';

		if ( ! $payment_id || ! current_user_can( 'edit_post', $payment_id ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'learndash-zibal-gateway' ), 403 );
		}

		check_admin_referer( 'ld_zibal_order_action_' . $payment_id );

		$actor        = get_current_user_id();
		$user_id      = (int) LD_Zibal_Payments::get_meta( $payment_id, 'user_id' );
		$product_id   = (int) LD_Zibal_Payments::get_meta( $payment_id, 'product_id' );
		$product_type = (string) LD_Zibal_Payments::get_meta( $payment_id, 'product_type' );

		switch ( $sub ) {
			case 'complete':
				self::transition_status( $payment_id, 'completed', $actor );
				break;
			case 'cancel':
				self::transition_status( $payment_id, 'cancelled', $actor );
				break;
			case 'enroll':
				$enrolled = LD_Zibal_Enrollment::enroll_user( $user_id, $product_id, $product_type );
				if ( $enrolled ) {
					LD_Zibal_Payments::update_meta( $payment_id, 'enrolled', 1 );
				}
				LD_Zibal_Payments::add_order_note(
					$payment_id,
					$enrolled
						? __( 'Student enrolled from the order screen.', 'learndash-zibal-gateway' )
						: __( 'Enrollment from the order screen could not be confirmed.', 'learndash-zibal-gateway' ),
					$actor
				);
				break;
			case 'unenroll':
				$removed = LD_Zibal_Enrollment::unenroll_user( $user_id, $product_id, $product_type );
				if ( $removed ) {
					LD_Zibal_Payments::update_meta( $payment_id, 'enrolled', 0 );
				}
				LD_Zibal_Payments::add_order_note(
					$payment_id,
					$removed
						? __( 'Course access removed from the order screen.', 'learndash-zibal-gateway' )
						: __( 'Course access could not be removed automatically; check the student profile.', 'learndash-zibal-gateway' ),
					$actor
				);
				break;
		}

		$redirect = wp_get_referer();
		if ( ! $redirect || false === strpos( $redirect, 'ld_zibal_payment' ) ) {
			$redirect = get_edit_post_link( $payment_id, 'raw' );
		}
		wp_safe_redirect( add_query_arg( 'ld_zibal_notice', 'action_done', $redirect ) );
		exit;
	}

	/**
	 * Add row actions to the orders list.
	 *
	 * @param array   $actions Existing row actions.
	 * @param WP_Post $post    Post object.
	 * @return array
	 */
	public function row_actions( $actions, $post ) {
		if ( LD_ZIBAL_PAYMENT_CPT !== $post->post_type ) {
			return $actions;
		}

		unset( $actions['inline hide-if-no-js'] );

		$status = LD_Zibal_Payments::get_status( $post->ID );

		if ( 'pending' === $status && LD_Zibal_Payments::get_meta( $post->ID, 'track_id' ) ) {
			$url = wp_nonce_url(
				admin_url( 'admin-post.php?action=ld_zibal_admin_verify&payment_id=' . $post->ID ),
				'ld_zibal_admin_verify_' . $post->ID
			);
			$actions['ld_zibal_verify'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Verify now', 'learndash-zibal-gateway' ) . '</a>';
		}

		$base = admin_url( 'admin-post.php?action=ld_zibal_order_action&payment_id=' . $post->ID );

		if ( 'completed' !== $status ) {
			$url = wp_nonce_url( $base . '&sub=complete', 'ld_zibal_order_action_' . $post->ID );
			$actions['ld_zibal_complete'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Mark as completed', 'learndash-zibal-gateway' ) . '</a>';
		}
		if ( 'cancelled' !== $status ) {
			$url = wp_nonce_url( $base . '&sub=cancel', 'ld_zibal_order_action_' . $post->ID );
			$actions['ld_zibal_cancel'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Mark as cancelled', 'learndash-zibal-gateway' ) . '</a>';
		}

		return $actions;
	}

	/**
	 * Status filter dropdown above the orders list.
	 */
	public function status_filter() {
		global $typenow;
		if ( LD_ZIBAL_PAYMENT_CPT !== $typenow ) {
			return;
		}

		$selected = isset( $_GET['ld_zibal_status'] ) ? sanitize_key( wp_unslash( $_GET['ld_zibal_status'] ) ) : '';
		echo '<select name="ld_zibal_status">';
		echo '<option value="">' . esc_html__( 'All statuses', 'learndash-zibal-gateway' ) . '</option>';
		foreach ( LD_Zibal_Payments::get_statuses() as $slug => $label ) {
			echo '<option value="' . esc_attr( $slug ) . '" ' . selected( $selected, $slug, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Apply the status filter to the orders list query.
	 *
	 * @param WP_Query $query Main query.
	 */
	public function filter_query( $query ) {
		global $pagenow;
		if ( ! is_admin() || 'edit.php' !== $pagenow || ! $query->is_main_query() ) {
			return;
		}
		if ( LD_ZIBAL_PAYMENT_CPT !== $query->get( 'post_type' ) ) {
			return;
		}
		$status = isset( $_GET['ld_zibal_status'] ) ? sanitize_key( wp_unslash( $_GET['ld_zibal_status'] ) ) : '';
		if ( '' === $status ) {
			return;
		}
		$meta_query   = (array) $query->get( 'meta_query' );
		$meta_query[] = array(
			'key'   => LD_Zibal_Payments::META_PREFIX . 'status',
			'value' => $status,
		);
		$query->set( 'meta_query', $meta_query );
	}

	/**
	 * Add the "Add Order" submenu under LearnDash LMS.
	 *
	 * The parent must be the LearnDash menu slug: the payment post type
	 * itself is shown under that menu, so using the edit.php parent slug
	 * registers the page but renders no menu item.
	 */
	public function add_menu() {
		$parent = ld_zibal_is_learndash_active() ? 'learndash-lms' : 'options-general.php';
		add_submenu_page(
			$parent,
			__( 'Add Order', 'learndash-zibal-gateway' ),
			__( 'Add Order', 'learndash-zibal-gateway' ),
			'edit_posts',
			'ld-zibal-add-order',
			array( $this, 'render_add_order_page' )
		);
	}

	/**
	 * Render the manual "Add Order" form.
	 */
	public function render_add_order_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'learndash-zibal-gateway' ), 403 );
		}

		$users = get_users(
			array(
				'orderby' => 'display_name',
				'order'   => 'ASC',
				'number'  => 200,
			)
		);

		$products = get_posts(
			array(
				'post_type'      => array( 'sfwd-courses', 'groups', 'sfwd-groups' ),
				'post_status'    => 'publish',
				'posts_per_page' => 200,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$currency_label = ( 'IRT' === LD_Zibal_Settings::get( 'price_currency' ) )
			? __( 'Toman', 'learndash-zibal-gateway' )
			: __( 'Rial', 'learndash-zibal-gateway' );

		echo '<div class="wrap"><h1>' . esc_html__( 'Add Order', 'learndash-zibal-gateway' ) . '</h1>';
		echo '<p>' . esc_html__( 'Create an order without going through the Zibal gateway, for example for a bank transfer. A completed order enrolls the student immediately.', 'learndash-zibal-gateway' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="ld_zibal_add_order" />';
		wp_nonce_field( 'ld_zibal_add_order' );

		echo '<table class="form-table"><tbody>';

		echo '<tr><th scope="row"><label for="ld_zibal_user_id">' . esc_html__( 'Customer', 'learndash-zibal-gateway' ) . '</label></th><td>';
		echo '<select id="ld_zibal_user_id" name="ld_zibal_user_id" required>';
		foreach ( $users as $user ) {
			echo '<option value="' . esc_attr( $user->ID ) . '">' . esc_html( $user->display_name . ' (' . $user->user_email . ')' ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="ld_zibal_product_id">' . esc_html__( 'Course / Group', 'learndash-zibal-gateway' ) . '</label></th><td>';
		echo '<select id="ld_zibal_product_id" name="ld_zibal_product_id" required>';
		foreach ( $products as $product ) {
			$type = LD_Zibal_Enrollment::get_product_type( $product->ID );
			echo '<option value="' . esc_attr( $product->ID ) . '">' . esc_html( $product->post_title . ( 'group' === $type ? ' (' . __( 'Group', 'learndash-zibal-gateway' ) . ')' : '' ) ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="ld_zibal_amount">' . esc_html__( 'Amount', 'learndash-zibal-gateway' ) . ' (' . esc_html( $currency_label ) . ')</label></th><td>';
		echo '<input id="ld_zibal_amount" name="ld_zibal_amount" type="number" min="1" step="1" required /></td></tr>';

		echo '<tr><th scope="row"><label for="ld_zibal_option">' . esc_html__( 'Option', 'learndash-zibal-gateway' ) . '</label></th><td>';
		echo '<select id="ld_zibal_option" name="ld_zibal_option">';
		echo '<option value="">' . esc_html__( 'Single price (no option)', 'learndash-zibal-gateway' ) . '</option>';
		foreach ( LD_Zibal_Options::get_options() as $slug => $label ) {
			echo '<option value="' . esc_attr( $slug ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Record which purchase option this order is for, e.g. a bank transfer for the with-support price.', 'learndash-zibal-gateway' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="ld_zibal_status">' . esc_html__( 'Status', 'learndash-zibal-gateway' ) . '</label></th><td>';
		echo '<select id="ld_zibal_status" name="ld_zibal_status">';
		echo '<option value="pending">' . esc_html__( 'Pending', 'learndash-zibal-gateway' ) . '</option>';
		echo '<option value="completed">' . esc_html__( 'Completed', 'learndash-zibal-gateway' ) . '</option>';
		echo '</select><p class="description">' . esc_html__( 'Completed enrolls the student right away.', 'learndash-zibal-gateway' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="ld_zibal_note">' . esc_html__( 'Order note', 'learndash-zibal-gateway' ) . '</label></th><td>';
		echo '<textarea id="ld_zibal_note" name="ld_zibal_note" rows="3" cols="60"></textarea></td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Create Order', 'learndash-zibal-gateway' ) );
		echo '</form></div>';
	}

	/**
	 * Handle the manual "Add Order" submission.
	 */
	public function handle_add_order() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'learndash-zibal-gateway' ), 403 );
		}

		check_admin_referer( 'ld_zibal_add_order' );

		$user_id    = isset( $_POST['ld_zibal_user_id'] ) ? (int) $_POST['ld_zibal_user_id'] : 0;
		$product_id = isset( $_POST['ld_zibal_product_id'] ) ? (int) $_POST['ld_zibal_product_id'] : 0;
		$amount     = isset( $_POST['ld_zibal_amount'] ) ? (float) $_POST['ld_zibal_amount'] : 0;
		$option     = isset( $_POST['ld_zibal_option'] ) ? sanitize_key( wp_unslash( $_POST['ld_zibal_option'] ) ) : '';
		$status     = isset( $_POST['ld_zibal_status'] ) ? sanitize_key( wp_unslash( $_POST['ld_zibal_status'] ) ) : 'pending';
		$note       = isset( $_POST['ld_zibal_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ld_zibal_note'] ) ) : '';

		$user         = get_user_by( 'id', $user_id );
		$product_type = LD_Zibal_Enrollment::get_product_type( $product_id );
		$errors       = array();

		if ( ! $user ) {
			$errors[] = __( 'Please choose a valid customer.', 'learndash-zibal-gateway' );
		}
		if ( ! $product_type ) {
			$errors[] = __( 'Please choose a valid course or group.', 'learndash-zibal-gateway' );
		}
		if ( $amount <= 0 ) {
			$errors[] = __( 'Please enter an amount greater than zero.', 'learndash-zibal-gateway' );
		}
		if ( '' !== $option && ! LD_Zibal_Options::is_valid_option( $option ) ) {
			$option = '';
		}
		if ( ! in_array( $status, array( 'pending', 'completed' ), true ) ) {
			$status = 'pending';
		}

		if ( ! empty( $errors ) ) {
			wp_die( esc_html( implode( ' ', $errors ) ), 400 );
		}

		$order_id = 'LDZ-M-' . time() . '-' . strtoupper( wp_generate_password( 6, false ) );
		$actor    = get_current_user_id();

		$post_id = LD_Zibal_Payments::create_manual(
			array(
				'user_id'      => $user_id,
				'product_id'   => $product_id,
				'product_type' => $product_type,
				'amount_rial'  => LD_Zibal_Settings::price_to_rial( $amount ),
				'order_id'     => $order_id,
				'option'       => $option,
				'status'       => $status,
				'author_id'    => $actor,
			)
		);

		if ( is_wp_error( $post_id ) ) {
			wp_die( esc_html( $post_id->get_error_message() ), 500 );
		}

		if ( '' !== $note ) {
			LD_Zibal_Payments::add_order_note( $post_id, $note, $actor );
		}

		if ( 'completed' === $status ) {
			$enrolled = LD_Zibal_Enrollment::enroll_user( $user_id, $product_id, $product_type );
			LD_Zibal_Payments::update_meta( $post_id, 'enrolled', $enrolled ? 1 : 0 );
			LD_Zibal_Payments::add_order_note(
				$post_id,
				$enrolled
					? __( 'Student enrolled.', 'learndash-zibal-gateway' )
					: __( 'Enrollment could not be confirmed.', 'learndash-zibal-gateway' ),
				$actor
			);
		}

		wp_safe_redirect( add_query_arg( 'ld_zibal_notice', 'order_created', get_edit_post_link( $post_id, 'raw' ) ) );
		exit;
	}

	/**
	 * Admin notices for order actions and verification results.
	 */
	public function admin_notices() {
		$screen = get_current_screen();
		if ( ! $screen || LD_ZIBAL_PAYMENT_CPT !== $screen->post_type ) {
			return;
		}

		if ( isset( $_GET['ld_zibal_notice'] ) && 'order_created' === $_GET['ld_zibal_notice'] ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Order created.', 'learndash-zibal-gateway' ) . '</p></div>';
		} elseif ( isset( $_GET['ld_zibal_notice'] ) && 'action_done' === $_GET['ld_zibal_notice'] ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Order updated.', 'learndash-zibal-gateway' ) . '</p></div>';
		} elseif ( isset( $_GET['ld_zibal_admin_verify'] ) && 'success' === $_GET['ld_zibal_admin_verify'] ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Payment verified with Zibal and completed.', 'learndash-zibal-gateway' ) . '</p></div>';
		} elseif ( isset( $_GET['ld_zibal_admin_verify'] ) && 'failed' === $_GET['ld_zibal_admin_verify'] ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Verification with Zibal did not complete the payment. See the order notes for details.', 'learndash-zibal-gateway' ) . '</p></div>';
		}
	}
}
