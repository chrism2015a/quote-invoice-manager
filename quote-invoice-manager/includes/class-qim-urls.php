<?php
/**
 * Pretty document URLs under the portal page:
 *   /my-quotes/quotes/<uid>/      — quote view (uid = quote number, e.g. QUOTE-0001,
 *                                   or the post ID for legacy documents without one)
 *   /my-quotes/invoices/<uid>/    — invoice view
 *
 * The request is intercepted on parse_request and served by QIM_Portal, so no
 * page content or rewrite rules are involved — it works immediately after
 * activating the plugin. Plain /quotes/<slug>/ and /invoices/<slug>/ permalinks
 * keep working and 301-redirect here when the portal page exists.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * URL rewriting for portal documents.
 */
class QIM_Urls {

	const MAX_UID_LENGTH = 64;

	public function __construct() {
		add_filter( 'parse_request', array( $this, 'maybe_route' ), 15 );
		add_filter( 'parse_request', array( $this, 'redirect_legacy' ), 16 );
	}

	/**
	 * Resolve a uid (number or ID) to a document.
	 *
	 * @param string $post_type Document post type.
	 * @param string $uid       Quote/invoice number or post ID.
	 * @return WP_Post|null
	 */
	public static function resolve_uid( $post_type, $uid ) {
		$uid = sanitize_text_field( (string) $uid );
		if ( '' === $uid || strlen( $uid ) > self::MAX_UID_LENGTH ) {
			return null;
		}

		// 1. Match on the document number meta (QUOTE-0001, INV-0002, ...).
		$posts = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'meta_key'       => '_qim_number',
				'meta_value'     => $uid,
				'fields'         => 'ids',
			)
		);
		if ( ! empty( $posts ) ) {
			return get_post( $posts[0] );
		}

		// 2. Legacy fallback: numeric ID or post slug.
		if ( ctype_digit( $uid ) ) {
			$post = get_post( absint( $uid ) );
			if ( $post && $post->post_type === $post_type ) {
				return $post;
			}
		}
		$post = get_page_by_path( $uid, OBJECT, $post_type );
		if ( $post instanceof WP_Post ) {
			return $post;
		}

		return null;
	}

	/**
	 * Pretty URL for a document.
	 *
	 * @param WP_Post|int $doc Document post or ID.
	 * @return string
	 */
	public static function document_url( $doc ) {
		$post = get_post( $doc );
		if ( ! $post ) {
			return '';
		}

		if ( ! self::portal_active() ) {
			return get_permalink( $post );
		}

		$number = get_post_meta( $post->ID, '_qim_number', true );
		$uid    = $number ? $number : $post->ID;
		$slug   = QIM_Quote::POST_TYPE === $post->post_type ? 'quotes' : 'invoices';

		return trailingslashit( get_permalink( (int) get_option( 'qim_portal_page_id' ) ) ) . $slug . '/' . rawurlencode( $uid ) . '/';
	}

	/**
	 * True when the portal page exists.
	 *
	 * @return bool
	 */
	public static function portal_active() {
		$portal = (int) get_option( 'qim_portal_page_id', 0 );
		return $portal && 'publish' === get_post_status( $portal );
	}

	/**
	 * URL of the portal page (the "My Quotes & Invoices" page). Returns an
	 * empty string when no portal page is configured, so callers can decide
	 * whether to show a link at all.
	 *
	 * @return string
	 */
	public static function portal_url() {
		$portal = (int) get_option( 'qim_portal_page_id', 0 );
		if ( ! $portal || 'page' !== get_post_type( $portal ) || 'publish' !== get_post_status( $portal ) ) {
			return '';
		}
		return get_permalink( $portal );
	}

	/**
	 * Intercept /my-quotes/{quotes|invoices}/<uid>/ and route to the portal.
	 *
	 * @param WP $wp WordPress main query object.
	 * @return WP|null
	 */
	public function maybe_route( $wp ) {
		if ( ! self::portal_active() ) {
			return $wp;
		}

		$portal_path = trim( (string) wp_parse_url( get_permalink( (int) get_option( 'qim_portal_page_id' ) ), PHP_URL_PATH ), '/' );
		if ( '' === $portal_path ) {
			return $wp;
		}

		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path = (string) parse_url( $path, PHP_URL_PATH );
		$path = trim( $path, '/' );

		if ( 0 !== strpos( $path, $portal_path . '/' ) ) {
			return $wp;
		}

		$parts = explode( '/', substr( $path, strlen( $portal_path ) + 1 ) );
		if ( 2 !== count( $parts ) ) {
			return $wp; // e.g. /my-quotes/anything/else or the portal root.
		}

		// Never intercept portal view links (?qim_view=login|register|portal)
		// or portal query params — those belong to the portal page itself.
		if ( ! empty( $_GET['qim_view'] ) || ! empty( $_GET['qim_portal'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return $wp;
		}

		// Never intercept WooCommerce order-pay requests (?key=wc_order_...). A
		// stale pay URL that still points at a document URL must reach the
		// document so the gated Pay button/order-pay flow can serve it instead
		// of being swallowed by the portal router.
		if ( isset( $_GET['key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return $wp;
		}

		list( $kind, $uid ) = $parts;
		if ( 'quotes' === $kind ) {
			$post_type = QIM_Quote::POST_TYPE;
		} elseif ( 'invoices' === $kind ) {
			$post_type = QIM_Invoice::POST_TYPE;
		} else {
			return $wp;
		}

		$doc = self::resolve_uid( $post_type, $uid );
		if ( ! $doc ) {
			return $wp; // Unknown uid — 404 as usual.
		}

		// Mark the request as a routed document. QIM_Portal::maybe_route_document()
		// (parse_request, later priority) turns this into the queried object so
		// the normal document render + gating flow serves it.
		$wp->query_vars['qim_doc_route']      = $doc->ID;
		$wp->query_vars['qim_doc_route_kind'] = $kind;
		// Keep the original query args (qim_key, qim_action, _wpnonce, ...).
		foreach ( $_GET as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification
			$wp->query_vars[ $key ] = wp_unslash( $value );
		}

		return $wp;
	}

	/**
	 * 301 legacy /quotes/<uid>/ and /invoices/<uid>/ permalinks to the
	 * pretty portal URLs so old emailed links keep working.
	 *
	 * @param WP $wp WordPress main query object.
	 * @return WP|null
	 */
	public function redirect_legacy( $wp ) {
		if ( ! self::portal_active() || ! isset( $wp->query_vars['pagename'] ) ) {
			return $wp;
		}

		// Portal's own URLs (view links, emailed portal links) are not legacy
		// document permalinks — never redirect them.
		if ( ! empty( $_GET['qim_view'] ) || ! empty( $_GET['qim_portal'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return $wp;
		}

		// Only redirect when the request is actually resolving to the portal
		// page (WordPress falls back to it for unmatched URLs). Without this
		// check, a registered page literally named "quotes" or "invoices"
		// would be hijacked.
		$resolved = isset( $wp->query_vars['pagename'] ) ? $wp->query_vars['pagename'] : '';
		if ( $resolved ) {
			$resolved_post = get_page_by_path( $resolved, OBJECT );
			if ( ! $resolved_post instanceof WP_Post || (int) $resolved_post->ID !== (int) get_option( 'qim_portal_page_id' ) ) {
				return $wp;
			}
		}

		$pagename = (string) $wp->query_vars['pagename'];
		$parts    = explode( '/', $pagename );
		if ( 2 !== count( $parts ) ) {
			return $wp;
		}

		if ( 'quotes' === $parts[0] ) {
			$post_type = QIM_Quote::POST_TYPE;
		} elseif ( 'invoices' === $parts[0] ) {
			$post_type = QIM_Invoice::POST_TYPE;
		} else {
			return $wp;
		}

		$doc = self::resolve_uid( $post_type, $parts[1] );
		if ( ! $doc ) {
			return $wp;
		}

		$target = self::document_url( $doc );
		if ( '' === $target ) {
			return $wp;
		}

		// Preserve query args (tokens, actions).
		$query = array();
		foreach ( $_GET as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification
			$query[ $key ] = wp_unslash( $value );
		}
		if ( $query ) {
			$target = add_query_arg( $query, $target );
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}
}