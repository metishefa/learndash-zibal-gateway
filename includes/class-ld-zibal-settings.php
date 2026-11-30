<?php
/**
 * Plugin settings.
 *
 * Stored as a single option array (LD_ZIBAL_OPTION). The settings page lives
 * under the LearnDash LMS menu when LearnDash is active, and under Settings
 * otherwise.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_Settings {

	/**
	 * Singleton instance.
	 *
	 * @var LD_Zibal_Settings|null
	 */
	private static $instance = null;

	/**
	 * Cached option values.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Get the singleton instance and hook the admin UI.
	 *
	 * @return LD_Zibal_Settings
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			add_action( 'admin_menu', array( self::$instance, 'add_menu' ) );
			add_action( 'admin_init', array( self::$instance, 'register' ) );
		}
		return self::$instance;
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			'enabled'        => 0,
			'test_mode'      => 1,
			'merchant_id'    => '',
			'price_currency' => 'IRT',
			'button_text'    => 'پرداخت با زیبال',
			'auto_button'    => 1,
			'return_url'     => '',
			'cancel_url'     => '',
			'debug_log'      => 0,
			'native_gateway' => 0,
		);
	}

	/**
	 * Get all settings merged over defaults.
	 *
	 * @return array
	 */
	public static function get_all() {
		if ( null === self::$cache ) {
			$saved       = get_option( LD_ZIBAL_OPTION, array() );
			self::$cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::get_defaults() );
		}
		return self::$cache;
	}

	/**
	 * Get one setting value.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * Whether the gateway is enabled and usable.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return (bool) self::get( 'enabled' );
	}

	/**
	 * Whether test mode is on. In test mode the literal Zibal test
	 * merchant "zibal" is used on the same API host.
	 *
	 * @return bool
	 */
	public static function is_test_mode() {
		return (bool) self::get( 'test_mode' );
	}

	/**
	 * The merchant ID to send to Zibal.
	 *
	 * @return string
	 */
	public static function get_merchant() {
		if ( self::is_test_mode() ) {
			return 'zibal';
		}
		return (string) self::get( 'merchant_id' );
	}

	/**
	 * Whether the gateway is fully configured for the current mode.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		if ( self::is_test_mode() ) {
			return true;
		}
		return '' !== trim( (string) self::get( 'merchant_id' ) );
	}

	/**
	 * Convert a LearnDash price to the Rial amount Zibal expects.
	 *
	 * LearnDash prices on this site are in Toman; Zibal only speaks Rial.
	 *
	 * @param float|int|string $price Price in the configured currency.
	 * @return int Amount in Rial.
	 */
	public static function price_to_rial( $price ) {
		$price = (float) $price;
		if ( 'IRT' === self::get( 'price_currency' ) ) {
			return (int) round( $price * 10 );
		}
		return (int) round( $price );
	}

	/**
	 * Add the settings page to the admin menu.
	 */
	public function add_menu() {
		$parent = ld_zibal_is_learndash_active() ? 'learndash-lms' : 'options-general.php';
		add_submenu_page(
			$parent,
			__( 'Zibal Gateway', 'learndash-zibal-gateway' ),
			__( 'Zibal Gateway', 'learndash-zibal-gateway' ),
			'manage_options',
			'ld-zibal-settings',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the option with sanitization.
	 */
	public function register() {
		register_setting( 'ld_zibal_settings_group', LD_ZIBAL_OPTION, array( $this, 'sanitize' ) );
	}

	/**
	 * Sanitize settings input.
	 *
	 * @param array $input Raw input.
	 * @return array Sanitized values.
	 */
	public function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::get_defaults();

		$clean = array(
			'enabled'        => ! empty( $input['enabled'] ) ? 1 : 0,
			'test_mode'      => ! empty( $input['test_mode'] ) ? 1 : 0,
			'merchant_id'    => isset( $input['merchant_id'] ) ? sanitize_text_field( wp_unslash( $input['merchant_id'] ) ) : '',
			'price_currency' => ( isset( $input['price_currency'] ) && 'IRR' === $input['price_currency'] ) ? 'IRR' : 'IRT',
			'button_text'    => isset( $input['button_text'] ) ? sanitize_text_field( wp_unslash( $input['button_text'] ) ) : $defaults['button_text'],
			'auto_button'    => ! empty( $input['auto_button'] ) ? 1 : 0,
			'return_url'     => isset( $input['return_url'] ) ? esc_url_raw( $input['return_url'] ) : '',
			'cancel_url'     => isset( $input['cancel_url'] ) ? esc_url_raw( $input['cancel_url'] ) : '',
			'debug_log'      => ! empty( $input['debug_log'] ) ? 1 : 0,
			'native_gateway' => ! empty( $input['native_gateway'] ) ? 1 : 0,
		);

		self::$cache = $clean;
		return $clean;
	}

	/**
	 * Render the settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s            = self::get_all();
		$callback_url = home_url( '?ld_zibal_callback=1' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Zibal Gateway for LearnDash', 'learndash-zibal-gateway' ); ?></h1>
			<p><?php esc_html_e( 'Accept online payments for LearnDash courses and groups through Zibal. Payments are verified server-side before the student is enrolled.', 'learndash-zibal-gateway' ); ?></p>

			<?php settings_errors(); ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'ld_zibal_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable gateway', 'learndash-zibal-gateway' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[enabled]" value="1" <?php checked( $s['enabled'], 1 ); ?> /> <?php esc_html_e( 'Enable Zibal payments', 'learndash-zibal-gateway' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Test mode', 'learndash-zibal-gateway' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[test_mode]" value="1" <?php checked( $s['test_mode'], 1 ); ?> /> <?php esc_html_e( 'Use the Zibal test merchant (no real money)', 'learndash-zibal-gateway' ); ?></label>
							<p class="description"><?php esc_html_e( 'In test mode the literal merchant "zibal" is used on the same API host. Turn this off and enter your real merchant ID to take live payments.', 'learndash-zibal-gateway' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ld-zibal-merchant"><?php esc_html_e( 'Merchant ID', 'learndash-zibal-gateway' ); ?></label></th>
						<td>
							<input type="text" id="ld-zibal-merchant" class="regular-text" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[merchant_id]" value="<?php echo esc_attr( $s['merchant_id'] ); ?>" autocomplete="off" />
							<p class="description"><?php esc_html_e( 'Your merchant ID from the Zibal panel. Only used when test mode is off.', 'learndash-zibal-gateway' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'LearnDash prices are in', 'learndash-zibal-gateway' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[price_currency]" value="IRT" <?php checked( $s['price_currency'], 'IRT' ); ?> /> <?php esc_html_e( 'Toman (prices are multiplied by 10 for Zibal)', 'learndash-zibal-gateway' ); ?></label><br />
							<label><input type="radio" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[price_currency]" value="IRR" <?php checked( $s['price_currency'], 'IRR' ); ?> /> <?php esc_html_e( 'Rial (prices are sent as-is)', 'learndash-zibal-gateway' ); ?></label>
							<p class="description"><?php esc_html_e( 'Zibal only accepts amounts in Rial. The minimum payment is 1,000 Rial.', 'learndash-zibal-gateway' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ld-zibal-button"><?php esc_html_e( 'Button text', 'learndash-zibal-gateway' ); ?></label></th>
						<td>
							<input type="text" id="ld-zibal-button" class="regular-text" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[button_text]" value="<?php echo esc_attr( $s['button_text'] ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Show button on course pages', 'learndash-zibal-gateway' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[auto_button]" value="1" <?php checked( $s['auto_button'], 1 ); ?> /> <?php esc_html_e( 'Automatically show the payment button in the course price box', 'learndash-zibal-gateway' ); ?></label>
							<p class="description"><?php esc_html_e( 'Only Buy Now products with a price get the button, and only for visitors who are not already enrolled. It appears in LearnDash\'s price box, next to the course price (a small script moves it there when the page loads); on pages without that price box it stays below the course content. Pages that already contain the shortcode are never given a second button. Turn this off to place buttons only with the shortcode.', 'learndash-zibal-gateway' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ld-zibal-return"><?php esc_html_e( 'Return URL after success', 'learndash-zibal-gateway' ); ?></label></th>
						<td>
							<input type="url" id="ld-zibal-return" class="regular-text" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[return_url]" value="<?php echo esc_attr( $s['return_url'] ); ?>" placeholder="<?php echo esc_attr__( 'Leave empty to return to the course page', 'learndash-zibal-gateway' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ld-zibal-cancel"><?php esc_html_e( 'URL after cancel / failure', 'learndash-zibal-gateway' ); ?></label></th>
						<td>
							<input type="url" id="ld-zibal-cancel" class="regular-text" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[cancel_url]" value="<?php echo esc_attr( $s['cancel_url'] ); ?>" placeholder="<?php echo esc_attr__( 'Leave empty to return to the course page', 'learndash-zibal-gateway' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Debug log', 'learndash-zibal-gateway' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[debug_log]" value="1" <?php checked( $s['debug_log'], 1 ); ?> /> <?php esc_html_e( 'Write requests, callbacks and verification results to a protected log file', 'learndash-zibal-gateway' ); ?></label>
							<p class="description"><?php esc_html_e( 'Log file: wp-content/uploads/ld-zibal-logs/debug.log. Merchant IDs are masked. Turn off when not debugging.', 'learndash-zibal-gateway' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Native gateway (experimental)', 'learndash-zibal-gateway' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( LD_ZIBAL_OPTION ); ?>[native_gateway]" value="1" <?php checked( $s['native_gateway'], 1 ); ?> /> <?php esc_html_e( 'Register Zibal in the LearnDash Payments gateway list', 'learndash-zibal-gateway' ); ?></label>
							<p class="description"><?php esc_html_e( 'Experimental. LearnDash does not publicly document its gateway base class, so this registration is guarded and may simply not appear on some LearnDash versions. The shortcode checkout works with or without it. Test on staging first.', 'learndash-zibal-gateway' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'How to use', 'learndash-zibal-gateway' ); ?></h2>
				<ol>
					<li><?php esc_html_e( 'Set the course price in the course settings (Buy Now access mode). The payment button appears automatically in the course price box.', 'learndash-zibal-gateway' ); ?></li>
					<li><?php esc_html_e( 'For two prices per course, open the course and fill in the "Course Variations" box: one price with online support, one without. The buyer picks a variation on the course page and the chosen variation is recorded on the order.', 'learndash-zibal-gateway' ); ?></li>
					<li><?php printf(
						/* translators: %s: shortcode. */
						esc_html__( 'To place the button somewhere else instead, use the shortcode %s on any page (with course_id or group_id to pick the product).', 'learndash-zibal-gateway' ),
						'<code>[ld_zibal_button]</code>'
					); ?></li>
					<li><?php esc_html_e( 'The student must be logged in. After a verified payment they are enrolled automatically.', 'learndash-zibal-gateway' ); ?></li>
				</ol>
				<p>
					<?php esc_html_e( 'Callback URL (sent to Zibal with every payment request):', 'learndash-zibal-gateway' ); ?>
					<code><?php echo esc_html( $callback_url ); ?></code>
				</p>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
