<?php
/**
 * Zibal IPG API client.
 *
 * Implements the documented flow (help.zibal.ir / Zibal OpenAPI):
 *   POST /v1/request  -> { result: 100, trackId }
 *   GET  /start/{trackId} (browser redirect)
 *   GET  callbackUrl?success=1&trackId=...&orderId=...&status=...
 *   POST /v1/verify   -> { result, status, amount, refNumber, ... }
 *
 * Amounts are always in Rial. The literal merchant "zibal" is the
 * documented test account on the same host (no separate sandbox host).
 *
 * Critical: "result" describes the API call, "status" describes the
 * transaction. A payment is only confirmed when verify returns
 * result 100 (or 201, already verified) AND status 1, with the amount
 * and orderId matching the stored payment record. Callers must apply
 * those checks; this client only transports the data.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_API {

	/**
	 * Zibal gateway host (single host for test and live).
	 */
	const API_BASE = 'https://gateway.zibal.ir';

	/**
	 * Minimum payable amount in Rial (Zibal result code 105).
	 */
	const MIN_AMOUNT_RIAL = 1000;

	/**
	 * Merchant ID sent on every request.
	 *
	 * @var string
	 */
	private $merchant;

	/**
	 * @param string $merchant Merchant ID ("zibal" for testing).
	 */
	public function __construct( $merchant ) {
		$this->merchant = (string) $merchant;
	}

	/**
	 * Build the hosted payment page URL for a track ID.
	 *
	 * @param int|string $track_id Track ID from /v1/request.
	 * @return string
	 */
	public function get_start_url( $track_id ) {
		return self::API_BASE . '/start/' . rawurlencode( (string) $track_id );
	}

	/**
	 * Create a payment request.
	 *
	 * @param array $args {
	 *     @type int    $amount       Amount in Rial (required, > 1000).
	 *     @type string $callback_url Callback URL (required).
	 *     @type string $order_id     Local order identifier (optional).
	 *     @type string $description  Description shown in Zibal reports (optional).
	 *     @type string $mobile       Payer mobile, surfaces saved cards (optional).
	 * }
	 * @return array|WP_Error Decoded response on success, WP_Error otherwise.
	 */
	public function request_payment( $args ) {
		$amount = isset( $args['amount'] ) ? (int) $args['amount'] : 0;
		if ( $amount <= self::MIN_AMOUNT_RIAL ) {
			return new WP_Error(
				'ld_zibal_amount_too_low',
				sprintf(
					/* translators: %d: minimum amount in Rial. */
					__( 'Amount must be greater than %d Rial.', 'learndash-zibal-gateway' ),
					self::MIN_AMOUNT_RIAL
				)
			);
		}

		$payload = array(
			'merchant'    => $this->merchant,
			'amount'      => $amount,
			'callbackUrl' => isset( $args['callback_url'] ) ? $args['callback_url'] : '',
		);

		if ( ! empty( $args['order_id'] ) ) {
			$payload['orderId'] = (string) $args['order_id'];
		}
		if ( ! empty( $args['description'] ) ) {
			$payload['description'] = (string) $args['description'];
		}
		if ( ! empty( $args['mobile'] ) ) {
			$payload['mobile'] = (string) $args['mobile'];
		}

		$response = $this->post_json( '/v1/request', $payload );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$result = isset( $response['result'] ) ? (int) $response['result'] : 0;
		if ( 100 !== $result || empty( $response['trackId'] ) ) {
			return new WP_Error(
				'ld_zibal_request_failed',
				self::request_result_message( $result ),
				array( 'result' => $result, 'response' => $response )
			);
		}

		return $response;
	}

	/**
	 * Verify a payment by track ID.
	 *
	 * Note: verify takes no amount. The caller MUST compare the returned
	 * amount and orderId with the stored payment record.
	 *
	 * @param int|string $track_id Track ID from the callback / request.
	 * @return array|WP_Error Decoded response on transport success, WP_Error otherwise.
	 */
	public function verify_payment( $track_id ) {
		$payload = array(
			'merchant' => $this->merchant,
			'trackId'  => (int) $track_id,
		);

		return $this->post_json( '/v1/verify', $payload );
	}

	/**
	 * POST a JSON body to the Zibal API and decode the JSON response.
	 *
	 * @param string $path    API path, e.g. "/v1/request".
	 * @param array  $payload Request body.
	 * @return array|WP_Error Decoded associative array, or WP_Error.
	 */
	private function post_json( $path, $payload ) {
		$response = wp_remote_post(
			self::API_BASE . $path,
			array(
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => wp_json_encode( $payload ),
				'timeout'   => 25,
				'sslverify' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'ld_zibal_http_error',
				__( 'Could not reach the Zibal gateway. Please try again.', 'learndash-zibal-gateway' ),
				array( 'original' => $response->get_error_message() )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( 200 !== $code || ! is_array( $data ) ) {
			return new WP_Error(
				'ld_zibal_bad_response',
				__( 'The Zibal gateway returned an unexpected response. Please try again.', 'learndash-zibal-gateway' ),
				array( 'http_code' => $code )
			);
		}

		return $data;
	}

	/**
	 * Human-readable message for a /v1/request result code.
	 *
	 * @param int $code Result code.
	 * @return string
	 */
	public static function request_result_message( $code ) {
		$messages = array(
			100 => __( 'Success.', 'learndash-zibal-gateway' ),
			102 => __( 'Merchant not found. Check the merchant ID in the gateway settings.', 'learndash-zibal-gateway' ),
			103 => __( 'Merchant is inactive.', 'learndash-zibal-gateway' ),
			104 => __( 'Invalid merchant.', 'learndash-zibal-gateway' ),
			105 => __( 'Amount must be greater than 1,000 Rial.', 'learndash-zibal-gateway' ),
			106 => __( 'Invalid callback URL.', 'learndash-zibal-gateway' ),
			113 => __( 'Amount exceeds the transaction limit.', 'learndash-zibal-gateway' ),
			115 => __( 'Server IP is not registered in the Zibal panel.', 'learndash-zibal-gateway' ),
		);
		if ( isset( $messages[ (int) $code ] ) ) {
			return $messages[ (int) $code ];
		}
		return sprintf(
			/* translators: %d: Zibal result code. */
			__( 'Zibal request failed (code %d).', 'learndash-zibal-gateway' ),
			(int) $code
		);
	}

	/**
	 * Human-readable message for a /v1/verify result code.
	 *
	 * @param int $code Result code.
	 * @return string
	 */
	public static function verify_result_message( $code ) {
		$messages = array(
			100 => __( 'Payment verified.', 'learndash-zibal-gateway' ),
			102 => __( 'Merchant not found. Check the merchant ID in the gateway settings.', 'learndash-zibal-gateway' ),
			103 => __( 'Merchant is inactive.', 'learndash-zibal-gateway' ),
			104 => __( 'Invalid merchant.', 'learndash-zibal-gateway' ),
			201 => __( 'Payment was already verified.', 'learndash-zibal-gateway' ),
			202 => __( 'Order was not paid or the payment was unsuccessful.', 'learndash-zibal-gateway' ),
			203 => __( 'Invalid track ID.', 'learndash-zibal-gateway' ),
		);
		if ( isset( $messages[ (int) $code ] ) ) {
			return $messages[ (int) $code ];
		}
		return sprintf(
			/* translators: %d: Zibal result code. */
			__( 'Zibal verification failed (code %d).', 'learndash-zibal-gateway' ),
			(int) $code
		);
	}

	/**
	 * Human-readable message for a transaction status code.
	 *
	 * @param int $status Status code from the callback / verify response.
	 * @return string
	 */
	public static function status_message( $status ) {
		$messages = array(
			-1 => __( 'Awaiting payment.', 'learndash-zibal-gateway' ),
			-2 => __( 'Internal gateway error.', 'learndash-zibal-gateway' ),
			1  => __( 'Paid and verified.', 'learndash-zibal-gateway' ),
			2  => __( 'Paid, not yet verified.', 'learndash-zibal-gateway' ),
			3  => __( 'Cancelled by the payer.', 'learndash-zibal-gateway' ),
			4  => __( 'Invalid card number.', 'learndash-zibal-gateway' ),
			5  => __( 'Insufficient funds.', 'learndash-zibal-gateway' ),
			6  => __( 'Wrong password entered.', 'learndash-zibal-gateway' ),
			7  => __( 'Too many requests.', 'learndash-zibal-gateway' ),
			8  => __( 'Daily internet payment count exceeded.', 'learndash-zibal-gateway' ),
			9  => __( 'Daily internet payment amount exceeded.', 'learndash-zibal-gateway' ),
			10 => __( 'Invalid card issuer.', 'learndash-zibal-gateway' ),
			11 => __( 'Switch error.', 'learndash-zibal-gateway' ),
			12 => __( 'Card is not accessible.', 'learndash-zibal-gateway' ),
			15 => __( 'Transaction refunded.', 'learndash-zibal-gateway' ),
			16 => __( 'Refund in progress.', 'learndash-zibal-gateway' ),
			18 => __( 'Transaction reversed.', 'learndash-zibal-gateway' ),
			21 => __( 'Invalid merchant.', 'learndash-zibal-gateway' ),
		);
		if ( isset( $messages[ (int) $status ] ) ) {
			return $messages[ (int) $status ];
		}
		return sprintf(
			/* translators: %d: Zibal status code. */
			__( 'Payment failed (status %d).', 'learndash-zibal-gateway' ),
			(int) $status
		);
	}
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]