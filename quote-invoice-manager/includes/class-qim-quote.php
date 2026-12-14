<?php
/**
 * Quote model & lifecycle.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Quote post type wrapper: registration, CRUD, statuses, calculations.
 */
class QIM_Quote {

	const POST_TYPE = 'qim_quote';

	const STATUS_DRAFT     = 'draft';
	const STATUS_SENT      = 'sent';
	const STATUS_APPROVED  = 'approved';
	const STATUS_DECLINED  = 'declined';
	const STATUS_EXPIRED   = 'expired';
	const STATUS_INVOICED  = 'invoiced';

	/**
	 * Register the quote CPT + status taxonomy.
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'          => __( 'Quotes', 'quote-invoice-manager' ),
					'singular_name' => __( 'Quote', 'quote-invoice-manager' ),
					'add_new'       => __( 'Add New Quote', 'quote-invoice-manager' ),
					'add_new_item'  => __( 'Add New Quote', 'quote-invoice-manager' ),
					'edit_item'     => __( 'Edit Quote', 'quote-invoice-manager' ),
					'new_item'      => __( 'New Quote', 'quote-invoice-manager' ),
					'view_item'     => __( 'View Quote', 'quote-invoice-manager' ),
					'search_items'  => __( 'Search Quotes', 'quote-invoice-manager' ),
					'not_found'     => __( 'No quotes found', 'quote-invoice-manager' ),
				),
				'public'       => true,
				'menu_icon'    => 'dashicons-media-document',
				'supports'     => array( 'title', 'author' ),
				'show_in_rest' => false,
				'has_archive'  => true,
				'rewrite'      => array( 'slug' => 'quotes' ),
			)
		);

		register_taxonomy(
			'qim_quote_status',
			self::POST_TYPE,
			array(
				'labels'            => array(
					'name'          => __( 'Quote Statuses', 'quote-invoice-manager' ),
					'singular_name' => __( 'Quote Status', 'quote-invoice-manager' ),
				),
				'hierarchical'      => false,
				'public'            => false,
				'show_admin_column' => true,
				'show_in_rest'      => true,
			)
		);
	}

	/**
	 * All statuses usable in the workflow.
	 *
	 * @return array slug => label
	 */
	public static function statuses() {
		return array(
			self::STATUS_DRAFT    => __( 'Draft', 'quote-invoice-manager' ),
			self::STATUS_SENT     => __( 'Sent / Awaiting Approval', 'quote-invoice-manager' ),
			self::STATUS_APPROVED => __( 'Approved', 'quote-invoice-manager' ),
			self::STATUS_DECLINED => __( 'Declined', 'quote-invoice-manager' ),
			self::STATUS_EXPIRED  => __( 'Expired', 'quote-invoice-manager' ),
			self::STATUS_INVOICED => __( 'Invoiced', 'quote-invoice-manager' ),
		);
	}

	/**
	 * Create a quote from submitted data.
	 *
	 * @param array $data {
	 *     @type string $title     Quote title.
	 *     @type int    $client_id WP user id of the client.
	 *     @type array  $items     List of [description, qty, price].
	 *     @type string $notes     Free-form notes.
	 *     @type string $status    Initial status.
	 * }
	 * @return int Post ID.
	 */
	public static function create( array $data ) {
		$post_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => sanitize_text_field( $data['title'] ?? '' ),
				'post_author' => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		self::save_items( $post_id, $data['items'] ?? array() );
		self::set_meta( $post_id, $data );

		$status = $data['status'] ?? self::STATUS_DRAFT;
		self::set_status( $post_id, $status );

		return $post_id;
	}

	/**
	 * Persist quote meta fields.
	 *
	 * @param int   $post_id Quote ID.
	 * @param array $data    Fields to store.
	 */
	private static function set_meta( $post_id, array $data ) {
		if ( isset( $data['client_id'] ) ) {
			update_post_meta( $post_id, '_qim_client_id', absint( $data['client_id'] ) );
		}
		if ( isset( $data['client_name'] ) ) {
			update_post_meta( $post_id, '_qim_client_name', sanitize_text_field( $data['client_name'] ) );
		}
		if ( isset( $data['client_email'] ) ) {
			update_post_meta( $post_id, '_qim_client_email', sanitize_email( $data['client_email'] ) );
		}
		if ( isset( $data['client_address'] ) ) {
			update_post_meta( $post_id, '_qim_client_address', sanitize_textarea_field( $data['client_address'] ) );
		}
		if ( isset( $data['notes'] ) ) {
			update_post_meta( $post_id, '_qim_notes', sanitize_textarea_field( $data['notes'] ) );
		}
		if ( isset( $data['discount'] ) ) {
			update_post_meta( $post_id, '_qim_discount', floatval( $data['discount'] ) );
		}
		if ( isset( $data['tax_rate'] ) ) {
			update_post_meta( $post_id, '_qim_tax_rate', floatval( $data['tax_rate'] ) );
		}
		if ( isset( $data['expires'] ) ) {
			update_post_meta( $post_id, '_qim_expires', sanitize_text_field( $data['expires'] ) );
		}
	}

	/**
	 * Store line items for a quote.
	 *
	 * @param int   $post_id Quote ID.
	 * @param array $items   List of arrays with keys description, qty, price.
	 */
	public static function save_items( $post_id, array $items ) {
		$clean = array();
		foreach ( $items as $item ) {
			$clean[] = array(
				'description' => sanitize_text_field( $item['description'] ?? '' ),
				'qty'         => floatval( $item['qty'] ?? 1 ),
				'price'       => floatval( $item['price'] ?? 0 ),
				'product_id'  => absint( $item['product_id'] ?? 0 ),
			);
		}
		update_post_meta( $post_id, '_qim_items', $clean );
	}

	/**
	 * Get line items.
	 *
	 * @param int $post_id Quote ID.
	 * @return array
	 */
	public static function get_items( $post_id ) {
		$items = get_post_meta( $post_id, '_qim_items', true );
		return is_array( $items ) ? $items : array();
	}

	/**
	 * Calculate subtotal, tax and total for a quote.
	 *
	 * @param int $post_id Quote ID.
	 * @return array {subtotal, discount, tax, total}
	 */
	public static function get_totals( $post_id ) {
		$items    = self::get_items( $post_id );
		$subtotal = 0.0;
		foreach ( $items as $item ) {
			$subtotal += floatval( $item['qty'] ) * floatval( $item['price'] );
		}

		$discount = floatval( get_post_meta( $post_id, '_qim_discount', true ) );
		$tax_rate = floatval( get_post_meta( $post_id, '_qim_tax_rate', true ) );
		$taxable  = max( 0, $subtotal - $discount );
		$tax      = $taxable * ( $tax_rate / 100 );
		$total    = $taxable + $tax;

		return array(
			'subtotal' => round( $subtotal, 2 ),
			'discount' => round( $discount, 2 ),
			'tax'      => round( $tax, 2 ),
			'total'    => round( $total, 2 ),
		);
	}

	/**
	 * Current status of a quote (falls back to draft).
	 *
	 * @param int $post_id Quote ID.
	 * @return string
	 */
	public static function get_status( $post_id ) {
		$terms = get_the_terms( $post_id, 'qim_quote_status' );
		if ( is_array( $terms ) && ! empty( $terms ) ) {
			return $terms[0]->slug;
		}
		return self::STATUS_DRAFT;
	}

	/**
	 * Change quote status (records date meta for key transitions).
	 *
	 * @param int    $post_id Quote ID.
	 * @param string $status  New status slug.
	 */
	public static function set_status( $post_id, $status ) {
		$terms = get_the_terms( $post_id, 'qim_quote_status' );
		if ( is_array( $terms ) && ! empty( $terms ) ) {
			wp_set_object_terms( $post_id, array(), 'qim_quote_status' );
		}
		wp_set_object_terms( $post_id, array( $status ), 'qim_quote_status' );

		switch ( $status ) {
			case self::STATUS_SENT:
				update_post_meta( $post_id, '_qim_sent_date', current_time( 'mysql' ) );
				break;
			case self::STATUS_APPROVED:
				update_post_meta( $post_id, '_qim_approved_date', current_time( 'mysql' ) );
				break;
			case self::STATUS_INVOICED:
				update_post_meta( $post_id, '_qim_invoiced_date', current_time( 'mysql' ) );
				break;
		}
	}

	/**
	 * Whether the quote can still be approved.
	 *
	 * @param int $post_id Quote ID.
	 * @return bool
	 */
	public static function is_approvable( $post_id ) {
		return in_array( self::get_status( $post_id ), array( self::STATUS_DRAFT, self::STATUS_SENT ), true );
	}

	/**
	 * Render a status pill for admin/front-end use.
	 *
	 * @param int $post_id Quote ID.
	 * @return string HTML.
	 */
	public static function status_badge( $post_id ) {
		$status = self::get_status( $post_id );
		$labels = self::statuses();
		$label  = $labels[ $status ] ?? $status;
		return '<span class="qim-badge qim-badge--' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span>';
	}
}