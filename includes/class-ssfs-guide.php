<?php
/**
 * "Getting started" tab content.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-ssfs-admin-ui.php';

/**
 * Başlangıç sekmesi: altı kart. Her yöntem kaçışlı HTML döner.
 */
class SSFS_Guide {

	const CONSOLE_URL = 'https://developer.squareup.com/apps';
	const SUPPORT_URL = 'https://wordpress.org/support/plugin/koddelta-stock-sync-for-square/';

	/**
	 * Altı kartın tamamı.
	 *
	 * @return string
	 */
	public static function render() {
		return self::what() . self::who() . self::steps() . self::faq() . self::compare() . self::help();
	}

	/**
	 * Dış bağlantı (yeni sekme, noopener).
	 *
	 * @param string $url Adres.
	 * @param string $label Metin.
	 * @return string
	 */
	private static function ext_link( $url, $label ) {
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>';
	}

	/**
	 * What it does.
	 *
	 * @return string
	 */
	private static function what() {
		$body = '<p>' . esc_html__( 'Koddelta Stock Sync for Square connects your Square account to WooCommerce. It matches products by SKU, copies stock levels from Square into WooCommerce, and keeps them up to date, so a sale in your shop or at your counter shows up everywhere.', 'koddelta-stock-sync-for-square' ) . '</p>';
		return SSFS_Admin_UI::card( __( 'What it does', 'koddelta-stock-sync-for-square' ), $body );
	}

	/**
	 * Who it's for.
	 *
	 * @return string
	 */
	private static function who() {
		$items = array(
			array( __( 'Shop and store, one stock', 'koddelta-stock-sync-for-square' ), __( 'Run a physical store on Square POS and a WooCommerce web shop? Keep one stock count for both.', 'koddelta-stock-sync-for-square' ) ),
			array( __( 'No double selling', 'koddelta-stock-sync-for-square' ), __( 'When the last item sells at the counter, it sells out on your website too.', 'koddelta-stock-sync-for-square' ) ),
			array( __( 'Move your catalog over', 'koddelta-stock-sync-for-square' ), __( 'Create WooCommerce products, with their variations, from your Square catalog.', 'koddelta-stock-sync-for-square' ) ),
		);
		$body  = '<div class="ssfs-grid">';
		foreach ( $items as $item ) {
			$body .= '<div><h3>' . esc_html( $item[0] ) . '</h3><p>' . esc_html( $item[1] ) . '</p></div>';
		}
		return SSFS_Admin_UI::card( __( "Who it's for", 'koddelta-stock-sync-for-square' ), $body . '</div>' );
	}

	/**
	 * Set it up in 3 steps.
	 *
	 * @return string
	 */
	private static function steps() {
		$st    = SSFS_Admin_UI::setup_state();
		$done  = SSFS_Admin_UI::badge( __( 'Done', 'koddelta-stock-sync-for-square' ), 'ok' );
		$todo  = SSFS_Admin_UI::badge( __( 'To do', 'koddelta-stock-sync-for-square' ), 'warn' );
		$body  = '<ol>';
		$body .= '<li>' . esc_html__( 'Open the Square Developer Console and create an application.', 'koddelta-stock-sync-for-square' ) . ' ' . self::ext_link( self::CONSOLE_URL, __( 'Open Developer Console', 'koddelta-stock-sync-for-square' ) ) . '</li>';
		$body .= '<li>' . esc_html__( 'Under Credentials, copy the Production access token. To try it out first, use the Sandbox tab instead.', 'koddelta-stock-sync-for-square' ) . ' ' . self::ext_link( self::CONSOLE_URL, __( 'Open Developer Console', 'koddelta-stock-sync-for-square' ) ) . ' ' . ( $st['token'] ? $done : $todo ) . '</li>';
		$body .= '<li>' . esc_html__( 'Paste it on the Settings tab and save, click Test connection and choose your location, then run Sync now.', 'koddelta-stock-sync-for-square' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . SSFS_Admin_UI::HEALTH_SLUG ) ) . '">' . esc_html__( 'Sync now', 'koddelta-stock-sync-for-square' ) . '</a> ' . ( ( $st['location'] && $st['synced'] ) ? $done : $todo ) . '</li>';
		$body .= '</ol>';
		$body .= '<p class="ssfs-actions"><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . SSFS_Admin_UI::SETTINGS_SLUG . '&tab=settings' ) ) . '">' . esc_html__( 'Go to Settings', 'koddelta-stock-sync-for-square' ) . '</a></p>';
		$body .= '<p class="ssfs-note">' . esc_html__( 'Match by SKU: give each WooCommerce product the same SKU you use in Square.', 'koddelta-stock-sync-for-square' ) . '</p>';
		return SSFS_Admin_UI::card( __( 'Set it up in 3 steps', 'koddelta-stock-sync-for-square' ), $body );
	}

	/**
	 * Common questions.
	 *
	 * @return string
	 */
	private static function faq() {
		$qa   = array(
			array( __( 'How often does it sync?', 'koddelta-stock-sync-for-square' ), __( 'The plugin syncs on a regular schedule. With Pro, changes in Square arrive instantly.', 'koddelta-stock-sync-for-square' ) ),
			array( __( 'Which products are matched?', 'koddelta-stock-sync-for-square' ), __( 'Products are matched by SKU. If no product has the same SKU, one is created or skipped depending on your Create missing products setting. Conflicts are listed on the Sync health page.', 'koddelta-stock-sync-for-square' ) ),
			array( __( 'Does it change my Square data?', 'koddelta-stock-sync-for-square' ), __( 'Not in Free: it only reads from Square. Pro can optionally write WooCommerce stock back to Square.', 'koddelta-stock-sync-for-square' ) ),
			array( __( 'Is my token safe?', 'koddelta-stock-sync-for-square' ), __( 'The token is stored only in this site\'s database and sent to Square over HTTPS. It is never sent anywhere else.', 'koddelta-stock-sync-for-square' ) ),
		);
		$body = '';
		foreach ( $qa as $item ) {
			$body .= '<details><summary>' . esc_html( $item[0] ) . '</summary><p>' . esc_html( $item[1] ) . '</p></details>';
		}
		return SSFS_Admin_UI::card( __( 'Common questions', 'koddelta-stock-sync-for-square' ), $body );
	}

	/**
	 * Free vs Pro.
	 *
	 * @return string
	 */
	private static function compare() {
		$yes  = '✓';
		$no   = '—';
		$rows = array(
			array( __( 'Square to WooCommerce stock sync', 'koddelta-stock-sync-for-square' ), $yes, $yes ),
			array( __( 'Create missing products & variations', 'koddelta-stock-sync-for-square' ), $yes, $yes ),
			array( __( 'Sync health page & log', 'koddelta-stock-sync-for-square' ), $yes, $yes ),
			array( __( 'Instant sync (webhooks)', 'koddelta-stock-sync-for-square' ), $no, $yes ),
			array( __( 'WooCommerce to Square stock push', 'koddelta-stock-sync-for-square' ), $no, $yes ),
			array( __( 'Email alerts on failures and SKU conflicts', 'koddelta-stock-sync-for-square' ), $no, $yes ),
		);
		$body = '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Feature', 'koddelta-stock-sync-for-square' ) . '</th><th class="ssfs-center">' . esc_html__( 'Free', 'koddelta-stock-sync-for-square' ) . '</th><th class="ssfs-center">' . esc_html__( 'Pro', 'koddelta-stock-sync-for-square' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$body .= '<tr><td>' . esc_html( $row[0] ) . '</td><td class="ssfs-center">' . esc_html( $row[1] ) . '</td><td class="ssfs-center">' . esc_html( $row[2] ) . '</td></tr>';
		}
		$body .= '</tbody></table>';
		if ( SSFS_Admin_UI::is_pro() ) {
			$body .= '<p class="ssfs-actions">' . esc_html__( 'You are on Pro. Thank you.', 'koddelta-stock-sync-for-square' ) . '</p>';
		} else {
			$body .= '<p class="ssfs-actions"><a class="button button-primary" href="' . esc_url( SSFS_Admin_UI::upgrade_url() ) . '">' . esc_html__( 'Upgrade to Pro', 'koddelta-stock-sync-for-square' ) . '</a></p>';
		}
		return SSFS_Admin_UI::card( __( 'Free vs Pro', 'koddelta-stock-sync-for-square' ), $body );
	}

	/**
	 * Need help?
	 *
	 * @return string
	 */
	private static function help() {
		$body = '<p>' . esc_html__( 'Questions or problems? Ask on the support forum.', 'koddelta-stock-sync-for-square' ) . ' ' . self::ext_link( self::SUPPORT_URL, __( 'Open support forum', 'koddelta-stock-sync-for-square' ) ) . '</p>';
		return SSFS_Admin_UI::card( __( 'Need help?', 'koddelta-stock-sync-for-square' ), $body );
	}
}
