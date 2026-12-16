<?php
/**
 * Talks to the Pigee API (api.pigeepost.com) with the store's key.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * API client.
 */
class Pigee_SP_API {

	const LIVE    = 'https://api.pigeepost.com/api/v1/';
	const STAGING = 'https://stagingapi.pigeepost.com/api/v1/';

	/**
	 * Sends one request.
	 *
	 * @param string $path    For example "store/order/create".
	 * @param array  $body    JSON body.
	 * @param int    $timeout Seconds.
	 * @return array ok (bool), code (int), data (array), message (string).
	 */
	public static function post( $path, array $body = array(), $timeout = 20 ) {
		$key = (string) Pigee_SP_Settings::get( 'api_key' );
		if ( '' === $key ) {
			return array(
				'ok'      => false,
				'code'    => 0,
				'data'    => array(),
				'message' => __( 'No Pigee API key has been saved.', 'pigee-shipping-payments' ),
			);
		}
		$base     = 'staging' === Pigee_SP_Settings::get( 'mode' ) ? self::STAGING : self::LIVE;
		$response = wp_remote_post(
			$base . ltrim( $path, '/' ),
			array(
				'timeout' => $timeout,
				'headers' => array(
					'Content-Type'           => 'application/json',
					'Accept'                 => 'application/json',
					'X-STORE-CONNECT-KEY'    => $key,
					'X-Pigee-Plugin-Version' => PIGEE_SP_VERSION,
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			Pigee_SP_Logger::log( 'Request failed: ' . $path, array( 'error' => $response->get_error_message() ), 'error' );
			return array(
				'ok'      => false,
				'code'    => 0,
				'data'    => array(),
				'message' => $response->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();
		// A 200 that says status false is a refusal, not a success.
		$ok = $code >= 200 && $code < 300 && ( ! array_key_exists( 'status', $data ) || ! empty( $data['status'] ) );
		Pigee_SP_Logger::log(
			'Request ' . $path . ' answered ' . $code,
			array(
				'sent'     => $body,
				'received' => $data,
			)
		);
		return array(
			'ok'      => $ok,
			'code'    => $code,
			'data'    => $data,
			'message' => isset( $data['message'] ) ? (string) $data['message'] : '',
		);
	}

	/**
	 * The connection: is the key good, and what does the server offer this store?
	 * Asked at most every ten minutes (two after a failure), never on each page.
	 *
	 * @param bool $fresh Ask again now.
	 * @return array ok, message, capabilities.
	 */
	public static function connection( $fresh = false ) {
		$cached = $fresh ? false : get_transient( 'pigee_sp_connection' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$result = self::post( 'store/v2/handshake', array(), 10 );
		$state  = array(
			'ok'           => $result['ok'],
			'message'      => $result['message'],
			'capabilities' => array(),
		);
		if ( $result['ok'] ) {
			$state['capabilities'] = isset( $result['data']['capabilities'] ) ? (array) $result['data']['capabilities'] : array();
			if ( ! empty( $result['data']['signing_secret'] ) ) {
				Pigee_SP_Settings::update( array( 'signing_secret' => sanitize_text_field( $result['data']['signing_secret'] ) ) );
			}
		} elseif ( 404 === $result['code'] ) {
			// A server that does not know the 2.0 routes yet: fall back to the 1.x key check.
			$old           = self::post(
				'store/valid',
				array(
					'store_type' => 1,
					'api_key'    => (string) Pigee_SP_Settings::get( 'api_key' ),
				),
				10
			);
			$state['ok']      = $old['ok'];
			$state['message'] = $old['message'];
		}
		set_transient( 'pigee_sp_connection', $state, $state['ok'] ? 10 * MINUTE_IN_SECONDS : 2 * MINUTE_IN_SECONDS );
		return $state;
	}

	/**
	 * One thing the server says it offers this store.
	 *
	 * @param string $name Capability name.
	 * @return bool
	 */
	public static function can( $name ) {
		$connection = self::connection();
		return ! empty( $connection['ok'] ) && ! empty( $connection['capabilities'][ $name ] );
	}
}
