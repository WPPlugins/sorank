<?php
/**
 * Fires when the Sorank plugin is uninstalled from WordPress.
 *
 * Removes every option the plugin writes (encrypted access token, connection
 * metadata, settings) so that uninstalling truly deletes the plugin's state.
 *
 * @package Sorank
 */

// WordPress sets WP_UNINSTALL_PLUGIN when this file is loaded through the
// official uninstall flow. Any direct access must be rejected.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-sorank-publication-registry.php';
Sorank_Publication_Registry::uninstall();

$sorank_options = array(
	'sorank_access_token',
	'sorank_connected_email',
	'sorank_connected_site_url',
	'sorank_connected_at',
	'sorank_paired_user_id',
	'sorank_theme_builder_compat',
	'sorank_generated_layout_repair',
	'sorank_generated_layout_repair_offset',
	'sorank_media_cleanup',
	'sorank_media_cleanup_cursor',
	'sorank_indexnow_key',
);

foreach ( $sorank_options as $sorank_option_key ) {
	delete_option( $sorank_option_key );
	delete_site_option( $sorank_option_key );
}

// Markers of the media cleanup on the images Sorank uploaded (last reuse,
// pending deletion).
foreach ( array( '_sorank_image_used_at', '_sorank_image_deleting' ) as $sorank_meta_key ) {
	delete_post_meta_by_key( $sorank_meta_key );
}

// Best-effort cleanup of any leftover pairing transients. We do not know the
// state nonces, but the prefix is fixed and short-lived so a broad delete is
// safe. Uninstall is a one-shot operation, so caching APIs are intentionally
// not used here.
global $wpdb;
if ( isset( $wpdb ) ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-shot cleanup at uninstall; no caching layer is appropriate. There is no WP core helper to bulk-delete a prefix of transient options.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_sorank_pairing_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_sorank_pairing_' ) . '%'
		)
	);
}
