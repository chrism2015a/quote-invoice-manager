<?php
/**
 * Plugin Name:       Quote & Invoice Manager
 * Plugin URI:        https://github.com/chrism2015a/quote-invoice-manager
 * Description:       Create custom quotes, get them approved, and generate WooCommerce-payable invoices — a lightweight SproutInvoice-style workflow.
 * Version:           0.10.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Mottershead IT Services
 * Author URI:        https://www.mottershead.co.uk
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       quote-invoice-manager
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'QIM_VERSION', '0.10.1' );
define( 'QIM_FILE', __FILE__ );
define( 'QIM_PATH', plugin_dir_path( __FILE__ ) );
define( 'QIM_URL', plugin_dir_url( __FILE__ ) );

require_once QIM_PATH . 'includes/qim-functions.php';
require_once QIM_PATH . 'includes/class-qim-license.php';
require_once QIM_PATH . 'includes/class-qim-install.php';
require_once QIM_PATH . 'includes/class-qim-settings.php';
require_once QIM_PATH . 'includes/class-qim-quote.php';
require_once QIM_PATH . 'includes/class-qim-invoice.php';
require_once QIM_PATH . 'includes/class-qim-woocommerce.php';
require_once QIM_PATH . 'includes/class-qim-emails.php';
require_once QIM_PATH . 'includes/class-qim-shortcodes.php';
require_once QIM_PATH . 'includes/class-qim-frontend.php';
require_once QIM_PATH . 'includes/class-qim-portal.php';
require_once QIM_PATH . 'includes/class-qim-urls.php';
require_once QIM_PATH . 'admin/class-qim-admin.php';

/**
 * Main plugin instance accessor.
 *
 * @return QIM_Plugin
 */
function qim() {
	return QIM_Plugin::instance();
}

/**
 * Main plugin bootstrap class.
 */
final class QIM_Plugin {

	/** @var QIM_Plugin|null */
	private static $instance = null;

	/** @var QIM_Settings */
	public $settings;

	/** @var QIM_Admin */
	public $admin;

	/** @var QIM_WooCommerce */
	public $woocommerce;

	/** @var QIM_Shortcodes */
	public $shortcodes;

	/** @var QIM_Frontend */
	public $frontend;

	/** @var QIM_Portal */
	public $portal;

	/** @var QIM_Urls */
	public $urls;

	/** @var QIM_Emails */
	public $emails;

	/**
	 * @return QIM_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->settings    = new QIM_Settings();
		$this->woocommerce = new QIM_WooCommerce();
		$this->emails      = new QIM_Emails();
		$this->shortcodes  = new QIM_Shortcodes();
		$this->frontend    = new QIM_Frontend();
		$this->portal      = new QIM_Portal();
		$this->urls        = new QIM_Urls();
		$this->admin       = new QIM_Admin( $this->settings );

		register_activation_hook( QIM_FILE, array( 'QIM_Install', 'activate' ) );

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'init', array( $this, 'maybe_register_post_types' ), 5 );
		// Quotes/invoices use our items UI instead of the WP editor.
		add_action( 'init', array( $this, 'strip_editor_support' ), 20 );
		// Ensure the portal page exists even when the plugin was updated
		// (activation hook only fires on a fresh activate).
		add_action( 'admin_init', array( 'QIM_Install', 'maybe_create_portal_page' ) );

		// License: the admin UI (and so the key entry form) must load whether or not
		// the plugin is licensed, otherwise there is no way to fix an expired key.
		// Only the customer-facing side is gated (see QIM_License usage in the
		// portal/shortcodes/frontend/woocommerce classes).
		add_action( 'admin_init', array( $this, 'handle_license_form' ) );

		// The license re-check must be queued from admin as well as the front end:
		// 'wp' does not fire in admin, so an admin-only site would never schedule it.
		add_action( 'admin_init', array( $this, 'schedule_recheck' ) );
		add_action( 'wp', array( $this, 'schedule_recheck' ) );
		add_action( 'qim_license_recheck', array( __CLASS__, 'recheck_license' ) );
	}

	/**
	 * Whether the paid (customer-facing) functionality is allowed to run.
	 *
	 * The admin screens always load; only the customer-facing side sits behind this.
	 *
	 * @return bool
	 */
	public function is_licensed() {
		return QIM_License::is_licensed();
	}

	/**
	 * Handle the activate / deactivate / recheck license form.
	 */
	public function handle_license_form() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$action = isset( $_POST['qim_license_action'] ) ? sanitize_key( wp_unslash( $_POST['qim_license_action'] ) ) : '';
		if ( '' === $action ) {
			return;
		}

		check_admin_referer( 'qim_license' );

		if ( 'deactivate' === $action ) {
			QIM_License::deactivate();
			set_transient( 'qim_license_notice', array( 'type' => 'updated', 'text' => __( 'License key removed.', 'quote-invoice-manager' ) ) );
			wp_safe_redirect( remove_query_arg( array( 'qim_license_action', '_wpnonce' ) ) );
			exit;
		}

		if ( 'recheck' === $action ) {
			delete_transient( 'qim_license_notice' );
			if ( QIM_License::is_licensed( true ) ) {
				set_transient( 'qim_license_notice', array( 'type' => 'updated', 'text' => __( 'License re-verified with the store.', 'quote-invoice-manager' ) ) );
			} else {
				$state = QIM_License::state();
				set_transient( 'qim_license_notice', array( 'type' => 'error', 'text' => $state['message'] ) );
			}
			wp_safe_redirect( remove_query_arg( array( 'qim_license_action', '_wpnonce' ) ) );
			exit;
		}

		if ( 'activate' === $action ) {
			$key = isset( $_POST['qim_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['qim_license_key'] ) ) : '';
			delete_transient( 'qim_license_notice' );

			$result = QIM_License::activate( $key );
			if ( is_wp_error( $result ) ) {
				set_transient( 'qim_license_notice', array( 'type' => 'error', 'text' => $result->get_error_message() ) );
			} else {
				set_transient( 'qim_license_notice', array( 'type' => 'updated', 'text' => __( 'License activated. The quote and invoice workflow is now running.', 'quote-invoice-manager' ) ) );
			}
			// Strip the key from the query string so it never lands in browser history
			// or a Referer header.
			wp_safe_redirect( remove_query_arg( array( 'qim_license_action', '_wpnonce', 'qim_license_key' ) ) );
			exit;
		}
	}

	/**
	 * Make sure the periodic license re-check is queued.
	 *
	 * Deliberately not tied to the cache TTL: the re-check is the thing that
	 * notices a revocation while nobody is loading a page, so it has to run
	 * whether or not the cache still looks valid.
	 */
	public function schedule_recheck() {
		if ( ! QIM_License::has_key() ) {
			return;
		}
		if ( ! wp_next_scheduled( 'qim_license_recheck' ) ) {
			wp_schedule_single_event( time() + QIM_License::RECHECK_INTERVAL, 'qim_license_recheck' );
		}
	}

	/**
	 * Cron: refresh the cached license result.
	 *
	 * Runs on a spawned request, so it must not claim an activation slot. Re-queues
	 * itself: wp_schedule_single_event fires once, so without this the license would
	 * be verified exactly once and never again.
	 */
	public static function recheck_license() {
		QIM_License::is_licensed( true );
		wp_clear_scheduled_hook( 'qim_license_recheck' );
		if ( QIM_License::has_key() ) {
			wp_schedule_single_event( time() + QIM_License::RECHECK_INTERVAL, 'qim_license_recheck' );
		}
	}

	/**
	 * Remove the standard editor from quote/invoice post types so the
	 * items meta box is the only editing surface.
	 */
	public function strip_editor_support() {
		remove_post_type_support( QIM_Quote::POST_TYPE, 'editor' );
		if ( post_type_exists( QIM_Invoice::POST_TYPE ) ) {
			remove_post_type_support( QIM_Invoice::POST_TYPE, 'editor' );
		}
	}

	public function load_textdomain() {
		load_plugin_textdomain( 'quote-invoice-manager', false, dirname( plugin_basename( QIM_FILE ) ) . '/languages' );
	}

	/**
	 * Register the Quote and Invoice post types. WooCommerce hooks are only
	 * added when WooCommerce is active, but the CPTs always exist so the
	 * quote workflow never breaks.
	 */
	public function maybe_register_post_types() {
		QIM_Quote::register_post_type();
		// Always register the invoice CPT: quotes must be approvable (and
		// invoices creatable) even if WooCommerce is temporarily inactive.
		QIM_Invoice::register_post_type();
		if ( $this->woocommerce->is_active() ) {
			add_action( 'init', array( $this->woocommerce, 'register_hooks' ), 20 );
		}
	}
}

qim();