<?php
/**
 * Sync health page.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-ssfs-admin-ui.php';

/**
 * WooCommerce > Square Sync > Eşitleme sağlığı ekranı + ürün listesinde "Square" sütunu.
 * Veri: `ssfs_sync_state` (çalışan/son eşitleme sayaçları) ve `ssfs_last_sync` (son başarılı özet); alanlar
 * savunmacı okunur (`?? varsayılan`). Beklenen anahtarlar: status, started_at, finished_at, created, updated,
 * unchanged, skipped, skipped_items[{name,square_id,reason}], last_error.
 */
class SSFS_Health {

	const SLUG  = 'ssfs-health';
	const NONCE = 'ssfs_sync_now';
	const STALE = 3600;

	/**
	 * Register admin hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_ssfs_sync_now', array( __CLASS__, 'handle_sync_now' ) );
		add_filter( 'manage_edit-product_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
	}

	/**
	 * Add the health submenu page.
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Sync health', 'koddelta-stock-sync-for-square' ),
			__( 'Sync health', 'koddelta-stock-sync-for-square' ),
			SSFS_Settings::CAP,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/** İnsan okunur atlama nedenleri. */
	public static function reasons() {
		return array(
			'sku_conflict'         => __( 'The SKU belongs to more than one WooCommerce product.', 'koddelta-stock-sync-for-square' ),
			'duplicate_square_sku' => __( 'Two Square variations share the same SKU.', 'koddelta-stock-sync-for-square' ),
			'currency_mismatch'    => __( 'The Square currency differs from the store currency.', 'koddelta-stock-sync-for-square' ),
			'variable_pricing'     => __( 'The item uses variable pricing, so it has no fixed price.', 'koddelta-stock-sync-for-square' ),
			'no_price'             => __( 'The item has no price.', 'koddelta-stock-sync-for-square' ),
			'no_variations'        => __( 'The item has no variations.', 'koddelta-stock-sync-for-square' ),
			'not_matched'          => __( 'No matching WooCommerce product, and creating products is turned off.', 'koddelta-stock-sync-for-square' ),
			'deleted'              => __( 'The item was deleted in Square.', 'koddelta-stock-sync-for-square' ),
			'category_filter'      => __( 'The item is excluded by the category filter.', 'koddelta-stock-sync-for-square' ),
			'image_failed'         => __( 'The image could not be downloaded.', 'koddelta-stock-sync-for-square' ),
			'product_missing'      => __( 'The linked WooCommerce product no longer exists.', 'koddelta-stock-sync-for-square' ),
			'error'                => __( 'An error occurred while saving the product.', 'koddelta-stock-sync-for-square' ),
		);
	}

	/**
	 * Human readable label for a conflict reason code.
	 *
	 * @param string $code Reason code.
	 */
	public static function reason_label( $code ) {
		$all  = self::reasons();
		$code = (string) $code;
		return isset( $all[ $code ] ) ? $all[ $code ] : ( '' === $code ? __( 'Unknown reason', 'koddelta-stock-sync-for-square' ) : $code );
	}

	/**
	 * Ekran verisini toplar.
	 *
	 * @param int|null $now Test için şimdiki zaman.
	 * @return array
	 */
	public static function data( $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$state = get_option( 'ssfs_sync_state', array() );
		$last  = get_option( 'ssfs_last_sync', array() );
		$state = is_array( $state ) ? $state : array();
		$last  = is_array( $last ) ? $last : array();
		$src   = $state ? $state : $last;

		$start   = (int) ( $src['started_at'] ?? 0 );
		$end     = (int) ( $src['finished_at'] ?? 0 );
		$items   = $src['skipped_items'] ?? array();
		$items   = is_array( $items ) ? array_slice( $items, 0, 200 ) : array();
		$skipped = isset( $src['skipped'] ) ? (int) $src['skipped'] : count( $items );

		$ran  = max( $start, $end, (int) ( $last['finished_at'] ?? 0 ), (int) ( $last['started_at'] ?? 0 ) );
		$errs = array();
		foreach ( array_reverse( SSFS_Log::get() ) as $row ) {
			$code = (string) ( $row['ctx']['code'] ?? '' );
			if ( in_array( $code, array( '401', '429' ), true ) || preg_match( '/\b(401|429)\b/', (string) ( $row['message'] ?? '' ) ) ) {
				$errs[] = $row;
				if ( count( $errs ) >= 10 ) {
					break;
				}
			}
		}

		return array(
			'has_run'    => (bool) $src,
			'status'     => (string) ( $src['status'] ?? '' ),
			'started'    => $start,
			'finished'   => $end,
			'duration'   => ( $start && $end && $end >= $start ) ? $end - $start : 0,
			'created'    => (int) ( $src['created'] ?? 0 ),
			'updated'    => (int) ( $src['updated'] ?? 0 ),
			'unchanged'  => (int) ( $src['unchanged'] ?? 0 ),
			'skipped'    => $skipped,
			'items'      => $items,
			'last_error' => self::error_text( $src['last_error'] ?? '' ),
			'api_errors' => $errs,
			'stale'      => $ran > 0 && ( $now - $ran ) > self::STALE,
			'last_ran'   => $ran,
		);
	}

	/**
	 * Human readable label for a sync status.
	 *
	 * @param string $status Status code.
	 */
	public static function status_label( $status ) {
		$map    = array(
			'running'  => __( 'Running', 'koddelta-stock-sync-for-square' ),
			'success'  => __( 'Succeeded', 'koddelta-stock-sync-for-square' ),
			'complete' => __( 'Succeeded', 'koddelta-stock-sync-for-square' ),
			'done'     => __( 'Succeeded', 'koddelta-stock-sync-for-square' ),
			'failed'   => __( 'Failed', 'koddelta-stock-sync-for-square' ),
			'error'    => __( 'Failed', 'koddelta-stock-sync-for-square' ),
		);
		$status = (string) $status;
		return isset( $map[ $status ] ) ? $map[ $status ] : ( '' === $status ? __( 'Unknown', 'koddelta-stock-sync-for-square' ) : $status );
	}

	/**
	 * Format a timestamp in the site time zone.
	 *
	 * @param int $ts Unix timestamp.
	 */
	private static function fmt_time( $ts ) {
		return $ts ? wp_date( 'Y-m-d H:i:s', (int) $ts ) : '—';
	}

	/**
	 * Render the health page.
	 */
	public static function render() {
		if ( ! current_user_can( SSFS_Settings::CAP ) ) {
			return;
		}
		echo self::html( self::data() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() içinde kaçışlı.
	}

	/**
	 * Build the page markup.
	 *
	 * @param array $d Health data from data().
	 * @return string Kaçışlı ekran HTML'i.
	 */
	public static function html( array $d ) {
		$ui = 'SSFS_Admin_UI';
		ob_start();
		?>
		<div class="wrap ssfs-wrap">
			<?php echo $ui::header( 'health' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- header() içinde kaçışlı. ?>

			<?php if ( $d['stale'] ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'The scheduled sync has not run for over an hour. Check that WP-Cron or Action Scheduler is working.', 'koddelta-stock-sync-for-square' ); ?></p></div>
			<?php endif; ?>

			<?php
			ob_start();
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ssfs_sync_now" />
				<?php wp_nonce_field( self::NONCE ); ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Sync now', 'koddelta-stock-sync-for-square' ); ?></button>
			</form>

			<?php if ( ! $d['has_run'] ) : ?>
				<p><?php echo $ui::badge( __( 'Not run yet', 'koddelta-stock-sync-for-square' ), 'muted' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı. ?> <?php esc_html_e( 'No sync has run yet.', 'koddelta-stock-sync-for-square' ); ?> <?php esc_html_e( 'Click Sync now.', 'koddelta-stock-sync-for-square' ); ?></p>
			<?php else : ?>
				<table class="widefat striped ssfs-narrow"><tbody>
					<tr><th><?php esc_html_e( 'Result', 'koddelta-stock-sync-for-square' ); ?></th><td><?php echo esc_html( self::status_label( $d['status'] ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Started', 'koddelta-stock-sync-for-square' ); ?></th><td><?php echo esc_html( self::fmt_time( $d['started'] ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Finished', 'koddelta-stock-sync-for-square' ); ?></th><td><?php echo esc_html( self::fmt_time( $d['finished'] ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Duration', 'koddelta-stock-sync-for-square' ); ?></th><td><?php echo esc_html( $d['duration'] ? $d['duration'] . ' s' : '—' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Created', 'koddelta-stock-sync-for-square' ); ?></th><td><?php echo esc_html( (string) $d['created'] ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Updated', 'koddelta-stock-sync-for-square' ); ?></th><td><?php echo esc_html( (string) $d['updated'] ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Unchanged', 'koddelta-stock-sync-for-square' ); ?></th><td><?php echo esc_html( (string) $d['unchanged'] ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Skipped', 'koddelta-stock-sync-for-square' ); ?></th><td><?php echo esc_html( (string) $d['skipped'] ); ?></td></tr>
					<?php if ( '' !== $d['last_error'] ) : ?>
						<tr><th><?php esc_html_e( 'Last error', 'koddelta-stock-sync-for-square' ); ?></th><td><?php echo esc_html( SSFS_Log::mask( $d['last_error'] ) ); ?></td></tr>
					<?php endif; ?>
				</tbody></table>
			<?php endif; ?>
			<?php
			echo $ui::card( __( 'Last sync', 'koddelta-stock-sync-for-square' ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı.

			ob_start();
			?>
			<?php if ( ! $d['items'] ) : ?>
				<p><?php echo $ui::badge( __( 'All matched', 'koddelta-stock-sync-for-square' ), 'ok' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı. ?> <?php esc_html_e( 'No items were skipped.', 'koddelta-stock-sync-for-square' ); ?> <?php esc_html_e( 'No SKU conflicts. Everything is matched.', 'koddelta-stock-sync-for-square' ); ?></p>
			<?php else : ?>
				<table class="widefat striped"><thead><tr>
					<th><?php esc_html_e( 'Product name', 'koddelta-stock-sync-for-square' ); ?></th>
					<th><?php esc_html_e( 'Square ID', 'koddelta-stock-sync-for-square' ); ?></th>
					<th><?php esc_html_e( 'Reason', 'koddelta-stock-sync-for-square' ); ?></th>
				</tr></thead><tbody>
				<?php foreach ( $d['items'] as $it ) : ?>
					<tr>
						<td><?php echo esc_html( (string) ( $it['name'] ?? '' ) ); ?></td>
						<td><code><?php echo esc_html( (string) ( $it['square_id'] ?? '' ) ); ?></code></td>
						<td><?php echo esc_html( self::reason_label( $it['reason'] ?? '' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>
			<?php
			echo $ui::card( __( 'Skipped items', 'koddelta-stock-sync-for-square' ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı.

			ob_start();
			?>
			<?php if ( ! $d['api_errors'] ) : ?>
				<p><?php echo $ui::badge( __( 'OK', 'koddelta-stock-sync-for-square' ), 'ok' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı. ?> <?php esc_html_e( 'No authorization or rate-limit errors recorded.', 'koddelta-stock-sync-for-square' ); ?></p>
			<?php else : ?>
				<ul>
				<?php foreach ( $d['api_errors'] as $row ) : ?>
					<li><?php echo esc_html( self::fmt_time( (int) $row['time'] ) . ' — ' . $row['message'] ); ?></li>
				<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php
			echo $ui::card( __( 'Recent 401 / 429 errors', 'koddelta-stock-sync-for-square' ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı.

			$rows = array_slice( array_reverse( SSFS_Log::get() ), 0, SSFS_Log::MAX );
			ob_start();
			?>
			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'The log is empty.', 'koddelta-stock-sync-for-square' ); ?> <?php esc_html_e( 'Nothing has run yet. Click Sync now.', 'koddelta-stock-sync-for-square' ); ?></p>
			<?php else : ?>
				<table class="widefat striped"><thead><tr>
					<th><?php esc_html_e( 'Time', 'koddelta-stock-sync-for-square' ); ?></th>
					<th><?php esc_html_e( 'Level', 'koddelta-stock-sync-for-square' ); ?></th>
					<th><?php esc_html_e( 'Message', 'koddelta-stock-sync-for-square' ); ?></th>
				</tr></thead><tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( self::fmt_time( (int) $row['time'] ) ); ?></td>
						<td><?php echo esc_html( (string) $row['level'] ); ?></td>
						<td><?php echo esc_html( (string) $row['message'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>
			<?php
			echo $ui::card( __( 'Log', 'koddelta-stock-sync-for-square' ), ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kaçışlı.
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	/** "Şimdi eşitle" — yetki + nonce. */
	public static function handle_sync_now() {
		if ( ! current_user_can( SSFS_Settings::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'koddelta-stock-sync-for-square' ), '', array( 'response' => 403 ) );
		}
		if ( class_exists( 'SSFS_Sync' ) && method_exists( 'SSFS_Sync', 'start' ) ) {
			SSFS_Sync::start( false );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::SLUG,
					'started' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Add the Square column to the products list.
	 *
	 * @param array $cols Columns.
	 */
	public static function add_column( $cols ) {
		$cols                = is_array( $cols ) ? $cols : array();
		$cols['ssfs_square'] = __( 'Square', 'koddelta-stock-sync-for-square' );
		return $cols;
	}

	/**
	 * Print the Square column cell.
	 *
	 * @param string $col Column key.
	 * @param int    $post_id Product id.
	 */
	public static function column( $col, $post_id ) {
		if ( 'ssfs_square' !== $col ) {
			return;
		}
		$linked = '' !== (string) get_post_meta( (int) $post_id, '_ssfs_square_id', true );
		echo esc_html( $linked ? __( 'Linked', 'koddelta-stock-sync-for-square' ) : __( 'Not linked', 'koddelta-stock-sync-for-square' ) );
	}

	/**
	 * Hata değerini (metin ya da {code,message,status}) tek satır metne çevirir.
	 *
	 * @param mixed $err Hata.
	 * @return string
	 */
	private static function error_text( $err ) {
		if ( is_array( $err ) ) {
			$parts = array();
			foreach ( array( 'status', 'code', 'message' ) as $k ) {
				if ( ! empty( $err[ $k ] ) ) {
					$parts[] = (string) $err[ $k ];
				}
			}
			return implode( ' ', $parts );
		}
		return (string) $err;
	}
}
