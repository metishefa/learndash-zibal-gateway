<?php
/**
 * Uninstall: remove the settings option.
 *
 * Payment records are financial history and are intentionally KEPT.
 * Delete them from LearnDash LMS > Zibal Payments if you really want
 * them gone.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'ld_zibal_settings' );

[executed on device: HQ-5WST-0254 (3ec25c5b-e342-40ed-8edf-40408b651f49)]