<?php
/**
 * Uninstall cleanup for WP Social Post Graphics.
 *
 * @package WPSocialPostGraphics
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Delete generated attachments and files when the administrator opted in.
 *
 * Runs for the current site and must be called before the plugin meta is removed.
 */
function wpspg_uninstall_delete_generated_graphics(): void {
	$settings = get_option( 'wpspg_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['delete_graphics_on_uninstall'] ) ) {
		return;
	}

	$ids = get_posts(
		array(
			'post_type'              => 'attachment',
			'post_status'            => 'any',
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_key'               => '_wpspg_generated_for_post',
		)
	);

	foreach ( $ids as $attachment_id ) {
		wp_delete_attachment( (int) $attachment_id, true );
	}

	$uploads = wp_get_upload_dir();
	if ( empty( $uploads['error'] ) ) {
		$directory = trailingslashit( $uploads['basedir'] ) . 'wp-social-post-graphics';
		if ( is_dir( $directory ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( WP_Filesystem() ) {
				global $wp_filesystem;
				$wp_filesystem->delete( $directory, true );
			}
		}
	}
}

/**
 * Remove plugin data for the current site.
 */
function wpspg_uninstall_site(): void {
	wpspg_uninstall_delete_generated_graphics();

	delete_post_meta_by_key( '_wpspg_generated_for_post' );
	delete_post_meta_by_key( '_wpspg_dimension' );
	delete_post_meta_by_key( '_wpspg_social_graphic_id' );
	delete_post_meta_by_key( '_wpspg_category_badge_text' );
	delete_post_meta_by_key( '_wpspg_hide_post_date' );
	delete_post_meta_by_key( '_wpspg_carousel_slides' );
	delete_post_meta_by_key( '_wpspg_dimensions' );
	delete_option( 'wpspg_settings' );
	wp_unschedule_hook( 'wpspg_generate_async' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $wpspg_site_id ) {
		switch_to_blog( (int) $wpspg_site_id );
		wpspg_uninstall_site();
		restore_current_blog();
	}
} else {
	wpspg_uninstall_site();
}

delete_site_transient( 'wpspg_latest_release' );
