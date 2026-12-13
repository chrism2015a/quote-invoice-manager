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
	}

	public static function deactivate() {
		flush_rewrite_rules();
	}
}

register_deactivation_hook( QIM_FILE, array( 'QIM_Install', 'deactivate' ) );