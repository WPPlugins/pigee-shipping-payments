<?php
/**
 * The ways to pay through Pigee, by name: M-Pesa or mobile money where Pigee can collect it,
 * then card. Pigee decides which are offered for the shopper's country and currency.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Named payment methods and the mobile money flow.
 */
class Pigee_SP_Pay_Methods {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'waiting_panel' ), 4 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'scripts' ) );
	}

	/**
	 * Registers the script that waits for a mobile money payment.
	 */
	public static function scripts() {
		wp_register_script( 'pigee-sp-mobile-money', PIGEE_SP_URL . 'assets/js/mobile-money.js', array(), PIGEE_SP_VERSION, true );
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! has_block( 'woocommerce/checkout' ) ) {
			wp_enqueue_script( 'pigee-sp-checkout', PIGEE_SP_URL . 'assets/js/checkout.js', array( 'jquery' ), PIGEE_SP_VERSION, true );
		}
	}

	/**
	 * Card only: what is offered when Pigee names nothing else.
	 *
	 * @return array
	 */
	public static function card_only() {
		return array(
			array(
				'id'          => 'card',
				'kind'        => 'card',
				'label'       => __( 'Card', 'pigee-shipping-payments' ),
				'needs_phone' => false,
				'networks'    => array(),
			),
		);
	}

	/**
	 * The methods for a country and currency, in the order to show them (card last).
	 *
	 * @param string $country  Two-letter country of the shopper.
	 * @param string $currency Currency of the order (the shop's when empty).
	 * @return array Rows: id, kind, label, needs_phone, networks.
	 */
	public static function methods( $country, $currency = '' ) {
		$country  = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) $country ), 0, 2 ) );
		$currency = strtoupper( $currency ? $currency : get_woocommerce_currency() );
		if ( '' === $country || '' === (string) Pigee_SP_Settings::get( 'api_key' ) ) {
			return self::card_only();
		}
		$key    = 'pigee_sp_pm_' . $country . '_' . $currency;
		$cached = get_transient( $key );
		if ( is_array( $cached ) && $cached ) {
			return $cached;
		}
		$result = Pigee_SP_API::post(
			'store/v2/marketplace/payment-methods',
			array(
				'currency' => $currency,
				'country'  => $country,
			),
			10
		);
		$out    = array();
		foreach ( $result['ok'] && isset( $result['data']['methods'] ) ? (array) $result['data']['methods'] : array() as $m ) {
			$kind = isset( $m['kind'] ) && 'mobile_money' === $m['kind'] ? 'mobile_money' : 'card';
			if ( empty( $m['id'] ) || empty( $m['label'] ) ) {
				continue;
			}
			$out[] = array(
				'id'          => sanitize_key( $m['id'] ),
				'kind'        => $kind,
				'label'       => sanitize_text_field( $m['label'] ),
				'needs_phone' => 'mobile_money' === $kind,
				'networks'    => isset( $m['networks'] ) ? array_map( 'sanitize_text_field', (array) $m['networks'] ) : array(),
			);
		}
		if ( ! in_array( 'card', wp_list_pluck( $out, 'kind' ), true ) ) {
			$out = array_merge( $out, self::card_only() );
		}
		set_transient( $key, $out, $result['ok'] ? 10 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * The shopper's country at checkout: where the bill goes, else where the parcel goes.
	 *
	 * @return string
	 */
	public static function shopper_country() {
		$customer = WC()->customer;
		if ( ! $customer ) {
			return '';
		}
		return $customer->get_billing_country() ? $customer->get_billing_country() : $customer->get_shipping_country();
	}

	/**
	 * One method of a list, by id.
	 *
	 * @param array  $methods Methods.
	 * @param string $id      Id.
	 * @return array|null
	 */
	public static function find( array $methods, $id ) {
		foreach ( $methods as $m ) {
			if ( $m['id'] === $id ) {
				return $m;
			}
		}
		return null;
	}

	/**
	 * Which Pigee order (or basket) a shop order is paid as.
	 *
	 * @param WC_Order $order Order.
	 * @return array Request fields.
	 */
	private static function target( $order ) {
		if ( $order->get_meta( '_pigee_basket' ) ) {
			return array( 'basket_order_id' => (string) $order->get_id() );
		}
		return array( 'pigee_order_id' => absint( $order->get_meta( '_pigee_order_id' ) ) );
	}

	/**
	 * Sends the payment request to the shopper's phone.
	 *
	 * @param WC_Order $order  Order (already made at Pigee).
	 * @param string   $method mpesa or mobile_money.
	 * @param string   $phone  The shopper's mobile money number.
	 * @return array|WP_Error Pigee's "payment" answer.
	 */
	public static function start( $order, $method, $phone ) {
		$result = Pigee_SP_API::post(
			'store/v2/marketplace/mobile-money/start',
			self::target( $order ) + array(
				'phone'  => $phone,
				'method' => $method,
			),
			30
		);
		if ( ! $result['ok'] || empty( $result['data']['payment'] ) ) {
			return new WP_Error( 'pigee_mobile_money', $result['message'] ? (string) $result['message'] : __( 'We could not send the payment request to that phone. Please check the number, or pay by card.', 'pigee-shipping-payments' ) );
		}
		$payment = (array) $result['data']['payment'];
		$order->update_meta_data(
			'_pigee_mm',
			array(
				'method' => sanitize_key( $method ),
				'phone'  => isset( $payment['phone'] ) ? sanitize_text_field( $payment['phone'] ) : '',
				'at'     => time(),
			)
		);
		$order->save();
		return $payment;
	}

	/**
	 * Where a mobile money payment has got to.
	 *
	 * @param WC_Order $order Order.
	 * @return array status (none|pending|paid|failed|needs_review), paid, message.
	 */
	public static function status( $order ) {
		$result  = Pigee_SP_API::post( 'store/v2/marketplace/mobile-money/status', self::target( $order ), 15 );
		$payment = $result['ok'] && isset( $result['data']['payment'] ) ? (array) $result['data']['payment'] : array();
		return array(
			'status'  => isset( $payment['status'] ) ? sanitize_key( $payment['status'] ) : 'pending',
			'paid'    => ! empty( $payment['paid'] ),
			'message' => isset( $payment['message'] ) ? sanitize_text_field( $payment['message'] ) : '',
		);
	}

	/**
	 * Routes: the methods for a country (for the Checkout block) and the wait for a payment.
	 */
	public static function routes() {
		register_rest_route(
			'pigee-sp/v1',
			'/methods',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function ( $request ) {
					return rest_ensure_response( array( 'methods' => self::methods( (string) $request->get_param( 'country' ) ) ) );
				},
				'args'                => array(
					'country' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			'pigee-sp/v1',
			'/mobile-money',
			array(
				'methods'             => 'POST',
				// The order key is the shopper's proof that the order is theirs.
				'permission_callback' => static function ( $request ) {
					$order = wc_get_order( absint( $request->get_param( 'order' ) ) );
					return $order && hash_equals( $order->get_order_key(), (string) $request->get_param( 'key' ) );
				},
				'callback'            => array( __CLASS__, 'poll' ),
			)
		);
	}

	/**
	 * One check on a waiting mobile money payment. Marks the order paid only when Pigee
	 * confirms it to the shop (Pigee_SP_Orders::confirm), never on the phone's word.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function poll( $request ) {
		$order = wc_get_order( absint( $request->get_param( 'order' ) ) );
		if ( $order->is_paid() ) {
			return rest_ensure_response( array( 'status' => 'paid' ) );
		}
		$state = self::status( $order );
		if ( $state['paid'] ) {
			$state['status'] = Pigee_SP_Orders::confirm( $order ) ? 'paid' : 'pending';
		}
		return rest_ensure_response(
			array(
				'status'  => $state['status'],
				'message' => $state['message'],
			)
		);
	}

	/**
	 * "Check your phone" on the order received page, while a mobile money payment is waited for.
	 *
	 * @param int $order_id Order.
	 */
	public static function waiting_panel( $order_id ) {
		$order = wc_get_order( $order_id );
		$mm    = $order ? (array) $order->get_meta( '_pigee_mm' ) : array();
		if ( ! $order || empty( $mm['method'] ) || $order->is_paid() || Pigee_SP_Orders::GATEWAY !== $order->get_payment_method() ) {
			return;
		}
		if ( ! wp_script_is( 'pigee-sp-mobile-money', 'registered' ) ) {
			self::scripts();
		}
		wp_enqueue_script( 'pigee-sp-mobile-money' );
		wp_localize_script(
			'pigee-sp-mobile-money',
			'pigeeSpMobileMoney',
			array(
				'url'    => esc_url_raw( rest_url( 'pigee-sp/v1/mobile-money' ) ),
				'order'  => $order->get_id(),
				'key'    => $order->get_order_key(),
				'failed' => __( 'The payment did not go through.', 'pigee-shipping-payments' ),
				'review' => __( 'We are checking this payment. You do not need to pay again; we will email you.', 'pigee-shipping-payments' ),
			)
		);
		echo '<div id="pigee-sp-mm" class="woocommerce-info" role="status" aria-live="polite"><p><strong>' . esc_html__( 'Check your phone', 'pigee-shipping-payments' ) . '</strong><br>';
		/* translators: 1: amount with currency, 2: the phone the request was sent to, for example "M-Pesa ••5678" */
		echo esc_html( sprintf( __( 'We sent a request for %1$s to %2$s. Enter your PIN on your phone to pay. This page updates by itself when the payment arrives.', 'pigee-shipping-payments' ), wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ! empty( $mm['phone'] ) ? $mm['phone'] : __( 'your phone', 'pigee-shipping-payments' ) ) );
		echo '</p><p class="pigee-sp-mm-state"></p><p><a class="button" href="' . esc_url( $order->get_checkout_payment_url() ) . '">' . esc_html__( 'Send it again, or pay another way', 'pigee-shipping-payments' ) . '</a></p></div>';
	}
}
