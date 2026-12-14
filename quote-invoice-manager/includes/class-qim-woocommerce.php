<?php
/**
 * WooCommerce integration — payable invoices.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bridges invoices to WooCommerce orders so clients can pay online.
 */
class QIM_WooCommerce {

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Hook registration (only called when Woo is active).
	 */
	public function register_hooks() {
		add_action( 'woocommerce_order_status_completed', array( $this, 'maybe_mark_invoice_paid' ), 10, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'maybe_mark_invoice_paid' ), 10, 1 );
		add_filter( 'woocommerce_email_actions', array( $this, 'add_email_actions' ) );
		add_filter( 'woocommerce_valid_order_statuses_for_payment', array( $this, 'allow_qim_order_payment' ), 10, 2 );
		add_filter( 'woocommerce_get_checkout_payment_url', array( $this, 'force_pay_page_link' ), 10, 2 );
		// Very high priority so this wins over any theme/plugin that also hooks
		// woocommerce_locate_template (the active theme ships an incomplete
		// checkout/form-pay.php that renders no payment methods).
		add_filter( 'woocommerce_locate_template', array( $this, 'locate_template' ), PHP_INT_MAX, 3 );
		// Belt-and-braces: wc_get_template applies this filter to the FINAL
		// template path immediately before include, so even a theme that bypasses
		// woocommerce_locate_template still gets the bundled order-pay form.
		add_filter( 'wc_get_template', array( $this, 'force_bundled_form_pay' ), PHP_INT_MAX, 2 );

		// TEMP DIAGNOSTIC: capture which templates WooCommerce actually loads on
		// the order-pay page, and dump them to a fetchable file for debugging.
		add_action( 'woocommerce_before_template_part', array( $this, 'diag_before_template_part' ), 10, 4 );
		add_action( 'shutdown', array( $this, 'diag_dump' ) );
	}

	/**
	 * TEMP DIAGNOSTIC — remove after debugging.
	 *
	 * @var array
	 */
	public $qim_diag_templates = array();

	/**
	 * TEMP DIAGNOSTIC — record each template part wc_get_template is about to load.
	 *
	 * @param string $template_name Template name.
	 * @param string $template_path Template path.
	 * @param string $located       Resolved absolute path.
	 * @param array  $args          Template args.
	 */
	public function diag_before_template_part( $template_name, $template_path, $located, $args ) {
		$this->qim_diag_templates[] = array(
			'name'   => $template_name,
			'path'   => $template_path,
			'located'=> $located,
		);
	}

	/**
	 * TEMP DIAGNOSTIC — write captured template parts to a fetchable file when
	 * the request is the order-pay page and the debug query arg is present.
	 */
	public function diag_dump() {
		if ( ! isset( $_GET['qim_diag_tpl'] ) || '1' !== $_GET['qim_diag_tpl'] ) {
			return;
		}
		$data = array(
			'time'           => gmdate( 'c' ),
			'templates'      => $this->qim_diag_templates,
			'bundled'        => QIM_PATH . 'templates/woocommerce/checkout/form-pay.php',
			'bundled_exists' => file_exists( QIM_PATH . 'templates/woocommerce/checkout/form-pay.php' ),
		);
		$file = WP_CONTENT_DIR . '/qim-tpl-debug.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $file, wp_json_encode( $data, JSON_PRETTY_PRINT ) );
	}

	/**
	 * Use a bundled order-pay template so the payment form always renders,
	 * even when the active theme ships an incomplete checkout/form-pay.php.
	 *
	 * Only the order-pay "form-pay" template is overridden; the regular
	 * checkout flow keeps using the theme's templates.
	 *
	 * @param string $template Located template path.
	 * @param string $template_name Template name (e.g. checkout/form-pay.php).
	 * @param string $template_path Template path (woocommerce/ or theme).
	 * @return string
	 */
	public function locate_template( $template, $template_name, $template_path ) {
		if ( 'checkout/form-pay.php' !== $template_name ) {
			return $template;
		}

		$bundled = QIM_PATH . 'templates/woocommerce/' . $template_name;
		if ( file_exists( $bundled ) ) {
			return $bundled;
		}

		return $template;
	}

	/**
	 * Final safety net for the order-pay template. wc_get_template runs this
	 * filter on the resolved path right before include, so this guarantees the
	 * bundled payment form is used even if the theme overrides template
	 * location through some other mechanism.
	 *
	 * @param string $template      Resolved template path.
	 * @param string $template_name Template name (e.g. checkout/form-pay.php).
	 * @return string
	 */
	public function force_bundled_form_pay( $template, $template_name ) {
		if ( 'checkout/form-pay.php' !== $template_name ) {
			return $template;
		}

		$bundled = QIM_PATH . 'templates/woocommerce/' . $template_name;
		if ( file_exists( $bundled ) ) {
			return $bundled;
		}

		return $template;
	}

	/**
	 * Pending orders created for quotes/invoices are payable (WooCommerce
	 * sometimes excludes them when the order has no customer account).
	 *
	 * @param array     $statuses Valid statuses.
	 * @param WC_Order  $order    Order.
	 * @return array
	 */
	public function allow_qim_order_payment( $statuses, $order ) {
		if ( $order instanceof WC_Order && 'pending' === $order->get_status() && ! in_array( 'pending', $statuses, true ) ) {
			$statuses[] = 'pending';
		}
		return $statuses;
	}

	/**
	 * Always build the pay link from the checkout page permalink with the
	 * order-pay endpoint, so the link works even when WooCommerce's cached
	 * endpoint URL is stale (e.g. after permalinks changed).
	 *
	 * @param string    $url   Pay URL.
	 * @param WC_Order  $order Order.
	 * @return string
	 */
	public function force_pay_page_link( $url, $order ) {
		$checkout_url = wc_get_checkout_url();
		if ( ! $checkout_url ) {
			return $url;
		}

		// Build the order-pay endpoint against the CHECKOUT page permalink. Passing
		// no base makes wc_get_endpoint_url() use the current queried object's
		// permalink — on a quote/invoice CPT request that produced a bogus
		// /invoices/<slug>/order-pay/<id>/ URL which WordPress canonicalised back
		// to the document permalink, causing a redirect loop.
		$endpoint = function_exists( 'wc_get_endpoint_url' ) ? wc_get_endpoint_url( 'order-pay', $order->get_id(), $checkout_url ) : '';
		if ( $endpoint ) {
			return esc_url_raw( add_query_arg( 'key', $order->get_order_key(), $endpoint ) );
		}

		return esc_url_raw(
			add_query_arg(
				array(
					'pay-for'  => $order->get_order_key(),
					'order_id' => $order->get_id(),
				),
				untrailingslashit( $checkout_url ) . '/order-pay/'
			)
		);
	}

	/**
	 * Create a payable WooCommerce order for an invoice.
	 *
	 * Each invoice line becomes an order line. A single hidden "Invoice total"
	 * product carries the full amount so payment gateways charge the correct
	 * total including tax/discount adjustments.
	 *
	 * @param int $invoice_id Invoice post ID.
	 * @return int|WP_Error Order ID.
	 */
	public function create_order_for_invoice( $invoice_id ) {
		if ( ! $this->is_active() ) {
			return new WP_Error( 'qim_no_woo', __( 'WooCommerce is not active.', 'quote-invoice-manager' ) );
		}

		$invoice = get_post( $invoice_id );
		if ( ! $invoice || QIM_Invoice::POST_TYPE !== $invoice->post_type ) {
			return new WP_Error( 'qim_invalid_invoice', __( 'Invalid invoice.', 'quote-invoice-manager' ) );
		}

		try {
			return $this->do_create_order( $invoice_id );
		} catch ( Throwable $e ) {
			QIM_Emails::record_error(
				sprintf(
					/* translators: 1: message, 2: file, 3: line */
					__( 'Payment order creation threw: %1$s (%2$s:%3$d)', 'quote-invoice-manager' ),
					$e->getMessage(),
					$e->getFile(),
					$e->getLine()
				)
			);
			return new WP_Error( 'qim_order_failed', $e->getMessage() );
		}
	}

	/**
	 * Actual order creation. Allowed to throw; the wrapper above converts
	 * throwables into WP_Error + a visible admin notice.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return int|WP_Error Order ID or error.
	 */
	private function do_create_order( $invoice_id ) {
		$totals = QIM_Invoice::get_totals( $invoice_id );
		$items  = get_post_meta( $invoice_id, '_qim_items', true );

		$order = wc_create_order(
			array(
				'status'      => 'pending',
				'created_via' => 'quote-invoice-manager',
				'customer_id' => (int) get_post_meta( $invoice_id, '_qim_client_id', true ),
				'customer_note' => sprintf(
					/* translators: %s: invoice number */
					__( 'Invoice %s', 'quote-invoice-manager' ),
					get_post_meta( $invoice_id, '_qim_number', true )
				),
			)
		);

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		// Attach billing email/name when provided. (WC_Order has no set_email()
		// — that caused the fatal on Create Payment Order.)
		$email   = get_post_meta( $invoice_id, '_qim_client_email', true );
		$name    = get_post_meta( $invoice_id, '_qim_client_name', true );
		$address = get_post_meta( $invoice_id, '_qim_client_address', true );
		if ( $email ) {
			$order->set_billing_email( $email );
			if ( method_exists( $order, 'set_email' ) ) {
				$order->set_email( $email );
			}
		}
		if ( $name ) {
			$order->set_billing_first_name( $name );
		}
		if ( $address ) {
			// Store the free-text address on the order so it shows on the
			// order-pay page and in order records. Lines are kept verbatim.
			$order->set_billing_address_1( $address );
		}

		$this->populate_order_items( $order, $invoice_id, $items, $totals );

		$order->calculate_totals();
		$order->save();

		update_post_meta( $invoice_id, '_qim_order_id', $order->get_id() );
		update_post_meta( $order->get_id(), '_qim_invoice_id', $invoice_id );

		return $order->get_id();
	}

	/**
	 * Fill an order with lines matching the invoice items, plus discount
	 * and tax reconciliation lines so the order total matches the invoice.
	 *
	 * @param WC_Order $order      Order to populate.
	 * @param int      $invoice_id Invoice post ID.
	 * @param array    $items      Invoice line items.
	 * @param array    $totals     Invoice totals (discount, tax used).
	 */
	private function populate_order_items( $order, $invoice_id, $items, array $totals ) {
		// One line per invoice item for readability. Catalogue items keep
		// their real product; custom items use a generated placeholder.
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				$item    = is_array( $item ) ? $item : array();
				$qty     = isset( $item['qty'] ) ? (float) $item['qty'] : 1;
				$price   = isset( $item['price'] ) ? (float) $item['price'] : 0;
				$desc    = isset( $item['description'] ) ? (string) $item['description'] : '';
				$line_total = $qty * $price;
				$product_id = ! empty( $item['product_id'] )
					? absint( $item['product_id'] )
					: $this->get_or_create_line_product( $desc );
				if ( ! is_wp_error( $product_id ) && wc_get_product( $product_id ) ) {
					$order->add_product( wc_get_product( $product_id ), $qty, array( 'subtotal' => $line_total, 'total' => $line_total ) );
				}
			}
		}

		// Reconciliation lines: discount (negative) and tax, so the order
		// total exactly matches the invoice total.
		$discount = floatval( $totals['discount'] );
		if ( $discount > 0 ) {
			$discount_product = $this->get_or_create_line_product( __( 'Discount', 'quote-invoice-manager' ) );
			if ( ! is_wp_error( $discount_product ) ) {
				$order->add_product( wc_get_product( $discount_product ), 1, array( 'subtotal' => -$discount, 'total' => -$discount ) );
			}
		}

		$tax = floatval( $totals['tax'] );
		if ( $tax > 0 ) {
			$tax_product = $this->get_or_create_line_product( __( 'Tax', 'quote-invoice-manager' ) );
			if ( ! is_wp_error( $tax_product ) ) {
				$order->add_product( wc_get_product( $tax_product ), 1, array( 'subtotal' => $tax, 'total' => $tax ) );
			}
		}
	}

	/**
	 * Rebuild an existing order's lines to match the (edited) invoice.
	 *
	 * Skips orders that are already paid or completed — those must not
	 * change after payment.
	 *
	 * @param int $order_id   WC order ID.
	 * @param int $invoice_id Invoice post ID.
	 * @return bool True when the order was resynced.
	 */
	public function sync_order_with_invoice( $order_id, $invoice_id ) {
		if ( ! $this->is_active() || ! function_exists( 'wc_get_order' ) ) {
			return false;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		if ( in_array( $order->get_status(), array( 'paid', 'completed', 'processing', 'refunded', 'cancelled' ), true ) ) {
			return false;
		}

		$items  = get_post_meta( $invoice_id, '_qim_items', true );
		$totals = QIM_Invoice::get_totals( $invoice_id );

		foreach ( $order->get_items() as $item_id => $item ) {
			$order->remove_item( $item_id );
		}

		$this->populate_order_items( $order, $invoice_id, is_array( $items ) ? $items : array(), $totals );
		$order->calculate_totals();
		$order->save();

		return true;
	}

	/**
	 * Get (or create) a simple catalogue product used as an order line.
	 *
	 * @param string $name Line description.
	 * @return int|WP_Error Product ID.
	 */
	private function get_or_create_line_product( $name ) {
		$name = $name ? $name : __( 'Item', 'quote-invoice-manager' );

		$existing = get_posts(
			array(
				'post_type'      => 'product',
				'posts_per_page' => 1,
				'meta_key'       => '_qim_line_name',
				'meta_value'     => $name,
				'post_status'    => 'any',
				'fields'         => 'ids',
			)
		);
		if ( ! empty( $existing ) ) {
			return (int) $existing[0];
		}

		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_status( 'publish' );
		$product->set_virtual( true );
		$product->set_catalog_visibility( 'hidden' );
		// Price is overridden per-order-line, but give it a neutral default.
		$product->set_regular_price( 0 );
		$product->update_meta_data( '_qim_line_name', $name );
		$id = $product->save();

		return $id ? $id : new WP_Error( 'qim_product_create', __( 'Could not create order line product.', 'quote-invoice-manager' ) );
	}

	/**
	 * When a Woo order tied to an invoice is paid, flip the invoice status.
	 *
	 * @param int $order_id WC order ID.
	 */
	public function maybe_mark_invoice_paid( $order_id ) {
		$invoice_id = (int) get_post_meta( $order_id, '_qim_invoice_id', true );
		if ( $invoice_id ) {
			QIM_Invoice::mark_paid( $invoice_id );
		}
	}

	/**
	 * Add our statuses to the Woo email action list so notifications can fire.
	 *
	 * @param array $actions Action slugs.
	 * @return array
	 */
	public function add_email_actions( $actions ) {
		$actions[] = 'qim_quote_approved';
		$actions[] = 'qim_invoice_paid';
		return $actions;
	}
}