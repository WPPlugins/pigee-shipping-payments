<?php
/**
 * Turns basket lines into one parcel: weight in kilograms, size in centimetres.
 * No WordPress functions here, so it can be tested on its own.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parcel maths.
 */
class Pigee_SP_Packer {

	/**
	 * To centimetres.
	 *
	 * @param float  $value Value.
	 * @param string $unit  mm, cm, m, in or yd.
	 * @return float
	 */
	public static function to_cm( $value, $unit ) {
		$factors = array(
			'mm' => 0.1,
			'cm' => 1,
			'm'  => 100,
			'in' => 2.54,
			'yd' => 91.44,
		);
		$unit    = strtolower( (string) $unit );
		return (float) $value * ( isset( $factors[ $unit ] ) ? $factors[ $unit ] : 1 );
	}

	/**
	 * To kilograms.
	 *
	 * @param float  $value Value.
	 * @param string $unit  g, kg, oz or lbs.
	 * @return float
	 */
	public static function to_kg( $value, $unit ) {
		$factors = array(
			'g'   => 0.001,
			'kg'  => 1,
			'oz'  => 0.0283495,
			'lbs' => 0.453592,
			'lb'  => 0.453592,
		);
		$unit    = strtolower( (string) $unit );
		return (float) $value * ( isset( $factors[ $unit ] ) ? $factors[ $unit ] : 1 );
	}

	/**
	 * Packs lines into one parcel.
	 *
	 * A line with no weight or no size uses the shop's default box for that line, instead of
	 * the parcel being priced as if it weighed nothing. The parcel is never smaller than its
	 * largest item, and never smaller than the default box when everything fits inside it.
	 *
	 * @param array  $lines       Each: id, qty, weight, length, width, height (shop units).
	 * @param array  $box         Default box: length, width, height (cm), weight (kg).
	 * @param string $weight_unit Shop weight unit.
	 * @param string $size_unit   Shop size unit.
	 * @return array weight (kg), length, width, height (cm), missing (ids with no weight or size).
	 */
	public static function pack( array $lines, array $box, $weight_unit = 'kg', $size_unit = 'cm' ) {
		$box     = array(
			'length' => max( 1, (float) ( isset( $box['length'] ) ? $box['length'] : 30 ) ),
			'width'  => max( 1, (float) ( isset( $box['width'] ) ? $box['width'] : 20 ) ),
			'height' => max( 1, (float) ( isset( $box['height'] ) ? $box['height'] : 15 ) ),
			'weight' => max( 0.05, (float) ( isset( $box['weight'] ) ? $box['weight'] : 1 ) ),
		);
		$weight  = 0.0;
		$volume  = 0.0;
		$longest = array( 0.0, 0.0, 0.0 );
		$missing = array();
		foreach ( $lines as $line ) {
			$qty  = max( 1, (int) ( isset( $line['qty'] ) ? $line['qty'] : 1 ) );
			$kg   = self::to_kg( isset( $line['weight'] ) ? $line['weight'] : 0, $weight_unit );
			$dims = array(
				self::to_cm( isset( $line['length'] ) ? $line['length'] : 0, $size_unit ),
				self::to_cm( isset( $line['width'] ) ? $line['width'] : 0, $size_unit ),
				self::to_cm( isset( $line['height'] ) ? $line['height'] : 0, $size_unit ),
			);
			$sized = $dims[0] > 0 && $dims[1] > 0 && $dims[2] > 0;
			if ( $kg <= 0 || ! $sized ) {
				$missing[] = isset( $line['id'] ) ? $line['id'] : 0;
			}
			if ( ! $sized ) {
				$dims = array( $box['length'], $box['width'], $box['height'] );
			}
			rsort( $dims );
			$weight += ( $kg > 0 ? $kg : $box['weight'] ) * $qty;
			$volume += $dims[0] * $dims[1] * $dims[2] * ( $sized ? $qty : 1 );
			foreach ( $dims as $i => $side ) {
				$longest[ $i ] = max( $longest[ $i ], $side );
			}
		}
		$box_sides = array( $box['length'], $box['width'], $box['height'] );
		rsort( $box_sides );
		$fits = $volume <= $box['length'] * $box['width'] * $box['height'] && $longest[0] <= $box_sides[0] && $longest[1] <= $box_sides[1] && $longest[2] <= $box_sides[2];
		if ( $fits || ! $lines ) {
			$sides = $box_sides;
		} else {
			// Keep the largest item's two longest sides and stack the rest along the third.
			$base  = max( 1, $longest[0] * $longest[1] );
			$sides = array( $longest[0], $longest[1], max( $longest[2], $volume / $base ) );
			rsort( $sides );
		}
		return array(
			'weight'  => round( max( 0.05, $weight ), 2 ),
			'length'  => round( $sides[0], 1 ),
			'width'   => round( $sides[1], 1 ),
			'height'  => round( $sides[2], 1 ),
			'missing' => array_values( array_unique( $missing ) ),
		);
	}
}
