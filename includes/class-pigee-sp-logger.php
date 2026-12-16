<?php
/**
 * Logging through WooCommerce's logger, only while debug is on, never with personal data or keys.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Debug log.
 */
class Pigee_SP_Logger {

	/**
	 * Fields that never reach the log.
	 *
	 * @var string[]
	 */
	const PRIVATE_KEYS = array( 'first_name', 'last_name', 'name', 'email', 'phone', 'address_line1', 'address_line2', 'line1', 'line2', 'post_code', 'postcode', 'api_key', 'signing_secret', 'latitude', 'longitude', 'success_url', 'cancel_url', 'url' );

	/**
	 * Replaces personal fields and keys, at any depth.
	 *
	 * @param mixed $data Anything.
	 * @return mixed
	 */
	public static function redact( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		foreach ( $data as $key => $value ) {
			if ( in_array( (string) $key, self::PRIVATE_KEYS, true ) ) {
				$data[ $key ] = '[removed]';
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::redact( $value );
			}
		}
		return $data;
	}

	/**
	 * Writes one line when debug is on.
	 *
	 * @param string $message What happened.
	 * @param array  $context Extra data (redacted).
	 * @param string $level   Log level.
	 */
	public static function log( $message, array $context = array(), $level = 'debug' ) {
		if ( 'yes' !== Pigee_SP_Settings::get( 'debug' ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$line = $message . ( $context ? ' ' . wp_json_encode( self::redact( $context ) ) : '' );
		wc_get_logger()->log( $level, $line, array( 'source' => 'pigee-shipping-payments' ) );
	}
}
