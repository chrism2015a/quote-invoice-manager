<?php
/**
 * License gate: the plugin's paid functionality only runs while a valid license
 * key from the WooCommerce License Manager plugin (wclm) checks out.
 *
 * The store exposes GET /wp-json/wclm/v1/validate?license_key=...&domain=...
 * which answers {success, code, message, data}. Codes: valid, not_found,
 * inactive, revoked, expired, activation_limit, product_mismatch.
 *
 * Two things shape this implementation:
 *
 * 1. Validating with a domain REGISTERS that domain against the license's
 *    activation limit. So a validation that is merely a cache re-read must not
 *    carry the domain, and a successful result is cached so we do not phone
 *    home on every request and quietly exhaust the customer's activations.
 *
 * 2. The store may be the same site, or it may be down. Failing hard would take
 *    a customer's quote workflow offline because of a network blip, so an
 *    unreachable store falls back to the last known good result within a grace
 *    window, and only locks once that window passes.
 *
 * @package QIM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class QIM_License {

	const OPTION = 'qim_license';

	/** Seconds between forced re-validation against the store. */
	const RECHECK_INTERVAL = DAY_IN_SECONDS;

	/** Seconds a cached "valid" result is trusted with no network call. */
	const CACHE_TTL = DAY_IN_SECONDS;

	/**
	 * Seconds to keep running when the store cannot be reached at all.
	 * Long enough to survive an outage or a maintenance window.
	 */
	const GRACE_PERIOD = 7 * DAY_IN_SECONDS;

	/** Product id the license must belong to (0 = any product). */
	const PRODUCT_ID = 0;

	/**
	 * Store that issues and validates the license keys. Fixed, not configurable:
	 * keys are sold from this one shop, so there is nothing for the site owner to
	 * get wrong (and no way to point validation at a store you control).
	 */
	const LICENSE_SERVER = 'https://hotmess.group';

	/**
	 * Default license settings shape.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'key'         => '',   // the WLM-XXXX-XXXX-XXXX-XXXX key
			'status'      => '',   // valid | not_found | inactive | revoked | expired | activation_limit | product_mismatch | error
			'checked_at'  => 0,    // timestamp of the last successful validation
			'last_error'  => '',   // last transport failure message
			'expires'     => '',   // license expiry from the store, if time-limited
			'is_lifetime' => 0,
		);
	}

	/**
	 * All license settings, merged over the defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::defaults(), $stored );
	}

	/**
	 * The key currently on file.
	 *
	 * @return string
	 */
	public static function get_key() {
		$s = self::get_settings();
		return is_string( $s['key'] ) ? trim( $s['key'] ) : '';
	}

	/**
	 * Whether a key has been entered at all.
	 *
	 * @return bool
	 */
	public static function has_key() {
		return '' !== self::get_key();
	}

	/**
	 * When the license last validated successfully, 0 if it never has.
	 *
	 * Shown in the admin so an owner can see the periodic re-check is running.
	 *
	 * @return int
	 */
	public static function last_checked_at() {
		$s = self::get_settings();
		return isset( $s['checked_at'] ) ? (int) $s['checked_at'] : 0;
	}

	/**
	 * Save a key and immediately try to validate it.
	 *
	 * @param string $key Raw key from the form.
	 * @return array|WP_Error The saved settings, or an error when the key did not validate.
	 */
	public static function activate( $key ) {
		$key = sanitize_text_field( (string) $key );
		if ( '' === $key ) {
			return new WP_Error( 'no_key', __( 'Please enter a license key.', 'quote-invoice-manager' ) );
		}

		$settings               = self::defaults();
		$settings['key']        = $key;
		$settings['checked_at'] = 0;
		$settings['last_error'] = '';

		$result = self::check( $key, true );
		if ( is_wp_error( $result ) ) {
			// Never store an invalid key as though it were active.
			$settings['status']     = $result->get_error_code();
			$settings['last_error'] = $result->get_error_message();
			update_option( self::OPTION, $settings );
			return $result;
		}

		$settings['status']      = 'valid';
		$settings['checked_at']  = time();
		$settings['expires']     = isset( $result['expires'] ) ? (string) $result['expires'] : '';
		$settings['is_lifetime'] = empty( $result['is_lifetime'] ) ? 0 : 1;
		update_option( self::OPTION, $settings );

		return $settings;
	}

	/**
	 * Forget the key. The paid functionality stops until a new one is entered.
	 *
	 * @return void
	 */
	public static function deactivate() {
		delete_option( self::OPTION );
	}

	/**
	 * Whether the paid functionality is allowed to run.
	 *
	 * Reads the cached result when it is fresh; otherwise re-validates. Falls
	 * back to the last known good state inside the grace period when the store
	 * is unreachable.
	 *
	 * @param bool $force Ignore the cache and ask the store now.
	 * @return bool
	 */
	public static function is_licensed( $force = false ) {
		$s = self::get_settings();

		if ( '' === $s['key'] ) {
			return false; // Nothing entered: not licensed.
		}

		// A fresh success needs no network call, so activation slots are not
		// burned by ordinary page loads.
		if ( ! $force && 'valid' === $s['status'] && self::cache_is_fresh( $s ) ) {
			return true;
		}

		$result = self::check( $s['key'], false );

		if ( is_wp_error( $result ) ) {
			// Only a transport problem earns the grace period. A definite "no"
			// from the store — revoked, expired, over the activation limit — is
			// an answer, not an outage, so it stops the plugin immediately.
			if ( 'error' === $result->get_error_code()
				&& 'valid' === $s['status']
				&& self::within_grace( $s ) ) {
				return true;
			}
			self::record_failure( $result );
			return false;
		}

		self::record_success( $result );
		return true;
	}

	/**
	 * Has the cached success aged out?
	 *
	 * @param array $s License settings.
	 * @return bool
	 */
	private static function cache_is_fresh( $s ) {
		$checked = (int) $s['checked_at'];
		if ( $checked <= 0 ) {
			return false;
		}
		return ( time() - $checked ) < self::CACHE_TTL;
	}

	/**
	 * Are we inside the offline grace window?
	 *
	 * @param array $s License settings.
	 * @return bool
	 */
	private static function within_grace( $s ) {
		$checked = (int) $s['checked_at'];
		if ( $checked <= 0 ) {
			return false;
		}
		return ( time() - $checked ) < self::GRACE_PERIOD;
	}

	/**
	 * Persist a successful validation.
	 *
	 * @param array $result Data from the store.
	 * @return void
	 */
	private static function record_success( $result ) {
		$s                = self::get_settings();
		$s['status']      = 'valid';
		$s['checked_at']  = time();
		$s['last_error']  = '';
		$s['expires']     = isset( $result['expires'] ) ? (string) $result['expires'] : '';
		$s['is_lifetime'] = empty( $result['is_lifetime'] ) ? 0 : 1;
		update_option( self::OPTION, $s );
	}

	/**
	 * Record why validation failed, keeping the last good timestamp intact so
	 * the grace window still works.
	 *
	 * @param WP_Error $error The failure.
	 * @return void
	 */
	private static function record_failure( $error ) {
		$s              = self::get_settings();
		$s['status']    = $error->get_error_code();
		$s['last_error'] = $error->get_error_message();
		update_option( self::OPTION, $s );
	}

	/**
	 * Ask the store whether a key is good.
	 *
	 * @param string $key        License key.
	 * @param bool   $claim_slot Send the domain so a new activation is registered.
	 *                           Only true when the user is deliberately activating.
	 * @return array|WP_Error Data on success, WP_Error with the store's code on failure.
	 */
	public static function check( $key, $claim_slot = false ) {
		$key = trim( (string) $key );
		if ( '' === $key ) {
			return new WP_Error( 'no_key', __( 'No license key has been entered.', 'quote-invoice-manager' ) );
		}

		$args = array(
			'license_key' => $key,
			// Only claim an activation slot when deliberately activating, so
			// routine re-checks cannot push a single-activation license over.
			'domain'      => $claim_slot ? self::site_domain() : '',
		);
		if ( self::PRODUCT_ID > 0 ) {
			$args['product_id'] = self::PRODUCT_ID;
		}

		$args['wpml']        = 'quote-invoice-manager';
		$args['qim_version'] = defined( 'QIM_VERSION' ) ? QIM_VERSION : '';

		$response = wp_remote_get(
			add_query_arg( $args, self::validate_url() ),
			array( 'timeout' => 15 )
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'error', $response->get_error_message() );
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) ) {
			return new WP_Error(
				'error',
				__( 'The license server returned an unreadable response.', 'quote-invoice-manager' )
			);
		}

		if ( ! empty( $body['success'] ) ) {
			$data = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();
			return $data;
		}

		$status  = isset( $body['code'] ) ? sanitize_text_field( (string) $body['code'] ) : 'not_found';
		$allowed = array( 'not_found', 'inactive', 'revoked', 'expired', 'activation_limit', 'product_mismatch' );
		if ( ! in_array( $status, $allowed, true ) ) {
			$status = 'not_found';
		}

		return new WP_Error( $status, self::status_message( $status ) );
	}

	/**
	 * Plain-English explanation of a failure code.
	 *
	 * @param string $status Code from the store.
	 * @return string
	 */
	public static function status_message( $status ) {
		$messages = array(
			'not_found'        => __( 'That license key was not recognised.', 'quote-invoice-manager' ),
			'inactive'         => __( 'That license is not active.', 'quote-invoice-manager' ),
			'revoked'          => __( 'That license has been revoked.', 'quote-invoice-manager' ),
			'expired'          => __( 'That license has expired. Please renew it.', 'quote-invoice-manager' ),
			'activation_limit' => __( 'That license has reached the number of sites it allows.', 'quote-invoice-manager' ),
			'product_mismatch' => __( 'That license does not cover this plugin.', 'quote-invoice-manager' ),
			'error'            => __( 'The license server could not be reached.', 'quote-invoice-manager' ),
		);
		return isset( $messages[ $status ] ) ? $messages[ $status ] : __( 'That license is not valid.', 'quote-invoice-manager' );
	}

	/**
	 * Build the validate endpoint URL.
	 *
	 * @return string
	 */
	public static function validate_url() {
		return rtrim( self::LICENSE_SERVER, '/' ) . '/wp-json/wclm/v1/validate';
	}

	/**
	 * This site's domain, for activation counting.
	 *
	 * @return string
	 */
	public static function site_domain() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return $host ? strtolower( (string) $host ) : '';
	}

	/**
	 * A short human summary of the license state, for the admin notices.
	 *
	 * @return array{licensed:bool,title:string,message:string,code:string}
	 */
	public static function state() {
		$s = self::get_settings();

		if ( '' === $s['key'] ) {
			return array(
				'licensed' => false,
				'code'     => 'no_key',
				'title'    => __( 'License required', 'quote-invoice-manager' ),
				'message'  => __( 'Quote & Invoice Manager needs a license key before it will run. Enter your key to activate the quote and invoice workflow.', 'quote-invoice-manager' ),
			);
		}

		$licensed = self::is_licensed();

		if ( $licensed ) {
			$expires = is_string( $s['expires'] ) ? $s['expires'] : '';
			$note    = ( ! empty( $s['is_lifetime'] ) || '' === $expires )
				? __( 'Lifetime license.', 'quote-invoice-manager' )
				: sprintf(
					/* translators: %s expiry date */
					__( 'License renews %s.', 'quote-invoice-manager' ),
					$expires
				);
			return array(
				'licensed' => true,
				'code'     => 'valid',
				'title'    => __( 'License active', 'quote-invoice-manager' ),
				'message'  => $note,
			);
		}

		$code = is_string( $s['status'] ) && '' !== $s['status'] ? $s['status'] : 'not_found';
		return array(
			'licensed' => false,
			'code'     => $code,
			'title'    => __( 'License required', 'quote-invoice-manager' ),
			'message'  => self::status_message( $code ),
		);
	}

	/**
	 * Short message shown to a visitor when the customer-facing side is gated off
	 * because the site is not licensed. Deliberately vague: it must not leak the
	 * license state to anonymous callers beyond "this site needs a license".
	 *
	 * @return string
	 */
	public static function visitor_message() {
		return __( 'This site is not licensed to use Quote & Invoice Manager right now. Please contact the site administrator.', 'quote-invoice-manager' );
	}

}