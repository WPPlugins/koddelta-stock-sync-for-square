<?php
/**
 * Square REST API client.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

/**
 * Square HTTP istemcisi. Square'e giden her istek buradan geçer.
 */
class SSFS_Api {

	const API_VERSION  = '2026-09-16';
	const TIMEOUT      = 20;
	const MAX_RETRIES  = 2;
	const MAX_WAIT     = 8;
	const BASE_PROD    = 'https://connect.squareup.com';
	const BASE_SANDBOX = 'https://connect.squareupsandbox.com';

	/**
	 * Square access token.
	 *
	 * @var string
	 */
	private $token;

	/**
	 * Environment: 'production' or 'sandbox'.
	 *
	 * @var string
	 */
	private $env;

	/**
	 * Create a client.
	 *
	 * @param string $token Erişim anahtarı.
	 * @param string $env   production ya da sandbox.
	 */
	public function __construct( $token, $env = 'production' ) {
		$this->token = trim( (string) $token );
		$this->env   = 'sandbox' === $env ? 'sandbox' : 'production';
	}

	/**
	 * Base URL for the selected environment.
	 */
	public function base_url() {
		return 'sandbox' === $this->env ? self::BASE_SANDBOX : self::BASE_PROD;
	}

	/**
	 * Send a GET request.
	 *
	 * @param string $path  Örn. /v2/locations.
	 * @param array  $query Sorgu parametreleri.
	 * @return array|WP_Error Çözülmüş JSON.
	 */
	public function get( $path, $query = array() ) {
		return $this->request( 'GET', $path, $query, null );
	}

	/**
	 * Send a POST request.
	 *
	 * @param string $path Örn. /v2/catalog/search.
	 * @param array  $body JSON gövde.
	 * @return array|WP_Error
	 */
	public function post( $path, $body = array() ) {
		return $this->request( 'POST', $path, array(), $body );
	}

	/**
	 * Send a DELETE request.
	 *
	 * @param string $path Örn. /v2/webhooks/subscriptions/ID.
	 * @return array|WP_Error
	 */
	public function delete( $path ) {
		return $this->request( 'DELETE', $path, array(), null );
	}

	/**
	 * Cursor üreteci: her yinelemede bir sayfanın $key listesini verir.
	 * Hata olursa son öğe WP_Error olur ve üreteç biter.
	 *
	 * @param string $path   İstek yolu.
	 * @param array  $params GET'te sorgu, POST'ta gövde.
	 * @param string $key    Yanıttaki liste anahtarı (örn. objects).
	 * @param string $method GET ya da POST.
	 * @return Generator
	 */
	public function paginate( $path, $params, $key, $method = 'GET' ) {
		$params = (array) $params;
		do {
			$data = 'POST' === $method ? $this->post( $path, $params ) : $this->get( $path, $params );
			if ( is_wp_error( $data ) ) {
				yield $data;
				return;
			}
			yield isset( $data[ $key ] ) && is_array( $data[ $key ] ) ? $data[ $key ] : array();
			$cursor = isset( $data['cursor'] ) ? (string) $data['cursor'] : '';
			if ( '' !== $cursor ) {
				$params['cursor'] = $cursor;
			}
		} while ( '' !== $cursor );
	}

	/**
	 * Send one request, retrying on rate limits and server errors.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path Request path.
	 * @param array      $query Query parameters.
	 * @param array|null $body JSON body.
	 */
	private function request( $method, $path, $query, $body ) {
		if ( '' === $this->token ) {
			return new WP_Error( 'ssfs_no_token', __( 'No Square access token is set.', 'koddelta-stock-sync-for-square' ) );
		}
		$url = $this->base_url() . '/' . ltrim( (string) $path, '/' );
		if ( $query ) {
			$url = add_query_arg( $query, $url );
		}
		$args = array(
			'method'  => $method,
			'timeout' => self::TIMEOUT,
			'headers' => array(
				'Authorization'  => 'Bearer ' . $this->token,
				'Square-Version' => self::API_VERSION,
				'Content-Type'   => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$attempt = 0;
		while ( true ) {
			$res = wp_remote_request( $url, $args );
			if ( is_wp_error( $res ) ) {
				return new WP_Error( 'ssfs_http_error', $this->scrub( $res->get_error_message() ) );
			}
			$code = wp_remote_retrieve_response_code( $res );
			if ( 429 === $code && $attempt < self::MAX_RETRIES ) {
				$this->wait( $this->retry_delay( $res, $attempt ), $attempt );
				++$attempt;
				continue;
			}
			return $this->parse( $res, $code );
		}
	}

	/**
	 * Retry-After varsa onu, yoksa üstel bekleme + sapma; üst sınır 8 sn.
	 *
	 * @param array|WP_Error $res HTTP response.
	 * @param int            $attempt Attempt number, starting at 0.
	 */
	private function retry_delay( $res, $attempt ) {
		$header = wp_remote_retrieve_header( $res, 'retry-after' );
		if ( '' !== $header && is_numeric( $header ) ) {
			$secs = (float) $header;
		} else {
			$secs = pow( 2, $attempt ) + wp_rand( 0, 250 ) / 1000;
		}
		return min( (float) self::MAX_WAIT, max( 0.0, $secs ) );
	}

	/**
	 * Sleep between retries.
	 *
	 * @param float $secs Seconds to wait.
	 * @param int   $attempt Attempt number.
	 */
	private function wait( $secs, $attempt ) {
		$secs = (float) apply_filters( 'ssfs_api_sleep', $secs, $attempt );
		if ( $secs > 0 ) {
			usleep( (int) ( $secs * 1000000 ) );
		}
	}

	/**
	 * Decode a response body or turn an error status into WP_Error.
	 *
	 * @param array $res HTTP response.
	 * @param int   $code HTTP status code.
	 */
	private function parse( $res, $code ) {
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 401 === $code ) {
			return new WP_Error(
				'ssfs_unauthorized',
				__( 'Square rejected the access token. Check that it is the right token for the selected environment.', 'koddelta-stock-sync-for-square' ),
				array( 'status' => 401 )
			);
		}
		if ( 429 === $code ) {
			return new WP_Error( 'ssfs_rate_limited', __( 'Square rate limit reached. Try again shortly.', 'koddelta-stock-sync-for-square' ), array( 'status' => 429 ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			$detail = '';
			$sq     = '';
			if ( is_array( $data ) && ! empty( $data['errors'][0] ) ) {
				$detail = isset( $data['errors'][0]['detail'] ) ? (string) $data['errors'][0]['detail'] : '';
				$sq     = isset( $data['errors'][0]['code'] ) ? (string) $data['errors'][0]['code'] : '';
			}
			$msg = '' !== $detail ? $detail : sprintf( 'Square returned HTTP %d.', $code );
			return new WP_Error(
				'ssfs_api_error',
				$this->scrub( $msg ),
				array(
					'status'      => $code,
					'square_code' => $sq,
				)
			);
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'ssfs_bad_response', __( 'Square returned a response that is not valid JSON.', 'koddelta-stock-sync-for-square' ), array( 'status' => $code ) );
		}
		if ( ! empty( $data['errors'] ) ) {
			$e = $data['errors'][0];
			return new WP_Error(
				'ssfs_api_error',
				$this->scrub( isset( $e['detail'] ) ? (string) $e['detail'] : 'Square reported an error.' ),
				array(
					'status'      => $code,
					'square_code' => isset( $e['code'] ) ? (string) $e['code'] : '',
				)
			);
		}
		return $data;
	}

	/**
	 * Erişim anahtarını metinden siler.
	 *
	 * @param string $text Text that may hold the token.
	 */
	private function scrub( $text ) {
		return '' === $this->token ? (string) $text : str_replace( $this->token, '***', (string) $text );
	}
}
