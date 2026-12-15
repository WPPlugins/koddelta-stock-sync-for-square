<?php
/**
 * Kaldırma: ssfs_* seçenekleri ve zamanlanmış işler silinir. Ürünler/siparişler silinmez;
 * `_ssfs_*` ürün meta'sı yalnız ayarda "bağları sil" işaretliyse silinir.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/uninstall-cleanup.php';
ssfs_uninstall_cleanup();
