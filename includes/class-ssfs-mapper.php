<?php
/**
 * Square catalog to WooCommerce data mapper.
 *
 * @package Stock_Sync_For_Square
 */

defined( 'ABSPATH' ) || exit;

/**
 * Saf eşleyici: Square katalog nesneleri -> Woo ürün veri dizisi. WordPress'e bağımlı değil.
 */
class SSFS_Mapper {

	/** Ondalığı 2 olmayan para birimleri (Square en küçük birim). */
	const ZERO_DECIMAL  = array( 'JPY', 'KRW', 'VND', 'CLP', 'ISK', 'UGX', 'PYG', 'XAF', 'XOF', 'XPF', 'RWF', 'KMF', 'GNF', 'DJF', 'VUV' );
	const THREE_DECIMAL = array( 'BHD', 'JOD', 'KWD', 'OMR', 'TND' );

	/**
	 * Nesne listesini (katalog sayfası + related_objects) kimliğe göre dizinler.
	 *
	 * @param array $objects Square nesneleri.
	 * @return array
	 */
	public static function index( array $objects ) {
		$map = array();
		foreach ( $objects as $obj ) {
			if ( isset( $obj['id'] ) ) {
				$map[ $obj['id'] ] = $obj;
			}
		}
		return $map;
	}

	/**
	 * Square tutarını (en küçük birim) ondalık metne çevirir: 1299 USD -> "12.99".
	 *
	 * @param int|string $amount   Tutar.
	 * @param string     $currency Para birimi.
	 * @return string
	 */
	public static function format_money( $amount, $currency ) {
		$currency = strtoupper( (string) $currency );
		$decimals = 2;
		if ( in_array( $currency, self::ZERO_DECIMAL, true ) ) {
			$decimals = 0;
		} elseif ( in_array( $currency, self::THREE_DECIMAL, true ) ) {
			$decimals = 3;
		}
		$amount = (int) $amount;
		$sign   = $amount < 0 ? '-' : '';
		$digits = (string) abs( $amount );
		if ( 0 === $decimals ) {
			return $sign . $digits;
		}
		$digits = str_pad( $digits, $decimals + 1, '0', STR_PAD_LEFT );
		return $sign . substr( $digits, 0, -$decimals ) . '.' . substr( $digits, -$decimals );
	}

	/**
	 * Bir ITEM'i Woo veri dizisine çevirir.
	 *
	 * @param array  $item     ITEM nesnesi (item_data.variations içinde).
	 * @param array  $related  İlişkili nesneler (liste ya da index() çıktısı): CATEGORY, IMAGE, ITEM_OPTION, ITEM_OPTION_VAL.
	 * @param string $currency Woo para birimi (örn. "USD").
	 * @return array Başarıda ürün dizisi; atlanırsa ['skipped'=>true,'reason'=>kod,'square_id','name'].
	 */
	public static function map_item( array $item, array $related, $currency ) {
		$related = isset( $related[0] ) ? self::index( $related ) : $related;
		$data    = isset( $item['item_data'] ) ? $item['item_data'] : array();
		$id      = isset( $item['id'] ) ? $item['id'] : '';
		$name    = isset( $data['name'] ) ? (string) $data['name'] : '';
		$deleted = ! empty( $item['is_deleted'] );
		$skip    = function ( $reason ) use ( $id, $name ) {
			return array(
				'skipped'   => true,
				'reason'    => $reason,
				'square_id' => $id,
				'name'      => $name,
			);
		};

		$vars = array();
		foreach ( isset( $data['variations'] ) ? $data['variations'] : array() as $v ) {
			if ( ! empty( $v['is_deleted'] ) && ! $deleted ) {
				continue;
			}
			$vars[] = $v;
		}
		if ( ! $vars ) {
			return $skip( 'no_variations' );
		}

		if ( ! $deleted ) {
			foreach ( $vars as $v ) {
				$vd = isset( $v['item_variation_data'] ) ? $v['item_variation_data'] : array();
				if ( isset( $vd['pricing_type'] ) && 'VARIABLE_PRICING' === $vd['pricing_type'] ) {
					return $skip( 'variable_pricing' );
				}
				if ( ! isset( $vd['price_money']['amount'] ) ) {
					return $skip( 'no_price' );
				}
				if ( strtoupper( (string) $vd['price_money']['currency'] ) !== strtoupper( (string) $currency ) ) {
					return $skip( 'currency_mismatch' );
				}
			}
		}

		$has_options = ! empty( $data['item_options'] );
		$simple      = ( 1 === count( $vars ) && ! $has_options );

		$categories = array();
		$cat_refs   = isset( $data['categories'] ) ? $data['categories'] : array();
		if ( ! $cat_refs && ! empty( $data['category_id'] ) ) {
			$cat_refs = array( array( 'id' => $data['category_id'] ) );
		}
		foreach ( $cat_refs as $ref ) {
			if ( isset( $related[ $ref['id'] ]['category_data']['name'] ) ) {
				$categories[] = $related[ $ref['id'] ]['category_data']['name'];
			}
		}

		$images = array();
		foreach ( isset( $data['image_ids'] ) ? $data['image_ids'] : array() as $img_id ) {
			if ( ! empty( $related[ $img_id ]['image_data']['url'] ) ) {
				$images[] = $related[ $img_id ]['image_data']['url'];
			}
		}

		$description = '';
		if ( isset( $data['description_html'] ) ) {
			$description = (string) $data['description_html'];
		} elseif ( isset( $data['description'] ) ) {
			$description = (string) $data['description'];
		}

		$out = array(
			'type'           => $simple ? 'simple' : 'variable',
			'status'         => $deleted ? 'draft' : 'publish',
			'name'           => $name,
			'description'    => $description,
			'sku'            => '',
			'regular_price'  => '',
			'categories'     => $categories,
			'image_urls'     => $images,
			'square_id'      => $id,
			'square_version' => isset( $item['version'] ) ? $item['version'] : 0,
			'variations'     => array(),
		);

		foreach ( $vars as $v ) {
			$vd    = isset( $v['item_variation_data'] ) ? $v['item_variation_data'] : array();
			$price = isset( $vd['price_money']['amount'] ) ? self::format_money( $vd['price_money']['amount'], $vd['price_money']['currency'] ) : '';
			$sku   = isset( $vd['sku'] ) ? (string) $vd['sku'] : '';
			if ( $simple ) {
				$out['sku']           = $sku;
				$out['regular_price'] = $price;
				$out['variations']    = array(
					array(
						'square_id'     => $v['id'],
						'sku'           => $sku,
						'regular_price' => $price,
						'attributes'    => array(),
					),
				);
				break;
			}
			$attrs  = array();
			$values = isset( $vd['item_option_values'] ) ? $vd['item_option_values'] : array();
			foreach ( $values as $ov ) {
				$opt  = isset( $ov['item_option_id'] ) ? $ov['item_option_id'] : '';
				$attr = 'Option';
				if ( isset( $related[ $opt ]['item_option_data'] ) ) {
					$od   = $related[ $opt ]['item_option_data'];
					$attr = ! empty( $od['display_name'] ) ? $od['display_name'] : ( ! empty( $od['name'] ) ? $od['name'] : 'Option' );
				}
				$val_id = isset( $ov['item_option_value_id'] ) ? $ov['item_option_value_id'] : '';
				if ( isset( $related[ $val_id ]['item_option_value_data']['name'] ) ) {
					$val = $related[ $val_id ]['item_option_value_data']['name'];
				} else {
					$val = isset( $vd['name'] ) ? $vd['name'] : '';
				}
				$attrs[ $attr ] = $val;
			}
			if ( ! $values ) {
				$attrs['Option'] = isset( $vd['name'] ) ? $vd['name'] : '';
			}
			$out['variations'][] = array(
				'square_id'     => $v['id'],
				'sku'           => $sku,
				'regular_price' => $price,
				'attributes'    => $attrs,
			);
		}

		return $out;
	}
}
