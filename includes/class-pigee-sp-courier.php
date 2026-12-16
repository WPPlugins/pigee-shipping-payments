<?php
/**
 * Local couriers: "deliver with my own Pigee Courier", courier rates at checkout, telling Pigee
 * which courier the shopper chose, labels, and resending a merchant's invite.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local courier settings and actions.
 */
class Pigee_SP_Courier {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_pigee_sp_label', array( __CLASS__, 'label_download' ) );
		add_action( 'admin_post_pigee_sp_invite', array( __CLASS__, 'invite_resend' ) );
	}

	/**
	 * The three ways to use local couriers, in the words shown on the setup page.
	 *
	 * @return array
	 */
	public static function modes() {
		return array(
			'own_where_covered' => __( 'My own courier where it covers the address, the Pigee network elsewhere', 'pigee-shipping-payments' ),
			'own_first'         => __( 'My own courier first, then the cheapest', 'pigee-shipping-payments' ),
			'network_only'      => __( 'Pigee network only', 'pigee-shipping-payments' ),
		);
	}

	/**
	 * The shop's local courier settings as Pigee holds them, or null when Pigee cannot say.
	 *
	 * @param bool $fresh Ask Pigee again.
	 * @return array|null local_courier_quotes, mode, own_courier (null or business_name ...).
	 */
	public static function settings( $fresh = false ) {
		$cached = get_transient( 'pigee_sp_own_courier' );
		if ( ! $fresh && is_array( $cached ) ) {
			return isset( $cached['mode'] ) ? $cached : null;
		}
		if ( '' === (string) Pigee_SP_Settings::get( 'api_key' ) ) {
			return null;
		}
		$result   = Pigee_SP_API::post( 'store/v2/marketplace/own-courier', array(), 15 );
		$settings = $result['ok'] && isset( $result['data']['settings'] ) ? (array) $result['data']['settings'] : array();
		// An empty answer is remembered for a short while too, so the setup page stays quick.
		set_transient( 'pigee_sp_own_courier', $settings, $settings ? 10 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS );
		return $settings ? $settings : null;
	}

	/**
	 * Saves what changed on the setup page. Prices already fetched are forgotten, so the next
	 * shopper sees prices for the new choice.
	 *
	 * @param array $in local_courier_quotes, mode, courier_code, remove_own_courier.
	 * @return string Empty when saved, or Pigee's reason in plain words.
	 */
	public static function save( array $in ) {
		$now  = self::settings();
		$body = array();
		if ( isset( $in['mode'] ) && isset( self::modes()[ $in['mode'] ] ) && ( ! $now || $now['mode'] !== $in['mode'] ) ) {
			$body['mode'] = $in['mode'];
		}
		if ( isset( $in['local_courier_quotes'] ) && ( ! $now || (bool) $now['local_courier_quotes'] !== (bool) $in['local_courier_quotes'] ) ) {
			$body['local_courier_quotes'] = (bool) $in['local_courier_quotes'];
		}
		if ( ! empty( $in['remove_own_courier'] ) ) {
			$body['remove_own_courier'] = true;
		} elseif ( ! empty( $in['courier_code'] ) ) {
			$body['courier_code'] = (string) $in['courier_code'];
		}
		if ( ! $body ) {
			return '';
		}
		$result = Pigee_SP_API::post( 'store/v2/marketplace/own-courier/save', $body, 20 );
		if ( ! $result['ok'] || empty( $result['data']['settings'] ) ) {
			return $result['message'] ? (string) $result['message'] : __( 'Pigee could not save your courier choice. Please try again.', 'pigee-shipping-payments' );
		}
		set_transient( 'pigee_sp_own_courier', (array) $result['data']['settings'], 10 * MINUTE_IN_SECONDS );
		Pigee_SP_Settings::update( array( 'quote_salt' => (string) time() ) );
		// Shoppers' remembered delivery prices are dropped too.
		WC_Cache_Helper::get_transient_version( 'shipping', true );
		return '';
	}

	/**
	 * Is this delivery line a local courier (not a carrier)?
	 *
	 * @param WC_Order_Item_Shipping $rate Delivery line.
	 * @return bool
	 */
	public static function is_courier( $rate ) {
		return '' !== (string) $rate->get_meta( 'quote_option_id' );
	}

	/**
	 * The label and details of a local courier price, for the list of delivery options.
	 *
	 * @param array $option One price from Pigee.
	 * @return array label, business, eta, source.
	 */
	public static function describe( array $option ) {
		$business = isset( $option['carrier_display_name'] ) ? (string) $option['carrier_display_name'] : '';
		$eta      = isset( $option['courier_network']['eta_text'] ) ? (string) $option['courier_network']['eta_text'] : '';
		$source   = isset( $option['source'] ) ? sanitize_key( $option['source'] ) : 'pigee_network';
		$name     = $business ? $business : __( 'Local courier', 'pigee-shipping-payments' );
		return array(
			/* translators: 1: courier business name, 2: when it arrives, for example "about 45 minutes" */
			'label'    => $eta ? sprintf( __( '%1$s (local courier, %2$s)', 'pigee-shipping-payments' ), $name, $eta ) : sprintf( /* translators: %s: courier business name */ __( '%s (local courier)', 'pigee-shipping-payments' ), $name ),
			'business' => $business,
			'eta'      => $eta,
			'source'   => $source,
		);
	}

	/**
	 * Tells Pigee which local courier the shopper chose for a Pigee order. The courier itself
	 * hears nothing until the order is paid: Pigee books it then.
	 *
	 * @param WC_Order               $order    Order.
	 * @param WC_Order_Item_Shipping $rate     The chosen delivery line.
	 * @param int                    $pigee_id The Pigee order.
	 * @return true|WP_Error
	 */
	public static function choose( $order, $rate, $pigee_id ) {
		$merchant = (string) $rate->get_meta( 'pigee_merchant' );
		$origin   = $merchant ? Pigee_SP_Marketplace::origin_of( $merchant ) : Pigee_SP_Settings::origin();
		$user     = $merchant ? get_userdata( (int) $merchant ) : null;
		$result   = Pigee_SP_API::post(
			'store/v2/marketplace/courier/choose',
			array(
				'pigee_order_id'  => absint( $pigee_id ),
				'quote_option_id' => (string) $rate->get_meta( 'carrier_request_id' ),
				'contacts'        => array(
					'pickup'  => array(
						'name'          => $user ? $user->display_name : get_bloginfo( 'name' ),
						'phone'         => self::pickup_phone( $merchant ),
						'address_line1' => isset( $origin['line1'] ) ? (string) $origin['line1'] : '',
						'address_line2' => isset( $origin['line2'] ) ? (string) $origin['line2'] : '',
					),
					'dropoff' => array(
						'name'          => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
						'phone'         => $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone(),
						'address_line1' => $order->get_shipping_address_1(),
						'address_line2' => $order->get_shipping_address_2(),
					),
					'notes'   => (string) $order->get_customer_note(),
				),
			),
			20
		);
		if ( ! $result['ok'] || empty( $result['data']['booking'] ) ) {
			return new WP_Error( 'pigee_courier', $result['message'] ? (string) $result['message'] : __( 'That courier price has run out. Please choose your delivery option again.', 'pigee-shipping-payments' ) );
		}
		$rate->update_meta_data( 'pigee_courier_booking', sanitize_key( $result['data']['booking']['status'] ) );
		$rate->save();
		return true;
	}

	/**
	 * The phone number a courier rings at the pickup: the merchant's own when they gave one,
	 * else the shop's (setup page, else the shop administrator's).
	 *
	 * @param string $merchant Merchant id, or '' for the shop.
	 * @return string
	 */
	public static function pickup_phone( $merchant = '' ) {
		if ( '' !== (string) $merchant ) {
			$m     = Pigee_SP_Marketplace::merchant( (int) $merchant );
			$phone = ! empty( $m['phone'] ) ? (string) $m['phone'] : (string) get_user_meta( (int) $merchant, 'billing_phone', true );
			if ( '' !== $phone ) {
				return $phone;
			}
		}
		$phone = (string) Pigee_SP_Settings::get( 'pickup_phone', '' );
		if ( '' !== $phone ) {
			return $phone;
		}
		$phone = (string) get_option( 'woocommerce_store_phone', '' );
		if ( '' === $phone ) {
			$admin = get_user_by( 'email', (string) get_option( 'admin_email' ) );
			$phone = $admin ? (string) get_user_meta( $admin->ID, 'billing_phone', true ) : '';
		}
		return $phone;
	}

	/**
	 * Where a local courier booking has got to, in plain words.
	 *
	 * @param string $status Pigee's status.
	 * @return string
	 */
	public static function state_label( $status ) {
		$labels = array(
			'awaiting_payment' => __( 'waiting for the shopper to pay (the courier has not been told yet)', 'pigee-shipping-payments' ),
			'booking'          => __( 'being offered to the courier', 'pigee-shipping-payments' ),
			'booked'           => __( 'booked with the courier', 'pigee-shipping-payments' ),
			'failed'           => __( 'no courier took it: Pigee support has been told', 'pigee-shipping-payments' ),
			'cancelled'        => __( 'cancelled', 'pigee-shipping-payments' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	/**
	 * The local courier bookings of an order, for the order screen. Asked from Pigee at most
	 * every two minutes per order.
	 *
	 * @param WC_Order $order Order.
	 * @return string HTML ('' when no delivery line is a local courier).
	 */
	public static function booking_html( $order ) {
		$basket = (array) $order->get_meta( '_pigee_basket' );
		$html   = '';
		foreach ( $order->get_shipping_methods() as $rate ) {
			if ( ! self::is_courier( $rate ) ) {
				continue;
			}
			$pigee_id = absint( $order->get_meta( '_pigee_order_id' ) );
			foreach ( ! empty( $basket['orders'] ) ? (array) $basket['orders'] : array() as $row ) {
				if ( (string) $row['merchant'] === (string) $rate->get_meta( 'pigee_merchant' ) ) {
					$pigee_id = absint( $row['pigee_order_id'] );
				}
			}
			if ( ! $pigee_id ) {
				continue;
			}
			$booking = get_transient( 'pigee_sp_cb_' . $pigee_id );
			if ( ! is_array( $booking ) ) {
				$result  = Pigee_SP_API::post( 'store/v2/marketplace/courier/status', array( 'pigee_order_id' => $pigee_id ), 10 );
				$booking = $result['ok'] && isset( $result['data']['booking'] ) ? (array) $result['data']['booking'] : array();
				set_transient( 'pigee_sp_cb_' . $pigee_id, $booking, 2 * MINUTE_IN_SECONDS );
			}
			$name   = ! empty( $booking['business_name'] ) ? (string) $booking['business_name'] : (string) $rate->get_meta( 'pigee_carrier' );
			$status = ! empty( $booking['status'] ) ? sanitize_key( $booking['status'] ) : sanitize_key( (string) $rate->get_meta( 'pigee_courier_booking' ) );
			/* translators: 1: courier business name, 2: where the booking has got to */
			$html .= esc_html( sprintf( __( 'Local courier %1$s: %2$s', 'pigee-shipping-payments' ), $name, self::state_label( $status ) ) );
			if ( ! empty( $booking['job_ref'] ) ) {
				/* translators: %s: the courier job reference */
				$html .= ' ' . esc_html( sprintf( __( '(job %s)', 'pigee-shipping-payments' ), $booking['job_ref'] ) );
			}
			$html .= '<br>';
		}
		return $html;
	}

	/**
	 * The label links of an order (one per merchant for a basket).
	 *
	 * @param WC_Order $order Order.
	 * @return array Rows: pigee_order_id, merchant, label_url, tracking_number, ready, message.
	 */
	public static function labels( $order ) {
		$result = Pigee_SP_API::post( 'store/v2/marketplace/order/label', array( 'order_id' => (string) $order->get_id() ), 20 );
		return $result['ok'] && isset( $result['data']['labels'] ) ? (array) $result['data']['labels'] : array();
	}

	/**
	 * The "Download label" buttons on the order screen: one, or one per merchant for a basket.
	 *
	 * @param WC_Order $order Order.
	 * @return string HTML.
	 */
	public static function label_buttons( $order ) {
		$basket = (array) $order->get_meta( '_pigee_basket' );
		$rows   = ! empty( $basket['orders'] ) ? (array) $basket['orders'] : array(
			array(
				'pigee_order_id' => absint( $order->get_meta( '_pigee_order_id' ) ),
				'merchant'       => '',
			),
		);
		$html   = '';
		foreach ( $rows as $row ) {
			$user = ! empty( $row['merchant'] ) ? get_userdata( (int) $row['merchant'] ) : null;
			$url  = wp_nonce_url( admin_url( 'admin-post.php?action=pigee_sp_label&order=' . $order->get_id() . '&pigee=' . absint( $row['pigee_order_id'] ) ), 'pigee_sp_label_' . $order->get_id() );
			/* translators: %s: merchant name */
			$text  = $user ? sprintf( __( 'Download label: %s', 'pigee-shipping-payments' ), $user->display_name ) : __( 'Download label', 'pigee-shipping-payments' );
			$html .= '<a class="button pigee-sp-label" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . '</a> ';
		}
		return $html;
	}

	/**
	 * Opens the label of one Pigee order, or says why it is not ready.
	 */
	public static function label_download() {
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pigee-shipping-payments' ), 403 );
		}
		check_admin_referer( 'pigee_sp_label_' . $order_id );
		$order = wc_get_order( $order_id );
		$want  = isset( $_GET['pigee'] ) ? absint( $_GET['pigee'] ) : 0;
		$found = null;
		foreach ( $order ? self::labels( $order ) : array() as $row ) {
			if ( ! $want || absint( $row['pigee_order_id'] ) === $want ) {
				$found = $row;
				break;
			}
		}
		$url = $found && ! empty( $found['ready'] ) && ! empty( $found['label_url'] ) ? esc_url_raw( (string) $found['label_url'], array( 'https' ) ) : '';
		if ( '' === $url ) {
			wp_die( esc_html( $found && ! empty( $found['message'] ) ? (string) $found['message'] : __( 'The label is not ready yet. Labels are made once the order is paid and booked. Please try again shortly.', 'pigee-shipping-payments' ) ), esc_html__( 'Label', 'pigee-shipping-payments' ), array( 'back_link' => true ) );
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Sends a merchant's invite to Pigee again.
	 */
	public static function invite_resend() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pigee-shipping-payments' ), 403 );
		}
		$merchant = isset( $_GET['merchant'] ) ? absint( $_GET['merchant'] ) : 0;
		check_admin_referer( 'pigee_sp_invite_' . $merchant );
		$result  = Pigee_SP_API::post( 'store/v2/marketplace/merchant/invite/resend', array( 'external_id' => (string) $merchant ), 20 );
		$message = ! empty( $result['data']['message'] ) ? (string) $result['data']['message'] : (string) $result['message'];
		if ( $result['ok'] ) {
			Pigee_SP_Marketplace::sync();
			$message = $message ? $message : __( 'The invite was sent again.', 'pigee-shipping-payments' );
		} elseif ( '' === $message ) {
			$message = __( 'The invite could not be sent. Please try again later.', 'pigee-shipping-payments' );
		}
		set_transient( 'pigee_sp_notice_' . get_current_user_id(), array( $result['ok'] ? 'success' : 'error', $message ), MINUTE_IN_SECONDS );
		wp_safe_redirect( Pigee_SP_Admin::url() );
		exit;
	}

	/**
	 * A payout rail in plain words.
	 *
	 * @param string $rail scripay, stripe, manual or empty.
	 * @return string
	 */
	public static function rail_label( $rail ) {
		$labels = array(
			'scripay' => __( 'Mobile money or bank (ScriPay)', 'pigee-shipping-payments' ),
			'stripe'  => __( 'Bank account (Stripe)', 'pigee-shipping-payments' ),
			'manual'  => __( 'Paid by Pigee by hand', 'pigee-shipping-payments' ),
		);
		return isset( $labels[ $rail ] ) ? $labels[ $rail ] : '';
	}
}
