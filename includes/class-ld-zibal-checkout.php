<?php
/**
 * Checkout: payment button shortcode, payment initiation, result notices.
 *
 * Flow:
 *   1. [ld_zibal_button] renders a form on a course/group page.
 *   2. The form POSTs to admin-post.php?action=ld_zibal_start (nonce-checked).
 *   3. A pending payment record is created, Zibal /v1/request is called,
 *      and the buyer is redirected to the Zibal hosted page.
 *   4. Zibal redirects back to the callback URL, handled by
 *      LD_Zibal_Callback. Nothing is enrolled before server-side verify.
 *
 * v1 requires the student to be logged in. Pair with LearnDash
 * registration so students have an account before paying.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_Checkout {

	/**
	 * Singleton instance.
	 *
	 * @var LD_Zibal_Checkout|null
	 */
	private static $instance = null;

	/**
	 * Whether the checkout was rendered inside the course price box
	 * (LearnDash infobar) on this page load. When true, the
	 * content-append fallback below stays out so the button is never
	 * shown twice.
	 *
	 * @var bool
	 */
	private static $infobar_rendered = false;

	/**
	 * Get the singleton instance and hook checkout handling.
	 *
	 * @return LD_Zibal_Checkout
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			add_shortcode( 'ld_zibal_button', array( self::$instance, 'render_button' ) );
			add_action( 'admin_post_ld_zibal_start', array( self::$instance, 'handle_start' ) );
			add_action( 'admin_post_nopriv_ld_zibal_start', array( self::$instance, 'handle_start' ) );
			add_filter( 'the_content', array( self::$instance, 'maybe_show_result_notice' ) );
			add_filter( 'the_content', array( self::$instance, 'maybe_append_button' ), 9 );
			add_action( 'learndash-course-infobar-noaccess-price-after', array( self::$instance, 'render_in_infobar' ), 10, 2 );
			add_action( 'learndash-group-infobar-noaccess-price-after', array( self::$instance, 'render_in_infobar' ), 10, 2 );
			add_action( 'wp_enqueue_scripts', array( self::$instance, 'register_assets' ) );
		}
		return self::$instance;
	}

	/**
	 * Register the front-end stylesheet and script (enqueued when a
	 * checkout is rendered).
	 */
	public function register_assets() {
		// The live site currently serves the CSS/JS asset URLs as HTTP 404.
		// Emit the assets directly in the HTML so guest checkout continues to
		// work even when static assets are blocked/missing on the host.
		if ( ! is_admin() && LD_Zibal_Settings::is_enabled() && LD_Zibal_Settings::is_configured() ) {
			add_action( 'wp_head', array( $this, 'print_inline_css' ), 99 );
			add_action( 'wp_footer', array( $this, 'print_inline_js' ), 99 );
		}
	}

	/** Inline frontend styles: no publicly accessible asset file required. */
	public function print_inline_css() {
		$css = <<<'LDZ_INLINE_CSS'
/* Zibal Payment Gateway for LearnDash — front-end styles. */

.ld-zibal-checkout {
	margin: 1.5em 0;
}

/* Inside LearnDash's price box the checkout sits tight under the price. */
.ld-course-status .ld-zibal-checkout,
.ld-enrollment__pricing .ld-zibal-checkout {
	margin: 0.8em 0 0;
}

.ld-zibal-price {
	font-size: 1.25em;
	font-weight: 700;
	margin: 0 0 0.6em;
}

.ld-zibal-button {
	display: inline-block;
	padding: 0.7em 1.6em;
	border: 0;
	border-radius: 6px;
	background: #e11d2e;
	color: #fff;
	font-size: 1em;
	font-weight: 700;
	line-height: 1.4;
	text-decoration: none;
	cursor: pointer;
}

.ld-zibal-button:hover,
.ld-zibal-button:focus {
	background: #c31120;
	color: #fff;
	text-decoration: none;
}

.ld-zibal-note {
	margin: 0.6em 0;
}

.ld-zibal-options {
	margin: 0 0 1em;
}

.ld-zibal-option {
	display: flex;
	align-items: center;
	gap: 0.6em;
	padding: 0.7em 0.9em;
	margin-bottom: 0.5em;
	border: 1px solid #ccd0d4;
	border-radius: 6px;
	cursor: pointer;
}

.ld-zibal-option:hover {
	border-color: #e11d2e;
}

.ld-zibal-option input[type="radio"] {
	margin: 0;
	flex-shrink: 0;
}

.ld-zibal-option-label {
	flex: 1;
}

.ld-zibal-option-price {
	font-weight: 700;
	white-space: nowrap;
}

.ld-zibal-notice {
	margin: 1em 0;
	padding: 0.9em 1.2em;
	border-radius: 6px;
	border: 1px solid;
}

.ld-zibal-notice-success {
	background: #edf7ed;
	border-color: #46b450;
	color: #1e4d1e;
}

.ld-zibal-notice-error {
	background: #fbeaea;
	border-color: #dc3232;
	color: #7a1f1f;
}

/* Guest account actions, shown beside the course prices. */
.ld-zibal-auth-actions {
	display: flex;
	flex-wrap: wrap;
	gap: 0.65em;
	align-items: center;
}
.ld-zibal-button--secondary {
	background: transparent;
	color: #c31120;
	border: 1px solid currentColor;
}
.ld-zibal-button--secondary:hover,
.ld-zibal-button--secondary:focus {
	background: #fff0f1;
	color: #a3101b;
}
/* Only the redundant LearnDash Closed status message is hidden by JS. */
.ld-zibal-closed-status-hidden { display: none !important; }

/* Guest course sidebar replaces default LearnDash sales/status UI. */
.ld-enrollment .ld-zibal-tab-bar { display:block; width:100%; padding:1em; box-sizing:border-box; }
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-checkout { margin:0; }
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-button { text-align:center; }

/* v1.6.1: guest-only replacement inside LearnDash Modern sales sidebar.
 * The class is added only after JS has moved the complete Zibal panel.
 * Never hide actual course lessons or tabs.
 */
.ld-enrollment.ld-zibal-enrollment-replaced > :not(.ld-zibal-tab-bar) {
    display: none !important;
}
.ld-enrollment.ld-zibal-enrollment-replaced {
    display: block !important;
}
.ld-enrollment.ld-zibal-enrollment-replaced > .ld-zibal-tab-bar {
    display: block !important;
    box-sizing: border-box;
    width: 100%;
    margin: 0;
    padding: clamp(16px, 3vw, 24px);
    background: #fff;
    border-radius: 12px;
    direction: rtl;
    text-align: right;
}
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-checkout {
    display: block !important;
    width: 100%;
    margin: 0 !important;
}
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-options {
    display: flex;
    flex-direction: column;
    gap: 10px;
    margin: 0 0 18px;
}
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-option {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin: 0;
    padding: 12px 14px;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    background: #fff;
}
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-option-price {
    margin-inline-start: auto;
    font-weight: 750;
}
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-note {
    margin: 12px 0 16px;
    line-height: 1.9;
}
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions {
    display: grid !important;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px !important;
    margin-top: 16px;
    align-items: stretch;
}
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions > a.ld-zibal-button,
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions > a.ld-zibal-button:link,
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions > a.ld-zibal-button:visited {
    display: inline-flex !important;
    justify-content: center;
    align-items: center;
    box-sizing: border-box;
    width: 100%;
    min-height: 46px;
    margin: 0 !important;
    padding: 10px 14px !important;
    border: 1px solid #c31120;
    border-radius: 9px;
    background: #e11d2e;
    color: #fff;
    text-decoration: none !important;
    text-align: center;
    font-family: inherit;
    font-size: 15px;
    font-weight: 700;
    line-height: 1.5;
    transition: background-color .18s ease, color .18s ease;
}
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions > a.ld-zibal-button--secondary,
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions > a.ld-zibal-button--secondary:link,
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions > a.ld-zibal-button--secondary:visited {
    color: #c31120;
    background: #fff;
}
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions > a.ld-zibal-button:hover,
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions > a.ld-zibal-button:focus-visible {
    color: #fff;
    background: #ae1220;
}
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions > a.ld-zibal-button--secondary:hover,
.ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions > a.ld-zibal-button--secondary:focus-visible {
    background: #fff0f1;
    color: #ae1220;
}
@media (max-width: 380px) {
    .ld-enrollment .ld-zibal-tab-bar .ld-zibal-auth-actions {
        grid-template-columns: 1fr;
    }
}
LDZ_INLINE_CSS;
		echo '<style id="ld-zibal-frontend-inline-css">' . $css . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bundled trusted CSS.
	}

	/** Inline frontend behavior: no publicly accessible asset file required. */
	public function print_inline_js() {
		$js = <<<'LDZ_INLINE_JS'
/**
 * LearnDash Modern course sidebar integration.
 *
 * Guests: preserve LearnDash content/access controls, but replace the visual
 * sales/status area (.ld-enrollment) with the Zibal price/login/signup card.
 * Signed-in visitors: keep the LearnDash markup and insert only our checkout.
 */
(function () {
    'use strict';

    function positionCheckout() {
        var sidebar = document.querySelector( '.ld-enrollment' );
        var guestCheckout = document.querySelector( '.ld-zibal-checkout--guest' );
        var checkout = guestCheckout || document.querySelector( '.ld-zibal-checkout--auto' );

        if ( ! checkout || ! sidebar ) {
            return false;
        }

        if ( guestCheckout ) {
            // Do not affect authenticated users, or LearnDash lessons/tabs.
            var panel = sidebar.querySelector( '.ld-zibal-tab-bar' );
            if ( ! panel ) {
                panel = document.createElement( 'div' );
                panel.className = 'ld-tab-bar ld-zibal-tab-bar';
                panel.setAttribute( 'dir', 'rtl' );
            }

            // Move our actual checkout, including course variations and both
            // account links; do not clone forms or create duplicate controls.
            panel.appendChild( guestCheckout );
            sidebar.appendChild( panel );
            sidebar.classList.add( 'ld-zibal-enrollment-replaced' );
            return true;
        }

        var pricing = sidebar.querySelector( '.ld-enrollment__pricing' );
        if ( pricing ) {
            pricing.appendChild( checkout );
        } else if ( checkout.classList.contains( 'ld-zibal-checkout--closed' ) ) {
            sidebar.appendChild( checkout );
        }

        if ( checkout.classList.contains( 'ld-zibal-checkout--closed' ) ) {
            var selectors = '.ld-enrollment__status, .ld-enrollment__status-label, .ld-enrollment__message, .ld-enrollment__description';
            Array.prototype.forEach.call( sidebar.querySelectorAll( selectors ), function ( el ) {
                if ( el.contains( checkout ) || el.querySelector( 'a, button, form' ) ) {
                    return;
                }
                var message = ( el.textContent || '' ).replace( /\s+/g, ' ' ).trim();
                if ( [ 'بسته', 'این دوره در حال حاضر بسته است', 'بسته این دوره در حال حاضر بسته است', 'Closed', 'This course is currently closed' ].indexOf( message ) !== -1 ) {
                    el.classList.add( 'ld-zibal-closed-status-hidden' );
                }
            } );
        }
        return true;
    }

    function initialize() {
        if ( positionCheckout() ) {
            return;
        }
        // Some LearnDash Modern templates render the sidebar asynchronously.
        // Observe briefly and stop after successful placement.
        var observer = new MutationObserver( function () {
            if ( positionCheckout() ) {
                observer.disconnect();
                clearTimeout( stop );
            }
        } );
        observer.observe( document.body, { childList: true, subtree: true } );
        var stop = setTimeout( function () { observer.disconnect(); }, 5000 );
    }

    if ( 'loading' === document.readyState ) {
        document.addEventListener( 'DOMContentLoaded', initialize );
    } else {
        initialize();
    }
}());
LDZ_INLINE_JS;
		echo '<script id="ld-zibal-frontend-inline-js">' . $js . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bundled trusted JavaScript.
	}

	/**
	 * Render the [ld_zibal_button] shortcode.
	 *
	 * Attributes: course_id, group_id, text.
	 * With no ID, the current course/group post is used.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string HTML.
	 */
	public function render_button( $atts ) {
		$atts = shortcode_atts(
			array(
				'course_id' => 0,
				'group_id'  => 0,
				'text'      => '',
			),
			$atts,
			'ld_zibal_button'
		);

		$product_id   = 0;
		$product_type = '';

		if ( ! empty( $atts['course_id'] ) ) {
			$product_id   = (int) $atts['course_id'];
			$product_type = 'course';
		} elseif ( ! empty( $atts['group_id'] ) ) {
			$product_id   = (int) $atts['group_id'];
			$product_type = 'group';
		} else {
			$current = get_the_ID();
			$type    = $current ? LD_Zibal_Enrollment::get_product_type( $current ) : false;
			if ( $type ) {
				$product_id   = $current;
				$product_type = $type;
			}
		}

		if ( ! $product_id || ! $product_type ) {
			return '';
		}

		$text = '' !== $atts['text'] ? $atts['text'] : (string) LD_Zibal_Settings::get( 'button_text' );

		return self::render_for_product( $product_id, $product_type, $text );
	}

	/**
	 * Render the payment button (or login / already-enrolled state) for
	 * one course or group.
	 *
	 * Shared by the shortcode, the automatic course-page button and the
	 * price-box (infobar) placement. All user-facing text is Persian:
	 * this is a Persian site and the frontend has no English strings.
	 *
	 * @param int    $product_id   Course or group ID.
	 * @param string $product_type "course" or "group".
	 * @param string $text         Button text; the setting default when empty.
	 * @param bool   $in_infobar   True when the checkout belongs in the
	 *                             price box: guests see the options
	 *                             without a second login button, because
	 *                             the price box already has one.
	 * @param bool   $auto         True for the automatic placement: the
	 *                             block gets the ld-zibal-checkout--auto
	 *                             class so the frontend script can move
	 *                             it into the price box.
	 * @return string HTML.
	 */
	public static function render_for_product( $product_id, $product_type, $text = '', $in_infobar = false, $auto = false ) {
		if ( 'publish' !== get_post_status( $product_id ) ) {
			return '';
		}

		if ( ! LD_Zibal_Settings::is_enabled() || ! LD_Zibal_Settings::is_configured() ) {
			return '';
		}


		$pricing = LD_Zibal_Enrollment::get_product_price( $product_id, $product_type );
		if ( ! in_array( $pricing['type'], array( 'paynow', 'closed' ), true ) ) {
			return '';
		}
		$price   = $pricing['price'];
		$options = LD_Zibal_Options::get_option_prices( $product_id, $product_type );

		if ( ! $options['variable'] && $price <= 0 ) {
			return '<p class="ld-zibal-note">' . esc_html__( 'این دوره رایگان است.', 'learndash-zibal-gateway' ) . '</p>';
		}

		$user_id = get_current_user_id();

		if ( $user_id && LD_Zibal_Enrollment::user_is_enrolled( $user_id, $product_id, $product_type ) ) {
			return '<p class="ld-zibal-note ld-zibal-has-access">'
				. esc_html__( 'شما قبلاً به این دوره دسترسی دارید.', 'learndash-zibal-gateway' )
				. ' <a href="' . esc_url( get_permalink( $product_id ) ) . '">'
				. esc_html__( 'باز کردن دوره', 'learndash-zibal-gateway' )
				. '</a></p>';
		}

		if ( '' === $text ) {
			$text = (string) LD_Zibal_Settings::get( 'button_text' );
		}

		$html = '<div class="ld-zibal-checkout' . ( $auto ? ' ld-zibal-checkout--auto' : '' ) . ( ! $user_id ? ' ld-zibal-checkout--guest' : '' ) . ( 'closed' === $pricing['type'] ? ' ld-zibal-checkout--closed' : '' ) . '">';

		if ( ! $user_id ) {
			if ( $options['variable'] ) {
				$html .= self::render_options_list( $options['options'], false );
			} else {
				$html .= '<p class="ld-zibal-price">' . esc_html( LD_Zibal_Enrollment::format_price( $price ) ) . '</p>';
			}
			$html .= '<p class="ld-zibal-note">' . esc_html__( 'برای خرید این دوره، لطفاً وارد حساب کاربری خود شوید یا ثبت‌نام کنید.', 'learndash-zibal-gateway' ) . '</p>';
			$login_url = wp_login_url( get_permalink( $product_id ) );
			$signup_url = add_query_arg( 'redirect_to', get_permalink( $product_id ), wp_registration_url() );
			$html .= '<div class="ld-zibal-auth-actions">';
			$html .= '<a class="ld-zibal-button" href="' . esc_url( $login_url ) . '">' . esc_html__( 'ورود', 'learndash-zibal-gateway' ) . '</a>';
			$html .= '<a class="ld-zibal-button ld-zibal-button--secondary" href="' . esc_url( $signup_url ) . '">' . esc_html__( 'ثبت‌نام', 'learndash-zibal-gateway' ) . '</a>';
			$html .= '</div>';
			$html .= '</div>';
			return $html;
		}

		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$html .= '<input type="hidden" name="action" value="ld_zibal_start" />';
		$html .= '<input type="hidden" name="product_id" value="' . esc_attr( $product_id ) . '" />';
		$html .= '<input type="hidden" name="product_type" value="' . esc_attr( $product_type ) . '" />';
		$html .= wp_nonce_field( 'ld_zibal_start', 'ld_zibal_nonce', true, false );

		if ( $options['variable'] ) {
			$html .= self::render_options_list( $options['options'], true );
		} else {
			$html .= '<p class="ld-zibal-price">' . esc_html( LD_Zibal_Enrollment::format_price( $price ) ) . '</p>';
		}

		$html .= '<button type="submit" class="ld-zibal-button">' . esc_html( $text ) . '</button>';
		$html .= '</form></div>';

		return $html;
	}

	/**
	 * Render the two purchase options, as a radio choice inside the
	 * checkout form or as a plain list for guests.
	 *
	 * @param array $options   Options from LD_Zibal_Options::get_option_prices().
	 * @param bool  $as_radios Whether to render radio inputs.
	 * @return string HTML.
	 */
	private static function render_options_list( $options, $as_radios ) {
		$html  = '<div class="ld-zibal-options">';
		$first = true;
		foreach ( $options as $slug => $option ) {
			$html .= '<label class="ld-zibal-option">';
			if ( $as_radios ) {
				$html .= '<input type="radio" name="ld_zibal_option" value="' . esc_attr( $slug ) . '"' . checked( $first, true, false ) . ' />';
			}
			$html .= '<span class="ld-zibal-option-label">' . esc_html( $option['label'] ) . '</span>';
			$html .= '<span class="ld-zibal-option-price">' . esc_html( LD_Zibal_Enrollment::format_price( $option['price'] ) ) . '</span>';
			$html .= '</label>';
			$first = false;
		}
		$html .= '</div>';
		return $html;
	}

	/**
	 * Render the checkout inside LearnDash's classic course/group price
	 * box (the LD30 "infobar") for visitors who are not enrolled.
	 *
	 * Only fires on pages using the LD30 infobar template: the hook
	 * sits at the end of the not-enrolled infobox (after the price and
	 * action sections). The Modern course pages this site uses do not
	 * load the infobar at all, so on those pages this never runs and
	 * the content append below renders the checkout instead, with the
	 * frontend script moving it into the Modern price box.
	 *
	 * @param string $post_type Post type passed by LearnDash.
	 * @param int    $course_id Course or group ID passed by LearnDash.
	 */
	public function render_in_infobar( $post_type, $course_id ) {
		$course_id = (int) $course_id;
		if ( ! $course_id ) {
			return;
		}

		$product_type = LD_Zibal_Enrollment::get_product_type( $course_id );
		if ( ! $product_type ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( $user_id && LD_Zibal_Enrollment::user_is_enrolled( $user_id, $course_id, $product_type ) ) {
			return;
		}

		// Never double up with an explicit shortcode on the page.
		$content = get_post_field( 'post_content', $course_id );
		if ( $content && has_shortcode( $content, 'ld_zibal_button' ) ) {
			return;
		}

		$pricing = LD_Zibal_Enrollment::get_product_price( $course_id, $product_type );
		if ( ! in_array( $pricing['type'], array( 'paynow', 'closed' ), true ) ) {
			return;
		}
		if ( $pricing['price'] <= 0 && ! LD_Zibal_Options::is_variable( $course_id, $product_type ) ) {
			return;
		}

		$html = self::render_for_product( $course_id, $product_type, '', true );
		if ( '' === $html ) {
			return;
		}

		self::$infobar_rendered = true;
		echo $html;
	}

	/**
	 * Append the payment button to the course/group content.
	 *
	 * This renders the price-box variant of the checkout: on LearnDash
	 * Modern course pages a small frontend script moves it into the
	 * sidebar price box (.ld-enrollment__pricing), right under the
	 * course price. On pages without that price box it stays below the
	 * content. On classic LD30 pages the infobar hook above renders the
	 * checkout instead and this stays out, so the button is never
	 * shown twice.
	 *
	 * Runs at priority 9, before shortcodes expand (priority 11), so a
	 * page that already contains [ld_zibal_button] is detected and does
	 * not get a second button. Only Buy Now ("paynow") products get the
	 * automatic button; subscriptions, closed and free products do not.
	 * A variable product gets the button when at least one option has
	 * a price, even when the LearnDash price itself is empty.
	 * Enrolled students see nothing extra: LearnDash already shows them
	 * the course content and progress.
	 *
	 * Can be turned off in the plugin settings ("Show the payment button
	 * on course pages"); the shortcode keeps working either way.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function maybe_append_button( $content ) {
		if ( is_admin() || is_feed() ) {
			return $content;
		}
		if ( ! LD_Zibal_Settings::get( 'auto_button' ) ) {
			return $content;
		}
		if ( self::$infobar_rendered ) {
			return $content;
		}
		if ( ! is_singular( array( 'sfwd-courses', 'groups', 'sfwd-groups' ) ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		if ( has_shortcode( $content, 'ld_zibal_button' ) || false !== strpos( $content, 'ld-zibal-checkout' ) ) {
			return $content;
		}

		$product_id   = get_the_ID();
		$product_type = $product_id ? LD_Zibal_Enrollment::get_product_type( $product_id ) : false;
		if ( ! $product_type ) {
			return $content;
		}

		$pricing = LD_Zibal_Enrollment::get_product_price( $product_id, $product_type );
		if ( ! in_array( $pricing['type'], array( 'paynow', 'closed' ), true ) ) {
			return $content;
		}
		if ( $pricing['price'] <= 0 && ! LD_Zibal_Options::is_variable( $product_id, $product_type ) ) {
			return $content;
		}

		$user_id = get_current_user_id();
		if ( $user_id && LD_Zibal_Enrollment::user_is_enrolled( $user_id, $product_id, $product_type ) ) {
			return $content;
		}

		$button = self::render_for_product( $product_id, $product_type, '', true, true );
		if ( '' === $button ) {
			return $content;
		}

		return $content . $button;
	}

	/**
	 * Handle the checkout initiation POST.
	 */
	public function handle_start() {
		$fallback = home_url( '/' );

		if ( ! isset( $_POST['ld_zibal_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['ld_zibal_nonce'] ) ), 'ld_zibal_start' ) ) {
			wp_die( esc_html__( 'Security check failed. Please go back and try again.', 'learndash-zibal-gateway' ), 403 );
		}

		$product_id   = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
		$product_type = isset( $_POST['product_type'] ) ? sanitize_key( wp_unslash( $_POST['product_type'] ) ) : '';
		$product_url  = $product_id ? get_permalink( $product_id ) : $fallback;
		if ( ! $product_url ) {
			$product_url = $fallback;
		}

		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			wp_safe_redirect( wp_login_url( $product_url ) );
			exit;
		}

		if ( ! in_array( $product_type, array( 'course', 'group' ), true ) || LD_Zibal_Enrollment::get_product_type( $product_id ) !== $product_type ) {
			$this->redirect_with_result( $product_url, 'error', 'invalid_product' );
		}

		if ( ! LD_Zibal_Settings::is_enabled() || ! LD_Zibal_Settings::is_configured() ) {
			$this->redirect_with_result( $product_url, 'error', 'gateway_disabled' );
		}

		if ( 'publish' !== get_post_status( $product_id ) ) {
			$this->redirect_with_result( $product_url, 'error', 'invalid_product' );
		}
		$access_mode = LD_Zibal_Enrollment::get_product_price( $product_id, $product_type );
		if ( ! in_array( $access_mode['type'], array( 'paynow', 'closed' ), true ) ) {
			$this->redirect_with_result( $product_url, 'error', 'invalid_product' );
		}

		if ( LD_Zibal_Enrollment::user_is_enrolled( $user_id, $product_id, $product_type ) ) {
			$this->redirect_with_result( $product_url, 'success', 'already_enrolled' );
		}

		// The option comes from the buyer's choice, but the price is
		// always re-resolved server-side from the stored option prices.
		$option      = isset( $_POST['ld_zibal_option'] ) ? sanitize_key( wp_unslash( $_POST['ld_zibal_option'] ) ) : '';
		$option_data = LD_Zibal_Options::get_option_prices( $product_id, $product_type );
		$price       = 0;

		if ( $option_data['variable'] ) {
			if ( ! LD_Zibal_Options::is_valid_option( $option ) ) {
				$this->redirect_with_result( $product_url, 'error', 'invalid_option' );
			}
			$price = LD_Zibal_Options::get_option_price( $product_id, $product_type, $option );
		} else {
			$option  = '';
			$pricing = LD_Zibal_Enrollment::get_product_price( $product_id, $product_type );
			$price   = $pricing['price'];
		}

		$amount_rial = LD_Zibal_Settings::price_to_rial( $price );

		if ( $amount_rial < LD_Zibal_API::MIN_AMOUNT_RIAL ) {
			$this->redirect_with_result( $product_url, 'error', 'amount_too_low' );
		}

		// Create the pending record first so the order ID is stable.
		$order_id = 'LDZ-' . time() . '-' . wp_generate_password( 6, false, false );

		$payment_id = LD_Zibal_Payments::create_pending(
			array(
				'user_id'      => $user_id,
				'product_id'   => $product_id,
				'product_type' => $product_type,
				'amount_rial'  => $amount_rial,
				'order_id'     => $order_id,
				'option'       => $option,
				'test_mode'    => LD_Zibal_Settings::is_test_mode() ? 1 : 0,
			)
		);

		if ( is_wp_error( $payment_id ) ) {
			LD_Zibal_Logger::log( 'Could not create payment record.', array( 'error' => $payment_id->get_error_message() ) );
			$this->redirect_with_result( $product_url, 'error', 'internal' );
		}

		$api = new LD_Zibal_API( LD_Zibal_Settings::get_merchant() );

		/* translators: %s: course/group title. */
		$description = sprintf( __( 'Payment for %s', 'learndash-zibal-gateway' ), get_the_title( $product_id ) );
		if ( '' !== $option ) {
			$description .= ' — ' . LD_Zibal_Options::get_option_label( $option );
		}

		$response = $api->request_payment(
			array(
				'amount'       => $amount_rial,
				'callback_url' => home_url( '?ld_zibal_callback=1' ),
				'order_id'     => $order_id,
				'description'  => $description,
				'mobile'       => $this->get_payer_mobile( $user_id ),
			)
		);

		if ( is_wp_error( $response ) ) {
			LD_Zibal_Payments::mark_failed( $payment_id, 'failed', $response->get_error_message() );
			LD_Zibal_Logger::log(
				'Zibal request failed.',
				array(
					'payment_id' => $payment_id,
					'error'      => $response->get_error_message(),
					'data'       => $response->get_error_data(),
				)
			);
			$this->redirect_with_result( $product_url, 'error', 'gateway_error' );
		}

		$track_id = (string) $response['trackId'];
		LD_Zibal_Payments::update_meta( $payment_id, 'track_id', $track_id );

		LD_Zibal_Logger::log(
			'Zibal request created, redirecting to gateway.',
			array(
				'payment_id'  => $payment_id,
				'order_id'    => $order_id,
				'track_id'    => $track_id,
				'amount_rial' => $amount_rial,
			)
		);

		// External redirect to the fixed Zibal host (allowlisted above).
		wp_redirect( $api->get_start_url( $track_id ) );
		exit;
	}

	/**
	 * Guess the payer mobile for Zibal's saved-cards feature.
	 *
	 * On sites using mobile-number login (e.g. DIGITS) the username is the
	 * mobile number. Only values matching an Iranian mobile pattern are
	 * sent, and only when the filter does not override them.
	 *
	 * @param int $user_id User ID.
	 * @return string Mobile number or empty string.
	 */
	private function get_payer_mobile( $user_id ) {
		$user   = get_user_by( 'id', $user_id );
		$mobile = '';

		if ( $user && preg_match( '/^09\d{9}$/', $user->user_login ) ) {
			$mobile = $user->user_login;
		}

		/**
		 * Filter the mobile number sent to Zibal (surfaces saved cards).
		 *
		 * @param string $mobile  Mobile number or empty string.
		 * @param int    $user_id Buyer user ID.
		 */
		return (string) apply_filters( 'ld_zibal_payer_mobile', $mobile, $user_id );
	}

	/**
	 * Redirect to a URL with a result indicator for the notice display.
	 *
	 * @param string $url    Base URL.
	 * @param string $result Result key: success, failed, cancelled, error.
	 * @param string $msg    Message key.
	 */
	private function redirect_with_result( $url, $result, $msg ) {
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

	/**
	 * Prepend a result notice to course/group content after redirect.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function maybe_show_result_notice( $content ) {
		if ( ! is_singular( array( 'sfwd-courses', 'groups', 'sfwd-groups' ) ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		if ( ! isset( $_GET['ld_zibal_result'] ) ) {
			return $content;
		}

		$result = sanitize_key( wp_unslash( $_GET['ld_zibal_result'] ) );
		$msg    = isset( $_GET['ld_zibal_msg'] ) ? sanitize_key( wp_unslash( $_GET['ld_zibal_msg'] ) ) : '';

		$message = self::get_notice_message( $result, $msg );
		if ( '' === $message ) {
			return $content;
		}

		$class = ( 'success' === $result ) ? 'ld-zibal-notice-success' : 'ld-zibal-notice-error';
		$notice = '<div class="ld-zibal-notice ' . esc_attr( $class ) . '" role="status">' . esc_html( $message ) . '</div>';

		return $notice . $content;
	}

	/**
	 * Map result/message keys to display text.
	 *
	 * Only our own keys are ever rendered; nothing from the gateway or
	 * the query string is printed raw.
	 *
	 * @param string $result Result key.
	 * @param string $msg    Message key.
	 * @return string
	 */
	public static function get_notice_message( $result, $msg ) {
		$messages = array(
			'success' => array(
				'paid'             => __( 'پرداخت با موفقیت انجام شد. شما اکنون به این دوره دسترسی دارید.', 'learndash-zibal-gateway' ),
				'already_enrolled' => __( 'شما قبلاً به این دوره دسترسی دارید.', 'learndash-zibal-gateway' ),
				'already_verified' => __( 'این پرداخت قبلاً تأیید شده است. شما به این دوره دسترسی دارید.', 'learndash-zibal-gateway' ),
			),
			'failed'  => array(
				'not_paid'         => __( 'پرداخت انجام نشد. لطفاً دوباره تلاش کنید.', 'learndash-zibal-gateway' ),
				'verify_failed'    => __( 'پرداخت تأیید نشد. اگر مبلغی از حساب شما کسر شده است، لطفاً با پشتیبانی تماس بگیرید.', 'learndash-zibal-gateway' ),
				'amount_mismatch'  => __( 'پرداخت تأیید نشد. اگر مبلغی از حساب شما کسر شده است، لطفاً با پشتیبانی تماس بگیرید.', 'learndash-zibal-gateway' ),
			),
			'cancelled' => array(
				'cancelled'        => __( 'پرداخت لغو شد.', 'learndash-zibal-gateway' ),
			),
			'error'   => array(
				'invalid_product'  => __( 'این دوره یا گروه یافت نشد.', 'learndash-zibal-gateway' ),
				'invalid_option'   => __( 'لطفاً یک گزینه خرید را انتخاب کنید و دوباره تلاش کنید.', 'learndash-zibal-gateway' ),
				'gateway_disabled' => __( 'پرداخت آنلاین در حال حاضر در دسترس نیست.', 'learndash-zibal-gateway' ),
				'amount_too_low'   => __( 'خرید آنلاین این دوره امکان‌پذیر نیست. لطفاً با پشتیبانی تماس بگیرید.', 'learndash-zibal-gateway' ),
				'gateway_error'    => __( 'درگاه پرداخت در حال حاضر در دسترس نیست. لطفاً بعداً دوباره تلاش کنید.', 'learndash-zibal-gateway' ),
				'internal'         => __( 'مشکلی پیش آمد. لطفاً دوباره تلاش کنید.', 'learndash-zibal-gateway' ),
				'not_found'        => __( 'رکورد پرداخت یافت نشد. اگر مبلغی از حساب شما کسر شده است، لطفاً با پشتیبانی تماس بگیرید.', 'learndash-zibal-gateway' ),
			),
		);

		if ( isset( $messages[ $result ][ $msg ] ) ) {
			return $messages[ $result ][ $msg ];
		}
		if ( 'success' === $result ) {
			return $messages['success']['paid'];
		}
		return __( 'پرداخت انجام نشد. لطفاً دوباره تلاش کنید.', 'learndash-zibal-gateway' );
	}
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]