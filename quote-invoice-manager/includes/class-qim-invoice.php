<?php
/**
 * Invoice model — generated from approved quotes.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Invoice post type wrapper. Invoices mirror approved quotes and, when
 * WooCommerce is active, get a matching payable product + order.
 */
class QIM_Invoice {

	const POST_TYPE = 'qim_invoice';

	const STATUS_UNPAID = 'unpaid';
	const STATUS_PAID   = 'paid';
	const STATUS_VOID   = 'void';

	/**
	 * Register the invoice CPT.
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'          => __( 'Invoices', 'quote-invoice-manager' ),
					'singular_name' => __( 'Invoice', 'quote-invoice-manager' ),
					'add_new'       => __( 'Add New Invoice', 'quote-invoice-manager' ),
					'add_new_item'  => __( 'Add New Invoice', 'quote-invoice-manager' ),
					'edit_item'     => __( 'Edit Invoice', 'quote-invoice-manager' ),
					'view_item'     => __( 'View Invoice', 'quote-invoice-manager' ),
					'search_items'  => __( 'Search Invoices', 'quote-invoice-manager' ),
					'not_found'     => __( 'No invoices found', 'quote-invoice-manager' ),
				),
				'public'       => true,
				'menu_icon'    => 'dashicons-cart',
				'supports'     => array( 'title' ),
				'show_in_rest' => false,
				'has_archive'  => true,
				'rewrite'      => array( 'slug' => 'invoices' ),
			)
		);
	}

	/**
	 * Generate an invoice from an approved quote.
	 *
	 * @param int $quote_id Quote ID (must be approved).
	 * @return int|WP_Error Invoice post ID.
	 */
	public static function create_from_quote( $quote_id ) {
		$quote = get_post( $quote_id );
		if ( ! $quote || QIM_Quote::POST_TYPE !== $quote->post_type ) {
			return new WP_Error( 'qim_invalid_quote', __( 'Invalid quote.', 'quote-invoice-manager' ) );
		}
		if ( QIM_Quote::get_status( $quote_id ) !== QIM_Quote::STATUS_APPROVED ) {
			return new WP_Error( 'qim_not_approved', __( 'Only approved quotes can be invoiced.', 'quote-invoice-manager' ) );
		}

		$existing = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'posts_per_page' => 1,
				'meta_key'       => '_qim_quote_id',
				'meta_value'     => $quote_id,
				'fields'         => 'ids',
			)
		);
		if ( ! empty( $existing ) ) {
			return new WP_Error( 'qim_exists', __( 'An invoice already exists for this quote.', 'quote-invoice-manager' ) );
		}

		$settings  = qim()->settings;
		$number    = $settings->next_invoice_number();
		$totals    = QIM_Quote::get_totals( $quote_id );
		$items     = QIM_Quote::get_items( $quote_id );

		$invoice_id = wp_insert_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => sprintf(
					/* translators: 1: invoice number, 2: quote title */
					__( 'Invoice %1$s — %2$s', 'quote-invoice-manager' ),
					$number,
					$quote->post_title
				),
				'post_content' => $quote->post_content,
			),
			true
		);

		if ( is_wp_error( $invoice_id ) ) {
			return $invoice_id;
		}

		update_post_meta( $invoice_id, '_qim_quote_id', $quote_id );
		update_post_meta( $invoice_id, '_qim_number', $number );
		update_post_meta( $invoice_id, '_qim_client_id', get_post_meta( $quote_id, '_qim_client_id', true ) );
		update_post_meta( $invoice_id, '_qim_client_name', get_post_meta( $quote_id, '_qim_client_name', true ) );
		update_post_meta( $invoice_id, '_qim_client_email', get_post_meta( $quote_id, '_qim_client_email', true ) );
		update_post_meta( $invoice_id, '_qim_client_address', get_post_meta( $quote_id, '_qim_client_address', true ) );
		update_post_meta( $invoice_id, '_qim_items', $items );
		update_post_meta( $invoice_id, '_qim_totals', $totals );
		update_post_meta( $invoice_id, '_qim_status', self::STATUS_UNPAID );
		update_post_meta( $invoice_id, '_qim_due_date', date_i18n( 'Y-m-d', strtotime( '+' . absint( $settings->get( 'quote_valid_days' ) ) . ' days' ) ) );

		// Create the WooCommerce payable order (no-op when Woo is inactive).
		$order_id = qim()->woocommerce->create_order_for_invoice( $invoice_id );
		if ( ! is_wp_error( $order_id ) ) {
			update_post_meta( $invoice_id, '_qim_order_id', $order_id );
		}

		QIM_Quote::set_status( $quote_id, QIM_Quote::STATUS_INVOICED );

		return $invoice_id;
	}

	/**
	 * Invoice status.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return string
	 */
	public static function get_status( $invoice_id ) {
		$status = get_post_meta( $invoice_id, '_qim_status', true );
		return $status ? $status : self::STATUS_UNPAID;
	}

	/**
	 * Mark an invoice paid.
	 *
	 * @param int $invoice_id Invoice ID.
	 */
	public static function mark_paid( $invoice_id ) {
		update_post_meta( $invoice_id, '_qim_status', self::STATUS_PAID );
		update_post_meta( $invoice_id, '_qim_paid_date', current_time( 'mysql' ) );
	}

	/**
	 * Get totals for an invoice.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return array
	 */
	public static function get_totals( $invoice_id ) {
		$totals = get_post_meta( $invoice_id, '_qim_totals', true );
		return is_array( $totals ) ? $totals : array(
			'subtotal' => 0,
			'discount' => 0,
			'tax'      => 0,
			'total'    => 0,
		);
	}

	/**
	 * Payment URL for an invoice (WooCommerce order pay link when available).
	 *
	 * @param int  $invoice_id              Invoice ID.
	 * @param bool $allow_permalink_fallback Whether to return the invoice
	 *                                       permalink when no live payment order
	 *                                       exists. Default true for backward
	 *                                       compatibility; the portal and the
	 *                                       customer-facing Pay buttons pass
	 *                                       false so they never emit a URL that
	 *                                       silently redirects to the portal
	 *                                       register form.
	 * @return string
	 */
	public static function get_pay_url( $invoice_id, $allow_permalink_fallback = true ) {
		$order_id = (int) get_post_meta( $invoice_id, '_qim_order_id', true );

		// Repair invoices created before the order existed (e.g. when order
		// creation fatalled on an older version) — lazily build the order now.
		// Guarded against throwables: a fatal here used to truncate the
		// document page mid-render (seen live on INV-0002).
		if ( ! $order_id && qim()->woocommerce->is_active() ) {
			try {
				$created = qim()->woocommerce->create_order_for_invoice( $invoice_id );
				if ( ! is_wp_error( $created ) ) {
					$order_id = (int) $created;
				}
			} catch ( Throwable $e ) { // phpcs:ignore
				$order_id = 0;
			}
		}

		if ( ! $order_id || ! function_exists( 'wc_get_order' ) ) {
			return $allow_permalink_fallback ? get_permalink( $invoice_id ) : '';
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return $allow_permalink_fallback ? get_permalink( $invoice_id ) : '';
		}

		if ( in_array( $order->get_status(), array( 'refunded', 'cancelled', 'failed' ), true ) ) {
			return $allow_permalink_fallback ? get_permalink( $invoice_id ) : '';
		}

		$pay_url = $order->get_checkout_payment_url();
		if ( ! $pay_url || '' === $pay_url ) {
			return $allow_permalink_fallback ? get_permalink( $invoice_id ) : '';
		}

		return $pay_url;
	}

	/**
	 * Whether an invoice has a live, payable WooCommerce order.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return bool
	 */
	public static function has_payable_order( $invoice_id ) {
		return '' !== self::get_pay_url( $invoice_id, false );
	}
}
