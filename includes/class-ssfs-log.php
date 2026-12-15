<?php
/**
 * Ring-buffer activity log.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

/**
 * Günlük: `ssfs_log` kancasını dinler, `ssfs_log` seçeneğine (autoload=no) en çok 200 satırlık halka tampon yazar.
 * Anahtar/token benzeri değerler yazılmadan önce maskelenir.
 */
class SSFS_Log {

	const OPTION = 'ssfs_log';
	const MAX    = 200;

	/**
	 * Listen for the log action.
	 */
	public static function init() {
		add_action( 'ssfs_log', array( __CLASS__, 'add' ), 10, 3 );
	}

	/**
	 * Anahtar/token benzeri parçaları maskeler.
	 *
	 * @param string $text Text that may hold a token.
	 */
	public static function mask( $text ) {
		$text = (string) $text;
		$text = preg_replace( '/(Bearer|Basic)\s+[A-Za-z0-9_\-\.=~+\/]+/i', '$1 ********', $text );
		$text = preg_replace( '/\bEAA[A-Za-z0-9_\-\.=]{10,}/', '********', $text );
		$text = preg_replace( '/\b(sq0[a-z]{3}|sandbox-sq0[a-z]{3})-[A-Za-z0-9_\-]{10,}/', '********', $text );
		$text = preg_replace( '/((?:access_?token|token|api_?key|secret|password|authorization|signature)["\']?\s*[:=]\s*["\']?)[^\s"\'&,;]+/i', '$1********', $text );
		return $text;
	}

	/**
	 * Kayıt ekler.
	 *
	 * @param string $level   info|warning|error.
	 * @param string $message Metin.
	 * @param array  $ctx     reason, square_id, name, code vb.
	 */
	public static function add( $level = 'info', $message = '', $ctx = array() ) {
		$level = in_array( $level, array( 'info', 'warning', 'error' ), true ) ? $level : 'info';
		$clean = array();
		if ( is_array( $ctx ) ) {
			foreach ( $ctx as $k => $v ) {
				$k = sanitize_key( $k );
				if ( '' === $k || ! is_scalar( $v ) ) {
					continue;
				}
				$clean[ $k ] = preg_match( '/token|key|secret|password|authorization|signature/', $k )
					? '********'
					: self::mask( sanitize_text_field( (string) $v ) );
			}
		}
		$rows   = self::get();
		$rows[] = array(
			'time'    => time(),
			'level'   => $level,
			'message' => self::mask( sanitize_text_field( (string) $message ) ),
			'ctx'     => $clean,
		);
		if ( count( $rows ) > self::MAX ) {
			$rows = array_slice( $rows, -self::MAX );
		}
		update_option( self::OPTION, $rows, false );
	}

	/**
	 * Read the stored log rows.
	 *
	 * @return array Eskiden yeniye satırlar.
	 */
	public static function get() {
		$rows = get_option( self::OPTION, array() );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Delete all stored log rows.
	 */
	public static function clear() {
		update_option( self::OPTION, array(), false );
	}
}
