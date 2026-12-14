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
			'quote_numbering_scheme'   => 'date',
			'invoice_numbering_scheme' => 'date',
			'quote_number_date'        => '',
			'invoice_number_date'      => '',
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
	 * Reserve and return the next quote number.
	 *
	 * Format depends on the numbering_scheme setting:
	 * - 'date'       → QTE-YYYYMMDD-001 (date + per-day sequence, default)
	 * - 'sequential' → QTE-0001 (legacy global counter)
	 *
	 * @return string Full number, e.g. QTE-20261213-001.
	 */
	public function next_quote_number() {
		return $this->next_number( 'quote' );
	}

	/**
	 * Reserve and return the next invoice number.
	 *
	 * @see next_quote_number()
	 * @return string Full number, e.g. INV-20261213-001.
	 */
	public function next_invoice_number() {
		return $this->next_number( 'invoice' );
	}

	/**
	 * Build and reserve the next document number for a type.
	 *
	 * @param string $type 'quote' or 'invoice'.
	 * @return string
	 */
	private function next_number( $type ) {
		$scheme  = $this->settings[ $type . '_numbering_scheme' ] ?? 'date';
		$prefix  = $this->settings[ $type . '_prefix' ];
		$counter = ( $type === 'quote' ) ? 'quote_next_number' : 'invoice_next_num';

		if ( 'sequential' === $scheme ) {
			$n   = (int) $this->settings[ $counter ];
			$num = $prefix . str_pad( (string) $n, 4, '0', STR_PAD_LEFT );
			$this->update( array( $counter => $n + 1 ) );
			return $num;
		}

		// Date + daily sequence (default). The stored counter holds the last
		// sequence issued for the day recorded in <type>_number_date; a new day
		// resets the sequence to 1.
		$today = current_time( 'Y-m-d' );
		$last  = $this->settings[ $type . '_number_date' ] ?? '';
		$seq   = ( $last === $today ) ? (int) $this->settings[ $counter ] + 1 : 1;

		$num = $prefix . str_replace( '-', '', $today ) . '-' . str_pad( (string) $seq, 3, '0', STR_PAD_LEFT );

		$this->update(
			array(
				$counter              => $seq,
				$type . '_number_date' => $today,
			)
		);
		return $num;
	}
}