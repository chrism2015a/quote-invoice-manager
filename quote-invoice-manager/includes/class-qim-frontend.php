<?php
/**
 * Front-end document templates for quotes and invoices.
 *
 * Quotes and invoices no longer use post_content (the WP editor is gone),
 * so the plugin renders these post types itself via the template_redirect
 * hook instead of leaving blank theme single templates behind.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders quote/invoice single pages.
 */
class QIM_Frontend {

	public function __construct() {
		add_action( 'template_redirect', array( $this, 'maybe_render_single' ), 5 );
	}

	/**
	 * Handle one-click approve/decline links from the customer email.
	 *
	 * URLs look like /quotes/123/?qim_key=<token>&qim_action=approve&_wpnonce=<nonce>.
	 * The token proves the recipient received the email; the nonce adds CSRF
	 * protection for link prefetchers/crawlers.
	 */
	public function maybe_handle_token_action() {
		if ( ! isset( $_GET['qim_action'], $_GET['qim_key'], $_GET['_wpnonce'] ) ) {
			return;
		}

		$quote = $this->get_queried_quote();
		if ( ! $quote ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_GET['qim_action'] ) );
		if ( ! in_array( $action, array( 'approve', 'decline' ), true ) ) {
			return;
		}
		if ( ! QIM_Emails::is_valid_key( $quote->ID, sanitize_text_field( wp_unslash( $_GET['qim_key'] ) ) ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'qim_client_action_' . $quote->ID ) ) {
			return;
		}
		if ( ! QIM_Quote::is_approvable( $quote->ID ) ) {
			return;
		}

		$this->apply_quote_action( $quote->ID, $action );
		exit;
	}

	/**
	 * Apply an approve/decline action to a quote and redirect to a clean URL.
	 *
	 * @param int    $quote_id Quote ID.
	 * @param string $action   'approve'|'decline'.
	 */
	private function apply_quote_action( $quote_id, $action ) {
		if ( 'approve' === $action ) {
			QIM_Quote::set_status( $quote_id, QIM_Quote::STATUS_APPROVED );
			do_action( 'qim_quote_approved', $quote_id );
		} elseif ( 'decline' === $action ) {
			QIM_Quote::set_status( $quote_id, QIM_Quote::STATUS_DECLINED );
		}

		wp_safe_redirect(
			remove_query_arg( array( 'qim_action', 'qim_key', '_wpnonce' ), QIM_Urls::document_url( $quote_id ) )
		);
		exit;
	}

	/**
	 * Resolve the quote post for the current request (by queried object or ?p=).
	 *
	 * @return WP_Post|null
	 */
	private function get_queried_quote() {
		$queried = get_queried_object();
		if ( $queried instanceof WP_Post && QIM_Quote::POST_TYPE === $queried->post_type ) {
			return $queried;
		}
		if ( isset( $_GET['p'] ) ) {
			$post = get_post( absint( $_GET['p'] ) );
			if ( $post && QIM_Quote::POST_TYPE === $post->post_type ) {
				return $post;
			}
		}
		return null;
	}

	/**
	 * Render the quote or invoice document when its permalink is requested.
	 */
	public function maybe_render_single() {
		if ( is_admin() || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		// One-click approve/decline from the email runs before any rendering.
		$this->maybe_handle_token_action();

		$queried = get_queried_object();
		if ( ! $queried instanceof WP_Post ) {
			return;
		}

		if ( ! in_array( $queried->post_type, array( QIM_Quote::POST_TYPE, QIM_Invoice::POST_TYPE ), true ) ) {
			return;
		}

		if ( ! QIM_License::is_licensed() ) {
			$this->render_not_licensed();
			return;
		}

		if ( QIM_Quote::POST_TYPE === $queried->post_type ) {
			$this->render( 'quote', $queried );
		} elseif ( QIM_Invoice::POST_TYPE === $queried->post_type ) {
			$this->render( 'invoice', $queried );
		}
	}

	/**
	 * Render a "not licensed" notice for a customer-facing document request and
	 * stop the page. Used when the site has no valid license.
	 */
	private function render_not_licensed() {
		status_header( 200 );
		nocache_headers();
		get_header();
		echo '<div class="qim-document-wrap" style="max-width:800px;margin:40px auto;padding:0 20px;">';
		echo '<div class="qim-portal-notice"><p>' . esc_html( QIM_License::visitor_message() ) . '</p></div>';
		echo '</div>';
		get_footer();
		exit;
	}

	/**
	 * Render a document reached through a pretty portal URL
	 * (/my-quotes/quotes/<uid>/ etc.). Called by QIM_Portal after its own
	 * gating checks; outputs the full document page and exits.
	 *
	 * @param WP_Post $doc Quote or invoice post.
	 */
	public function render_routed_document( $doc ) {
		// One-click approve/decline from the email must still work on these URLs.
		$this->maybe_handle_token_action();

		if ( ! QIM_License::is_licensed() ) {
			$this->render_not_licensed();
			return;
		}

		$type = QIM_Quote::POST_TYPE === $doc->post_type ? 'quote' : 'invoice';
		$this->render( $type, $doc );
	}

	/**
	 * Normalise a single line item so malformed data can never abort the page.
	 *
	 * @param mixed $item Raw item from post meta.
	 * @return array{description:string,qty:float,price:float}
	 */
	private function normalise_item( $item ) {
		$item = is_array( $item ) ? $item : array();
		return array(
			'description' => isset( $item['description'] ) ? (string) $item['description'] : '',
			'qty'         => isset( $item['qty'] ) ? (float) $item['qty'] : 1.0,
			'price'       => isset( $item['price'] ) ? (float) $item['price'] : 0.0,
		);
	}

	/**
	 * Ensure totals array always has every key.
	 *
	 * @param mixed $totals Raw totals.
	 * @return array
	 */
	private function normalise_totals( $totals ) {
		$totals = is_array( $totals ) ? $totals : array();
		return array(
			'subtotal' => isset( $totals['subtotal'] ) ? (float) $totals['subtotal'] : 0.0,
			'discount' => isset( $totals['discount'] ) ? (float) $totals['discount'] : 0.0,
			'tax'      => isset( $totals['tax'] ) ? (float) $totals['tax'] : 0.0,
			'total'    => isset( $totals['total'] ) ? (float) $totals['total'] : 0.0,
		);
	}

	/**
	 * Output the document inside the active theme (header/footer preserved).
	 *
	 * @param string  $type 'quote'|'invoice'.
	 * @param WP_Post $post Quote or invoice post.
	 */
	private function render( $type, $post ) {
		status_header( 200 );
		nocache_headers();

		$title = trim( (string) $post->post_title );
		if ( '' === $title ) {
			$number     = get_post_meta( $post->ID, '_qim_number', true );
			$label      = 'quote' === $type
				? __( 'Quote', 'quote-invoice-manager' )
				: __( 'Invoice', 'quote-invoice-manager' );
			$title      = $number ? $number : $label;
		}
		add_filter( 'pre_get_document_title', static function () use ( $title ) {
			return $title;
		} );

		get_header();

		/** Fire so themes can hook in before the document body. */
		do_action( 'qim_before_document', $post, $type );

		echo '<div class="qim-document-wrap" style="max-width:800px;margin:40px auto;padding:0 20px;">';
		if ( 'quote' === $type ) {
			$this->render_quote( $post, $title );
		} else {
			$this->render_invoice( $post, $title );
		}
		echo '</div>';

		/**
		 * Fires after the document body, before the theme footer.
		 *
		 * @param WP_Post $post Quote or invoice post.
		 * @param string  $type 'quote'|'invoice'.
		 */
		do_action( 'qim_after_document', $post, $type );

		get_footer();
		exit;
	}

	/**
	 * Quote document: details, items table, totals, approve/decline form.
	 *
	 * @param WP_Post $quote Quote post.
	 * @param string  $title Display title (may differ from post_title when blank).
	 */
	private function render_quote( $quote, $title = '' ) {
		$quote_id = $quote->ID;
		$items    = array_map( array( $this, 'normalise_item' ), QIM_Quote::get_items( $quote_id ) );
		$totals   = $this->normalise_totals( QIM_Quote::get_totals( $quote_id ) );
		$status   = QIM_Quote::get_status( $quote_id );
		$client   = get_post_meta( $quote_id, '_qim_client_name', true );
		$address  = get_post_meta( $quote_id, '_qim_client_address', true );
		$notes    = get_post_meta( $quote_id, '_qim_notes', true );
		$expires  = get_post_meta( $quote_id, '_qim_expires', true );
		$number   = get_post_meta( $quote_id, '_qim_number', true );

		// Handle approve/decline POSTs directly on this page.
		$this->maybe_handle_action( $quote_id );

		// Customers arriving via the secure email link may add notes.
		$has_key = isset( $_GET['qim_key'] ) && QIM_Emails::is_valid_key( $quote_id, sanitize_text_field( wp_unslash( $_GET['qim_key'] ) ) );
		$this->maybe_handle_customer_note( $quote_id, $has_key );

		$customer_notes = get_post_meta( $quote_id, '_qim_customer_notes', true );
		$customer_notes = is_array( $customer_notes ) ? $customer_notes : array();
		?>
		<div class="qim-document">
			<header class="qim-doc-header">
				<h1><?php echo esc_html( $title ); ?></h1>
				<p class="qim-doc-meta">
					<?php if ( $number ) : ?>
						<strong><?php echo esc_html( $number ); ?></strong> &middot;
					<?php endif; ?>
					<?php echo QIM_Quote::status_badge( $quote_id ); // phpcs:ignore -- trusted HTML. ?>
					<?php if ( $client ) : ?>
						&middot; <?php echo esc_html( $client ); ?>
					<?php endif; ?>
					<?php if ( $expires ) : ?>
						<br/><?php /* translators: %s: date */ ?>
						<?php echo esc_html( sprintf( __( 'Valid until %s', 'quote-invoice-manager' ), $expires ) ); ?>
					<?php endif; ?>
				</p>
			</header>

			<?php if ( $address ) : ?>
				<div class="qim-doc-billto" style="margin:12px 0;color:#555;font-size:14px;">
					<strong><?php esc_html_e( 'Bill To', 'quote-invoice-manager' ); ?><?php echo $client ? ' — ' . esc_html( $client ) : ''; ?></strong>
					<div><?php echo nl2br( esc_html( $address ) ); ?></div>
				</div>
			<?php endif; ?>

			<?php if ( empty( $items ) ) : ?>
				<p><?php esc_html_e( 'No items on this quote yet.', 'quote-invoice-manager' ); ?></p>
			<?php else : ?>
				<table class="qim-table" style="width:100%;border-collapse:collapse;">
					<thead>
						<tr>
							<th style="text-align:left;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Description', 'quote-invoice-manager' ); ?></th>
							<th style="text-align:right;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Qty', 'quote-invoice-manager' ); ?></th>
							<th style="text-align:right;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Price', 'quote-invoice-manager' ); ?></th>
							<th style="text-align:right;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Line Total', 'quote-invoice-manager' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $item ) : ?>
							<tr>
								<td style="border-bottom:1px solid #eee;padding:8px;"><?php echo esc_html( $item['description'] ); ?></td>
								<td style="text-align:right;border-bottom:1px solid #eee;padding:8px;"><?php echo esc_html( $item['qty'] ); ?></td>
								<td style="text-align:right;border-bottom:1px solid #eee;padding:8px;"><?php echo price( $item['price'] ); ?></td>
								<td style="text-align:right;border-bottom:1px solid #eee;padding:8px;"><?php echo price( $item['qty'] * $item['price'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
					<tfoot>
						<tr>
							<td colspan="3" style="text-align:right;padding:8px;"><?php esc_html_e( 'Subtotal', 'quote-invoice-manager' ); ?></td>
							<td style="text-align:right;padding:8px;"><?php echo price( $totals['subtotal'] ); ?></td>
						</tr>
						<?php if ( $totals['discount'] > 0 ) : ?>
							<tr>
								<td colspan="3" style="text-align:right;padding:8px;"><?php esc_html_e( 'Discount', 'quote-invoice-manager' ); ?></td>
								<td style="text-align:right;padding:8px;">-<?php echo price( $totals['discount'] ); ?></td>
							</tr>
						<?php endif; ?>
						<?php if ( $totals['tax'] > 0 ) : ?>
							<tr>
								<td colspan="3" style="text-align:right;padding:8px;"><?php esc_html_e( 'Tax', 'quote-invoice-manager' ); ?></td>
								<td style="text-align:right;padding:8px;"><?php echo price( $totals['tax'] ); ?></td>
							</tr>
						<?php endif; ?>
						<tr>
							<td colspan="3" style="text-align:right;padding:8px;"><strong><?php esc_html_e( 'Total', 'quote-invoice-manager' ); ?></strong></td>
							<td style="text-align:right;padding:8px;"><strong><?php echo price( $totals['total'] ); ?></strong></td>
						</tr>
					</tfoot>
				</table>
			<?php endif; ?>

			<?php if ( $notes ) : ?>
				<div class="qim-notes" style="margin-top:24px;">
					<h3><?php esc_html_e( 'Notes & Terms', 'quote-invoice-manager' ); ?></h3>
					<?php echo wpautop( wp_kses_post( $notes ) ); ?>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $customer_notes ) ) : ?>
				<div class="qim-customer-notes" style="margin-top:24px;">
					<h3><?php esc_html_e( 'Your Notes', 'quote-invoice-manager' ); ?></h3>
					<?php foreach ( $customer_notes as $cnote ) : ?>
						<div style="border-left:3px solid #2271b1;background:#f6f7f7;padding:8px 12px;margin-bottom:8px;">
							<?php echo esc_html( $cnote['text'] ?? '' ); ?>
							<?php if ( ! empty( $cnote['time'] ) ) : ?>
								<div style="color:#666;font-size:12px;"><?php echo esc_html( $cnote['time'] ); ?></div>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<div class="qim-customer-note-form" style="margin-top:24px;">
				<h3><?php esc_html_e( 'Questions or changes?', 'quote-invoice-manager' ); ?></h3>
				<p><?php esc_html_e( 'Leave a note for us — we will see it on your quote.', 'quote-invoice-manager' ); ?></p>
				<form method="post" action="">
					<?php wp_nonce_field( 'qim_customer_note_' . $quote_id, 'qim_note_nonce' ); ?>
					<textarea name="qim_customer_note" rows="3" style="width:100%;max-width:600px;padding:8px;" placeholder="<?php esc_attr_e( 'Type your message…', 'quote-invoice-manager' ); ?>"></textarea>
					<p><button type="submit" class="qim-btn" style="padding:8px 20px;cursor:pointer;"><?php esc_html_e( 'Send Note', 'quote-invoice-manager' ); ?></button></p>
				</form>
			</div>

			<div class="qim-actions" style="margin-top:24px;">
				<?php if ( QIM_Quote::is_approvable( $quote_id ) ) : ?>
					<form method="post">
						<?php wp_nonce_field( 'qim_client_action', 'qim_nonce' ); ?>
						<input type="hidden" name="quote_id" value="<?php echo esc_attr( $quote_id ); ?>" />
						<button type="submit" name="qim_action" value="approve" class="qim-btn qim-btn--approve" style="padding:10px 24px;cursor:pointer;">
							<?php esc_html_e( 'Approve Quote', 'quote-invoice-manager' ); ?>
						</button>
						<button type="submit" name="qim_action" value="decline" class="qim-btn qim-btn--decline" style="padding:10px 24px;cursor:pointer;">
							<?php esc_html_e( 'Decline', 'quote-invoice-manager' ); ?>
						</button>
					</form>
				<?php elseif ( QIM_Quote::STATUS_APPROVED === $status || QIM_Quote::STATUS_INVOICED === $status ) : ?>
					<?php $portal_url = QIM_Urls::portal_url(); ?>
					<p>
						<?php
						echo esc_html_e(
							'This quote has been approved' . ( QIM_Quote::STATUS_INVOICED === $status ? ' and invoiced' : '' ) . '. Your invoice is on its way — check your emails or',
							'quote-invoice-manager'
						);
						?>
						<?php if ( $portal_url ) : ?>
							<a href="<?php echo esc_url( $portal_url ); ?>"><?php esc_html_e( 'the invoices page', 'quote-invoice-manager' ); ?></a>
						<?php else : ?>
							<?php esc_html_e( 'the invoices page', 'quote-invoice-manager' ); ?>
						<?php endif; ?>
						<?php esc_html_e( 'for the payment link.', 'quote-invoice-manager' ); ?>
					</p>
				<?php elseif ( QIM_Quote::STATUS_DECLINED === $status ) : ?>
					<p><?php esc_html_e( 'This quote has been declined.', 'quote-invoice-manager' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Invoice document: details, items table, totals, pay button.
	 *
	 * @param WP_Post $invoice Invoice post.
	 * @param string  $title Display title (may differ from post_title when blank).
	 */
	private function render_invoice( $invoice, $title = '' ) {
		$invoice_id = $invoice->ID;
		$items      = get_post_meta( $invoice_id, '_qim_items', true );
		$items      = is_array( $items ) ? array_map( array( $this, 'normalise_item' ), $items ) : array();
		$totals     = $this->normalise_totals( QIM_Invoice::get_totals( $invoice_id ) );
		$status     = QIM_Invoice::get_status( $invoice_id );
		$client     = get_post_meta( $invoice_id, '_qim_client_name', true );
		$address    = get_post_meta( $invoice_id, '_qim_client_address', true );
		$number     = get_post_meta( $invoice_id, '_qim_number', true );
		// Read-only for the common path: never create orders during rendering
		// (a fatal here truncated the page mid-render — seen live on INV-0002).
		// Only attempt order creation when the invoice is unpaid and has no
		// order yet, and it is now guarded against throwables in v0.6.x.
		// Never fall back to the invoice permalink here: when no live payment
		// order exists the Pay button must not render at all.
		$pay_url = QIM_Invoice::get_pay_url( $invoice_id, false );
		if ( '' === $pay_url && QIM_Invoice::STATUS_UNPAID === $status && qim()->woocommerce->is_active() ) {
			try {
				$created = qim()->woocommerce->create_order_for_invoice( $invoice_id );
				if ( ! is_wp_error( $created ) ) {
					$pay_url = QIM_Invoice::get_pay_url( $invoice_id, false );
				}
			} catch ( Throwable $e ) { // phpcs:ignore
				$pay_url = '';
			}
		}
		?>
		<div class="qim-document">
			<header class="qim-doc-header">
				<h1><?php echo esc_html( $title ); ?></h1>
				<p class="qim-doc-meta">
					<?php if ( $number ) : ?>
						<strong><?php echo esc_html( $number ); ?></strong> &middot;
					<?php endif; ?>
					<span class="qim-badge qim-badge--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( ucfirst( $status ) ); ?></span>
					<?php if ( $client ) : ?>
						&middot; <?php echo esc_html( $client ); ?>
					<?php endif; ?>
				</p>
			</header>

			<?php if ( $address ) : ?>
				<div class="qim-doc-billto" style="margin:12px 0;color:#555;font-size:14px;">
					<strong><?php esc_html_e( 'Bill To', 'quote-invoice-manager' ); ?><?php echo $client ? ' — ' . esc_html( $client ) : ''; ?></strong>
					<div><?php echo nl2br( esc_html( $address ) ); ?></div>
				</div>
			<?php endif; ?>

			<?php if ( empty( $items ) ) : ?>
				<p><?php esc_html_e( 'No items on this invoice.', 'quote-invoice-manager' ); ?></p>
			<?php else : ?>
				<table class="qim-table" style="width:100%;border-collapse:collapse;">
					<thead>
						<tr>
							<th style="text-align:left;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Description', 'quote-invoice-manager' ); ?></th>
							<th style="text-align:right;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Qty', 'quote-invoice-manager' ); ?></th>
							<th style="text-align:right;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Price', 'quote-invoice-manager' ); ?></th>
							<th style="text-align:right;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Line Total', 'quote-invoice-manager' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $item ) : ?>
							<tr>
								<td style="border-bottom:1px solid #eee;padding:8px;"><?php echo esc_html( $item['description'] ); ?></td>
								<td style="text-align:right;border-bottom:1px solid #eee;padding:8px;"><?php echo esc_html( $item['qty'] ); ?></td>
								<td style="text-align:right;border-bottom:1px solid #eee;padding:8px;"><?php echo price( $item['price'] ); ?></td>
								<td style="text-align:right;border-bottom:1px solid #eee;padding:8px;"><?php echo price( $item['qty'] * $item['price'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
					<tfoot>
						<tr>
							<td colspan="3" style="text-align:right;padding:8px;"><?php esc_html_e( 'Subtotal', 'quote-invoice-manager' ); ?></td>
							<td style="text-align:right;padding:8px;"><?php echo price( $totals['subtotal'] ); ?></td>
						</tr>
						<?php if ( $totals['discount'] > 0 ) : ?>
							<tr>
								<td colspan="3" style="text-align:right;padding:8px;"><?php esc_html_e( 'Discount', 'quote-invoice-manager' ); ?></td>
								<td style="text-align:right;padding:8px;">-<?php echo price( $totals['discount'] ); ?></td>
							</tr>
						<?php endif; ?>
						<?php if ( $totals['tax'] > 0 ) : ?>
							<tr>
								<td colspan="3" style="text-align:right;padding:8px;"><?php esc_html_e( 'Tax', 'quote-invoice-manager' ); ?></td>
								<td style="text-align:right;padding:8px;"><?php echo price( $totals['tax'] ); ?></td>
							</tr>
						<?php endif; ?>
						<tr>
							<td colspan="3" style="text-align:right;padding:8px;"><strong><?php esc_html_e( 'Total', 'quote-invoice-manager' ); ?></strong></td>
							<td style="text-align:right;padding:8px;"><strong><?php echo price( $totals['total'] ); ?></strong></td>
						</tr>
					</tfoot>
				</table>
			<?php endif; ?>

			<div class="qim-actions" style="margin-top:24px;">
				<?php if ( QIM_Invoice::STATUS_UNPAID === $status && $pay_url ) : ?>
					<p>
						<a class="qim-btn qim-btn--pay" href="<?php echo esc_url( $pay_url ); ?>" style="display:inline-block;padding:10px 24px;text-decoration:none;">
							<?php esc_html_e( 'Pay Now', 'quote-invoice-manager' ); ?>
						</a>
					</p>
				<?php elseif ( QIM_Invoice::STATUS_PAID === $status ) : ?>
					<p><?php esc_html_e( 'This invoice has been paid. Thank you!', 'quote-invoice-manager' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Handle approve/decline POST on the quote page (nonce-protected).
	 *
	 * @param int $quote_id Quote ID.
	 */
	private function maybe_handle_action( $quote_id ) {
		if ( ! isset( $_POST['qim_action'], $_POST['qim_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['qim_nonce'] ), 'qim_client_action' ) ) {
			return;
		}
		if ( ! QIM_Quote::is_approvable( $quote_id ) ) {
			return;
		}

		$action = sanitize_key( $_POST['qim_action'] );
		if ( 'approve' === $action ) {
			QIM_Quote::set_status( $quote_id, QIM_Quote::STATUS_APPROVED );
			do_action( 'qim_quote_approved', $quote_id );
		} elseif ( 'decline' === $action ) {
			QIM_Quote::set_status( $quote_id, QIM_Quote::STATUS_DECLINED );
		}

		wp_safe_redirect( remove_query_arg( array( 'qim_action', 'quote_id', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Handle the customer notes form (token or nonce protected).
	 *
	 * @param int  $quote_id Quote ID.
	 * @param bool $has_key  Whether the request carries a valid access token.
	 */
	private function maybe_handle_customer_note( $quote_id, $has_key ) {
		if ( ! isset( $_POST['qim_customer_note'], $_POST['qim_note_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['qim_note_nonce'] ), 'qim_customer_note_' . $quote_id ) ) {
			return;
		}
		if ( ! $has_key && ! QIM_Emails::is_valid_key( $quote_id, isset( $_GET['qim_key'] ) ? sanitize_text_field( wp_unslash( $_GET['qim_key'] ) ) : '' ) ) {
			// Without a valid token, only logged-in users may post notes.
			if ( ! is_user_logged_in() ) {
				return;
			}
		}

		$note = sanitize_textarea_field( wp_unslash( $_POST['qim_customer_note'] ) );
		if ( '' === trim( $note ) ) {
			return;
		}

		$notes        = get_post_meta( $quote_id, '_qim_customer_notes', true );
		$notes        = is_array( $notes ) ? $notes : array();
		$notes[]      = array(
			'time'  => current_time( 'mysql' ),
			'text'  => $note,
			'email' => get_post_meta( $quote_id, '_qim_client_email', true ),
		);
		update_post_meta( $quote_id, '_qim_customer_notes', $notes );
	}
}