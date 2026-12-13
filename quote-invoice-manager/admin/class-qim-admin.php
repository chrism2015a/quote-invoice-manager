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
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );

		add_action( 'add_meta_boxes', array( $this, 'meta_boxes' ) );
		add_action( 'save_post_qim_quote', array( $this, 'save_quote_meta' ), 10, 2 );
		add_action( 'save_post_qim_quote', array( $this, 'assign_number_on_create' ), 10, 2 );

		add_filter( 'manage_qim_quote_posts_columns', array( $this, 'quote_columns' ) );
		add_action( 'manage_qim_quote_posts_custom_column', array( $this, 'quote_column_content' ), 10, 2 );

		add_filter( 'manage_qim_invoice_posts_columns', array( $this, 'invoice_columns' ) );
		add_action( 'manage_qim_invoice_posts_custom_column', array( $this, 'invoice_column_content' ), 10, 2 );

		add_action( 'admin_notices', array( $this, 'woocommerce_notice' ) );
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
		$clean = array();
		$clean['quote_prefix']      = sanitize_text_field( $input['quote_prefix'] ?? '' );
		$clean['invoice_prefix']    = sanitize_text_field( $input['invoice_prefix'] ?? '' );
		$clean['quote_valid_days']  = absint( $input['quote_valid_days'] ?? 30 );
		$clean['tax_rate']          = floatval( $input['tax_rate'] ?? 0 );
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
				'addItem'        => __( 'Add Item', 'quote-invoice-manager' ),
				'confirmInvoice' => __( 'Generate an invoice from this approved quote?', 'quote-invoice-manager' ),
				'invoiceNonce'   => wp_create_nonce( 'qim_generate_invoice' ),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Quote editor meta boxes
	 * ------------------------------------------------------------------ */

	public function meta_boxes() {
		add_meta_box( 'qim_quote_details', __( 'Quote Details', 'quote-invoice-manager' ), array( $this, 'render_quote_metabox' ), 'qim_quote', 'normal', 'high' );
		add_meta_box( 'qim_quote_actions', __( 'Workflow', 'quote-invoice-manager' ), array( $this, 'render_workflow_metabox' ), 'qim_quote', 'side' );
	}

	public function render_quote_metabox( $post ) {
		wp_nonce_field( 'qim_quote_save', 'qim_quote_nonce' );

		$client_id   = get_post_meta( $post->ID, '_qim_client_id', true );
		$client_name = get_post_meta( $post->ID, '_qim_client_name', true );
		$client_mail = get_post_meta( $post->ID, '_qim_client_email', true );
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
					<table class="widefat qim-items" data-price="<?php echo esc_attr( $this->settings->get( 'currency' ) ); ?>">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Description', 'quote-invoice-manager' ); ?></th>
								<th class="qim-col-qty"><?php esc_html_e( 'Qty', 'quote-invoice-manager' ); ?></th>
								<th class="qim-col-price"><?php esc_html_e( 'Unit Price', 'quote-invoice-manager' ); ?></th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							<?php
							if ( empty( $items ) ) {
								$items = array( array( 'description' => '', 'qty' => 1, 'price' => 0 ) );
							}
							foreach ( $items as $item ) :
								?>
								<tr>
									<td><input type="text" name="qim_item_desc[]" value="<?php echo esc_attr( $item['description'] ); ?>" class="widefat" /></td>
									<td><input type="number" step="any" min="0" name="qim_item_qty[]" value="<?php echo esc_attr( $item['qty'] ); ?>" class="small-text" /></td>
									<td><input type="number" step="any" min="0" name="qim_item_price[]" value="<?php echo esc_attr( $item['price'] ); ?>" class="small-text" /></td>
									<td><button type="button" class="button qim-remove-item">&times;</button></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<p><button type="button" class="button" id="qim-add-item"><?php esc_html_e( 'Add Item', 'quote-invoice-manager' ); ?></button></p>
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

	public function render_workflow_metabox( $post ) {
		$status = QIM_Quote::get_status( $post->ID );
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
		<?php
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

		$descs  = isset( $_POST['qim_item_desc'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['qim_item_desc'] ) ) : array();
		$qtys   = isset( $_POST['qim_item_qty'] ) ? array_map( 'floatval', wp_unslash( $_POST['qim_item_qty'] ) ) : array();
		$prices = isset( $_POST['qim_item_price'] ) ? array_map( 'floatval', wp_unslash( $_POST['qim_item_price'] ) ) : array();

		$items = array();
		foreach ( $descs as $i => $desc ) {
			if ( '' === trim( $desc ) ) {
				continue;
			}
			$items[] = array(
				'description' => $desc,
				'qty'         => $qtys[ $i ] ?? 1,
				'price'       => $prices[ $i ] ?? 0,
			);
		}
		QIM_Quote::save_items( $post_id, $items );

		update_post_meta( $post_id, '_qim_client_name', sanitize_text_field( $_POST['qim_client_name'] ?? '' ) );
		update_post_meta( $post_id, '_qim_client_email', sanitize_email( $_POST['qim_client_email'] ?? '' ) );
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
		if ( ! isset( $_POST['qim_generate_invoice'] ) ) {
			return;
		}
		check_admin_referer( 'qim_generate_invoice' );

		$quote_id = absint( $_POST['quote_id'] );
		$result   = QIM_Invoice::create_from_quote( $quote_id );

		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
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
				echo esc_html( price( $totals['total'] ) );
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
				echo esc_html( get_post_meta( $post_id, '_qim_number', true ) );
				break;
			case 'qim_invoice_status':
				$status = QIM_Invoice::get_status( $post_id );
				echo '<span class="qim-badge qim-badge--' . esc_attr( $status ) . '">' . esc_html( ucfirst( $status ) ) . '</span>';
				break;
			case 'qim_invoice_total':
				$totals = QIM_Invoice::get_totals( $post_id );
				echo esc_html( price( $totals['total'] ) );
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
							<td><?php echo esc_html( price( $totals['total'] ) ); ?></td>
							<td><?php echo QIM_Quote::status_badge( $quote->ID ); // phpcs:ignore -- trusted HTML. ?></td>
							<td>
								<a href="<?php echo esc_url( $edit_link ); ?>"><?php esc_html_e( 'Edit', 'quote-invoice-manager' ); ?></a> |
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
						<th><label for="qim_quote_valid_days"><?php esc_html_e( 'Quote Valid For (days)', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="number" id="qim_quote_valid_days" name="qim_settings[quote_valid_days]" value="<?php echo esc_attr( $s['quote_valid_days'] ); ?>" min="1" /></td>
					</tr>
					<tr>
						<th><label for="qim_tax_rate"><?php esc_html_e( 'Default Tax Rate (%)', 'quote-invoice-manager' ); ?></label></th>
						<td><input type="number" step="any" id="qim_tax_rate" name="qim_settings[tax_rate]" value="<?php echo esc_attr( $s['tax_rate'] ); ?>" min="0" /></td>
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
		</div>
		<?php
	}

	public function woocommerce_notice() {
		if ( qim()->woocommerce->is_active() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'Quote & Invoice Manager: install/activate WooCommerce to make invoices payable online. Quotes work without it.', 'quote-invoice-manager' );
		echo '</p></div>';
	}
}