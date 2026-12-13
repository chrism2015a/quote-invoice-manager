<?php
/**
 * Plugin settings storage.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings bag with sane defaults.
 */
class QIM_Settings {

	const OPTION = 'qim_settings';

	/** @var array Cached settings. */
	private $settings;

	public function __construct() {
		$this->settings = wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'quote_prefix'      => 'QTE-',
			'quote_next_number' => 1,
			'invoice_prefix'    => 'INV-',
			'invoice_next_num'  => 1,
			'quote_valid_days'  => 30,
			'tax_rate'          => 0,
			'quote_slug'        => 'quotes',
			'invoice_slug'      => 'invoices',
			'currency'          => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : get_option( 'currency_code', '' ),
			'business_name'     => get_bloginfo( 'name' ),
			'business_address'  => '',
			'business_email'    => get_option( 'admin_email' ),
			'business_phone'    => '',
			'business_tax_id'   => '',
			'terms'             => __( 'Payment is due within the number of days shown on the invoice.', 'quote-invoice-manager' ),
			'notes'             => '',
			'emails'            => array(
				'quote_created'  => 1,
				'quote_approved' => 1,
				'invoice_paid'   => 1,
			),
		);
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback when unset.
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		return isset( $this->settings[ $key ] ) ? $this->settings[ $key ] : $default;
	}

	/**
	 * Get all settings.
	 *
	 * @return array
	 */
	public function all() {
		return $this->settings;
	}

	/**
	 * Persist settings.
	 *
	 * @param array $new Settings map to merge.
	 */
	public function update( array $new ) {
		$this->settings = wp_parse_args( $new, $this->settings );
		update_option( self::OPTION, $this->settings );
	}

	/**
	 * Reserve and return the next quote number (zero-padded to 4).
	 *
	 * @return string Full number, e.g. QTE-0001.
	 */
	public function next_quote_number() {
		$n   = (int) $this->settings['quote_next_number'];
		$num = $this->settings['quote_prefix'] . str_pad( $n, 4, '0', STR_PAD_LEFT );
		$this->update( array( 'quote_next_number' => $n + 1 ) );
		return $num;
	}

	/**
	 * Reserve and return the next invoice number (zero-padded to 4).
	 *
	 * @return string Full number, e.g. INV-0001.
	 */
	public function next_invoice_number() {
		$n   = (int) $this->settings['invoice_next_num'];
		$num = $this->settings['invoice_prefix'] . str_pad( $n, 4, '0', STR_PAD_LEFT );
		$this->update( array( 'invoice_next_num' => $n + 1 ) );
		return $num;
	}
}