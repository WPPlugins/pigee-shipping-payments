<?php
/**
 * Pigee delivery prices as a WooCommerce shipping method (zones and instances).
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shipping method.
 */
class Pigee_SP_Shipping_Method extends WC_Shipping_Method {

	/**
	 * Sets the method up.
	 *
	 * @param int $instance_id Zone instance.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'pigeeshippingpayments';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Pigee delivery', 'pigee-shipping-payments' );
		$this->method_description = __( 'Live delivery prices from the Pigee network at checkout.', 'pigee-shipping-payments' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );
		$this->instance_form_fields = array(
			'title' => array(
				'title'       => __( 'Name', 'pigee-shipping-payments' ),
				'type'        => 'text',
				'description' => __( 'Shown to shoppers only when a courier has no name of its own.', 'pigee-shipping-payments' ),
				'default'     => __( 'Delivery', 'pigee-shipping-payments' ),
				'desc_tip'    => true,
			),
		);
		$this->title              = $this->get_option( 'title', __( 'Delivery', 'pigee-shipping-payments' ) );
		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * An address for the API: the country as an ISO code and as the name the API matches on.
	 *
	 * @param array $a line1, line2, city, state, postcode, country (ISO).
	 * @return array
	 */
	public static function api_address( array $a ) {
		$code      = strtoupper( isset( $a['country'] ) ? (string) $a['country'] : '' );
		$countries = WC()->countries->get_countries();
		$name      = isset( $countries[ $code ] ) ? trim( preg_replace( '/\s*\(.*?\)/', '', html_entity_decode( $countries[ $code ], ENT_QUOTES, 'UTF-8' ) ) ) : $code;
		return array(
			'address_line1'       => isset( $a['line1'] ) ? (string) $a['line1'] : '',
			'address_line2'       => isset( $a['line2'] ) ? (string) $a['line2'] : '',
			'town'                => isset( $a['city'] ) ? (string) $a['city'] : '',
			'post_code'           => isset( $a['postcode'] ) ? (string) $a['postcode'] : '',
			'country'             => $name,
			'country_code'        => $code,
			'state_province_code' => isset( $a['state'] ) ? (string) $a['state'] : '',
			'region'              => '',
			'latitude'            => '',
			'longitude'           => '',
		);
	}

	/**
	 * The lines of a package, for the packer and the API.
	 *
	 * @param array $contents Package contents.
	 * @return array [ packer lines, API items ]
	 */
	public static function lines( array $contents ) {
		$lines    = array();
		$items    = array();
		$currency = get_woocommerce_currency();
		foreach ( $contents as $row ) {
			$product = isset( $row['data'] ) ? $row['data'] : null;
			if ( ! $product instanceof WC_Product || ! $product->needs_shipping() ) {
				continue;
			}
			$qty     = max( 1, (int) $row['quantity'] );
			$lines[] = array(
				'id'     => $product->get_id(),
				'qty'    => $qty,
				'weight' => (float) $product->get_weight(),
				'length' => (float) $product->get_length(),
				'width'  => (float) $product->get_width(),
				'height' => (float) $product->get_height(),
			);
			$items[] = array(
				'name'     => $product->get_name(),
				'sku'      => $product->get_sku(),
				'qty'      => $qty,
				'cost'     => isset( $row['line_total'] ) ? round( (float) $row['line_total'] / $qty, 2 ) : (float) $product->get_price(),
				'currency' => $currency,
				'weight'   => (float) $product->get_weight(),
			);
		}
		return array( $lines, $items );
	}

	/**
	 * Asks Pigee for prices for one parcel. Remembered for 15 minutes for the same request.
	 *
	 * @param array $origin      Shop-style address (ISO country).
	 * @param array $destination Shop-style address (ISO country).
	 * @param array $lines       Packer lines.
	 * @param array $items       API items.
	 * @return array quote (list), insurances (list), message (string), request (hash).
	 */
	public static function quote( array $origin, array $destination, array $lines, array $items ) {
		$parcel  = Pigee_SP_Packer::pack( $lines, (array) Pigee_SP_Settings::get( 'box' ), get_option( 'woocommerce_weight_unit', 'kg' ), get_option( 'woocommerce_dimension_unit', 'cm' ) );
		$payload = array(
			'shop_url'  => home_url(),
			'currency'  => get_woocommerce_currency(),
			'parcel'    => array(
				'type'    => 'Box',
				'boxsize' => 4,
			),
			'weight'    => array(
				'value' => $parcel['weight'],
				'units' => 'kg',
			),
			'dimension' => array(
				'length' => $parcel['length'],
				'width'  => $parcel['width'],
				'height' => $parcel['height'],
				'units'  => 'cms',
			),
			'address'   => array(
				'pickup'      => self::api_address( $origin ),
				'destination' => self::api_address( $destination ),
			),
			'items'     => $items,
		);
		// Local courier prices are decided by Pigee from the shop's courier choice (setup page);
		// the salt changes when that choice is saved, so old prices are not shown after it.
		$hash   = md5( wp_json_encode( $payload ) . (string) Pigee_SP_Settings::get( 'quote_salt', '' ) );
		$cached = get_transient( 'pigee_sp_q_' . $hash );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$result = Pigee_SP_API::post( 'store/order/getcarriercost', $payload );
		$out    = array(
			'quote'      => $result['ok'] && isset( $result['data']['quote'] ) ? (array) $result['data']['quote'] : array(),
			'insurances' => $result['ok'] && isset( $result['data']['insurances'] ) ? (array) $result['data']['insurances'] : array(),
			'message'    => isset( $result['data']['no_price_message'] ) ? (string) $result['data']['no_price_message'] : '',
			'request'    => $hash,
		);
		if ( $result['ok'] ) {
			set_transient( 'pigee_sp_q_' . $hash, $out, 15 * MINUTE_IN_SECONDS );
		}
		return $out;
	}

	/**
	 * Adds the rates for one package.
	 *
	 * @param array $package WooCommerce package.
	 */
	public function calculate_shipping( $package = array() ) {
		$to = isset( $package['destination'] ) ? (array) $package['destination'] : array();
		// Nothing can be priced before the shopper has given a country and a town or postcode.
		if ( empty( $to['country'] ) || ( empty( $to['postcode'] ) && empty( $to['city'] ) ) ) {
			return;
		}
		list( $lines, $items ) = self::lines( isset( $package['contents'] ) ? (array) $package['contents'] : array() );
		if ( ! $lines ) {
			return;
		}
		$origin = ! empty( $package['pigee_origin'] ) ? (array) $package['pigee_origin'] : Pigee_SP_Settings::origin();
		$result = self::quote(
			$origin,
			array(
				'line1'    => isset( $to['address_1'] ) ? $to['address_1'] : ( isset( $to['address'] ) ? $to['address'] : '' ),
				'line2'    => isset( $to['address_2'] ) ? $to['address_2'] : '',
				'city'     => isset( $to['city'] ) ? $to['city'] : '',
				'state'    => isset( $to['state'] ) ? $to['state'] : '',
				'postcode' => isset( $to['postcode'] ) ? $to['postcode'] : '',
				'country'  => $to['country'],
			),
			$lines,
			$items
		);
		$merchant = isset( $package['pigee_merchant'] ) ? (string) $package['pigee_merchant'] : '';
		Pigee_SP_Insurance::remember( $merchant, $result );
		if ( ! $result['quote'] ) {
			if ( WC()->session ) {
				WC()->session->set( 'pigee_sp_no_rate', $result['message'] ? $result['message'] : __( 'We could not price delivery to this address yet. Please check the address, or contact us and we will get you a price.', 'pigee-shipping-payments' ) );
			}
			return;
		}
		if ( WC()->session ) {
			WC()->session->set( 'pigee_sp_no_rate', '' );
		}
		$subtotal = isset( $package['contents_cost'] ) ? (float) $package['contents_cost'] : 0.0;
		foreach ( $result['quote'] as $option ) {
			$cost    = isset( $option['carrier_cost']['cost'] ) ? (float) $option['carrier_cost']['cost'] : 0.0;
			$courier = isset( $option['carrier_type'] ) && 'courier_network' === $option['carrier_type'] && ! empty( $option['quote_option_id'] );
			if ( $cost <= 0 || ( empty( $option['carrier_request_id'] ) && ! $courier ) ) {
				continue;
			}
			if ( $courier ) {
				// A local courier (the shop's own Pigee Courier business, or one from the Pigee network).
				$about    = Pigee_SP_Courier::describe( $option );
				$absorbed = $merchant ? Pigee_SP_Marketplace::merchant_absorbs( $merchant, $cost, $subtotal, $origin, $to['country'], $package ) : 0.0;
				$this->add_rate(
					array(
						'id'        => $this->get_rate_id( 'c' . sanitize_key( $option['quote_option_id'] ) ),
						'label'     => $about['label'],
						'cost'      => max( 0, round( $cost - $absorbed, 2 ) ),
						'package'   => $package,
						'meta_data' => array(
							// Pigee's key for making the order with this courier price; no carrier is involved.
							'carrier_request_id' => ! empty( $option['carrier_request_id'] ) ? (string) $option['carrier_request_id'] : 'cnj-' . $option['quote_option_id'],
							'carrier_id'         => '0',
							'quote_option_id' => (string) $option['quote_option_id'],
							'pigee_source'    => $about['source'],
							'pigee_carrier'   => $about['business'],
							'pigee_eta'       => $about['eta'],
							'pigee_cost'      => $cost,
							'pigee_absorbed'  => $absorbed,
							'pigee_merchant'  => $merchant,
						),
					)
				);
				continue;
			}
			$absorbed = $merchant ? Pigee_SP_Marketplace::merchant_absorbs( $merchant, $cost, $subtotal, $origin, $to['country'], $package ) : 0.0;
			$carrier  = isset( $option['carrier_display_name'] ) ? (string) $option['carrier_display_name'] : '';
			$service  = isset( $option['service_display_name'] ) ? (string) $option['service_display_name'] : '';
			$label    = trim( $carrier . ( $service && $service !== $carrier ? ' ' . $service : '' ) );
			$this->add_rate(
				array(
					'id'        => $this->get_rate_id( sanitize_key( $option['carrier_request_id'] ) ),
					'label'     => $label ? $label : $this->title,
					'cost'      => max( 0, round( $cost - $absorbed, 2 ) ),
					'package'   => $package,
					'meta_data' => array(
						'carrier_request_id' => (string) $option['carrier_request_id'],
						'carrier_id'         => isset( $option['carrier_id'] ) ? (string) $option['carrier_id'] : '',
						'pigee_carrier'      => $carrier,
						'pigee_cost'         => $cost,
						'pigee_absorbed'     => $absorbed,
						'pigee_merchant'     => $merchant,
					),
				)
			);
		}
	}
}
