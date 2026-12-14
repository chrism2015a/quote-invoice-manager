<?php
/**
 * Plugin Name:       Quote & Invoice Manager
 * Plugin URI:        https://github.com/chrism2015a/quote-invoice-manager
 * Description:       Create custom quotes, get them approved, and generate WooCommerce-payable invoices — a lightweight SproutInvoice-style workflow.
 * Version:           0.8.2-diag
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            chrism2015a
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       quote-invoice-manager
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'QIM_VERSION', '0.8.2-diag' );
define( 'QIM_FILE', __FILE__ );
define( 'QIM_PATH', plugin_dir_path( __FILE__ ) );
define( 'QIM_URL', plugin_dir_url( __FILE__ ) );

require_once QIM_PATH . 'includes/qim-functions.php';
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