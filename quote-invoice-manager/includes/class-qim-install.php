<?php
/**
 * Activation / install tasks.
 *
 * @package QIM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles plugin activation.
 */
class QIM_Install {

	public static function activate() {
		qim()->maybe_register_post_types();
		flush_rewrite_rules();

		if ( false === get_option( 'qim_settings' ) ) {
			add_option( 'qim_settings', QIM_Settings::defaults() );
		}

		self::maybe_create_portal_page();
	}

	/**
	 * Create a "My Account" portal page hosting the [qim_portal] shortcode,
	 * unless one already exists.
	 */
	public static function maybe_create_portal_page() {
		$existing = get_page_by_path( 'my-quotes' );
		if ( $existing instanceof WP_Post ) {
			update_option( 'qim_portal_page_id', $existing->ID );
			return;
		}

		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'My Quotes & Invoices', 'quote-invoice-manager' ),
				'post_name'    => 'my-quotes',
				'post_content' => '[qim_portal]',
			)
		);

		if ( $page_id && ! is_wp_error( $page_id ) ) {
			update_option( 'qim_portal_page_id', $page_id );
		}
	}

	public static function deactivate() {
		flush_rewrite_rules();
		wp_clear_scheduled_hook( 'qim_license_recheck' );
		delete_transient( 'qim_license_notice' );
	}
}

register_deactivation_hook( QIM_FILE, array( 'QIM_Install', 'deactivate' ) );