<?php
/**
 * Core plugin bootstrap.
 *
 * @package WPSocialPostGraphics
 */

namespace WPSocialPostGraphics;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use WP_Post;
use WP_Query;

// WordPress functions are loaded at runtime.
defined( 'ABSPATH' ) || exit;

/**
 * Generates social media graphics for posts and pages.
 */
final class Plugin {
	/**
	 * Option name for plugin settings.
	 */
	private const OPTION_NAME = 'wpspg_settings';

	/**
	 * Attachment meta key used to identify generated images for a source post.
	 */
	private const GENERATED_FOR_META = '_wpspg_generated_for_post';

	/**
	 * Attachment meta key used to store the generated dimension key.
	 */
	private const DIMENSION_META = '_wpspg_dimension';

	/**
	 * Notice transient prefix.
	 */
	private const NOTICE_PREFIX = 'wpspg_notice_';

	/**
	 * Available social media dimensions.
	 */
	private const DIMENSIONS = array(
		'open_graph' => array(
			'label'       => 'Open Graph / Facebook / LinkedIn Landscape',
			'width'       => 1200,
			'height'      => 630,
			'description' => '1.91:1 landscape preview used by Facebook, LinkedIn, Slack, and many Open Graph consumers.',
		),
		'x_landscape' => array(
			'label'       => 'X / Twitter Landscape',
			'width'       => 1600,
			'height'      => 900,
			'description' => '16:9 landscape card image.',
		),
		'square'     => array(
			'label'       => 'Instagram / Facebook Square',
			'width'       => 1080,
			'height'      => 1080,
			'description' => '1:1 square feed image.',
		),
		'portrait'   => array(
			'label'       => 'Instagram / Pinterest Portrait',
			'width'       => 1080,
			'height'      => 1350,
			'description' => '4:5 portrait feed image.',
		),
		'story'      => array(
			'label'       => 'Stories / Reels / Shorts Cover',
			'width'       => 1080,
			'height'      => 1920,
			'description' => '9:16 vertical story image.',
		),
		'pinterest'  => array(
			'label'       => 'Pinterest Pin',
			'width'       => 1000,
			'height'      => 1500,
			'description' => '2:3 pin image.',
		),
	);

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register WordPress hooks.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'register_image_sizes' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'post_submitbox_misc_actions', array( $this, 'render_submitbox_button' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'admin_post_wpspg_generate', array( $this, 'handle_generate_request' ) );
		add_action( 'transition_post_status', array( $this, 'generate_when_published' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
		add_action( 'pre_get_posts', array( $this, 'filter_generated_media_library' ) );
		add_filter( 'ajax_query_attachments_args', array( $this, 'filter_generated_media_grid' ) );
	}

	/**
	 * Register image sizes that match enabled social media outputs.
	 */
	public function register_image_sizes(): void {
		foreach ( self::DIMENSIONS as $key => $dimension ) {
			add_image_size( 'wpspg-' . $key, $dimension['width'], $dimension['height'], true );
		}
	}

	/**
	 * Register plugin settings.
	 */
	public function register_settings(): void {
		register_setting(
			'wpspg_settings',
			self::OPTION_NAME,
			array(
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => $this->get_default_settings(),
			)
		);
	}

	/**
	 * Register the settings page.
	 */
	public function register_settings_page(): void {
		add_options_page(
			esc_html__( 'Social Post Graphics', 'wp-social-post-graphics' ),
			esc_html__( 'Social Post Graphics', 'wp-social-post-graphics' ),
			'manage_options',
			'wp-social-post-graphics',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Render the settings page.
	 */
	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = $this->get_settings();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Social Post Graphics', 'wp-social-post-graphics' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'wpspg_settings' ); ?>
				<h2><?php esc_html_e( 'Image dimensions', 'wp-social-post-graphics' ); ?></h2>
				<p><?php esc_html_e( 'Choose which common social media graphics should be generated when a post is published or regenerated.', 'wp-social-post-graphics' ); ?></p>
				<table class="widefat striped wpspg-settings-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Generate', 'wp-social-post-graphics' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Format', 'wp-social-post-graphics' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Size', 'wp-social-post-graphics' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Use', 'wp-social-post-graphics' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( self::DIMENSIONS as $key => $dimension ) : ?>
							<tr>
								<td>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[dimensions][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $settings['dimensions'], true ) ); ?> />
								</td>
								<td><?php echo esc_html( $dimension['label'] ); ?></td>
								<td><?php echo esc_html( $dimension['width'] . ' × ' . $dimension['height'] ); ?></td>
								<td><?php echo esc_html( $dimension['description'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<h2><?php esc_html_e( 'Design', 'wp-social-post-graphics' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wpspg_text_color"><?php esc_html_e( 'Text color', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="text" id="wpspg_text_color" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[text_color]" value="<?php echo esc_attr( $settings['text_color'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_accent_color"><?php esc_html_e( 'Border and meta color', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="text" id="wpspg_accent_color" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[accent_color]" value="<?php echo esc_attr( $settings['accent_color'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_gradient_color"><?php esc_html_e( 'Gradient color', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="text" id="wpspg_gradient_color" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[gradient_color]" value="<?php echo esc_attr( $settings['gradient_color'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_custom_font_path"><?php esc_html_e( 'Custom font file path', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="text" id="wpspg_custom_font_path" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[custom_font_path]" value="<?php echo esc_attr( $settings['custom_font_path'] ); ?>" class="large-text" />
							<p class="description"><?php esc_html_e( 'Optional absolute path to a .ttf or .otf file. Leave blank to use a theme font when one can be found, then the server fallback font.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_border_thickness"><?php esc_html_e( 'Border thickness', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_border_thickness" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[border_thickness]" min="0" max="20" value="<?php echo esc_attr( (string) $settings['border_thickness'] ); ?>" /> px</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_border_padding"><?php esc_html_e( 'Border padding from image edge', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_border_padding" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[border_padding]" min="0" max="120" value="<?php echo esc_attr( (string) $settings['border_padding'] ); ?>" /> px</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_border_radius"><?php esc_html_e( 'Border radius', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_border_radius" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[border_radius]" min="0" max="120" value="<?php echo esc_attr( (string) $settings['border_radius'] ); ?>" /> px</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Sanitize settings before saving.
	 *
	 * @param array<string, mixed> $input Raw settings.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$defaults = $this->get_default_settings();
		$settings = $defaults;

		$requested_dimensions = isset( $input['dimensions'] ) && is_array( $input['dimensions'] ) ? $input['dimensions'] : array();
		$settings['dimensions'] = array_values(
			array_intersect(
				array_map( 'sanitize_key', $requested_dimensions ),
				array_keys( self::DIMENSIONS )
			)
		);

		if ( empty( $settings['dimensions'] ) ) {
			$settings['dimensions'] = $defaults['dimensions'];
		}

		foreach ( array( 'text_color', 'accent_color', 'gradient_color' ) as $color_key ) {
			$settings[ $color_key ] = sanitize_hex_color( $input[ $color_key ] ?? '' ) ?: $defaults[ $color_key ];
		}

		$font_path = isset( $input['custom_font_path'] ) ? sanitize_text_field( wp_unslash( $input['custom_font_path'] ) ) : '';
		if ( $font_path && preg_match( '/\.(ttf|otf)$/i', $font_path ) && file_exists( $font_path ) ) {
			$settings['custom_font_path'] = $font_path;
		}

		$settings['border_thickness'] = min( 20, max( 0, absint( $input['border_thickness'] ?? $defaults['border_thickness'] ) ) );
		$settings['border_padding']   = min( 120, max( 0, absint( $input['border_padding'] ?? $defaults['border_padding'] ) ) );
		$settings['border_radius']    = min( 120, max( 0, absint( $input['border_radius'] ?? $defaults['border_radius'] ) ) );

		return $settings;
	}

	/**
	 * Register the generated graphics meta box for supported published content.
	 */
	public function register_meta_box(): void {
		foreach ( $this->get_supported_post_types() as $post_type ) {
			add_meta_box(
				'wpspg-generated-graphics',
				esc_html__( 'Social Post Graphics', 'wp-social-post-graphics' ),
				array( $this, 'render_meta_box' ),
				$post_type,
				'side',
				'high'
			);
		}
	}

	/**
	 * Render the generated graphics meta box.
	 *
	 * @param WP_Post $post Current post object.
	 */
	public function render_meta_box( WP_Post $post ): void {
		$generated_ids = $this->get_generated_attachment_ids( $post->ID );
		?>
		<p><?php esc_html_e( 'Generate share-ready images from this post\'s featured image, title, category, date, logo, and site address.', 'wp-social-post-graphics' ); ?></p>
		<?php $this->render_generate_button( $post->ID, 'button button-primary button-large' ); ?>
		<?php if ( $generated_ids ) : ?>
			<p><a href="<?php echo esc_url( $this->get_media_library_url( $post->ID ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open generated graphics in Media Library', 'wp-social-post-graphics' ); ?></a></p>
			<ul class="wpspg-generated-list">
				<?php foreach ( $generated_ids as $attachment_id ) : ?>
					<li><?php echo esc_html( get_post_meta( $attachment_id, self::DIMENSION_META, true ) ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render an additional generate button in the editor publish box.
	 */
	public function render_submitbox_button(): void {
		global $post;

		if ( ! $post instanceof WP_Post || ! in_array( get_post_type( $post ), $this->get_supported_post_types(), true ) ) {
			return;
		}

		?>
		<div class="misc-pub-section wpspg-submitbox-action">
			<?php $this->render_generate_button( $post->ID, 'button' ); ?>
		</div>
		<?php
	}

	/**
	 * Enqueue editor-only assets.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		wp_enqueue_style(
			'wpspg-admin',
			WPSPG_URL . 'assets/css/admin.css',
			array(),
			WPSPG_VERSION
		);

		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->post_type, $this->get_supported_post_types(), true ) ) {
			return;
		}

		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		wp_enqueue_script(
			'wpspg-admin',
			WPSPG_URL . 'assets/js/admin.js',
			array(),
			WPSPG_VERSION,
			true
		);
		wp_localize_script(
			'wpspg-admin',
			'WPSPG',
			array(
				'postId'      => $post_id,
				'generateUrl' => $post_id ? $this->get_generate_url( $post_id ) : '',
				'buttonText'  => esc_html__( 'Generate social graphics', 'wp-social-post-graphics' ),
			)
		);
	}

	/**
	 * Handle manual generation requests.
	 */
	public function handle_generate_request(): void {
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;

		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to generate graphics for this post.', 'wp-social-post-graphics' ) );
		}

		check_admin_referer( 'wpspg_generate_' . $post_id );

		$result = $this->generate_graphics_for_post( $post_id, true );
		$this->store_generation_notice( $post_id, $result );

		wp_safe_redirect( $this->get_media_library_url( $post_id ) );
		exit;
	}

	/**
	 * Generate graphics the first time content is published.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status.
	 * @param WP_Post $post       Post object.
	 */
	public function generate_when_published( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}

		if ( ! in_array( $post->post_type, $this->get_supported_post_types(), true ) ) {
			return;
		}

		$result = $this->generate_graphics_for_post( $post->ID, true );
		$this->store_generation_notice( $post->ID, $result );
	}

	/**
	 * Render a success or error notice after generation.
	 */
	public function render_admin_notice(): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}

		$notice = get_transient( self::NOTICE_PREFIX . $user_id );
		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( self::NOTICE_PREFIX . $user_id );
		$class = empty( $notice['errors'] ) ? 'notice notice-success is-dismissible' : 'notice notice-warning is-dismissible';
		?>
		<div class="<?php echo esc_attr( $class ); ?>">
			<p>
				<?php
				printf(
					/* translators: 1: generated count, 2: media library URL */
					esc_html__( 'Generated %1$d social media graphics. %2$s', 'wp-social-post-graphics' ),
					absint( $notice['count'] ),
					'<a href="' . esc_url( $notice['url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the generated graphics', 'wp-social-post-graphics' ) . '</a>'
				);
				?>
			</p>
			<?php if ( ! empty( $notice['errors'] ) ) : ?>
				<ul>
					<?php foreach ( $notice['errors'] as $error ) : ?>
						<li><?php echo esc_html( $error ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Filter media list table to generated graphics for a source post.
	 *
	 * @param WP_Query $query Admin media query.
	 */
	public function filter_generated_media_library( WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || 'upload.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return;
		}

		$post_id = isset( $_GET['wpspg_post'] ) ? absint( $_GET['wpspg_post'] ) : 0;
		if ( ! $post_id ) {
			return;
		}

		$query->set( 'post_type', 'attachment' );
		$query->set( 'post_status', 'inherit' );
		$query->set(
			'meta_query',
			array(
				array(
					'key'   => self::GENERATED_FOR_META,
					'value' => $post_id,
				),
			)
		);
	}

	/**
	 * Filter media grid AJAX results to generated graphics for a source post.
	 *
	 * @param array<string, mixed> $query Query args.
	 * @return array<string, mixed>
	 */
	public function filter_generated_media_grid( array $query ): array {
		$post_id = isset( $_REQUEST['query']['wpspg_post'] ) ? absint( $_REQUEST['query']['wpspg_post'] ) : 0;
		if ( ! $post_id ) {
			return $query;
		}

		$query['meta_query'] = array(
			array(
				'key'   => self::GENERATED_FOR_META,
				'value' => $post_id,
			),
		);

		return $query;
	}

	/**
	 * Generate social media graphics for a post.
	 *
	 * @param int  $post_id       Source post ID.
	 * @param bool $replace_files Whether to regenerate existing enabled dimensions.
	 * @return array{count:int, errors:string[]}
	 */
	public function generate_graphics_for_post( int $post_id, bool $replace_files = true ): array {
		$result = array(
			'count'  => 0,
			'errors' => array(),
		);

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			$result['errors'][] = esc_html__( 'Post not found.', 'wp-social-post-graphics' );
			return $result;
		}

		if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagecopyresampled' ) ) {
			$result['errors'][] = esc_html__( 'The PHP GD extension is required to generate social graphics.', 'wp-social-post-graphics' );
			return $result;
		}

		$thumbnail_id = get_post_thumbnail_id( $post_id );
		if ( ! $thumbnail_id ) {
			$result['errors'][] = esc_html__( 'This post needs a featured image before graphics can be generated.', 'wp-social-post-graphics' );
			return $result;
		}

		$source_path = get_attached_file( $thumbnail_id );
		if ( ! $source_path || ! file_exists( $source_path ) ) {
			$result['errors'][] = esc_html__( 'The featured image file could not be found.', 'wp-social-post-graphics' );
			return $result;
		}

		$source_image = $this->create_image_from_file( $source_path );
		if ( ! $source_image ) {
			$result['errors'][] = esc_html__( 'The featured image format is not supported by this server.', 'wp-social-post-graphics' );
			return $result;
		}

		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			$result['errors'][] = $uploads['error'];
			imagedestroy( $source_image );
			return $result;
		}

		$directory = trailingslashit( $uploads['basedir'] ) . 'wp-social-post-graphics/' . $post_id;
		if ( ! wp_mkdir_p( $directory ) ) {
			$result['errors'][] = esc_html__( 'The generated graphics directory could not be created.', 'wp-social-post-graphics' );
			imagedestroy( $source_image );
			return $result;
		}

		$settings = $this->get_settings();
		$logo     = $this->get_logo_image();

		foreach ( $settings['dimensions'] as $dimension_key ) {
			if ( empty( self::DIMENSIONS[ $dimension_key ] ) ) {
				continue;
			}

			$dimension = self::DIMENSIONS[ $dimension_key ];
			$filename  = sanitize_file_name( 'wpspg-' . $post_id . '-' . $dimension_key . '-' . $dimension['width'] . 'x' . $dimension['height'] . '.jpg' );
			$file_path = trailingslashit( $directory ) . $filename;

			$image = $this->compose_social_image( $source_image, $post, $dimension, $settings, $logo );
			if ( ! $image ) {
				$result['errors'][] = sprintf(
					/* translators: %s: dimension label */
					esc_html__( 'Could not compose %s graphic.', 'wp-social-post-graphics' ),
					$dimension['label']
				);
				continue;
			}

			if ( ! imagejpeg( $image, $file_path, 92 ) ) {
				$result['errors'][] = sprintf(
					/* translators: %s: dimension label */
					esc_html__( 'Could not write %s graphic.', 'wp-social-post-graphics' ),
					$dimension['label']
				);
				imagedestroy( $image );
				continue;
			}

			imagedestroy( $image );
			$attachment_id = $this->create_or_update_attachment( $post_id, $dimension_key, $file_path, $filename, $replace_files );

			if ( $attachment_id ) {
				$result['count']++;
			} else {
				$result['errors'][] = sprintf(
					/* translators: %s: dimension label */
					esc_html__( 'Could not add %s graphic to the Media Library.', 'wp-social-post-graphics' ),
					$dimension['label']
				);
			}
		}

		if ( $logo ) {
			imagedestroy( $logo );
		}
		imagedestroy( $source_image );

		return $result;
	}

	/**
	 * Compose a generated social image.
	 *
	 * @param resource             $source_image Featured image resource.
	 * @param WP_Post              $post         Source post.
	 * @param array<string, mixed> $dimension    Target dimension.
	 * @param array<string, mixed> $settings     Plugin settings.
	 * @param resource|null        $logo         Logo image resource.
	 * @return resource|null
	 */
	private function compose_social_image( $source_image, WP_Post $post, array $dimension, array $settings, $logo ) {
		$width  = absint( $dimension['width'] );
		$height = absint( $dimension['height'] );
		$image  = imagecreatetruecolor( $width, $height );

		if ( ! $image ) {
			return null;
		}

		$this->copy_cover_image( $image, $source_image, $width, $height );
		$this->draw_gradient( $image, $width, $height, $settings['gradient_color'] );

		$border_padding   = absint( $settings['border_padding'] );
		$border_thickness = absint( $settings['border_thickness'] );
		$border_radius    = absint( $settings['border_radius'] );
		$accent_color     = $this->allocate_hex_color( $image, $settings['accent_color'] );
		$text_color       = $this->allocate_hex_color( $image, $settings['text_color'] );
		$meta_bg          = imagecolorallocatealpha( $image, 0, 0, 0, 50 );
		$font_path        = $this->get_font_path();

		$this->draw_rounded_border( $image, $border_padding, $border_padding, $width - $border_padding, $height - $border_padding, $border_radius, $border_thickness, $accent_color );

		$inner_padding = max( 24, (int) round( min( $width, $height ) * 0.035 ) );
		$content_left  = $border_padding + $inner_padding;
		$content_right = $width - $border_padding - $inner_padding;
		$meta_top      = $border_padding + $inner_padding;
		$meta_text     = $this->get_post_meta_label( $post );
		$meta_size     = max( 14, (int) round( $width * 0.018 ) );
		$meta_box      = $this->measure_text_box( $meta_text, $font_path, $meta_size );
		$meta_width    = min( $content_right - $content_left, $meta_box['width'] + 28 );
		$meta_height   = $meta_box['height'] + 16;

		imagefilledrectangle( $image, $content_left, $meta_top, $content_left + $meta_width, $meta_top + $meta_height, $meta_bg );
		$this->draw_text( $image, $meta_text, $content_left + 14, $meta_top + $meta_height - 11, $meta_size, $text_color, $font_path );

		$title      = get_the_title( $post );
		$title_size = max( 34, (int) round( $width * 0.056 ) );
		$line_gap   = max( 10, (int) round( $title_size * 0.24 ) );
		$max_title_width = $content_right - $content_left;
		$lines = $this->wrap_text( $title, $font_path, $title_size, $max_title_width );
		$line_height = $this->get_text_height( $font_path, $title_size ) + $line_gap;
		$title_y = $height - $border_padding - $inner_padding - ( count( $lines ) * $line_height );

		foreach ( $lines as $index => $line ) {
			$this->draw_text( $image, $line, $content_left, $title_y + ( $index * $line_height ) + $this->get_text_height( $font_path, $title_size ), $title_size, $text_color, $font_path );
		}

		$this->draw_logo_and_site_url( $image, $logo, $font_path, $settings, $width, $height, $border_padding, $border_thickness );

		return $image;
	}

	/**
	 * Copy and crop the source image so it covers the target canvas.
	 *
	 * @param resource $target Target image.
	 * @param resource $source Source image.
	 * @param int      $width  Target width.
	 * @param int      $height Target height.
	 */
	private function copy_cover_image( $target, $source, int $width, int $height ): void {
		$source_width  = imagesx( $source );
		$source_height = imagesy( $source );
		$scale         = max( $width / $source_width, $height / $source_height );
		$crop_width    = (int) round( $width / $scale );
		$crop_height   = (int) round( $height / $scale );
		$crop_x        = (int) max( 0, ( $source_width - $crop_width ) / 2 );
		$crop_y        = (int) max( 0, ( $source_height - $crop_height ) / 2 );

		imagecopyresampled( $target, $source, 0, 0, $crop_x, $crop_y, $width, $height, $crop_width, $crop_height );
	}

	/**
	 * Draw a dark-to-transparent vertical gradient.
	 *
	 * @param resource $image Image resource.
	 * @param int      $width Canvas width.
	 * @param int      $height Canvas height.
	 * @param string   $hex Gradient color.
	 */
	private function draw_gradient( $image, int $width, int $height, string $hex ): void {
		$rgb = $this->hex_to_rgb( $hex );

		for ( $y = 0; $y < $height; $y++ ) {
			$position = $y / max( 1, $height - 1 );
			$alpha    = (int) round( 127 - ( 127 * $position ) );
			$color    = imagecolorallocatealpha( $image, $rgb['red'], $rgb['green'], $rgb['blue'], $alpha );
			imageline( $image, 0, $y, $width, $y, $color );
		}
	}

	/**
	 * Draw a rounded border.
	 *
	 * @param resource $image     Image resource.
	 * @param int      $x1        Left coordinate.
	 * @param int      $y1        Top coordinate.
	 * @param int      $x2        Right coordinate.
	 * @param int      $y2        Bottom coordinate.
	 * @param int      $radius    Corner radius.
	 * @param int      $thickness Border thickness.
	 * @param int      $color     Border color.
	 */
	private function draw_rounded_border( $image, int $x1, int $y1, int $x2, int $y2, int $radius, int $thickness, int $color ): void {
		if ( 0 >= $thickness ) {
			return;
		}

		for ( $offset = 0; $offset < $thickness; $offset++ ) {
			$left   = $x1 + $offset;
			$top    = $y1 + $offset;
			$right  = $x2 - $offset;
			$bottom = $y2 - $offset;
			$curve  = max( 0, $radius - $offset );

			imageline( $image, $left + $curve, $top, $right - $curve, $top, $color );
			imageline( $image, $left + $curve, $bottom, $right - $curve, $bottom, $color );
			imageline( $image, $left, $top + $curve, $left, $bottom - $curve, $color );
			imageline( $image, $right, $top + $curve, $right, $bottom - $curve, $color );

			if ( $curve ) {
				imagearc( $image, $left + $curve, $top + $curve, $curve * 2, $curve * 2, 180, 270, $color );
				imagearc( $image, $right - $curve, $top + $curve, $curve * 2, $curve * 2, 270, 360, $color );
				imagearc( $image, $right - $curve, $bottom - $curve, $curve * 2, $curve * 2, 0, 90, $color );
				imagearc( $image, $left + $curve, $bottom - $curve, $curve * 2, $curve * 2, 90, 180, $color );
			}
		}
	}

	/**
	 * Draw the logo and site URL over the bottom border.
	 *
	 * @param resource      $image            Image resource.
	 * @param resource|null $logo             Logo resource.
	 * @param string        $font_path        Font path.
	 * @param array         $settings         Settings.
	 * @param int           $width            Canvas width.
	 * @param int           $height           Canvas height.
	 * @param int           $border_padding   Border padding.
	 * @param int           $border_thickness Border thickness.
	 */
	private function draw_logo_and_site_url( $image, $logo, string $font_path, array $settings, int $width, int $height, int $border_padding, int $border_thickness ): void {
		$text_color = $this->allocate_hex_color( $image, $settings['text_color'] );
		$font_size  = max( 14, (int) round( $width * 0.018 ) );
		$baseline_y = $height - $border_padding + (int) round( $this->get_text_height( $font_path, $font_size ) / 2 );
		$url        = preg_replace( '#^https?://#i', '', home_url( '/' ) );
		$url        = rtrim( (string) $url, '/' );
		$url_width  = $this->measure_text_box( $url, $font_path, $font_size )['width'];
		$url_x      = $width - $border_padding - max( 24, (int) round( $width * 0.02 ) ) - $url_width;

		$this->clear_border_behind_label( $image, $url_x - 10, $height - $border_padding - 18, $width - $border_padding - 10, $height - $border_padding + 18 );
		$this->draw_text( $image, $url, $url_x, $baseline_y, $font_size, $text_color, $font_path );

		if ( ! $logo ) {
			return;
		}

		$logo_max_height = max( 28, (int) round( $height * 0.055 ) );
		$logo_width      = imagesx( $logo );
		$logo_height     = imagesy( $logo );
		$scaled_width    = (int) round( $logo_width * ( $logo_max_height / $logo_height ) );
		$logo_x          = $border_padding + max( 24, (int) round( $width * 0.02 ) );
		$logo_y          = $height - $border_padding - (int) round( $logo_max_height / 2 );

		$this->clear_border_behind_label( $image, $logo_x - 10, $logo_y - 10, $logo_x + $scaled_width + 10, $logo_y + $logo_max_height + 10 );
		imagecopyresampled( $image, $logo, $logo_x, $logo_y, 0, 0, $scaled_width, $logo_max_height, $logo_width, $logo_height );
	}

	/**
	 * Create a soft patch over the border behind a label.
	 *
	 * @param resource $image Image resource.
	 * @param int      $x1    Left coordinate.
	 * @param int      $y1    Top coordinate.
	 * @param int      $x2    Right coordinate.
	 * @param int      $y2    Bottom coordinate.
	 */
	private function clear_border_behind_label( $image, int $x1, int $y1, int $x2, int $y2 ): void {
		$color = imagecolorallocatealpha( $image, 0, 0, 0, 75 );
		imagefilledrectangle( $image, $x1, $y1, $x2, $y2, $color );
	}

	/**
	 * Create or update a Media Library attachment for a generated file.
	 *
	 * @param int    $post_id       Source post ID.
	 * @param string $dimension_key Dimension key.
	 * @param string $file_path     Generated file path.
	 * @param string $filename      Generated filename.
	 * @param bool   $replace_files Whether to reuse an existing attachment.
	 */
	private function create_or_update_attachment( int $post_id, string $dimension_key, string $file_path, string $filename, bool $replace_files ): int {
		$existing = $replace_files ? $this->get_generated_attachment_id( $post_id, $dimension_key ) : 0;
		$uploads  = wp_get_upload_dir();
		$filetype = wp_check_filetype( $filename, null );

		if ( $existing ) {
			update_post_meta( $existing, self::DIMENSION_META, $dimension_key );
			return $existing;
		}

		$attachment_id = wp_insert_attachment(
			array(
				'guid'           => trailingslashit( $uploads['baseurl'] ) . 'wp-social-post-graphics/' . $post_id . '/' . $filename,
				'post_mime_type' => $filetype['type'] ?: 'image/jpeg',
				'post_title'     => sanitize_text_field( get_the_title( $post_id ) . ' - ' . self::DIMENSIONS[ $dimension_key ]['label'] ),
				'post_content'   => '',
				'post_status'    => 'inherit',
				'post_parent'    => $post_id,
			),
			$file_path,
			$post_id
		);

		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			return 0;
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		$metadata = wp_generate_attachment_metadata( $attachment_id, $file_path );
		wp_update_attachment_metadata( $attachment_id, $metadata );
		update_post_meta( $attachment_id, self::GENERATED_FOR_META, $post_id );
		update_post_meta( $attachment_id, self::DIMENSION_META, $dimension_key );

		return absint( $attachment_id );
	}

	/**
	 * Render a generate button for a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $classes Button classes.
	 */
	private function render_generate_button( int $post_id, string $classes ): void {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		?>
		<a class="<?php echo esc_attr( $classes ); ?> wpspg-generate-button" href="<?php echo esc_url( $this->get_generate_url( $post_id ) ); ?>" target="_blank" rel="noopener">
			<?php esc_html_e( 'Generate social graphics', 'wp-social-post-graphics' ); ?>
		</a>
		<?php
	}

	/**
	 * Get a secure generation URL.
	 *
	 * @param int $post_id Post ID.
	 */
	private function get_generate_url( int $post_id ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=wpspg_generate&post_id=' . $post_id ),
			'wpspg_generate_' . $post_id
		);
	}

	/**
	 * Get the filtered Media Library URL for a post's generated graphics.
	 *
	 * @param int $post_id Source post ID.
	 */
	private function get_media_library_url( int $post_id ): string {
		return admin_url( 'upload.php?wpspg_post=' . $post_id . '&mode=list' );
	}

	/**
	 * Store a user-specific generation notice.
	 *
	 * @param int                         $post_id Source post ID.
	 * @param array{count:int,errors:array} $result Generation result.
	 */
	private function store_generation_notice( int $post_id, array $result ): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}

		set_transient(
			self::NOTICE_PREFIX . $user_id,
			array(
				'count'  => absint( $result['count'] ?? 0 ),
				'errors' => $result['errors'] ?? array(),
				'url'    => $this->get_media_library_url( $post_id ),
			),
			60
		);
	}

	/**
	 * Get generated attachment IDs for a post.
	 *
	 * @param int $post_id Source post ID.
	 * @return int[]
	 */
	private function get_generated_attachment_ids( int $post_id ): array {
		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => self::GENERATED_FOR_META,
				'meta_value'     => $post_id,
			)
		);

		return array_map( 'absint', $query->posts );
	}

	/**
	 * Get one generated attachment ID by dimension.
	 *
	 * @param int    $post_id       Source post ID.
	 * @param string $dimension_key Dimension key.
	 */
	private function get_generated_attachment_id( int $post_id, string $dimension_key ): int {
		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'   => self::GENERATED_FOR_META,
						'value' => $post_id,
					),
					array(
						'key'   => self::DIMENSION_META,
						'value' => $dimension_key,
					),
				),
			)
		);

		return $query->posts ? absint( $query->posts[0] ) : 0;
	}

	/**
	 * Get a readable post category/date label.
	 *
	 * @param WP_Post $post Source post.
	 */
	private function get_post_meta_label( WP_Post $post ): string {
		$categories = get_the_category( $post->ID );
		$category   = $categories ? $categories[0]->name : get_post_type( $post );

		return strtoupper( $category . ' · ' . get_the_date( '', $post ) );
	}

	/**
	 * Load the site logo image when available.
	 *
	 * @return resource|null
	 */
	private function get_logo_image() {
		$custom_logo_id = has_custom_logo() ? get_theme_mod( 'custom_logo' ) : 0;
		$logo_path      = $custom_logo_id ? get_attached_file( $custom_logo_id ) : '';

		if ( ! $logo_path || ! file_exists( $logo_path ) ) {
			return null;
		}

		return $this->create_image_from_file( $logo_path );
	}

	/**
	 * Create a GD image resource from an image file.
	 *
	 * @param string $path Image path.
	 * @return resource|null
	 */
	private function create_image_from_file( string $path ) {
		$info = getimagesize( $path );
		if ( ! $info ) {
			return null;
		}

		switch ( $info['mime'] ) {
			case 'image/jpeg':
				return imagecreatefromjpeg( $path );
			case 'image/png':
				$image = imagecreatefrompng( $path );
				if ( $image ) {
					imagealphablending( $image, true );
					imagesavealpha( $image, true );
				}
				return $image;
			case 'image/gif':
				return imagecreatefromgif( $path );
			default:
				return null;
		}
	}

	/**
	 * Wrap text to a maximum width.
	 *
	 * @param string $text      Text to wrap.
	 * @param string $font_path Font file path.
	 * @param int    $font_size Font size.
	 * @param int    $max_width Maximum line width.
	 * @return string[]
	 */
	private function wrap_text( string $text, string $font_path, int $font_size, int $max_width ): array {
		$words = preg_split( '/\s+/', trim( $text ) );
		$lines = array();
		$line  = '';

		foreach ( $words as $word ) {
			$candidate = trim( $line . ' ' . $word );
			if ( '' === $line || $this->measure_text_box( $candidate, $font_path, $font_size )['width'] <= $max_width ) {
				$line = $candidate;
				continue;
			}

			$lines[] = $line;
			$line    = $word;
		}

		if ( '' !== $line ) {
			$lines[] = $line;
		}

		return array_slice( $lines, 0, 4 );
	}

	/**
	 * Draw text using TrueType when possible, otherwise GD's built-in font.
	 *
	 * @param resource $image     Image resource.
	 * @param string   $text      Text to draw.
	 * @param int      $x         X coordinate.
	 * @param int      $baseline  Text baseline Y coordinate.
	 * @param int      $font_size Font size.
	 * @param int      $color     Text color.
	 * @param string   $font_path Font file path.
	 */
	private function draw_text( $image, string $text, int $x, int $baseline, int $font_size, int $color, string $font_path ): void {
		if ( $font_path && function_exists( 'imagettftext' ) ) {
			imagettftext( $image, $font_size, 0, $x, $baseline, $color, $font_path, $text );
			return;
		}

		imagestring( $image, 5, $x, $baseline - imagefontheight( 5 ), $text, $color );
	}

	/**
	 * Measure a text box.
	 *
	 * @param string $text      Text.
	 * @param string $font_path Font file path.
	 * @param int    $font_size Font size.
	 * @return array{width:int,height:int}
	 */
	private function measure_text_box( string $text, string $font_path, int $font_size ): array {
		if ( $font_path && function_exists( 'imagettfbbox' ) ) {
			$box = imagettfbbox( $font_size, 0, $font_path, $text );
			if ( $box ) {
				return array(
					'width'  => absint( $box[2] - $box[0] ),
					'height' => absint( $box[7] - $box[1] ),
				);
			}
		}

		return array(
			'width'  => strlen( $text ) * imagefontwidth( 5 ),
			'height' => imagefontheight( 5 ),
		);
	}

	/**
	 * Get text height.
	 *
	 * @param string $font_path Font file path.
	 * @param int    $font_size Font size.
	 */
	private function get_text_height( string $font_path, int $font_size ): int {
		return $this->measure_text_box( 'Hg', $font_path, $font_size )['height'];
	}

	/**
	 * Resolve the font used for generated graphics.
	 */
	private function get_font_path(): string {
		$settings = $this->get_settings();
		$font     = $settings['custom_font_path'];

		if ( $font && file_exists( $font ) ) {
			return $font;
		}

		$filtered = apply_filters( 'wpspg_font_path', '' );
		if ( is_string( $filtered ) && $filtered && file_exists( $filtered ) ) {
			return $filtered;
		}

		foreach ( array( get_stylesheet_directory(), get_template_directory() ) as $theme_dir ) {
			$found = $this->find_first_font_file( $theme_dir );
			if ( $found ) {
				return $found;
			}
		}

		foreach ( array( '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf' ) as $fallback ) {
			if ( file_exists( $fallback ) ) {
				return $fallback;
			}
		}

		return '';
	}

	/**
	 * Find the first usable font in a directory tree.
	 *
	 * @param string $directory Directory to search.
	 */
	private function find_first_font_file( string $directory ): string {
		if ( ! is_dir( $directory ) ) {
			return '';
		}

		try {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory ) );
			foreach ( $iterator as $file ) {
				if ( $file->isFile() && preg_match( '/\.(ttf|otf)$/i', $file->getPathname() ) ) {
					return $file->getPathname();
				}
			}
		} catch ( \UnexpectedValueException $exception ) {
			return '';
		}

		return '';
	}

	/**
	 * Allocate a hex color.
	 *
	 * @param resource $image Image resource.
	 * @param string   $hex   Hex color.
	 */
	private function allocate_hex_color( $image, string $hex ): int {
		$rgb = $this->hex_to_rgb( $hex );

		return imagecolorallocate( $image, $rgb['red'], $rgb['green'], $rgb['blue'] );
	}

	/**
	 * Convert a hex color to RGB.
	 *
	 * @param string $hex Hex color.
	 * @return array{red:int,green:int,blue:int}
	 */
	private function hex_to_rgb( string $hex ): array {
		$hex = ltrim( $hex, '#' );

		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		return array(
			'red'   => hexdec( substr( $hex, 0, 2 ) ),
			'green' => hexdec( substr( $hex, 2, 2 ) ),
			'blue'  => hexdec( substr( $hex, 4, 2 ) ),
		);
	}

	/**
	 * Get plugin settings.
	 *
	 * @return array<string, mixed>
	 */
	private function get_settings(): array {
		$settings = get_option( self::OPTION_NAME, array() );

		return wp_parse_args( is_array( $settings ) ? $settings : array(), $this->get_default_settings() );
	}

	/**
	 * Get default plugin settings.
	 *
	 * @return array<string, mixed>
	 */
	private function get_default_settings(): array {
		return array(
			'dimensions'       => array_keys( self::DIMENSIONS ),
			'text_color'       => '#ffffff',
			'accent_color'     => '#ffffff',
			'gradient_color'   => '#000000',
			'custom_font_path' => '',
			'border_thickness' => 2,
			'border_padding'   => 20,
			'border_radius'    => 15,
		);
	}

	/**
	 * Get public post types that support thumbnails.
	 *
	 * @return string[]
	 */
	private function get_supported_post_types(): array {
		$post_types = get_post_types(
			array(
				'public' => true,
			),
			'names'
		);

		return array_values(
			array_filter(
				$post_types,
				static function ( string $post_type ): bool {
					return post_type_supports( $post_type, 'thumbnail' );
				}
			)
		);
	}
}
