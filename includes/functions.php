<?php
/**
 * Shared helper functions.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pro kapısı. Freemius lisansı ya da `ssfs_is_pro` süzgeci.
 *
 * @return bool
 */
function ssfs_is_pro() {
	$pro = false;
	if ( function_exists( 'ssfs_fs' ) ) {
		$fs = ssfs_fs();
		if ( is_object( $fs ) ) {
			$pro = (bool) $fs->can_use_premium_code();
		}
	}
	return (bool) apply_filters( 'ssfs_is_pro', $pro );
}
