<?php
/**
 * Removes the plugin's settings, cached scan and any bulk job. Products it made, and the markers on them, stay: deleting the plugin
 * must not change the catalog. So do its copies of combined products' originals, which may be all that is left of them,
 * unless wp-config.php defines VARCONV_REMOVE_COPIES as true.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'varconv_dismissed' );
delete_option( 'varconv_excluded' );
delete_option( 'varconv_lock' );
delete_option( 'varconv_job' );
delete_option( 'varconv_install' );
delete_option( 'varconv_review_asked' );
delete_option( 'varconv_spelling' ); // From the attribute spelling setting, removed in 0.15.0.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'varconv_bulk_batch' );
}
delete_transient( 'varconv_scan' );
if ( defined( 'VARCONV_REMOVE_COPIES' ) && VARCONV_REMOVE_COPIES ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'varconv_copies' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table.
	delete_option( 'varconv_copies' );
}
delete_metadata( 'user', 0, 'varconv_per_page', '', true );
delete_metadata( 'user', 0, 'varconv_group_products', '', true );
