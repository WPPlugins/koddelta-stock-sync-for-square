<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Other Koddelta plugins" kutusu: yalnız eklentinin kendi ayar sayfasında, tek satır, kullanıcı başına kapatılabilir.
 */
class SSFS_Promo {

	const META = 'ssfs_promo_dismissed';

	public static function init() {
		add_action( 'admin_post_ssfs_dismiss_promo', array( __CLASS__, 'handle_dismiss' ) );
	}

	/**
	 * Saf: kutu gösterilsin mi?
	 *
	 * @param mixed $dismissed Kullanıcı meta değeri.
	 * @return bool
	 */
	public static function should_show( $dismissed ) {
		return empty( $dismissed );
	}

	/**
	 * Saf: kutunun HTML'i (kaçışlı).
	 *
	 * @param string $dismiss_url Kapatma bağlantısı (nonce'lu).
	 * @param string $more_url    Yazar sayfası bağlantısı.
	 * @return string
	 */
	public static function html( $dismiss_url, $more_url ) {
		return '<p class="ssfs-promo">'
			. esc_html__( 'Other free Koddelta plugins for WooCommerce:', 'koddelta-stock-sync-for-square' )
			. ' <a href="' . esc_url( $more_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'see them on WordPress.org', 'koddelta-stock-sync-for-square' ) . '</a>'
			. ' &middot; <a href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Hide this', 'koddelta-stock-sync-for-square' ) . '</a></p>';
	}

	/** Ayarlar sayfasının altına basar. */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::should_show( get_user_meta( get_current_user_id(), self::META, true ) ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=ssfs_dismiss_promo' ), 'ssfs_dismiss_promo' );
		echo self::html( $dismiss, 'https://profiles.wordpress.org/koddelta/#content-plugins' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() kaçışlar.
	}

	/** Kutuyu kalıcı kapatır. */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'koddelta-stock-sync-for-square' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'ssfs_dismiss_promo' );
		update_user_meta( get_current_user_id(), self::META, 1 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . SSFS_Settings::SLUG ) );
		exit;
	}
}
