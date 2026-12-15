<?php
/**
 * Plugin Name:       Square Stock Sync for WooCommerce – Koddelta
 * Description:       Sync Square products, variations, prices, images and stock to WooCommerce. No OAuth: paste your Square access token.
 * Version:           0.1.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * WC requires at least: 8.0
 * WC tested up to:   10.0
 * Requires Plugins:  woocommerce
 * Author:            Artiwire
 * License:           GPL-2.0-or-later
 * Text Domain:       koddelta-stock-sync-for-square
 * Domain Path:       /languages
 *
 * Not affiliated with or endorsed by Square, Inc.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

define( 'SSFS_VERSION', '0.1.2' );
define( 'SSFS_FILE', __FILE__ );
define( 'SSFS_DIR', plugin_dir_path( __FILE__ ) );
if ( ! defined( 'SSFS_URL' ) ) {
	define( 'SSFS_URL', plugin_dir_url( __FILE__ ) );
}

// Freemius kimliği. Boşken SDK yüklenmez ve eklenti Freemius'suz çalışır (docs/FREEMIUS.md).
if ( ! defined( 'SSFS_FS_ID' ) ) {
	define( 'SSFS_FS_ID', '44855' );
}
if ( ! defined( 'SSFS_FS_PUBLIC_KEY' ) ) {
	define( 'SSFS_FS_PUBLIC_KEY', 'pk_f7187f5ec2b109830b127ee3d9e9d' );
}

if ( ! function_exists( 'ssfs_fs' ) ) {
	/**
	 * Freemius instance; false when no ID is set or the SDK folder is missing.
	 *
	 * @return Freemius|false
	 */
	function ssfs_fs() {
		global $ssfs_fs;
		if ( isset( $ssfs_fs ) ) {
			return $ssfs_fs;
		}
		if ( '' === SSFS_FS_ID || '' === SSFS_FS_PUBLIC_KEY || ! file_exists( SSFS_DIR . 'freemius/start.php' ) ) {
			$ssfs_fs = false;
			return $ssfs_fs;
		}
		require_once SSFS_DIR . 'freemius/start.php';
		$ssfs_fs = fs_dynamic_init(
			array(
				'id'                  => SSFS_FS_ID,
				'slug'                => 'koddelta-stock-sync-for-square',
				'type'                => 'plugin',
				'public_key'          => SSFS_FS_PUBLIC_KEY,
				'is_premium'          => false,
				'premium_suffix'      => 'Pro',
				'has_premium_version' => true,
				'has_addons'          => false,
				'has_paid_plans'      => true,
				'is_org_compliant'    => true,
				'menu'                => array(
					'slug'    => 'ssfs-settings',
					'account' => false,
					'contact' => false,
					'support' => false,
					'parent'  => array( 'slug' => 'woocommerce' ),
				),
			)
		);
		return $ssfs_fs;
	}
}
ssfs_fs();
if ( ssfs_fs() ) {
	require_once SSFS_DIR . 'includes/uninstall-cleanup.php';
	ssfs_fs()->add_action( 'after_uninstall', 'ssfs_uninstall_cleanup' );
}

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SSFS_FILE, true );
		}
	}
);

/**
 * Woo yoksa yalnızca uyarı gösterir, hiçbir şey yüklemez.
 */
function ssfs_boot() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'ssfs_missing_woo_notice' );
		return;
	}
	require_once SSFS_DIR . 'includes/functions.php';
	require_once SSFS_DIR . 'includes/class-ssfs-api.php';
	require_once SSFS_DIR . 'includes/class-ssfs-admin-ui.php';
	require_once SSFS_DIR . 'includes/class-ssfs-guide.php';
	require_once SSFS_DIR . 'includes/class-ssfs-settings.php';
	require_once SSFS_DIR . 'includes/class-ssfs-promo.php';
	SSFS_Promo::init();
	require_once SSFS_DIR . 'includes/class-ssfs-mapper.php';
	require_once SSFS_DIR . 'includes/class-ssfs-matcher.php';
	require_once SSFS_DIR . 'includes/class-ssfs-importer.php';
	require_once SSFS_DIR . 'includes/class-ssfs-sync.php';
	SSFS_Sync::init();
	if ( ssfs_is_pro() && file_exists( SSFS_DIR . 'includes/class-ssfs-webhook__premium_only.php' ) ) {
		require_once SSFS_DIR . 'includes/class-ssfs-webhook__premium_only.php';
		SSFS_Webhook::init();
	}
	if ( ssfs_is_pro() && file_exists( SSFS_DIR . 'includes/class-ssfs-alerts__premium_only.php' ) ) {
		require_once SSFS_DIR . 'includes/class-ssfs-alerts__premium_only.php';
		SSFS_Alerts::init();
	}
	if ( ssfs_is_pro() && file_exists( SSFS_DIR . 'includes/class-ssfs-push__premium_only.php' ) ) {
		require_once SSFS_DIR . 'includes/class-ssfs-push__premium_only.php';
		SSFS_Push::init();
	}
	require_once SSFS_DIR . 'includes/class-ssfs-log.php';
	require_once SSFS_DIR . 'includes/class-ssfs-health.php';
	SSFS_Log::init();
	if ( is_admin() ) {
		SSFS_Admin_UI::init();
		SSFS_Settings::init();
		SSFS_Health::init();
	}
}
add_action( 'plugins_loaded', 'ssfs_boot' );

// Yalnız Pro pakette bulunur; WP.org çevirileri translate.wordpress.org'dan kendisi yükler.
if ( file_exists( __DIR__ . '/includes/class-ssfs-i18n__premium_only.php' ) ) {
	require_once __DIR__ . '/includes/class-ssfs-i18n__premium_only.php';
}

/**
 * Print an admin notice when WooCommerce is not active.
 */
function ssfs_missing_woo_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>' . esc_html__( 'Koddelta Stock Sync for Square requires WooCommerce to be active.', 'koddelta-stock-sync-for-square' ) . '</p></div>';
}
