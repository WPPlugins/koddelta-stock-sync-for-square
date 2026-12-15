<?php
/**
 * Settings page and AJAX handlers.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-ssfs-admin-ui.php';

/**
 * Ayarlar sayfası: WooCommerce > Square Sync.
 * Ayarlar küçük `ssfs_settings` dizisinde, erişim anahtarı ayrı `ssfs_token` seçeneğinde (autoload=no) durur.
 * Anahtar hiçbir çıktıda düz yazı olarak yer almaz.
 */
class SSFS_Settings {

	const CAP    = 'manage_woocommerce';
	const NONCE  = 'ssfs_settings';
	const AJAX_N = 'ssfs_test_connection';
	const SLUG   = 'ssfs-settings';
	const NOTICE = 'ssfs_settings_notice';

	/**
	 * Register admin hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_ssfs_save_settings', array( __CLASS__, 'handle_post' ) );
		add_action( 'wp_ajax_ssfs_test_connection', array( __CLASS__, 'handle_ajax' ) );
	}

	/**
	 * Add the settings submenu page.
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Square Sync', 'koddelta-stock-sync-for-square' ),
			__( 'Square Sync', 'koddelta-stock-sync-for-square' ),
			self::CAP,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Default settings.
	 */
	public static function defaults() {
		return array(
			'env'          => 'production',
			'location_id'  => '',
			'cat_mode'     => 'off',
			'cat_names'    => '',
			'mode'         => 'create',
			'sync_price'   => 1,
			'sync_images'  => 1,
			'sync_desc'    => 1,
			'delete_links' => 0,
			'push_stock'   => 0,
			'email_alerts' => 1,
			'alert_email'  => '',
		);
	}

	/**
	 * Settings merged with defaults.
	 *
	 * @return array Varsayılanlarla birleşmiş ayarlar.
	 */
	public static function get() {
		$saved = get_option( 'ssfs_settings', array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Ham (slash'lı) girişi temizler. Anahtar bu diziye girmez.
	 *
	 * @param array $raw $_POST benzeri dizi.
	 * @return array
	 */
	public static function sanitize( $raw ) {
		$raw = is_array( $raw ) ? wp_unslash( $raw ) : array();
		$out = self::defaults();

		$out['env']         = ( isset( $raw['env'] ) && 'sandbox' === $raw['env'] ) ? 'sandbox' : 'production';
		$out['location_id'] = isset( $raw['location_id'] ) ? preg_replace( '/[^A-Za-z0-9_\-]/', '', sanitize_text_field( $raw['location_id'] ) ) : '';
		$out['cat_mode']    = ( isset( $raw['cat_mode'] ) && in_array( $raw['cat_mode'], array( 'include', 'exclude' ), true ) ) ? $raw['cat_mode'] : 'off';
		$out['mode']        = ( isset( $raw['mode'] ) && 'update' === $raw['mode'] ) ? 'update' : 'create';
		foreach ( array( 'sync_price', 'sync_images', 'sync_desc', 'delete_links', 'push_stock' ) as $k ) {
			$out[ $k ] = empty( $raw[ $k ] ) ? 0 : 1;
		}

		// E-posta uyarıları (Pro): form gönderilmediyse (Pro kapalıyken) varsayılan açık kalır.
		$out['email_alerts'] = ( empty( $raw['alerts_form'] ) || ! empty( $raw['email_alerts'] ) ) ? 1 : 0;
		$out['alert_email']  = isset( $raw['alert_email'] ) ? sanitize_email( $raw['alert_email'] ) : '';

		$names = array();
		if ( isset( $raw['cat_names'] ) ) {
			foreach ( explode( ',', str_replace( array( "\r", "\n" ), ',', (string) $raw['cat_names'] ) ) as $n ) {
				$n = sanitize_text_field( $n );
				if ( '' !== $n ) {
					$names[] = $n;
				}
			}
		}
		$out['cat_names'] = implode( ', ', array_slice( array_unique( $names ), 0, 100 ) );
		return $out;
	}

	/**
	 * Anahtarı temizler; boş döner ise eskisi korunur.
	 *
	 * @param string $raw Raw token input.
	 */
	public static function sanitize_token( $raw ) {
		return preg_replace( '/[^A-Za-z0-9_\-\.=]/', '', sanitize_text_field( wp_unslash( (string) $raw ) ) );
	}

	/**
	 * Maskeli gösterim: yalnız son 4 karakter.
	 *
	 * @param string $token Access token.
	 */
	public static function mask_token( $token ) {
		$token = (string) $token;
		if ( '' === $token ) {
			return '';
		}
		return str_repeat( '•', 8 ) . ( strlen( $token ) > 8 ? substr( $token, -4 ) : '' );
	}

	/**
	 * Kaydı yapar (yetki ve nonce çağıran tarafta doğrulanır).
	 *
	 * @param array $post $_POST benzeri.
	 * @return true|WP_Error Anlık eşitleme (Pro) açılıp kapanırken Square hatası WP_Error döner; ayarlar yine kaydedilir.
	 */
	public static function save( $post ) {
		$error = null;
		update_option( 'ssfs_settings', self::sanitize( $post ), true );
		if ( isset( $post['token'] ) ) {
			$token = self::sanitize_token( $post['token'] );
			if ( '' !== $token ) {
				update_option( 'ssfs_token', $token, false );
			}
		}
		if ( isset( $post['webhook_key'] ) ) { // Pro: webhook imza anahtarı; anahtar gibi ayrı seçenek, autoload=no.
			$key = self::sanitize_token( $post['webhook_key'] );
			if ( '' !== $key ) {
				update_option( 'ssfs_webhook_key', $key, false );
			}
		}
		if ( ! empty( $post['webhook_form'] ) && function_exists( 'ssfs_is_pro' ) && ssfs_is_pro() && class_exists( 'SSFS_Webhook' ) ) {
			$api = new SSFS_Api( (string) get_option( 'ssfs_token', '' ), self::get()['env'] );
			if ( ! empty( $post['webhook_live'] ) ) {
				$error = SSFS_Webhook::enable( $api );
			} else {
				$error = SSFS_Webhook::disable( $api );
			}
		}
		return is_wp_error( $error ) ? $error : true;
	}

	/**
	 * Yetki + nonce kapısı.
	 *
	 * @param string $nonce Nonce value.
	 * @param string $action Nonce action.
	 */
	public static function authorized( $nonce, $action ) {
		return current_user_can( self::CAP ) && $nonce && wp_verify_nonce( $nonce, $action );
	}

	/**
	 * Handle the settings form submit.
	 */
	public static function handle_post() {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'koddelta-stock-sync-for-square' ), '', array( 'response' => 403 ) );
		}
		$res = self::save( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- doğrulandı; sanitize() içinde wp_unslash + temizlik.
		if ( is_wp_error( $res ) ) {
			set_transient( self::NOTICE, $res->get_error_message(), 60 ); // anahtar metne girmez (SSFS_Api temizler).
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::SLUG,
					'updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Bağlantı testi. Yazılan anahtar doluysa o, değilse kayıtlı anahtar kullanılır.
	 *
	 * @param array $post $_POST benzeri.
	 * @return array ['ok'=>bool,'message'=>string,'locations'=>[['id','name']]]
	 */
	public static function test_connection( $post ) {
		$post  = is_array( $post ) ? $post : array();
		$token = isset( $post['token'] ) ? self::sanitize_token( $post['token'] ) : '';
		if ( '' === $token ) {
			$token = (string) get_option( 'ssfs_token', '' );
		}
		$env = ( isset( $post['env'] ) && 'sandbox' === wp_unslash( $post['env'] ) ) ? 'sandbox' : 'production';
		$api = new SSFS_Api( $token, $env );
		$res = $api->get( '/v2/locations' );
		if ( is_wp_error( $res ) ) {
			return array(
				'ok'        => false,
				'message'   => $res->get_error_message(),
				'locations' => array(),
			);
		}
		$locations = array();
		foreach ( ( isset( $res['locations'] ) && is_array( $res['locations'] ) ) ? $res['locations'] : array() as $loc ) {
			if ( ! empty( $loc['id'] ) ) {
				$locations[] = array(
					'id'   => sanitize_text_field( $loc['id'] ),
					'name' => sanitize_text_field( isset( $loc['name'] ) ? $loc['name'] : $loc['id'] ),
				);
			}
		}
		update_option( 'ssfs_locations', $locations, false );
		return array(
			'ok'        => true,
			/* translators: %d: number of Square locations */
			'message'   => sprintf( __( 'Connected. %d location(s) found.', 'koddelta-stock-sync-for-square' ), count( $locations ) ),
			'locations' => $locations,
		);
	}

	/**
	 * Handle the AJAX actions (test connection, sync).
	 */
	public static function handle_ajax() {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_ajax_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_ajax_nonce'] ) ), self::AJAX_N ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'koddelta-stock-sync-for-square' ) ), 403 );
		}
		$r = self::test_connection( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- doğrulandı.
		if ( $r['ok'] ) {
			wp_send_json_success( $r );
		}
		wp_send_json_error( $r );
	}

	/**
	 * Normalise a checkbox value to 0 or 1.
	 *
	 * @param mixed $v Raw value.
	 */
	private static function checked( $v ) {
		return $v ? ' checked="checked"' : '';
	}

	/**
	 * Açık sekme: start|settings. Verilmezse token yoksa start, varsa settings.
	 *
	 * @param bool $has_token Kayıtlı anahtar var mı.
	 * @return string
	 */
	private static function current_tab( $has_token ) {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- yalnız sekme seçimi.
		return in_array( $tab, array( 'start', 'settings' ), true ) ? $tab : ( $has_token ? 'settings' : 'start' );
	}

	/**
	 * "Getting started" sekmesi.
	 *
	 * @return string Kaçışlı HTML.
	 */
	private static function start_html() {
		return class_exists( 'SSFS_Guide' ) ? SSFS_Guide::render() : '';
	}

	/**
	 * "Setup checklist" kartı: adım başına Done / To do rozeti.
	 *
	 * @return string Kaçışlı HTML.
	 */
	private static function checklist_card() {
		$st    = SSFS_Admin_UI::setup_state();
		$steps = array(
			array( __( 'Paste your Square access token and save', 'koddelta-stock-sync-for-square' ), $st['token'] ),
			array( __( 'Choose the Square location', 'koddelta-stock-sync-for-square' ), $st['location'] ),
			array( __( 'Run the first sync', 'koddelta-stock-sync-for-square' ), $st['synced'] ),
		);
		$html  = '<ul class="ssfs-checklist">';
		foreach ( $steps as $step ) {
			$html .= '<li><span>' . esc_html( $step[0] ) . '</span>' . ( $step[1] ? SSFS_Admin_UI::badge( __( 'Done', 'koddelta-stock-sync-for-square' ), 'ok' ) : SSFS_Admin_UI::badge( __( 'To do', 'koddelta-stock-sync-for-square' ), 'warn' ) ) . '</li>';
		}
		return SSFS_Admin_UI::card( __( 'Setup checklist', 'koddelta-stock-sync-for-square' ), $html . '</ul>' );
	}

	/**
	 * Free sürümde kilitli "Pro features" kartı.
	 *
	 * @return string Kaçışlı HTML.
	 */
	private static function pro_teaser_card() {
		$html  = '<p><span class="ssfs-lock dashicons dashicons-lock" aria-hidden="true"></span>' . esc_html__( 'Available in Pro:', 'koddelta-stock-sync-for-square' ) . '</p><ul class="ul-disc">';
		$html .= '<li>' . esc_html__( 'Instant sync when Square changes', 'koddelta-stock-sync-for-square' ) . '</li>';
		$html .= '<li>' . esc_html__( 'Email alerts on failures and SKU conflicts', 'koddelta-stock-sync-for-square' ) . '</li>';
		$html .= '<li>' . esc_html__( 'WooCommerce to Square stock push', 'koddelta-stock-sync-for-square' ) . '</li></ul>';
		$html .= '<p class="ssfs-actions"><a class="button button-primary" href="' . esc_url( SSFS_Admin_UI::upgrade_url() ) . '">' . esc_html__( 'Upgrade to Pro', 'koddelta-stock-sync-for-square' ) . '</a></p>';
		return SSFS_Admin_UI::card( __( 'Pro features', 'koddelta-stock-sync-for-square' ), $html, 'ssfs-card-pro' );
	}

	/**
	 * Render the settings page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s         = self::get();
		$token     = (string) get_option( 'ssfs_token', '' );
		$locations = get_option( 'ssfs_locations', array() );
		$locations = is_array( $locations ) ? $locations : array();
		$wh_key    = (string) get_option( 'ssfs_webhook_key', '' );
		if ( '' !== $s['location_id'] && ! in_array( $s['location_id'], array_column( $locations, 'id' ), true ) ) {
			$locations[] = array(
				'id'   => $s['location_id'],
				'name' => $s['location_id'],
			);
		}
		$tab = self::current_tab( '' !== $token );
		?>
		<div class="wrap ssfs-wrap">
			<?php echo SSFS_Admin_UI::header( $tab ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- header() içinde kaçışlı. ?>
			<?php
			$notice = get_transient( self::NOTICE );
			if ( $notice ) :
				delete_transient( self::NOTICE );
				?>
				<div class="notice notice-error"><p><?php echo esc_html( sprintf( /* translators: %s: error message */ __( 'Instant sync could not be changed: %s', 'koddelta-stock-sync-for-square' ), (string) $notice ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- yalnız bildirim. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'koddelta-stock-sync-for-square' ); ?></p></div>
			<?php endif; ?>
			<?php if ( 'start' === $tab ) : ?>
				<?php echo self::start_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı. ?>
			<?php else : ?>
				<?php echo self::checklist_card(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı. ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ssfs_save_settings" />
				<?php wp_nonce_field( self::NONCE ); ?>
				<?php
				ob_start();
				?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Environment', 'koddelta-stock-sync-for-square' ); ?></th>
						<td>
							<select name="env" id="ssfs-env">
								<option value="production"<?php echo 'production' === $s['env'] ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'Production', 'koddelta-stock-sync-for-square' ); ?></option>
								<option value="sandbox"<?php echo 'sandbox' === $s['env'] ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'Sandbox', 'koddelta-stock-sync-for-square' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ssfs-token"><?php esc_html_e( 'Access token', 'koddelta-stock-sync-for-square' ); ?></label></th>
						<td>
							<input type="password" name="token" id="ssfs-token" class="regular-text" value="" autocomplete="off" placeholder="<?php echo esc_attr( self::mask_token( $token ) ); ?>" />
							<p class="description"><?php esc_html_e( 'Leave empty to keep the saved token.', 'koddelta-stock-sync-for-square' ); ?></p>
							<p>
								<button type="button" class="button" id="ssfs-test"><?php esc_html_e( 'Test connection', 'koddelta-stock-sync-for-square' ); ?></button>
								<span id="ssfs-test-result" aria-live="polite"></span>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ssfs-location"><?php esc_html_e( 'Location', 'koddelta-stock-sync-for-square' ); ?></label></th>
						<td>
							<select name="location_id" id="ssfs-location">
								<option value=""><?php esc_html_e( '— Select —', 'koddelta-stock-sync-for-square' ); ?></option>
								<?php foreach ( $locations as $loc ) : ?>
									<option value="<?php echo esc_attr( $loc['id'] ); ?>"<?php echo $loc['id'] === $s['location_id'] ? ' selected="selected"' : ''; ?>><?php echo esc_html( $loc['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				</table>
				<?php
				echo SSFS_Admin_UI::card( __( 'Square connection', 'koddelta-stock-sync-for-square' ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı.
				ob_start();
				?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Category filter', 'koddelta-stock-sync-for-square' ); ?></th>
						<td>
							<select name="cat_mode">
								<option value="off"<?php echo 'off' === $s['cat_mode'] ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'Sync all categories', 'koddelta-stock-sync-for-square' ); ?></option>
								<option value="include"<?php echo 'include' === $s['cat_mode'] ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'Only these categories', 'koddelta-stock-sync-for-square' ); ?></option>
								<option value="exclude"<?php echo 'exclude' === $s['cat_mode'] ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'All except these categories', 'koddelta-stock-sync-for-square' ); ?></option>
							</select>
							<p><input type="text" name="cat_names" class="large-text" value="<?php echo esc_attr( $s['cat_names'] ); ?>" /></p>
							<p class="description"><?php esc_html_e( 'Square category names, separated by commas.', 'koddelta-stock-sync-for-square' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Products', 'koddelta-stock-sync-for-square' ); ?></th>
						<td>
							<label><input type="radio" name="mode" value="create"<?php echo 'create' === $s['mode'] ? ' checked="checked"' : ''; ?> /> <?php esc_html_e( 'Create missing products', 'koddelta-stock-sync-for-square' ); ?></label><br />
							<label><input type="radio" name="mode" value="update"<?php echo 'update' === $s['mode'] ? ' checked="checked"' : ''; ?> /> <?php esc_html_e( 'Only update matching products', 'koddelta-stock-sync-for-square' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sync fields', 'koddelta-stock-sync-for-square' ); ?></th>
						<td>
							<label><input type="checkbox" name="sync_price" value="1"<?php echo self::checked( $s['sync_price'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sabit dize. ?> /> <?php esc_html_e( 'Sync price', 'koddelta-stock-sync-for-square' ); ?></label><br />
							<label><input type="checkbox" name="sync_images" value="1"<?php echo self::checked( $s['sync_images'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> /> <?php esc_html_e( 'Sync images', 'koddelta-stock-sync-for-square' ); ?></label><br />
							<label><input type="checkbox" name="sync_desc" value="1"<?php echo self::checked( $s['sync_desc'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> /> <?php esc_html_e( 'Sync description', 'koddelta-stock-sync-for-square' ); ?></label><br />
							<label><input type="checkbox" name="delete_links" value="1"<?php echo self::checked( $s['delete_links'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> /> <?php esc_html_e( 'Remove product links to Square when the plugin is deleted (products are kept)', 'koddelta-stock-sync-for-square' ); ?></label>
						</td>
					</tr>
				</table>
				<?php
				echo SSFS_Admin_UI::card( __( 'Sync options', 'koddelta-stock-sync-for-square' ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı.
				if ( SSFS_Admin_UI::is_pro() ) :
					ob_start();
					?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ssfs-webhook-key"><?php esc_html_e( 'Webhook signature key', 'koddelta-stock-sync-for-square' ); ?></label></th>
						<td>
							<input type="password" name="webhook_key" id="ssfs-webhook-key" class="regular-text" value="" autocomplete="off" placeholder="<?php echo esc_attr( self::mask_token( $wh_key ) ); ?>" />
							<p class="description"><?php esc_html_e( 'Leave empty to keep the saved key.', 'koddelta-stock-sync-for-square' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Instant sync', 'koddelta-stock-sync-for-square' ); ?></th>
						<td>
							<input type="hidden" name="webhook_form" value="1" />
							<label><input type="checkbox" name="webhook_live" value="1"<?php echo self::checked( '' !== (string) get_option( 'ssfs_webhook_sub', '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> /> <?php esc_html_e( 'Turn on instant sync (Pro): Square notifies this site when stock or the catalog changes', 'koddelta-stock-sync-for-square' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Email alerts', 'koddelta-stock-sync-for-square' ); ?></th>
						<td>
							<input type="hidden" name="alerts_form" value="1" />
							<label><input type="checkbox" name="email_alerts" value="1"<?php echo self::checked( $s['email_alerts'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> /> <?php esc_html_e( 'Email me when sync fails twice in a row or a SKU conflict appears (Pro, at most one email a day)', 'koddelta-stock-sync-for-square' ); ?></label>
							<p><input type="email" name="alert_email" class="regular-text" value="<?php echo esc_attr( $s['alert_email'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email', '' ) ); ?>" /></p>
							<p class="description"><?php esc_html_e( 'Leave empty to use the site admin email.', 'koddelta-stock-sync-for-square' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Woo to Square stock', 'koddelta-stock-sync-for-square' ); ?></th>
						<td>
							<label><input type="checkbox" name="push_stock" value="1"<?php echo self::checked( $s['push_stock'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> /> <?php esc_html_e( 'Woo to Square stock (Pro): write WooCommerce stock changes to the selected location', 'koddelta-stock-sync-for-square' ); ?></label>
						</td>
					</tr>
				</table>
					<?php
					echo SSFS_Admin_UI::card( __( 'Pro features', 'koddelta-stock-sync-for-square' ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı.
				else :
					echo self::pro_teaser_card(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı.
				endif;
				?>
				<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'koddelta-stock-sync-for-square' ); ?></button></p>
			</form>
			<?php endif; ?>
			<?php
			if ( class_exists( 'SSFS_Promo' ) ) {
				SSFS_Promo::render();
			}
			?>
		</div>
		<?php
	}
}
