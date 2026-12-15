<?php
/**
 * Admin UI helpers: header strip, cards, badges, stylesheet.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

/**
 * Yönetim ekranlarının ortak parçaları. Her yöntem kaçışlı HTML döner.
 */
class SSFS_Admin_UI {

	const SETTINGS_SLUG = 'ssfs-settings';
	const HEALTH_SLUG   = 'ssfs-health';
	const UPGRADE_URL   = 'https://checkout.freemius.com/plugin/44855/plan/79072/';

	/**
	 * Register admin hooks.
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Bizim iki sayfamız mı? (üst menü adı çevrilse bile sonek aynı kalır.)
	 *
	 * @param string $hook Admin sayfa kancası.
	 * @return bool
	 */
	public static function is_our_screen( $hook ) {
		$hook = (string) $hook;
		foreach ( array( self::SETTINGS_SLUG, self::HEALTH_SLUG ) as $slug ) {
			$tail = '_page_' . $slug;
			if ( strlen( $hook ) >= strlen( $tail ) && substr( $hook, -strlen( $tail ) ) === $tail ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stili bizim sayfalarda, betiği yalnız ayarlar sayfasında yükler.
	 *
	 * @param string $hook Admin sayfa kancası.
	 */
	public static function enqueue( $hook ) {
		if ( ! self::is_our_screen( $hook ) ) {
			return;
		}
		wp_enqueue_style( 'ssfs-admin', SSFS_URL . 'assets/admin.css', array(), SSFS_VERSION );
		if ( substr( (string) $hook, -strlen( self::SETTINGS_SLUG ) ) !== self::SETTINGS_SLUG ) {
			return;
		}
		wp_enqueue_script( 'ssfs-settings', SSFS_URL . 'assets/js/settings.js', array(), SSFS_VERSION, true );
		wp_localize_script(
			'ssfs-settings',
			'ssfsSettings',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'ssfs_test_connection' ),
				'failed'  => __( 'Request failed.', 'koddelta-stock-sync-for-square' ),
			)
		);
	}

	/**
	 * Pro mu?
	 *
	 * @return bool
	 */
	public static function is_pro() {
		return function_exists( 'ssfs_is_pro' ) && ssfs_is_pro();
	}

	/**
	 * Pro'ya geçiş bağlantısı.
	 *
	 * @return string
	 */
	public static function upgrade_url() {
		if ( function_exists( 'ssfs_fs' ) ) {
			$fs = ssfs_fs();
			if ( is_object( $fs ) && method_exists( $fs, 'get_upgrade_url' ) ) {
				return (string) $fs->get_upgrade_url();
			}
		}
		return self::UPGRADE_URL;
	}

	/**
	 * Kurulum adımlarının durumu (mevcut seçeneklerden).
	 *
	 * @return array token, location, synced (bool).
	 */
	public static function setup_state() {
		$settings = get_option( 'ssfs_settings', array() );
		$last     = get_option( 'ssfs_last_sync', array() );
		return array(
			'token'    => '' !== (string) get_option( 'ssfs_token', '' ),
			'location' => is_array( $settings ) && ! empty( $settings['location_id'] ),
			'synced'   => ! empty( $last ),
		);
	}

	/**
	 * Küçük durum rozeti.
	 *
	 * @param string $text Rozet metni.
	 * @param string $kind ok|warn|error|muted.
	 * @return string
	 */
	public static function badge( $text, $kind = 'muted' ) {
		$kind = in_array( $kind, array( 'ok', 'warn', 'error', 'muted' ), true ) ? $kind : 'muted';
		return '<span class="ssfs-badge ssfs-badge-' . esc_attr( $kind ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Kart. Başlık kaçışlanır; gövde çağıranın zaten kaçışlı HTML'idir.
	 *
	 * @param string $title Kart başlığı.
	 * @param string $body_html Kaçışlı gövde.
	 * @param string $extra Ek sınıf.
	 * @return string
	 */
	public static function card( $title, $body_html, $extra = '' ) {
		$cls = trim( 'ssfs-card ' . $extra );
		return '<div class="' . esc_attr( $cls ) . '"><h2>' . esc_html( $title ) . '</h2>' . $body_html . '</div>';
	}

	/**
	 * Başlık şeridi + sekmeler.
	 *
	 * @param string $active start|settings|health.
	 * @return string
	 */
	public static function header( $active ) {
		$tabs = array(
			'start'    => array( __( 'Getting started', 'koddelta-stock-sync-for-square' ), 'admin.php?page=' . self::SETTINGS_SLUG . '&tab=start' ),
			'settings' => array( __( 'Settings', 'koddelta-stock-sync-for-square' ), 'admin.php?page=' . self::SETTINGS_SLUG . '&tab=settings' ),
			'health'   => array( __( 'Sync health', 'koddelta-stock-sync-for-square' ), 'admin.php?page=' . self::HEALTH_SLUG ),
		);
		$ver  = defined( 'SSFS_VERSION' ) ? SSFS_VERSION : '';
		$out  = '<div class="ssfs-hero"><h1>' . esc_html__( 'Koddelta Stock Sync for Square', 'koddelta-stock-sync-for-square' ) . '</h1>';
		$out .= '<p>' . esc_html__( 'Keep your Square stock and your WooCommerce stock the same, automatically.', 'koddelta-stock-sync-for-square' ) . '</p>';
		$out .= '<div class="ssfs-badges">' . self::badge( 'v' . $ver, 'muted' );
		$out .= self::is_pro() ? self::badge( __( 'Pro', 'koddelta-stock-sync-for-square' ), 'ok' ) : self::badge( __( 'Free', 'koddelta-stock-sync-for-square' ), 'muted' );
		$out .= '</div></div><nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $tab ) {
			$out .= '<a class="nav-tab' . ( $key === $active ? ' nav-tab-active' : '' ) . '" href="' . esc_url( admin_url( $tab[1] ) ) . '">' . esc_html( $tab[0] ) . '</a>';
		}
		return $out . '</nav>';
	}
}
