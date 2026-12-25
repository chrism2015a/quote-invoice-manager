<?php
/**
 * Customer portal: login/registration gated area listing the logged-in
 * customer's quotes and invoices.
 *
 * Authentication uses WordPress user accounts. When a quote is generated
 * for an email that has no account yet, clicking the quote link starts a
 * registration flow: after registering (or logging in), the visitor lands
 * back on the quote/invoice they came from.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Portal shortcodes and handlers.
 */
class QIM_Portal {

	const NONCE_PREFIX = 'qim_portal_';

	public function __construct() {
		add_shortcode( 'qim_portal', array( $this, 'render_portal' ) );
		// Form posts/links arrive on the portal page; handle them before the
		// theme renders anything.
		// Login/register must run before the email-link handler and document
		// gating: a portal form POST carries redirect_to=<doc URL>, and the
		// email-link handler's registration redirect would otherwise discard it.
		add_action( 'template_redirect', array( $this, 'maybe_handle_login' ), 1 );
		add_action( 'template_redirect', array( $this, 'maybe_handle_register' ), 2 );
		add_action( 'template_redirect', array( $this, 'maybe_handle_email_link' ), 3 );
		// WooCommerce order-pay (?key=wc_order_...) on a document URL must reach the
		// real checkout payment page, not the portal gate. Runs before the gate so a
		// stale pay link that still points at a document URL is forwarded to payment.
		add_action( 'template_redirect', array( $this, 'maybe_handle_order_pay_key' ), 3 );
		add_action( 'template_redirect', array( $this, 'maybe_handle_logout' ) );
		add_action( 'template_redirect', array( $this, 'gate_document_pages' ), 4 );
		// Pretty URLs: /my-quotes/quotes/<uid>/ and /my-quotes/invoices/<uid>/.
		// Runs on parse_request (before the query is built) so a routed
		// document becomes the queried object and the normal document flow
		// (render + gating) takes over — no separate routing, no redirect loops.
		add_filter( 'parse_request', array( $this, 'maybe_route_document' ), 20 );
		add_filter( 'woocommerce_registration_generate_username', '__return_false' );
	}

	/**
	 * When QIM_Urls matched a pretty document URL, make that document the
	 * queried object so the standard renderer/gating path serves it.
	 *
	 * @param WP $wp Main query object.
	 * @return WP
	 */
	public function maybe_route_document( $wp ) {
		$doc_id = isset( $wp->query_vars['qim_doc_route'] ) ? absint( $wp->query_vars['qim_doc_route'] ) : 0;
		if ( ! $doc_id ) {
			return $wp;
		}

		$doc = get_post( $doc_id );
		if ( ! $doc ) {
			return $wp;
		}

		$wp->query_vars['p']         = $doc_id;
		$wp->query_vars['pagename']  = '';
		$wp->queried_object    = $doc;
		$wp->queried_object_id = $doc_id;

		return $wp;
	}

	/**
	 * 403 for documents the visitor may not see.
	 */
	private function denied() {
		status_header( 403 );
		echo '<p>' . esc_html__( 'You do not have permission to view this document.', 'quote-invoice-manager' ) . '</p>';
	}

	/**
	 * Handle emailed portal links: /portal-page/?qim_portal=1&qim_doc=<id>&qim_key=<token>&redirect_to=<url>
	 *
	 * - Valid token + logged in           → go straight to the document.
	 * - Valid token + not logged in       → registration with email prefilled,
	 *                                       returning to the document afterwards.
	 * - One-click approve/decline params  → passed through untouched.
	 */
	public function maybe_handle_email_link() {
		if ( ! isset( $_GET['qim_portal'], $_GET['qim_doc'] ) ) {
			return;
		}
		$doc_id = absint( $_GET['qim_doc'] );
		$key    = sanitize_text_field( wp_unslash( $_GET['qim_key'] ?? '' ) );
		$dest   = $this->safe_return( $_GET['redirect_to'] ?? '' );

		if ( ! $doc_id || ! QIM_Emails::is_valid_key( $doc_id, $key ) ) {
			return; // Fall through to normal portal rendering.
		}

		// One-click approve/decline: hand the whole query string to the document.
		if ( isset( $_GET['qim_action'] ) ) {
			wp_safe_redirect( add_query_arg( wp_unslash( $_GET ), QIM_Urls::document_url( $doc_id ) ) );
			exit;
		}

		if ( is_user_logged_in() ) {
			wp_safe_redirect( $dest ? $dest : QIM_Urls::document_url( $doc_id ) );
			exit;
		}

		// No account yet: start authentication, prefilled, returning to the doc.
		// If the email already has an account, send them to log in instead —
		// the registration form would only bounce them back with an error.
		$email = get_post_meta( $doc_id, '_qim_client_email', true );
		$name  = get_post_meta( $doc_id, '_qim_client_name', true );
		$view  = $email && $this->user_for_email( $email ) ? 'login' : 'register';
		$args  = array(
			'qim_view'    => $view,
			'redirect_to' => $dest ? $dest : QIM_Urls::document_url( $doc_id ),
		);
		if ( $email ) {
			$args['email'] = $email;
		}
		if ( $name ) {
			$args['qim_name'] = $name;
		}
		wp_safe_redirect( add_query_arg( $args, $this->portal_page_url() ) );
		exit;
	}

	/**
	 * Forward a WooCommerce order-pay request (?key=wc_order_...) that lands on a
	 * quote/invoice document URL to the order's real checkout payment page.
	 *
	 * Old/legacy pay links sometimes point at the document permalink instead of the
	 * order-pay endpoint. Without this, the document gate would bounce the customer
	 * to the portal login instead of letting them pay. The key must resolve to a
	 * payable order linked to this document; otherwise we fall through to normal
	 * gating.
	 */
	public function maybe_handle_order_pay_key() {
		if ( is_admin() || ! isset( $_GET['key'] ) ) {
			return;
		}
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$queried = get_queried_object();
		if ( ! $queried instanceof WP_Post ) {
			return;
		}
		if ( ! in_array( $queried->post_type, array( QIM_Quote::POST_TYPE, QIM_Invoice::POST_TYPE ), true ) ) {
			return;
		}

		$key = sanitize_text_field( wp_unslash( $_GET['key'] ) );
		if ( '' === $key || 0 !== strpos( $key, 'wc_order_' ) ) {
			return;
		}

		$order = $this->order_for_pay_key( $queried, $key );
		if ( ! $order ) {
			return; // No matching payable order — let normal gating handle it.
		}

		$pay_url = $order->get_checkout_payment_url();
		if ( ! $pay_url || '' === $pay_url ) {
			return;
		}

		wp_safe_redirect( $pay_url );
		exit;
	}

	/**
	 * Resolve the WooCommerce order for a document whose URL carries an order-pay
	 * ?key=. wc_get_order() takes an order ID (not a key) and the incoming URL is
	 * the document permalink, so map document → order and confirm the key matches.
	 *
	 * @param WP_Post $doc Quote or invoice post.
	 * @param string  $key Order pay key from the URL (wc_order_...).
	 * @return WC_Order|null
	 */
	private function order_for_pay_key( $doc, $key ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		$candidates = array();

		if ( QIM_Invoice::POST_TYPE === $doc->post_type ) {
			$order_id = (int) get_post_meta( $doc->ID, '_qim_order_id', true );
			if ( $order_id ) {
				$candidates[] = $order_id;
			}

			// Fallback for legacy invoices where only the order-side backlink
			// (_qim_invoice_id) was written: find the order by that meta.
			if ( function_exists( 'wc_get_orders' ) ) {
				$found = wc_get_orders(
					array(
						'limit'        => 5,
						'meta_key'     => '_qim_invoice_id',
						'meta_value'   => $doc->ID,
						'orderby'      => 'ID',
						'order'        => 'DESC',
						'return'       => 'ids',
					)
				);
				if ( is_array( $found ) ) {
					$candidates = array_merge( $candidates, array_map( 'intval', $found ) );
				}
			}
		}

		$candidates = array_unique( array_filter( $candidates ) );
		foreach ( $candidates as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			// Constant-time compare of the URL key against this order's pay key.
			if ( hash_equals( (string) $order->get_order_key(), $key ) ) {
				return $order;
			}
		}

		return null;
	}

	/**
	 * Gate quote/invoice pages behind login (or start registration when the
	 * visitor has no account yet). Runs before the document renderer.
	 *
	 * Access rules:
	 * - Logged in and the document belongs to this user (or has no owner) → pass.
	 * - Valid qim_key token in the URL → pass (the emailed link itself proves
	 *   receipt; approve/decline one-click links must keep working).
	 * - Otherwise → redirect to the portal login, or to registration with the
	 *   email/name prefilled when the visitor's email matches the document.
	 */
	public function gate_document_pages() {
		if ( is_admin() ) {
			return;
		}
		$queried = get_queried_object();
		if ( ! $queried instanceof WP_Post ) {
			return;
		}
		if ( ! in_array( $queried->post_type, array( QIM_Quote::POST_TYPE, QIM_Invoice::POST_TYPE ), true ) ) {
			return;
		}

		// One-click approve/decline/prefetch links carry a valid token — let
		// them through untouched.
		if ( isset( $_GET['qim_key'] )
			&& QIM_Emails::is_valid_key( $queried->ID, sanitize_text_field( wp_unslash( $_GET['qim_key'] ) ) ) ) {
			return;
		}

		// Logged in: allow when the document is theirs or unowned (and claim
		// unowned documents matching their email).
		if ( is_user_logged_in() ) {
			$user_id  = get_current_user_id();
			$owner_id = (int) get_post_meta( $queried->ID, '_qim_user_id', true );
			if ( ! $owner_id || $owner_id === $user_id ) {
				$email = get_post_meta( $queried->ID, '_qim_client_email', true );
				$user  = wp_get_current_user();
				if ( ! $owner_id && $email && strtolower( $email ) === strtolower( $user->user_email ) ) {
					update_post_meta( $queried->ID, '_qim_user_id', $user_id );
				}
				return;
			}
		}

		// Not authenticated: send to the portal. Prefill with the document's
		// client email/name. If the email already has an account, send them to
		// log in — the registration form would only bounce them back with an
		// error. After logging in/registering they land back here.
		$portal = $this->portal_page_url();
		$email  = get_post_meta( $queried->ID, '_qim_client_email', true );
		$args   = array(
			'qim_view'    => $email && $this->user_for_email( $email ) ? 'login' : 'register',
			'redirect_to' => QIM_Urls::document_url( $queried->ID ),
		);
		if ( $email ) {
			$args['email'] = $email;
			$name          = get_post_meta( $queried->ID, '_qim_client_name', true );
			if ( $name ) {
				$args['qim_name'] = $name;
			}
		}
		wp_safe_redirect( add_query_arg( $args, $portal ) );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Current URL without portal action params, for return_to.
	 *
	 * @return string
	 */
	private function current_url() {
		$url = home_url( add_query_arg( array() ) );
		return $url;
	}

	/**
	 * Sanitised return-to URL (must stay on this site).
	 *
	 * @param string $raw Raw URL.
	 * @return string
	 */
	private function safe_return( $raw ) {
		$raw = esc_url_raw( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$url_host = wp_parse_url( $raw, PHP_URL_HOST );
		if ( $url_host && strtolower( $url_host ) !== strtolower( $host ) ) {
			return '';
		}
		return $raw;
	}

	/**
	 * Whether a WP user exists for an email.
	 *
	 * @param string $email Email.
	 * @return WP_User|false
	 */
	private function user_for_email( $email ) {
		if ( ! is_email( $email ) ) {
			return false;
		}
		return get_user_by( 'email', $email );
	}

	/* ------------------------------------------------------------------
	 * Actions (login / register / logout) — handled on template_redirect
	 * ------------------------------------------------------------------ */

	/**
	 * Handle portal login POST.
	 */
	public function maybe_handle_login() {
		if ( ! isset( $_POST['qim_portal_login'] ) ) {
			return;
		}
		check_admin_referer( self::NONCE_PREFIX . 'login' );

		$login    = sanitize_user( wp_unslash( $_POST['qim_portal_user'] ?? '' ), true );
		$password = (string) ( $_POST['qim_portal_pass'] ?? '' );
		$redirect = $this->safe_return( $_POST['qim_portal_redirect'] ?? '' );

		$user = wp_authenticate( $login, $password );
		if ( is_wp_error( $user ) ) {
			$this->set_portal_error( $user->get_error_message() );
			$this->portal_redirect( $this->portal_url( 'login', array( 'redirect_to' => $redirect ) ) );
		}

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, true );
		// Claim documents addressed to this email that predate the account, so the
		// portal list (which queries _qim_user_id) shows them immediately.
		$this->link_documents_to_user( $user->ID, $user->user_email );
		$this->set_portal_notice( __( 'Welcome back!', 'quote-invoice-manager' ) );
		$this->portal_redirect( $redirect ? $redirect : $this->portal_url( 'portal' ) );
	}

	/**
	 * Handle portal registration POST.
	 */
	public function maybe_handle_register() {
		if ( ! isset( $_POST['qim_portal_register'] ) ) {
			return;
		}
		check_admin_referer( self::NONCE_PREFIX . 'register' );

		$email    = sanitize_email( wp_unslash( $_POST['qim_portal_email'] ?? '' ) );
		$login    = sanitize_user( wp_unslash( $_POST['qim_portal_user'] ?? '' ), true );
		$password = (string) ( $_POST['qim_portal_pass'] ?? '' );
		$name     = sanitize_text_field( wp_unslash( $_POST['qim_portal_name'] ?? '' ) );
		$redirect = $this->safe_return( $_POST['qim_portal_redirect'] ?? '' );

		if ( ! is_email( $email ) ) {
			$this->set_portal_error( __( 'Please enter a valid email address.', 'quote-invoice-manager' ) );
			$this->portal_redirect( $this->portal_url( 'register', array( 'redirect_to' => $redirect ) ) );
		}
		if ( get_user_by( 'email', $email ) ) {
			$this->set_portal_error( __( 'An account with that email already exists. Please log in instead.', 'quote-invoice-manager' ) );
			$this->portal_redirect( $this->portal_url( 'login', array_filter( array( 'redirect_to' => $redirect ) ) ) );
		}
		if ( strlen( $password ) < 8 ) {
			$this->set_portal_error( __( 'Please choose a password with at least 8 characters.', 'quote-invoice-manager' ) );
			$this->portal_redirect( $this->portal_url( 'register', array( 'redirect_to' => $redirect ) ) );
		}

		$user_id = wp_create_user( $login ? $login : wp_generate_password( 8, false ), $password, $email );
		if ( is_wp_error( $user_id ) ) {
			$this->set_portal_error( $user_id->get_error_message() );
			$this->portal_redirect( $this->portal_url( 'register', array( 'redirect_to' => $redirect ) ) );
		}

		if ( $name ) {
			wp_update_user( array( 'ID' => $user_id, 'first_name' => $name, 'display_name' => $name ) );
		}
		// Link the new account to any quotes/invoices that were created for
		// this email but had no user at the time.
		$this->link_documents_to_user( $user_id, $email );

		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true );
		$this->set_portal_notice( __( 'Account created. Welcome!', 'quote-invoice-manager' ) );
		$this->portal_redirect( $redirect ? $redirect : $this->portal_url( 'portal' ) );
	}

	/**
	 * Handle portal logout.
	 */
	public function maybe_handle_logout() {
		if ( ! isset( $_GET['qim_portal_logout'] ) ) {
			return;
		}
		check_admin_referer( self::NONCE_PREFIX . 'logout' );
		wp_logout();
		$this->set_portal_notice( __( 'You have been logged out.', 'quote-invoice-manager' ) );
		$this->portal_redirect( $this->portal_url( 'login' ) );
	}

	/**
	 * Attach existing quote/invoice posts (matched by client email) to a user.
	 *
	 * @param int    $user_id User ID.
	 * @param string $email   Email.
	 */
	private function link_documents_to_user( $user_id, $email ) {
		foreach ( array( QIM_Quote::POST_TYPE, QIM_Invoice::POST_TYPE ) as $type ) {
			$posts = get_posts(
				array(
					'post_type'   => $type,
					'post_status' => 'any',
					'numberposts' => 100,
					'meta_key'    => '_qim_client_email',
					'meta_value'  => $email,
					'fields'      => 'ids',
				)
			);
			foreach ( $posts as $post_id ) {
				update_post_meta( $post_id, '_qim_user_id', $user_id );
			}
		}
	}

	/* ------------------------------------------------------------------
	 * Portal page rendering
	 * ------------------------------------------------------------------ */

	/**
	 * Portal base URL: the page containing the [qim_portal] shortcode.
	 *
	 * @return string
	 */
	private function portal_page_url() {
		$page_id = (int) get_option( 'qim_portal_page_id', 0 );
		if ( $page_id && 'page' === get_post_type( $page_id ) && 'publish' === get_post_status( $page_id ) ) {
			return get_permalink( $page_id );
		}

		$found = $this->find_portal_page();
		if ( $found ) {
			update_option( 'qim_portal_page_id', $found );
			return get_permalink( $found );
		}
		return home_url( '/' );
	}

	/**
	 * Locate the page hosting the portal shortcode.
	 *
	 * @return int Page ID or 0.
	 */
	private function find_portal_page() {
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				's'              => 'qim_portal',
				'fields'         => 'ids',
			)
		);
		return ! empty( $pages ) ? (int) $pages[0] : 0;
	}

	/**
	 * Build a portal URL for a view.
	 *
	 * @param string $view View slug.
	 * @return string
	 */
	private function portal_url( $view, $args = array() ) {
		$args = is_array( $args ) ? $args : array();
		return add_query_arg( array_merge( array( 'qim_view' => $view ), array_filter( $args ) ), $this->portal_page_url() );
	}

	/**
	 * Redirect helper that also flushes portal messages.
	 *
	 * @param string $url Target URL.
	 */
	private function portal_redirect( $url ) {
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Store a portal notice.
	 *
	 * @param string $message Message.
	 */
	private function set_portal_notice( $message ) {
		set_transient( 'qim_portal_notice_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
	}

	/**
	 * Store a portal error.
	 *
	 * @param string $message Message.
	 */
	private function set_portal_error( $message ) {
		set_transient( 'qim_portal_error_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
		// Also keep a guest-keyed copy: the visitor may not be logged in when
		// the error is rendered (failed login/registration), and render_notices()
		// skips user 0.
		if ( ! is_user_logged_in() ) {
			set_transient( 'qim_portal_error_guest', $message, MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Render portal notices for the current user.
	 */
	private function render_notices() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			$error = get_transient( 'qim_portal_error_guest' );
			if ( $error ) {
				delete_transient( 'qim_portal_error_guest' );
				echo '<div class="qim-portal-notice qim-portal-notice--error" style="background:#fcf0f1;border:1px solid #b32d2e;color:#b32d2e;padding:10px 14px;margin:0 0 16px;border-radius:4px;">' . esc_html( $error ) . '</div>';
			}
			return;
		}
		$error = get_transient( 'qim_portal_error_' . $user_id );
		if ( $error ) {
			delete_transient( 'qim_portal_error_' . $user_id );
			echo '<div class="qim-portal-notice qim-portal-notice--error" style="background:#fcf0f1;border:1px solid #b32d2e;color:#b32d2e;padding:10px 14px;margin:0 0 16px;border-radius:4px;">' . esc_html( $error ) . '</div>';
		}
		$notice = get_transient( 'qim_portal_notice_' . $user_id );
		if ( $notice ) {
			delete_transient( 'qim_portal_notice_' . $user_id );
			echo '<div class="qim-portal-notice qim-portal-notice--success" style="background:#edf7ed;border:1px solid #46b450;color:#1d7a34;padding:10px 14px;margin:0 0 16px;border-radius:4px;">' . esc_html( $notice ) . '</div>';
		}
	}

	/**
	 * [qim_portal] shortcode entry point.
	 *
	 * @return string
	 */
	public function render_portal() {
		if ( ! QIM_License::is_licensed() ) {
			return '<div class="qim-portal-notice"><p>' . esc_html( QIM_License::visitor_message() ) . '</p></div>';
		}

		$view = isset( $_GET['qim_view'] ) ? sanitize_key( wp_unslash( $_GET['qim_view'] ) ) : 'portal';

		// Remember which page hosts the portal for gating/redirects.
		$queried = get_queried_object();
		if ( $queried instanceof WP_Post && 'page' === $queried->post_type
			&& has_shortcode( (string) $queried->post_content, 'qim_portal' ) ) {
			update_option( 'qim_portal_page_id', $queried->ID );
		}

		ob_start();
		$this->render_notices();

		if ( is_user_logged_in() ) {
			$this->render_logged_in( $view );
		} elseif ( 'register' === $view ) {
			$this->render_register_form();
		} else {
			$this->render_login_form();
		}

		return ob_get_clean();
	}

	/**
	 * Logged-in document list.
	 *
	 * @param string $view View slug.
	 */
	private function render_logged_in( $view ) {
		$user = wp_get_current_user();
		?>
		<div class="qim-portal" style="max-width:900px;margin:0 auto;padding:20px;">
			<header style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:24px;">
				<h1 style="margin:0;"><?php esc_html_e( 'My Quotes & Invoices', 'quote-invoice-manager' ); ?></h1>
				<span>
					<?php printf( esc_html__( 'Signed in as %s', 'quote-invoice-manager' ), esc_html( $user->display_name ) ); ?>
					&nbsp;
					<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'qim_portal_logout', '1' ), self::NONCE_PREFIX . 'logout' ) ); ?>" style="color:#b32d2e;"><?php esc_html_e( 'Log out', 'quote-invoice-manager' ); ?></a>
				</span>
			</header>

			<?php $this->render_document_table( QIM_Quote::POST_TYPE, __( 'Quotes', 'quote-invoice-manager' ) ); ?>
			<?php $this->render_document_table( QIM_Invoice::POST_TYPE, __( 'Invoices', 'quote-invoice-manager' ) ); ?>
		</div>
		<?php
	}

	/**
	 * Table of a user's documents.
	 *
	 * @param string $post_type Post type.
	 * @param string $label     Section label.
	 */
	private function render_document_table( $post_type, $label ) {
		$user_id = get_current_user_id();
		$posts   = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => 50,
				'meta_key'       => '_qim_user_id',
				'meta_value'     => $user_id,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		?>
		<h2 style="margin:24px 0 8px;"><?php echo esc_html( $label ); ?></h2>
		<?php if ( empty( $posts ) ) : ?>
			<p><em><?php esc_html_e( 'Nothing here yet.', 'quote-invoice-manager' ); ?></em></p>
		<?php else : ?>
			<table class="qim-table" style="width:100%;border-collapse:collapse;">
				<thead>
					<tr>
						<th style="text-align:left;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Number', 'quote-invoice-manager' ); ?></th>
						<th style="text-align:left;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Date', 'quote-invoice-manager' ); ?></th>
						<th style="text-align:left;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Status', 'quote-invoice-manager' ); ?></th>
						<th style="text-align:right;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Total', 'quote-invoice-manager' ); ?></th>
						<th style="text-align:right;border-bottom:2px solid #ddd;padding:8px;"><?php esc_html_e( 'Actions', 'quote-invoice-manager' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $posts as $post ) : ?>
						<?php
						$number  = get_post_meta( $post->ID, '_qim_number', true );
						$totals  = QIM_Invoice::get_totals( $post->ID );
						$status  = QIM_Quote::POST_TYPE === $post_type
							? QIM_Quote::get_status( $post->ID )
							: QIM_Invoice::get_status( $post->ID );
						// false: never fall back to the invoice permalink — a pay link
						// that redirects to the portal register form is the bug we fixed.
						$pay_url = QIM_Invoice::POST_TYPE === $post_type && QIM_Invoice::has_payable_order( $post->ID )
							? QIM_Invoice::get_pay_url( $post->ID, false )
							: '';
						?>
						<tr>
							<td style="border-bottom:1px solid #eee;padding:8px;"><strong><?php echo esc_html( $number ? $number : $post->post_title ); ?></strong></td>
							<td style="border-bottom:1px solid #eee;padding:8px;"><?php echo esc_html( get_the_date( '', $post ) ); ?></td>
							<td style="border-bottom:1px solid #eee;padding:8px;"><?php echo esc_html( ucfirst( $status ) ); ?></td>
							<td style="border-bottom:1px solid #eee;padding:8px;text-align:right;"><?php echo price( $totals['total'] ); ?></td>
							<td style="border-bottom:1px solid #eee;padding:8px;text-align:right;">
								<a href="<?php echo esc_url( QIM_Urls::document_url( $post ) ); ?>" style="margin-right:10px;"><?php esc_html_e( 'View', 'quote-invoice-manager' ); ?></a>
								<?php if ( $pay_url ) : ?>
									<a href="<?php echo esc_url( $pay_url ); ?>" style="color:#1d7a34;font-weight:bold;"><?php esc_html_e( 'Pay Now', 'quote-invoice-manager' ); ?></a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif;
	}

	/**
	 * Login form.
	 */
	private function render_login_form() {
		$redirect = $this->safe_return( $_GET['redirect_to'] ?? '' );
		?>
		<div class="qim-portal-auth" style="max-width:420px;margin:0 auto;padding:20px;">
			<h1><?php esc_html_e( 'Log in to view your quotes & invoices', 'quote-invoice-manager' ); ?></h1>
			<p><?php esc_html_e( 'Use your WordPress account. First time here? You can create an account below — your existing quotes will appear automatically.', 'quote-invoice-manager' ); ?></p>
			<form method="post" style="display:grid;gap:12px;">
				<?php wp_nonce_field( self::NONCE_PREFIX . 'login' ); ?>
				<input type="hidden" name="qim_portal_redirect" value="<?php echo esc_attr( $redirect ); ?>" />
				<label>
					<?php esc_html_e( 'Username or email', 'quote-invoice-manager' ); ?><br/>
					<input type="text" name="qim_portal_user" required style="width:100%;padding:8px;" />
				</label>
				<label>
					<?php esc_html_e( 'Password', 'quote-invoice-manager' ); ?><br/>
					<input type="password" name="qim_portal_pass" required style="width:100%;padding:8px;" />
				</label>
				<button type="submit" name="qim_portal_login" value="1" class="qim-btn qim-btn--pay" style="padding:10px 24px;cursor:pointer;"><?php esc_html_e( 'Log in', 'quote-invoice-manager' ); ?></button>
			</form>
			<p style="margin-top:16px;">
				<?php esc_html_e( 'No account yet?', 'quote-invoice-manager' ); ?>
				<a href="<?php echo esc_url( add_query_arg( array_filter( array( 'qim_view' => 'register', 'redirect_to' => $redirect ) ), $this->portal_page_url() ) ); ?>"><?php esc_html_e( 'Create one', 'quote-invoice-manager' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Registration form (used when a quote link is clicked without an account).
	 */
	private function render_register_form() {
		$redirect = $this->safe_return( $_GET['redirect_to'] ?? '' );
		$email    = sanitize_email( (string) ( $_GET['email'] ?? '' ) );
		$name     = sanitize_text_field( (string) ( $_GET['qim_name'] ?? '' ) );
		?>
		<div class="qim-portal-auth" style="max-width:420px;margin:0 auto;padding:20px;">
			<h1><?php esc_html_e( 'Create your account', 'quote-invoice-manager' ); ?></h1>
			<p><?php esc_html_e( 'You were sent a quote or invoice for this email. Create an account to view it — anything addressed to this email will appear in your portal automatically.', 'quote-invoice-manager' ); ?></p>
			<form method="post" style="display:grid;gap:12px;">
				<?php wp_nonce_field( self::NONCE_PREFIX . 'register' ); ?>
				<input type="hidden" name="qim_portal_redirect" value="<?php echo esc_attr( $redirect ); ?>" />
				<label>
					<?php esc_html_e( 'Your name', 'quote-invoice-manager' ); ?><br/>
					<input type="text" name="qim_portal_name" value="<?php echo esc_attr( $name ); ?>" style="width:100%;padding:8px;" />
				</label>
				<label>
					<?php esc_html_e( 'Email', 'quote-invoice-manager' ); ?><br/>
					<input type="email" name="qim_portal_email" value="<?php echo esc_attr( $email ); ?>" required style="width:100%;padding:8px;" />
				</label>
				<label>
					<?php esc_html_e( 'Choose a username', 'quote-invoice-manager' ); ?><br/>
					<input type="text" name="qim_portal_user" required style="width:100%;padding:8px;" />
				</label>
				<label>
					<?php esc_html_e( 'Choose a password (min. 8 characters)', 'quote-invoice-manager' ); ?><br/>
					<input type="password" name="qim_portal_pass" minlength="8" required style="width:100%;padding:8px;" />
				</label>
				<button type="submit" name="qim_portal_register" value="1" class="qim-btn qim-btn--pay" style="padding:10px 24px;cursor:pointer;"><?php esc_html_e( 'Create account', 'quote-invoice-manager' ); ?></button>
			</form>
			<p style="margin-top:16px;">
				<?php esc_html_e( 'Already have an account?', 'quote-invoice-manager' ); ?>
				<a href="<?php echo esc_url( add_query_arg( array_filter( array( 'qim_view' => 'login', 'redirect_to' => $redirect ) ), $this->portal_page_url() ) ); ?>"><?php esc_html_e( 'Log in', 'quote-invoice-manager' ); ?></a>
			</p>
		</div>
		<?php
	}
}