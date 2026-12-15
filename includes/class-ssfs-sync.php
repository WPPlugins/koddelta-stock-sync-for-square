<?php
/**
 * Catalog and stock sync runner.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

/**
 * Eşitleme yöneticisi: katalog sayfası başına bir Action Scheduler işi (grup 'ssfs'), sonra stok işleri.
 *
 * Akış: start() -> ssfs_sync_page (cursor bir sonraki işe argüman olarak geçer, iş başına en çok 200 nesne)
 *       -> ssfs_sync_stock (her iş 100 varyasyon kimliği, bir counts/batch-retrieve çağrısı) -> bitiş.
 * İlk eşitleme tam (GET catalog/list), sonrakiler artımlı (POST catalog/search, begin_time = son başarılı başlangıç,
 * include_deleted_objects). Aynı anda tek eşitleme: transient 'ssfs_sync_lock' (15 dk, her iş yeniler).
 *
 * Seçenek `ssfs_sync_state` (çalışan/son eşitleme; autoload=no), alanlar:
 *   run_id (string), mode ('full'|'incremental'), status ('running'|'completed'|'failed'),
 *   phase ('catalog'|'stock'|'done'), started_at / finished_at (unix; finished_at bitene dek 0),
 *   started_iso (RFC3339 UTC), created / updated / unchanged / skipped (int),
 *   skipped_items ([{name, square_id, reason}], en çok 200), pages (int),
 *   stock_updated / stock_unchanged / stock_missing (int; missing = Square'de sayım kaydı yok, dokunulmadı),
 *   last_error ('' ya da {code, message, status}), begin_time (artımlı modda catalog/search başlangıcı, tam modda '').
 * Seçenek `ssfs_last_sync` (son BAŞARILI eşitleme; autoload=no): started_at, finished_at, started_iso, mode,
 *   created, updated, unchanged, skipped, stock_updated, stock_unchanged, stock_missing.
 * Yardımcı seçenekler: `ssfs_sync_ids` (Square varyasyon kimliği => Woo kimliği, stok işi için), `ssfs_sync_carry`
 *   (bir sayfada >200 nesne gelirse artanlar). Hepsi autoload=no, eşitleme bitince silinir.
 * Günlük: do_action( 'ssfs_log', $seviye, $mesaj, $ctx ).
 */
class SSFS_Sync {

	const GROUP        = 'ssfs';
	const HOOK_PAGE    = 'ssfs_sync_page';
	const HOOK_STOCK   = 'ssfs_sync_stock';
	const HOOK_CRON    = 'ssfs_sync_scheduled';
	const LOCK         = 'ssfs_sync_lock';
	const LOCK_TTL     = 900;
	const INTERVAL     = 900;
	const PAGE_MAX     = 200;
	const STOCK_BATCH  = 100;
	const SKIPPED_MAX  = 200;
	const TYPES_LIST   = 'ITEM,ITEM_VARIATION,CATEGORY,IMAGE,ITEM_OPTION';
	const TYPES_SEARCH = array( 'ITEM', 'ITEM_VARIATION', 'CATEGORY', 'IMAGE', 'ITEM_OPTION', 'ITEM_OPTION_VAL' );

	/**
	 * Register Action Scheduler hooks.
	 */
	public static function init() {
		add_action( self::HOOK_PAGE, array( __CLASS__, 'run_page' ), 10, 2 );
		add_action( self::HOOK_STOCK, array( __CLASS__, 'run_stock' ), 10, 2 );
		add_action( self::HOOK_CRON, array( __CLASS__, 'run_scheduled' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'schedule' ) );
	}

	/** 15 dakikalık tekrarlı işi kurar; ayar `auto_sync` kapalıysa (0) kaldırır. Ayar yoksa açık sayılır. */
	public static function schedule() {
		$settings = SSFS_Settings::get();
		$on       = ! isset( $settings['auto_sync'] ) || ! empty( $settings['auto_sync'] );
		if ( $on && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( false === as_next_scheduled_action( self::HOOK_CRON, array(), self::GROUP ) ) {
				as_schedule_recurring_action( time() + self::INTERVAL, self::INTERVAL, self::HOOK_CRON, array(), self::GROUP );
			}
		} elseif ( ! $on && function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_CRON, array(), self::GROUP );
		}
	}

	/**
	 * Cron callback that starts a scheduled sync.
	 */
	public static function run_scheduled() {
		self::start( false ); // kilit doluysa ya da anahtar yoksa sessizce WP_Error döner.
	}

	/**
	 * Eşitlemeyi başlatır ("Şimdi eşitle" ve zamanlı iş bunu çağırır).
	 *
	 * @param bool $full true: artımlı yerine tam eşitleme.
	 * @return array|WP_Error Başlangıç durumu ya da hata (ssfs_sync_running, ssfs_no_token).
	 */
	public static function start( $full = false ) {
		if ( get_transient( self::LOCK ) ) {
			return new WP_Error( 'ssfs_sync_running', __( 'A sync is already running.', 'koddelta-stock-sync-for-square' ) );
		}
		if ( '' === (string) get_option( 'ssfs_token', '' ) ) {
			return new WP_Error( 'ssfs_no_token', __( 'No Square access token is set.', 'koddelta-stock-sync-for-square' ) );
		}
		$last = get_option( 'ssfs_last_sync', array() );
		$last = is_array( $last ) ? $last : array();
		$mode = ( $full || empty( $last['started_iso'] ) ) ? 'full' : 'incremental';
		$now  = time();
		$run  = md5( $now . wp_generate_password( 12, false ) );

		$state = array(
			'run_id'          => $run,
			'mode'            => $mode,
			'status'          => 'running',
			'phase'           => 'catalog',
			'started_at'      => $now,
			'finished_at'     => 0,
			'started_iso'     => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			'created'         => 0,
			'updated'         => 0,
			'unchanged'       => 0,
			'skipped'         => 0,
			'skipped_items'   => array(),
			'pages'           => 0,
			'stock_updated'   => 0,
			'stock_unchanged' => 0,
			'stock_missing'   => 0,
			'last_error'      => '',
			'begin_time'      => 'incremental' === $mode ? $last['started_iso'] : '',
		);
		set_transient( self::LOCK, $run, self::LOCK_TTL );
		update_option( 'ssfs_sync_state', $state, false );
		update_option( 'ssfs_sync_ids', array(), false );
		delete_option( 'ssfs_sync_carry' );
		as_enqueue_async_action( self::HOOK_PAGE, array( $run, '' ), self::GROUP );
		do_action( 'ssfs_log', 'info', 'Square sync started (' . $mode . ').', array( 'run_id' => $run ) );
		return $state;
	}

	/**
	 * Bir katalog sayfasını işler.
	 *
	 * @param string $run_id Eşitleme kimliği.
	 * @param string $cursor Alınacak sayfanın cursor'ı ('' = ilk sayfa).
	 */
	public static function run_page( $run_id, $cursor = '' ) {
		$state = self::state();
		if ( ! self::current( $state, $run_id, 'catalog' ) ) {
			return;
		}
		set_transient( self::LOCK, $run_id, self::LOCK_TTL );
		$api   = self::api();
		$carry = get_option( 'ssfs_sync_carry', array() );
		$next  = (string) $cursor;

		if ( is_array( $carry ) && ! empty( $carry['objects'] ) ) {
			$objects = $carry['objects'];
			$related = isset( $carry['related'] ) ? $carry['related'] : array();
		} else {
			if ( 'full' === $state['mode'] ) {
				$query = array( 'types' => self::TYPES_LIST );
				if ( '' !== $next ) {
					$query['cursor'] = $next;
				}
				$data = $api->get( '/v2/catalog/list', $query );
			} else {
				$body = array(
					'object_types'            => self::TYPES_SEARCH,
					'include_related_objects' => true,
					'include_deleted_objects' => true,
					'begin_time'              => $state['begin_time'],
					'limit'                   => self::PAGE_MAX,
				);
				if ( '' !== $next ) {
					$body['cursor'] = $next;
				}
				$data = $api->post( '/v2/catalog/search', $body );
			}
			if ( is_wp_error( $data ) ) {
				self::fail( $state, $data );
				return;
			}
			$objects = isset( $data['objects'] ) && is_array( $data['objects'] ) ? $data['objects'] : array();
			$related = isset( $data['related_objects'] ) && is_array( $data['related_objects'] ) ? $data['related_objects'] : array();
			$next    = isset( $data['cursor'] ) ? (string) $data['cursor'] : '';
		}

		// Bir işte en çok 200 nesne; artanlar bir sonraki işe taşınır.
		$rest = array();
		if ( count( $objects ) > self::PAGE_MAX ) {
			$rest    = array_slice( $objects, self::PAGE_MAX );
			$objects = array_slice( $objects, 0, self::PAGE_MAX );
		}
		if ( $rest ) {
			update_option(
				'ssfs_sync_carry',
				array(
					'objects' => $rest,
					'related' => $related,
				),
				false
			);
		} else {
			delete_option( 'ssfs_sync_carry' );
		}

		$err = self::process_objects( $state, $objects, $related );
		if ( is_wp_error( $err ) ) {
			self::fail( $state, $err );
			return;
		}
		++$state['pages'];

		if ( $rest || '' !== $next ) {
			update_option( 'ssfs_sync_state', $state, false );
			as_enqueue_async_action( self::HOOK_PAGE, array( $run_id, $next ), self::GROUP );
			return;
		}
		$ids = get_option( 'ssfs_sync_ids', array() );
		if ( ! $ids ) {
			self::finish( $state );
			return;
		}
		$state['phase'] = 'stock';
		update_option( 'ssfs_sync_state', $state, false );
		as_enqueue_async_action( self::HOOK_STOCK, array( $run_id, 0 ), self::GROUP );
	}

	/**
	 * Stok işi: $offset'ten başlayan en çok 100 eşleşmiş varyasyonun sayımını okuyup Woo'ya yazar.
	 *
	 * Konum kuralı: ayarda `location_id` varsa yalnız o konum; boşsa bağlantı testinde kaydedilen bütün konumlar
	 * (`ssfs_locations`); o da yoksa konum süzgeci gönderilmez (hesabın bütün konumları). Birden çok konumda
	 * IN_STOCK miktarlar toplanır. Sayım kaydı olmayan varyasyona dokunulmaz.
	 *
	 * @param string $run_id Eşitleme kimliği.
	 * @param int    $offset Eşleşme listesinde başlangıç sırası.
	 */
	public static function run_stock( $run_id, $offset = 0 ) {
		$state = self::state();
		if ( ! self::current( $state, $run_id, 'stock' ) ) {
			return;
		}
		set_transient( self::LOCK, $run_id, self::LOCK_TTL );
		$ids   = get_option( 'ssfs_sync_ids', array() );
		$ids   = is_array( $ids ) ? $ids : array();
		$keys  = array_keys( $ids );
		$slice = array_slice( $keys, (int) $offset, self::STOCK_BATCH );

		if ( $slice ) {
			$body = array(
				'catalog_object_ids' => array_map( 'strval', $slice ),
				'states'             => array( 'IN_STOCK' ),
				'limit'              => 1000,
			);
			$locs = self::location_ids();
			if ( $locs ) {
				$body['location_ids'] = $locs;
			}
			$totals = array();
			foreach ( self::api()->paginate( '/v2/inventory/counts/batch-retrieve', $body, 'counts', 'POST' ) as $page ) {
				if ( is_wp_error( $page ) ) {
					self::fail( $state, $page );
					return;
				}
				foreach ( $page as $c ) {
					if ( isset( $c['catalog_object_id'], $c['quantity'] ) && ( ! isset( $c['state'] ) || 'IN_STOCK' === $c['state'] ) ) {
						$id            = (string) $c['catalog_object_id'];
						$totals[ $id ] = ( isset( $totals[ $id ] ) ? $totals[ $id ] : 0.0 ) + (float) $c['quantity'];
					}
				}
			}
			foreach ( $slice as $sq_id ) {
				if ( ! isset( $totals[ $sq_id ] ) ) {
					++$state['stock_missing'];
					continue;
				}
				// Square miktarı ondalık olabilir ("7.5"); Woo stoğu burada tam sayı: aşağı yuvarlanır (7.5 -> 7),
				// satılamayacak yarım adet stokta görünmesin. Negatif sayım 0 olur.
				$qty     = (int) max( 0, floor( $totals[ $sq_id ] ) );
				$product = wc_get_product( $ids[ $sq_id ] );
				if ( ! $product ) {
					++$state['stock_missing'];
					continue;
				}
				if ( $product->get_manage_stock() && (string) $product->get_stock_quantity() === (string) $qty ) {
					++$state['stock_unchanged'];
					continue;
				}
				if ( ! $product->get_manage_stock() ) {
					$product->set_manage_stock( true );
					$product->save();
				}
				// Square'den gelen yazım Woo stok kancasını tetikler; Pro itme (SSFS_Push) bunu geri yazmasın.
				do_action( 'ssfs_before_inbound_stock_write', $product, $qty );
				try {
					wc_update_product_stock( $product, $qty, 'set' );
				} finally {
					do_action( 'ssfs_after_inbound_stock_write', $product, $qty );
				}
				++$state['stock_updated'];
			}
		}

		$offset += self::STOCK_BATCH;
		if ( $offset < count( $keys ) ) {
			update_option( 'ssfs_sync_state', $state, false );
			as_enqueue_async_action( self::HOOK_STOCK, array( $run_id, $offset ), self::GROUP );
			return;
		}
		self::finish( $state );
	}

	/**
	 * Sayfadaki ITEM nesnelerini Mapper -> Matcher -> Importer hattından geçirir; WP_Error yalnız ağ hatasında.
	 *
	 * @param array $state Run state, updated by reference.
	 * @param array $objects Catalog objects of the page.
	 * @param array $related Related objects already known (categories, images, options).
	 */
	private static function process_objects( array &$state, array $objects, array $related ) {
		$items = array();
		foreach ( $objects as $o ) {
			if ( isset( $o['type'] ) && 'ITEM' === $o['type'] ) {
				$items[] = $o;
			} else {
				$related[] = $o;
			}
		}
		if ( ! $items ) {
			return true;
		}
		$pool  = self::flatten( array_merge( $objects, $related ) );
		$index = SSFS_Mapper::index( $pool );

		// Başka sayfada kalmış kategori/görsel/seçenekleri tek istekte çek.
		$missing = self::missing_refs( $items, $index );
		foreach ( array_chunk( $missing, 1000 ) as $chunk ) {
			$res = self::api()->post(
				'/v2/catalog/batch-retrieve',
				array(
					'object_ids'              => $chunk,
					'include_related_objects' => false,
				)
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$pool = array_merge( $pool, self::flatten( isset( $res['objects'] ) ? $res['objects'] : array() ) );
		}
		$index    = SSFS_Mapper::index( $pool );
		$settings = SSFS_Settings::get();
		$currency = get_woocommerce_currency();
		$ids      = get_option( 'ssfs_sync_ids', array() );
		$ids      = is_array( $ids ) ? $ids : array();

		foreach ( $items as $item ) {
			$mapped = SSFS_Mapper::map_item( $item, $index, $currency );
			if ( empty( $mapped['skipped'] ) && self::filtered_out( $mapped, $settings ) ) {
				$mapped = array(
					'skipped'   => true,
					'reason'    => 'category_filter',
					'square_id' => $mapped['square_id'],
					'name'      => $mapped['name'],
				);
				do_action(
					'ssfs_log',
					'info',
					'Square item skipped: category_filter',
					array(
						'reason'    => 'category_filter',
						'square_id' => $mapped['square_id'],
						'name'      => $mapped['name'],
					)
				);
			}
			if ( ! empty( $mapped['skipped'] ) ) {
				$res = array(
					'status'    => 'skipped',
					'reason'    => $mapped['reason'],
					'square_id' => $mapped['square_id'],
					'name'      => $mapped['name'],
				);
				if ( 'category_filter' !== $mapped['reason'] ) {
					$res = SSFS_Importer::import_item( $mapped, $settings ); // günlüğe yazar.
				}
			} else {
				$match = SSFS_Matcher::match_item( $mapped );
				$res   = SSFS_Importer::import_item( $mapped, $settings, $match );
			}

			if ( 'skipped' === $res['status'] ) {
				++$state['skipped'];
				if ( count( $state['skipped_items'] ) < self::SKIPPED_MAX ) {
					$state['skipped_items'][] = array(
						'name'      => (string) $res['name'],
						'square_id' => (string) $res['square_id'],
						'reason'    => (string) $res['reason'],
					);
				}
				continue;
			}
			++$state[ $res['status'] ];
			if ( 'draft' !== $mapped['status'] ) {
				$after = SSFS_Matcher::match_item( $mapped ); // yeni açılan varyasyonların Woo kimlikleri için.
				foreach ( $after['variations'] as $sq_id => $woo_id ) {
					if ( $woo_id ) {
						$ids[ $sq_id ] = (int) $woo_id;
					}
				}
			}
		}
		update_option( 'ssfs_sync_ids', $ids, false );
		return true;
	}

	/**
	 * ITEM_OPTION içindeki değerleri (ITEM_OPTION_VAL) ayrı nesne olarak listeye ekler.
	 *
	 * @param array $objects Catalog objects.
	 */
	private static function flatten( array $objects ) {
		$out = array();
		foreach ( $objects as $o ) {
			$out[] = $o;
			if ( isset( $o['type'] ) && 'ITEM_OPTION' === $o['type'] && ! empty( $o['item_option_data']['values'] ) ) {
				foreach ( $o['item_option_data']['values'] as $val ) {
					$out[] = $val;
				}
			}
		}
		return $out;
	}

	/**
	 * Öğelerin başvurduğu ama dizinde olmayan kategori, görsel ve seçenek kimlikleri.
	 *
	 * @param array $items ITEM objects.
	 * @param array $index Known objects keyed by id.
	 */
	private static function missing_refs( array $items, array $index ) {
		$want = array();
		foreach ( $items as $item ) {
			$d = isset( $item['item_data'] ) ? $item['item_data'] : array();
			foreach ( isset( $d['categories'] ) ? $d['categories'] : array() as $ref ) {
				$want[] = isset( $ref['id'] ) ? $ref['id'] : '';
			}
			if ( ! empty( $d['category_id'] ) ) {
				$want[] = $d['category_id'];
			}
			foreach ( isset( $d['image_ids'] ) ? $d['image_ids'] : array() as $img ) {
				$want[] = $img;
			}
			foreach ( isset( $d['item_options'] ) ? $d['item_options'] : array() as $ref ) {
				$want[] = isset( $ref['item_option_id'] ) ? $ref['item_option_id'] : '';
			}
		}
		$out = array();
		foreach ( array_unique( $want ) as $id ) {
			if ( '' !== (string) $id && ! isset( $index[ $id ] ) ) {
				$out[] = (string) $id;
			}
		}
		return $out;
	}

	/**
	 * Ayardaki kategori süzgeci (Square kategori adları, büyük/küçük harf duyarsız).
	 *
	 * @param array $mapped Mapped item data.
	 * @param array $settings Plugin settings.
	 */
	private static function filtered_out( array $mapped, array $settings ) {
		$mode = isset( $settings['cat_mode'] ) ? $settings['cat_mode'] : 'off';
		if ( 'include' !== $mode && 'exclude' !== $mode ) {
			return false;
		}
		$names = array_filter( array_map( 'trim', explode( ',', strtolower( isset( $settings['cat_names'] ) ? (string) $settings['cat_names'] : '' ) ) ) );
		if ( ! $names ) {
			return false;
		}
		$hit = false;
		foreach ( $mapped['categories'] as $c ) {
			if ( in_array( strtolower( trim( $c ) ), $names, true ) ) {
				$hit = true;
				break;
			}
		}
		return 'include' === $mode ? ! $hit : $hit;
	}

	/**
	 * Square location ids to sync: the chosen one, else all known.
	 */
	private static function location_ids() {
		$settings = SSFS_Settings::get();
		if ( ! empty( $settings['location_id'] ) ) {
			return array( (string) $settings['location_id'] );
		}
		$locs = get_option( 'ssfs_locations', array() );
		return is_array( $locs ) ? array_values( array_filter( array_map( 'strval', array_column( $locs, 'id' ) ) ) ) : array();
	}

	/**
	 * Build an API client from the saved token and environment.
	 */
	private static function api() {
		$settings = SSFS_Settings::get();
		return new SSFS_Api( (string) get_option( 'ssfs_token', '' ), $settings['env'] );
	}

	/**
	 * Read the saved sync state.
	 */
	private static function state() {
		$s = get_option( 'ssfs_sync_state', array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Whether the given run and phase are the one currently running.
	 *
	 * @param array  $state Saved sync state.
	 * @param string $run_id Run id.
	 * @param string $phase Phase name.
	 */
	private static function current( array $state, $run_id, $phase ) {
		return ! empty( $state['run_id'] ) && $state['run_id'] === $run_id && 'running' === $state['status'] && $phase === $state['phase'];
	}

	/**
	 * Eşitlemeyi hatayla bitirir (401 dahil her API hatasında durur; sonraki 15 dk'lık iş yeniden dener).
	 *
	 * @param array    $state Saved sync state.
	 * @param WP_Error $error API error.
	 */
	private static function fail( array $state, $error ) {
		$data                 = $error->get_error_data();
		$status               = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		$state['status']      = 'failed';
		$state['finished_at'] = time();
		$state['last_error']  = array(
			'code'    => $error->get_error_code(),
			'message' => $error->get_error_message(),
			'status'  => $status,
		);
		update_option( 'ssfs_sync_state', $state, false );
		self::cleanup();
		do_action(
			'ssfs_log',
			'error',
			'Square sync stopped: ' . $error->get_error_message(),
			array(
				'event'  => 'sync_failed',
				'code'   => $error->get_error_code(),
				'status' => $status,
				'phase'  => $state['phase'],
			)
		);
	}

	/**
	 * Mark the run completed and store the summary.
	 *
	 * @param array $state Saved sync state.
	 */
	private static function finish( array $state ) {
		$state['status']      = 'completed';
		$state['phase']       = 'done';
		$state['finished_at'] = time();
		update_option( 'ssfs_sync_state', $state, false );
		update_option(
			'ssfs_last_sync',
			array(
				'started_at'      => $state['started_at'],
				'finished_at'     => $state['finished_at'],
				'started_iso'     => $state['started_iso'],
				'mode'            => $state['mode'],
				'created'         => $state['created'],
				'updated'         => $state['updated'],
				'unchanged'       => $state['unchanged'],
				'skipped'         => $state['skipped'],
				'stock_updated'   => $state['stock_updated'],
				'stock_unchanged' => $state['stock_unchanged'],
				'stock_missing'   => $state['stock_missing'],
			),
			false
		);
		self::cleanup();
		do_action(
			'ssfs_log',
			'info',
			sprintf( 'Square sync finished: %d created, %d updated, %d unchanged, %d skipped.', $state['created'], $state['updated'], $state['unchanged'], $state['skipped'] ),
			array(
				'event'  => 'sync_finished',
				'run_id' => $state['run_id'],
			)
		);
	}

	/**
	 * Release the lock and drop temporary run data.
	 */
	private static function cleanup() {
		delete_transient( self::LOCK );
		delete_option( 'ssfs_sync_ids' );
		delete_option( 'ssfs_sync_carry' );
	}
}
