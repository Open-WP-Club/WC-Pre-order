<?php
/**
 * Runs when the plugin is deleted from the Plugins screen: removes its
 * settings and data, unless "Keep data when the plugin is deleted" is ticked
 * in its settings. On multisite every site is cleaned up.
 *
 * The promo code and usage count saved for each customer are removed too. Order notes stay.
 *
 * @package WC_Preorder
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove the plugin's data from the current site.
 */
function wc_preorder_uninstall_site() {
	global $wpdb;

	if ( 'yes' === get_option( 'wc_preorder_keep_data' ) ) {
		return;
	}

	delete_option( 'wc_preorder_settings' );
	delete_metadata( 'user', 0, 'wc_preorder_next_purchase_promo', '', true );
	delete_metadata( 'user', 0, 'wc_preorder_auto_apply_usage', '', true );

	delete_option( 'wc_preorder_keep_data' );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $wc_preorder_site_id ) {
		switch_to_blog( $wc_preorder_site_id );
		wc_preorder_uninstall_site();
		restore_current_blog();
	}
} else {
	wc_preorder_uninstall_site();
}
