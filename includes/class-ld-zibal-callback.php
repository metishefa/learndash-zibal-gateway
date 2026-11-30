<?php
/**
 * Zibal callback handling: server-side verification + enrollment.
 *
 * Zibal redirects the buyer back to home_url('?ld_zibal_callback=1') with:
 *   success=1|0, trackId, orderId, status
 *
 * Nothing in the query string is trusted. The stored payment record is
 * loaded by trackId, /v1/verify is called server-side, and the payment
 * is only completed when:
 *   - verify result is 100 (verified) or 201 (already verified), AND
 *   - verify status is 1 (paid and verified) when present, AND
 *   - the returned amount equals the stored Rial amount, AND
 *   - the returned orderId equals the stored order ID.
 *
 * Completion is idempotent: a completed record is never enrolled twice,
 * and a failed record is never re-processed from the callback.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_Callback {

	/**
	 * Singleton instance.
	 *
	 * @var LD_Zibal_Callback|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance and hook callback handling.
	 *
	 * @return LD_Zibal_Callback
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			add_action( 'template_redirect', array( self::$instance, 'handle_callback' ), 1 );
			add_action( 'admin_post_ld_zibal_admin_verify', array( self::$instance, 'handle_admin_verify' ) );
		}
		return self::$instance;
	}

	/**
	 * Handle the Zibal return redirect.
	 */
	public function handle_callback() {
		if ( ! isset( $_GET['ld_zibal_callback'] ) ) {
			return;
		}

		$track_id = isset( $_GET['trackId'] ) ? absint( $_GET['trackId'] ) : 0;
		$success  = isset( $_GET['success'] ) ? sanitize_key( wp_unslash( $_GET['success'] ) ) : '';
		$order_id = isset( $_GET['orderId'] ) ? sanitize_text_field( wp_unslash( $_GET['orderId'] ) ) : '';
		$status   = isset( $_GET['status'] ) ? (int) $_GET['status'] : 0;

		LD_Zibal_Logger::log(
			'Zibal callback received.',
			array(
				'track_id' => $track_id,
				'success'  => $success,
				'order_id' => $order_id,
				'status'   => $status,
			)
		);

		$payment = $track_id ? LD_Zibal_Payments::find_by_track_id( $track_id ) : null;
		if ( ! $payment && '' !== $order_id ) {
			$payment = LD_Zibal_Payments::find_by_order_id( $order_id );
		}

		if ( ! $payment ) {
			$this->redirect_result( home_url( '/' ), 'error', 'not_found' );
		}

		$payment_id   = $payment->ID;
		$product_id   = (int) LD_Zibal_Payments::get_meta( $payment_id, 'product_id' );
		$product_url  = $product_id ? get_permalink( $product_id ) : home_url( '/' );
		$status_now   = LD_Zibal_Payments::get_status( $payment_id );

		// Idempotency: never process a finished record twice.
		if ( 'completed' === $status_now ) {
			$this->redirect_result( $this->success_url( $product_url ), 'success', 'already_verified' );
		}
		if ( 'failed' === $status_now || 'cancelled' === $status_now ) {
			$this->redirect_result( $this->fail_url( $product_url ), $status_now, 'not_paid' );
		}

		// Buyer cancelled or the payment failed at the gateway: no verify.
		if ( '1' !== $success ) {
			$reason = LD_Zibal_API::status_message( $status );
			$failed = ( 3 === $status ) ? 'cancelled' : 'failed';
			LD_Zibal_Payments::mark_failed( $payment_id, $failed, $reason );
			LD_Zibal_Logger::log( 'Payment ended at gateway without success flag.', array( 'payment_id' => $payment_id, 'reason' => $reason ) );
			$this->redirect_result( $this->fail_url( $product_url ), $failed, ( 'cancelled' === $failed ) ? 'cancelled' : 'not_paid' );
		}

		// Success flag present: verify server-side before enrolling.
		$outcome = self::verify_and_complete( $payment );

		if ( 'completed' === $outcome ) {
			$this->redirect_result( $this->success_url( $product_url ), 'success', 'paid' );
		}

		$this->redirect_result( $this->fail_url( $product_url ), 'failed', $outcome );
	}

	/**
	 * Verify a pending payment with Zibal and complete it on success.
	 *
	 * Shared by the callback handler and the admin "Verify now" action.
	 *
	 * @param WP_Post|int $payment Payment post object or ID.
	 * @return string "completed" on success, otherwise a failure message key.
	 */
	public static function verify_and_complete( $payment ) {
		$payment = get_post( $payment );
		if ( ! $payment ) {
			return 'verify_failed';
		}

		$payment_id = $payment->ID;

		if ( 'completed' === LD_Zibal_Payments::get_status( $payment_id ) ) {
			return 'completed';
		}

		$track_id = LD_Zibal_Payments::get_meta( $payment_id, 'track_id' );
		if ( ! $track_id ) {
			LD_Zibal_Payments::mark_failed( $payment_id, 'failed', __( 'Missing track ID.', 'learndash-zibal-gateway' ) );
			return 'verify_failed';
		}

		$api      = new LD_Zibal_API( LD_Zibal_Settings::get_merchant() );
		$response = $api->verify_payment( $track_id );

		if ( is_wp_error( $response ) ) {
			// Transport failure: leave the record pending so it can be
			// retried from the admin "Verify now" action.
			LD_Zibal_Logger::log(
				'Zibal verify transport error; payment left pending.',
				array( 'payment_id' => $payment_id, 'error' => $response->get_error_message() )
			);
			return 'verify_failed';
		}

		$result  = isset( $response['result'] ) ? (int) $response['result'] : 0;
		$status  = isset( $response['status'] ) ? (int) $response['status'] : null;
		$amount  = isset( $response['amount'] ) ? (int) $response['amount'] : null;
		$orderId = isset( $response['orderId'] ) ? (string) $response['orderId'] : null;

		LD_Zibal_Logger::log(
			'Zibal verify response.',
			array(
				'payment_id' => $payment_id,
				'result'     => $result,
				'status'     => $status,
				'amount'     => $amount,
				'order_id'   => $orderId,
			)
		);

		// 100 = verified now, 201 = already verified earlier. Anything
		// else (202 not paid, 203 bad trackId, merchant errors) fails.
		if ( 100 !== $result && 201 !== $result ) {
			LD_Zibal_Payments::mark_failed( $payment_id, 'failed', LD_Zibal_API::verify_result_message( $result ) );
			return 'verify_failed';
		}

		// Status 1 = paid and verified. If Zibal reports another status
		// on a "successful" verify, do not enroll.
		if ( null !== $status && 1 !== $status ) {
			LD_Zibal_Payments::mark_failed( $payment_id, 'failed', LD_Zibal_API::status_message( $status ) );
			return 'verify_failed';
		}

		// Amount integrity: the gateway must report exactly what we asked.
		$expected_amount = (int) LD_Zibal_Payments::get_meta( $payment_id, 'amount_rial' );
		if ( null !== $amount && $amount !== $expected_amount ) {
			LD_Zibal_Payments::mark_failed(
				$payment_id,
				'failed',
				sprintf(
					/* translators: 1: expected amount, 2: gateway amount. */
					__( 'Amount mismatch: expected %1$d, gateway reported %2$d.', 'learndash-zibal-gateway' ),
					$expected_amount,
					$amount
				)
			);
			return 'amount_mismatch';
		}

		// Order integrity: the echoed orderId must match the record.
		$expected_order = (string) LD_Zibal_Payments::get_meta( $payment_id, 'order_id' );
		if ( null !== $orderId && '' !== $expected_order && $orderId !== $expected_order ) {
			LD_Zibal_Payments::mark_failed( $payment_id, 'failed', __( 'Order ID mismatch.', 'learndash-zibal-gateway' ) );
			return 'amount_mismatch';
		}

		// Verified: record completion, then enroll.
		LD_Zibal_Payments::mark_completed( $payment_id, $response );

		$user_id      = (int) LD_Zibal_Payments::get_meta( $payment_id, 'user_id' );
		$product_id   = (int) LD_Zibal_Payments::get_meta( $payment_id, 'product_id' );
		$product_type = (string) LD_Zibal_Payments::get_meta( $payment_id, 'product_type' );

		$enrolled = LD_Zibal_Enrollment::enroll_user( $user_id, $product_id, $product_type, $payment_id );
		LD_Zibal_Payments::update_meta( $payment_id, 'enrolled', $enrolled ? 1 : 0 );

		$note = __( 'Payment verified with Zibal.', 'learndash-zibal-gateway' );
		$option_label = LD_Zibal_Options::get_option_label( (string) LD_Zibal_Payments::get_meta( $payment_id, 'option' ) );
		if ( '' !== $option_label ) {
			$note .= ' ' . sprintf(
				/* translators: %s: purchase option label. */
				__( 'Option: %s.', 'learndash-zibal-gateway' ),
				$option_label
			);
		}
		if ( isset( $response['refNumber'] ) && '' !== (string) $response['refNumber'] ) {
			$note .= ' ' . sprintf(
				/* translators: %s: Zibal reference number. */
				__( 'Reference number: %s.', 'learndash-zibal-gateway' ),
				(string) $response['refNumber']
			);
		}
		$note .= $enrolled
			? ' ' . __( 'Student enrolled.', 'learndash-zibal-gateway' )
			: ' ' . __( 'Enrollment could not be confirmed.', 'learndash-zibal-gateway' );
		LD_Zibal_Payments::add_order_note( $payment_id, $note, 0 );

		/**
		 * Fires after a Zibal payment is verified and the student is enrolled.
		 *
		 * @param int    $payment_id   Payment record ID.
		 * @param int    $user_id      Buyer user ID.
		 * @param int    $product_id   Course or group ID.
		 * @param string $product_type "course" or "group".
		 * @param array  $response     Decoded Zibal verify response.
		 */
		do_action( 'ld_zibal_payment_completed', $payment_id, $user_id, $product_id, $product_type, $response );

		return 'completed';
	}

	/**
	 * Admin "Verify now" action for pending payments.
	 */
	public function handle_admin_verify() {
		$payment_id = isset( $_GET['payment_id'] ) ? (int) $_GET['payment_id'] : 0;

		if ( ! $payment_id || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'learndash-zibal-gateway' ), 403 );
		}

		check_admin_referer( 'ld_zibal_admin_verify_' . $payment_id );

		$outcome = self::verify_and_complete( $payment_id );
		$url     = add_query_arg(
			'ld_zibal_admin_verify',
			( 'completed' === $outcome ) ? 'success' : 'failed',
			get_edit_post_link( $payment_id, 'raw' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * URL to send the buyer to after a successful payment.
	 *
	 * @param string $product_url Course/group permalink fallback.
	 * @return string
	 */
	private function success_url( $product_url ) {
		$url = (string) LD_Zibal_Settings::get( 'return_url' );
		return '' !== $url ? $url : $product_url;
	}

	/**
	 * URL to send the buyer to after a failed/cancelled payment.
	 *
	 * @param string $product_url Course/group permalink fallback.
	 * @return string
	 */
	private function fail_url( $product_url ) {
		$url = (string) LD_Zibal_Settings::get( 'cancel_url' );
		return '' !== $url ? $url : $product_url;
	}

	/**
	 * Redirect with a result indicator for the notice display.
	 *
	 * @param string $url    Base URL.
	 * @param string $result Result key.
	 * @param string $msg    Message key.
	 */
	private function redirect_result( $url, $result, $msg ) {
		$url = add_query_arg(
			array(
				'ld_zibal_result' => $result,
				'ld_zibal_msg'    => $msg,
			),
			$url
		);
		wp_safe_redirect( $url );
		exit;
	}
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]