<?php
/**
 * EXPERIMENTAL: native LearnDash gateway registration.
 *
 * LearnDash exposes a `learndash_payment_gateways` filter (since 4.5.0)
 * but does not publicly document its gateway base class contract, so this
 * file is deliberately defensive:
 *
 *  - It is only loaded when the "Native gateway (experimental)" setting
 *    is enabled (off by default).
 *  - The base class is inspected with reflection first: if it declares
 *    abstract methods, registration is skipped, because subclassing it
 *    without implementing them would fatal the site.
 *  - The existing gateway list is inspected: registration only proceeds
 *    when the list maps IDs to class-name strings.
 *  - The subclass declares its own no-argument constructor and absorbs
 *    unknown method/property access via __call/__get/__set, so LearnDash
 *    calling methods we did not implement degrades instead of fataling.
 *  - Everything is wrapped in try/catch (Throwable).
 *
 * If registration does not take effect on a given LearnDash version, the
 * shortcode checkout keeps working exactly the same. Test on staging.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_Native_Gateway_Registrar {

	/**
	 * Hook the gateway list filter.
	 */
	public static function init() {
		add_filter( 'learndash_payment_gateways', array( __CLASS__, 'register_gateway' ), 20, 1 );
	}

	/**
	 * Add Zibal to the LearnDash gateway list when it is safe to do so.
	 *
	 * @param mixed $gateways Existing gateway list.
	 * @return mixed Unchanged list, or list with Zibal added.
	 */
	public static function register_gateway( $gateways ) {
		try {
			if ( ! is_array( $gateways ) || empty( $gateways ) ) {
				return $gateways;
			}

			// Only participate when the list maps IDs to class names.
			$first = reset( $gateways );
			if ( ! is_string( $first ) ) {
				LD_Zibal_Logger::log( 'Native gateway registration skipped: gateway list is not class names.' );
				return $gateways;
			}

			if ( ! class_exists( 'Learndash_Payment_Gateway' ) ) {
				return $gateways;
			}

			// Refuse to subclass a base class with abstract methods.
			$reflection = new ReflectionClass( 'Learndash_Payment_Gateway' );
			foreach ( $reflection->getMethods() as $method ) {
				if ( $method->isAbstract() ) {
					LD_Zibal_Logger::log(
						'Native gateway registration skipped: base class has abstract methods.',
						array( 'method' => $method->getName() )
					);
					return $gateways;
				}
			}

			if ( ! class_exists( 'LD_Zibal_Native_Gateway', false ) ) {
				require_once LD_ZIBAL_PATH . 'includes/class-ld-zibal-native-gateway.php';
			}

			$gateways[ LD_ZIBAL_GATEWAY_ID ] = 'LD_Zibal_Native_Gateway';
			return $gateways;
		} catch ( Throwable $e ) {
			LD_Zibal_Logger::log( 'Native gateway registration failed safely.', array( 'error' => $e->getMessage() ) );
			return $gateways;
		}
	}
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]