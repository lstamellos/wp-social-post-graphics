<?php
/**
 * Uninstall cleanup for WP Social Post Graphics.
 *
 * @package WPSocialPostGraphics
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_post_meta_by_key( '_wpspg_generated_for_post' );
delete_post_meta_by_key( '_wpspg_dimension' );
delete_post_meta_by_key( '_wpspg_social_graphic_id' );
delete_post_meta_by_key( '_wpspg_category_badge_text' );
delete_post_meta_by_key( '_wpspg_hide_post_date' );
delete_post_meta_by_key( '_wpspg_carousel_slides' );
delete_post_meta_by_key( '_wpspg_dimensions' );
delete_option( 'wpspg_settings' );
delete_site_transient( 'wpspg_latest_release' );
wp_clear_scheduled_hook( 'wpspg_generate_async' );
