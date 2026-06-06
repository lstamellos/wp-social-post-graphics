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
