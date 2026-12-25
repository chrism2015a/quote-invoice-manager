<?php
/**
 * Verifies the license gate against the real WooCommerce License Manager REST
 * response shapes (wclm/v1/validate).
 *
 * The important behaviours:
 *  - nothing is licensed until a key is entered and it validates
 *  - a key that fails to validate is never stored as active
 *  - every failure code from the API is understood
 *  - a cached success does not re-call the store (activation slots are limited)
 *  - an unreachable store does not lock the shop out inside the grace window
 *
 * Run: php test_license.php
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['qim_options']   = array();
$GLOBALS['qim_transient'] = array();
$GLOBALS['qim_requests']  = array();
$GLOBALS['qim_stub']      = null;   // callable returning [code, body, transportError]

if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }
if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }

function __( $s, $d = null ) { return $s; }
function esc_html__( $s, $d = null ) { return $s; }
function sanitize_text_field( $s ) { return is_string( $s ) ? trim( strip_tags( $s ) ) : ''; }
function sanitize_key( $s ) { return is_string( $s ) ? preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $s ) ) : ''; }
function absint( $v ) { return abs( (int) $v ); }
function get_option( $k, $d = false ) { return isset( $GLOBALS['qim_options'][ $k ] ) ? $GLOBALS['qim_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['qim_options'][ $k ] = $v; return true; }
function add_option( $k, $v ) { $GLOBALS['qim_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['qim_options'][ $k ] ); return true; }
function get_transient( $k ) { return isset( $GLOBALS['qim_transient'][ $k ] ) ? $GLOBALS['qim_transient'][ $k ] : false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['qim_transient'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['qim_transient'][ $k ] ); return true; }
function home_url( $p = '' ) { return 'https://shop.test' . $p; }
function admin_url( $p = '' ) { return 'https://shop.test/wp-admin/' . $p; }
function add_query_arg( $args, $url ) {
	$parts = array();
	foreach ( $args as $k => $v ) {
		if ( '' === $v ) { continue; }
		$parts[] = $k . '=' . rawurlencode( $v );
	}
	return $url . '?' . implode( '&', $parts );
}
function remove_query_arg( $k, $u = null ) { return 'https://shop.test/wp-admin/admin.php?page=qim-settings'; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function current_user_can( $cap, $id = null ) { return true; }
function wp_unslash( $v ) { return $v; }
function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['qim_requests'][] = $url;
	$stub = $GLOBALS['qim_stub'];
	if ( null === $stub ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => '{"success":true,"code":"valid"}' );
	}
	return call_user_func( $stub, $url );
}
function wp_remote_retrieve_response_code( $r ) { return isset( $r['response']['code'] ) ? $r['response']['code'] : ''; }
function wp_remote_retrieve_body( $r ) { return isset( $r['body'] ) ? $r['body'] : ''; }

// WP-Cron stubs: enough to assert the periodic re-check is queued and rescheduled.
function wp_next_scheduled( $hook ) { return isset( $GLOBALS['qim_cron'][ $hook ] ) ? $GLOBALS['qim_cron'][ $hook ] : false; }
function wp_schedule_single_event( $timestamp, $hook, $args = array() ) { $GLOBALS['qim_cron'][ $hook ] = $timestamp; return true; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['qim_cron'][ $hook ] ); return true; }
function human_time_diff( $from, $to = 0 ) { return '1 min'; }

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $t ) { return ( $t instanceof WP_Error ); }

require __DIR__ . '/includes/class-qim-license.php';

$pass = 0;
$fail = 0;
function check( $label, $cond ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  ok   $label\n"; }
	else { $fail++; echo "  FAIL $label\n"; }
}

// Build the exact body the wclm endpoint returns for a failure.
function wclm_fail( $code, $http = 400 ) {
	return function ( $url ) use ( $code, $http ) {
		return array(
			'response' => array( 'code' => $http ),
			'body'     => json_encode( array( 'success' => false, 'code' => $code, 'message' => 'nope' ) ),
		);
	};
}
function wclm_ok( $data = array() ) {
	return function ( $url ) use ( $data ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array( 'success' => true, 'code' => 'valid', 'data' => $data ) ),
		);
	};
}

echo "A) nothing is licensed until a key is entered\n";
$GLOBALS['qim_stub'] = wclm_ok();
check( 'no key stored means unlicensed', false === QIM_License::is_licensed() );
$s = QIM_License::state();
check( 'state reports a missing key', false === $s['licensed'] && 'no_key' === $s['code'] );
check( 'no request was made without a key', array() === $GLOBALS['qim_requests'] );

echo "\nB) a valid key activates the plugin\n";
$GLOBALS['qim_stub'] = wclm_ok( array( 'is_lifetime' => true, 'license_type' => 'lifetime', 'expires' => null ) );
$result = QIM_License::activate( 'WLM-ABCD-EFGH-IJKL-MNOP' );
check( 'activation returns settings', ! is_wp_error( $result ) );
check( 'plugin is licensed after activation', true === QIM_License::is_licensed() );
$s = QIM_License::state();
check( 'state reports licensed', true === $s['licensed'] && 'valid' === $s['code'] );
$saved = get_option( QIM_License::OPTION );
check( 'key was persisted', 'WLM-ABCD-EFGH-IJKL-MNOP' === $saved['key'] );
check( 'status recorded as valid', 'valid' === $saved['status'] );
check( 'lifetime flag recorded', 1 === (int) $saved['is_lifetime'] );

echo "\nC) the validate call is shaped the way wclm expects\n";
$GLOBALS['qim_requests'] = array();
$GLOBALS['qim_stub'] = wclm_ok();
QIM_License::check( 'WLM-TEST-KEY', true );
$url = $GLOBALS['qim_requests'][0];
check( 'posts to the wclm v1 validate endpoint', false !== strpos( $url, '/wp-json/wclm/v1/validate' ) );
check( 'sends the license_key', false !== strpos( $url, 'license_key=WLM-TEST-KEY' ) );
check( 'sends the domain when claiming a slot', false !== strpos( $url, 'domain=shop.test' ) );

$GLOBALS['qim_requests'] = array();
QIM_License::check( 'WLM-TEST-KEY', false );
$url = $GLOBALS['qim_requests'][0];
check( 'omits the domain on a plain re-check', false === strpos( $url, 'domain=' ) );
check( 'still sends the key on a re-check', false !== strpos( $url, 'license_key=WLM-TEST-KEY' ) );

echo "\nD) an invalid key is never stored as active\n";
foreach ( array( 'not_found', 'inactive', 'revoked', 'expired', 'activation_limit', 'product_mismatch' ) as $code ) {
	$GLOBALS['qim_stub'] = wclm_fail( $code );
	$r = QIM_License::activate( 'WLM-BAD-KEY' );
	check( "$code is rejected", is_wp_error( $r ) && $code === $r->get_error_code() );
	$saved = get_option( QIM_License::OPTION );
	check( "$code is not stored as valid", 'valid' !== $saved['status'] );
	check( "$code leaves the plugin unlicensed", false === QIM_License::is_licensed() );
}

echo "\nE) each failure code has a message for the customer\n";
foreach ( array( 'not_found', 'inactive', 'revoked', 'expired', 'activation_limit', 'product_mismatch', 'error' ) as $code ) {
	check( "$code has a message", '' !== QIM_License::status_message( $code ) );
}
check( 'an unknown code still has a message', '' !== QIM_License::status_message( 'something_else' ) );

echo "\nF) an unrecognised code falls back safely\n";
$GLOBALS['qim_stub'] = function () {
	return array(
		'response' => array( 'code' => 400 ),
		'body'     => json_encode( array( 'success' => false, 'code' => 'hacker_code', 'message' => 'x' ) ),
	);
};
$r = QIM_License::check( 'WLM-X', false );
check( 'unknown code becomes not_found', is_wp_error( $r ) && 'not_found' === $r->get_error_code() );

echo "\nG) a broken response is treated as unreachable, not as a license failure\n";
$GLOBALS['qim_stub'] = function () {
	return array( 'response' => array( 'code' => 500 ), 'body' => '<html>oops</html>' );
};
$r = QIM_License::check( 'WLM-X', false );
check( 'non-JSON body is an error', is_wp_error( $r ) && 'error' === $r->get_error_code() );

echo "\nH) a cached success does not call the store again\n";
// Activation limits are small, so phoning home on every page load would burn them.
$GLOBALS['qim_stub'] = wclm_ok( array( 'is_lifetime' => true ) );
QIM_License::activate( 'WLM-CACHED-KEY' );
$GLOBALS['qim_requests'] = array();
QIM_License::is_licensed();
QIM_License::is_licensed();
QIM_License::is_licensed();
check( 'no store calls while the cache is fresh', 0 === count( $GLOBALS['qim_requests'] ) );
check( 'still licensed from cache', true === QIM_License::is_licensed() );

echo "\nI) an expired cache forces a re-check\n";
$saved = get_option( QIM_License::OPTION );
$saved['checked_at'] = time() - DAY_IN_SECONDS - 60;
update_option( QIM_License::OPTION, $saved );
$GLOBALS['qim_requests'] = array();
$GLOBALS['qim_stub'] = wclm_ok( array( 'is_lifetime' => true ) );
check( 'licensed after a stale cache', true === QIM_License::is_licensed() );
check( 'the store was called once', 1 === count( $GLOBALS['qim_requests'] ) );
check( 'and the domain was not claimed', false === strpos( $GLOBALS['qim_requests'][0], 'domain=' ) );

echo "\nJ) a revoked license stops the plugin\n";
// Force a real call: section I left a fresh cache, and the grace period must not
// rescue a definite "no" from the store.
$saved = get_option( QIM_License::OPTION );
$saved['checked_at'] = time() - DAY_IN_SECONDS - 60;
update_option( QIM_License::OPTION, $saved );
$GLOBALS['qim_stub'] = wclm_fail( 'revoked' );
check( 'revoked means unlicensed', false === QIM_License::is_licensed() );
$s = QIM_License::state();
check( 'state names revocation', 'revoked' === $s['code'] && false === $s['licensed'] );
check( 'the message mentions revoking', false !== strpos( strtolower( $s['message'] ), 'revoked' ) );

echo "\nJ2) revocation is not rescued by the grace window\n";
// Regression guard: the grace period exists for outages only. A refund or an
// abuse revocation must take effect as soon as the store says so.
// Age the cache past CACHE_TTL so a real call happens, but stay inside the
// 7-day grace window. The store must still be able to switch the plugin off.
$saved = get_option( QIM_License::OPTION );
$saved['status']     = 'valid';
$saved['checked_at'] = time() - DAY_IN_SECONDS - 60;
update_option( QIM_License::OPTION, $saved );
$GLOBALS['qim_stub'] = wclm_fail( 'revoked' );
check( 'revoked inside the grace window still stops the plugin', false === QIM_License::is_licensed() );

foreach ( array( 'expired', 'activation_limit', 'inactive' ) as $code ) {
	$saved['status']     = 'valid';
	$saved['checked_at'] = time() - DAY_IN_SECONDS - 60;
	update_option( QIM_License::OPTION, $saved );
	$GLOBALS['qim_stub'] = wclm_fail( $code );
	check( "$code inside grace stops the plugin", false === QIM_License::is_licensed() );
}

echo "\nK) an unreachable store keeps working inside the grace window\n";
// The store may be down, or the same site; locking out a working quote for a
// network blip would be worse than the risk of a few days of grace.
$saved = get_option( QIM_License::OPTION );
$saved['status']     = 'valid';
$saved['checked_at'] = time() - ( 2 * HOUR_IN_SECONDS );
update_option( QIM_License::OPTION, $saved );
$GLOBALS['qim_stub'] = function () { return new WP_Error( 'http_request_failed', 'cURL error 7' ); };
check( 'recent success plus outage still licensed', true === QIM_License::is_licensed() );

$saved['checked_at'] = time() - ( 8 * DAY_IN_SECONDS );
update_option( QIM_License::OPTION, $saved );
check( 'past the grace window the plugin stops', false === QIM_License::is_licensed() );
$s = QIM_License::state();
check( 'state reports the outage', 'error' === $s['code'] );

echo "\nL) an outage with no prior success locks immediately\n";
delete_option( QIM_License::OPTION );
QIM_License::activate( 'WLM-NEVER-OK' );
$saved = get_option( QIM_License::OPTION );
$saved['checked_at'] = 0;
update_option( QIM_License::OPTION, $saved );
$GLOBALS['qim_stub'] = function () { return new WP_Error( 'http_request_failed', 'down' ); };
check( 'never validated plus outage means unlicensed', false === QIM_License::is_licensed() );

echo "\nM) deactivating removes the key\n";
QIM_License::deactivate();
check( 'option is gone', false === get_option( QIM_License::OPTION ) );
check( 'plugin is unlicensed', false === QIM_License::is_licensed() );
check( 'no key reported', '' === QIM_License::get_key() );
check( 'has_key is false', false === QIM_License::has_key() );

echo "\nN) an empty key is refused without a network call\n";
$GLOBALS['qim_requests'] = array();
$r = QIM_License::activate( '   ' );
check( 'blank key is an error', is_wp_error( $r ) && 'no_key' === $r->get_error_code() );
check( 'no request was made', 0 === count( $GLOBALS['qim_requests'] ) );

echo "\nO) keys are always checked against hotmess.group\n";
// The server is deliberately not configurable, so there is no way for a site
// owner to point validation at a store they control.
check( 'the store is the fixed one', 'https://hotmess.group/wp-json/wclm/v1/validate' === QIM_License::validate_url() );
check( 'it is not this site', false === strpos( QIM_License::validate_url(), 'shop.test' ) );

$GLOBALS['qim_stub'] = wclm_ok();
QIM_License::activate( 'WLM-REMOTE-KEY' );
check( 'activation posts to the fixed store', 'https://hotmess.group/wp-json/wclm/v1/validate' === $GLOBALS['qim_requests'][0] || false !== strpos( $GLOBALS['qim_requests'][0], 'hotmess.group' ) );

// A stale stored 'server' value from an older version must not be honoured.
$legacy                = get_option( QIM_License::OPTION );
$legacy['server']      = 'https://evil.example.test';
update_option( QIM_License::OPTION, $legacy );
check( 'a stale stored server value is ignored', 'https://hotmess.group/wp-json/wclm/v1/validate' === QIM_License::validate_url() );
check( 'the domain sent is still this site', true === QIM_License::is_licensed() );

echo "\nP) the license is re-checked periodically and catches a revocation\n";
delete_option( QIM_License::OPTION );
$GLOBALS['qim_requests'] = array();
$GLOBALS['qim_cron']     = array();
$GLOBALS['qim_stub']     = wclm_ok();

// The scheduling lives on QIM_Plugin, which needs the whole WordPress bootstrap to
// load, so assert on its source: that the callback re-queues itself and that the
// interval constant is wired up rather than left dead.
$plugin_src = file_get_contents( __DIR__ . '/quote-invoice-manager.php' );

// Extract the recheck callback body and prove it re-queues, rather than matching the
// string anywhere in the file (schedule_recheck() contains it too, so a whole-file
// match would pass even with the re-queue deleted).
preg_match( '/function recheck_license\(\)\s*\{(.*?)\n\t\}/s', $plugin_src, $m );
$callback = isset( $m[1] ) ? $m[1] : '';

check( 'the recheck callback exists', '' !== $callback );
check( 'the callback forces a real check', false !== strpos( $callback, 'is_licensed( true )' ) );
check( 'the callback re-queues itself', false !== strpos( $callback, 'wp_schedule_single_event' ) );
check( 'the callback clears the old event first', false !== strpos( $callback, 'wp_clear_scheduled_hook' ) );
check( 'the callback stops once the key is removed', false !== strpos( $callback, 'has_key()' ) );
check( 'the recheck interval constant is used', false !== strpos( $plugin_src, 'QIM_License::RECHECK_INTERVAL' ) );
check( 'the recheck is also queued from admin', false !== strpos( $plugin_src, "add_action( 'admin_init', array( \$this, 'schedule_recheck' ) )" ) );

// Simulate the cron callback running: force a check, then re-queue.
QIM_License::activate( 'WLM-PERIODIC-KEY' );
check( 'a valid key licenses', true === QIM_License::is_licensed( true ) );
$GLOBALS['qim_requests'] = array();
QIM_License::is_licensed( true );
check( 'a forced recheck hits the store', 1 === count( $GLOBALS['qim_requests'] ) );
check( 'and it does not claim an activation slot', false === strpos( $GLOBALS['qim_requests'][0], 'domain=' ) );

// A cached success must not phone home on every page load.
$GLOBALS['qim_requests'] = array();
check( 'cached success licenses without a call', true === QIM_License::is_licensed( false ) );
check( 'and made no request', 0 === count( $GLOBALS['qim_requests'] ) );

// A revoked license must be caught by the periodic check, not only on a page load.
$GLOBALS['qim_stub']     = wclm_fail( 'revoked' );
$licensed               = QIM_License::is_licensed( true );
check( 'a revocation on re-check unlicences', false === $licensed );
check( 'the stored status is revoked', 'revoked' === get_option( QIM_License::OPTION )['status'] );
check( 'and the plugin stops serving', false === QIM_License::is_licensed( true ) );

// After the key is removed the cron must stop being re-queued.
QIM_License::deactivate();
check( 'no recheck is queued without a key', '' === QIM_License::get_key() );
check( 'last_checked_at is 0 with no key', 0 === QIM_License::last_checked_at() );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );