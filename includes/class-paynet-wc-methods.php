<?php
/**
 * Payment methods on the site (ТЗ этап 7б): the merchant setting, the customer's choice and `MoneyType`.
 * Pure functions: no WordPress calls, covered by unit tests.
 *
 * @package Paynet_WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Payment methods.
 */
final class Paynet_WC_Methods {

	/**
	 * "Everything Paynet has enabled for the merchant" (setting value and order meta value).
	 */
	const ALL = 'all';

	/**
	 * Methods in display order: id => `MoneyType` of `POST /api/order` and the icons shown next to the method.
	 * Values confirmed by Paynet developers 23.11.2026; one value per request, case does not matter.
	 * Apple Pay and Google Pay have no value of their own — they are part of `Card`.
	 */
	const METHODS = array(
		'card'        => array(
			'money_type' => 'Card',
			'icons'      => array( 'visa', 'mastercard', 'applepay', 'googlepay' ),
		),
		'paynet'      => array(
			'money_type' => 'Paynet',
			'icons'      => array( 'paynet' ),
		),
		'mia'         => array(
			'money_type' => 'MIA',
			'icons'      => array( 'mia' ),
		),
		'cashinvoice' => array(
			'money_type' => 'CashInvoice',
			'icons'      => array( 'cashinvoice' ),
		),
	);

	/**
	 * Methods chosen in the setting, in display order; [] = "all".
	 *
	 * @param mixed $setting 'all', 'card,mia' or an array of ids.
	 * @return string[]
	 */
	public static function parse( $setting ) {
		$ids = is_array( $setting ) ? $setting : explode( ',', (string) $setting );
		$ids = array_map(
			static function ( $id ) {
				return strtolower( trim( (string) $id ) );
			},
			$ids
		);
		return array_values( array_intersect( array_keys( self::METHODS ), $ids ) );
	}

	/**
	 * Setting value from the form: 'all' or the chosen ids joined by commas.
	 *
	 * @param string $mode 'all' or 'select'.
	 * @param mixed  $ids  Chosen ids.
	 * @return string|null Null when "select" has nothing chosen (invalid).
	 */
	public static function to_setting( $mode, $ids ) {
		if ( 'select' !== $mode ) {
			return self::ALL;
		}
		$ids = self::parse( (array) $ids );
		return $ids ? implode( ',', $ids ) : null;
	}

	/**
	 * Method of an order: 'all' or one id. One method chosen → that method; two or more → the customer's
	 * choice when it is one of them, otherwise the first one (the one pre-selected at checkout).
	 *
	 * @param mixed  $setting Setting.
	 * @param string $posted  Customer's choice ('' if none).
	 * @return string
	 */
	public static function resolve( $setting, $posted ) {
		$ids = self::parse( $setting );
		if ( ! $ids ) {
			return self::ALL;
		}
		$posted = strtolower( trim( (string) $posted ) );
		return in_array( $posted, $ids, true ) ? $posted : $ids[0];
	}

	/**
	 * `MoneyType` for an order method ('All' for 'all', unknown or empty — orders created before stage 7б).
	 *
	 * @param string $method Method.
	 * @return string
	 */
	public static function money_type( $method ) {
		$method = (string) $method;
		return isset( self::METHODS[ $method ] ) ? self::METHODS[ $method ]['money_type'] : 'All';
	}

	/**
	 * Saved cards (`CardLinkHash`) apply only to "all" and "cards".
	 *
	 * @param string $method Method ('' — order created before stage 7б, same as "all").
	 * @return bool
	 */
	public static function allows_cards( $method ) {
		return in_array( (string) $method, array( '', self::ALL, 'card' ), true );
	}

	/**
	 * Icons of a method.
	 *
	 * @param string $method Method id.
	 * @return string[]
	 */
	public static function icons( $method ) {
		return isset( self::METHODS[ $method ] ) ? self::METHODS[ $method ]['icons'] : array();
	}
}
