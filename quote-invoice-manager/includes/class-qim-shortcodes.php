<?php
/**
 * Front-end shortcodes: quote list, quote view + approve, invoice pay.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shortcodes for the client-facing side of the workflow.
 */
class QIM_Shortcodes {

	public function __construct() {
		add_action( 'init', array( $this, 'register' ) );
		add_action( 'init', array( $this, 'handle_actions' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
	}

	public function register() {
		add_shortcode( 'qim_quotes', array( $this, 'render_quotes_list' ) );
		add_shortcode( 'qim_quote', array( $this, 'render_quote_view' ) );
		add_shortcode( 'qim_invoice', array( $this, 'render_invoice_view' ) );
	}

	public function assets() {
		wp_register_style( 'qim', QIM_URL . 'assets/css/qim.css', array(), QIM_VERSION );
		wp_enqueue_style( 'qim' );
	}

	/**
	 * Handle approve / decline POST actions (nonce-protected).
	 */
	public function handle_actions() {
		if ( ! isset( $_POST['qim_action'] ) || ! isset( $_POST['qim_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['qim_nonce'] ), 'qim_client_action' ) ) {
			return;
		}

		$quote_id = isset( $_POST['quote_id'] ) ? absint( $_POST['quote_id'] ) : 0;
		$action   = sanitize_key( $_POST['qim_action'] );

		if ( ! $quote_id || ! current_user_can( 'read' ) ) {
			return;
		}

		if ( 'approve' === $action && QIM_Quote::is_approvable( $quote_id ) ) {
			QIM_Quote::set_status( $quote_id, QIM_Quote::STATUS_APPROVED );
			do_action( 'qim_quote_approved', $quote_id );
			$this->notify(
				'quote_approved',
				get_post_meta( $quote_id, '_qim_client_email', true ),
				sprintf(
					/* translators: %s: quote title */
					__( 'Your quote "%s" has been approved. An invoice will follow shortly.', 'quote-invoice-manager' ),
					get_the_title( $quote_id )
				)
			);
		} elseif ( 'decline' === $action && QIM_Quote::is_approvable( $quote_id ) ) {
			QIM_Quote::set_status( $quote_id, QIM_Quote::STATUS_DECLINED );
		}

		wp_safe_redirect( remove_query_arg( array( 'qim_action', 'quote_id', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * [qim_quotes] — list the current user's quotes.
	 *
	 * @return string HTML.
	 */
	public function render_quotes_list() {
		$user_id = get_current_user_id();
		$quotes  = get_posts(
			array(
				'post_type'      => QIM_Quote::POST_TYPE,
				'posts_per_page' => 50,
				'meta_key'       => '_qim_client_id',
				'meta_value'     => $user_id,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);

		ob_start();
		if ( empty( $quotes ) ) {
			echo '<p>' . esc_html__( 'You have no quotes yet.', 'quote-invoice-manager' ) . '</p>';
		} else {
			echo '<table class="qim-table"><thead><tr>';
			echo '<th>' . esc_html__( 'Number', 'quote-invoice-manager' ) . '</th>';
			echo '<th>' . esc_html__( 'Title', 'quote-invoice-manager' ) . '</th>';
			echo '<th>' . esc_html__( 'Total', 'quote-invoice-manager' ) . '</th>';
			echo '<th>' . esc_html__( 'Status', 'quote-invoice-manager' ) . '</th>';
			echo '<th></th></tr></thead><tbody>';
			foreach ( $quotes as $quote ) {
				$totals = QIM_Quote::get_totals( $quote->ID );
				echo '<tr>';
				echo '<td>' . esc_html( get_post_meta( $quote->ID, '_qim_number', true ) ) . '</td>';
				echo '<td><a href="' . esc_url( add_query_arg( array( 'quote' => $quote->ID ), get_permalink( qim_quotes_page_id() ) ) ) . '">' . esc_html( $quote->post_title ) . '</a></td>';
				echo '<td>' . price( $totals['total'] ) . '</td>';
				echo '<td>' . QIM_Quote::status_badge( $quote->ID ) . '</td>';
				echo '<td><a class="qim-btn" href="' . esc_url( add_query_arg( array( 'quote' => $quote->ID ), get_permalink( qim_quotes_page_id() ) ) ) . '">' . esc_html__( 'View', 'quote-invoice-manager' ) . '</a></td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}
		return ob_get_clean();
	}

	/**
	 * [qim_quote id="123"] — view a quote with Approve / Decline buttons.
	 *
	 * @param array $atts Shortcode attrs.
	 * @return string HTML.
	 */
	public function render_quote_view( $atts ) {
		if ( ! QIM_License::is_licensed() ) {
			return '<div class="qim-portal-notice"><p>' . esc_html( QIM_License::visitor_message() ) . '</p></div>';
		}

		$atts    = shortcode_atts( array( 'id' => isset( $_GET['quote'] ) ? absint( $_GET['quote'] ) : 0 ), $atts, 'qim_quote' );
		$quote_id = absint( $atts['id'] );
		$quote    = get_post( $quote_id );

		if ( ! $quote || QIM_Quote::POST_TYPE !== $quote->post_type ) {
			return '<p>' . esc_html__( 'Quote not found.', 'quote-invoice-manager' ) . '</p>';
		}

		$items  = QIM_Quote::get_items( $quote_id );
		$totals = QIM_Quote::get_totals( $quote_id );
		$status = QIM_Quote::get_status( $quote_id );

		ob_start();
		?>
		<div class="qim-document">
			<h2><?php echo esc_html( $quote->post_title ); ?></h2>
			<p><?php echo QIM_Quote::status_badge( $quote_id ); ?></p>
			<div class="qim-doc-content"><?php echo wpautop( wp_kses_post( $quote->post_content ) ); ?></div>

			<table class="qim-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Description', 'quote-invoice-manager' ); ?></th>
						<th><?php esc_html_e( 'Qty', 'quote-invoice-manager' ); ?></th>
						<th><?php esc_html_e( 'Price', 'quote-invoice-manager' ); ?></th>
						<th><?php esc_html_e( 'Line Total', 'quote-invoice-manager' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $items as $item ) : ?>
						<tr>
							<td><?php echo esc_html( $item['description'] ); ?></td>
							<td><?php echo esc_html( $item['qty'] ); ?></td>
							<td><?php echo price( $item['price'] ); ?></td>
							<td><?php echo price( $item['qty'] * $item['price'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr><td colspan="3"><?php esc_html_e( 'Subtotal', 'quote-invoice-manager' ); ?></td><td><?php echo price( $totals['subtotal'] ); ?></td></tr>
					<?php if ( $totals['discount'] > 0 ) : ?>
						<tr><td colspan="3"><?php esc_html_e( 'Discount', 'quote-invoice-manager' ); ?></td><td>-<?php echo price( $totals['discount'] ); ?></td></tr>
					<?php endif; ?>
					<?php if ( $totals['tax'] > 0 ) : ?>
						<tr><td colspan="3"><?php esc_html_e( 'Tax', 'quote-invoice-manager' ); ?></td><td><?php echo price( $totals['tax'] ); ?></td></tr>
					<?php endif; ?>
					<tr class="qim-total-row"><td colspan="3"><strong><?php esc_html_e( 'Total', 'quote-invoice-manager' ); ?></strong></td><td><strong><?php echo price( $totals['total'] ); ?></strong></td></tr>
				</tfoot>
			</table>

			<?php if ( ! empty( $quote->post_content ) ) : ?>
				<div class="qim-notes"><?php echo wpautop( wp_kses_post( get_post_meta( $quote_id, '_qim_notes', true ) ) ); ?></div>
			<?php endif; ?>

			<?php if ( QIM_Quote::is_approvable( $quote_id ) ) : ?>
				<form method="post" class="qim-actions">
					<?php wp_nonce_field( 'qim_client_action', 'qim_nonce' ); ?>
					<input type="hidden" name="quote_id" value="<?php echo esc_attr( $quote_id ); ?>" />
					<button type="submit" name="qim_action" value="approve" class="qim-btn qim-btn--approve">
						<?php esc_html_e( 'Approve Quote', 'quote-invoice-manager' ); ?>
					</button>
					<button type="submit" name="qim_action" value="decline" class="qim-btn qim-btn--decline">
						<?php esc_html_e( 'Decline', 'quote-invoice-manager' ); ?>
					</button>
				</form>
			<?php elseif ( QIM_Quote::STATUS_INVOICED === $status || QIM_Quote::STATUS_APPROVED === $status ) : ?>
				<?php $portal_url = QIM_Urls::portal_url(); ?>
				<p>
					<?php esc_html_e( 'This quote has been approved.', 'quote-invoice-manager' ); ?>
					<?php if ( $portal_url ) : ?>
						<a href="<?php echo esc_url( $portal_url ); ?>"><?php esc_html_e( 'View your invoices', 'quote-invoice-manager' ); ?></a>
						<?php esc_html_e( 'for the payment link.', 'quote-invoice-manager' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'Check your invoices for the payment link.', 'quote-invoice-manager' ); ?>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * [qim_invoice id="123"] — invoice view with Pay button.
	 *
	 * @param array $atts Shortcode attrs.
	 * @return string HTML.
	 */
	public function render_invoice_view( $atts ) {
		if ( ! QIM_License::is_licensed() ) {
			return '<div class="qim-portal-notice"><p>' . esc_html( QIM_License::visitor_message() ) . '</p></div>';
		}

		$atts       = shortcode_atts( array( 'id' => isset( $_GET['invoice'] ) ? absint( $_GET['invoice'] ) : 0 ), $atts, 'qim_invoice' );
		$invoice_id = absint( $atts['id'] );
		$invoice    = get_post( $invoice_id );

		if ( ! $invoice || QIM_Invoice::POST_TYPE !== $invoice->post_type ) {
			return '<p>' . esc_html__( 'Invoice not found.', 'quote-invoice-manager' ) . '</p>';
		}

		$totals = QIM_Invoice::get_totals( $invoice_id );
		$status = QIM_Invoice::get_status( $invoice_id );

		ob_start();
		?>
		<div class="qim-document">
			<h2><?php echo esc_html( $invoice->post_title ); ?></h2>
			<p>
				<?php esc_html_e( 'Status:', 'quote-invoice-manager' ); ?>
				<span class="qim-badge qim-badge--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( ucfirst( $status ) ); ?></span>
			</p>

			<table class="qim-table">
				<tfoot>
					<tr class="qim-total-row">
						<td><strong><?php esc_html_e( 'Amount Due', 'quote-invoice-manager' ); ?></strong></td>
						<td><strong><?php echo price( $totals['total'] ); ?></strong></td>
					</tr>
				</tfoot>
			</table>

			<?php
			// Never fall back to the invoice permalink: a pay URL that redirects
			// to the portal register form is worse than no button.
			// Read-only for the common path: only create an order when the invoice
			// is unpaid and has none yet, and never let a failure abort the page.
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
			<?php if ( QIM_Invoice::STATUS_UNPAID === $status ) : ?>
				<p>
					<?php if ( $pay_url ) : ?>
						<a class="qim-btn qim-btn--pay" href="<?php echo esc_url( $pay_url ); ?>">
							<?php esc_html_e( 'Pay Now', 'quote-invoice-manager' ); ?>
						</a>
					<?php else : ?>
						<span class="qim-btn qim-btn--pay qim-btn--disabled" style="opacity:0.5;cursor:not-allowed;" title="<?php esc_attr_e( 'No payment order is available for this invoice yet.', 'quote-invoice-manager' ); ?>">
							<?php esc_html_e( 'Pay Now', 'quote-invoice-manager' ); ?>
						</span>
					<?php endif; ?>
				</p>
			<?php else : ?>
				<p><?php esc_html_e( 'This invoice has been paid. Thank you!', 'quote-invoice-manager' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Send a simple email notification when configured.
	 *
	 * @param string $type    Email key (quote_created|quote_approved|invoice_paid).
	 * @param string $to      Recipient email.
	 * @param string $message Body.
	 */
	private function notify( $type, $to, $message ) {
		$settings = qim()->settings;
		$emails   = $settings->get( 'emails', array() );
		if ( empty( $emails[ $type ] ) || ! $to ) {
			return;
		}
		wp_mail( $to, sprintf( '[%s] %s', get_bloginfo( 'name' ), $message ), $message );
	}
}

/**
 * Resolve the page ID holding the [qim_quotes] shortcode.
 *
 * @return int
 */
function qim_quotes_page_id() {
	$cached = get_option( 'qim_quotes_page_id' );
	if ( $cached ) {
		return (int) $cached;
	}

	$pages = get_pages( array( 'meta_key' => '_qim_quotes_page', 'meta_value' => 1 ) );
	if ( ! empty( $pages ) ) {
		$id = (int) $pages[0]->ID;
		update_option( 'qim_quotes_page_id', $id );
		return $id;
	}

	return 0;
}