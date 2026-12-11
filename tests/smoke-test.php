<?php
/**
 * Integration smoke test for WP Social Post Graphics.
 *
 * Usage:
 *   WP_LOAD_PATH=/path/to/wordpress php tests/smoke-test.php
 *
 * The script creates a temporary source image and post inside a loaded WordPress
 * environment, runs the plugin generation pipeline, and validates output files,
 * attachment metadata, carousel slide generation, and public sanitizers.
 *
 * @package WPSocialPostGraphics
 */

if ( ! defined( 'ABSPATH' ) ) {
	$wp_load_path = getenv( 'WP_LOAD_PATH' );
	$wp_load_file = $wp_load_path ? rtrim( $wp_load_path, '/\\' ) . '/wp-load.php' : dirname( __DIR__, 4 ) . '/wp-load.php';

	if ( ! is_readable( $wp_load_file ) ) {
		fwrite( STDERR, "Unable to find wp-load.php. Set WP_LOAD_PATH to a WordPress installation.\n" );
		exit( 1 );
	}

	require_once $wp_load_file;
}

if ( ! class_exists( 'WPSocialPostGraphics\\Plugin' ) ) {
	require_once dirname( __DIR__ ) . '/wp-social-post-graphics.php';
}

if ( ! function_exists( 'imagecreatetruecolor' ) ) {
	fwrite( STDERR, "PHP GD is required for the smoke test.\n" );
	exit( 1 );
}

use WPSocialPostGraphics\Plugin;

/**
 * Assert a smoke-test condition.
 *
 * @param bool   $condition Condition result.
 * @param string $message   Failure message.
 */
function wpspg_smoke_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Create a small JPEG fixture image.
 *
 * @param string $path Fixture path.
 */
function wpspg_smoke_create_fixture_image( string $path ): void {
	$image = imagecreatetruecolor( 640, 360 );
	wpspg_smoke_assert( false !== $image, 'Could not create fixture image resource.' );

	$background = imagecolorallocate( $image, 35, 75, 135 );
	$accent     = imagecolorallocate( $image, 245, 190, 65 );
	$text       = imagecolorallocate( $image, 255, 255, 255 );

	imagefilledrectangle( $image, 0, 0, 639, 359, $background );
	imagefilledellipse( $image, 500, 140, 220, 220, $accent );
	imagestring( $image, 5, 36, 36, 'WPSPG smoke fixture', $text );

	wpspg_smoke_assert( imagejpeg( $image, $path, 90 ), 'Could not write fixture image.' );
	imagedestroy( $image );
}

$created_post_ids       = array();
$created_attachment_ids = array();
$fixture_path           = '';
$previous_option        = get_option( 'wpspg_settings', null );
$had_previous_option    = false !== $previous_option;
$exit_code              = 0;

try {
	$uploads     = wp_upload_dir();
	$fixture_dir = trailingslashit( $uploads['basedir'] ) . 'wpspg-smoke-fixtures';
	wpspg_smoke_assert( wp_mkdir_p( $fixture_dir ), 'Could not create fixture directory.' );

	$fixture_path = trailingslashit( $fixture_dir ) . 'source-' . wp_generate_uuid4() . '.jpg';
	wpspg_smoke_create_fixture_image( $fixture_path );

	$source_attachment_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'WPSPG smoke source',
			'post_status'    => 'inherit',
		),
		$fixture_path
	);
	wpspg_smoke_assert( ! is_wp_error( $source_attachment_id ) && $source_attachment_id > 0, 'Could not create source attachment.' );
	$created_attachment_ids[] = (int) $source_attachment_id;

	require_once ABSPATH . 'wp-admin/includes/image.php';
	wp_update_attachment_metadata( $source_attachment_id, wp_generate_attachment_metadata( $source_attachment_id, $fixture_path ) );

	$post_id = wp_insert_post(
		array(
			'post_title'   => 'WPSPG Smoke Test Post',
			'post_content' => 'Smoke test content for social graphic composition.',
			'post_status'  => 'publish',
			'post_type'    => 'post',
		)
	);
	wpspg_smoke_assert( ! is_wp_error( $post_id ) && $post_id > 0, 'Could not create smoke test post.' );
	$created_post_ids[] = (int) $post_id;
	update_post_meta( $post_id, '_thumbnail_id', $source_attachment_id );

	$plugin = Plugin::instance();
	update_post_meta( $post_id, '_wpspg_category_badge_text', 'Smoke Badge' );
	update_post_meta( $post_id, '_wpspg_dimensions', $plugin->sanitize_dimensions_meta( array( 'square', 'invalid', 'story' ) ) );
	update_post_meta(
		$post_id,
		'_wpspg_carousel_slides',
		$plugin->sanitize_carousel_slides_meta(
			array(
				array(
					'text'     => "# Carousel One\nA generated slide.",
					'badge'    => 'Slide Badge',
					'image_id' => $source_attachment_id,
				),
			)
		)
	);

	update_option(
		'wpspg_settings',
		$plugin->sanitize_settings(
			array(
				'enabled_dimensions'          => array( 'square' ),
				'overlay_opacity'             => 35,
				'border_thickness'            => 2,
				'border_padding'              => 24,
				'border_radius'               => 18,
				'frame_shadow_enabled'        => false,
				'title_shadow_enabled'        => false,
				'badge_shadow_enabled'        => false,
				'carousel_shadow_enabled'     => false,
				'custom_site_url_text'        => 'example.test',
				'image_display_mode'          => 'centered_contained_blur',
				'gradient_direction'          => 'top_to_bottom',
				'title_vertical_alignment'    => 'bottom',
				'carousel_vertical_alignment' => 'middle',
			)
		)
	);

	$sanitized_dimensions = $plugin->sanitize_dimensions_meta( array( 'square', 'bad', 'story', 'square' ) );
	wpspg_smoke_assert( array( 'square', 'story' ) === $sanitized_dimensions, 'Dimension sanitizer did not filter and de-duplicate values.' );

	wpspg_smoke_assert( 'split_panel' === $plugin->sanitize_layout_meta( 'split_panel' ), 'Layout sanitizer rejected a valid layout.' );
	wpspg_smoke_assert( '' === $plugin->sanitize_layout_meta( 'nonsense' ), 'Layout sanitizer accepted an unknown layout.' );
	wpspg_smoke_assert( 'side' === $plugin->sanitize_split_direction_meta( 'side' ), 'Direction sanitizer rejected a valid direction.' );
	wpspg_smoke_assert( '' === $plugin->sanitize_split_direction_meta( 'diagonal' ), 'Direction sanitizer accepted an unknown direction.' );

	$sanitized_slides = $plugin->sanitize_carousel_slides_meta(
		array(
			array( 'text' => '<strong>Allowed text</strong>', 'badge' => '<b>Badge</b>', 'image_id' => $source_attachment_id ),
			array( 'text' => '', 'badge' => 'Empty text is skipped', 'image_id' => 999999999 ),
		)
	);
	wpspg_smoke_assert( 1 === count( $sanitized_slides ), 'Carousel sanitizer did not remove invalid slides.' );
	wpspg_smoke_assert( 'Allowed text' === $sanitized_slides[0]['text'], 'Carousel sanitizer did not strip markup.' );
	wpspg_smoke_assert( 'Badge' === $sanitized_slides[0]['badge'], 'Carousel sanitizer did not sanitize badge text.' );

	foreach ( array( 'split_panel', 'typographic' ) as $layout ) {
		update_post_meta( $post_id, '_wpspg_layout', $layout );
		$layout_result = $plugin->generate_graphics_for_post( $post_id, true );
		wpspg_smoke_assert( empty( $layout_result['errors'] ), 'Generation errors with layout ' . $layout . ': ' . implode( '; ', $layout_result['errors'] ) );
	}
	delete_post_meta( $post_id, '_wpspg_layout' );

	$result = $plugin->generate_graphics_for_post( $post_id, true );
	wpspg_smoke_assert( empty( $result['errors'] ), 'Generation errors: ' . implode( '; ', $result['errors'] ) );
	wpspg_smoke_assert( 2 === (int) $result['count'], 'Expected one primary image and one carousel slide.' );

	$generated = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => '_wpspg_generated_for_post',
			'meta_value'     => $post_id,
		)
	);
	wpspg_smoke_assert( 2 === count( $generated ), 'Expected two generated attachments.' );
	$created_attachment_ids = array_merge( $created_attachment_ids, array_map( 'intval', $generated ) );

	$dimension_keys = array();
	foreach ( $generated as $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		wpspg_smoke_assert( is_readable( $file ), 'Generated file is not readable.' );
		wpspg_smoke_assert( array( 1080, 1080 ) === array_slice( getimagesize( $file ), 0, 2 ), 'Generated image dimensions are not 1080x1080.' );

		$metadata = wp_get_attachment_metadata( $attachment_id );
		wpspg_smoke_assert( is_array( $metadata ), 'Generated attachment metadata is missing.' );
		wpspg_smoke_assert( 1080 === (int) $metadata['width'] && 1080 === (int) $metadata['height'], 'Generated attachment metadata dimensions are incorrect.' );
		wpspg_smoke_assert( (int) get_post_meta( $attachment_id, '_wpspg_generated_for_post', true ) === (int) $post_id, 'Generated attachment source-post meta is incorrect.' );

		$dimension_keys[] = get_post_meta( $attachment_id, '_wpspg_dimension', true );
	}

	sort( $dimension_keys );
	wpspg_smoke_assert( array( 'square', 'square-carousel-1' ) === $dimension_keys, 'Generated dimension keys do not include the carousel slide.' );

	echo "WP Social Post Graphics smoke test passed.\n";
} catch ( Throwable $exception ) {
	fwrite( STDERR, 'WP Social Post Graphics smoke test failed: ' . $exception->getMessage() . "\n" );
	$exit_code = 1;
} finally {
	foreach ( array_unique( $created_attachment_ids ) as $attachment_id ) {
		wp_delete_attachment( $attachment_id, true );
	}

	foreach ( array_unique( $created_post_ids ) as $post_id ) {
		wp_delete_post( $post_id, true );
	}

	if ( $fixture_path && file_exists( $fixture_path ) ) {
		unlink( $fixture_path );
	}

	if ( $had_previous_option ) {
		update_option( 'wpspg_settings', $previous_option );
	} else {
		delete_option( 'wpspg_settings' );
	}
}

exit( $exit_code );
