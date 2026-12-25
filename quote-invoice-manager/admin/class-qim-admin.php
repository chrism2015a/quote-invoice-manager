<?php
/**
 * Admin: menus, quote editor meta boxes, invoice generation, settings page.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * All WordPress-admin behaviour.
 */
class QIM_Admin {

	/** @var QIM_Settings */
	private $settings;

	public function __construct( QIM_Settings $settings ) {
		$this->settings = $settings;

		add_action( 'admin_menu', array( $this, 'menus' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'handle_post_actions' ) );
		add_action( 'admin_init', array( $this, 'handle_send_quote_email' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );

		add_action( 'add_meta_boxes', array( $this, 'meta_boxes' ) );
		add_action( 'admin_init', array( $this, 'remove_editor_support' ), 5 );
		add_action( 'add_meta_boxes', array( $this, 'force_visible_metaboxes' ), 999 );
		add_action( 'admin_head', array( $this, 'style_title_field' ), 5 );
		add_action( 'save_post_qim_quote', array( $this, 'save_quote_meta' ), 10, 2 );
		add_action( 'save_post_qim_quote', array( $this, 'assign_number_on_create' ), 10, 2 );
		add_action( 'save_post_qim_invoice', array( $this, 'save_invoice_meta' ), 10, 2 );
		add_action( 'admin_post_qim_catalogue_search', array( $this, 'ajax_catalogue_search' ) );

		add_filter( 'manage_qim_quote_posts_columns', array( $this, 'quote_columns' ) );
		add_action( 'manage_qim_quote_posts_custom_column', array( $this, 'quote_column_content' ), 10, 2 );

		add_filter( 'manage_qim_invoice_posts_columns', array( $this, 'invoice_columns' ) );
		add_action( 'manage_qim_invoice_posts_custom_column', array( $this, 'invoice_column_content' ), 10, 2 );

		add_action( 'admin_notices', array( $this, 'woocommerce_notice' ) );
		add_action( 'admin_notices', array( $this, 'email_notice' ) );
		add_action( 'admin_notices', array( $this, 'admin_transient_notice' ) );
		add_action( 'admin_notices', array( $this, 'license_notice' ) );
		add_action( 'admin_notices', array( $this, 'license_alert' ) );
	}

	/**
	 * Notice after Send/Resend Quote Email.
	 */
	public function email_notice() {
		$status = get_transient( 'qim_admin_notice_' . get_current_user_id() );
		if ( ! $status ) {
			return;
		}
		delete_transient( 'qim_admin_notice_' . get_current_user_id() );

		$class = 'sent' === $status ? 'notice-success' : 'notice-error';
		$text  = 'sent' === $status
			? __( 'Quote email sent to the client.', 'quote-invoice-manager' )
			: __( 'Quote email could not be sent — check the client email address and your mail setup.', 'quote-invoice-manager' );

		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	public function menus() {
		add_menu_page(
			__( 'Quotes', 'quote-invoice-manager' ),
			__( 'Quotes', 'quote-invoice-manager' ),
			'manage_options',
			'qim-quotes',
			array( $this, 'render_quotes_screen' ),
			'dashicons-media-document',
			26
		);
		add_submenu_page(
			'qim-quotes',
			__( 'Quote Settings', 'quote-invoice-manager' ),
			__( 'Settings', 'quote-invoice-manager' ),
			'manage_options',
			'qim-settings',
			array( $this, 'render_settings_page' )
		);
	}

	public function register_settings() {
		register_setting( 'qim_settings_group', 'qim_settings', array( 'sanitize_callback' => array( $this, 'sanitize_settings' ) ) );
	}

	public function sanitize_settings( $input ) {
		// Start from the existing stored settings so internal counters and the
		// numbering date tracker are never wiped by a settings save (this
		// callback's return value replaces the whole option).
		$clean = is_array( get_option( 'qim_settings', array() ) ) ? get_option( 'qim_settings', array() ) : array();
		$clean = wp_parse_args( $clean, QIM_Settings::defaults() );

		$clean['quote_prefix']      = sanitize_text_field( $input['quote_prefix'] ?? '' );
		$clean['invoice_prefix']    = sanitize_text_field( $input['invoice_prefix'] ?? '' );
		$clean['quote_numbering_scheme']   = in_array( $input['quote_numbering_scheme'] ?? 'date', array( 'date', 'sequential' ), true ) ? $input['quote_numbering_scheme'] : 'date';
		$clean['invoice_numbering_scheme'] = in_array( $input['invoice_numbering_scheme'] ?? 'date', array( 'date', 'sequential' ), true ) ? $input['invoice_numbering_scheme'] : 'date';
		$clean['quote_valid_days']  = absint( $input['quote_valid_days'] ?? 30 );
		$clean['tax_rate']          = floatval( $input['tax_rate'] ?? 0 );
		$clean['quote_slug']        = sanitize_title( $input['quote_slug'] ?? 'quotes' );
		$clean['invoice_slug']      = sanitize_title( $input['invoice_slug'] ?? 'invoices' );
		$clean['currency']          = sanitize_text_field( $input['currency'] ?? '' );
		$clean['business_name']     = sanitize_text_field( $input['business_name'] ?? '' );
		$clean['business_address']  = sanitize_textarea_field( $input['business_address'] ?? '' );
		$clean['business_email']    = sanitize_email( $input['business_email'] ?? '' );
		$clean['business_phone']    = sanitize_text_field( $input['business_phone'] ?? '' );
		$clean['business_tax_id']   = sanitize_text_field( $input['business_tax_id'] ?? '' );
		$clean['terms']             = sanitize_textarea_field( $input['terms'] ?? '' );
		$clean['notes']             = sanitize_textarea_field( $input['notes'] ?? '' );
		$clean['emails']            = array(
			'quote_created'  => ! empty( $input['emails']['quote_created'] ) ? 1 : 0,
			'quote_approved' => ! empty( $input['emails']['quote_approved'] ) ? 1 : 0,
			'invoice_paid'   => ! empty( $input['emails']['invoice_paid'] ) ? 1 : 0,
		);
		return $clean;
	}

	public function assets( $hook ) {
		wp_enqueue_style( 'qim-admin', QIM_URL . 'assets/css/qim.css', array(), QIM_VERSION );
		wp_enqueue_script( 'qim-admin', QIM_URL . 'assets/js/qim-admin.js', array( 'jquery' ), QIM_VERSION, true );
		wp_localize_script(
			'qim-admin',
			'qimAdmin',
			array(
				'addItem'           => __( 'Add Item', 'quote-invoice-manager' ),
				'confirmInvoice'    => __( 'Generate an invoice from this approved quote?', 'quote-invoice-manager' ),
				'invoiceNonce'      => wp_create_nonce( 'qim_generate_invoice' ),
				'ajaxUrl'           => admin_url( 'admin-post.php' ),
				'sourceCatalogue'   => __( 'Catalogue', 'quote-invoice-manager' ),
				'sourceCustom'      => __( 'Custom', 'quote-invoice-manager' ),
				'modalTitle'        => __( 'Add from Catalogue', 'quote-invoice-manager' ),
				'searchPlaceholder' => __( 'Search products…', 'quote-invoice-manager' ),
				'searching'         => __( 'Searching…', 'quote-invoice-manager' ),
				'noResults'         => __( 'No products found.', 'quote-invoice-manager' ),
				'searchError'       => __( 'Search failed. Please try again.', 'quote-invoice-manager' ),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Quote editor meta boxes
	 * ------------------------------------------------------------------ */

	public function meta_boxes() {
		add_meta_box( 'qim_quote_items', __( 'Quote Items', 'quote-invoice-manager' ), array( $this, 'render_quote_metabox' ), 'qim_quote', 'normal', 'core' );
		add_meta_box( 'qim_quote_customer_notes', __( 'Customer Notes', 'quote-invoice-manager' ), array( $this, 'render_customer_notes_metabox' ), 'qim_quote', 'normal', 'core' );
		add_meta_box( 'qim_quote_actions', __( 'Workflow', 'quote-invoice-manager' ), array( $this, 'render_workflow_metabox' ), 'qim_quote', 'side', 'core' );

		add_meta_box( 'qim_invoice_items', __( 'Invoice Items', 'quote-invoice-manager' ), array( $this, 'render_invoice_metabox' ), 'qim_invoice', 'normal', 'core' );
		add_meta_box( 'qim_invoice_actions', __( 'Invoice', 'quote-invoice-manager' ), array( $this, 'render_invoice_side_metabox' ), 'qim_invoice', 'side', 'core' );
	}

	/**
	 * Belt-and-braces: force the classic (non-block) editor off for quote
	 * and invoice screens in case editor support was re-added elsewhere.
	 */
	public function remove_editor_support() {
		add_filter(
			'use_block_editor_for_post_type',
			function ( $use, $post_type ) {
				if ( in_array( $post_type, array( QIM_Quote::POST_TYPE, QIM_Invoice::POST_TYPE ), true ) ) {
					return false;
				}
				return $use;
			},
			20,
			2
		);
	}

	/**
	 * Tidy up the quote/invoice editor screen: emphasise the title field and
	 * hide any leftover editor placeholder, since the items metabox is the
	 * only editing surface.
	 */
	public function style_title_field() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'qim_quote', 'qim_invoice' ), true ) ) {
			return;
		}
		?>
		<style>
			#titlewrap { margin: 16px 0 4px; }
			#titlewrap input#title { font-size: 1.4em; padding: 8px 12px; }
			#postdivrich:empty, .wp-editor-wrap:empty { display: none !important; }
		</style>
		<?php
	}

	/**
	 * Force our meta boxes visible on quote/invoice screens, overriding any
	 * user "hidden" state stored in Screen Options.
	 */
	public function force_visible_metaboxes() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$boxes = array(
			'edit-qim_quote'     => array( 'qim_quote_items', 'qim_quote_actions' ),
			'qim_quote'          => array( 'qim_quote_items', 'qim_quote_actions' ),
			'edit-qim_invoice'   => array( 'qim_invoice_items', 'qim_invoice_actions' ),
			'qim_invoice'        => array( 'qim_invoice_items', 'qim_invoice_actions' ),
		);

		if ( ! isset( $boxes[ $screen->id ] ) ) {
			return;
		}

		foreach ( $boxes[ $screen->id ] as $box_id ) {
			$hidden = get_user_meta( get_current_user_id(), 'hidden_meta_box_' . $box_id, true );
			if ( $hidden ) {
				delete_user_meta( get_current_user_id(), 'hidden_meta_box_' . $box_id );
			}
		}
	}

	public function render_quote_metabox( $post ) {
		wp_nonce_field( 'qim_quote_save', 'qim_quote_nonce' );

		$client_id   = get_post_meta( $post->ID, '_qim_client_id', true );
		$client_name = get_post_meta( $post->ID, '_qim_client_name', true );
		$client_mail = get_post_meta( $post->ID, '_qim_client_email', true );
		$client_addr = get_post_meta( $post->ID, '_qim_client_address', true );
		$items       = QIM_Quote::get_items( $post->ID );
		$notes       = get_post_meta( $post->ID, '_qim_notes', true );
		$discount    = get_post_meta( $post->ID, '_qim_discount', true );
		$tax_rate    = get_post_meta( $post->ID, '_qim_tax_rate', true );
		$expires     = get_post_meta( $post->ID, '_qim_expires', true );
		?>
		<table class="form-table qim-fields">
			<tr>
				<th><label for="qim_client_name"><?php esc_html_e( 'Client Name', 'quote-invoice-manager' ); ?></label></th>
				<td><input type="text" name="qim_client_name" id="qim_client_name" value="<?php echo esc_attr( $client_name ); ?>" class="regular-text" /></td>
			</tr>
			<tr>
				<th><label for="qim_client_email"><?php esc_html_e( 'Client Email', 'quote-invoice-manager' ); ?></label></th>
				<td><input type="email" name="qim_client_email" id="qim_client_email" value="<?php echo esc_attr( $client_mail ); ?>" class="regular-text" /></td>
			</tr>
			<tr>
				<th><label for="qim_client_address"><?php esc_html_e( 'Client Address', 'quote-invoice-manager' ); ?></label></th>
				<td><textarea name="qim_client_address" id="qim_client_address" rows="3" class="large-text" placeholder="<?php esc_attr_e( "Street\nCity, State ZIP\nCountry", 'quote-invoice-manager' ); ?>"><?php echo esc_textarea( $client_addr ); ?></textarea></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'WordPress User', 'quote-invoice-manager' ); ?></th>
				<td>
					<?php
					wp_dropdown_users(
						array(
							'name'               => 'qim_client_id',
							'selected'           => $client_id,
							'show_option_all'    => __( '— None —', 'quote-invoice-manager' ),
							'who'                => 'authors',
						)
					);
					?>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Line Items', 'quote-invoice-manager' ); ?></th>
				<td>
					<?php $this->render_items_table( $items, 'qim' ); ?>
					<p>
						<button type="button" class="button" id="qim-add-item"><?php esc_html_e( 'Add Custom Item', 'quote-invoice-manager' ); ?></button>
						<?php if ( qim()->woocommerce->is_active() ) : ?>
							<button type="button" class="button qim-open-catalogue" data-target="qim"><?php esc_html_e( 'Add from Catalogue', 'quote-invoice-manager' ); ?></button>
						<?php endif; ?>
					</p>
				</td>
			</tr>
			<tr>
				<th><label for="qim_discount"><?php esc_html_e( 'Discount', 'quote-invoice-manager' ); ?></label></th>
				<td><input type="number" step="any" min="0" name="qim_discount" id="qim_discount" value="<?php echo esc_attr( $discount ); ?>" class="small-text" /></td>
			</tr>
			<tr>
				<th><label for="qim_tax_rate"><?php esc_html_e( 'Tax Rate (%)', 'quote-invoice-manager' ); ?></label></th>
				<td><input type="number" step="any" min="0" name="qim_tax_rate" id="qim_tax_rate" value="<?php echo esc_attr( $tax_rate ); ?>" class="small-text" /></td>
			</tr>
			<tr>
				<th><label for="qim_expires"><?php esc_html_e( 'Valid Until', 'quote-invoice-manager' ); ?></label></th>
				<td><input type="date" name="qim_expires" id="qim_expires" value="<?php echo esc_attr( $expires ); ?>" /></td>
			</tr>
			<tr>
				<th><label for="qim_notes"><?php esc_html_e( 'Notes / Terms', 'quote-invoice-manager' ); ?></label></th>
				<td><textarea name="qim_notes" id="qim_notes" rows="4" class="large-text"><?php echo esc_textarea( $notes ); ?></textarea></td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Render a reusable items table (used by both quotes and invoices).
	 *
	 * @param int    $post_id Post ID.
	 * @param array  $items   Line items.
	 * @param string $prefix  Field name prefix ('qim' or 'qim_inv').
	 */
	private function render_items_table( array $items, $prefix = 'qim' ) {
		if ( empty( $items ) ) {
			$items = array( array( 'description' => '', 'qty' => 1, 'price' => 0, 'product_id' => 0 ) );
		}
		?>
		<table class="widefat qim-items" data-prefix="<?php echo esc_attr( $prefix ); ?>" data-price="<?php echo esc_attr( $this->settings->get( 'currency' ) ); ?>">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Item', 'quote-invoice-manager' ); ?></th>
					<th class="qim-col-qty"><?php esc_html_e( 'Qty', 'quote-invoice-manager' ); ?></th>
					<th class="qim-col-price"><?php esc_html_e( 'Unit Price', 'quote-invoice-manager' ); ?></th>
					<th class="qim-col-source"><?php esc_html_e( 'Source', 'quote-invoice-manager' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $item ) : ?>
					<?php
					$product_id = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0;
					$source     = $product_id ? __( 'Catalogue', 'quote-invoice-manager' ) : __( 'Custom', 'quote-invoice-manager' );
					?>
					<tr>
						<td><input type="text" name="<?php echo esc_attr( $prefix ); ?>_item_desc[]" value="<?php echo esc_attr( $item['description'] ); ?>" class="widefat" /></td>
						<td><input type="number" step="any" min="0" name="<?php echo esc_attr( $prefix ); ?>_item_qty[]" value="<?php echo esc_attr( $item['qty'] ); ?>" class="small-text" /></td>
						<td><input type="number" step="any" min="0" name="<?php echo esc_attr( $prefix ); ?>_item_price[]" value="<?php echo esc_attr( $item['price'] ); ?>" class="small-text" /></td>
						<td>
							<input type="hidden" name="<?php echo esc_attr( $prefix ); ?>_item_product[]" value="<?php echo esc_attr( $product_id ); ?>" class="qim-product-id" />
							<span class="qim-source-label"><?php echo esc_html( $source ); ?></span>
						</td>
						<td><button type="button" class="button qim-remove-item">&times;</button></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Invoice editor: items + totals box.
	 *
	 * @param WP_Post $post Post object.
	 */
	public function render_invoice_metabox( $post ) {
		wp_nonce_field( 'qim_invoice_save', 'qim_invoice_nonce' );

		$items      = get_post_meta( $post->ID, '_qim_items', true );
		$items      = is_array( $items ) ? $items : array();
		$totals     = QIM_Invoice::get_totals( $post->ID );
		$client_id  = get_post_meta( $post->ID, '_qim_client_id', true );
		$client_name = get_post_meta( $post->ID, '_qim_client_name', true );
		$client_mail = get_post_meta( $post->ID, '_qim_client_email', true );
		$client_addr = get_post_meta( $post->ID, '_qim_client_address', true );
		$discount   = $totals['discount'];
		$quote_id   = (int) get_post_meta( $post->ID, '_qim_quote_id', true );
		?>
		<table class="form-table qim-fields">
			<tr>
				<th><label for="qim_inv_client_name"><?php esc_html_e( 'Client Name', 'quote-invoice-manager' ); ?></label></th>
				<td><input type="text" name="qim_inv_client_name" id="qim_inv_client_name" value="<?php echo esc_attr( $client_name ); ?>" class="regular-text" /></td>
			</tr>
			<tr>
				<th><label for="qim_inv_client_email"><?php esc_html_e( 'Client Email', 'quote-invoice-manager' ); ?></label></th>
				<td><input type="email" name="qim_inv_client_email" id="qim_inv_client_email" value="<?php echo esc_attr( $client_mail ); ?>" class="regular-text" /></td>
			</tr>
			<tr>
				<th><label for="qim_inv_client_address"><?php esc_html_e( 'Client Address', 'quote-invoice-manager' ); ?></label></th>
				<td><textarea name="qim_inv_client_address" id="qim_inv_client_address" rows="3" class="large-text" placeholder="<?php esc_attr_e( "Street\nCity, State ZIP\nCountry", 'quote-invoice-manager' ); ?>"><?php echo esc_textarea( $client_addr ); ?></textarea></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Line Items', 'quote-invoice-manager' ); ?></th>
				<td>
					<?php $this->render_items_table( $items, 'qim_inv' ); ?>
					<p>
						<button type="button" class="button" id="qim-inv-add-item"><?php esc_html_e( 'Add Custom Item', 'quote-invoice-manager' ); ?></button>
						<?php if ( qim()->woocommerce->is_active() ) : ?>
							<button type="button" class="button qim-open-catalogue" data-target="qim_inv"><?php esc_html_e( 'Add from Catalogue', 'quote-invoice-manager' ); ?></button>
						<?php endif; ?>
					</p>
				</td>
			</tr>
			<tr>
				<th><label for="qim_inv_discount"><?php esc_html_e( 'Discount', 'quote-invoice-manager' ); ?></label></th>
				<td><input type="number" step="any" min="0" name="qim_inv_discount" id="qim_inv_discount" value="<?php echo esc_attr( $discount ); ?>" class="small-text" />
					<p class="description"><?php esc_html_e( 'Changing items or discount recalculates the totals and updates the WooCommerce order on save.', 'quote-invoice-manager' ); ?></p></td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'Current Totals', 'quote-invoice-manager' ); ?></th>
				<td>
					<?php echo price( $totals['subtotal'] ); ?> + <?php echo price( $totals['tax'] ); ?>
					<?php if ( $totals['discount'] > 0 ) : ?>
						- <?php echo price( $totals['discount'] ); ?>
					<?php endif; ?>
					= <strong><?php echo price( $totals['total'] ); ?></strong>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Invoice editor: side box with status/pay link.
	 *
	 * @param WP_Post $post Post object.
	 */
	public function render_invoice_side_metabox( $post ) {
		$status   = QIM_Invoice::get_status( $post->ID );
		$order_id = (int) get_post_meta( $post->ID, '_qim_order_id', true );
		$quote_id = (int) get_post_meta( $post->ID, '_qim_quote_id', true );

		// Offer a repair button when the invoice is unpaid but has no order.
		$needs_order = QIM_Invoice::STATUS_UNPAID === $status
			&& qim()->woocommerce->is_active()
			&& ! QIM_Invoice::has_payable_order( $post->ID );
		?>
		<p>
			<label for="qim_inv_status"><strong><?php esc_html_e( 'Status', 'quote-invoice-manager' ); ?></strong></label><br/>
			<select name="qim_inv_status" id="qim_inv_status" style="width:100%;">
				<?php foreach ( array( 'unpaid' => __( 'Unpaid', 'quote-invoice-manager' ), 'paid' => __( 'Paid', 'quote-invoice-manager' ), 'void' => __( 'Void', 'quote-invoice-manager' ) ) as $slug => $label ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $status, $slug ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p>
			<span class="qim-badge qim-badge--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( ucfirst( $status ) ); ?></span>
		</p>
		<?php if ( $needs_order ) : ?>
			<p>
				<em><?php esc_html_e( 'This invoice has no WooCommerce payment order yet (created before the order was linked).', 'quote-invoice-manager' ); ?></em><br/>
				<?php wp_nonce_field( 'qim_create_order_' . $post->ID ); ?>
				<button type="submit" name="qim_create_order" value="<?php echo esc_attr( $post->ID ); ?>" class="button">
					<?php esc_html_e( 'Create Payment Order', 'quote-invoice-manager' ); ?>
				</button>
			</p>
		<?php endif; ?>
		<p>
			<a href="<?php echo esc_url( QIM_Urls::document_url( $post ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View in portal', 'quote-invoice-manager' ); ?></a>
		</p>
		<?php if ( $order_id ) : ?>
			<p>
				<?php esc_html_e( 'WooCommerce order:', 'quote-invoice-manager' ); ?>
				<a href="<?php echo esc_url( get_edit_post_link( $order_id ) ); ?>">#<?php echo esc_html( $order_id ); ?></a><br/>
				<a href="<?php echo esc_url( QIM_Invoice::get_pay_url( $post->ID, false ) ); ?>" target="_blank"><?php esc_html_e( 'Payment link', 'quote-invoice-manager' ); ?></a>
			</p>
		<?php endif; ?>
		<?php if ( $quote_id ) : ?>
			<p>
				<?php esc_html_e( 'From quote:', 'quote-invoice-manager' ); ?>
				<a href="<?php echo esc_url( get_edit_post_link( $quote_id ) ); ?>"><?php echo esc_html( get_the_title( $quote_id ) ); ?></a>
			</p>
		<?php endif; ?>
		<?php
	}

	public function render_workflow_metabox( $post ) {
		$status = QIM_Quote::get_status( $post->ID );
		$client_email = get_post_meta( $post->ID, '_qim_client_email', true );
		?>
		<p>
			<label for="qim_status"><strong><?php esc_html_e( 'Status', 'quote-invoice-manager' ); ?></strong></label><br/>
			<select name="qim_status" id="qim_status" style="width:100%;">
				<?php foreach ( QIM_Quote::statuses() as $slug => $label ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $status, $slug ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php if ( QIM_Quote::STATUS_APPROVED === $status ) : ?>
			<p>
				<button type="button" class="button button-primary qim-generate-invoice" data-quote="<?php echo esc_attr( $post->ID ); ?>">
					<?php esc_html_e( 'Generate Invoice', 'quote-invoice-manager' ); ?>
				</button>
			</p>
		<?php elseif ( QIM_Quote::STATUS_INVOICED === $status ) : ?>
			<p><?php esc_html_e( 'This quote has already been invoiced.', 'quote-invoice-manager' ); ?></p>
		<?php endif; ?>
		<p>
			<?php echo QIM_Quote::status_badge( $post->ID ); // phpcs:ignore -- trusted HTML. ?>
		</p>

		<p style="border-top:1px solid #ddd;padding-top:8px;">
			<strong><?php esc_html_e( 'Customer Email', 'quote-invoice-manager' ); ?></strong><br/>
			<?php if ( is_email( $client_email ) ) : ?>
				<?php echo esc_html( $client_email ); ?><br/>
				<a href="<?php echo esc_url( QIM_Emails::secure_link( $post->ID ) ); ?>" target="_blank"><?php esc_html_e( 'Open secure quote link', 'quote-invoice-manager' ); ?></a><br/>
				<form method="post" style="margin-top:4px;">
					<?php wp_nonce_field( 'qim_send_quote_email_' . $post->ID ); ?>
					<button type="submit" name="qim_send_quote_email" class="button" value="<?php echo esc_attr( $post->ID ); ?>">
						<?php esc_html_e( 'Send / Resend Quote Email', 'quote-invoice-manager' ); ?>
					</button>
				</form>
			<?php else : ?>
				<em><?php esc_html_e( 'No client email set on this quote.', 'quote-invoice-manager' ); ?></em>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Display customer notes left from the front-end quote page.
	 *
	 * @param WP_Post $post Quote post.
	 */
	public function render_customer_notes_metabox( $post ) {
		$notes = get_post_meta( $post->ID, '_qim_customer_notes', true );
		$notes = is_array( $notes ) ? $notes : array();

		echo '<p><strong>' . esc_html__( 'Notes from the customer', 'quote-invoice-manager' ) . '</strong></p>';
		if ( empty( $notes ) ) {
			echo '<p><em>' . esc_html__( 'No customer notes yet.', 'quote-invoice-manager' ) . '</em></p>';
			return;
		}
		echo '<ul style="margin:0;">';
		foreach ( $notes as $note ) {
			echo '<li style="margin-bottom:8px;">';
			echo esc_html( $note['text'] ?? '' );
			if ( ! empty( $note['time'] ) ) {
				echo '<br/><span style="color:#666;font-size:12px;">' . esc_html( $note['time'] ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Handle "Send / Resend Quote Email" from the Workflow metabox.
	 */
	public function handle_send_quote_email() {
		if ( ! isset( $_POST['qim_send_quote_email'] ) ) {
			return;
		}
		$quote_id = absint( $_POST['qim_send_quote_email'] );
		check_admin_referer( 'qim_send_quote_email_' . $quote_id );

		if ( ! current_user_can( 'edit_post', $quote_id ) ) {
			return;
		}

		try {
			$sent = qim()->emails->send_quote_email( $quote_id );
		} catch ( Throwable $e ) {
			QIM_Emails::record_error( 'Quote email failed: ' . $e->getMessage() );
			$sent = false;
		}
		set_transient( 'qim_admin_notice_' . get_current_user_id(), $sent ? 'sent' : 'failed', 30 );
	}

	/**
	 * Save meta on quote save.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function save_quote_meta( $post_id, $post ) {
		if ( ! isset( $_POST['qim_quote_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['qim_quote_nonce'] ), 'qim_quote_save' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$items = $this->collect_posted_items( 'qim' );
		QIM_Quote::save_items( $post_id, $items );

		update_post_meta( $post_id, '_qim_client_name', sanitize_text_field( $_POST['qim_client_name'] ?? '' ) );
		update_post_meta( $post_id, '_qim_client_email', sanitize_email( $_POST['qim_client_email'] ?? '' ) );
		update_post_meta( $post_id, '_qim_client_address', sanitize_textarea_field( $_POST['qim_client_address'] ?? '' ) );
		update_post_meta( $post_id, '_qim_client_id', absint( $_POST['qim_client_id'] ?? 0 ) );
		update_post_meta( $post_id, '_qim_notes', sanitize_textarea_field( $_POST['qim_notes'] ?? '' ) );
		update_post_meta( $post_id, '_qim_discount', floatval( $_POST['qim_discount'] ?? 0 ) );
		update_post_meta( $post_id, '_qim_tax_rate', floatval( $_POST['qim_tax_rate'] ?? 0 ) );
		update_post_meta( $post_id, '_qim_expires', sanitize_text_field( $_POST['qim_expires'] ?? '' ) );

		if ( isset( $_POST['qim_status'] ) ) {
			$new_status = sanitize_key( $_POST['qim_status'] );
			if ( array_key_exists( $new_status, QIM_Quote::statuses() ) ) {
				QIM_Quote::set_status( $post_id, $new_status );
			}
		}
	}

	/**
	 * Collect and sanitise posted line items for a given field prefix.
	 *
	 * @param string $prefix Field prefix ('qim' or 'qim_inv').
	 * @return array List of items with description, qty, price, product_id.
	 */
	private function collect_posted_items( $prefix ) {
		$descs    = isset( $_POST[ $prefix . '_item_desc' ] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST[ $prefix . '_item_desc' ] ) ) : array();
		$qtys     = isset( $_POST[ $prefix . '_item_qty' ] ) ? array_map( 'floatval', wp_unslash( $_POST[ $prefix . '_item_qty' ] ) ) : array();
		$prices   = isset( $_POST[ $prefix . '_item_price' ] ) ? array_map( 'floatval', wp_unslash( $_POST[ $prefix . '_item_price' ] ) ) : array();
		$products = isset( $_POST[ $prefix . '_item_product' ] ) ? array_map( 'absint', wp_unslash( $_POST[ $prefix . '_item_product' ] ) ) : array();

		$items = array();
		foreach ( $descs as $i => $desc ) {
			if ( '' === trim( $desc ) ) {
				continue;
			}
			$items[] = array(
				'description' => $desc,
				'qty'         => $qtys[ $i ] ?? 1,
				'price'       => $prices[ $i ] ?? 0,
				'product_id'  => $products[ $i ] ?? 0,
			);
		}
		return $items;
	}

	/**
	 * AJAX-style catalogue product search (admin_post endpoint).
	 */
	public function ajax_catalogue_search() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'quote-invoice-manager' ) ), 403 );
		}

		$term = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';
		$args = array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => 20,
			'orderby'        => 'title',
			'order'          => 'ASC',
		);
		if ( $term ) {
			$args['s'] = $term;
		}

		$query = new WP_Query( $args );
		$results = array();
		foreach ( $query->posts as $product ) {
			$wc_product = function_exists( 'wc_get_product' ) ? wc_get_product( $product->ID ) : false;
			$price      = $wc_product ? $wc_product->get_price() : 0;
			$results[] = array(
				'id'    => $product->ID,
				'name'  => $product->post_title,
				'price' => $price !== '' ? floatval( $price ) : 0,
			);
		}

		wp_send_json_success( $results );
	}

	/**
	 * Save invoice meta (items, client, discount, status) and resync the
	 * WooCommerce order when items change.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function save_invoice_meta( $post_id, $post ) {
		if ( ! isset( $_POST['qim_invoice_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['qim_invoice_nonce'] ), 'qim_invoice_save' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$items = $this->collect_posted_items( 'qim_inv' );
		update_post_meta( $post_id, '_qim_items', $items );

		update_post_meta( $post_id, '_qim_client_name', sanitize_text_field( $_POST['qim_inv_client_name'] ?? '' ) );
		update_post_meta( $post_id, '_qim_client_email', sanitize_email( $_POST['qim_inv_client_email'] ?? '' ) );
		update_post_meta( $post_id, '_qim_client_address', sanitize_textarea_field( $_POST['qim_inv_client_address'] ?? '' ) );

		$discount = floatval( $_POST['qim_inv_discount'] ?? 0 );

		// Recompute totals: subtotal from items, discount from field, tax
		// inherited from the source quote's tax rate.
		$subtotal = 0.0;
		foreach ( $items as $item ) {
			$subtotal += floatval( $item['qty'] ) * floatval( $item['price'] );
		}
		$quote_id = (int) get_post_meta( $post_id, '_qim_quote_id', true );
		$tax_rate = $quote_id ? floatval( get_post_meta( $quote_id, '_qim_tax_rate', true ) ) : 0.0;
		$taxable  = max( 0, $subtotal - $discount );
		$tax      = $taxable * ( $tax_rate / 100 );

		update_post_meta(
			$post_id,
			'_qim_totals',
			array(
				'subtotal' => round( $subtotal, 2 ),
				'discount' => round( $discount, 2 ),
				'tax'      => round( $tax, 2 ),
				'total'    => round( $taxable + $tax, 2 ),
			)
		);

		$status = sanitize_key( $_POST['qim_inv_status'] ?? '' );
		if ( in_array( $status, array( 'unpaid', 'paid', 'void' ), true ) ) {
			update_post_meta( $post_id, '_qim_status', $status );
			if ( 'paid' === $status ) {
				update_post_meta( $post_id, '_qim_paid_date', current_time( 'mysql' ) );
			}
		}

		// Keep the WooCommerce order in sync when items changed.
		$order_id = (int) get_post_meta( $post_id, '_qim_order_id', true );
		if ( $order_id && qim()->woocommerce->is_active() ) {
			qim()->woocommerce->sync_order_with_invoice( $order_id, $post_id );
		}
	}

	/**
	 * Assign a quote number the first time a quote is published.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function assign_number_on_create( $post_id, $post ) {
		if ( 'qim_quote' !== $post->post_type || get_post_meta( $post_id, '_qim_number', true ) ) {
			return;
		}
		update_post_meta( $post_id, '_qim_number', $this->settings->next_quote_number() );
	}

	/* ---------------------------------------------------------------------
	 * Post actions (invoice generation)
	 * ------------------------------------------------------------------ */

	public function handle_post_actions() {
		// Repair action: (re)create the WooCommerce order for an invoice that
		// is missing one (e.g. created during the v0.4.1 fatal).
		if ( isset( $_POST['qim_create_order'] ) ) {
			$invoice_id = absint( $_POST['qim_create_order'] );
			check_admin_referer( 'qim_create_order_' . $invoice_id );

			if ( current_user_can( 'edit_post', $invoice_id ) ) {
				$order_id = qim()->woocommerce->create_order_for_invoice( $invoice_id );
				if ( is_wp_error( $order_id ) ) {
					QIM_Emails::record_error( 'Payment order creation failed: ' . $order_id->get_error_message() );
					set_transient( 'qim_admin_error_' . get_current_user_id(), $order_id->get_error_message(), MINUTE_IN_SECONDS );
				} else {
					set_transient( 'qim_admin_notice_' . get_current_user_id(), sprintf( __( 'Payment order #%d created for the invoice.', 'quote-invoice-manager' ), $order_id ), MINUTE_IN_SECONDS );
				}
			}

			wp_safe_redirect( admin_url( 'post.php?post=' . $invoice_id . '&action=edit' ) );
			exit;
		}

		if ( ! isset( $_POST['qim_generate_invoice'] ) ) {
			return;
		}
		check_admin_referer( 'qim_generate_invoice' );

		$quote_id = absint( $_POST['quote_id'] );
		$result   = QIM_Invoice::create_from_quote( $quote_id );

		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}

		// Email the customer the new invoice with its WooCommerce pay link.
		// Wrapped so a mail failure can never break the admin redirect.
		try {
			qim()->emails->send_invoice_email( $result );
		} catch ( Throwable $e ) {
			QIM_Emails::record_error( 'Invoice email failed: ' . $e->getMessage() );
		}

		wp_safe_redirect( admin_url( 'post.php?post=' . $result . '&action=edit' ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Admin list columns
	 * ------------------------------------------------------------------ */

	public function quote_columns( $columns ) {
		$columns['qim_number'] = __( 'Number', 'quote-invoice-manager' );
		$columns['qim_client'] = __( 'Client', 'quote-invoice-manager' );
		$columns['qim_total']  = __( 'Total', 'quote-invoice-manager' );
		$columns['qim_status'] = __( 'Status', 'quote-invoice-manager' );
		return $columns;
	}

	public function quote_column_content( $column, $post_id ) {
		switch ( $column ) {
			case 'qim_number':
				echo esc_html( get_post_meta( $post_id, '_qim_number', true ) );
				break;
			case 'qim_client':
				echo esc_html( get_post_meta( $post_id, '_qim_client_name', true ) );
				break;
			case 'qim_total':
				$totals = QIM_Quote::get_totals( $post_id );
				echo price( $totals['total'] );
				break;
			case 'qim_status':
				echo QIM_Quote::status_badge( $post_id ); // phpcs:ignore -- trusted HTML.
				break;
		}
	}

	public function invoice_columns( $columns ) {
		$columns['qim_invoice_number'] = __( 'Number', 'quote-invoice-manager' );
		$columns['qim_invoice_status'] = __( 'Status', 'quote-invoice-manager' );
		$columns['qim_invoice_total']  = __( 'Total', 'quote-invoice-manager' );
		return $columns;
	}

	public function invoice_column_content( $column, $post_id ) {
		switch ( $column ) {
			case 'qim_invoice_number':
				$number = get_post_meta( $post_id, '_qim_number', true );
				if ( $number ) {
					echo '<a href="' . esc_url( QIM_Urls::document_url( $post_id ) ) . '" target="_blank" rel="noopener">' . esc_html( $number ) . '</a>';
				} else {
					echo esc_html( $number );
				}
				break;
			case 'qim_invoice_status':
				$status = QIM_Invoice::get_status( $post_id );
				echo '<span class="qim-badge qim-badge--' . esc_attr( $status ) . '">' . esc_html( ucfirst( $status ) ) . '</span>';
				break;
			case 'qim_invoice_total':
				$totals = QIM_Invoice::get_totals( $post_id );
				echo price( $totals['total'] );
				break;
		}
	}

	/* ---------------------------------------------------------------------
	 * Screens
	 * ------------------------------------------------------------------ */

	public function render_quotes_screen() {
		$this->render_list_table( 'edit.php?post_type=' . QIM_Quote::POST_TYPE );
	}

	/**
	 * Render a WP_List_Table for a post type inside our menu page.
	 *
	 * @param string $context List table context slug.
	 */
	private function render_list_table( $context ) {
		$post_type = QIM_Quote::POST_TYPE;

		$queries = array(
			'post_type'   => $post_type,
			'post_status' => array( 'publish', 'draft', 'pending', 'private' ),
			'orderby'     => 'date',
			'order'       => 'DESC',
			'posts_per_page' => 20,
			'paged'       => max( 1, absint( $_REQUEST['paged'] ?? 1 ) ),
		);

		$quotes = get_posts( $queries );
		$total  = (int) wp_count_posts( $post_type )->publish;
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Quotes', 'quote-invoice-manager' ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . $post_type ) ); ?>" class="page-title-action">
				<?php esc_html_e( 'Add New', 'quote-invoice-manager' ); ?>
			</a>
			<hr class="wp-header-end" />
			<table class="widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Number', 'quote-invoice-manager' ); ?></th>
						<th><?php esc_html_e( 'Title', 'quote-invoice-manager' ); ?></th>
						<th><?php esc_html_e( 'Client', 'quote-invoice-manager' ); ?></th>
						<th><?php esc_html_e( 'Total', 'quote-invoice-manager' ); ?></th>
						<th><?php esc_html_e( 'Status', 'quote-invoice-manager' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'quote-invoice-manager' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $quotes ) ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No quotes yet. Create your first quote!', 'quote-invoice-manager' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $quotes as $quote ) : ?>
						<?php
						$totals = QIM_Quote::get_totals( $quote->ID );
						$edit_link = get_edit_post_link( $quote->ID );
						?>
						<tr>
							<td><?php echo esc_html( get_post_meta( $quote->ID, '_qim_number', true ) ); ?></td>
							<td><strong><a href="<?php echo esc_url( $edit_link ); ?>"><?php echo esc_html( $quote->post_title ); ?></a></strong></td>
							<td><?php echo esc_html( get_post_meta( $quote->ID, '_qim_client_name', true ) ); ?></td>
							<td><?php echo price( $totals['total'] ); ?></td>
							<td><?php echo QIM_Quote::status_badge( $quote->ID ); // phpcs:ignore -- trusted HTML. ?></td>
							<td>
								<a href="<?php echo esc_url( $edit_link ); ?>"><?php esc_html_e( 'Edit', 'quote-invoice-manager' ); ?></a> |
								<a href="<?php echo esc_url( QIM_Urls::document_url( $quote ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'quote-invoice-manager' ); ?></a> |
								<?php if ( QIM_Quote::STATUS_APPROVED === QIM_Quote::get_status( $quote->ID ) ) : ?>
									<form method="post" style="display:inline;">
										<?php wp_nonce_field( 'qim_generate_invoice' ); ?>
										<input type="hidden" name="quote_id" value="<?php echo esc_attr( $quote->ID ); ?>" />
										<button type="submit" name="qim_generate_invoice" class="button-link">
											<?php esc_html_e( 'Invoice', 'quote-invoice-manager' ); ?>
										</button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description"><?php echo esc_html( sprintf( /* translators: %d: count */ _n( '%d quote', '%d quotes', $total, 'quote-invoice-manager' ), $total ) ); ?></p>
		</div>
		<?php
	}

	public function render_settings_page() {
		$s = $this->settings->all();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Quote & Invoice Settings', 'quote-invoice-manager' ); ?></h1>
			<?php $this->render_license_panel(); ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'qim_settings_group' ); ?>
				<table class="form-table">
					<tr>
						<th><label for="qim_business_name"><?php esc_html_e( 'Business Name', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="text" id="qim_business_name" name="qim_settings[business_name]" value="<?php echo esc_attr( $s['business_name'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th><label for="qim_business_address"><?php esc_html_e( 'Business Address', 'quote-invoice-manager' ); ?></label></th>
						<td><textarea id="qim_business_address" name="qim_settings[business_address]" rows="3" class="large-text"><?php echo esc_textarea( $s['business_address'] ); ?></textarea></td>
					</tr>
					<tr>
						<th><label for="qim_business_email"><?php esc_html_e( 'Business Email', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="email" id="qim_business_email" name="qim_settings[business_email]" value="<?php echo esc_attr( $s['business_email'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th><label for="qim_business_phone"><?php esc_html_e( 'Business Phone', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="text" id="qim_business_phone" name="qim_settings[business_phone]" value="<?php echo esc_attr( $s['business_phone'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th><label for="qim_business_tax_id"><?php esc_html_e( 'Tax / VAT ID', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="text" id="qim_business_tax_id" name="qim_settings[business_tax_id]" value="<?php echo esc_attr( $s['business_tax_id'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th><label for="qim_quote_prefix"><?php esc_html_e( 'Quote Number Prefix', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="text" id="qim_quote_prefix" name="qim_settings[quote_prefix]" value="<?php echo esc_attr( $s['quote_prefix'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Next number:', 'quote-invoice-manager' ); ?> <?php echo esc_html( $s['quote_next_number'] ); ?></p></td>
					</tr>
					<tr>
						<th><label for="qim_invoice_prefix"><?php esc_html_e( 'Invoice Number Prefix', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="text" id="qim_invoice_prefix" name="qim_settings[invoice_prefix]" value="<?php echo esc_attr( $s['invoice_prefix'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Next number:', 'quote-invoice-manager' ); ?> <?php echo esc_html( $s['invoice_next_num'] ); ?></p></td>
					</tr>
					<tr>
						<th><label for="qim_quote_numbering_scheme"><?php esc_html_e( 'Quote Number Format', 'quote-invoice-manager' ); ?></label></th>
						<td>
							<select id="qim_quote_numbering_scheme" name="qim_settings[quote_numbering_scheme]">
								<option value="date" <?php selected( $s['quote_numbering_scheme'], 'date' ); ?>><?php esc_html_e( 'Date + daily sequence (QTE-20261213-001)', 'quote-invoice-manager' ); ?></option>
								<option value="sequential" <?php selected( $s['quote_numbering_scheme'], 'sequential' ); ?>><?php esc_html_e( 'Sequential (QTE-0001)', 'quote-invoice-manager' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Date format resets the sequence each day.', 'quote-invoice-manager' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="qim_invoice_numbering_scheme"><?php esc_html_e( 'Invoice Number Format', 'quote-invoice-manager' ); ?></label></th>
						<td>
							<select id="qim_invoice_numbering_scheme" name="qim_settings[invoice_numbering_scheme]">
								<option value="date" <?php selected( $s['invoice_numbering_scheme'], 'date' ); ?>><?php esc_html_e( 'Date + daily sequence (INV-20261213-001)', 'quote-invoice-manager' ); ?></option>
								<option value="sequential" <?php selected( $s['invoice_numbering_scheme'], 'sequential' ); ?>><?php esc_html_e( 'Sequential (INV-0001)', 'quote-invoice-manager' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Date format resets the sequence each day.', 'quote-invoice-manager' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="qim_quote_valid_days"><?php esc_html_e( 'Quote Valid For (days)', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="number" id="qim_quote_valid_days" name="qim_settings[quote_valid_days]" value="<?php echo esc_attr( $s['quote_valid_days'] ); ?>" min="1" /></td>
					</tr>
					<tr>
						<th><label for="qim_tax_rate"><?php esc_html_e( 'Default Tax Rate (%)', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="number" step="any" id="qim_tax_rate" name="qim_settings[tax_rate]" value="<?php echo esc_attr( $s['tax_rate'] ); ?>" min="0" /></td>
					</tr>
					<tr>
						<th><label for="qim_quote_slug"><?php esc_html_e( 'Quote Page Slug', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="text" id="qim_quote_slug" name="qim_settings[quote_slug]" value="<?php echo esc_attr( $s['quote_slug'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'URL segment for quote pages, e.g. https://yoursite.com/THIS/quote-slug/. Letters, numbers and dashes. Save, then visit Settings → Permalinks and click Save once to apply.', 'quote-invoice-manager' ); ?></p></td>
					</tr>
					<tr>
						<th><label for="qim_invoice_slug"><?php esc_html_e( 'Invoice Page Slug', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="text" id="qim_invoice_slug" name="qim_settings[invoice_slug]" value="<?php echo esc_attr( $s['invoice_slug'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'URL segment for invoice pages. Save, then visit Settings → Permalinks and click Save once to apply.', 'quote-invoice-manager' ); ?></p></td>
					</tr>
					<tr>
						<th><label for="qim_terms"><?php esc_html_e( 'Default Terms', 'quote-invoice-manager' ); ?></label></th>
						<td><textarea id="qim_terms" name="qim_settings[terms]" rows="3" class="large-text"><?php echo esc_textarea( $s['terms'] ); ?></textarea></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Email Notifications', 'quote-invoice-manager' ); ?></th>
						<td>
							<label><input type="checkbox" name="qim_settings[emails][quote_created]" value="1" <?php checked( ! empty( $s['emails']['quote_created'] ) ); ?> /> <?php esc_html_e( 'Quote created', 'quote-invoice-manager' ); ?></label><br/>
							<label><input type="checkbox" name="qim_settings[emails][quote_approved]" value="1" <?php checked( ! empty( $s['emails']['quote_approved'] ) ); ?> /> <?php esc_html_e( 'Quote approved', 'quote-invoice-manager' ); ?></label><br/>
							<label><input type="checkbox" name="qim_settings[emails][invoice_paid]" value="1" <?php checked( ! empty( $s['emails']['invoice_paid'] ) ); ?> /> <?php esc_html_e( 'Invoice paid', 'quote-invoice-manager' ); ?></label>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Email Log', 'quote-invoice-manager' ); ?></h2>
			<?php qim()->emails->render_email_log(); ?>
		</div>
		<?php
	}

	/**
	 * Show one-shot success/error notices set via transients (e.g. order
	 * repair results) so failures are never silent.
	 */
	public function admin_transient_notice() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}
		$error = get_transient( 'qim_admin_error_' . $user_id );
		if ( $error ) {
			delete_transient( 'qim_admin_error_' . $user_id );
			echo '<div class="notice notice-error is-dismissible"><p><strong>Quote &amp; Invoice Manager:</strong> ' . esc_html( $error ) . '</p></div>';
		}
		$notice = get_transient( 'qim_admin_notice_' . $user_id );
		if ( $notice ) {
			delete_transient( 'qim_admin_notice_' . $user_id );
			echo '<div class="notice notice-success is-dismissible"><p><strong>Quote &amp; Invoice Manager:</strong> ' . esc_html( $notice ) . '</p></div>';
		}
	}

	public function woocommerce_notice() {
		if ( qim()->woocommerce->is_active() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'Quote & Invoice Manager: install/activate WooCommerce to make invoices payable online. Quotes work without it.', 'quote-invoice-manager' );
		echo '</p></div>';
	}

	/**
	 * Show a transient license message left by the form handler.
	 */
	public function license_notice() {
		$notice = get_transient( 'qim_license_notice' );
		if ( ! $notice || ! is_array( $notice ) ) {
			return;
		}
		delete_transient( 'qim_license_notice' );

		$type = ( isset( $notice['type'] ) && 'error' === $notice['type'] ) ? 'error' : 'success';
		$text = isset( $notice['text'] ) ? $notice['text'] : '';
		if ( '' === $text ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $text )
		);
	}

	/**
	 * Warn on any admin screen while the plugin is not licensed.
	 */
	public function license_alert() {
		if ( QIM_License::is_licensed() ) {
			return;
		}

		$state = QIM_License::state();
		$url   = admin_url( 'admin.php?page=qim-settings' );

		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html( $state['title'] ),
			esc_html( $state['message'] ),
			esc_url( $url ),
			esc_html__( 'Enter your license key', 'quote-invoice-manager' )
		);
	}

	/**
	 * The license panel at the top of the settings screen.
	 *
	 * Rendered whether or not the plugin is licensed, so an expired key can
	 * always be replaced.
	 */
	public function render_license_panel() {
		$state = QIM_License::state();
		$key   = QIM_License::get_key();

		// Never echo the whole key back: show enough to recognise it.
		$masked = '';
		if ( '' !== $key ) {
			$masked = strlen( $key ) > 9
				? substr( $key, 0, 4 ) . str_repeat( '*', max( 0, strlen( $key ) - 8 ) ) . substr( $key, -4 )
				: str_repeat( '*', strlen( $key ) );
		}
		?>
		<div class="card" style="max-width:720px;margin-top:16px;padding:16px 20px;">
			<h2 style="margin-top:0;"><?php esc_html_e( 'License', 'quote-invoice-manager' ); ?></h2>

			<?php if ( $state['licensed'] ) : ?>
				<p>
					<span style="color:#00a32a;font-weight:600;">&#10003; <?php esc_html_e( 'Licensed', 'quote-invoice-manager' ); ?></span>
					<?php if ( '' !== $masked ) : ?>
						&mdash; <code><?php echo esc_html( $masked ); ?></code>
					<?php endif; ?>
				</p>
				<p class="description"><?php echo esc_html( $state['message'] ); ?></p>
				<p>
					<em><?php esc_html_e( 'The quote and invoice workflow is active for your customers.', 'quote-invoice-manager' ); ?></em>
				</p>
				<?php $last_checked = (int) QIM_License::last_checked_at(); ?>
				<p class="description">
					<?php if ( $last_checked > 0 ) : ?>
						<?php
						/* translators: 1: human time diff, 2: interval in days. */
						echo esc_html( sprintf(
							__( 'Last verified %s. Re-checked automatically every %s days.', 'quote-invoice-manager' ),
							human_time_diff( $last_checked, time() ) . ' ago',
							(string) (int) ( QIM_License::RECHECK_INTERVAL / DAY_IN_SECONDS )
						) );
						?>
					<?php else : ?>
						<?php esc_html_e( 'Not yet verified against the license store.', 'quote-invoice-manager' ); ?>
					<?php endif; ?>
				</p>
				<form method="post" style="display:inline-block;margin-right:8px;">
					<?php wp_nonce_field( 'qim_license' ); ?>
					<input type="hidden" name="qim_license_action" value="recheck" />
					<button type="submit" class="button">
						<?php esc_html_e( 'Check license now', 'quote-invoice-manager' ); ?>
					</button>
				</form>
			<?php else : ?>
				<p style="color:#d63638;font-weight:600;">
					&#9888; <?php echo esc_html( $state['message'] ); ?>
				</p>
				<p class="description">
					<?php esc_html_e( 'Enter the license key from your Quote & Invoice Manager order. The key is checked against the store that sold it, and the customer-facing workflow stays off until that check passes.', 'quote-invoice-manager' ); ?>
				</p>
				<p>
					<em><?php esc_html_e( 'The customer-facing quote and invoice workflow is currently off. You can still create and edit quotes here.', 'quote-invoice-manager' ); ?></em>
				</p>
			<?php endif; ?>

			<form method="post" style="margin-top:12px;">
				<?php wp_nonce_field( 'qim_license' ); ?>
				<input type="hidden" name="qim_license_action" value="activate" />
				<table class="form-table" role="presentation" style="margin:0;">
					<tr>
						<th scope="row">
							<label for="qim-license-key"><?php esc_html_e( 'License key', 'quote-invoice-manager' ); ?></label>
						</th>
						<td>
							<input type="text" id="qim-license-key" name="qim_license_key"
								value="" class="regular-text" autocomplete="off" spellcheck="false"
								placeholder="WLM-XXXX-XXXX-XXXX-XXXX" />
							<p class="description">
								<?php
								/* translators: %s license store URL. */
								echo esc_html( sprintf(
									__( 'Format WLM-XXXX-XXXX-XXXX-XXXX. Keys are checked against %s.', 'quote-invoice-manager' ),
									QIM_License::LICENSE_SERVER
								) ); ?>
							</p>
						</td>
					</tr>
				</table>
				<p>
					<button type="submit" class="button button-primary">
						<?php esc_html_e( 'Activate license', 'quote-invoice-manager' ); ?>
					</button>
				</p>
			</form>

			<?php if ( '' !== $key ) : ?>
				<form method="post" onsubmit="return confirm('<?php echo esc_js( __( 'Remove the license key? The customer-facing workflow will stop until you enter a key again.', 'quote-invoice-manager' ) ); ?>');">
					<?php wp_nonce_field( 'qim_license' ); ?>
					<input type="hidden" name="qim_license_action" value="deactivate" />
					<button type="submit" class="button button-link-delete">
						<?php esc_html_e( 'Remove license key', 'quote-invoice-manager' ); ?>
					</button>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}