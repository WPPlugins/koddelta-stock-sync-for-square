<?php
/**
 * Matches Square items to existing WooCommerce products.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

/**
 * Square öğesi <-> Woo ürünü eşleştirici. Sıra: _ssfs_square_id meta -> SKU -> yok.
 * Çakışmada ürünü ezmez: 'conflict' döner ve `ssfs_log` kancasına yazar. Kopya ürün açılmaz.
 */
class SSFS_Matcher {

	const META_ID = '_ssfs_square_id';

	/**
	 * Bir eşlenmiş öğeyi (SSFS_Mapper::map_item çıktısı) Woo'daki ürünle eşleştirir.
	 *
	 * @param array $mapped Mapper'ın ürün dizisi.
	 * @return array ['status'=>'matched'|'new'|'conflict','product_id'=>int,'by'=>'meta'|'sku'|'','reason'=>string,
	 *                'variations'=>[square_varyasyon_id => woo_id (0 = yeni)],'square_id','name']
	 */
	public static function match_item( array $mapped ) {
		$square_id = isset( $mapped['square_id'] ) ? (string) $mapped['square_id'] : '';
		$variants  = isset( $mapped['variations'] ) ? $mapped['variations'] : array();
		$result    = array(
			'status'     => 'new',
			'product_id' => 0,
			'by'         => '',
			'reason'     => '',
			'variations' => array(),
			'square_id'  => $square_id,
			'name'       => isset( $mapped['name'] ) ? $mapped['name'] : '',
		);
		foreach ( $variants as $v ) {
			$result['variations'][ $v['square_id'] ] = 0;
		}

		// Aynı Square öğesinde iki varyasyon aynı SKU'yu taşıyorsa güvenle eşleşemez.
		$seen = array();
		foreach ( $variants as $v ) {
			if ( '' === (string) $v['sku'] ) {
				continue;
			}
			if ( isset( $seen[ $v['sku'] ] ) ) {
				return self::conflict( $result, 'duplicate_square_sku', 'Duplicate SKU inside Square item: ' . $v['sku'] );
			}
			$seen[ $v['sku'] ] = true;
		}

		// 1) _ssfs_square_id meta.
		$by_meta = self::find_ids( self::META_ID, $square_id, 'product' );
		if ( count( $by_meta ) > 1 ) {
			return self::conflict( $result, 'duplicate_link', 'More than one product is linked to this Square item.' );
		}
		$parent_id = 0;
		if ( $by_meta ) {
			$parent_id    = (int) $by_meta[0];
			$result['by'] = 'meta';
		} else {
			// 2) SKU.
			$parents = array();
			foreach ( $variants as $v ) {
				if ( '' === (string) $v['sku'] ) {
					continue;
				}
				$found = self::find_by_sku( $v['sku'] );
				if ( $found < 0 ) {
					return self::conflict( $result, 'sku_conflict', 'SKU exists on more than one WooCommerce product: ' . $v['sku'] );
				}
				if ( $found > 0 ) {
					$product = wc_get_product( $found );
					if ( ! $product ) {
						continue;
					}
					$pid             = 'variation' === $product->get_type() ? (int) $product->get_parent_id() : $found;
					$parents[ $pid ] = true;
				}
			}
			if ( count( $parents ) > 1 ) {
				return self::conflict( $result, 'sku_conflict', 'Square SKUs point to different WooCommerce products.' );
			}
			if ( $parents ) {
				$parent_id    = (int) key( $parents );
				$result['by'] = 'sku';
			}
		}

		if ( ! $parent_id ) {
			return $result; // new: eşleşme yok, bütün SKU'lar boş.
		}

		$product = wc_get_product( $parent_id );
		if ( ! $product ) {
			return self::conflict( $result, 'product_missing', 'Matched product could not be loaded.' );
		}
		$linked = (string) $product->get_meta( self::META_ID );
		if ( '' !== $linked && $linked !== $square_id ) {
			return self::conflict( $result, 'linked_other', 'Product is already linked to another Square item.' );
		}
		if ( $product->get_type() !== $mapped['type'] ) {
			return self::conflict( $result, 'type_mismatch', 'Product type differs from Square item (' . $product->get_type() . ' vs ' . $mapped['type'] . ').' );
		}

		$result['status']     = 'matched';
		$result['product_id'] = $parent_id;

		if ( 'simple' === $mapped['type'] ) {
			$result['variations'][ $variants[0]['square_id'] ] = $parent_id;
			return $result;
		}

		// Varyasyonlar: önce meta, sonra SKU; başka ürüne ait SKU çakışma sayılır.
		$children = self::find_ids( '', '', 'product_variation', $parent_id );
		$claimed  = array();
		foreach ( $variants as $v ) {
			foreach ( $children as $cid ) {
				$child = wc_get_product( $cid );
				if ( $child && (string) $child->get_meta( self::META_ID ) === (string) $v['square_id'] && ! isset( $claimed[ $cid ] ) ) {
					$result['variations'][ $v['square_id'] ] = (int) $cid;
					$claimed[ $cid ]                         = true;
					break;
				}
			}
		}
		foreach ( $variants as $v ) {
			if ( $result['variations'][ $v['square_id'] ] || '' === (string) $v['sku'] ) {
				continue;
			}
			$found = self::find_by_sku( $v['sku'] );
			if ( $found < 0 ) {
				return self::conflict( $result, 'sku_conflict', 'SKU exists on more than one WooCommerce product: ' . $v['sku'] );
			}
			if ( $found > 0 ) {
				if ( ! in_array( $found, array_map( 'intval', $children ), true ) || isset( $claimed[ $found ] ) ) {
					return self::conflict( $result, 'sku_conflict', 'SKU belongs to a different WooCommerce product: ' . $v['sku'] );
				}
				$child = wc_get_product( $found );
				$other = $child ? (string) $child->get_meta( self::META_ID ) : '';
				if ( '' !== $other && $other !== (string) $v['square_id'] ) {
					return self::conflict( $result, 'linked_other', 'Variation is already linked to another Square variation.' );
				}
				$result['variations'][ $v['square_id'] ] = $found;
				$claimed[ $found ]                       = true;
			}
		}
		return $result;
	}

	/**
	 * SKU'ya göre Woo kimliği.
	 *
	 * @param string $sku SKU.
	 * @return int Kimlik; 0 yok; -1 birden çok kayıtta var.
	 */
	public static function find_by_sku( $sku ) {
		$dups = self::find_ids( '_sku', $sku, array( 'product', 'product_variation' ) );
		if ( count( $dups ) > 1 ) {
			return -1;
		}
		return (int) wc_get_product_id_by_sku( $sku );
	}

	/**
	 * Meta değerine (ya da üst ürüne) göre kimlik listesi.
	 *
	 * @param string       $key       Meta anahtarı ('' = meta süzgeci yok).
	 * @param string       $value     Meta değeri.
	 * @param string|array $types     Yazı türleri.
	 * @param int          $parent_id Üst ürün (0 = süzgeç yok).
	 * @return int[]
	 */
	private static function find_ids( $key, $value, $types, $parent_id = 0 ) {
		$args = array(
			'post_type'   => $types,
			'post_status' => 'any',
			'numberposts' => $parent_id ? -1 : 2,
			'fields'      => 'ids',
		);
		if ( '' !== $key ) {
			$args['meta_key']   = $key; // phpcs:ignore WordPress.DB.SlowDBQuery
			$args['meta_value'] = $value; // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		if ( $parent_id ) {
			$args['post_parent'] = $parent_id;
		}
		return array_map( 'intval', get_posts( $args ) );
	}

	/**
	 * Çakışmayı sonuca yazar ve günlük kancasını tetikler.
	 *
	 * @param array  $result Match result so far.
	 * @param string $reason Conflict reason code.
	 * @param string $message Log message.
	 */
	private static function conflict( array $result, $reason, $message ) {
		$result['status'] = 'conflict';
		$result['reason'] = $reason;
		do_action(
			'ssfs_log',
			'warning',
			$message,
			array(
				'reason'    => $reason,
				'square_id' => $result['square_id'],
				'name'      => $result['name'],
			)
		);
		return $result;
	}
}
