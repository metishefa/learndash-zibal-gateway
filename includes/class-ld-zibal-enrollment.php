<?php
/**
 * LearnDash integration helpers: pricing, access checks, enrollment.
 *
 * Uses only long-standing public LearnDash functions, each guarded with
 * function_exists(), with post-meta fallbacks for pricing. No LearnDash
 * internal classes are touched here.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_Enrollment {

	/**
	 * Resolve the product type of a post ID.
	 *
	 * @param int $post_id Post ID.
	 * @return string|false "course", "group", or false.
	 */
	public static function get_product_type( $post_id ) {
		$post_type = get_post_type( $post_id );
		if ( 'sfwd-courses' === $post_type ) {
			return 'course';
		}
		// The LearnDash groups post type is "groups"; "sfwd-groups" is
		// accepted defensively (it is the settings meta key prefix).
		if ( 'groups' === $post_type || 'sfwd-groups' === $post_type ) {
			return 'group';
		}
		return false;
	}

	/**
	 * Get the price of a course or group.
	 *
	 * @param int    $product_id   Course or group ID.
	 * @param string $product_type "course" or "group".
	 * @return array { price: float, type: string }
	 */
	public static function get_product_price( $product_id, $product_type ) {
		$price = 0;
		$type  = '';

		if ( 'course' === $product_type && function_exists( 'learndash_get_course_price' ) ) {
			$data = learndash_get_course_price( $product_id );
			if ( is_array( $data ) ) {
				$price = isset( $data['price'] ) ? (float) $data['price'] : 0;
				$type  = isset( $data['type'] ) ? (string) $data['type'] : '';
			}
		} elseif ( 'group' === $product_type && function_exists( 'learndash_get_group_price' ) ) {
			$data = learndash_get_group_price( $product_id );
			if ( is_array( $data ) ) {
				$price = isset( $data['price'] ) ? (float) $data['price'] : 0;
				$type  = isset( $data['type'] ) ? (string) $data['type'] : '';
			}
		}

		// Fallback: read the price straight from post meta.
		if ( 0 === $price ) {
			if ( 'course' === $product_type ) {
				$meta  = get_post_meta( $product_id, '_sfwd-courses', true );
				$price = isset( $meta['sfwd-courses_course_price'] ) ? (float) $meta['sfwd-courses_course_price'] : 0;
				if ( '' === $type ) {
					$type = isset( $meta['sfwd-courses_course_price_type'] ) ? (string) $meta['sfwd-courses_course_price_type'] : '';
				}
			} else {
				$meta  = get_post_meta( $product_id, '_sfwd-groups', true );
				$price = isset( $meta['sfwd-groups_group_price'] ) ? (float) $meta['sfwd-groups_group_price'] : 0;
				if ( '' === $type ) {
					$type = isset( $meta['sfwd-groups_group_price_type'] ) ? (string) $meta['sfwd-groups_group_price_type'] : '';
				}
			}
		}

		/**
		 * Filter the price used for a Zibal checkout.
		 *
		 * @param float  $price        Price in the currency configured in settings.
		 * @param int    $product_id   Course or group ID.
		 * @param string $product_type "course" or "group".
		 */
		$price = (float) apply_filters( 'ld_zibal_product_price', $price, $product_id, $product_type );

		return array(
			'price' => $price,
			'type'  => $type,
		);
	}

	/**
	 * Whether a user already has access to a course or group.
	 *
	 * NOTE: LearnDash grants administrators (and course authors) access
	 * to everything, so this returns true for admins even when they are
	 * not enrolled. Do NOT use it to decide whether to show the payment
	 * button or to confirm an enrollment — use user_is_enrolled().
	 *
	 * @param int    $user_id      User ID.
	 * @param int    $product_id   Course or group ID.
	 * @param string $product_type "course" or "group".
	 * @return bool
	 */
	public static function user_has_access( $user_id, $product_id, $product_type ) {
		if ( 'course' === $product_type && function_exists( 'sfwd_lms_has_access' ) ) {
			return (bool) sfwd_lms_has_access( $product_id, $user_id );
		}

		if ( 'group' === $product_type ) {
			if ( function_exists( 'learndash_get_users_group_ids' ) ) {
				$group_ids = learndash_get_users_group_ids( $user_id );
				return is_array( $group_ids ) && in_array( (int) $product_id, array_map( 'intval', $group_ids ), true );
			}
			if ( function_exists( 'learndash_is_user_in_group' ) ) {
				return (bool) learndash_is_user_in_group( $user_id, $product_id );
			}
		}

		return false;
	}

	/**
	 * Whether a user is actually enrolled in a course or group.
	 *
	 * Unlike user_has_access(), this reflects real enrollment records,
	 * not capability bypasses: admins always "have access" in LearnDash,
	 * so the access check alone would hide the payment button from
	 * admins and mask failed enrollments. Two independent signals are
	 * checked for courses (enrollment list + progress meta); either one
	 * reporting enrollment counts as enrolled.
	 *
	 * @param int    $user_id      User ID.
	 * @param int    $product_id   Course or group ID.
	 * @param string $product_type "course" or "group".
	 * @return bool
	 */
	public static function user_is_enrolled( $user_id, $product_id, $product_type ) {
		$user_id    = (int) $user_id;
		$product_id = (int) $product_id;

		if ( 'course' === $product_type ) {
			if ( function_exists( 'learndash_user_get_enrolled_courses' ) ) {
				$enrolled = learndash_user_get_enrolled_courses( $user_id );
				if ( is_array( $enrolled ) && in_array( $product_id, array_map( 'intval', $enrolled ), true ) ) {
					return true;
				}
			}
			// Second signal: course progress meta holds an entry per
			// enrolled course.
			$progress = get_user_meta( $user_id, '_sfwd-course_progress', true );
			if ( is_array( $progress ) && isset( $progress[ $product_id ] ) ) {
				return true;
			}
			return false;
		}

		if ( 'group' === $product_type ) {
			if ( function_exists( 'learndash_get_users_group_ids' ) ) {
				$group_ids = learndash_get_users_group_ids( $user_id );
				if ( is_array( $group_ids ) && in_array( $product_id, array_map( 'intval', $group_ids ), true ) ) {
					return true;
				}
			}
			if ( function_exists( 'learndash_is_user_in_group' ) ) {
				return (bool) learndash_is_user_in_group( $user_id, $product_id );
			}
			return false;
		}

		return false;
	}

	/**
	 * Enroll a user into a course or group after a verified payment.
	 *
	 * @param int    $user_id      User ID.
	 * @param int    $product_id   Course or group ID.
	 * @param string $product_type "course" or "group".
	 * @return bool True when enrollment is confirmed afterwards.
	 */
	public static function enroll_user( $user_id, $product_id, $product_type, $order_id = 0 ) {
		$already_enrolled = self::user_is_enrolled( $user_id, $product_id, $product_type );
		LD_Zibal_Compatibility::guard_dashboard_earnings();
		if ( 'course' === $product_type && function_exists( 'ld_update_course_access' ) ) {
			ld_update_course_access( (int) $user_id, (int) $product_id );
		} elseif ( 'group' === $product_type && function_exists( 'ld_update_group_access' ) ) {
			ld_update_group_access( (int) $user_id, (int) $product_id );
		} else {
			LD_Zibal_Logger::log( 'Enrollment function missing for product type.', array( 'type' => $product_type ) );
			return false;
		}

		$enrolled = self::user_is_enrolled( $user_id, $product_id, $product_type );
		if ( ! $enrolled ) {
			LD_Zibal_Logger::log(
				'Enrollment could not be confirmed after payment.',
				array(
					'user_id'    => $user_id,
					'product_id' => $product_id,
					'type'       => $product_type,
				)
			);
		}
		if ( $enrolled && ! $already_enrolled ) {
			LD_Zibal_SMS::notify_new_enrollment( $user_id, $product_id, $product_type, $order_id );
		}
		return $enrolled;
	}

	/**
	 * Remove a user's access to a course or group.
	 *
	 * Used when an order that enrolled the user is moved back to a
	 * failed/cancelled status, or from the order "Remove access" action.
	 *
	 * @param int    $user_id      User ID.
	 * @param int    $product_id   Course or group ID.
	 * @param string $product_type "course" or "group".
	 * @return bool True when the user is confirmed not enrolled afterwards.
	 */
	public static function unenroll_user( $user_id, $product_id, $product_type ) {
		LD_Zibal_Compatibility::guard_dashboard_earnings();
		if ( 'course' === $product_type && function_exists( 'ld_update_course_access' ) ) {
			ld_update_course_access( (int) $user_id, (int) $product_id, true );
		} elseif ( 'group' === $product_type && function_exists( 'ld_update_group_access' ) ) {
			ld_update_group_access( (int) $user_id, (int) $product_id, true );
		} else {
			LD_Zibal_Logger::log( 'Unenrollment function missing for product type.', array( 'type' => $product_type ) );
			return false;
		}

		$removed = ! self::user_is_enrolled( $user_id, $product_id, $product_type );
		if ( ! $removed ) {
			LD_Zibal_Logger::log(
				'Removal of access could not be confirmed.',
				array(
					'user_id'    => $user_id,
					'product_id' => $product_id,
					'type'       => $product_type,
				)
			);
		}
		return $removed;
	}

	/**
	 * Format a price for display in the configured currency.
	 *
	 * The label is Persian: this site's frontend is Persian.
	 *
	 * @param float|int $price Price in the configured currency.
	 * @return string
	 */
	public static function format_price( $price ) {
		$currency = LD_Zibal_Settings::get( 'price_currency' );
		$label    = ( 'IRT' === $currency )
			? __( 'تومان', 'learndash-zibal-gateway' )
			: __( 'ریال', 'learndash-zibal-gateway' );
		return number_format_i18n( (float) $price ) . ' ' . $label;
	}
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]