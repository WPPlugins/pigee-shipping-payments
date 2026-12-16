<?php
/**
 * Marketplace mode: the shop sells for several merchants. Off by default; while it is off
 * nothing in this file changes how a single shop works.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-pigee-sp-vendor-adapters.php';

/**
 * Merchants, their delivery settings, and who gets what from each order.
 */
class Pigee_SP_Marketplace {

	const ROLE = 'pigee_merchant';
	const META = 'pigee_sp_merchant';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		if ( ! Pigee_SP_Settings::marketplace_on() ) {
			return;
		}
		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'packages' ) );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'one_merchant_notice' ) );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refund' ), 10, 2 );
		add_action( 'admin_post_pigee_sp_merchant_save', array( __CLASS__, 'save_merchant_form' ) );
		add_action( 'admin_post_pigee_sp_statement_csv', array( __CLASS__, 'statement_csv' ) );
		add_action( 'wp_ajax_pigee_sp_shipping_preview', array( __CLASS__, 'ajax_preview' ) );
	}

	/**
	 * The merchant role, the dashboard shortcode and block.
	 */
	public static function register() {
		if ( ! get_role( self::ROLE ) ) {
			add_role(
				self::ROLE,
				__( 'Pigee merchant', 'pigee-shipping-payments' ),
				array(
					'read'           => true,
					'pigee_merchant' => true,
				)
			);
		}
		add_shortcode( 'pigee_merchant_dashboard', array( __CLASS__, 'dashboard' ) );
		if ( function_exists( 'register_block_type' ) ) {
			wp_register_script( 'pigee-sp-dashboard-block', PIGEE_SP_URL . 'assets/js/dashboard-block.js', array( 'wp-blocks', 'wp-element', 'wp-i18n' ), PIGEE_SP_VERSION, true );
			wp_set_script_translations( 'pigee-sp-dashboard-block', 'pigee-shipping-payments', PIGEE_SP_PATH . 'languages' );
			register_block_type(
				'pigee/merchant-dashboard',
				array(
					'api_version'     => 2,
					'title'           => __( 'Pigee merchant dashboard', 'pigee-shipping-payments' ),
					'category'        => 'widgets',
					'editor_script'   => 'pigee-sp-dashboard-block',
					'render_callback' => array( __CLASS__, 'dashboard' ),
				)
			);
		}
	}

	/**
	 * Multi-vendor plugins found on this site (for the settings page).
	 *
	 * @return Pigee_SP_Vendor_Adapter[]
	 */
	public static function adapters() {
		$all = array(
			new Pigee_SP_Vendor_Builtin(),
			new Pigee_SP_Vendor_Author( 'Dokan', 'WeDevs_Dokan' ),
			new Pigee_SP_Vendor_Author( 'WCFM Marketplace', 'WCFMmp' ),
			new Pigee_SP_Vendor_Author( 'WC Vendors', 'WCV_Vendors' ),
			new Pigee_SP_Vendor_Author( 'MultiVendorX', 'MVX' ),
		);
		return array_values(
			array_filter(
				$all,
				static function ( $adapter ) {
					return $adapter->is_active();
				}
			)
		);
	}

	/**
	 * A merchant's settings.
	 *
	 * @param int $user_id Merchant.
	 * @return array
	 */
	public static function merchant( $user_id ) {
		$saved = get_user_meta( (int) $user_id, self::META, true );
		return array_replace(
			array(
				'status'             => 'pending',
				'consent'            => 'no',
				'commission_percent' => '',
				'commission_fixed'   => '',
				'pays_shipping'      => 'no',
				'shipping_accepted'  => 0,
				'shipping_cap'       => 0,
				'shipping_min'       => 0,
				'preview'            => '',
				'pickup'             => array(),
				'phone'              => '',
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * The approved merchant a product belongs to ('' for the shop's own products).
	 *
	 * @param WC_Product $product Product.
	 * @return string User id as text.
	 */
	public static function merchant_of( $product ) {
		$id       = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$adapter  = new Pigee_SP_Vendor_Builtin();
		$user     = $adapter->merchant_of( $id );
		$merchant = $user ? self::merchant( $user ) : null;
		return $merchant && 'approved' === $merchant['status'] ? (string) $user : '';
	}

	/**
	 * Where a merchant's parcels are collected from (the shop's address until they give one).
	 *
	 * @param string $merchant Merchant id.
	 * @return array
	 */
	public static function origin_of( $merchant ) {
		$m      = self::merchant( (int) $merchant );
		$pickup = array_filter( (array) $m['pickup'] );
		if ( empty( $pickup['country'] ) || empty( $pickup['city'] ) ) {
			return Pigee_SP_Settings::origin();
		}
		return $pickup + array(
			'line1'    => '',
			'line2'    => '',
			'state'    => '',
			'postcode' => '',
		);
	}

	/**
	 * One shipping package per merchant, each collected from that merchant's address.
	 *
	 * @param array $packages WooCommerce packages.
	 * @return array
	 */
	public static function packages( $packages ) {
		$out = array();
		foreach ( $packages as $package ) {
			$groups = array();
			foreach ( (array) $package['contents'] as $key => $row ) {
				$merchant                    = $row['data'] instanceof WC_Product ? self::merchant_of( $row['data'] ) : '';
				$groups[ $merchant ][ $key ] = $row;
			}
			foreach ( $groups as $merchant => $contents ) {
				$part                  = $package;
				$part['contents']      = $contents;
				$part['contents_cost'] = array_sum( wp_list_pluck( $contents, 'line_total' ) );
				if ( '' !== (string) $merchant ) {
					$part['pigee_merchant'] = (string) $merchant;
					$part['pigee_origin']   = self::origin_of( (string) $merchant );
				}
				$out[] = $part;
			}
		}
		return $out;
	}

	/**
	 * Until Pigee can take one payment for parcels from several addresses, a basket holds
	 * one merchant's items.
	 */
	public static function one_merchant_notice() {
		if ( ! WC()->cart || Pigee_SP_Settings::get( 'marketplace_caps.multi_origin_orders' ) ) {
			return;
		}
		$merchants = array();
		foreach ( WC()->cart->get_cart() as $row ) {
			if ( $row['data'] instanceof WC_Product && $row['data']->needs_shipping() ) {
				$merchants[ self::merchant_of( $row['data'] ) ] = true;
			}
		}
		if ( count( $merchants ) > 1 ) {
			wc_add_notice( __( 'Your basket has items from more than one seller. Please check out one seller at a time for now.', 'pigee-shipping-payments' ), 'error' );
		}
	}

	/**
	 * How much of a delivery price the merchant pays instead of the shopper ("I pay domestic
	 * delivery"): all of it, or up to the merchant's cap. 0 when the offer does not apply.
	 *
	 * @param string $merchant Merchant id.
	 * @param float  $cost     Delivery price.
	 * @param float  $subtotal The merchant's items in the basket.
	 * @param array  $origin   Pickup address.
	 * @param string $country  Destination country (ISO).
	 * @param array  $package  The package (for product overrides).
	 * @return float
	 */
	public static function merchant_absorbs( $merchant, $cost, $subtotal, array $origin, $country, array $package = array() ) {
		$m       = self::merchant( (int) $merchant );
		$offered = 'yes' === $m['pays_shipping'] && $m['shipping_accepted'] > 0;
		foreach ( isset( $package['contents'] ) ? (array) $package['contents'] : array() as $row ) {
			$id       = $row['data'] instanceof WC_Product ? ( $row['data']->get_parent_id() ? $row['data']->get_parent_id() : $row['data']->get_id() ) : 0;
			$override = $id ? (string) get_post_meta( $id, '_pigee_free_delivery', true ) : '';
			if ( 'no' === $override ) {
				return 0.0;
			}
		}
		if ( ! $offered || strtoupper( (string) $country ) !== strtoupper( isset( $origin['country'] ) ? (string) $origin['country'] : '' ) || $subtotal < (float) $m['shipping_min'] ) {
			return 0.0;
		}
		$cap = (float) $m['shipping_cap'];
		// Never more than the merchant can earn from these items.
		return round( min( $cost, $cap > 0 ? $cap : $cost, max( 0, $subtotal ) ), 2 );
	}

	/**
	 * The marketplace fee rate for one order line: the product's category rule, then the
	 * merchant's own rate, then the shop's default.
	 *
	 * @param int   $product_id Product.
	 * @param array $merchant   Merchant settings.
	 * @return float Percent.
	 */
	public static function rate_for( $product_id, array $merchant ) {
		$rules = (array) Pigee_SP_Settings::get( 'marketplace.category_rules', array() );
		foreach ( $rules ? wc_get_product_term_ids( $product_id, 'product_cat' ) : array() as $term_id ) {
			if ( isset( $rules[ $term_id ] ) && '' !== $rules[ $term_id ] ) {
				return (float) $rules[ $term_id ];
			}
		}
		return '' !== (string) $merchant['commission_percent'] ? (float) $merchant['commission_percent'] : (float) Pigee_SP_Settings::get( 'marketplace.commission_percent', 0 );
	}

	/**
	 * Tells Pigee who gets what from a new order, and keeps Pigee's answer on the order.
	 * Pigee's figures are the ones shown; they say "estimated" until the order is paid.
	 *
	 * @param WC_Order               $order Order.
	 * @param WC_Order_Item_Shipping $rate  Its Pigee delivery line.
	 */
	public static function register_split( $order, $rate, $part = null ) {
		if ( ! Pigee_SP_Settings::marketplace_on() || Pigee_SP_Orders::GATEWAY !== $order->get_payment_method() ) {
			return;
		}
		// $part: one merchant's part of a basket paid in one go (its items, tax, delivery and Pigee order).
		$part_items = $part ? $part['items'] : $order->get_items();
		$merchant = (string) $rate->get_meta( 'pigee_merchant' );
		$lines    = array();
		if ( '' !== $merchant ) {
			$m      = self::merchant( (int) $merchant );
			$items  = 0.0;
			$fee    = 0.0;
			$count  = 0;
			foreach ( $part_items as $item ) {
				$total  = (float) $item->get_total();
				$items += $total;
				$count += (int) $item->get_quantity();
				$fee   += $total * self::rate_for( $item->get_product_id(), $m ) / 100;
			}
			$lines[] = array(
				'key'                => $merchant,
				'items'              => wc_format_decimal( $items, 2 ),
				'tax'                => wc_format_decimal( $part ? $part['tax'] : $order->get_total_tax(), 2 ),
				'shipping_charged'   => wc_format_decimal( $part ? (float) $rate->get_total() : $order->get_shipping_total(), 2 ),
				'shipping_cost'      => wc_format_decimal( (float) $rate->get_meta( 'pigee_cost' ), 2 ),
				'carrier_request_id' => (string) $rate->get_meta( 'carrier_request_id' ),
				'insurance'          => wc_format_decimal( $part ? 0 : Pigee_SP_Orders::insurance_fee( $order ), 2 ),
				'item_count'         => $count,
				'commission'         => array(
					'percent' => $items > 0 ? round( $fee / $items * 100, 4 ) : 0,
					'fixed'   => '' !== (string) $m['commission_fixed'] ? (float) $m['commission_fixed'] : (float) Pigee_SP_Settings::get( 'marketplace.commission_fixed', 0 ),
					'basis'   => (string) Pigee_SP_Settings::get( 'marketplace.commission_basis', 'order' ),
				),
			);
			$order->update_meta_data( '_pigee_merchant', $merchant );
		}
		$result = Pigee_SP_API::post(
			'store/v2/marketplace/order/split',
			array(
				'pigee_order_id' => $part ? absint( $part['pigee_order_id'] ) : absint( $order->get_meta( '_pigee_order_id' ) ),
				'currency'       => $order->get_currency(),
				'total'          => wc_format_decimal( $part ? $part['amount'] : $order->get_total(), 2 ),
				'merchants'      => $lines,
			)
		);
		if ( $result['ok'] && ! empty( $result['data']['split'] ) ) {
			$order->update_meta_data( '_pigee_split', $result['data']['split'] );
		}
		$order->save();
	}

	/**
	 * Fetches the order's rows from Pigee (after payment, delivery or a refund).
	 *
	 * @param WC_Order $order Order.
	 * @return array Rows.
	 */
	public static function refresh_split( $order ) {
		if ( ! Pigee_SP_Settings::marketplace_on() || ! $order->get_meta( '_pigee_split' ) ) {
			return array();
		}
		$result = Pigee_SP_API::post( 'store/v2/marketplace/order/breakdown', array( 'order_id' => (string) $order->get_id() ) );
		$rows   = $result['ok'] && isset( $result['data']['rows'] ) ? (array) $result['data']['rows'] : array();
		if ( $rows ) {
			$order->update_meta_data( '_pigee_split_rows', $rows );
			$order->save();
		}
		return $rows;
	}

	/**
	 * The order's rows: Pigee's latest, or built from the estimate made at checkout.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $merchant Only this merchant's own row.
	 * @return array
	 */
	public static function rows( $order, $merchant = '' ) {
		$rows = $order->get_meta( '_pigee_split_rows' );
		if ( ! is_array( $rows ) || ! $rows ) {
			$split = $order->get_meta( '_pigee_split' );
			$rows  = array();
			foreach ( is_array( $split ) && isset( $split['merchants'] ) ? (array) $split['merchants'] : array() as $m ) {
				$rows[] = array_merge(
					$m,
					array(
						'party'    => 'merchant',
						'merchant' => $m['key'],
						'status'   => 'estimated',
					)
				);
			}
			foreach ( array( 'owner', 'pigee' ) as $party ) {
				if ( is_array( $split ) && isset( $split[ $party ] ) ) {
					$rows[] = array_merge(
						array(
							'shipping_cost' => isset( $split[ $party ]['shipping'] ) ? $split[ $party ]['shipping'] : 0,
						),
						(array) $split[ $party ],
						array(
							'party'  => $party,
							'status' => 'estimated',
						)
					);
				}
			}
		}
		if ( '' !== $merchant ) {
			$rows = array_filter(
				$rows,
				static function ( $row ) use ( $merchant ) {
					return 'merchant' === $row['party'] && (string) $row['merchant'] === (string) $merchant;
				}
			);
		}
		return array_values( $rows );
	}

	/**
	 * Words for a row's state.
	 *
	 * @param array $row Row.
	 * @return string
	 */
	public static function state_label( array $row ) {
		$labels = array(
			'estimated' => __( 'Estimated (not paid yet)', 'pigee-shipping-payments' ),
			'pending'   => __( 'Paid, not yet available', 'pigee-shipping-payments' ),
			'held'      => __( 'Waiting for Pigee to release it', 'pigee-shipping-payments' ),
			'available' => __( 'In the Pigee wallet', 'pigee-shipping-payments' ),
			'reversed'  => __( 'Refunded or cancelled', 'pigee-shipping-payments' ),
		);
		$status = isset( $row['status'] ) ? (string) $row['status'] : 'estimated';
		$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
		if ( 'pending' === $status && ! empty( $row['available_on'] ) ) {
			/* translators: %s: date */
			$label = sprintf( __( 'Available on %s', 'pigee-shipping-payments' ), date_i18n( get_option( 'date_format' ), strtotime( $row['available_on'] ) ) );
		}
		return $label;
	}

	/**
	 * The money table for a list of rows.
	 *
	 * @param array  $rows     Rows.
	 * @param string $currency Currency code.
	 * @return string HTML.
	 */
	public static function table( array $rows, $currency ) {
		$columns = array(
			'items'            => __( 'Items', 'pigee-shipping-payments' ),
			'shipping_charged' => __( 'Delivery charged to shopper', 'pigee-shipping-payments' ),
			'shipping_cost'    => __( 'Delivery cost', 'pigee-shipping-payments' ),
			'insurance'        => __( 'Insurance', 'pigee-shipping-payments' ),
			'tax'              => __( 'Tax', 'pigee-shipping-payments' ),
			'marketplace_fee'  => __( 'Marketplace fee', 'pigee-shipping-payments' ),
			'payment_fee'      => __( 'Pigee payment fee', 'pigee-shipping-payments' ),
			'net'              => __( 'Receives', 'pigee-shipping-payments' ),
		);
		$html    = '<table class="pigee-sp-money widefat striped"><thead><tr><th>' . esc_html__( 'Who', 'pigee-shipping-payments' ) . '</th>';
		foreach ( $columns as $label ) {
			$html .= '<th>' . esc_html( $label ) . '</th>';
		}
		$html .= '<th>' . esc_html__( 'When', 'pigee-shipping-payments' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			if ( 'merchant' === $row['party'] ) {
				$user = get_userdata( (int) $row['merchant'] );
				$who  = $user ? $user->display_name : __( 'Merchant', 'pigee-shipping-payments' );
			} else {
				$who = 'owner' === $row['party'] ? __( 'Marketplace', 'pigee-shipping-payments' ) : __( 'Pigee', 'pigee-shipping-payments' );
			}
			$html .= '<tr><td>' . esc_html( $who ) . '</td>';
			foreach ( array_keys( $columns ) as $key ) {
				$html .= '<td>' . wp_kses_post( wc_price( isset( $row[ $key ] ) ? (float) $row[ $key ] : 0, array( 'currency' => $currency ) ) ) . '</td>';
			}
			$html .= '<td>' . esc_html( self::state_label( $row ) ) . '</td></tr>';
		}
		return $html . '</tbody></table>';
	}

	/**
	 * The "Who gets what" box on the admin order page (the owner sees every party).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function admin_breakdown( $order ) {
		if ( ! Pigee_SP_Settings::marketplace_on() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( $order->is_paid() && false === get_transient( 'pigee_sp_split_' . $order->get_id() ) ) {
			set_transient( 'pigee_sp_split_' . $order->get_id(), 1, 10 * MINUTE_IN_SECONDS );
			self::refresh_split( $order );
		}
		$rows = self::rows( $order );
		if ( $rows ) {
			echo wp_kses_post( self::table( $rows, $order->get_currency() ) );
		} else {
			echo '<p>' . esc_html__( 'No breakdown for this order yet. It appears once the order has been sent to Pigee for payment.', 'pigee-shipping-payments' ) . '</p>';
		}
	}

	/**
	 * A refund in the shop is taken out of each party's share at Pigee.
	 *
	 * @param int $order_id  Order.
	 * @param int $refund_id Refund.
	 */
	public static function on_refund( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		// Only orders Pigee collected the money for (Pigee Pay, and paid) are refunded through Pigee.
		if ( ! $order || ! $refund || ! $order->get_meta( '_pigee_order_id' ) || Pigee_SP_Orders::GATEWAY !== $order->get_payment_method() || ! $order->get_date_paid() ) {
			return;
		}
		if ( $order->get_meta( '_pigee_basket' ) ) {
			self::basket_refund( $order, $refund, $refund_id );
			return;
		}
		$full   = (float) $order->get_remaining_refund_amount() <= 0;
		$result = Pigee_SP_API::post(
			'store/v2/marketplace/order/refund',
			array(
				'pigee_order_id'  => absint( $order->get_meta( '_pigee_order_id' ) ),
				'refund_id'       => 'wc-' . $refund_id,
				'amount'          => $full ? null : wc_format_decimal( abs( (float) $refund->get_amount() ), 2 ),
				'refund_delivery' => false,
			)
		);
		$sent = $result['ok'] && isset( $result['data']['refund'] ) ? (array) $result['data']['refund'] : array();
		if ( ! $result['ok'] && ( 409 === (int) $result['code'] || ! $order->get_meta( '_pigee_split' ) ) ) {
			// Pigee does not refund this shop's orders from here (it is not a marketplace there): as before, nothing more is done.
			Pigee_SP_Logger::log( 'refund not made through Pigee', array( 'order' => $order_id, 'code' => $result['code'] ) );
			return;
		}
		if ( ! $result['ok'] ) {
			$order->add_order_note( __( 'Pigee could not make this refund: ', 'pigee-shipping-payments' ) . ( $result['message'] ? $result['message'] : __( 'no answer. Please contact Pigee support.', 'pigee-shipping-payments' ) ) );
		} elseif ( ! empty( $sent['ok'] ) && 'refunded' === ( isset( $sent['status'] ) ? $sent['status'] : '' ) ) {
			$order->add_order_note( __( 'Refunded through Pigee: the money is on its way back to the shopper\'s card.', 'pigee-shipping-payments' ) );
		} elseif ( in_array( isset( $sent['processor'] ) ? $sent['processor'] : '', array( 'mpesa', 'mobile' ), true ) ) {
			$order->add_order_note( __( 'Refund recorded at Pigee (manual): mobile money cannot be sent back automatically, so Pigee support sends the money back to the shopper.', 'pigee-shipping-payments' ) );
		} else {
			$order->add_order_note( __( 'Refund recorded at Pigee (manual): Pigee support sends the money back to the shopper.', 'pigee-shipping-payments' ) );
		}
		self::refresh_split( $order );
	}

	/**
	 * A refund on an order paid as one basket: each refunded line goes back against the Pigee
	 * order of the merchant who sold it, so the right merchant's share is reduced.
	 *
	 * @param WC_Order        $order     Order.
	 * @param WC_Order_Refund $refund    Refund.
	 * @param int             $refund_id Refund id.
	 */
	public static function basket_refund( $order, $refund, $refund_id ) {
		$basket = (array) $order->get_meta( '_pigee_basket' );
		$by     = array();
		foreach ( $refund->get_items() as $item ) {
			$product  = $item->get_product();
			$merchant = $product ? self::merchant_of( $product ) : '';
			$by[ $merchant ] = ( isset( $by[ $merchant ] ) ? $by[ $merchant ] : 0 ) + abs( (float) $item->get_total() ) + abs( (float) $item->get_total_tax() );
		}
		foreach ( $refund->get_items( 'shipping' ) as $item ) {
			$merchant        = (string) $item->get_meta( 'pigee_merchant' );
			$by[ $merchant ] = ( isset( $by[ $merchant ] ) ? $by[ $merchant ] : 0 ) + abs( (float) $item->get_total() ) + abs( (float) $item->get_total_tax() );
		}
		$named = array_sum( $by );
		$total = abs( (float) $refund->get_amount() );
		if ( ! $by || abs( $named - $total ) > 0.01 ) {
			$order->add_order_note( __( 'This refund does not say which products it is for, so Pigee cannot tell which merchant it belongs to. Please refund by product line, or contact Pigee support.', 'pigee-shipping-payments' ) );
			return;
		}
		$ok   = true;
		$auto = true;
		foreach ( $by as $merchant => $amount ) {
			$child = 0;
			foreach ( (array) $basket['orders'] as $row ) {
				if ( (string) $row['merchant'] === (string) $merchant ) {
					$child = absint( $row['pigee_order_id'] );
				}
			}
			$result = Pigee_SP_API::post(
				'store/v2/marketplace/basket/refund',
				array(
					'order_id'       => (string) $order->get_id(),
					'pigee_order_id' => $child,
					'refund_id'      => 'wc-' . $refund_id . '-' . ( '' === (string) $merchant ? 'shop' : $merchant ),
					'amount'         => wc_format_decimal( $amount, 2 ),
				)
			);
			$ok   = $ok && $result['ok'];
			$auto = $auto && $result['ok'] && ! empty( $result['data']['refund']['ok'] );
		}
		if ( ! $ok ) {
			$order->add_order_note( __( 'The refund could not be recorded at Pigee. Please contact Pigee support.', 'pigee-shipping-payments' ) );
		} elseif ( $auto ) {
			$order->add_order_note( __( 'Refund recorded at Pigee: the money is on its way back to the shopper, and the merchant\'s share was reduced.', 'pigee-shipping-payments' ) );
		} else {
			$order->add_order_note( __( 'Refund recorded at Pigee: the merchant\'s share was reduced. Pigee support sends the money back to the shopper.', 'pigee-shipping-payments' ) );
		}
		self::refresh_split( $order );
	}

	/**
	 * Sends the marketplace settings and merchants to Pigee, and keeps what Pigee answers
	 * (which merchants have a Pigee account, Pigee's payment fee, what the server can do).
	 *
	 * @return array API result.
	 */
	public static function sync() {
		$mp        = (array) Pigee_SP_Settings::get( 'marketplace' );
		$merchants = array();
		foreach ( get_users( array( 'role' => self::ROLE, 'number' => 1000 ) ) as $user ) {
			$m           = self::merchant( $user->ID );
			$origin      = self::origin_of( (string) $user->ID );
			$merchants[] = array(
				'external_id'            => (string) $user->ID,
				'name'                   => $user->display_name,
				// Their email only goes to Pigee once they have agreed to it.
				'email'                  => 'yes' === $m['consent'] ? $user->user_email : '',
				'consent'                => 'yes' === $m['consent'],
				'suspended'              => 'suspended' === $m['status'],
				'commission_percent'     => $m['commission_percent'],
				'commission_fixed'       => $m['commission_fixed'],
				'pays_domestic_shipping' => 'yes' === $m['pays_shipping'],
				'shipping_cost_accepted' => $m['shipping_accepted'] > 0,
				'pickup_country'         => $origin['country'],
				'pickup_town'            => $origin['city'],
				'country'                => $origin['country'],
			);
		}
		$result = Pigee_SP_API::post(
			'store/v2/marketplace/sync',
			array(
				'enabled'        => 'yes' === $mp['enabled'],
				'release_rule'   => $mp['release_rule'],
				'release_days'   => (int) $mp['release_days'],
				'fee_payer'      => $mp['fee_payer'],
				'tax_to'         => $mp['tax_to'],
				'currency'       => get_woocommerce_currency(),
				'owner_country'  => (string) Pigee_SP_Settings::origin()['country'],
				'commission'     => array(
					'percent' => (float) $mp['commission_percent'],
					'fixed'   => (float) $mp['commission_fixed'],
					'basis'   => $mp['commission_basis'],
				),
				'category_rules' => $mp['category_rules'],
				'merchants'      => $merchants,
			)
		);
		if ( $result['ok'] ) {
			$linked = array();
			$about  = array();
			foreach ( isset( $result['data']['merchants'] ) ? (array) $result['data']['merchants'] : array() as $m ) {
				$linked[ (string) $m['external_id'] ] = sanitize_key( $m['status'] );
				$about[ (string) $m['external_id'] ]  = array(
					'payout_rail'    => isset( $m['payout_rail'] ) ? sanitize_key( $m['payout_rail'] ) : '',
					'invite_sent_at' => isset( $m['invite_sent_at'] ) ? sanitize_text_field( $m['invite_sent_at'] ) : '',
					'invite_count'   => isset( $m['invite_count'] ) ? absint( $m['invite_count'] ) : 0,
				);
			}
			Pigee_SP_Settings::update(
				array(
					'marketplace_caps'   => isset( $result['data']['capabilities'] ) ? (array) $result['data']['capabilities'] : array(),
					'marketplace_fee'    => isset( $result['data']['payment_fee'] ) ? (array) $result['data']['payment_fee'] : array(),
					'marketplace_linked' => $linked,
					'marketplace_about'  => $about,
					'marketplace_rail'   => isset( $result['data']['marketplace']['owner_payout_rail'] ) ? sanitize_key( $result['data']['marketplace']['owner_payout_rail'] ) : '',
				)
			);
		}
		return $result;
	}

	/**
	 * Typical delivery prices from a pickup address to a few towns in the same country,
	 * so a merchant sees what "I pay domestic delivery" will cost before agreeing.
	 *
	 * @param array $origin Pickup address.
	 * @return array [ town => lowest price ].
	 */
	public static function preview( array $origin ) {
		$towns   = array(
			'ZA' => array( array( 'Johannesburg', '2000', 'GP' ), array( 'Cape Town', '8001', 'WC' ), array( 'Durban', '4001', 'KZN' ) ),
			'KE' => array( array( 'Nairobi', '00100', '' ), array( 'Mombasa', '80100', '' ) ),
			'NG' => array( array( 'Lagos', '100001', 'LA' ), array( 'Abuja', '900001', 'FC' ) ),
			'GB' => array( array( 'London', 'EC1A 1BB', '' ), array( 'Manchester', 'M1 1AE', '' ), array( 'Glasgow', 'G1 1XQ', '' ) ),
			'US' => array( array( 'New York', '10001', 'NY' ), array( 'Los Angeles', '90001', 'CA' ) ),
		);
		$country = strtoupper( isset( $origin['country'] ) ? (string) $origin['country'] : '' );
		$list    = isset( $towns[ $country ] ) ? $towns[ $country ] : array( array( isset( $origin['city'] ) ? $origin['city'] : '', isset( $origin['postcode'] ) ? $origin['postcode'] : '', isset( $origin['state'] ) ? $origin['state'] : '' ) );
		$box     = (array) Pigee_SP_Settings::get( 'box' );
		$out     = array();
		foreach ( $list as $town ) {
			$result = Pigee_SP_Shipping_Method::quote(
				$origin,
				array(
					'city'     => $town[0],
					'postcode' => $town[1],
					'state'    => $town[2],
					'country'  => $country,
				),
				array( array( 'id' => 0, 'qty' => 1 ) ),
				array(
					array(
						'name'     => __( 'Example parcel', 'pigee-shipping-payments' ),
						'sku'      => '',
						'qty'      => 1,
						'cost'     => 100,
						'currency' => get_woocommerce_currency(),
						'weight'   => isset( $box['weight'] ) ? $box['weight'] : 1,
					),
				)
			);
			$prices = array();
			foreach ( $result['quote'] as $option ) {
				if ( isset( $option['carrier_cost']['cost'] ) && (float) $option['carrier_cost']['cost'] > 0 ) {
					$prices[] = (float) $option['carrier_cost']['cost'];
				}
			}
			if ( $prices ) {
				$out[ $town[0] ] = min( $prices );
			}
		}
		return $out;
	}

	/**
	 * The preview, asked for from the merchant dashboard.
	 */
	public static function ajax_preview() {
		check_ajax_referer( 'pigee_sp_merchant', 'nonce' );
		if ( ! current_user_can( 'pigee_merchant' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'pigee-shipping-payments' ) ), 403 );
		}
		$prices = self::preview( self::origin_of( (string) get_current_user_id() ) );
		$lines  = array();
		foreach ( $prices as $town => $price ) {
			$lines[] = $town . ': ' . wp_strip_all_tags( wc_price( $price ) );
		}
		$text = $lines ? implode( ', ', $lines ) : '';
		$m    = self::merchant( get_current_user_id() );
		update_user_meta( get_current_user_id(), self::META, array_merge( $m, array( 'preview' => $text ) ) );
		wp_send_json_success( array( 'text' => $text ? $text : __( 'No prices could be found for your pickup address. Please check it and try again.', 'pigee-shipping-payments' ), 'found' => (bool) $lines ) );
	}

	/**
	 * Saves the merchant's own delivery settings from the dashboard.
	 */
	public static function save_merchant_form() {
		check_admin_referer( 'pigee_sp_merchant' );
		$user_id = get_current_user_id();
		if ( ! $user_id || ! current_user_can( 'pigee_merchant' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pigee-shipping-payments' ), 403 );
		}
		$m      = self::merchant( $user_id );
		$pickup = array();
		foreach ( array( 'line1', 'line2', 'city', 'state', 'postcode', 'country' ) as $field ) {
			$pickup[ $field ] = isset( $_POST[ 'pickup_' . $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'pickup_' . $field ] ) ) : '';
		}
		$pickup['country'] = strtoupper( substr( $pickup['country'], 0, 2 ) );
		$wants             = ! empty( $_POST['pays_shipping'] );
		$accepts           = ! empty( $_POST['accept_cost'] );
		$moved             = $pickup !== array_merge( array_fill_keys( array_keys( $pickup ), '' ), (array) $m['pickup'] );
		$m['pickup']       = $pickup;
		$m['phone']        = isset( $_POST['pickup_phone'] ) ? preg_replace( '/[^0-9+ ]/', '', sanitize_text_field( wp_unslash( $_POST['pickup_phone'] ) ) ) : $m['phone'];
		$m['consent']      = ! empty( $_POST['consent'] ) ? 'yes' : $m['consent'];
		$m['shipping_cap'] = isset( $_POST['shipping_cap'] ) ? max( 0, (float) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['shipping_cap'] ) ) ) ) : 0;
		$m['shipping_min'] = isset( $_POST['shipping_min'] ) ? max( 0, (float) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['shipping_min'] ) ) ) ) : 0;
		// The offer only starts once typical prices were shown for this address and accepted.
		if ( $moved ) {
			$m['preview']           = '';
			$m['shipping_accepted'] = 0;
		}
		if ( $wants && $accepts && '' !== $m['preview'] ) {
			$m['pays_shipping']     = 'yes';
			$m['shipping_accepted'] = $m['shipping_accepted'] ? $m['shipping_accepted'] : time();
		} elseif ( ! $wants || ! $m['shipping_accepted'] ) {
			$m['pays_shipping'] = 'no';
		}
		update_user_meta( $user_id, self::META, $m );
		self::sync();
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : home_url() );
		exit;
	}

	/**
	 * A statement from Pigee for a period.
	 *
	 * @param string $merchant Merchant id, or '' for everyone (the owner).
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @return array rows, totals.
	 */
	public static function statement( $merchant, $from, $to ) {
		$body = array(
			'from' => $from,
			'to'   => $to,
		);
		if ( '' !== $merchant ) {
			$body['merchant'] = $merchant;
		}
		$result = Pigee_SP_API::post( 'store/v2/marketplace/statement', $body );
		return array(
			'rows'   => $result['ok'] && isset( $result['data']['rows'] ) ? (array) $result['data']['rows'] : array(),
			'totals' => $result['ok'] && isset( $result['data']['totals'] ) ? (array) $result['data']['totals'] : array(),
		);
	}

	/**
	 * The statement as a CSV file: a merchant gets their own rows, the owner gets all.
	 */
	public static function statement_csv() {
		check_admin_referer( 'pigee_sp_statement' );
		$owner = current_user_can( 'manage_woocommerce' );
		if ( ! $owner && ! current_user_can( 'pigee_merchant' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pigee-shipping-payments' ), 403 );
		}
		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : gmdate( 'Y-m-01' );
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : gmdate( 'Y-m-d' );
		$data = self::statement( $owner ? '' : (string) get_current_user_id(), $from, $to );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="pigee-statement-' . sanitize_file_name( $from . '-to-' . $to ) . '.csv"' );
		$columns = array( 'order_id', 'reference', 'party', 'merchant', 'currency', 'items', 'shipping_charged', 'shipping_cost', 'insurance', 'tax', 'marketplace_fee', 'payment_fee', 'net', 'refunded', 'status', 'available_on' );
		$lines   = array( implode( ',', $columns ) );
		foreach ( $data['rows'] as $row ) {
			$cells = array();
			foreach ( $columns as $column ) {
				$value = isset( $row[ $column ] ) ? (string) $row[ $column ] : '';
				// No formulas in a spreadsheet, and quotes doubled.
				$value   = preg_match( '/^[=+\-@]/', $value ) && ! is_numeric( $value ) ? "'" . $value : $value;
				$cells[] = '"' . str_replace( '"', '""', $value ) . '"';
			}
			$lines[] = implode( ',', $cells );
		}
		echo implode( "\n", $lines ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file, cells quoted above.
		exit;
	}

	/**
	 * The merchant dashboard (shortcode and block).
	 *
	 * @return string HTML.
	 */
	public static function dashboard() {
		if ( ! Pigee_SP_Settings::marketplace_on() ) {
			return '';
		}
		if ( ! is_user_logged_in() || ! current_user_can( 'pigee_merchant' ) ) {
			return '<p>' . esc_html__( 'Please sign in with your merchant account to see this page.', 'pigee-shipping-payments' ) . '</p>';
		}
		ob_start();
		include PIGEE_SP_PATH . 'includes/view-merchant-dashboard.php';
		return (string) ob_get_clean();
	}
}
