<?php
/**
 * Creates and updates WooCommerce products from mapped data.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

/**
 * Mapper veri dizisini WooCommerce ürününe yazar (simple/variable). Stok bu sınıfın işi değil (S7).
 *
 * Koruma kuralı: ad ve Square'den gelen SKU her zaman eşitlenir; fiyat/açıklama/görsel yalnız ilgili
 * ayar kutusu açıkken; kategori yalnız ürün oluşturulurken ya da ürünün hiç kategorisi yokken atanır.
 * Ürün silinmez: Square'de silinen öğe Woo'da taslak olur.
 */
class SSFS_Importer {

	const META_ID      = '_ssfs_square_id';
	const META_VAR_ID  = '_ssfs_variation_id';
	const META_VERSION = '_ssfs_square_version';
	const META_IMAGE   = '_ssfs_image_id';

	/**
	 * Tek öğeyi içeri alır.
	 *
	 * @param array      $mapped   SSFS_Mapper::map_item çıktısı.
	 * @param array|null $settings Ayarlar (null: SSFS_Settings::get()).
	 * @param array|null $matched  SSFS_Matcher sonucu (null: burada hesaplanır).
	 * @return array ['status'=>'created'|'updated'|'unchanged'|'skipped','product_id'=>int,'reason'=>string,'square_id','name']
	 */
	public static function import_item( array $mapped, $settings = null, $matched = null ) {
		$res = array(
			'status'     => 'skipped',
			'product_id' => 0,
			'reason'     => '',
			'square_id'  => isset( $mapped['square_id'] ) ? $mapped['square_id'] : '',
			'name'       => isset( $mapped['name'] ) ? $mapped['name'] : '',
		);
		if ( ! empty( $mapped['skipped'] ) ) {
			$res['reason'] = $mapped['reason'];
			self::log( $res );
			return $res;
		}
		if ( null === $settings ) {
			$settings = class_exists( 'SSFS_Settings' ) ? SSFS_Settings::get() : array();
		}
		$settings = array_merge(
			array(
				'mode'        => 'create',
				'sync_price'  => 1,
				'sync_images' => 1,
				'sync_desc'   => 1,
			),
			$settings
		);
		if ( null === $matched ) {
			$matched = SSFS_Matcher::match_item( $mapped );
		}
		if ( 'conflict' === $matched['status'] ) {
			$res['reason'] = $matched['reason'];
			return $res; // eşleştirici zaten günlüğe yazdı.
		}

		try {
			if ( 'matched' === $matched['status'] ) {
				return self::update( $mapped, $matched, $settings, $res );
			}
			if ( 'create' !== $settings['mode'] ) {
				$res['reason'] = 'not_matched';
				self::log( $res );
				return $res;
			}
			if ( 'draft' === $mapped['status'] ) { // Square'de silinmiş, Woo'da yok: açma.
				$res['reason'] = 'deleted';
				return $res;
			}
			return self::create( $mapped, $settings, $res );
		} catch ( Exception $e ) {
			$res['status'] = 'skipped';
			$res['reason'] = 'error';
			self::log( $res, $e->getMessage() );
			return $res;
		}
	}

	/**
	 * Create a new product from mapped data.
	 *
	 * @param array $mapped Mapped item data.
	 * @param array $settings Plugin settings.
	 * @param array $res Result being built.
	 */
	private static function create( array $mapped, array $settings, array $res ) {
		$product = 'simple' === $mapped['type'] ? new WC_Product_Simple() : new WC_Product_Variable();
		$product->set_name( $mapped['name'] );
		$product->set_status( $mapped['status'] );
		if ( 'simple' === $mapped['type'] ) {
			if ( '' !== $mapped['sku'] ) {
				$product->set_sku( $mapped['sku'] );
			}
			$product->update_meta_data( self::META_VAR_ID, $mapped['variations'][0]['square_id'] );
		} else {
			$product->set_attributes( self::build_attributes( $mapped ) );
		}
		if ( $settings['sync_price'] && 'simple' === $mapped['type'] ) {
			$product->set_regular_price( $mapped['regular_price'] );
		}
		if ( $settings['sync_desc'] ) {
			$product->set_description( wp_kses_post( $mapped['description'] ) );
		}
		$product->set_category_ids( self::category_ids( $mapped['categories'] ) );
		$product->update_meta_data( self::META_ID, $mapped['square_id'] );
		$product->update_meta_data( self::META_VERSION, $mapped['square_version'] );
		$product->save();
		if ( $settings['sync_images'] ) {
			self::sync_image( $product, $mapped );
			$product->save();
		}
		if ( 'variable' === $mapped['type'] ) {
			foreach ( $mapped['variations'] as $v ) {
				self::write_variation( 0, $product->get_id(), $v, $settings );
			}
		}
		$res['status']     = 'created';
		$res['product_id'] = $product->get_id();
		return $res;
	}

	/**
	 * Update a matched product with changed fields only.
	 *
	 * @param array $mapped Mapped item data.
	 * @param array $matched Matcher result.
	 * @param array $settings Plugin settings.
	 * @param array $res Result being built.
	 */
	private static function update( array $mapped, array $matched, array $settings, array $res ) {
		$product           = wc_get_product( $matched['product_id'] );
		$res['product_id'] = (int) $matched['product_id'];
		if ( ! $product ) {
			$res['reason'] = 'product_missing';
			return $res;
		}
		$changed = false;
		$set     = function ( $getter, $setter, $value ) use ( $product, &$changed ) {
			if ( (string) $product->$getter() !== (string) $value ) {
				$product->$setter( $value );
				$changed = true;
			}
		};
		$meta    = function ( $key, $value ) use ( $product, &$changed ) {
			if ( (string) $product->get_meta( $key ) !== (string) $value ) {
				$product->update_meta_data( $key, $value );
				$changed = true;
			}
		};

		// Sürüm aynıysa ve ürün zaten bağlıysa dokunma (yalnız meta ile bağlı ürün atlanabilir).
		$same_version = (string) $product->get_meta( self::META_ID ) === (string) $mapped['square_id']
			&& (string) $product->get_meta( self::META_VERSION ) === (string) $mapped['square_version'];
		if ( $same_version ) {
			$res['status'] = 'unchanged';
			return $res;
		}

		$set( 'get_name', 'set_name', $mapped['name'] );
		if ( 'draft' === $mapped['status'] ) {
			$set( 'get_status', 'set_status', 'draft' ); // yalnız taslağa çekilir; yeniden yayımlanmaz.
		}
		if ( $settings['sync_desc'] ) {
			$set( 'get_description', 'set_description', wp_kses_post( $mapped['description'] ) );
		}
		if ( 'simple' === $mapped['type'] ) {
			if ( '' !== $mapped['sku'] ) {
				$set( 'get_sku', 'set_sku', $mapped['sku'] );
			}
			if ( $settings['sync_price'] ) {
				$set( 'get_regular_price', 'set_regular_price', $mapped['regular_price'] );
			}
			$meta( self::META_VAR_ID, $mapped['variations'][0]['square_id'] );
		} else {
			$attrs = self::build_attributes( $mapped );
			if ( self::attributes_signature( $attrs ) !== self::attributes_signature( $product->get_attributes() ) ) {
				$product->set_attributes( $attrs );
				$changed = true;
			}
		}
		if ( ! $product->get_category_ids() && $mapped['categories'] ) {
			$product->set_category_ids( self::category_ids( $mapped['categories'] ) );
			$changed = true;
		}
		$meta( self::META_ID, $mapped['square_id'] );
		$meta( self::META_VERSION, $mapped['square_version'] );
		if ( $settings['sync_images'] && self::sync_image( $product, $mapped ) ) {
			$changed = true;
		}
		if ( $changed ) {
			$product->save();
		}
		if ( 'variable' === $mapped['type'] ) {
			foreach ( $mapped['variations'] as $v ) {
				self::write_variation( (int) $matched['variations'][ $v['square_id'] ], $product->get_id(), $v, $settings );
			}
		}
		$res['status'] = 'updated';
		return $res;
	}

	/**
	 * Varyasyonu oluşturur ya da yalnız değişen alanlarla günceller.
	 *
	 * @param int   $var_id Existing variation id, 0 to create.
	 * @param int   $parent_id Parent product id.
	 * @param array $v Mapped variation data.
	 * @param array $settings Plugin settings.
	 */
	private static function write_variation( $var_id, $parent_id, array $v, array $settings ) {
		$variation = $var_id ? wc_get_product( $var_id ) : false;
		$new       = ! $variation;
		if ( $new ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_status( 'publish' );
		}
		$changed = $new;
		if ( '' !== $v['sku'] && $variation->get_sku() !== $v['sku'] ) {
			$variation->set_sku( $v['sku'] );
			$changed = true;
		}
		if ( ( $new || $settings['sync_price'] ) && (string) $variation->get_regular_price() !== (string) $v['regular_price'] ) {
			$variation->set_regular_price( $v['regular_price'] );
			$changed = true;
		}
		$attrs = array();
		foreach ( $v['attributes'] as $name => $value ) {
			$attrs[ sanitize_title( $name ) ] = $value;
		}
		if ( $variation->get_attributes() !== $attrs ) {
			$variation->set_attributes( $attrs );
			$changed = true;
		}
		if ( (string) $variation->get_meta( self::META_ID ) !== (string) $v['square_id'] ) {
			$variation->update_meta_data( self::META_ID, $v['square_id'] );
			$changed = true;
		}
		if ( $changed ) {
			$variation->save();
		}
	}

	/**
	 * Varyasyonlardaki özniteliklerden ebeveyn öznitelik listesi (özel öznitelik, varyasyon için).
	 *
	 * @param array $mapped Mapped item data.
	 */
	private static function build_attributes( array $mapped ) {
		$opts = array();
		foreach ( $mapped['variations'] as $v ) {
			foreach ( $v['attributes'] as $name => $value ) {
				if ( ! isset( $opts[ $name ] ) ) {
					$opts[ $name ] = array();
				}
				if ( ! in_array( $value, $opts[ $name ], true ) ) {
					$opts[ $name ][] = $value;
				}
			}
		}
		$out = array();
		$pos = 0;
		foreach ( $opts as $name => $values ) {
			$attr = new WC_Product_Attribute();
			$attr->set_name( $name );
			$attr->set_options( $values );
			$attr->set_position( $pos++ );
			$attr->set_visible( true );
			$attr->set_variation( true );
			$out[ sanitize_title( $name ) ] = $attr;
		}
		return $out;
	}

	/**
	 * Stable hash of an attribute list, to detect changes.
	 *
	 * @param array $attrs Attributes.
	 */
	private static function attributes_signature( array $attrs ) {
		$sig = array();
		foreach ( $attrs as $a ) {
			$sig[] = $a->get_name() . '=' . implode( '|', $a->get_options() );
		}
		return implode( ';', $sig );
	}

	/**
	 * Kategori adlarına göre terimi bulur ya da oluşturur.
	 *
	 * @param string[] $names Adlar.
	 * @return int[]
	 */
	private static function category_ids( array $names ) {
		$ids = array();
		foreach ( $names as $name ) {
			$name = sanitize_text_field( $name );
			if ( '' === $name ) {
				continue;
			}
			$term = term_exists( $name, 'product_cat' );
			if ( ! $term ) {
				$term = wp_insert_term( $name, 'product_cat' );
			}
			if ( ! is_wp_error( $term ) && isset( $term['term_id'] ) ) {
				$ids[] = (int) $term['term_id'];
			}
		}
		return $ids;
	}

	/**
	 * Ana görseli yalnız görsel adresi değiştiyse indirir (_ssfs_image_id = indirilen Square görsel adresi).
	 *
	 * @param WC_Product $product Product to update.
	 * @param array      $mapped Mapped item data.
	 * @return bool Üründe değişiklik yapıldı mı.
	 */
	private static function sync_image( $product, array $mapped ) {
		if ( empty( $mapped['image_urls'] ) ) {
			return false;
		}
		$url = $mapped['image_urls'][0];
		if ( (string) $product->get_meta( self::META_IMAGE ) === $url ) {
			return false;
		}
		if ( ! function_exists( 'media_sideload_image' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$id = media_sideload_image( esc_url_raw( $url ), $product->get_id(), $mapped['name'], 'id' );
		if ( is_wp_error( $id ) ) {
			self::log(
				array(
					'square_id' => $mapped['square_id'],
					'name'      => $mapped['name'],
					'reason'    => 'image_failed',
				),
				$id->get_error_message()
			);
			return false;
		}
		$product->set_image_id( $id );
		$product->update_meta_data( self::META_IMAGE, $url );
		return true;
	}

	/**
	 * Fire the log action for an import result.
	 *
	 * @param array  $res Import result.
	 * @param string $detail Extra detail.
	 */
	private static function log( array $res, $detail = '' ) {
		do_action(
			'ssfs_log',
			'warning',
			'Square item skipped: ' . $res['reason'] . ( '' !== $detail ? ' (' . $detail . ')' : '' ),
			array(
				'reason'    => $res['reason'],
				'square_id' => $res['square_id'],
				'name'      => $res['name'],
			)
		);
	}
}
