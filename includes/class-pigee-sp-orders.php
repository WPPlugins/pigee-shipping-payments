<?php
/**
 * Orders: sending them to Pigee, confirming payment, cancelling, and showing tracking.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order lifecycle.
 */
class Pigee_SP_Orders {

	const GATEWAY = 'pigeeshippingpayments_gateway';
	const METHOD  = 'pigeeshippingpayments';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'on_return' ), 5 );
		add_action( 'pigee_sp_confirm_order', array( __CLASS__, 'scheduled_confirm' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'send_delivery' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'send_delivery' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_cancel' ) );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'admin_panel' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'customer_tracking' ) );
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'email_tracking' ), 20, 3 );
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'no_rate_notice' ) );
		add_action( 'woocommerce_before_cart', array( __CLASS__, 'no_rate_notice' ) );
		// When no courier could price the address: our plain words instead of WooCommerce's
		// "No shipping options", on the classic checkout and cart and in the Checkout block.
		add_filter( 'woocommerce_no_shipping_available_html', array( __CLASS__, 'no_rate_html' ) );
		add_filter( 'woocommerce_cart_no_shipping_available_html', array( __CLASS__, 'no_rate_html' ) );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::no_rate_store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'no_rate_store_api' ) );
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'no_rate_script' ) );
		add_action( 'save_post_product', array( __CLASS__, 'product_saved' ) );
	}

	/**
	 * The Pigee delivery line of an order, or null.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order_Item_Shipping|null
	 */
	public static function pigee_rate( $order ) {
		foreach ( $order->get_shipping_methods() as $item ) {
			if ( self::METHOD === $item->get_method_id() && ( $item->get_meta( 'carrier_request_id' ) || $item->get_meta( 'quote_option_id' ) ) ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Has the shopper chosen a Pigee delivery option for everything in the basket?
	 *
	 * @return bool
	 */
	public static function cart_uses_pigee_delivery() {
		if ( ! WC()->cart || ! WC()->session || ! WC()->cart->needs_shipping() ) {
			return false;
		}
		$chosen = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		foreach ( $chosen as $id ) {
			if ( 0 !== strpos( (string) $id, self::METHOD ) ) {
				return false;
			}
		}
		return ! empty( $chosen );
	}

	/**
	 * What a payment page was made for: if this changes, a new page is needed.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function fingerprint( $order ) {
		$rate = self::pigee_rate( $order );
		return md5( $order->get_total() . '|' . $order->get_currency() . '|' . ( $rate ? $rate->get_meta( 'carrier_request_id' ) : '' ) . '|' . $order->get_meta( '_pigee_insurance_request_id' ) );
	}

	/**
	 * The insurance fee on an order (marked by the plugin, never matched by its name).
	 *
	 * @param WC_Order $order Order.
	 * @return float
	 */
	public static function insurance_fee( $order ) {
		$total = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			if ( 'yes' === $fee->get_meta( '_pigee_insurance' ) ) {
				$total += (float) $fee->get_total();
			}
		}
		return $total;
	}

	/**
	 * The body of store/order/create.
	 *
	 * @param WC_Order               $order Order.
	 * @param WC_Order_Item_Shipping $rate  Its Pigee delivery line.
	 * @param bool                   $pay   Is the shopper paying through Pigee?
	 * @return array
	 */
	public static function payload( $order, $rate, $pay, $part = null ) {
		$currency = $order->get_currency();
		$contents = array();
		foreach ( $part ? $part['items'] : $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( $product ) {
				$contents[] = array(
					'data'       => $product,
					'quantity'   => $item->get_quantity(),
					'line_total' => (float) $item->get_total(),
				);
			}
		}
		list( $lines, $items ) = Pigee_SP_Shipping_Method::lines( $contents );
		$parcel   = Pigee_SP_Packer::pack( $lines, (array) Pigee_SP_Settings::get( 'box' ), get_option( 'woocommerce_weight_unit', 'kg' ), get_option( 'woocommerce_dimension_unit', 'cm' ) );
		$merchant = (string) $rate->get_meta( 'pigee_merchant' );
		$origin   = $merchant ? Pigee_SP_Marketplace::origin_of( $merchant ) : Pigee_SP_Settings::origin();
		$to       = Pigee_SP_Shipping_Method::api_address(
			array(
				'line1'    => $order->get_shipping_address_1(),
				'line2'    => $order->get_shipping_address_2(),
				'city'     => $order->get_shipping_city(),
				'state'    => $order->get_shipping_state(),
				'postcode' => $order->get_shipping_postcode(),
				'country'  => $order->get_shipping_country(),
			)
		);
		$to      += array(
			'first_name' => $order->get_shipping_first_name(),
			'last_name'  => $order->get_shipping_last_name(),
			'email'      => $order->get_billing_email(),
			'phone'      => $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone(),
		);
		$insured  = $part ? '' : (string) $order->get_meta( '_pigee_insurance_request_id' );
		$payload  = array(
			'order_from'         => 'wp',
			'shop_url'           => home_url(),
			'order_id'           => $order->get_id(),
			'amount'             => wc_format_decimal( $order->get_total(), 2 ),
			'currency'           => $currency,
			'carrier_request_id' => (string) $rate->get_meta( 'carrier_request_id' ),
			'carrier_id'         => (string) $rate->get_meta( 'carrier_id' ),
			'includeitemvalue'   => true,
			'insurance'          => '' !== $insured,
			'insurance_details'  => array(
				'request_id' => $insured,
				'key'        => (string) $order->get_meta( '_pigee_insurance_code' ),
				'cost'       => wc_format_decimal( self::insurance_fee( $order ), 2 ),
			),
			'shop_pays_shipping' => (float) $rate->get_meta( 'pigee_absorbed' ) > 0,
			'totals'             => array(
				'items'    => wc_format_decimal( $order->get_subtotal() - $order->get_discount_total(), 2 ),
				'tax'      => wc_format_decimal( $order->get_total_tax(), 2 ),
				'shipping' => wc_format_decimal( $order->get_shipping_total(), 2 ),
				'fees'     => wc_format_decimal( $order->get_total_fees(), 2 ),
			),
			'packing_fee'        => array(
				'available' => false,
				'cost'      => 0,
				'currency'  => $currency,
			),
			'parcel'             => array(
				'type'    => 'Box',
				'boxsize' => 4,
			),
			'weight'             => array(
				'value' => $parcel['weight'],
				'units' => 'kg',
			),
			'dimension'          => array(
				'length' => $parcel['length'],
				'width'  => $parcel['width'],
				'height' => $parcel['height'],
				'units'  => 'cms',
			),
			'address'            => array(
				'pickup'      => Pigee_SP_Shipping_Method::api_address( $origin ),
				'destination' => $to,
			),
			'items'              => $items,
			'shippingData'       => array(
				'method_id'    => $rate->get_method_id(),
				'instance_id'  => $rate->get_instance_id(),
				'method_title' => $rate->get_name(),
				'cost'         => wc_format_decimal( $rate->get_total(), 2 ),
				'currency'     => $currency,
				'meta_data'    => array(
					'carrier_request_id' => (string) $rate->get_meta( 'carrier_request_id' ),
					'carrier_id'         => (string) $rate->get_meta( 'carrier_id' ),
				),
			),
			'redirect'           => array(
				'success_url' => $order->get_checkout_order_received_url(),
				'cancel_url'  => $order->get_cancel_order_url_raw(),
			),
			'type'               => array(
				'payment'  => (bool) $pay,
				'shipping' => true,
			),
		);
		if ( $part ) {
			// One merchant's part of a basket: its own items, tax and delivery only.
			$payload['amount']                    = wc_format_decimal( $part['amount'], 2 );
			$payload['totals']                    = array(
				'items'    => wc_format_decimal( $part['goods'], 2 ),
				'tax'      => wc_format_decimal( $part['tax'], 2 ),
				'shipping' => wc_format_decimal( (float) $rate->get_total(), 2 ),
				'fees'     => wc_format_decimal( 0, 2 ),
			);
			$payload['insurance_details']['cost'] = wc_format_decimal( 0, 2 );
			$payload['basket']                    = true;
		}
		if ( Pigee_SP_Courier::is_courier( $rate ) ) {
			// A local courier price has no carrier booking: Pigee books the courier once the order is paid.
			$payload['carrier_type']    = 'courier_network';
			$payload['quote_option_id'] = (string) $rate->get_meta( 'quote_option_id' );
			$payload['carrier_id']      = 0;
			$payload['shippingData']['meta_data']['carrier_id'] = 0;
		}
		return $payload;
	}

	/**
	 * Creates the order at Pigee. With $pay, returns the address of the payment page.
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $pay   Shopper pays through Pigee.
	 * @return string|true|WP_Error
	 */
	public static function create( $order, $pay ) {
		$rates = array_filter(
			$order->get_shipping_methods(),
			static function ( $item ) {
				return self::METHOD === $item->get_method_id();
			}
		);
		$rate  = self::pigee_rate( $order );
		if ( ! $rate ) {
			return new WP_Error( 'pigee_no_delivery', __( 'Pigee Pay needs a Pigee delivery option on the order. Please choose one and try again.', 'pigee-shipping-payments' ) );
		}
		if ( $pay && count( $rates ) > 1 && count( $rates ) === count( $order->get_shipping_methods() ) && Pigee_SP_Settings::marketplace_on() && Pigee_SP_Settings::get( 'marketplace_caps.multi_origin_orders' ) ) {
			return self::create_basket( $order, $rates );
		}
		if ( count( $rates ) > 1 || count( $order->get_shipping_methods() ) > 1 ) {
			return new WP_Error( 'pigee_one_parcel', __( 'This order is collected from more than one address, which cannot be paid in one go yet. Please order from one seller at a time.', 'pigee-shipping-payments' ) );
		}
		$result = Pigee_SP_API::post( 'store/order/create', self::payload( $order, $rate, $pay ), 30 );
		$data   = $result['data'];
		if ( ! $result['ok'] || empty( $data['order_id'] ) || ( $pay && empty( $data['url'] ) ) ) {
			$order->add_order_note( __( 'Pigee could not take this order: ', 'pigee-shipping-payments' ) . ( $result['message'] ? $result['message'] : __( 'no answer', 'pigee-shipping-payments' ) ) );
			$message = 422 === $result['code'] && $result['message'] ? $result['message'] : __( 'We could not start the payment. Please choose your delivery option again and retry.', 'pigee-shipping-payments' );
			return new WP_Error( 'pigee_create_failed', $message );
		}
		if ( Pigee_SP_Courier::is_courier( $rate ) ) {
			$chosen = Pigee_SP_Courier::choose( $order, $rate, absint( $data['order_id'] ) );
			if ( is_wp_error( $chosen ) ) {
				$order->add_order_note( __( 'Pigee could not keep the courier for this order: ', 'pigee-shipping-payments' ) . $chosen->get_error_message() );
				return new WP_Error( 'pigee_courier', $chosen->get_error_message() );
			}
		}
		$order->update_meta_data( '_pigee_synced', 1 );
		$order->update_meta_data( '_pigee_order_id', absint( $data['order_id'] ) );
		$order->update_meta_data( '_pigee_order_reference', isset( $data['order_reference_number'] ) ? sanitize_text_field( $data['order_reference_number'] ) : '' );
		if ( ! empty( $data['invoice_url'] ) ) {
			$order->update_meta_data( '_pigee_shipping_payment_link', esc_url_raw( $data['invoice_url'] ) );
		}
		if ( $pay ) {
			$order->update_meta_data( '_pigee_pay_url', esc_url_raw( $data['url'] ) );
			$order->update_meta_data( '_pigee_pay_at', time() );
			$order->update_meta_data( '_pigee_pay_for', self::fingerprint( $order ) );
		}
		$order->save();
		Pigee_SP_Marketplace::register_split( $order, $rate );
		if ( $pay && function_exists( 'as_schedule_single_action' ) ) {
			// The shopper may never come back to the shop after paying: check again later.
			foreach ( array( 3, 15, 60, 360, 1440 ) as $minutes ) {
				as_schedule_single_action( time() + $minutes * MINUTE_IN_SECONDS, 'pigee_sp_confirm_order', array( $order->get_id() ), 'pigee-sp' );
			}
		}
		return $pay ? (string) $data['url'] : true;
	}

	/**
	 * The parts of an order collected from more than one address: per Pigee delivery line, the
	 * merchant, their items, and what the shopper pays for that part.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $rates Its Pigee delivery lines.
	 * @return array
	 */
	public static function parts( $order, $rates ) {
		$parts = array();
		foreach ( $rates as $rate ) {
			$merchant = (string) $rate->get_meta( 'pigee_merchant' );
			$items    = array();
			$goods    = 0.0;
			$tax      = (float) $rate->get_total_tax();
			foreach ( $order->get_items() as $item ) {
				$product = $item->get_product();
				if ( $product && Pigee_SP_Marketplace::merchant_of( $product ) === $merchant ) {
					$items[] = $item;
					$goods  += (float) $item->get_total();
					$tax    += (float) $item->get_total_tax();
				}
			}
			$parts[] = array(
				'rate'     => $rate,
				'merchant' => $merchant,
				'items'    => $items,
				'goods'    => $goods,
				'tax'      => $tax,
				'amount'   => round( $goods + $tax + (float) $rate->get_total(), 2 ),
			);
		}
		return $parts;
	}

	/**
	 * One payment for an order collected from several merchants: a Pigee order per merchant,
	 * all unpaid, then one payment page for the lot. Nothing is booked until it is paid.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $rates Its Pigee delivery lines, one per collection address.
	 * @return string|WP_Error Address of the payment page.
	 */
	public static function create_basket( $order, $rates ) {
		$retry   = __( 'We could not start the payment. Please choose your delivery options again and retry.', 'pigee-shipping-payments' );
		$parts   = self::parts( $order, $rates );
		$known   = (array) $order->get_meta( '_pigee_basket_parts' );
		$print   = self::fingerprint( $order );
		$known   = isset( $known['for'] ) && $known['for'] === $print ? (array) $known['orders'] : array();
		$orders  = array();
		foreach ( $parts as $part ) {
			if ( ! $part['items'] ) {
				return new WP_Error( 'pigee_basket_part', $retry );
			}
			$key = $part['merchant'] . '|' . (string) $part['rate']->get_meta( 'carrier_request_id' );
			if ( empty( $known[ $key ] ) ) {
				$result = Pigee_SP_API::post( 'store/order/create', self::payload( $order, $part['rate'], true, $part ), 30 );
				if ( ! $result['ok'] || empty( $result['data']['order_id'] ) ) {
					$order->add_order_note( __( 'Pigee could not take this order: ', 'pigee-shipping-payments' ) . ( $result['message'] ? $result['message'] : __( 'no answer', 'pigee-shipping-payments' ) ) );
					return new WP_Error( 'pigee_create_failed', 422 === $result['code'] && $result['message'] ? $result['message'] : $retry );
				}
				if ( Pigee_SP_Courier::is_courier( $part['rate'] ) ) {
					$chosen = Pigee_SP_Courier::choose( $order, $part['rate'], absint( $result['data']['order_id'] ) );
					if ( is_wp_error( $chosen ) ) {
						return new WP_Error( 'pigee_courier', $chosen->get_error_message() );
					}
				}
				$known[ $key ] = absint( $result['data']['order_id'] );
				// Kept straight away, so a retry never makes the same Pigee order twice.
				$order->update_meta_data(
					'_pigee_basket_parts',
					array(
						'for'    => $print,
						'orders' => $known,
					)
				);
				$order->save();
			}
			$orders[] = array(
				'order_id' => $known[ $key ],
				'merchant' => $part['merchant'],
				'amount'   => wc_format_decimal( $part['amount'], 2 ),
			);
		}
		$result = Pigee_SP_API::post(
			'store/v2/marketplace/basket/create',
			array(
				'order_id' => (string) $order->get_id(),
				'currency' => $order->get_currency(),
				'total'    => wc_format_decimal( $order->get_total(), 2 ),
				'orders'   => $orders,
				'redirect' => array( 'success_url' => $order->get_checkout_order_received_url() ),
			),
			30
		);
		$data   = $result['data'];
		if ( ! $result['ok'] || empty( $data['url'] ) ) {
			$order->add_order_note( __( 'Pigee could not take this order: ', 'pigee-shipping-payments' ) . ( $result['message'] ? $result['message'] : __( 'no answer', 'pigee-shipping-payments' ) ) );
			if ( in_array( (int) $result['code'], array( 404, 409 ), true ) ) {
				return new WP_Error( 'pigee_one_parcel', __( 'This order is collected from more than one address, which cannot be paid in one go yet. Please order from one seller at a time.', 'pigee-shipping-payments' ) );
			}
			return new WP_Error( 'pigee_create_failed', 422 === $result['code'] && $result['message'] ? $result['message'] : $retry );
		}
		$order->update_meta_data( '_pigee_synced', 1 );
		$order->update_meta_data( '_pigee_order_id', absint( $orders[0]['order_id'] ) );
		$order->update_meta_data(
			'_pigee_basket',
			array(
				'id'     => absint( isset( $data['basket_id'] ) ? $data['basket_id'] : 0 ),
				'orders' => array_map(
					static function ( $row ) {
						return array(
							'pigee_order_id' => absint( $row['order_id'] ),
							'merchant'       => (string) $row['merchant'],
							'amount'         => (float) $row['amount'],
						);
					},
					$orders
				),
			)
		);
		$order->update_meta_data( '_pigee_pay_url', esc_url_raw( $data['url'] ) );
		$order->update_meta_data( '_pigee_pay_at', time() );
		$order->update_meta_data( '_pigee_pay_for', $print );
		$order->save();
		foreach ( $parts as $i => $part ) {
			Pigee_SP_Marketplace::register_split( $order, $part['rate'], $part + array( 'pigee_order_id' => $orders[ $i ]['order_id'] ) );
		}
		if ( function_exists( 'as_schedule_single_action' ) ) {
			foreach ( array( 3, 15, 60, 360, 1440 ) as $minutes ) {
				as_schedule_single_action( time() + $minutes * MINUTE_IN_SECONDS, 'pigee_sp_confirm_order', array( $order->get_id() ), 'pigee-sp' );
			}
		}
		return (string) $data['url'];
	}

	/**
	 * Asks Pigee whether a basket is paid. Every merchant's delivery is booked by Pigee from
	 * the one payment; their tracking numbers are kept on the order as they arrive.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null Pigee's answer shaped like a single order's, or null.
	 */
	public static function basket_status( $order ) {
		$result = Pigee_SP_API::post( 'store/v2/marketplace/basket/status', array( 'order_id' => (string) $order->get_id() ), 15 );
		$data   = $result['data'];
		if ( ! $result['ok'] || (string) ( isset( $data['order_id'] ) ? $data['order_id'] : '' ) !== (string) $order->get_id() ) {
			return null;
		}
		$tracking = array();
		foreach ( isset( $data['orders'] ) ? (array) $data['orders'] : array() as $row ) {
			if ( ! empty( $row['tracking_number'] ) ) {
				$tracking[ (string) $row['merchant'] ] = sanitize_text_field( $row['tracking_number'] );
			}
		}
		if ( $tracking && $tracking !== (array) $order->get_meta( '_pigee_basket_tracking' ) ) {
			$order->update_meta_data( '_pigee_basket_tracking', $tracking );
			$order->save();
		}
		return $data;
	}

	/**
	 * An order paid another way, with Pigee delivery: book the delivery once it is paid for.
	 *
	 * @param int $order_id Order.
	 */
	public static function send_delivery( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_pigee_synced' ) || self::GATEWAY === $order->get_payment_method() || ! self::pigee_rate( $order ) ) {
			return;
		}
		$created = self::create( $order, false );
		if ( is_wp_error( $created ) ) {
			return;
		}
		$order->add_order_note( __( 'Delivery sent to Pigee. Pigee will invoice the shop for the delivery price.', 'pigee-shipping-payments' ) );
	}

	/**
	 * Asks Pigee whether the order is paid, and marks it paid when it is. The answer comes from
	 * Pigee with this shop's key; nothing a browser or a callback says is trusted.
	 *
	 * @param WC_Order $order Order.
	 * @return bool Paid.
	 */
	public static function confirm( $order ) {
		$pigee_id = absint( $order->get_meta( '_pigee_order_id' ) );
		if ( ! $pigee_id ) {
			return false;
		}
		if ( $order->get_meta( '_pigee_basket' ) ) {
			$data = self::basket_status( $order );
			if ( null === $data ) {
				return false;
			}
		} else {
			$result = Pigee_SP_API::post(
				'store/v2/order/status',
				array(
					'pigee_order_id' => $pigee_id,
					'order_id'       => (string) $order->get_id(),
				),
				15
			);
			$data   = $result['data'];
			if ( ! $result['ok'] || (string) ( isset( $data['order_id'] ) ? $data['order_id'] : '' ) !== (string) $order->get_id() ) {
				return false;
			}
		}
		if ( ! empty( $data['tracking']['number'] ) ) {
			$order->update_meta_data(
				'_pigee_tracking',
				array(
					'number'  => sanitize_text_field( $data['tracking']['number'] ),
					'carrier' => sanitize_text_field( isset( $data['tracking']['carrier'] ) ? $data['tracking']['carrier'] : '' ),
					'url'     => esc_url_raw( isset( $data['tracking']['url'] ) ? (string) $data['tracking']['url'] : '' ),
				)
			);
			$order->save();
		}
		if ( empty( $data['paid'] ) || self::GATEWAY !== $order->get_payment_method() ) {
			return false;
		}
		if ( $order->is_paid() ) {
			return true;
		}
		$paid     = (float) ( isset( $data['amount_paid'] ) ? $data['amount_paid'] : 0 );
		$currency = strtoupper( (string) ( isset( $data['currency'] ) ? $data['currency'] : '' ) );
		// Mobile money is asked for in whole units, so up to one unit more than the total is right.
		$over = $order->get_meta( '_pigee_mm' ) ? 1.0 : 0.01;
		$diff = $paid - (float) $order->get_total();
		if ( ( $currency && $currency !== strtoupper( $order->get_currency() ) ) || $diff < -0.01 || $diff > $over ) {
			// Paid, but not the amount on this order: a person should look before it is sent.
			if ( ! $order->get_meta( '_pigee_amount_mismatch' ) ) {
				$order->update_meta_data( '_pigee_amount_mismatch', 1 );
				/* translators: 1: amount paid, 2: currency, 3: order total */
				$order->update_status( 'on-hold', sprintf( __( 'Pigee reports a payment of %1$s %2$s, but the order total is %3$s. Please check before sending.', 'pigee-shipping-payments' ), wc_format_decimal( $paid, 2 ), $currency, wc_format_decimal( $order->get_total(), 2 ) ) );
			}
			return false;
		}
		$order->payment_complete( isset( $data['order_reference_number'] ) ? sanitize_text_field( $data['order_reference_number'] ) : '' );
		$order->add_order_note( __( 'Payment confirmed by Pigee.', 'pigee-shipping-payments' ) );
		Pigee_SP_Marketplace::refresh_split( $order );
		return true;
	}

	/**
	 * The shopper is back on the "order received" page.
	 *
	 * @param int $order_id Order.
	 */
	public static function on_return( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && self::GATEWAY === $order->get_payment_method() && ! $order->is_paid() ) {
			self::confirm( $order );
		}
	}

	/**
	 * A later check, for shoppers who paid and never came back.
	 *
	 * @param int $order_id Order.
	 */
	public static function scheduled_confirm( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
			self::confirm( $order );
		}
	}

	/**
	 * The callback Pigee sends after a payment.
	 */
	public static function routes() {
		register_rest_route(
			'pigee/v1',
			'/payment-callback',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'callback' ),
				'permission_callback' => array( __CLASS__, 'callback_allowed' ),
			)
		);
	}

	/**
	 * Is the callback signed by Pigee for this shop, recent, and not seen before?
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function callback_allowed( $request ) {
		$secret = (string) Pigee_SP_Settings::get( 'signing_secret' );
		$time   = (string) $request->get_header( 'x_pigee_timestamp' );
		$event  = (string) $request->get_header( 'x_pigee_event_id' );
		return self::signature_ok( $secret, $time, $event, (string) $request->get_body(), (string) $request->get_header( 'x_pigee_signature_v2' ), time() )
			&& false === get_transient( 'pigee_sp_evt_' . md5( $event ) );
	}

	/**
	 * HMAC-SHA256 of "timestamp.event.body" with the shop's signing secret, five minutes at most.
	 *
	 * @param string $secret    Signing secret.
	 * @param string $time      Unix seconds, as sent.
	 * @param string $event     Event id.
	 * @param string $body      Raw body.
	 * @param string $signature Signature sent.
	 * @param int    $now       Now.
	 * @return bool
	 */
	public static function signature_ok( $secret, $time, $event, $body, $signature, $now ) {
		if ( '' === $secret || '' === $event || ! ctype_digit( $time ) || abs( $now - (int) $time ) > 300 ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $time . '.' . $event . '.' . $body, $secret ), $signature );
	}

	/**
	 * A signed callback is only a nudge: the order is confirmed by asking Pigee.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function callback( $request ) {
		set_transient( 'pigee_sp_evt_' . md5( (string) $request->get_header( 'x_pigee_event_id' ) ), 1, 15 * MINUTE_IN_SECONDS );
		$order = wc_get_order( absint( $request->get_param( 'order_id' ) ) );
		$paid  = $order && self::GATEWAY === $order->get_payment_method() ? ( $order->is_paid() || self::confirm( $order ) ) : false;
		return new WP_REST_Response( array( 'received' => true, 'paid' => (bool) $paid ), 200 );
	}

	/**
	 * Tells Pigee an order was cancelled in the shop.
	 *
	 * @param int $order_id Order.
	 */
	public static function on_cancel( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_meta( '_pigee_order_id' ) ) {
			return;
		}
		$result = Pigee_SP_API::post(
			'store/order/statusupdate',
			array(
				'pigee_order_id' => absint( $order->get_meta( '_pigee_order_id' ) ),
				'order_status'   => 'cancelled',
			)
		);
		if ( ! empty( $result['data']['needs_refund'] ) ) {
			$order->add_order_note( __( 'This order was already paid through Pigee. Cancelling it here does not refund the shopper: please ask Pigee support for the refund.', 'pigee-shipping-payments' ) );
		}
	}

	/**
	 * Tracking as a line of text and a link.
	 *
	 * @param WC_Order $order Order.
	 * @return string HTML, or '' when there is none.
	 */
	public static function tracking_html( $order ) {
		$t = $order->get_meta( '_pigee_tracking' );
		if ( ! is_array( $t ) || empty( $t['number'] ) ) {
			return '';
		}
		$number = ! empty( $t['url'] ) ? '<a href="' . esc_url( $t['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $t['number'] ) . '</a>' : esc_html( $t['number'] );
		/* translators: 1: courier name, 2: tracking number */
		return sprintf( esc_html__( 'Tracking: %1$s %2$s', 'pigee-shipping-payments' ), esc_html( isset( $t['carrier'] ) ? $t['carrier'] : '' ), $number );
	}

	/**
	 * The Pigee panel on the admin order page.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function admin_panel( $order ) {
		if ( ! $order->get_meta( '_pigee_order_id' ) ) {
			return;
		}
		if ( ! $order->get_meta( '_pigee_tracking' ) && false === get_transient( 'pigee_sp_chk_' . $order->get_id() ) ) {
			set_transient( 'pigee_sp_chk_' . $order->get_id(), 1, 10 * MINUTE_IN_SECONDS );
			self::confirm( $order );
		}
		echo '<div class="pigee-sp-order"><h3>' . esc_html__( 'Pigee', 'pigee-shipping-payments' ) . '</h3><p>';
		/* translators: %s: Pigee order reference */
		echo esc_html( sprintf( __( 'Reference: %s', 'pigee-shipping-payments' ), (string) $order->get_meta( '_pigee_order_reference' ) ) ) . '<br>';
		$tracking = self::tracking_html( $order );
		echo $tracking ? wp_kses_post( $tracking ) . '<br>' : esc_html__( 'No tracking number yet.', 'pigee-shipping-payments' ) . '<br>';
		foreach ( array_filter( (array) $order->get_meta( '_pigee_basket_tracking' ) ) as $merchant => $number ) {
			$user = get_userdata( (int) $merchant );
			echo esc_html( ( $user ? $user->display_name : __( 'Shop', 'pigee-shipping-payments' ) ) . ': ' . $number ) . '<br>';
		}
		echo wp_kses_post( Pigee_SP_Courier::booking_html( $order ) );
		if ( $order->is_paid() || self::GATEWAY !== $order->get_payment_method() ) {
			echo wp_kses_post( Pigee_SP_Courier::label_buttons( $order ) ) . '<br>';
		}
		echo '<a href="https://account.pigeepost.com/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open your Pigee account for delivery details', 'pigee-shipping-payments' ) . '</a>';
		if ( $order->get_meta( '_pigee_shipping_payment_link' ) ) {
			echo '<br><a href="' . esc_url( $order->get_meta( '_pigee_shipping_payment_link' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Pay the delivery invoice', 'pigee-shipping-payments' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * Tracking on the shopper's order page (My account and "order received").
	 *
	 * @param WC_Order $order Order.
	 */
	public static function customer_tracking( $order ) {
		if ( $order->get_meta( '_pigee_order_id' ) && ! $order->get_meta( '_pigee_tracking' ) && false === get_transient( 'pigee_sp_chk_' . $order->get_id() ) ) {
			set_transient( 'pigee_sp_chk_' . $order->get_id(), 1, 10 * MINUTE_IN_SECONDS );
			self::confirm( $order );
		}
		$tracking = self::tracking_html( $order );
		if ( $tracking ) {
			echo '<p class="pigee-sp-tracking">' . wp_kses_post( $tracking ) . '</p>';
		}
	}

	/**
	 * Tracking in order emails.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin To the shop.
	 * @param bool     $plain_text    Plain text email.
	 */
	public static function email_tracking( $order, $sent_to_admin = false, $plain_text = false ) {
		$tracking = $order instanceof WC_Order ? self::tracking_html( $order ) : '';
		if ( $tracking ) {
			echo $plain_text ? esc_html( wp_strip_all_tags( $tracking ) ) . "\n" : '<p>' . wp_kses_post( $tracking ) . '</p>';
		}
	}

	/**
	 * Tells the shopper, in plain words, when no courier could price their address.
	 */
	public static function no_rate_notice() {
		$message = WC()->session ? (string) WC()->session->get( 'pigee_sp_no_rate', '' ) : '';
		if ( '' !== $message && ! wc_has_notice( $message, 'notice' ) ) {
			wc_add_notice( $message, 'notice' );
		}
	}

	/**
	 * The message Pigee gave when no courier could price the shopper's address, or ''.
	 *
	 * @return string
	 */
	public static function no_rate_message() {
		return WC()->session ? (string) WC()->session->get( 'pigee_sp_no_rate', '' ) : '';
	}

	/**
	 * Classic checkout and cart: Pigee's message in place of "No shipping options".
	 *
	 * @param string $html WooCommerce's text.
	 * @return string
	 */
	public static function no_rate_html( $html ) {
		$message = self::no_rate_message();
		return '' !== $message ? '<p>' . esc_html( $message ) . '</p>' : $html;
	}

	/**
	 * Checkout block: the message travels with the cart (extensions.pigee-delivery.no_rate).
	 */
	public static function no_rate_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'      => 'cart',
				'namespace'     => 'pigee-delivery',
				'data_callback' => static function () {
					return array( 'no_rate' => self::no_rate_message() );
				},
				'schema_type'   => ARRAY_A,
			)
		);
	}

	/**
	 * Checkout and cart blocks: shows the message as a notice while no delivery option is offered.
	 */
	public static function no_rate_script() {
		if ( ! function_exists( 'is_checkout' ) || ! ( is_checkout() || is_cart() ) ) {
			return;
		}
		if ( ! has_block( 'woocommerce/checkout' ) && ! has_block( 'woocommerce/cart' ) ) {
			return;
		}
		wp_enqueue_script( 'pigee-sp-blocks-no-rate', PIGEE_SP_URL . 'assets/js/blocks-no-rate.js', array( 'wp-data' ), PIGEE_SP_VERSION, true );
	}

	/**
	 * Keeps the Pigee copy of a product up to date, for shops that share their products.
	 *
	 * @param int $post_id Product.
	 */
	public static function product_saved( $post_id ) {
		if ( wp_is_post_revision( $post_id ) || 'publish' !== get_post_status( $post_id ) || '' === (string) Pigee_SP_Settings::get( 'api_key' ) ) {
			return;
		}
		delete_transient( 'pigee_sp_missing_dims' );
		if ( false === get_transient( 'pigee_sp_ps_' . $post_id ) ) {
			set_transient( 'pigee_sp_ps_' . $post_id, 1, MINUTE_IN_SECONDS );
			Pigee_SP_API::post( 'store/product/sync', array( 'id' => (int) $post_id ), 5 );
		}
	}
}
