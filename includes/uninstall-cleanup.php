<?php
/**
 * Kaldırma temizliği: WP.org sürümünde uninstall.php, Freemius sürümünde after_uninstall kancası çağırır.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

/**
 * Seçenekleri, zamanlanmış işleri ve (isteğe bağlı) ürün bağlarını siler.
 *
 * @return void
 */
function ssfs_uninstall_cleanup() {
	$ssfs_settings = get_option( 'ssfs_settings', array() );
	$ssfs_purge    = is_array( $ssfs_settings ) && ! empty( $ssfs_settings['delete_links'] );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'ssfs' );
	}

	if ( $ssfs_purge ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_ssfs_' ) . '%' ) );
	}

	foreach ( array( 'ssfs_settings', 'ssfs_token', 'ssfs_locations', 'ssfs_log', 'ssfs_last_sync', 'ssfs_sync_state', 'ssfs_webhook_key', 'ssfs_webhook_sub', 'ssfs_alert_fails', 'ssfs_alert_last', 'ssfs_alert_seen' ) as $ssfs_opt ) {
		delete_option( $ssfs_opt );
	}
	delete_metadata( 'user', 0, 'ssfs_promo_dismissed', '', true );
	delete_transient( 'ssfs_sync_lock' );
	// Webhook aboneliği (Pro) için Square'e silme isteği gönderilmez; abonelik Square panelinden kaldırılabilir.
}
