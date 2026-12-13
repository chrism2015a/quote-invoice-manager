<?php
/**
 * Global helper functions.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'price' ) ) {
	/**
	 * Format a monetary amount.
	 *
	 * Uses WooCommerce price formatting when available (honours currency
	 * symbol, separators and decimals), otherwise falls back to a plain
	 * formatted string so the plugin never fatal-errors without Woo.
	 *
	 * @param float|int|string $amount Amount to format.
	 * @return string
	 */
	function price( $amount ) {
		$amount = (float) $amount;

		if ( function_exists( 'wc_price' ) ) {
			return wc_price( $amount );
		}

		$symbol = function_exists( 'get_woocommerce_currency_symbol' )
			? get_woocommerce_currency_symbol()
			: '£';

		return $symbol . number_format( $amount, 2 );
	}
}