<?php
/**
 * Uninstall handler — removes plugin data when the plugin is deleted.
 *
 * @package QIM
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'qim_settings' );
delete_option( 'qim_quotes_page_id' );

// Remove quote/invoice posts and their meta.
$post_types = array( 'qim_quote', 'qim_invoice' );
foreach ( $post_types as $post_type ) {
	$posts = get_posts(
		array(
			'post_type'      => $post_type,
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	foreach ( $posts as $post_id ) {
		wp_delete_post( $post_id, true );
	}
}