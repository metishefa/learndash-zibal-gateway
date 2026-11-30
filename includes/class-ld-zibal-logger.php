<?php
/**
 * Debug logger.
 *
 * Writes to wp-content/uploads/ld-zibal-logs/debug.log only when debug
 * logging is enabled in the plugin settings. The log directory is protected
 * with an index.php and an .htaccess deny rule. Merchant IDs are masked
 * before writing.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LD_Zibal_Logger {

	/**
	 * Write a log line.
	 *
	 * @param string $message Log message.
	 * @param array  $context Optional context data (JSON-encoded).
	 */
	public static function log( $message, $context = array() ) {
		if ( ! LD_Zibal_Settings::get( 'debug_log' ) ) {
			return;
		}

		$dir = self::get_log_dir();
		if ( ! $dir ) {
			return;
		}

		$context = self::scrub( $context );

		$line = '[' . ld_zibal_jalali_date( current_datetime()->getTimestamp(), true ) . '] ' . $message;
		if ( ! empty( $context ) ) {
			$line .= ' ' . wp_json_encode( $context );
		}
		$line .= PHP_EOL;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents -- Log file write.
		file_put_contents( $dir . '/debug.log', $line, FILE_APPEND | LOCK_EX );
	}

	/**
	 * Get (and create, if needed) the protected log directory.
	 *
	 * @return string|false Directory path, or false on failure.
	 */
	private static function get_log_dir() {
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			return false;
		}

		$dir = trailingslashit( $upload['basedir'] ) . 'ld-zibal-logs';

		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
			// Block direct web access to the log directory.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents -- Protection files.
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents -- Protection files.
			file_put_contents( $dir . '/.htaccess', "deny from all\n" );
		}

		return $dir;
	}

	/**
	 * Mask sensitive values in context data before logging.
	 *
	 * @param mixed $data Context data.
	 * @return mixed Scrubbed data.
	 */
	private static function scrub( $data ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				if ( 'merchant' === $key && is_string( $value ) && '' !== $value ) {
					$data[ $key ] = substr( $value, 0, 2 ) . '***';
				} else {
					$data[ $key ] = self::scrub( $value );
				}
			}
		}
		return $data;
	}
}

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]