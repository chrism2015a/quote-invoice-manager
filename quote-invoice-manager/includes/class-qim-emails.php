<?php
/**
 * Customer emails: secure quote links, approve/decline, invoice + pay link.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends customer emails for the quote lifecycle.
 */
class QIM_Emails {

	public function __construct() {
		// Quote published → email customer with secure approve/decline link.
		add_action( 'transition_post_status', array( $this, 'maybe_send_on_publish' ), 10, 3 );

		// Safety net: quote saved with a client email (draft/publish/etc.) →
		// email once per revision, even if the publish transition was missed.
		add_action( 'save_post_qim_quote', array( $this, 'maybe_send_on_save' ), 20, 2 );

		// Quote approved (via page or email link) → generate invoice + email it.
		add_action( 'qim_quote_approved', array( $this, 'on_quote_approved' ), 10, 1 );

		// Surface fatal errors from our own code paths in wp-admin instead of
		// the generic "critical error" screen, so the cause is visible.
		add_action( 'admin_notices', array( $this, 'debug_notice' ) );
	}

	/**
	 * Show the last recorded QIM error (if any) as an admin notice.
	 */
	public function debug_notice() {
		$error = get_transient( 'qim_last_error' );
		if ( ! $error ) {
			return;
		}
		delete_transient( 'qim_last_error' );
		echo '<div class="notice notice-error"><p><strong>Quote &amp; Invoice Manager:</strong> ' . esc_html( $error ) . '</p></div>';
	}

	/**
	 * Show the recent email send log on the plugin settings screen.
	 */
	public function render_email_log() {
		$log = get_option( 'qim_email_log', array() );
		if ( empty( $log ) || ! is_array( $log ) ) {
			echo '<p><em>' . esc_html__( 'No emails have been attempted yet.', 'quote-invoice-manager' ) . '</em></p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:900px;">';
		echo '<thead><tr><th>' . esc_html__( 'When', 'quote-invoice-manager' ) . '</th><th>' . esc_html__( 'To', 'quote-invoice-manager' ) . '</th><th>' . esc_html__( 'Subject', 'quote-invoice-manager' ) . '</th><th>' . esc_html__( 'Result', 'quote-invoice-manager' ) . '</th></tr></thead><tbody>';
		foreach ( $log as $row ) {
			echo '<tr>';
			echo '<td>' . esc_html( $row['time'] ?? '' ) . '</td>';
			echo '<td>' . esc_html( $row['to'] ?? '' ) . '</td>';
			echo '<td>' . esc_html( $row['subj'] ?? '' ) . '</td>';
			if ( ! empty( $row['sent'] ) ) {
				echo '<td><span style="color:green;">' . esc_html__( 'handed to wp_mail', 'quote-invoice-manager' ) . '</span></td>';
			} else {
				echo '<td><span style="color:#b32d2e;font-weight:bold;">' . esc_html__( 'FAILED', 'quote-invoice-manager' ) . '</span><br/><small>' . esc_html( $row['error'] ?? '' ) . '</small></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( '"handed to wp_mail" means WordPress accepted the message for delivery — if it still never arrives, the problem is your hosting mail/SMTP setup (install WP Mail SMTP with real credentials).', 'quote-invoice-manager' ) . '</p>';
	}

	/**
	 * Record an error description for the admin debug notice.
	 *
	 * @param string $message What went wrong.
	 */
	public static function record_error( $message ) {
		set_transient( 'qim_last_error', $message, 5 * MINUTE_IN_SECONDS );

		// Mirror into the persistent email log so errors that happen outside
		// a send attempt (invoice creation, order creation) are still visible
		// on the settings screen after the admin notice has been dismissed.
		$log = get_option( 'qim_email_log', array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				'time'  => current_time( 'mysql' ),
				'to'    => __( '(internal)', 'quote-invoice-manager' ),
				'subj'  => __( 'Plugin error', 'quote-invoice-manager' ),
				'sent'  => false,
				'error' => $message,
			)
		);
		update_option( 'qim_email_log', array_slice( $log, 0, 20 ) );
	}

	/**
	 * Send the quote email the first time a quote is published and has a client email.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status.
	 * @param WP_Post $post       Post object.
	 */
	public function maybe_send_on_publish( $new_status, $old_status, $post ) {
		if ( QIM_Quote::POST_TYPE !== $post->post_type || 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}

		$email = get_post_meta( $post->ID, '_qim_client_email', true );
		if ( ! is_email( $email ) ) {
			return;
		}

		$flags = (array) qim()->settings->get( 'emails', array() );
		if ( empty( $flags['quote_created'] ) ) {
			return;
		}

		$this->send_quote_email( $post->ID );
	}

	/**
	 * Safety net: whenever a quote is saved (including the auto-draft created
	 * by the block editor), email the client if we have an address, the toggle
	 * is on, and we haven't emailed this version yet. Catches quotes that were
	 * never "published" through the normal flow.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function maybe_send_on_save( $post_id, $post ) {
		if ( QIM_Quote::POST_TYPE !== $post->post_type ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! in_array( $post->post_status, array( 'publish', 'draft', 'pending', 'private' ), true ) ) {
			return;
		}

		$email = get_post_meta( $post_id, '_qim_client_email', true );
		if ( ! is_email( $email ) ) {
			return;
		}

		$flags = (array) qim()->settings->get( 'emails', array() );
		if ( empty( $flags['quote_created'] ) ) {
			return;
		}

		// Only once per modified revision, so editing items doesn't spam.
		$emailed_for = get_post_meta( $post_id, '_qim_emailed_rev', true );
		if ( $emailed_for === (string) $post->post_modified_gmt ) {
			return;
		}

		if ( $this->send_quote_email( $post_id ) ) {
			update_post_meta( $post_id, '_qim_emailed_rev', $post->post_modified_gmt );
		}
	}

	/**
	 * Secure link for a quote or invoice: permalink + secret access token.
	 *
	 * The token is stored in post meta; anyone holding the full URL can view
	 * the document, so it acts as the client's credential.
	 *
	 * @param int $post_id Quote or invoice ID.
	 * @return string
	 */
	public static function secure_link( $post_id ) {
		// Pretty portal URL: /my-quotes/quotes/<uid>/?qim_key=<token>
		$link = add_query_arg( 'qim_key', self::token_for( $post_id ), QIM_Urls::document_url( $post_id ) );

		// When the portal page exists but the document URL fell back to a raw
		// permalink, route through the portal page instead so unregistered
		// visitors get the registration flow.
		$portal_page = (int) get_option( 'qim_portal_page_id', 0 );
		if ( $portal_page && 'publish' === get_post_status( $portal_page )
			&& false === strpos( $link, (string) get_permalink( $portal_page ) ) ) {
			$link = add_query_arg(
				array(
					'qim_portal'  => '1',
					'qim_doc'     => $post_id,
					'qim_key'     => self::token_for( $post_id ),
					'redirect_to' => QIM_Urls::document_url( $post_id ),
				),
				get_permalink( $portal_page )
			);
		}

		return $link;
	}

	/**
	 * Validate a qim_key token against a quote or invoice.
	 *
	 * @param int    $post_id Quote or invoice ID.
	 * @param string $key     Token from the query string.
	 * @return bool
	 */
	public static function is_valid_key( $post_id, $key ) {
		$token = get_post_meta( $post_id, '_qim_access_token', true );
		return $token && is_string( $key ) && hash_equals( $token, $key );
	}

	/**
	 * Get (or lazily create) the access token for a quote or invoice.
	 *
	 * @param int $post_id Quote or invoice ID.
	 * @return string
	 */
	private static function token_for( $post_id ) {
		$token = get_post_meta( $post_id, '_qim_access_token', true );
		if ( ! $token ) {
			$token           = substr( wp_hash( 'qim_access_' . $post_id . '|' . wp_generate_password( 16, false, false ), 'nonce' ), 0, 32 );
			update_post_meta( $post_id, '_qim_access_token', $token );
		}
		return $token;
	}

	/**
	 * Build a one-click action URL (approve/decline) for a quote.
	 *
	 * @param int    $quote_id Quote ID.
	 * @param string $action   'approve'|'decline'.
	 * @return string
	 */
	public static function action_url( $quote_id, $action ) {
		return add_query_arg(
			array(
				'qim_key'    => self::token_for( $quote_id ),
				'qim_action' => sanitize_key( $action ),
				'_wpnonce'   => wp_create_nonce( 'qim_client_action_' . $quote_id ),
			),
			QIM_Urls::document_url( $quote_id )
		);
	}

	/**
	 * Compose and send the quote email.
	 *
	 * @param int $quote_id Quote ID.
	 * @return bool Whether the mail was attempted.
	 */
	public function send_quote_email( $quote_id ) {
		$email = get_post_meta( $quote_id, '_qim_client_email', true );
		if ( ! is_email( $email ) ) {
			return false;
		}

		$settings = qim()->settings;
		$client   = get_post_meta( $quote_id, '_qim_client_name', true );
		$client   = $client ? $client : __( 'there', 'quote-invoice-manager' );
		$totals   = QIM_Quote::get_totals( $quote_id );
		$number   = get_post_meta( $quote_id, '_qim_number', true );

		$url     = self::secure_link( $quote_id );
		$approve = self::action_url( $quote_id, 'approve' );
		$decline = self::action_url( $quote_id, 'decline' );

		$subject = sprintf(
			/* translators: %s: quote number */
			__( 'Your quote %s is ready for review', 'quote-invoice-manager' ),
			$number
		);

		$lines = array();
		foreach ( QIM_Quote::get_items( $quote_id ) as $item ) {
			$item = is_array( $item ) ? $item : array();
			$desc = isset( $item['description'] ) ? (string) $item['description'] : '';
			$qty  = isset( $item['qty'] ) ? (float) $item['qty'] : 0;
			$prc  = isset( $item['price'] ) ? (float) $item['price'] : 0;
			$lines[] = sprintf(
				'%1$s &times; %2$s = %3$s',
				esc_html( $desc ),
				esc_html( $qty ),
				self::price_html( $qty * $prc )
			);
		}

		$business = $settings->get( 'business_name', get_bloginfo( 'name' ) );

		$address = get_post_meta( $quote_id, '_qim_client_address', true );

		$html  = '<div style="font-family:sans-serif;max-width:600px;margin:0 auto;">';
		$html .= '<h2>' . esc_html( sprintf( __( 'Quote %s', 'quote-invoice-manager' ), $number ) ) . '</h2>';
		$html .= '<p>' . esc_html( sprintf( __( 'Hello %s,', 'quote-invoice-manager' ), $client ) ) . '</p>';
		if ( $address ) {
			$html .= '<p style="color:#666;font-size:13px;margin:0 0 12px;">' . esc_html( sprintf( __( 'Bill to: %s', 'quote-invoice-manager' ), $client ) ) . '<br/>' . nl2br( esc_html( $address ) ) . '</p>';
		}
		$html .= '<p>' . esc_html__( 'Thank you for your enquiry. Please review your quote below.', 'quote-invoice-manager' ) . '</p>';

		if ( $lines ) {
			$html .= '<table cellpadding="6" style="border-collapse:collapse;width:100%;">';
			foreach ( $lines as $line ) {
				$html .= '<tr><td style="border-bottom:1px solid #eee;">' . $line . '</td></tr>';
			}
			$html .= '<tr><td style="text-align:right;"><strong>' . esc_html__( 'Total:', 'quote-invoice-manager' ) . '</strong> ' . self::price_html( $totals['total'] ) . '</td></tr>';
			$html .= '</table>';
		}

		$html .= '<p style="margin:24px 0;">';
		$html .= '<a href="' . esc_url( $approve ) . '" style="display:inline-block;background:#008a20;color:#fff;padding:12px 28px;text-decoration:none;border-radius:4px;font-weight:bold;">' . esc_html__( 'Accept Quote', 'quote-invoice-manager' ) . '</a>&nbsp;&nbsp;';
		$html .= '<a href="' . esc_url( $decline ) . '" style="display:inline-block;background:#a00;color:#fff;padding:12px 28px;text-decoration:none;border-radius:4px;font-weight:bold;">' . esc_html__( 'Decline', 'quote-invoice-manager' ) . '</a>';
		$html .= '</p>';

		$html .= '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'View the full quote online', 'quote-invoice-manager' ) . '</a></p>';

		$notes = get_post_meta( $quote_id, '_qim_notes', true );
		if ( $notes ) {
			$html .= '<h3>' . esc_html__( 'Notes & Terms', 'quote-invoice-manager' ) . '</h3><p>' . wp_kses_post( wpautop( $notes ) ) . '</p>';
		}

		$html .= '<p style="color:#666;font-size:12px;">' . esc_html( $business ) . '</p>';
		$html .= '</div>';

		return $this->send( $email, $subject, $html );
	}

	/**
	 * On quote approval: create the invoice, its WooCommerce order, and email
	 * the customer the payment link.
	 *
	 * @param int $quote_id Quote ID.
	 */
	public function on_quote_approved( $quote_id ) {
		$existing = get_posts(
			array(
				'post_type'      => QIM_Invoice::POST_TYPE,
				'posts_per_page' => 1,
				'meta_key'       => '_qim_quote_id',
				'meta_value'     => $quote_id,
				'fields'         => 'ids',
			)
		);
		if ( ! empty( $existing ) ) {
			return;
		}

		// The invoice CPT is always registered (since 0.7.2 the WooCommerce check
		// was dropped so quotes stay approvable even when Woo is deactivated); this
		// guard only fires if registration was somehow bypassed.
		if ( ! post_type_exists( QIM_Invoice::POST_TYPE ) ) {
			self::record_error(
				sprintf(
					/* translators: %s: quote number */
					__( 'Could not create an invoice for quote %s — the Invoice post type is not registered.', 'quote-invoice-manager' ),
					get_post_meta( $quote_id, '_qim_number', true )
				)
			);
			return;
		}

		$invoice_id = QIM_Invoice::create_from_quote( $quote_id );
		if ( is_wp_error( $invoice_id ) ) {
			self::record_error(
				sprintf(
					/* translators: 1: error code, 2: error message */
					__( 'Invoice creation failed: %1$s — %2$s', 'quote-invoice-manager' ),
					$invoice_id->get_error_code(),
					$invoice_id->get_error_message()
				)
			);
			return;
		}

		$this->send_invoice_email( $invoice_id );
	}

	/**
	 * Compose and send the invoice email with the WooCommerce pay link.
	 *
	 * @param int $invoice_id Invoice ID.
	 * @return bool Whether the mail was attempted.
	 */
	public function send_invoice_email( $invoice_id ) {
		$email = get_post_meta( $invoice_id, '_qim_client_email', true );
		if ( ! is_email( $email ) ) {
			return false;
		}

		$settings = qim()->settings;
		$number   = get_post_meta( $invoice_id, '_qim_number', true );
		$totals   = QIM_Invoice::get_totals( $invoice_id );
		$client   = get_post_meta( $invoice_id, '_qim_client_name', true );
		$client   = $client ? $client : __( 'there', 'quote-invoice-manager' );
		// false: only a real WooCommerce checkout URL may go out by email — never
		// the invoice permalink, which the portal gates behind login/registration.
		$pay_url  = QIM_Invoice::get_pay_url( $invoice_id, false );
		// Emails are the primary way customers reach the Pay button: make sure a
		// payable order exists (created lazily by get_pay_url when missing) and
		// fall back to the invoice permalink only if order creation is impossible.
		if ( '' === $pay_url && qim()->woocommerce->is_active() ) {
			$created = qim()->woocommerce->create_order_for_invoice( $invoice_id );
			if ( ! is_wp_error( $created ) ) {
				$pay_url = QIM_Invoice::get_pay_url( $invoice_id, false );
			}
		}
		if ( '' === $pay_url ) {
			$pay_url = QIM_Urls::document_url( $invoice_id );
			if ( '' === $pay_url ) {
				$pay_url = get_permalink( $invoice_id );
			}
		}
		$due      = get_post_meta( $invoice_id, '_qim_due_date', true );

		$subject = sprintf(
			/* translators: %s: invoice number */
			__( 'Invoice %s — payment details', 'quote-invoice-manager' ),
			$number
		);

		$business = $settings->get( 'business_name', get_bloginfo( 'name' ) );
		$address  = get_post_meta( $invoice_id, '_qim_client_address', true );

		$html  = '<div style="font-family:sans-serif;max-width:600px;margin:0 auto;">';
		$html .= '<h2>' . esc_html( sprintf( __( 'Invoice %s', 'quote-invoice-manager' ), $number ) ) . '</h2>';
		$html .= '<p>' . esc_html( sprintf( __( 'Hello %s,', 'quote-invoice-manager' ), $client ) ) . '</p>';
		if ( $address ) {
			$html .= '<p style="color:#666;font-size:13px;margin:0 0 12px;">' . esc_html( sprintf( __( 'Bill to: %s', 'quote-invoice-manager' ), $client ) ) . '<br/>' . nl2br( esc_html( $address ) ) . '</p>';
		}
		$html .= '<p>' . esc_html__( 'Your quote has been accepted — thank you! Your invoice is now available for payment.', 'quote-invoice-manager' ) . '</p>';
		$html .= '<p><strong>' . esc_html__( 'Amount due:', 'quote-invoice-manager' ) . '</strong> ' . self::price_html( $totals['total'] ) . '</p>';

		if ( $due ) {
			$html .= '<p>' . esc_html( sprintf( __( 'Due by %s', 'quote-invoice-manager' ), $due ) ) . '</p>';
		}

		$html .= '<p style="margin:24px 0;"><a href="' . esc_url( $pay_url ) . '" style="display:inline-block;background:#7f54b3;color:#fff;padding:12px 28px;text-decoration:none;border-radius:4px;font-weight:bold;">' . esc_html__( 'Pay Securely Now', 'quote-invoice-manager' ) . '</a></p>';
		$html .= '<p><a href="' . esc_url( self::secure_link( $invoice_id ) ) . '">' . esc_html__( 'View the invoice online', 'quote-invoice-manager' ) . '</a></p>';
		$html .= '<p style="color:#666;font-size:12px;">' . esc_html( $business ) . '</p>';
		$html .= '</div>';

		return $this->send( $email, $subject, $html );
	}

	/**
	 * price() returns HTML (wc_price); keep only safe markup for email clients.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private static function price_html( $amount ) {
		return wp_kses(
			price( $amount ),
			array(
				'span' => array(
					'class'     => array(),
					'translate' => array(),
					'dir'       => array(),
				),
				'bdi'  => array(),
			)
		);
	}

	/**
	 * Low-level mailer. Records the outcome so failures are visible in wp-admin.
	 *
	 * @param string $to      Recipient email.
	 * @param string $subject Subject line.
	 * @param string $html    HTML body.
	 * @return bool
	 */
	private function send( $to, $subject, $html ) {
		$from_email = sanitize_email( qim()->settings->get( 'business_email', get_option( 'admin_email' ) ) );
		$from_name  = qim()->settings->get( 'business_name', get_bloginfo( 'name' ) );

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
		);
		if ( $from_email && is_email( $from_email ) ) {
			// Explicit From: many hosts reject mail when the envelope sender
			// (www-data@host) doesn't match the domain; a proper From on our
			// own domain is the single most effective fix without SMTP.
			$headers[] = 'From: ' . $this->encode_header( $from_name ) . ' <' . $from_email . '>';
		}
		if ( $from_email && is_email( $from_email ) ) {
			$headers[] = 'Reply-To: ' . $from_email;
		}

		// Capture why wp_mail() failed, if it did.
		$error   = null;
		$capture = static function ( $phpmailer ) use ( &$error ) {
			$error = $phpmailer->ErrorInfo;
		};
		add_action( 'phpmailer_init', $capture );

		$sent = wp_mail( $to, $subject, $html, $headers );

		remove_action( 'phpmailer_init', $capture );

		// Persistent log so mail behaviour can be diagnosed without admin notices.
		$log = get_option( 'qim_email_log', array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				'time'  => current_time( 'mysql' ),
				'to'    => $to,
				'subj'  => $subject,
				'sent'  => (bool) $sent,
				'error' => $sent ? '' : ( $error ? $error : 'wp_mail() returned false with no detail' ),
			)
		);
		update_option( 'qim_email_log', array_slice( $log, 0, 20 ) );

		if ( ! $sent ) {
			// Transient-only (no record_error()): the persistent log already
			// has this exact failure from send(), and record_error() would
			// add a duplicate row.
			set_transient(
				'qim_last_error',
				sprintf(
					/* translators: 1: recipient address, 2: error detail */
					__( 'Email to %1$s was not sent: %2$s. Check your mail/SMTP setup (WP Mail SMTP plugin recommended).', 'quote-invoice-manager' ),
					$to,
					$error ? $error : 'no detail from the mailer'
				),
				5 * MINUTE_IN_SECONDS
			);
		}

		return $sent;
	}

	/**
	 * RFC 2047-encode a display name for email headers.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	private function encode_header( $name ) {
		$name = (string) $name;
		if ( '' === $name ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		return function_exists( 'mb_encode_mimeheader' ) ? mb_encode_mimeheader( $name ) : $name;
	}
}