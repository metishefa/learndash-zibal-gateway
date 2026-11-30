<?php
/**
 * EXPERIMENTAL: LearnDash native gateway subclass.
 *
 * This file is only loaded by LD_Zibal_Native_Gateway_Registrar after
 * reflection guards have confirmed that subclassing
 * Learndash_Payment_Gateway is safe on the running LearnDash version.
 * See class-ld-zibal-gateway.php for the full explanation.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_Native_Gateway extends Learndash_Payment_Gateway {

	/**
	 * Gateway identifier used by LearnDash.
	 *
	 * @var string
	 */
	public $gateway_id = 'zibal';

	/**
	 * No-argument constructor: safe no matter how LearnDash
	 * instantiates the gateway.
	 */
	public function __construct() {
		// Intentionally empty: the parent constructor signature is
		// not part of any public contract, so we do not call it.
	}

	/**
	 * Absorb calls to gateway methods we do not implement.
	 *
	 * @param string $name Method name.
	 * @param array  $args Arguments.
	 * @return null
	 */
	public function __call( $name, $args ) {
		return null;
	}

	/**
	 * Absorb static calls to methods we do not implement.
	 *
	 * @param string $name Method name.
	 * @param array  $args Arguments.
	 * @return null
	 */
	public static function __callStatic( $name, $args ) {
		return null;
	}

	/**
	 * Absorb reads of undeclared properties.
	 *
	 * @param string $name Property name.
	 * @return null
	 */
	public function __get( $name ) {
		return null;
	}

	/**
	 * Absorb writes to undeclared properties.
	 *
	 * @param string $name  Property name.
	 * @param mixed  $value Value.
	 */
	public function __set( $name, $value ) {
		// Intentionally ignored.
	}
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]