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
	 * Post meta key used to store an optional category badge text override.
	 */
	private const CATEGORY_BADGE_META = '_wpspg_category_badge_text';

	/**
	 * Post meta key used to store selected generated dimensions.
	 */
	private const POST_DIMENSIONS_META = '_wpspg_dimensions';

	/**
	 * Per-post layout override meta key.
	 */
	private const LAYOUT_META = '_wpspg_layout';

	/**
	 * Per-post panel direction override meta key.
	 */
	private const SPLIT_DIRECTION_META = '_wpspg_split_direction';

	/**
	 * Post meta key used to store carousel slide content.
	 */
	private const CAROUSEL_SLIDES_META = '_wpspg_carousel_slides';

	/**
	 * Per-post choice to show the author on the graphics.
	 */
	private const SHOW_AUTHOR_META = '_wpspg_show_author';

	/**
	 * Notice transient prefix.
	 */
	private const NOTICE_PREFIX = 'wpspg_notice_';

	/**
	 * Maximum source image size in bytes before generation is refused.
	 */
	private const MAX_SOURCE_IMAGE_BYTES = 25 * 1024 * 1024;

	/**
	 * Smallest font size text is shrunk to before anything is cut off.
	 */
	private const MIN_FIT_FONT_SIZE = 10;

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
			'description' => '9:16 vertical story image with title, meta, logo, border, and site URL kept inside common app overlay safe areas.',
			'safe_area'   => array(
				'top'    => 250,
				'right'  => 70,
				'bottom' => 340,
				'left'   => 70,
			),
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
	 * Blurred backgrounds cached during one generation run.
	 *
	 * @var array<string, resource|\GdImage>
	 */
	private $blur_cache = array();

	/**
	 * Author bylines resolved during one generation run, keyed by post ID.
	 *
	 * @var array<int, array<int, array{name: string, image: resource|\GdImage|null}>>
	 */
	private $byline_cache = array();

	/**
	 * Text fitting problems found while composing the current graphic.
	 *
	 * @var array<string, bool> Keys are 'small' or 'cut'.
	 */
	private $fit_problems = array();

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
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'init', array( $this, 'register_image_sizes' ) );
		add_action( 'init', array( $this, 'register_article_badge_meta' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'admin_post_wpspg_generate', array( $this, 'handle_generate_request' ) );
		add_action( 'wp_ajax_wpspg_save_logo', array( $this, 'handle_save_logo_request' ) );
		add_action( 'wp_ajax_wpspg_generate_ajax', array( $this, 'handle_generate_ajax_request' ) );
		add_action( 'wp_ajax_wpspg_studio_state', array( $this, 'handle_studio_state_request' ) );
		add_action( 'wp_ajax_wpspg_download_all', array( $this, 'handle_download_all_request' ) );
		add_action( 'save_post', array( $this, 'save_article_badge_options' ) );
		add_action( 'transition_post_status', array( $this, 'generate_when_published' ), 10, 3 );
		add_action( 'wpspg_generate_async', array( $this, 'run_async_generation' ) );
		add_action( 'after_plugin_row_' . plugin_basename( WPSPG_FILE ), array( $this, 'render_uninstall_warning_row' ), 10, 0 );
		add_action( 'admin_footer-plugins.php', array( $this, 'render_uninstall_confirm_script' ) );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
		add_action( 'admin_notices', array( $this, 'render_media_filter_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WPSPG_FILE ), array( $this, 'add_plugin_action_links' ) );
		add_action( 'admin_bar_menu', array( $this, 'add_admin_bar_gallery_button' ), 90 );
		add_action( 'pre_get_posts', array( $this, 'filter_generated_media_library' ) );
		add_filter( 'ajax_query_attachments_args', array( $this, 'filter_generated_media_grid' ) );
	}

	/**
	 * Load bundled translations.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'wp-social-post-graphics', false, dirname( plugin_basename( WPSPG_FILE ) ) . '/languages' );
	}

	/**
	 * Register image sizes that match enabled social media outputs.
	 */
	public function register_image_sizes(): void {
		/**
		 * Whether to register the social image sizes site-wide.
		 *
		 * Registering them makes WordPress create six extra cropped files for every
		 * upload on the site, so it is off by default. The plugin renders graphics
		 * itself and does not need them.
		 *
		 * @param bool $register Whether to register the sizes.
		 */
		if ( ! apply_filters( 'wpspg_register_image_sizes', false ) ) {
			return;
		}

		foreach ( self::DIMENSIONS as $key => $dimension ) {
			add_image_size( 'wpspg-' . $key, $dimension['width'], $dimension['height'], true );
		}
	}

	/**
	 * Register the category badge override post meta for editor use.
	 */
	public function register_article_badge_meta(): void {
		foreach ( $this->get_supported_post_types() as $post_type ) {
			$auth_callback = static function ( $allowed, string $meta_key, int $post_id ): bool {
				return current_user_can( 'edit_post', $post_id );
			};

			register_post_meta(
				$post_type,
				self::CATEGORY_BADGE_META,
				array(
					'auth_callback'     => $auth_callback,
					'default'           => '',
					'sanitize_callback' => array( $this, 'sanitize_category_badge_text' ),
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'string',
				)
			);

			register_post_meta(
				$post_type,
				self::SHOW_AUTHOR_META,
				array(
					'auth_callback'     => $auth_callback,
					'default'           => false,
					'sanitize_callback' => array( $this, 'sanitize_boolean_meta' ),
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'boolean',
				)
			);

			register_post_meta(
				$post_type,
				self::LAYOUT_META,
				array(
					'auth_callback'     => $auth_callback,
					'default'           => '',
					'sanitize_callback' => array( $this, 'sanitize_layout_meta' ),
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'string',
				)
			);

			register_post_meta(
				$post_type,
				self::SPLIT_DIRECTION_META,
				array(
					'auth_callback'     => $auth_callback,
					'default'           => '',
					'sanitize_callback' => array( $this, 'sanitize_split_direction_meta' ),
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'string',
				)
			);

			register_post_meta(
				$post_type,
				self::POST_DIMENSIONS_META,
				array(
					'auth_callback'     => $auth_callback,
					'default'           => array(),
					'sanitize_callback' => array( $this, 'sanitize_dimensions_meta' ),
					'show_in_rest'      => array( 'schema' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ) ),
					'single'            => true,
					'type'              => 'array',
				)
			);

			register_post_meta(
				$post_type,
				self::CAROUSEL_SLIDES_META,
				array(
					'auth_callback'     => $auth_callback,
					'default'           => array(),
					'sanitize_callback' => array( $this, 'sanitize_carousel_slides_meta' ),
					'show_in_rest'      => array(
						'schema' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'text'     => array(
										'type' => 'string',
									),
									'badge'    => array(
										'type' => 'string',
									),
									'image_id' => array(
										'type' => 'integer',
									),
								),
								'additionalProperties' => false,
							),
						),
					),
					'single'            => true,
					'type'              => 'array',
				)
			);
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
		<div class="wrap wpspg-settings-wrap">
			<h1><?php esc_html_e( 'Social Post Graphics', 'wp-social-post-graphics' ); ?></h1>
			<div class="wpspg-settings-layout">
			<div class="wpspg-settings-main">
			<form method="post" action="options.php">
				<?php settings_fields( 'wpspg_settings' ); ?>
				<div class="wpspg-settings-card" data-wpspg-tab="general">
					<h2><?php esc_html_e( 'Automatic generation', 'wp-social-post-graphics' ); ?></h2>
					<p><?php esc_html_e( 'Control whether Social Post Graphics should create images automatically when new posts are published. Dimensions are selected per post in the editor.', 'wp-social-post-graphics' ); ?></p>
					<label for="wpspg_auto_generate_enabled">
						<input type="checkbox" id="wpspg_auto_generate_enabled" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[auto_generate_enabled]" value="1" <?php checked( $settings['auto_generate_enabled'] ); ?> />
						<?php esc_html_e( 'Automatically generate graphics for newly published posts', 'wp-social-post-graphics' ); ?>
					</label>
				</div>

				<div class="wpspg-settings-card" data-wpspg-tab="general">
					<h2><?php esc_html_e( 'Uninstall', 'wp-social-post-graphics' ); ?></h2>
					<label for="wpspg_delete_graphics_on_uninstall">
						<input type="checkbox" id="wpspg_delete_graphics_on_uninstall" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[delete_graphics_on_uninstall]" value="1" <?php checked( ! empty( $settings['delete_graphics_on_uninstall'] ) ); ?> />
						<?php esc_html_e( 'Permanently delete all generated graphics (Media Library items and files) when the plugin is deleted', 'wp-social-post-graphics' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Off by default. When off, generated images stay in the Media Library after the plugin is deleted.', 'wp-social-post-graphics' ); ?></p>
				</div>

				<div class="wpspg-settings-card wpspg-design-card">
					<h2><?php esc_html_e( 'Design', 'wp-social-post-graphics' ); ?></h2>
					<p><?php esc_html_e( 'Fine-tune how generated graphics combine the featured image, brand elements, text, badges, and frame.', 'wp-social-post-graphics' ); ?></p>
					<table class="form-table wpspg-design-settings-table" role="presentation">
					<?php $this->render_settings_section_row( __( 'Brand and source image', 'wp-social-post-graphics' ), __( 'Set the reusable brand asset and choose the default layout for featured images.', 'wp-social-post-graphics' ), 'layout' ); ?>
					<tr>
						<th scope="row"><label for="wpspg_logo_attachment_id"><?php esc_html_e( 'Logo', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="hidden" id="wpspg_logo_attachment_id" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[logo_attachment_id]" value="<?php echo esc_attr( (string) $settings['logo_attachment_id'] ); ?>" />
							<div class="wpspg-logo-preview" data-placeholder="<?php esc_attr_e( 'No logo selected.', 'wp-social-post-graphics' ); ?>">
								<?php echo $this->get_logo_preview_markup( absint( $settings['logo_attachment_id'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</div>
							<p>
								<button type="button" class="button wpspg-select-logo"><?php esc_html_e( 'Choose or upload logo', 'wp-social-post-graphics' ); ?></button>
								<button type="button" class="button wpspg-remove-logo" <?php disabled( ! $settings['logo_attachment_id'] ); ?>><?php esc_html_e( 'Remove logo', 'wp-social-post-graphics' ); ?></button>
							</p>
							<p class="description wpspg-logo-status" role="status" aria-live="polite"></p>
							<p class="description"><?php esc_html_e( 'Logo used in generated graphics. Choose an existing JPEG, PNG, GIF, WebP, or AVIF image from the WordPress Media Library or upload a new one. Logo changes are saved immediately.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_image_display_mode"><?php esc_html_e( 'Default layout', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<select id="wpspg_image_display_mode" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[image_display_mode]">
								<?php foreach ( $this->get_layout_options() as $layout_key => $layout_label ) : ?>
									<option value="<?php echo esc_attr( $layout_key ); ?>" <?php selected( $settings['image_display_mode'], $layout_key ); ?>><?php echo esc_html( $layout_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Used for every post unless a different layout is chosen in that post\'s editor.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<tr class="wpspg-layout-option" data-wpspg-layouts="split_panel">
						<th scope="row"><label for="wpspg_split_direction"><?php esc_html_e( 'Panel direction', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<select id="wpspg_split_direction" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[split_direction]">
								<?php foreach ( $this->get_split_direction_options() as $direction_key => $direction_label ) : ?>
									<option value="<?php echo esc_attr( $direction_key ); ?>" <?php selected( $settings['split_direction'], $direction_key ); ?>><?php echo esc_html( $direction_label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr class="wpspg-layout-option" data-wpspg-layouts="photo_card">
						<th scope="row"><label for="wpspg_card_accent_color"><?php esc_html_e( 'Card accent color', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="text" id="wpspg_card_accent_color" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[card_accent_color]" value="<?php echo esc_attr( $settings['card_accent_color'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Badge and play button color in the white card layout.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<tr class="wpspg-layout-option" data-wpspg-layouts="photo_card">
						<th scope="row"><label for="wpspg_card_opacity"><?php esc_html_e( 'Card opacity (%)', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="number" min="60" max="100" id="wpspg_card_opacity" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[card_opacity]" value="<?php echo esc_attr( $settings['card_opacity'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( '100 is solid white; lower values let the blurred background show through.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<tr class="wpspg-layout-option" data-wpspg-layouts="split_panel typographic">
						<th scope="row"><label for="wpspg_panel_color"><?php esc_html_e( 'Panel color', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="text" id="wpspg_panel_color" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[panel_color]" value="<?php echo esc_attr( $settings['panel_color'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Solid color behind the title in the panel and typographic layouts.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<tr class="wpspg-layout-option" data-wpspg-layouts="typographic">
						<th scope="row"><?php esc_html_e( 'Typographic layout', 'wp-social-post-graphics' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[typographic_texture]" value="1" <?php checked( ! empty( $settings['typographic_texture'] ) ); ?> /> <?php esc_html_e( 'Show the article image as a faint blurred texture', 'wp-social-post-graphics' ); ?></label><br />
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[typographic_thumbnail]" value="1" <?php checked( ! empty( $settings['typographic_thumbnail'] ) ); ?> /> <?php esc_html_e( 'Show a small round thumbnail of the article image', 'wp-social-post-graphics' ); ?></label>
						</td>
					</tr>
					<?php $this->render_settings_section_row( __( 'Color and overlay', 'wp-social-post-graphics' ), __( 'Control global text, frame, and readability overlay colors.', 'wp-social-post-graphics' ), 'colors' ); ?>
					<tr>
						<th scope="row"><label for="wpspg_text_color"><?php esc_html_e( 'Title text color', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="text" id="wpspg_text_color" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[text_color]" value="<?php echo esc_attr( $settings['text_color'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_carousel_text_color"><?php esc_html_e( 'Carousel text color', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="text" id="wpspg_carousel_text_color" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[carousel_text_color]" value="<?php echo esc_attr( $settings['carousel_text_color'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Leave blank to use the title text color.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_accent_color"><?php esc_html_e( 'Graphics frame color', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="text" id="wpspg_accent_color" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[accent_color]" value="<?php echo esc_attr( $settings['accent_color'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr class="wpspg-layout-option" data-wpspg-layouts="fit_width_cropped centered_contained_blur contained_in_frame_blur">
						<th scope="row"><label for="wpspg_overlay_color"><?php esc_html_e( 'Overlay color', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="text" id="wpspg_overlay_color" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[overlay_color]" value="<?php echo esc_attr( $settings['overlay_color'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr class="wpspg-layout-option" data-wpspg-layouts="fit_width_cropped centered_contained_blur contained_in_frame_blur">
						<th scope="row"><label for="wpspg_overlay_opacity"><?php esc_html_e( 'Overlay opacity', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_overlay_opacity" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[overlay_opacity]" min="0" max="100" value="<?php echo esc_attr( (string) $settings['overlay_opacity'] ); ?>" /> %</td>
					</tr>
					<tr class="wpspg-layout-option" data-wpspg-layouts="fit_width_cropped centered_contained_blur contained_in_frame_blur">
						<th scope="row"><label for="wpspg_gradient_direction"><?php esc_html_e( 'Gradient direction', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<select id="wpspg_gradient_direction" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[gradient_direction]">
								<?php foreach ( $this->get_gradient_direction_options() as $direction_key => $direction_label ) : ?>
									<option value="<?php echo esc_attr( $direction_key ); ?>" <?php selected( $settings['gradient_direction'], $direction_key ); ?>><?php echo esc_html( $direction_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Choose where the overlay is darkest and how it fades toward the lighter edge or edges.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<?php $this->render_settings_section_row( __( 'Badges and metadata', 'wp-social-post-graphics' ), __( 'Style category/date and site URL badges.', 'wp-social-post-graphics' ), 'badges' ); ?>
					<tr>
						<th scope="row"><label for="wpspg_badge_background_color"><?php esc_html_e( 'Badge background color', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="text" id="wpspg_badge_background_color" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[badge_background_color]" value="<?php echo esc_attr( $settings['badge_background_color'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_badge_background_opacity"><?php esc_html_e( 'Badge background opacity', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_badge_background_opacity" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[badge_background_opacity]" min="0" max="100" value="<?php echo esc_attr( (string) $settings['badge_background_opacity'] ); ?>" /> %</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_badge_background_radius"><?php esc_html_e( 'Badge background radius', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_badge_background_radius" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[badge_background_radius]" min="0" max="120" value="<?php echo esc_attr( (string) $settings['badge_background_radius'] ); ?>" /> px</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_badge_outline_width"><?php esc_html_e( 'Badge outline width', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_badge_outline_width" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[badge_outline_width]" min="0" max="20" value="<?php echo esc_attr( (string) $settings['badge_outline_width'] ); ?>" /> px</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_badge_outline_color"><?php esc_html_e( 'Badge outline color', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="text" id="wpspg_badge_outline_color" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[badge_outline_color]" value="<?php echo esc_attr( $settings['badge_outline_color'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_url_background_color"><?php esc_html_e( 'URL background color', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="text" id="wpspg_url_background_color" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[url_background_color]" value="<?php echo esc_attr( $settings['url_background_color'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_url_background_opacity"><?php esc_html_e( 'URL background opacity', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_url_background_opacity" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[url_background_opacity]" min="0" max="100" value="<?php echo esc_attr( (string) $settings['url_background_opacity'] ); ?>" /> %</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_url_background_radius"><?php esc_html_e( 'URL background radius', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_url_background_radius" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[url_background_radius]" min="0" max="120" value="<?php echo esc_attr( (string) $settings['url_background_radius'] ); ?>" /> px</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_custom_site_url_text"><?php esc_html_e( 'Custom site URL text', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="text" id="wpspg_custom_site_url_text" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[custom_site_url_text]" value="<?php echo esc_attr( $settings['custom_site_url_text'] ); ?>" class="regular-text" maxlength="120" />
							<p class="description"><?php esc_html_e( 'Optional text to show in the generated URL badge instead of the site home URL.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>

					<?php $this->render_settings_section_row( __( 'Typography', 'wp-social-post-graphics' ), __( 'Optionally override fonts, sizes, and vertical placement for titles, badges, URL text, and carousel text.', 'wp-social-post-graphics' ), 'typography' ); ?>
					<?php $this->render_vertical_alignment_row( 'title_vertical_alignment', __( 'Title vertical alignment', 'wp-social-post-graphics' ), __( 'Choose where the post title sits inside its available text block.', 'wp-social-post-graphics' ), $settings ); ?>
					<?php $this->render_vertical_alignment_row( 'carousel_vertical_alignment', __( 'Carousel text vertical alignment', 'wp-social-post-graphics' ), __( 'Choose where carousel slide text sits inside the same available block; bottom matches the title graphic.', 'wp-social-post-graphics' ), $settings ); ?>
					<tr>
						<th scope="row"><label for="wpspg_custom_font_path"><?php esc_html_e( 'Custom title font file path', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="text" id="wpspg_custom_font_path" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[custom_font_path]" value="<?php echo esc_attr( $settings['custom_font_path'] ); ?>" class="large-text" />
							<p class="description"><?php esc_html_e( 'Optional absolute path to a .ttf, .otf, or .woff file for post titles. Leave blank to use a theme font when one can be found, then the server fallback font.', 'wp-social-post-graphics' ); ?></p>
							<p>
								<label for="wpspg_title_font_size"><?php esc_html_e( 'Title font size', 'wp-social-post-graphics' ); ?></label>
								<input type="number" id="wpspg_title_font_size" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[title_font_size]" min="0" max="180" value="<?php echo esc_attr( (string) $settings['title_font_size'] ); ?>" /> px
							</p>
							<p class="description"><?php esc_html_e( 'Set to 0 to auto-size titles for each generated format.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_badge_font_path"><?php esc_html_e( 'Category/date badge font file path', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="text" id="wpspg_badge_font_path" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[badge_font_path]" value="<?php echo esc_attr( $settings['badge_font_path'] ); ?>" class="large-text" />
							<p class="description"><?php esc_html_e( 'Optional absolute path to a .ttf, .otf, or .woff file used only for the category/date badge.', 'wp-social-post-graphics' ); ?></p>
							<p>
								<label for="wpspg_badge_font_size"><?php esc_html_e( 'Badge font size', 'wp-social-post-graphics' ); ?></label>
								<input type="number" id="wpspg_badge_font_size" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[badge_font_size]" min="0" max="96" value="<?php echo esc_attr( (string) $settings['badge_font_size'] ); ?>" /> px
							</p>
							<p class="description"><?php esc_html_e( 'Set to 0 to auto-size badge text for each generated format.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_url_font_path"><?php esc_html_e( 'URL badge font file path', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="text" id="wpspg_url_font_path" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[url_font_path]" value="<?php echo esc_attr( $settings['url_font_path'] ); ?>" class="large-text" />
							<p class="description"><?php esc_html_e( 'Optional absolute path to a .ttf, .otf, or .woff file used only for the site URL badge.', 'wp-social-post-graphics' ); ?></p>
							<p>
								<label for="wpspg_url_font_size"><?php esc_html_e( 'URL font size', 'wp-social-post-graphics' ); ?></label>
								<input type="number" id="wpspg_url_font_size" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[url_font_size]" min="0" max="96" value="<?php echo esc_attr( (string) $settings['url_font_size'] ); ?>" /> px
							</p>
							<p class="description"><?php esc_html_e( 'Set to 0 to auto-size the URL badge text for each generated format.', 'wp-social-post-graphics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_carousel_heading_font_path"><?php esc_html_e( 'Carousel heading font file path', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="text" id="wpspg_carousel_heading_font_path" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[carousel_heading_font_path]" value="<?php echo esc_attr( $settings['carousel_heading_font_path'] ); ?>" class="large-text" />
							<p class="description"><?php esc_html_e( 'Optional font used for Markdown headings in carousel slide text.', 'wp-social-post-graphics' ); ?></p>
							<p>
								<label for="wpspg_carousel_heading_font_size"><?php esc_html_e( 'Carousel heading font size', 'wp-social-post-graphics' ); ?></label>
								<input type="number" id="wpspg_carousel_heading_font_size" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[carousel_heading_font_size]" min="0" max="180" value="<?php echo esc_attr( (string) $settings['carousel_heading_font_size'] ); ?>" /> px
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_carousel_text_font_path"><?php esc_html_e( 'Carousel body text font file path', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<input type="text" id="wpspg_carousel_text_font_path" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[carousel_text_font_path]" value="<?php echo esc_attr( $settings['carousel_text_font_path'] ); ?>" class="large-text" />
							<p class="description"><?php esc_html_e( 'Optional font used for paragraphs, lists, and other formatted carousel slide text.', 'wp-social-post-graphics' ); ?></p>
							<p>
								<label for="wpspg_carousel_text_font_size"><?php esc_html_e( 'Carousel body text font size', 'wp-social-post-graphics' ); ?></label>
								<input type="number" id="wpspg_carousel_text_font_size" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[carousel_text_font_size]" min="0" max="120" value="<?php echo esc_attr( (string) $settings['carousel_text_font_size'] ); ?>" /> px
							</p>
						</td>
					</tr>
					<?php $this->render_settings_section_row( __( 'Frame and shadows', 'wp-social-post-graphics' ), __( 'Adjust the inset frame, outlines, and optional shadows used to add depth.', 'wp-social-post-graphics' ), 'frame' ); ?>
					<tr>
						<th scope="row"><label for="wpspg_frame_outline_width"><?php esc_html_e( 'Frame outline width', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_frame_outline_width" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[frame_outline_width]" min="0" max="20" value="<?php echo esc_attr( (string) $settings['frame_outline_width'] ); ?>" /> px</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_frame_outline_color"><?php esc_html_e( 'Frame outline color', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="text" id="wpspg_frame_outline_color" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[frame_outline_color]" value="<?php echo esc_attr( $settings['frame_outline_color'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_border_thickness"><?php esc_html_e( 'Frame thickness', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_border_thickness" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[border_thickness]" min="0" max="20" value="<?php echo esc_attr( (string) $settings['border_thickness'] ); ?>" /> px</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_border_padding"><?php esc_html_e( 'Frame padding from image edge', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_border_padding" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[border_padding]" min="0" max="120" value="<?php echo esc_attr( (string) $settings['border_padding'] ); ?>" /> px</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_border_radius"><?php esc_html_e( 'Frame radius', 'wp-social-post-graphics' ); ?></label></th>
						<td><input type="number" id="wpspg_border_radius" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[border_radius]" min="0" max="120" value="<?php echo esc_attr( (string) $settings['border_radius'] ); ?>" /> px</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpspg_border_line_type"><?php esc_html_e( 'Frame line type', 'wp-social-post-graphics' ); ?></label></th>
						<td>
							<select id="wpspg_border_line_type" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[border_line_type]">
								<option value="solid" <?php selected( $settings['border_line_type'], 'solid' ); ?>><?php esc_html_e( 'Solid', 'wp-social-post-graphics' ); ?></option>
								<option value="dashed" <?php selected( $settings['border_line_type'], 'dashed' ); ?>><?php esc_html_e( 'Dashed', 'wp-social-post-graphics' ); ?></option>
								<option value="dotted" <?php selected( $settings['border_line_type'], 'dotted' ); ?>><?php esc_html_e( 'Dotted', 'wp-social-post-graphics' ); ?></option>
							</select>
						</td>
					</tr>
					<?php $this->render_shadow_settings_row( 'frame', __( 'Frame drop shadow', 'wp-social-post-graphics' ), $settings ); ?>
					<?php $this->render_shadow_settings_row( 'badge', __( 'Badge drop shadow', 'wp-social-post-graphics' ), $settings ); ?>
					<?php $this->render_shadow_settings_row( 'title', __( 'Title letter drop shadow', 'wp-social-post-graphics' ), $settings ); ?>
					<?php $this->render_shadow_settings_row( 'carousel', __( 'Carousel text letter drop shadow', 'wp-social-post-graphics' ), $settings ); ?>
					</table>
					</div>
					<?php submit_button(); ?>
				</form>
				</div>
				<aside class="wpspg-settings-aside">
				<div class="wpspg-settings-card wpspg-preview-card">
					<h2><?php esc_html_e( 'Live preview', 'wp-social-post-graphics' ); ?></h2>
					<p><?php esc_html_e( 'Preview the current design settings before generating new media files. The preview is approximate and uses sample text with the selected logo.', 'wp-social-post-graphics' ); ?></p>
					<div class="wpspg-preview-layout">
						<div class="wpspg-preview-canvas-wrap">
							<canvas class="wpspg-live-preview" role="img" width="1200" height="630" aria-label="<?php esc_attr_e( 'Generated social graphic preview', 'wp-social-post-graphics' ); ?>"></canvas>
						</div>
						<div class="wpspg-preview-controls">
							<label for="wpspg_preview_dimension"><?php esc_html_e( 'Preview format', 'wp-social-post-graphics' ); ?></label>
							<select id="wpspg_preview_dimension" class="wpspg-preview-dimension">
								<?php foreach ( self::DIMENSIONS as $key => $dimension ) : ?>
									<?php $dimension_safe = $dimension['safe_area'] ?? array(); ?>
									<option value="<?php echo esc_attr( $key ); ?>" data-width="<?php echo esc_attr( (string) $dimension['width'] ); ?>" data-height="<?php echo esc_attr( (string) $dimension['height'] ); ?>" data-safe-top="<?php echo esc_attr( (string) ( $dimension_safe['top'] ?? 0 ) ); ?>" data-safe-right="<?php echo esc_attr( (string) ( $dimension_safe['right'] ?? 0 ) ); ?>" data-safe-bottom="<?php echo esc_attr( (string) ( $dimension_safe['bottom'] ?? 0 ) ); ?>" data-safe-left="<?php echo esc_attr( (string) ( $dimension_safe['left'] ?? 0 ) ); ?>"><?php echo esc_html( $dimension['label'] . ' (' . $dimension['width'] . ' × ' . $dimension['height'] . ')' ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'This preview updates automatically as you change the controls above. Save changes before generating production graphics.', 'wp-social-post-graphics' ); ?></p>
						</div>
					</div>
				</div>
				</aside>
			</div>
			</div>
			<?php
		}


	/**
	 * Render a visual section divider inside the design settings table.
	 *
	 * @param string $title       Section heading.
	 * @param string $description Short explanation for the grouped controls.
	 */
	private function render_settings_section_row( string $title, string $description, string $tab = '' ): void {
		?>
		<tr class="wpspg-settings-section-row" data-wpspg-tab="<?php echo esc_attr( $tab ); ?>">
			<th scope="row" colspan="2">
				<h3><?php echo esc_html( $title ); ?></h3>
				<p><?php echo esc_html( $description ); ?></p>
			</th>
		</tr>
		<?php
	}

	/**
	 * Render vertical alignment controls for title and carousel text blocks.
	 *
	 * @param string               $key         Setting key.
	 * @param string               $label       Row label.
	 * @param string               $description Help text.
	 * @param array<string, mixed> $settings    Plugin settings.
	 */
	private function render_vertical_alignment_row( string $key, string $label, string $description, array $settings ): void {
		?>
		<tr>
			<th scope="row"><label for="wpspg_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<select id="wpspg_<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( self::OPTION_NAME . '[' . $key . ']' ); ?>">
					<option value="bottom" <?php selected( $settings[ $key ], 'bottom' ); ?>><?php esc_html_e( 'Bottom', 'wp-social-post-graphics' ); ?></option>
					<option value="middle" <?php selected( $settings[ $key ], 'middle' ); ?>><?php esc_html_e( 'Middle', 'wp-social-post-graphics' ); ?></option>
					<option value="top" <?php selected( $settings[ $key ], 'top' ); ?>><?php esc_html_e( 'Top', 'wp-social-post-graphics' ); ?></option>
				</select>
				<p class="description"><?php echo esc_html( $description ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render a compact group of drop-shadow controls.
	 *
	 * @param string               $prefix   Setting key prefix.
	 * @param string               $label    Row label.
	 * @param array<string, mixed> $settings Plugin settings.
	 */
	private function render_shadow_settings_row( string $prefix, string $label, array $settings ): void {
		$enabled_key = $prefix . '_shadow_enabled';
		$color_key   = $prefix . '_shadow_color';
		$opacity_key = $prefix . '_shadow_opacity';
		$offset_key  = $prefix . '_shadow_offset';
		$blur_key    = $prefix . '_shadow_blur';
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td>
				<label for="wpspg_<?php echo esc_attr( $enabled_key ); ?>">
					<input type="checkbox" id="wpspg_<?php echo esc_attr( $enabled_key ); ?>" name="<?php echo esc_attr( self::OPTION_NAME . '[' . $enabled_key . ']' ); ?>" value="1" <?php checked( $settings[ $enabled_key ] ); ?> />
					<?php esc_html_e( 'Enable drop shadow', 'wp-social-post-graphics' ); ?>
				</label>
				<p class="wpspg-inline-controls">
					<label for="wpspg_<?php echo esc_attr( $color_key ); ?>"><?php esc_html_e( 'Color', 'wp-social-post-graphics' ); ?></label>
					<input type="text" id="wpspg_<?php echo esc_attr( $color_key ); ?>" data-wpspg-color-picker="1" name="<?php echo esc_attr( self::OPTION_NAME . '[' . $color_key . ']' ); ?>" value="<?php echo esc_attr( $settings[ $color_key ] ); ?>" class="regular-text" />
					<label for="wpspg_<?php echo esc_attr( $opacity_key ); ?>"><?php esc_html_e( 'Opacity', 'wp-social-post-graphics' ); ?></label>
					<input type="number" id="wpspg_<?php echo esc_attr( $opacity_key ); ?>" name="<?php echo esc_attr( self::OPTION_NAME . '[' . $opacity_key . ']' ); ?>" min="0" max="100" value="<?php echo esc_attr( (string) $settings[ $opacity_key ] ); ?>" /> %
					<label for="wpspg_<?php echo esc_attr( $offset_key ); ?>"><?php esc_html_e( 'Offset', 'wp-social-post-graphics' ); ?></label>
					<input type="number" id="wpspg_<?php echo esc_attr( $offset_key ); ?>" name="<?php echo esc_attr( self::OPTION_NAME . '[' . $offset_key . ']' ); ?>" min="0" max="80" value="<?php echo esc_attr( (string) $settings[ $offset_key ] ); ?>" /> px
					<label for="wpspg_<?php echo esc_attr( $blur_key ); ?>"><?php esc_html_e( 'Blur', 'wp-social-post-graphics' ); ?></label>
					<input type="number" id="wpspg_<?php echo esc_attr( $blur_key ); ?>" name="<?php echo esc_attr( self::OPTION_NAME . '[' . $blur_key . ']' ); ?>" min="0" max="80" value="<?php echo esc_attr( (string) $settings[ $blur_key ] ); ?>" /> px
				</p>
			</td>
		</tr>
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

		$settings['auto_generate_enabled'] = ! empty( $input['auto_generate_enabled'] );
		$settings['delete_graphics_on_uninstall'] = ! empty( $input['delete_graphics_on_uninstall'] );

		if ( ! isset( $input['overlay_color'] ) && isset( $input['gradient_color'] ) ) {
			$input['overlay_color'] = $input['gradient_color'];
		}

		foreach ( array( 'card_accent_color', 'panel_color', 'text_color', 'carousel_text_color', 'accent_color', 'overlay_color', 'badge_background_color', 'badge_outline_color', 'url_background_color', 'frame_outline_color', 'frame_shadow_color', 'badge_shadow_color', 'title_shadow_color', 'carousel_shadow_color' ) as $color_key ) {
			$raw_color = ( 'carousel_shadow_color' === $color_key && ! isset( $input[ $color_key ] ) ) ? ( $input['title_shadow_color'] ?? '' ) : ( $input[ $color_key ] ?? '' );
			$color     = is_scalar( $raw_color ) ? sanitize_hex_color( wp_unslash( $raw_color ) ) : '';

			if ( ! $color && is_scalar( $raw_color ) && '' !== trim( (string) $raw_color ) && 'carousel_text_color' !== $color_key ) {
				add_settings_error(
					self::OPTION_NAME,
					'wpspg_invalid_color_' . $color_key,
					sprintf(
						/* translators: %s: setting key */
						__( 'Invalid color for "%s". Use a hex value such as #ffffff. The default was restored.', 'wp-social-post-graphics' ),
						$color_key
					),
					'warning'
				);
			}

			$settings[ $color_key ] = $color ?: ( $defaults[ $color_key ] ?? '' );
		}

		$settings['date_display_enabled'] = ! empty( $input['date_display_enabled'] );
		if ( isset( $input['custom_site_url_text'] ) && is_scalar( $input['custom_site_url_text'] ) ) {
			$settings['custom_site_url_text'] = $this->sanitize_limited_text( wp_unslash( $input['custom_site_url_text'] ), 120 );
		}

		$settings['overlay_opacity'] = $this->sanitize_ranged_absint(
			$input['overlay_opacity'] ?? $defaults['overlay_opacity'],
			0,
			100
		);
		$settings['badge_background_opacity'] = $this->sanitize_ranged_absint(
			$input['badge_background_opacity'] ?? $defaults['badge_background_opacity'],
			0,
			100
		);
		$settings['url_background_opacity'] = $this->sanitize_ranged_absint(
			$input['url_background_opacity'] ?? $defaults['url_background_opacity'],
			0,
			100
		);
		$settings['badge_background_radius'] = $this->sanitize_ranged_absint(
			$input['badge_background_radius'] ?? $defaults['badge_background_radius'],
			0,
			120
		);
		$settings['badge_outline_width'] = $this->sanitize_ranged_absint(
			$input['badge_outline_width'] ?? $defaults['badge_outline_width'],
			0,
			20
		);
		$settings['url_background_radius'] = $this->sanitize_ranged_absint(
			$input['url_background_radius'] ?? $defaults['url_background_radius'],
			0,
			120
		);

		$settings['gradient_direction'] = $this->sanitize_choice(
			$input['gradient_direction'] ?? $defaults['gradient_direction'],
			array_keys( $this->get_gradient_direction_options() ),
			$defaults['gradient_direction']
		);

		$settings['image_display_mode'] = $this->sanitize_choice(
			$input['image_display_mode'] ?? $defaults['image_display_mode'],
			array_keys( $this->get_layout_options() ),
			$defaults['image_display_mode']
		);
		$settings['split_direction'] = $this->sanitize_choice(
			$input['split_direction'] ?? $defaults['split_direction'],
			array_keys( $this->get_split_direction_options() ),
			$defaults['split_direction']
		);
		$settings['card_opacity']          = $this->sanitize_ranged_absint( $input['card_opacity'] ?? $defaults['card_opacity'], 60, 100 );
		$settings['typographic_texture']   = ! empty( $input['typographic_texture'] );
		$settings['typographic_thumbnail'] = ! empty( $input['typographic_thumbnail'] );

		foreach ( array( 'title_vertical_alignment', 'carousel_vertical_alignment' ) as $alignment_key ) {
			$settings[ $alignment_key ] = $this->sanitize_choice(
				$input[ $alignment_key ] ?? $defaults[ $alignment_key ],
				array( 'bottom', 'middle', 'top' ),
				$defaults[ $alignment_key ]
			);
		}

		$settings['logo_attachment_id'] = $this->sanitize_logo_attachment_id( $input['logo_attachment_id'] ?? $defaults['logo_attachment_id'] );

		foreach ( array( 'custom_font_path', 'badge_font_path', 'url_font_path', 'carousel_heading_font_path', 'carousel_text_font_path' ) as $font_key ) {
			if ( isset( $input[ $font_key ] ) && is_scalar( $input[ $font_key ] ) ) {
				$settings[ $font_key ] = $this->sanitize_custom_font_path( wp_unslash( $input[ $font_key ] ) );

				if ( '' !== trim( (string) $input[ $font_key ] ) && ( '' === $settings[ $font_key ] || ! is_readable( $settings[ $font_key ] ) ) ) {
					add_settings_error(
						self::OPTION_NAME,
						'wpspg_font_' . $font_key,
						sprintf(
							/* translators: %s: setting key */
							__( 'Font file for "%s" is not a readable .ttf, .otf, or .woff file on this server; the default font will be used.', 'wp-social-post-graphics' ),
							$font_key
						),
						'warning'
					);
				}
			}
		}

		$settings['title_font_size'] = $this->sanitize_ranged_absint(
			$input['title_font_size'] ?? $defaults['title_font_size'],
			0,
			180
		);
		$settings['badge_font_size'] = $this->sanitize_ranged_absint(
			$input['badge_font_size'] ?? $defaults['badge_font_size'],
			0,
			96
		);
		$settings['url_font_size']   = $this->sanitize_ranged_absint(
			$input['url_font_size'] ?? $defaults['url_font_size'],
			0,
			96
		);
		$settings['carousel_heading_font_size'] = $this->sanitize_ranged_absint(
			$input['carousel_heading_font_size'] ?? $defaults['carousel_heading_font_size'],
			0,
			180
		);
		$settings['carousel_text_font_size']    = $this->sanitize_ranged_absint(
			$input['carousel_text_font_size'] ?? $defaults['carousel_text_font_size'],
			0,
			120
		);

		foreach ( array( 'frame', 'badge', 'title', 'carousel' ) as $shadow_prefix ) {
			$fallback_prefix = 'carousel' === $shadow_prefix ? 'title' : $shadow_prefix;
			$settings[ $shadow_prefix . '_shadow_enabled' ] = isset( $input[ $shadow_prefix . '_shadow_enabled' ] ) ? ! empty( $input[ $shadow_prefix . '_shadow_enabled' ] ) : ! empty( $input[ $fallback_prefix . '_shadow_enabled' ] );
			$settings[ $shadow_prefix . '_shadow_opacity' ] = $this->sanitize_ranged_absint(
				$input[ $shadow_prefix . '_shadow_opacity' ] ?? $input[ $fallback_prefix . '_shadow_opacity' ] ?? $defaults[ $shadow_prefix . '_shadow_opacity' ],
				0,
				100
			);
			$settings[ $shadow_prefix . '_shadow_offset' ]  = $this->sanitize_ranged_absint(
				$input[ $shadow_prefix . '_shadow_offset' ] ?? $input[ $fallback_prefix . '_shadow_offset' ] ?? $defaults[ $shadow_prefix . '_shadow_offset' ],
				0,
				80
			);
			$settings[ $shadow_prefix . '_shadow_blur' ]    = $this->sanitize_ranged_absint(
				$input[ $shadow_prefix . '_shadow_blur' ] ?? $input[ $fallback_prefix . '_shadow_blur' ] ?? $defaults[ $shadow_prefix . '_shadow_blur' ],
				0,
				80
			);
		}

		$settings['frame_outline_width'] = $this->sanitize_ranged_absint(
			$input['frame_outline_width'] ?? $defaults['frame_outline_width'],
			0,
			20
		);

		$settings['border_thickness'] = $this->sanitize_ranged_absint(
			$input['border_thickness'] ?? $defaults['border_thickness'],
			0,
			20
		);
		$settings['border_padding']   = $this->sanitize_ranged_absint(
			$input['border_padding'] ?? $defaults['border_padding'],
			0,
			120
		);
		$settings['border_radius']    = $this->sanitize_ranged_absint(
			$input['border_radius'] ?? $defaults['border_radius'],
			0,
			120
		);
		$settings['border_line_type'] = $this->sanitize_choice(
			$input['border_line_type'] ?? $defaults['border_line_type'],
			array( 'solid', 'dashed', 'dotted' ),
			$defaults['border_line_type']
		);

		return $settings;
	}

	/**
	 * Register the generated graphics meta box for supported published content.
	 */
	public function register_meta_box(): void {
		foreach ( $this->get_supported_post_types() as $post_type ) {
			if ( function_exists( 'use_block_editor_for_post_type' ) && use_block_editor_for_post_type( $post_type ) ) {
				continue;
			}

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
		<?php $this->render_category_badge_override_field( $post->ID ); ?>
		<?php $this->render_generate_button( $post->ID, 'button button-primary button-large' ); ?>
		<?php if ( $generated_ids ) : ?>
			<p><a class="button" href="<?php echo esc_url( $this->get_media_library_url( $post->ID ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View social post graphics', 'wp-social-post-graphics' ); ?></a></p>
			<ul class="wpspg-generated-list">
				<?php foreach ( $generated_ids as $attachment_id ) : ?>
					<li>
						<?php
						$full_url = wp_get_attachment_url( $attachment_id );
						$thumb    = wp_get_attachment_image( $attachment_id, 'thumbnail', false, array( 'loading' => 'lazy' ) );
						$label    = $this->get_generated_dimension_label( (string) get_post_meta( $attachment_id, self::DIMENSION_META, true ) );
						if ( $thumb && $full_url ) {
							echo '<a href="' . esc_url( $full_url ) . '" target="_blank" rel="noopener">' . $thumb . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						}
						?>
						<span><?php echo esc_html( $label ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
	}

	/**
	 * Enqueue editor-only assets.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'settings_page_wp-social-post-graphics', 'post.php', 'post-new.php', 'upload.php' ), true ) ) {
			return;
		}

		wp_enqueue_style(
			'wpspg-admin',
			WPSPG_URL . 'assets/css/admin.css',
			array(),
			$this->get_asset_version( 'assets/css/admin.css' )
		);

		wp_register_script(
			'wpspg-preview',
			WPSPG_URL . 'assets/js/preview.js',
			array(),
			$this->get_asset_version( 'assets/js/preview.js' ),
			true
		);

		if ( 'settings_page_wp-social-post-graphics' === $hook_suffix ) {
			wp_enqueue_media();
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script(
				'wpspg-admin',
				WPSPG_URL . 'assets/js/admin.js',
				array( 'jquery', 'wp-color-picker', 'media-editor', 'media-views', 'wpspg-preview' ),
				$this->get_asset_version( 'assets/js/admin.js' ),
				true
			);
			wp_localize_script(
				'wpspg-admin',
				'WPSPG',
				array(
					'ajaxUrl'             => admin_url( 'admin-ajax.php' ),
					'previewTitle'        => esc_html__( 'Sample post title for social graphics', 'wp-social-post-graphics' ),
					'tabLabels'           => array(
						'general'    => esc_html__( 'General', 'wp-social-post-graphics' ),
						'layout'     => esc_html__( 'Layout', 'wp-social-post-graphics' ),
						'colors'     => esc_html__( 'Colors and overlay', 'wp-social-post-graphics' ),
						'badges'     => esc_html__( 'Badges', 'wp-social-post-graphics' ),
						'typography' => esc_html__( 'Typography', 'wp-social-post-graphics' ),
						'frame'      => esc_html__( 'Frame and shadows', 'wp-social-post-graphics' ),
					),
					'chooseLogoText'      => esc_html__( 'Choose or upload logo', 'wp-social-post-graphics' ),
					'logoSaveErrorText'   => esc_html__( 'Logo could not be saved. Please click Save Changes or choose a different image.', 'wp-social-post-graphics' ),
					'logoSavedText'       => esc_html__( 'Logo saved and will be used in newly generated graphics.', 'wp-social-post-graphics' ),
					'logoSavingText'      => esc_html__( 'Saving logo…', 'wp-social-post-graphics' ),
					'logoRemovedText'     => esc_html__( 'Logo removed from newly generated graphics.', 'wp-social-post-graphics' ),
					'logoSaveNonce'       => wp_create_nonce( 'wpspg_save_logo' ),
					'useLogoText'         => esc_html__( 'Use this logo', 'wp-social-post-graphics' ),
				)
			);
			return;
		}

		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->post_type, $this->get_supported_post_types(), true ) ) {
			return;
		}

		// On post-new.php there is no ?post= yet, only the auto-draft WordPress just created.
		$post_id = $this->get_request_absint( $_GET['post'] ?? 0 );
		if ( ! $post_id && get_post() ) {
			$post_id = (int) get_post()->ID;
		}
		$is_block_editor        = method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor();
		$has_generated_graphics = $post_id && $this->has_generated_attachments( $post_id );
		wp_enqueue_media();
		$script_deps = array( 'media-editor', 'media-views' );
		if ( $is_block_editor ) {
			// Block editor studio only; the classic editor does not need these packages.
			$script_deps = array_merge( $script_deps, array( 'wp-components', 'wp-data', 'wp-edit-post', 'wp-element', 'wp-i18n', 'wp-plugins' ) );
		}
		wp_enqueue_script(
			'wpspg-admin',
			WPSPG_URL . 'assets/js/admin.js',
			array_merge( $script_deps, array( 'wpspg-preview' ) ),
			$this->get_asset_version( 'assets/js/admin.js' ),
			true
		);
		wp_localize_script(
			'wpspg-admin',
			'WPSPG',
			array(
				'isBlockEditor'        => $is_block_editor,
				'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
				'generateNonce'        => $post_id ? wp_create_nonce( 'wpspg_generate_' . $post_id ) : '',
				'graphics'             => $post_id && $is_block_editor ? $this->get_generated_graphics( $post_id ) : array(),
				'studio'               => $this->get_studio_strings(),
				'badgeMetaKey'         => self::CATEGORY_BADGE_META,
				'dimensionsMetaKey'    => self::POST_DIMENSIONS_META,
				'layoutMetaKey'        => self::LAYOUT_META,
				'showAuthorMetaKey'    => self::SHOW_AUTHOR_META,
				'showAuthor'           => $post_id ? $this->shows_author( $post_id ) : false,
				'showAuthorLabel'      => esc_html__( 'Show author (avatar and name)', 'wp-social-post-graphics' ),
				'authorPanelTitle'     => esc_html__( 'Author', 'wp-social-post-graphics' ),
				'splitDirectionMetaKey' => self::SPLIT_DIRECTION_META,
				'layout'               => $post_id ? $this->sanitize_layout_meta( get_post_meta( $post_id, self::LAYOUT_META, true ) ) : '',
				'splitDirection'       => $post_id ? $this->sanitize_split_direction_meta( get_post_meta( $post_id, self::SPLIT_DIRECTION_META, true ) ) : '',
				'layoutOptions'        => $this->get_layout_options_for_editor(),
				'splitDirectionOptions' => $this->get_split_direction_options_for_editor(),
				'previewData'          => $post_id ? $this->get_preview_data( $post_id ) : array(),
				'layoutLabel'          => esc_html__( 'Layout', 'wp-social-post-graphics' ),
				'panelDirectionLabel'  => esc_html__( 'Panel direction', 'wp-social-post-graphics' ),
				'previewText'          => esc_html__( 'Preview', 'wp-social-post-graphics' ),
				'closePreviewText'     => esc_html__( 'Close preview', 'wp-social-post-graphics' ),
				'previewNoImageText'   => esc_html__( 'Set a featured image to see the full preview.', 'wp-social-post-graphics' ),
				'landscapeText'        => esc_html__( 'Landscape', 'wp-social-post-graphics' ),
				'squareText'           => esc_html__( 'Square', 'wp-social-post-graphics' ),
				'portraitText'         => esc_html__( 'Portrait', 'wp-social-post-graphics' ),
				'previewNoteText'      => esc_html__( 'Approximate preview of this post. Final fonts and blur can differ slightly.', 'wp-social-post-graphics' ),
				'carouselMetaKey'      => self::CAROUSEL_SLIDES_META,
				'badgeSources'         => $post_id ? $this->get_badge_source_values( $post_id ) : array(),
				'dimensionOptions'     => $this->get_dimension_options_for_editor(),
				'dimensions'           => $post_id ? $this->get_post_dimensions( $post_id ) : array_keys( self::DIMENSIONS ),
				'badgeText'            => $post_id ? $this->get_category_badge_override( $post_id ) : '',
				'carouselSlides'       => $post_id ? $this->get_carousel_slides( $post_id ) : array(),
				'postImages'           => $post_id ? $this->get_post_image_options( $post_id ) : array(),
				'badgeTextLabel'       => esc_html__( 'Badge subtitle', 'wp-social-post-graphics' ),
				'buttonText'           => esc_html__( 'Generate social graphics', 'wp-social-post-graphics' ),
				'generateUrl'          => $post_id ? $this->get_generate_url( $post_id ) : '',
				'hasGenerated'         => (bool) $has_generated_graphics,
				'maxBadgeLength'       => 120,
				'panelTitle'           => esc_html__( 'Social Post Graphics', 'wp-social-post-graphics' ),
				'postId'               => $post_id,
				'viewButtonText'       => esc_html__( 'View social post graphics', 'wp-social-post-graphics' ),
				'viewUrl'              => $post_id ? $this->get_media_library_url( $post_id ) : '',
				'chooseSlideImageText' => esc_html__( 'Choose or upload background image', 'wp-social-post-graphics' ),
				'useSlideImageText'    => esc_html__( 'Use this background image', 'wp-social-post-graphics' ),
				'removeSlideImageText' => esc_html__( 'Use default post image', 'wp-social-post-graphics' ),
				'dimensionsLabel' => esc_html__( 'Graphics to generate', 'wp-social-post-graphics' ),
				'carouselTitle' => esc_html__( 'Carousel slides', 'wp-social-post-graphics' ),
				'carouselHelp' => esc_html__( 'Add optional extra graphics. Text accepts Markdown; choose or upload a background image for each slide, or leave blank to reuse the featured image.', 'wp-social-post-graphics' ),
				/* translators: %d: slide number */
				'slideTextLabel' => esc_html__( 'Slide %d text', 'wp-social-post-graphics' ),
				'slideTextHelp' => esc_html__( 'Markdown formatting is accepted and converted for generated artwork.', 'wp-social-post-graphics' ),
				/* translators: %d: slide number */
				'slideBadgeLabel' => esc_html__( 'Slide %d badge text', 'wp-social-post-graphics' ),
				'slideBadgeHelp' => esc_html__( 'Optional badge for this carousel slide; leave blank to reuse the main badge subtitle.', 'wp-social-post-graphics' ),
				'backgroundImageLabel' => esc_html__( 'Background image', 'wp-social-post-graphics' ),
				'defaultImageText' => esc_html__( 'Default post image', 'wp-social-post-graphics' ),
				'addSlideText' => esc_html__( 'Add carousel graphic', 'wp-social-post-graphics' ),
				'removeSlideText' => esc_html__( 'Remove slide', 'wp-social-post-graphics' ),
				/* translators: %d: image attachment ID */
				'imageNumberText' => esc_html__( 'Image #%d', 'wp-social-post-graphics' ),
				'badgeHelp' => esc_html__( 'Optional. Leave blank to use the post category.', 'wp-social-post-graphics' ),
			)
		);

		if ( $is_block_editor ) {
			wp_enqueue_script(
				'wpspg-studio',
				WPSPG_URL . 'assets/js/studio.js',
				array( 'wpspg-admin' ),
				$this->get_asset_version( 'assets/js/studio.js' ),
				true
			);
		}
	}

	/**
	 * Interface strings of the editor studio (rendered by React, so not HTML-escaped).
	 *
	 * @return array<string,string>
	 */
	private function get_studio_strings(): array {
		return array(
			'open'            => __( 'Open graphics studio', 'wp-social-post-graphics' ),
			'unsaved'         => __( 'Save the post first to open the studio.', 'wp-social-post-graphics' ),
			'formats'         => __( 'Formats', 'wp-social-post-graphics' ),
			'carousel'        => __( 'Carousel', 'wp-social-post-graphics' ),
			'ready'           => __( 'Ready', 'wp-social-post-graphics' ),
			'generate'        => __( 'Generate social graphics', 'wp-social-post-graphics' ),
			'saveGenerate'    => __( 'Save draft and generate', 'wp-social-post-graphics' ),
			'updateGenerate'  => __( 'Update post and generate', 'wp-social-post-graphics' ),
			'saving'          => __( 'Saving…', 'wp-social-post-graphics' ),
			'generating'      => __( 'Generating…', 'wp-social-post-graphics' ),
			'needImage'       => __( 'Set a featured image before generating.', 'wp-social-post-graphics' ),
			'saveFailed'      => __( 'The post could not be saved, so nothing was generated.', 'wp-social-post-graphics' ),
			'failed'          => __( 'Generation failed. Please try again.', 'wp-social-post-graphics' ),
			/* translators: %d: number of graphics */
			'done'            => __( 'Generated %d graphics.', 'wp-social-post-graphics' ),
			'noneDone'        => __( 'No social media graphics were generated.', 'wp-social-post-graphics' ),
			'empty'           => __( 'No graphics yet.', 'wp-social-post-graphics' ),
			'download'        => __( 'Download', 'wp-social-post-graphics' ),
			'downloadAll'     => __( 'Download all', 'wp-social-post-graphics' ),
			'view'            => __( 'Open', 'wp-social-post-graphics' ),
			'library'         => __( 'Open in media library', 'wp-social-post-graphics' ),
			'enlarge'         => __( 'Enlarge preview', 'wp-social-post-graphics' ),
			'back'            => __( '← All formats', 'wp-social-post-graphics' ),
			'untitled'        => __( 'Post title', 'wp-social-post-graphics' ),
		);
	}

	/**
	 * Get a cache-busting asset version.
	 *
	 * @param string $relative_path Asset path relative to the plugin root.
	 */
	private function get_asset_version( string $relative_path ): string {
		$path = WPSPG_PATH . ltrim( $relative_path, '/\\' );

		return is_readable( $path ) ? (string) filemtime( $path ) : WPSPG_VERSION;
	}

	/**
	 * Save the selected logo attachment from the settings-page media picker.
	 */
	public function handle_save_logo_request(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to update plugin settings.', 'wp-social-post-graphics' ) ), 403 );
		}

		check_ajax_referer( 'wpspg_save_logo', 'nonce' );

		$attachment_id = $this->get_request_absint( $_POST['logo_attachment_id'] ?? 0 );
		if ( $attachment_id && ! $this->is_supported_logo_attachment( $attachment_id ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Please choose a supported raster image file.', 'wp-social-post-graphics' ) ), 400 );
		}

		$settings                       = $this->get_settings();
		$settings['logo_attachment_id'] = $attachment_id;

		update_option( self::OPTION_NAME, $this->sanitize_settings( $settings ) );

		wp_send_json_success(
			array(
				'logoAttachmentId' => $attachment_id,
				'message'          => $attachment_id
					? esc_html__( 'Logo saved and will be used in newly generated graphics.', 'wp-social-post-graphics' )
					: esc_html__( 'Logo removed from newly generated graphics.', 'wp-social-post-graphics' ),
			)
		);
	}

	/**
	 * Handle manual generation requests.
	 */
	public function handle_generate_request(): void {
		$post_id = $this->get_request_absint( $_GET['post_id'] ?? 0 );

		if ( ! $this->current_user_can_generate_for_post( $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to generate graphics for this post.', 'wp-social-post-graphics' ) );
		}

		check_admin_referer( 'wpspg_generate_' . $post_id );

		$this->apply_generation_options( $post_id, $_GET );

		$result = $this->generate_with_lock( $post_id );
		if ( null === $result ) {
			wp_die( esc_html__( 'Graphics are already being generated for this post. Please wait a minute and try again.', 'wp-social-post-graphics' ), '', array( 'response' => 429 ) );
		}

		$this->store_generation_notice( $post_id, $result );

		wp_safe_redirect( $this->get_media_library_url( $post_id ) );
		exit;
	}

	/**
	 * Generate graphics from the editor without leaving the page.
	 */
	public function handle_generate_ajax_request(): void {
		$post_id = $this->verify_editor_ajax_request();

		$this->apply_generation_options( $post_id, $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$result = $this->generate_with_lock( $post_id );
		if ( null === $result ) {
			wp_send_json_error( array( 'message' => __( 'Graphics are already being generated for this post. Please wait a minute and try again.', 'wp-social-post-graphics' ) ), 429 );
		}

		wp_send_json_success(
			array_merge(
				$this->get_studio_state( $post_id ),
				array(
					'count'    => absint( $result['count'] ?? 0 ),
					'messages' => array_map( 'wp_specialchars_decode', array_merge( $result['errors'] ?? array(), $result['warnings'] ?? array() ) ),
				)
			)
		);
	}

	/**
	 * Send the current graphics and preview data of a post to the editor.
	 */
	public function handle_studio_state_request(): void {
		wp_send_json_success( $this->get_studio_state( $this->verify_editor_ajax_request() ) );
	}

	/**
	 * Send all generated graphics of a post as one ZIP, so the browser asks where to save only once.
	 */
	public function handle_download_all_request(): void {
		$post_id = absint( $_GET['post_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $this->current_user_can_generate_for_post( $post_id ) || ! check_ajax_referer( 'wpspg_generate_' . $post_id, 'nonce', false ) ) {
			wp_die( esc_html__( 'You are not allowed to generate graphics for this post.', 'wp-social-post-graphics' ), '', array( 'response' => 403 ) );
		}

		$zip_path = $this->create_graphics_zip( $post_id );
		if ( '' === $zip_path ) {
			wp_die( esc_html__( 'The ZIP file could not be created.', 'wp-social-post-graphics' ), '', array( 'response' => 500 ) );
		}

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="social-graphics-' . $post_id . '.zip"' );
		header( 'Content-Length: ' . filesize( $zip_path ) );
		readfile( $zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		wp_delete_file( $zip_path );
		exit;
	}

	/**
	 * Pack the generated graphics of a post into a temporary ZIP file.
	 *
	 * @param int $post_id Post ID.
	 * @return string Path of the ZIP, or an empty string when there is nothing to pack or packing failed.
	 */
	private function create_graphics_zip( int $post_id ): string {
		$files = array();
		foreach ( $this->get_generated_attachment_ids( $post_id ) as $attachment_id ) {
			$file = get_attached_file( $attachment_id );
			if ( $file && is_readable( $file ) ) {
				$files[] = $file;
			}
		}

		if ( ! $files ) {
			return '';
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';

		$zip_path = wp_tempnam( 'wpspg-graphics.zip' );
		$zip      = new \PclZip( $zip_path );
		// The images are already compressed, so they are only stored.
		if ( ! $zip->create( $files, PCLZIP_OPT_REMOVE_ALL_PATH, PCLZIP_OPT_NO_COMPRESSION ) ) {
			wp_delete_file( $zip_path );
			return '';
		}

		return $zip_path;
	}

	/**
	 * Check capability and nonce of an editor AJAX request.
	 *
	 * @return int Post ID.
	 */
	private function verify_editor_ajax_request(): int {
		$post_id = absint( $_POST['post_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $this->current_user_can_generate_for_post( $post_id ) || ! check_ajax_referer( 'wpspg_generate_' . $post_id, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to generate graphics for this post.', 'wp-social-post-graphics' ) ), 403 );
		}

		return $post_id;
	}

	/**
	 * Store the per-post choices sent together with a generation request.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $source  Raw (slashed) request data, already nonce-checked.
	 */
	private function apply_generation_options( int $post_id, array $source ): void {
		if ( isset( $source['category_badge_text'] ) ) {
			$this->update_category_badge_override( $post_id, wp_unslash( $source['category_badge_text'] ) );
		}

		if ( isset( $source['wpspg_show_author'] ) ) {
			$this->update_show_author( $post_id, wp_unslash( $source['wpspg_show_author'] ) );
		}

		if ( isset( $source['wpspg_dimensions_submitted'] ) ) {
			$this->update_post_dimensions( $post_id, wp_unslash( $source['wpspg_dimensions'] ?? array() ) );
		}

		if ( isset( $source['wpspg_layout_submitted'] ) ) {
			$this->update_post_layout( $post_id, wp_unslash( $source['wpspg_layout'] ?? '' ), wp_unslash( $source['wpspg_split_direction'] ?? '' ) );
		}
	}

	/**
	 * Generate a post's graphics unless a run is already in progress.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>|null Result, or null when locked.
	 */
	private function generate_with_lock( int $post_id ): ?array {
		$this->ensure_badge_text( $post_id );

		$lock_key = 'wpspg_lock_' . $post_id;
		if ( get_transient( $lock_key ) ) {
			return null;
		}

		set_transient( $lock_key, 1, MINUTE_IN_SECONDS );
		$result = $this->generate_graphics_for_post( $post_id, true );
		delete_transient( $lock_key );

		return $result;
	}

	/**
	 * Data the editor studio refreshes after saving or generating.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>
	 */
	private function get_studio_state( int $post_id ): array {
		return array(
			'graphics'     => $this->get_generated_graphics( $post_id ),
			'previewData'  => $this->get_preview_data( $post_id ),
			'badgeSources' => $this->get_badge_source_values( $post_id ),
		);
	}

	/**
	 * Describe the generated graphics of a post, in the order of the formats.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int,array<string,mixed>>
	 */
	private function get_generated_graphics( int $post_id ): array {
		$order    = array_flip( array_keys( self::DIMENSIONS ) );
		$graphics = array();

		foreach ( $this->get_generated_attachment_ids( $post_id ) as $attachment_id ) {
			$url = wp_get_attachment_url( $attachment_id );
			if ( ! $url ) {
				continue;
			}

			$key  = (string) get_post_meta( $attachment_id, self::DIMENSION_META, true );
			$file = get_attached_file( $attachment_id );
			// Regenerated files keep their name, so the version has to bust the browser cache.
			$version = $file && file_exists( $file ) ? (string) filemtime( $file ) : '';
			$thumb   = wp_get_attachment_image_url( $attachment_id, 'medium' ) ?: $url;

			$graphics[] = array(
				'id'    => $attachment_id,
				'key'   => $key,
				'label' => wp_specialchars_decode( $this->get_generated_dimension_label( $key ), ENT_QUOTES ),
				'url'   => add_query_arg( 'v', $version, $url ),
				'thumb' => add_query_arg( 'v', $version, $thumb ),
				'file'  => wp_basename( $url ),
				'sort'  => ( $order[ preg_replace( '/-carousel-[0-9]+$/', '', $key ) ] ?? count( $order ) ) . '-' . $key,
			);
		}

		usort(
			$graphics,
			static function ( array $a, array $b ): int {
				return strnatcmp( $a['sort'], $b['sort'] );
			}
		);

		return $graphics;
	}

	/**
	 * Generate graphics the first time content is published.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status.
	 * @param WP_Post $post       Post object.
	 */
	public function generate_when_published( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status || empty( $this->get_settings()['auto_generate_enabled'] ) ) {
			return;
		}

		if ( ! $this->is_supported_post_type( $post->post_type ) ) {
			return;
		}

		// Rendering many images inside the publish request risks timeouts on imports, REST and cron.
		if ( ! wp_next_scheduled( 'wpspg_generate_async', array( $post->ID ) ) ) {
			wp_schedule_single_event( time() + 5, 'wpspg_generate_async', array( $post->ID ) );
		}
	}

	/**
	 * Whether deleting the plugin will also delete generated graphics.
	 */
	private function will_delete_graphics_on_uninstall(): bool {
		return current_user_can( 'delete_plugins' ) && ! empty( $this->get_settings()['delete_graphics_on_uninstall'] );
	}

	/**
	 * Show a warning under the plugin row when uninstall will delete graphics.
	 */
	public function render_uninstall_warning_row(): void {
		if ( ! $this->will_delete_graphics_on_uninstall() ) {
			return;
		}

		?>
		<tr class="plugin-update-tr active"><td colspan="4" class="plugin-update colspanchange">
			<div class="notice inline notice-warning notice-alt"><p>
				<?php esc_html_e( 'Warning: deleting this plugin will permanently delete all generated social graphics (Media Library items and files) on this site. You can turn this off under Settings > Social Post Graphics.', 'wp-social-post-graphics' ); ?>
			</p></div>
		</td></tr>
		<?php
	}

	/**
	 * Ask for explicit confirmation before deleting the plugin when graphics will be removed.
	 */
	public function render_uninstall_confirm_script(): void {
		if ( ! $this->will_delete_graphics_on_uninstall() ) {
			return;
		}

		$basename = plugin_basename( WPSPG_FILE );
		$message  = __( 'Deleting Social Post Graphics will also PERMANENTLY DELETE all generated graphics (Media Library items and files) on this site. This cannot be undone. Continue?', 'wp-social-post-graphics' );
		?>
		<script>
		document.addEventListener('click', function (event) {
			var link = event.target.closest ? event.target.closest('tr[data-plugin="<?php echo esc_js( $basename ); ?>"] .delete a') : null;
			if (link && !window.confirm(<?php echo wp_json_encode( $message ); ?>)) {
				event.preventDefault();
				event.stopImmediatePropagation();
			}
		}, true);
		</script>
		<?php
	}

	/**
	 * Generate graphics in a background cron event after publishing.
	 *
	 * @param int $post_id Source post ID.
	 */
	public function run_async_generation( $post_id ): void {
		$post_id = absint( $post_id );
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! $this->is_supported_post_type( $post->post_type ) ) {
			return;
		}

		$lock_key = 'wpspg_lock_' . $post_id;
		if ( get_transient( $lock_key ) ) {
			// A manual run is in progress; try again shortly instead of racing it.
			if ( ! wp_next_scheduled( 'wpspg_generate_async', array( $post_id ) ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'wpspg_generate_async', array( $post_id ) );
			}
			return;
		}

		set_transient( $lock_key, 1, 5 * MINUTE_IN_SECONDS );
		$this->generate_graphics_for_post( $post_id, true );
		delete_transient( $lock_key );
	}

	/**
	 * Add a Settings link to the plugin row.
	 *
	 * @param array<int|string, string> $links Existing action links.
	 * @return array<int|string, string>
	 */
	public function add_plugin_action_links( $links ): array {
		$links = is_array( $links ) ? $links : array();

		if ( current_user_can( 'manage_options' ) ) {
			array_unshift(
				$links,
				'<a href="' . esc_url( admin_url( 'options-general.php?page=wp-social-post-graphics' ) ) . '">' . esc_html__( 'Settings', 'wp-social-post-graphics' ) . '</a>'
			);
		}

		return $links;
	}

	/**
	 * Explain the filtered Media Library view and offer a way out of it.
	 */
	public function render_media_filter_notice(): void {
		if ( 'upload.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return;
		}

		$post_id = $this->get_request_absint( $_GET['wpspg_post'] ?? 0 );
		if ( ! $this->current_user_can_view_generated_for_post( $post_id ) ) {
			return;
		}

		$edit_link = get_edit_post_link( $post_id, 'raw' );
		?>
		<div class="notice notice-info wpspg-filter-notice">
			<p>
				<?php
				printf(
					/* translators: %s: post title */
					esc_html__( 'Showing social graphics generated for “%s”.', 'wp-social-post-graphics' ),
					esc_html( get_the_title( $post_id ) )
				);
				?>
				<a href="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>"><?php esc_html_e( 'Show all media', 'wp-social-post-graphics' ); ?></a>
				<?php if ( $edit_link ) : ?>
					| <a href="<?php echo esc_url( $edit_link ); ?>"><?php esc_html_e( 'Back to the post', 'wp-social-post-graphics' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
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
		if ( empty( $notice['errors'] ) ) {
			$class = 'notice notice-success is-dismissible';
		} else {
			$class = absint( $notice['count'] ) > 0 ? 'notice notice-warning is-dismissible' : 'notice notice-error is-dismissible';
		}
		?>
		<div class="<?php echo esc_attr( $class ); ?>">
			<p>
				<?php
				if ( 0 === absint( $notice['count'] ) ) {
					esc_html_e( 'No social media graphics were generated.', 'wp-social-post-graphics' );
				} else {
				printf(
					/* translators: 1: generated count, 2: media library URL */
					esc_html__( 'Generated %1$d social media graphics. %2$s', 'wp-social-post-graphics' ),
					absint( $notice['count'] ),
					'<a href="' . esc_url( $notice['url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the generated graphics', 'wp-social-post-graphics' ) . '</a>'
				);
				}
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
	 * Add an admin-bar shortcut to generated graphics for the current post.
	 *
	 * @param \WP_Admin_Bar $admin_bar Admin bar instance.
	 */
	public function add_admin_bar_gallery_button( \WP_Admin_Bar $admin_bar ): void {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! is_admin() && ! is_singular() ) {
			return;
		}

		$post = get_post();
		if ( ! $post instanceof WP_Post || ! $this->is_supported_post_type( $post->post_type ) || ! $this->has_generated_attachments( $post->ID ) ) {
			return;
		}

		$admin_bar->add_node(
			array(
				'id'    => 'wpspg-social-post-graphics',
				'title' => esc_html__( 'Social Post Graphics', 'wp-social-post-graphics' ),
				'href'  => $this->get_media_library_url( $post->ID ),
				'meta'  => array(
					'title' => esc_attr__( 'View generated social post graphics', 'wp-social-post-graphics' ),
				),
			)
		);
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

		$post_id = $this->get_request_absint( $_GET['wpspg_post'] ?? 0 );
		if ( ! $this->current_user_can_view_generated_for_post( $post_id ) ) {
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
		$post_id = $this->get_request_absint( $_REQUEST['query']['wpspg_post'] ?? 0 );
		if ( ! $this->current_user_can_view_generated_for_post( $post_id ) ) {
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
			'count'    => 0,
			'errors'   => array(),
			'warnings' => array(),
		);

		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			$result['errors'][] = esc_html__( 'Post not found.', 'wp-social-post-graphics' );
			return $result;
		}

		if ( ! $this->ensure_badge_text( $post_id ) ) {
			$result['errors'][] = esc_html__( 'Badge text is required before graphics can be generated.', 'wp-social-post-graphics' );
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
		if ( ! $this->is_readable_image_path( $source_path ) ) {
			$result['errors'][] = esc_html__( 'The featured image file could not be found.', 'wp-social-post-graphics' );
			return $result;
		}

		$max_source_bytes = (int) apply_filters( 'wpspg_max_source_image_bytes', self::MAX_SOURCE_IMAGE_BYTES, $post_id );
		if ( $max_source_bytes > 0 && filesize( $source_path ) > $max_source_bytes ) {
			$result['errors'][] = esc_html__( 'The featured image file is too large to process safely.', 'wp-social-post-graphics' );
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

		// Prevent directory listings of generated files.
		$index_file = trailingslashit( $uploads['basedir'] ) . 'wp-social-post-graphics/index.php';
		if ( ! file_exists( $index_file ) ) {
			@file_put_contents( $index_file, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$settings = $this->get_settings();
		$logo     = $this->get_logo_image( absint( $settings['logo_attachment_id'] ) );

		$carousel_slides = $this->get_carousel_slides( $post_id );
		$render_items     = array_merge( array( array( 'suffix' => '', 'label' => '', 'text' => '', 'image' => $source_image ) ), $this->get_carousel_render_items( $carousel_slides, $source_image ) );

		foreach ( $this->get_post_dimensions( $post_id ) as $dimension_key ) {
			if ( empty( self::DIMENSIONS[ $dimension_key ] ) ) {
				continue;
			}

			$dimension = self::DIMENSIONS[ $dimension_key ];
			foreach ( $render_items as $item ) {
				$generated_key = $dimension_key . $item['suffix'];
				$filename      = sanitize_file_name( 'wpspg-' . $post_id . '-' . $generated_key . '-' . $dimension['width'] . 'x' . $dimension['height'] . '.jpg' );
				$file_path     = trailingslashit( $directory ) . $filename;

				$this->fit_problems = array();
				$image              = $this->compose_social_image( $item['image'], $post, $dimension, $settings, $logo, $item['text'], $item['badge'] ?? '' );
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
				$graphic_label = '' === $item['label'] ? $dimension['label'] : $dimension['label'] . ', ' . $item['label'];
				foreach ( array_keys( $this->fit_problems ) as $problem ) {
					$result['warnings'][] = sprintf(
						'cut' === $problem
							/* translators: %s: graphic label */
							? esc_html__( '%s: the text does not fit even at the smallest size and was cut. Please shorten it.', 'wp-social-post-graphics' )
							/* translators: %s: graphic label */
							: esc_html__( '%s: the text had to be made very small to fit. Consider shortening it.', 'wp-social-post-graphics' ),
						$graphic_label
					);
				}
				$attachment_id = $this->create_or_update_attachment( $post_id, $generated_key, $file_path, $filename, $replace_files );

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
		}

		foreach ( $render_items as $item ) {
			if ( ! empty( $item['destroy'] ) ) {
				imagedestroy( $item['image'] );
			}
		}

		if ( $logo ) {
			imagedestroy( $logo );
		}
		imagedestroy( $source_image );
		$this->clear_blur_cache();

		return $result;
	}

	/**
	 * Free cached blurred backgrounds.
	 */
	private function clear_blur_cache(): void {
		foreach ( $this->blur_cache as $cached ) {
			imagedestroy( $cached );
		}
		$this->blur_cache = array();

		foreach ( $this->byline_cache as $authors ) {
			foreach ( $authors as $author ) {
				if ( $author['image'] ) {
					imagedestroy( $author['image'] );
				}
			}
		}
		$this->byline_cache = array();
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
	private function compose_social_image( $source_image, WP_Post $post, array $dimension, array $settings, $logo, string $custom_title = '', string $custom_badge = '' ) {
		$width  = absint( $dimension['width'] );
		$height = absint( $dimension['height'] );
		$image  = imagecreatetruecolor( $width, $height );

		if ( ! $image ) {
			return null;
		}

		$safe_area      = $this->get_safe_area_insets( $dimension, $width, $height );
		$border_padding = absint( $settings['border_padding'] );

		$frame_left   = $safe_area['left'] + $border_padding;
		$frame_top    = $safe_area['top'] + $border_padding;
		$frame_right  = $width - $safe_area['right'] - $border_padding;
		$frame_bottom = $height - $safe_area['bottom'] - $border_padding;

		if ( $frame_right <= $frame_left ) {
			$frame_left  = $border_padding;
			$frame_right = $width - $border_padding;
		}

		if ( $frame_bottom <= $frame_top ) {
			$frame_top    = $border_padding;
			$frame_bottom = $height - $border_padding;
		}

		$settings = $this->apply_post_layout_overrides( $post->ID, $settings );
		$mode     = (string) $settings['image_display_mode'];

		if ( 'photo_card' === $mode ) {
			$this->draw_photo_card_layout( $image, $source_image, $post, $safe_area, $settings, $logo, $custom_title, $custom_badge );
			return $image;
		}

		// The text block normally spans the whole frame; the panel layouts narrow it to the title panel.
		$text_left = $frame_left;
		$text_top  = $frame_top;

		if ( 'split_panel' === $mode ) {
			$split = $this->draw_split_panel_layout( $image, $source_image, $width, $height, array( $frame_left, $frame_top, $frame_right, $frame_bottom ), $settings, absint( $settings['border_radius'] ) );
			if ( 'side' === $split['direction'] ) {
				$text_left = $split['panel_left'];
			} else {
				$text_top = $split['panel_top'];
			}
		} elseif ( 'typographic' === $mode ) {
			$this->draw_typographic_layout( $image, $source_image, $width, $height, array( $frame_left, $frame_top, $frame_right, $frame_bottom ), $settings );
		} else {
			$this->copy_article_image( $image, $source_image, $width, $height, $mode, array( $frame_left, $frame_top, $frame_right, $frame_bottom ) );
			$this->draw_gradient( $image, $width, $height, $settings['overlay_color'], absint( $settings['overlay_opacity'] ), $settings['gradient_direction'] );
		}

		$border_thickness = absint( $settings['border_thickness'] );
		$border_radius    = absint( $settings['border_radius'] );
		$outline_width    = absint( $settings['frame_outline_width'] ?? 0 );
		$accent_color     = $this->allocate_hex_color( $image, $settings['accent_color'] );
		$outline_color    = $this->allocate_hex_color( $image, $settings['frame_outline_color'] ?? '#000000' );
		$text_color       = $this->allocate_hex_color( $image, $settings['text_color'] );
		$meta_bg          = $this->allocate_hex_color_alpha( $image, $settings['badge_background_color'], $this->opacity_to_gd_alpha( absint( $settings['badge_background_opacity'] ) ) );
		$font_path        = $this->get_font_path();
		$badge_font_path  = $this->get_font_path( 'badge_font_path' );
		$url_font_path    = $this->get_font_path( 'url_font_path' );

		if ( ! empty( $settings['frame_shadow_enabled'] ) ) {
			$shadow_color = $this->allocate_hex_color_alpha( $image, $settings['frame_shadow_color'], $this->opacity_to_gd_alpha( absint( $settings['frame_shadow_opacity'] ) ) );
			$this->draw_shadowed_rounded_border( $image, $frame_left, $frame_top, $frame_right, $frame_bottom, $border_radius, max( $border_thickness, 1 ) + ( $outline_width * 2 ), $shadow_color, $settings['border_line_type'], absint( $settings['frame_shadow_offset'] ), absint( $settings['frame_shadow_blur'] ) );
		}

		if ( 0 < $outline_width ) {
			$this->draw_rounded_border( $image, $frame_left, $frame_top, $frame_right, $frame_bottom, $border_radius, $border_thickness + ( $outline_width * 2 ), $outline_color, $settings['border_line_type'] );
		}

		$this->draw_rounded_border( $image, $frame_left, $frame_top, $frame_right, $frame_bottom, $border_radius, $border_thickness, $accent_color, $settings['border_line_type'] );

		$inner_padding       = max( 24, (int) round( min( $width, $height ) * 0.035 ) );
		$content_left        = $text_left + $inner_padding;
		$content_right       = $frame_right - $inner_padding;
		$content_width       = max( 1, $content_right - $content_left );
		$meta_top            = $text_top + $inner_padding;
		$meta_size           = absint( $settings['badge_font_size'] ) ?: max( 14, (int) round( $width * 0.018 ) );
		$meta_source         = '' !== trim( $custom_badge ) ? $custom_badge : $this->get_post_meta_label( $post );
		$meta_text           = $this->decode_text_for_image( $meta_source );
		$meta_size           = $this->shrink_to_width( $meta_text, $badge_font_path, $meta_size, $content_width - 28 );
		$meta_text           = $this->fit_text_to_width( $meta_text, $badge_font_path, $meta_size, $content_width - 28 );
		$meta_box            = $this->measure_text_box( $meta_text, $badge_font_path, $meta_size );
		$meta_width          = min( $content_width, $meta_box['width'] + 28 );
		$meta_height         = $meta_box['height'] + 16;
		$footer_height       = $this->draw_logo_and_site_url( $image, $logo, $url_font_path, $settings, $width, $height, $text_left, $frame_right, $frame_bottom, $inner_padding, $this->is_video_post( $post ) );
		$title_bottom_margin = max( 18, (int) round( $height * 0.02 ) );
		$byline_height       = $this->shows_author( $post->ID ) && $this->get_post_authors( $post ) ? max( 44, (int) round( min( $width, $height ) * 0.056 ) ) : 0;
		$title_bottom        = max(
			$meta_top + $meta_height + $title_bottom_margin,
			$frame_bottom - $inner_padding - $footer_height - $title_bottom_margin - ( $byline_height ? $byline_height + $title_bottom_margin : 0 )
		);
		$title_top          = $meta_top + $meta_height + max( 18, (int) round( $height * 0.02 ) );
		$title_area_height  = max( 1, $title_bottom - $title_top );

		if ( ! empty( $settings['badge_shadow_enabled'] ) ) {
			$badge_shadow_color = $this->allocate_hex_color_alpha( $image, $settings['badge_shadow_color'], $this->opacity_to_gd_alpha( absint( $settings['badge_shadow_opacity'] ) ) );
			$this->draw_shadowed_rounded_rectangle( $image, $content_left, $meta_top, $content_left + $meta_width, $meta_top + $meta_height, absint( $settings['badge_background_radius'] ), $badge_shadow_color, absint( $settings['badge_shadow_offset'] ), absint( $settings['badge_shadow_blur'] ) );
		}

		$this->draw_rounded_filled_rectangle( $image, $content_left, $meta_top, $content_left + $meta_width, $meta_top + $meta_height, absint( $settings['badge_background_radius'] ), $meta_bg );
		$badge_outline_width = absint( $settings['badge_outline_width'] ?? 0 );
		if ( 0 < $badge_outline_width ) {
			$badge_outline_color = $this->allocate_hex_color( $image, $settings['badge_outline_color'] ?? '#ffffff' );
			$this->draw_rounded_border( $image, $content_left, $meta_top, $content_left + $meta_width, $meta_top + $meta_height, absint( $settings['badge_background_radius'] ), $badge_outline_width, $badge_outline_color, 'solid' );
		}
		$this->draw_text( $image, $meta_text, $content_left + 14, $meta_top + $meta_height - 11, $meta_size, $text_color, $badge_font_path );

		if ( $byline_height ) {
			$this->draw_author_byline( $image, $post, $content_left, $title_bottom + $title_bottom_margin, $content_width, $byline_height, $url_font_path, $text_color );
		}

		if ( '' !== trim( $custom_title ) ) {
			$carousel_text_color = $this->allocate_hex_color( $image, $settings['carousel_text_color'] ?: $settings['text_color'] );
			$this->draw_markup_text( $image, $custom_title, $content_left, $title_top, $content_width, $title_area_height, $settings, $carousel_text_color );
			return $image;
		}

		$title          = $this->decode_text_for_image( trim( get_the_title( $post ) ) );
		$title          = '' === $title ? esc_html__( 'Untitled', 'wp-social-post-graphics' ) : $title;
		$title_size     = absint( $settings['title_font_size'] ) ?: max( 24, (int) round( $width * 0.056 ) );
		$readable_size  = min( $title_size, max( 14, (int) round( min( $width, $height ) * 0.022 ) ) );
		$smallest_size  = min( $title_size, self::MIN_FIT_FONT_SIZE );
		$lines          = array();
		$line_height    = 0;
		$fits           = false;

		// Shrink until every word and the whole title fit; text is only cut if the smallest size is still too big.
		while ( true ) {
			$line_gap    = max( 4, (int) round( $title_size * 0.22 ) );
			$lines       = $this->wrap_text( $title, $font_path, $title_size, $content_width );
			$line_height = $this->get_text_height( $font_path, $title_size ) + $line_gap;
			$fits        = count( $lines ) * $line_height <= $title_area_height && ! $this->has_overflowing_word( $title, $font_path, $title_size, $content_width );

			if ( $fits || $title_size <= $smallest_size ) {
				break;
			}

			$title_size = max( $smallest_size, $title_size - 2 );
		}

		$this->record_fit_problem( $fits, $title_size, $readable_size );

		$max_title_lines  = max( 1, (int) floor( $title_area_height / max( 1, $line_height ) ) );
		$title_was_clipped = count( $lines ) > $max_title_lines;
		$lines            = array_slice( $lines, 0, $max_title_lines );
		if ( $lines ) {
			$last_index = count( $lines ) - 1;
			$last_line  = $title_was_clipped ? $lines[ $last_index ] . '…' : $lines[ $last_index ];
			$lines[ $last_index ] = $this->fit_text_to_width( $last_line, $font_path, $title_size, $content_width );
		}

		$title_y = $this->get_aligned_block_y( $title_top, $title_area_height, count( $lines ) * $line_height, $settings['title_vertical_alignment'] ?? 'bottom' );
		$title_shadow_color = ! empty( $settings['title_shadow_enabled'] ) ? $this->allocate_hex_color_alpha( $image, $settings['title_shadow_color'], $this->opacity_to_gd_alpha( absint( $settings['title_shadow_opacity'] ) ) ) : 0;
		foreach ( $lines as $index => $line ) {
			$baseline = $title_y + ( $index * $line_height ) + $this->get_text_height( $font_path, $title_size );
			if ( ! empty( $settings['title_shadow_enabled'] ) ) {
				$this->draw_text_shadow( $image, $line, $content_left, $baseline, $title_size, $title_shadow_color, $font_path, absint( $settings['title_shadow_offset'] ), absint( $settings['title_shadow_blur'] ) );
			}
			$this->draw_text( $image, $line, $content_left, $baseline, $title_size, $text_color, $font_path );
		}

		return $image;
	}

	/**
	 * Draw the "photo + white card" layout: the whole article image over a blurred copy of itself,
	 * with every piece of text on a solid card so it never sits on the photo.
	 *
	 * @param resource             $image        Target image.
	 * @param resource             $source       Source image.
	 * @param WP_Post              $post         Source post.
	 * @param array<string, int>   $safe         Safe-area insets.
	 * @param array<string, mixed> $settings     Plugin settings.
	 * @param resource|null        $logo         Logo image resource.
	 * @param string               $custom_title Carousel slide text.
	 * @param string               $custom_badge Carousel slide badge.
	 */
	private function draw_photo_card_layout( $image, $source, WP_Post $post, array $safe, array $settings, $logo, string $custom_title, string $custom_badge ): void {
		$width  = imagesx( $image );
		$height = imagesy( $image );
		$side   = $width > $height * 1.4;
		$unit   = min( $width, $height ) / 1080 * ( $side ? 1.25 : 1 );
		$px     = static function ( float $value ) use ( $unit ): int {
			return (int) round( $value * $unit );
		};
		// GD sizes text in points: 1pt is 4/3 px.
		$pt = static function ( float $pixels ) use ( $unit ): int {
			return max( 8, (int) round( $pixels * $unit * 0.75 ) );
		};

		$pad    = $px( 36 );
		$left   = max( $pad, $safe['left'] );
		$right  = $width - max( $pad, $safe['right'] );
		$top    = max( $pad, $safe['top'] );
		$bottom = $height - max( $pad, $safe['bottom'] );

		$this->copy_soft_background( $image, $source, $width, $height );

		$card_left = $side ? (int) round( $width * 0.47 ) : $left;
		$inner     = $px( 44 );
		$x         = $card_left + $inner;
		$content   = max( 1, $right - $inner - $x );

		$title_font = $this->get_font_path();
		$badge_font = $this->get_font_path( 'badge_font_path' );
		$url_font   = $this->get_font_path( 'url_font_path' );

		$badge         = $this->decode_text_for_image( '' !== trim( $custom_badge ) ? $custom_badge : $this->get_post_meta_label( $post ) );
		$badge_height  = '' !== trim( $badge ) ? $px( 56 ) : 0;
		$badge_gap     = $badge_height ? $px( 26 ) : 0;
		$byline_height = $this->shows_author( $post->ID ) && $this->get_post_authors( $post ) ? $px( 60 ) : 0;
		$byline_gap    = $byline_height ? $px( 28 ) : 0;
		$footer_height = $px( 52 );
		$footer_gap    = $px( 34 );
		$chrome        = $px( 44 ) + $badge_height + $badge_gap + $byline_gap + $byline_height + $footer_gap + $footer_height + $px( 36 );

		$available = $bottom - $top;
		$preferred = $side ? $available : (int) round( $available * ( $height > $width * 1.6 ? 0.56 : 0.6 ) );
		$maximum   = $side ? $available : (int) round( $available * 0.74 );
		$lines     = array();
		$line_step = 0;

		if ( '' !== trim( $custom_title ) ) {
			$heading_font = $this->get_font_path( 'carousel_heading_font_path' );
			$body_font    = $this->get_font_path( 'carousel_text_font_path' );
			$heading_size = absint( $settings['carousel_heading_font_size'] ) ?: max( 24, (int) round( $width * 0.052 ) );
			$body_size    = absint( $settings['carousel_text_font_size'] ) ?: max( 18, (int) round( $width * 0.032 ) );
			$layout       = $this->layout_markup_text( $custom_title, $heading_font, $heading_size, $body_font, $body_size, $content );
			$title_height = max( 1, min( $layout['height'], $maximum - $chrome ) );
		} else {
			$title    = $this->decode_text_for_image( trim( get_the_title( $post ) ) );
			$title    = '' === $title ? esc_html__( 'Untitled', 'wp-social-post-graphics' ) : $title;
			$size     = absint( $settings['title_font_size'] ) ?: $pt( 70 );
			$readable = min( $size, $pt( 44 ) );
			$smallest = min( $size, self::MIN_FIT_FONT_SIZE );

			// Shrink to the readable size to leave the photo room; only then let the card grow.
			while ( true ) {
				$line_step    = (int) round( $size * 1.6 );
				$lines        = $this->wrap_text( $title, $title_font, $size, $content );
				$title_height = count( $lines ) * $line_step;
				$limit        = $size > $readable ? $preferred : $maximum;
				$fits         = $chrome + $title_height <= $limit && ! $this->has_overflowing_word( $title, $title_font, $size, $content );

				if ( $fits || $size <= $smallest ) {
					break;
				}
				--$size;
			}

			$this->record_fit_problem( $fits, $size, $readable );
			$title_size = $size;

			$max_lines = max( 1, (int) floor( ( $maximum - $chrome ) / max( 1, $line_step ) ) );
			if ( count( $lines ) > $max_lines ) {
				$lines                   = array_slice( $lines, 0, $max_lines );
				$lines[ $max_lines - 1 ] = $this->fit_text_to_width( $lines[ $max_lines - 1 ] . '…', $title_font, $size, $content );
				$title_height            = $max_lines * $line_step;
			}
		}

		$card_top = $side ? $top : $bottom - $chrome - $title_height;

		// The photo takes what the card leaves, and is always shown whole.
		$photo = $this->get_contain_rectangle(
			$source,
			$left,
			$top,
			$side ? $card_left - $px( 24 ) - $left : $right - $left,
			$side ? $bottom - $top : $card_top - $px( 24 ) - $top
		);
		$this->copy_rounded_image( $image, $source, $photo, $px( 32 ) );

		$white = $this->allocate_hex_color( $image, '#ffffff' );
		$ink   = $this->allocate_hex_color( $image, '#0e1116' );
		$muted = $this->allocate_hex_color( $image, '#4f5663' );
		$this->draw_card( $image, $card_left, $card_top, $right, $bottom, $px( 32 ), $white, absint( $settings['card_opacity'] ) );

		$accent = array_values( $this->hex_to_rgb( $settings['card_accent_color'] ) );
		$y      = $card_top + $px( 44 );

		if ( $badge_height ) {
			$chip     = imagecolorallocate( $image, (int) round( 255 - ( 255 - $accent[0] ) * 0.15 ), (int) round( 255 - ( 255 - $accent[1] ) * 0.15 ), (int) round( 255 - ( 255 - $accent[2] ) * 0.15 ) );
			$chip_ink = imagecolorallocate( $image, (int) round( $accent[0] * 0.52 ), (int) round( $accent[1] * 0.52 ), (int) round( $accent[2] * 0.52 ) );
			$chip_pad = $px( 24 );
			$size     = $this->shrink_to_width( $badge, $badge_font, $pt( 30 ), $content - 2 * $chip_pad );
			$badge    = $this->fit_text_to_width( $badge, $badge_font, $size, $content - 2 * $chip_pad );
			$chip_end = $x + $this->measure_text_box( $badge, $badge_font, $size )['width'] + 2 * $chip_pad;
			$this->draw_rounded_filled_rectangle( $image, $x, $y, $chip_end, $y + $badge_height, (int) floor( $badge_height / 2 ), $chip );
			$baseline = $y + (int) round( ( $badge_height + $this->measure_text_box( 'H', $badge_font, $size )['height'] ) / 2 );
			$this->draw_text( $image, $badge, $x + $chip_pad, $baseline, $size, $chip_ink, $badge_font );
			$y += $badge_height + $badge_gap;
		}

		if ( '' !== trim( $custom_title ) ) {
			$settings['carousel_shadow_enabled']     = false;
			$settings['carousel_vertical_alignment'] = 'top';
			$this->draw_markup_text( $image, $custom_title, $x, $y, $content, $title_height, $settings, $ink );
		} else {
			foreach ( $lines as $index => $line ) {
				$this->draw_text( $image, $line, $x, $y + $index * $line_step + (int) round( $title_size * 1.22 ), $title_size, $ink, $title_font );
			}
		}

		// The footer hugs the bottom of the card; the byline sits right above it.
		$footer_top = $bottom - $px( 36 ) - $footer_height;
		if ( $byline_height ) {
			$this->draw_author_byline( $image, $post, $x, $footer_top - $footer_gap - $byline_height, $content, $byline_height, $url_font, $ink, false );
		}

		$url = trim( (string) ( $settings['custom_site_url_text'] ?? '' ) );
		$url = '' === $url ? home_url( '/' ) : $url;
		$url = rtrim( (string) preg_replace( '#^https?://#i', '', $url ), '/' );

		$size      = $this->shrink_to_width( $url, $url_font, $pt( 32 ), (int) round( $content * 0.55 ) );
		$url       = $this->fit_text_to_width( $url, $url_font, $size, (int) round( $content * 0.55 ) );
		$url_width = $this->measure_text_box( $url, $url_font, $size )['width'];
		$baseline  = $footer_top + (int) round( ( $footer_height + $this->measure_text_box( 'o', $url_font, $size )['height'] ) / 2 );
		$this->draw_text( $image, $url, $x + $content - $url_width, $baseline, $size, $muted, $url_font );

		if ( $logo ) {
			$this->draw_logo_on_light( $image, $logo, $x, $footer_top, $content - $url_width - $px( 36 ), $footer_height, array( 14, 17, 22 ) );
		}

		if ( $this->is_video_post( $post ) ) {
			$this->draw_play_badge( $image, $photo[0] + $photo[2] - $px( 80 ), $photo[1] + $px( 80 ), $px( 108 ), $accent );
		}
	}

	/**
	 * Fill the canvas with a heavily blurred copy of the image, so lettering in it cannot be read
	 * and does not compete with the card. Blurring a small copy is both stronger and faster.
	 *
	 * @param resource $target Target image.
	 * @param resource $source Source image.
	 * @param int      $width  Target width.
	 * @param int      $height Target height.
	 */
	private function copy_soft_background( $target, $source, int $width, int $height ): void {
		$stage = $source;

		foreach ( array( 24 => 8, 8 => 4, 4 => 2 ) as $divisor => $passes ) {
			$next = imagecreatetruecolor( max( 1, (int) round( $width / $divisor ) ), max( 1, (int) round( $height / $divisor ) ) );
			if ( ! $next ) {
				break;
			}
			imagecopyresampled( $next, $stage, 0, 0, 0, 0, imagesx( $next ), imagesy( $next ), imagesx( $stage ), imagesy( $stage ) );
			for ( $i = 0; $i < $passes; $i++ ) {
				imagefilter( $next, IMG_FILTER_GAUSSIAN_BLUR );
			}
			if ( $stage !== $source ) {
				imagedestroy( $stage );
			}
			$stage = $next;
		}

		imagecopyresampled( $target, $stage, 0, 0, 0, 0, $width, $height, imagesx( $stage ), imagesy( $stage ) );
		if ( $stage !== $source ) {
			imagedestroy( $stage );
		}
	}

	/**
	 * Draw the text card, optionally letting the background show through.
	 *
	 * @param resource $image   Target image.
	 * @param int      $x1      Left.
	 * @param int      $y1      Top.
	 * @param int      $x2      Right.
	 * @param int      $y2      Bottom.
	 * @param int      $radius  Corner radius.
	 * @param int      $color   Card color.
	 * @param int      $opacity Opacity in percent.
	 */
	private function draw_card( $image, int $x1, int $y1, int $x2, int $y2, int $radius, int $color, int $opacity ): void {
		$width  = $x2 - $x1 + 1;
		$height = $y2 - $y1 + 1;
		$solid  = $opacity < 100 ? imagecreatetruecolor( max( 1, $width ), max( 1, $height ) ) : false;
		if ( ! $solid ) {
			$this->draw_rounded_filled_rectangle( $image, $x1, $y1, $x2, $y2, $radius, $color );
			return;
		}

		// Draw the card opaque on a copy of what is under it, then blend the copy back.
		imagecopy( $solid, $image, 0, 0, $x1, $y1, $width, $height );
		$this->draw_rounded_filled_rectangle( $solid, 0, 0, $width - 1, $height - 1, $radius, $color );
		imagecopymerge( $image, $solid, $x1, $y1, 0, 0, $width, $height, $opacity );
		imagedestroy( $solid );
	}

	/**
	 * Where an image lands when fitted whole and centered inside a box.
	 *
	 * @param resource $source Source image.
	 * @param int      $x      Box left.
	 * @param int      $y      Box top.
	 * @param int      $width  Box width.
	 * @param int      $height Box height.
	 * @return int[] Left, top, width, height.
	 */
	private function get_contain_rectangle( $source, int $x, int $y, int $width, int $height ): array {
		$scale       = min( max( 1, $width ) / max( 1, imagesx( $source ) ), max( 1, $height ) / max( 1, imagesy( $source ) ) );
		$copy_width  = max( 1, (int) round( imagesx( $source ) * $scale ) );
		$copy_height = max( 1, (int) round( imagesy( $source ) * $scale ) );

		return array( $x + (int) round( ( $width - $copy_width ) / 2 ), $y + (int) round( ( $height - $copy_height ) / 2 ), $copy_width, $copy_height );
	}

	/**
	 * Copy a whole image into a rectangle with smooth rounded corners.
	 *
	 * @param resource $target Target image.
	 * @param resource $source Source image.
	 * @param int[]    $rect   Left, top, width, height.
	 * @param int      $radius Corner radius.
	 */
	private function copy_rounded_image( $target, $source, array $rect, int $radius ): void {
		list( $left, $top, $width, $height ) = $rect;
		$layer = imagecreatetruecolor( $width, $height );
		if ( ! $layer ) {
			return;
		}

		imagecopyresampled( $layer, $source, 0, 0, 0, 0, $width, $height, imagesx( $source ), imagesy( $source ) );
		$radius = min( $radius, (int) floor( min( $width, $height ) / 2 ) );

		// Keep what lies under the corners, then blend it back by each pixel's coverage.
		for ( $dy = 0; $dy < $radius; $dy++ ) {
			for ( $dx = 0; $dx < $radius; $dx++ ) {
				$coverage = max( 0, min( 1, $radius - hypot( $radius - $dx - 0.5, $radius - $dy - 0.5 ) + 0.5 ) );
				if ( $coverage >= 1 ) {
					continue;
				}
				foreach ( array( array( $dx, $dy ), array( $width - 1 - $dx, $dy ), array( $dx, $height - 1 - $dy ), array( $width - 1 - $dx, $height - 1 - $dy ) ) as $point ) {
					$under = imagecolorat( $target, $left + $point[0], $top + $point[1] );
					$over  = imagecolorat( $layer, $point[0], $point[1] );
					$mixed = 0;
					foreach ( array( 16, 8, 0 ) as $shift ) {
						$mixed |= (int) round( ( ( $over >> $shift ) & 0xFF ) * $coverage + ( ( $under >> $shift ) & 0xFF ) * ( 1 - $coverage ) ) << $shift;
					}
					imagesetpixel( $layer, $point[0], $point[1], $mixed );
				}
			}
		}

		imagecopy( $target, $layer, $left, $top, 0, 0, $width, $height );
		imagedestroy( $layer );
	}

	/**
	 * Draw the logo on the white card. A logo made for dark backgrounds (mostly white) has its
	 * white parts turned dark so it stays visible; other colors are kept.
	 *
	 * @param resource $target     Target image.
	 * @param resource $logo       Logo image.
	 * @param int      $x          Left.
	 * @param int      $y          Top.
	 * @param int      $max_width  Widest allowed.
	 * @param int      $max_height Tallest allowed.
	 * @param int[]    $ink        Replacement color for white parts.
	 */
	private function draw_logo_on_light( $target, $logo, int $x, int $y, int $max_width, int $max_height, array $ink ): void {
		list( , , $width, $height ) = $this->get_contain_rectangle( $logo, 0, 0, max( 1, $max_width ), $max_height );
		$layer = imagecreatetruecolor( $width, $height );
		if ( ! $layer ) {
			return;
		}

		imagealphablending( $layer, false );
		imagesavealpha( $layer, true );
		imagecopyresampled( $layer, $logo, 0, 0, 0, 0, $width, $height, imagesx( $logo ), imagesy( $logo ) );

		$light   = array();
		$visible = 0;
		for ( $py = 0; $py < $height; $py++ ) {
			for ( $px = 0; $px < $width; $px++ ) {
				$color = imagecolorsforindex( $layer, imagecolorat( $layer, $px, $py ) );
				if ( $color['alpha'] > 100 ) {
					continue;
				}
				++$visible;
				$low  = min( $color['red'], $color['green'], $color['blue'] );
				$high = max( $color['red'], $color['green'], $color['blue'] );
				if ( $low > 150 && $high - $low < 50 ) {
					$light[] = array( $px, $py, $color['alpha'] );
				}
			}
		}

		if ( count( $light ) > $visible * 0.3 ) {
			foreach ( $light as $pixel ) {
				imagesetpixel( $layer, $pixel[0], $pixel[1], imagecolorallocatealpha( $layer, $ink[0], $ink[1], $ink[2], $pixel[2] ) );
			}
		}

		imagealphablending( $target, true );
		imagecopy( $target, $layer, $x, $y + (int) round( ( $max_height - $height ) / 2 ), 0, 0, $width, $height );
		imagedestroy( $layer );
	}

	/**
	 * Draw a filled round play button.
	 *
	 * @param resource $image    Target image.
	 * @param int      $cx       Center x.
	 * @param int      $cy       Center y.
	 * @param int      $size     Diameter.
	 * @param int[]    $accent   Circle color.
	 */
	private function draw_play_badge( $image, int $cx, int $cy, int $size, array $accent ): void {
		$big   = $size * 4;
		$layer = imagecreatetruecolor( $big, $big );
		if ( ! $layer ) {
			return;
		}

		imagealphablending( $layer, false );
		imagesavealpha( $layer, true );
		imagefilledrectangle( $layer, 0, 0, $big - 1, $big - 1, imagecolorallocatealpha( $layer, $accent[0], $accent[1], $accent[2], 127 ) );
		imagefilledellipse( $layer, (int) ( $big / 2 ), (int) ( $big / 2 ), $big - 2, $big - 2, imagecolorallocate( $layer, $accent[0], $accent[1], $accent[2] ) );
		$points = array( (int) ( $big * 0.39 ), (int) ( $big * 0.29 ), (int) ( $big * 0.74 ), (int) ( $big * 0.5 ), (int) ( $big * 0.39 ), (int) ( $big * 0.71 ) );
		if ( PHP_VERSION_ID >= 80100 ) {
			imagefilledpolygon( $layer, $points, imagecolorallocate( $layer, 14, 17, 22 ) );
		} else {
			imagefilledpolygon( $layer, $points, 3, imagecolorallocate( $layer, 14, 17, 22 ) );
		}

		imagealphablending( $image, true );
		imagecopyresampled( $image, $layer, $cx - (int) ( $size / 2 ), $cy - (int) ( $size / 2 ), 0, 0, $size, $size, $big, $big );
		imagedestroy( $layer );
	}

	/**
	 * Get the safe-area insets reserved for platform UI overlays.
	 *
	 * @param array<string, mixed> $dimension Target dimension.
	 * @param int                  $width     Canvas width.
	 * @param int                  $height    Canvas height.
	 * @return array{top:int,right:int,bottom:int,left:int}
	 */
	private function get_safe_area_insets( array $dimension, int $width, int $height ): array {
		$default_safe_area = array(
			'top'    => 0,
			'right'  => 0,
			'bottom' => 0,
			'left'   => 0,
		);
		$safe_area         = isset( $dimension['safe_area'] ) && is_array( $dimension['safe_area'] ) ? $dimension['safe_area'] : array();

		$safe_area = wp_parse_args( $safe_area, $default_safe_area );
		$safe_area = array_map( 'absint', $safe_area );

		/**
		 * Filters the generated-image safe area used to avoid platform overlays.
		 *
		 * Values are pixel insets from each canvas edge.
		 *
		 * @param array{top:int,right:int,bottom:int,left:int} $safe_area Safe-area insets.
		 * @param array<string, mixed>                         $dimension Dimension config.
		 * @param int                                          $width     Canvas width.
		 * @param int                                          $height    Canvas height.
		 */
		$filtered_safe_area = apply_filters( 'wpspg_safe_area_insets', $safe_area, $dimension, $width, $height );
		if ( is_array( $filtered_safe_area ) ) {
			$safe_area = array_map( 'absint', wp_parse_args( $filtered_safe_area, $safe_area ) );
		}

		$max_horizontal_inset = max( 0, (int) floor( ( $width - 1 ) / 2 ) );
		$max_vertical_inset   = max( 0, (int) floor( ( $height - 1 ) / 2 ) );

		return array(
			'top'    => min( $safe_area['top'], $max_vertical_inset ),
			'right'  => min( $safe_area['right'], $max_horizontal_inset ),
			'bottom' => min( $safe_area['bottom'], $max_vertical_inset ),
			'left'   => min( $safe_area['left'], $max_horizontal_inset ),
		);
	}

	/**
	 * Copy the source image using the selected article-image display mode.
	 *
	 * @param resource $target Target image.
	 * @param resource $source Source image.
	 * @param int      $width  Target width.
	 * @param int      $height Target height.
	 * @param string   $mode   Image display mode.
	 * @param int[]    $frame  Frame rectangle as left, top, right, bottom.
	 */
	private function copy_article_image( $target, $source, int $width, int $height, string $mode, array $frame = array() ): void {
		if ( 'contained_in_frame_blur' === $mode && 4 === count( $frame ) ) {
			$this->copy_distorted_blurred_background( $target, $source, $width, $height );
			$this->copy_contain_image( $target, $source, max( 1, $frame[2] - $frame[0] ), max( 1, $frame[3] - $frame[1] ), $frame[0], $frame[1] );
			return;
		}

		if ( 'centered_contained_blur' === $mode ) {
			$this->copy_distorted_blurred_background( $target, $source, $width, $height );
			$this->copy_contain_image( $target, $source, $width, $height );
			return;
		}

		$this->copy_fit_width_cropped_image( $target, $source, $width, $height );
	}

	/**
	 * Resolve the panel direction for the image + title panel layout.
	 *
	 * @param string $direction Configured direction: auto, side or stack.
	 * @param int    $width     Frame width.
	 * @param int    $height    Frame height.
	 * @return string side|stack
	 */
	private function resolve_split_direction( string $direction, int $width, int $height ): string {
		if ( 'side' === $direction || 'stack' === $direction ) {
			return $direction;
		}

		return $width >= (int) round( $height * 1.2 ) ? 'side' : 'stack';
	}

	/**
	 * Draw the whole article image in one part of the frame and a solid title panel in the other.
	 *
	 * @param resource             $target    Target image.
	 * @param resource             $source    Source image.
	 * @param int                  $width     Canvas width.
	 * @param int                  $height    Canvas height.
	 * @param int[]                $frame     Frame left, top, right, bottom.
	 * @param array<string, mixed> $settings  Plugin settings.
	 * @param int                  $radius    Frame corner radius.
	 * @return array{direction:string,panel_left:int,panel_top:int}
	 */
	private function draw_split_panel_layout( $target, $source, int $width, int $height, array $frame, array $settings, int $radius ): array {
		list( $left, $top, $right, $bottom ) = $frame;
		$frame_width  = max( 1, $right - $left );
		$frame_height = max( 1, $bottom - $top );
		$direction    = $this->resolve_split_direction( (string) ( $settings['split_direction'] ?? 'auto' ), $frame_width, $frame_height );
		$panel        = $this->allocate_hex_color( $target, $settings['panel_color'] );

		// Compose the frame content on a layer so the rounded frame corners can clip it.
		$layer = imagecreatetruecolor( $width, $height );
		if ( ! $layer ) {
			imagefill( $target, 0, 0, $panel );
			return array(
				'direction'  => $direction,
				'panel_left' => $left,
				'panel_top'  => $top,
			);
		}

		imagefill( $layer, 0, 0, $this->allocate_hex_color( $layer, $settings['panel_color'] ) );

		if ( 'side' === $direction ) {
			$region_width  = (int) round( $frame_width * 0.5 );
			$region_height = $frame_height;
			$panel_left    = $left + $region_width;
			$panel_top     = $top;
		} else {
			$region_width  = $frame_width;
			$region_height = (int) round( $frame_height * 0.58 );
			$panel_left    = $left;
			$panel_top     = $top + $region_height;
		}

		$region = imagecreatetruecolor( max( 1, $region_width ), max( 1, $region_height ) );
		if ( $region ) {
			$this->copy_distorted_blurred_background( $region, $source, $region_width, $region_height );
			$this->copy_contain_image( $region, $source, $region_width, $region_height );
			imagecopy( $layer, $region, $left, $top, 0, 0, $region_width, $region_height );
			imagedestroy( $region );
		}

		imagefill( $target, 0, 0, $panel );
		$radius = min( $radius, (int) floor( min( $frame_width, $frame_height ) / 2 ) );
		for ( $y = $top; $y < $bottom; $y++ ) {
			$inset = 0;
			if ( $radius > 0 ) {
				$dy = 0;
				if ( $y < $top + $radius ) {
					$dy = $top + $radius - $y;
				} elseif ( $y >= $bottom - $radius ) {
					$dy = $y - ( $bottom - $radius ) + 1;
				}
				if ( $dy > 0 ) {
					$inset = (int) ceil( $radius - sqrt( max( 0, $radius * $radius - $dy * $dy ) ) );
				}
			}
			imagecopy( $target, $layer, $left + $inset, $y, $left + $inset, $y, max( 1, $frame_width - ( 2 * $inset ) ), 1 );
		}
		imagedestroy( $layer );

		return array(
			'direction'  => $direction,
			'panel_left' => $panel_left,
			'panel_top'  => $panel_top,
		);
	}

	/**
	 * Draw a solid background with the article image only as a faint texture and a round thumbnail.
	 *
	 * @param resource             $target   Target image.
	 * @param resource             $source   Source image.
	 * @param int                  $width    Canvas width.
	 * @param int                  $height   Canvas height.
	 * @param int[]                $frame    Frame left, top, right, bottom.
	 * @param array<string, mixed> $settings Plugin settings.
	 */
	private function draw_typographic_layout( $target, $source, int $width, int $height, array $frame, array $settings ): void {
		imagefill( $target, 0, 0, $this->allocate_hex_color( $target, $settings['panel_color'] ) );

		if ( ! empty( $settings['typographic_texture'] ) ) {
			$texture = imagecreatetruecolor( $width, $height );
			if ( $texture ) {
				$this->copy_distorted_blurred_background( $texture, $source, $width, $height );
				// Blend the blurred image at 20% over the solid colour.
				imagecopymerge( $target, $texture, 0, 0, 0, 0, $width, $height, 20 );
				imagedestroy( $texture );
			}
		}

		if ( empty( $settings['typographic_thumbnail'] ) ) {
			return;
		}

		list( $left, $top, $right, $bottom ) = $frame;
		$size   = max( 48, (int) round( min( $right - $left, $bottom - $top ) * 0.2 ) );
		$margin = max( 24, (int) round( min( $width, $height ) * 0.05 ) );
		$thumb  = imagecreatetruecolor( $size, $size );
		if ( ! $thumb ) {
			return;
		}

		$this->copy_fit_width_cropped_image( $thumb, $source, $size, $size );
		$thumb_left = $right - $margin - $size;
		$thumb_top  = $top + $margin;
		$center     = ( $size - 1 ) / 2;
		for ( $y = 0; $y < $size; $y++ ) {
			$half = sqrt( max( 0, ( $size / 2 ) * ( $size / 2 ) - ( $y - $center ) * ( $y - $center ) ) );
			$x0   = (int) round( $center - $half );
			$len  = (int) round( $half * 2 );
			if ( $len > 0 ) {
				imagecopy( $target, $thumb, $thumb_left + $x0, $thumb_top + $y, $x0, $y, $len, 1 );
			}
		}
		imagedestroy( $thumb );
		imagearc( $target, $thumb_left + (int) $center, $thumb_top + (int) $center, $size, $size, 0, 360, $this->allocate_hex_color( $target, $settings['accent_color'] ) );
	}

	/**
	 * Copy and crop the source image so it fully covers the target canvas.
	 *
	 * @param resource $target Target image.
	 * @param resource $source Source image.
	 * @param int      $width  Target width.
	 * @param int      $height Target height.
	 */
	private function copy_fit_width_cropped_image( $target, $source, int $width, int $height ): void {
		$source_width  = max( 1, imagesx( $source ) );
		$source_height = max( 1, imagesy( $source ) );
		$scale         = max( $width / $source_width, $height / $source_height );
		$copy_width    = max( 1, (int) ceil( $width / $scale ) );
		$copy_height   = max( 1, (int) ceil( $height / $scale ) );
		$source_x      = max( 0, (int) floor( ( $source_width - $copy_width ) / 2 ) );
		$source_y      = max( 0, (int) floor( ( $source_height - $copy_height ) / 2 ) );

		imagecopyresampled( $target, $source, 0, 0, $source_x, $source_y, $width, $height, min( $copy_width, $source_width ), min( $copy_height, $source_height ) );
	}

	/**
	 * Copy the source image centered and contained without distortion.
	 *
	 * @param resource $target Target image.
	 * @param resource $source Source image.
	 * @param int      $width  Target width.
	 * @param int      $height Target height.
	 * @param int      $offset_x Left offset of the target area.
	 * @param int      $offset_y Top offset of the target area.
	 */
	private function copy_contain_image( $target, $source, int $width, int $height, int $offset_x = 0, int $offset_y = 0 ): void {
		$source_width  = imagesx( $source );
		$source_height = imagesy( $source );
		$scale         = min( $width / max( 1, $source_width ), $height / max( 1, $source_height ) );
		$copy_width    = (int) round( $source_width * $scale );
		$copy_height   = (int) round( $source_height * $scale );
		$copy_x        = $offset_x + (int) round( ( $width - $copy_width ) / 2 );
		$copy_y        = $offset_y + (int) round( ( $height - $copy_height ) / 2 );

		imagecopyresampled( $target, $source, $copy_x, $copy_y, 0, 0, $copy_width, $copy_height, $source_width, $source_height );
	}

	/**
	 * Fill the canvas with a distorted, blurred copy of the source image.
	 *
	 * @param resource $target Target image.
	 * @param resource $source Source image.
	 * @param int      $width  Target width.
	 * @param int      $height Target height.
	 */
	private function copy_distorted_blurred_background( $target, $source, int $width, int $height ): void {
		$blur_key = ( is_object( $source ) ? spl_object_id( $source ) : (int) $source ) . 'x' . $width . 'x' . $height;
		if ( isset( $this->blur_cache[ $blur_key ] ) ) {
			imagecopy( $target, $this->blur_cache[ $blur_key ], 0, 0, 0, 0, $width, $height );
			return;
		}

		$blur_width  = max( 1, (int) round( $width / 2 ) );
		$blur_height = max( 1, (int) round( $height / 2 ) );
		$blur_image  = imagecreatetruecolor( $blur_width, $blur_height );

		if ( ! $blur_image ) {
			imagecopyresampled( $target, $source, 0, 0, 0, 0, $width, $height, imagesx( $source ), imagesy( $source ) );
			return;
		}

		imagecopyresampled( $blur_image, $source, 0, 0, 0, 0, $blur_width, $blur_height, imagesx( $source ), imagesy( $source ) );
		for ( $i = 0; $i < 18; $i++ ) {
			imagefilter( $blur_image, IMG_FILTER_GAUSSIAN_BLUR );
		}
		imagefilter( $blur_image, IMG_FILTER_SMOOTH, 4 );
		imagecopyresampled( $target, $blur_image, 0, 0, 0, 0, $width, $height, $blur_width, $blur_height );
		imagedestroy( $blur_image );

		// Keep the finished background so carousel slides sharing an image skip the 18 blur passes.
		$cached = imagecreatetruecolor( $width, $height );
		if ( $cached ) {
			imagecopy( $cached, $target, 0, 0, 0, 0, $width, $height );
			$this->blur_cache[ $blur_key ] = $cached;
		}
	}

	/**
	 * Draw a configurable-to-transparent gradient overlay.
	 *
	 * @param resource $image     Image resource.
	 * @param int      $width     Canvas width.
	 * @param int      $height    Canvas height.
	 * @param string   $hex       Gradient color.
	 * @param int      $opacity   Maximum opacity percentage.
	 * @param string   $direction Gradient direction.
	 */
	private function draw_gradient( $image, int $width, int $height, string $hex, int $opacity, string $direction ): void {
		$rgb           = $this->hex_to_rgb( $hex );
		$start_opacity = min( 100, max( 0, $opacity ) ) / 100;

		if ( in_array( $direction, array( 'left_to_right', 'right_to_left', 'dark_center_light_edges_horizontal' ), true ) ) {
			for ( $x = 0; $x < $width; $x++ ) {
				$position  = $x / max( 1, $width - 1 );
				$intensity = $this->get_gradient_intensity( $position, $direction );
				$alpha     = (int) round( 127 - ( 127 * $start_opacity * $intensity ) );
				$color     = imagecolorallocatealpha( $image, $rgb['red'], $rgb['green'], $rgb['blue'], $alpha );
				imageline( $image, $x, 0, $x, $height, $color );
			}

			return;
		}

		for ( $y = 0; $y < $height; $y++ ) {
			$position  = $y / max( 1, $height - 1 );
			$intensity = $this->get_gradient_intensity( $position, $direction );
			$alpha     = (int) round( 127 - ( 127 * $start_opacity * $intensity ) );
			$color     = imagecolorallocatealpha( $image, $rgb['red'], $rgb['green'], $rgb['blue'], $alpha );
			imageline( $image, 0, $y, $width, $y, $color );
		}
	}

	/**
	 * Calculate the dark-overlay intensity at a gradient position.
	 *
	 * @param float  $position  Gradient position from 0.0 to 1.0.
	 * @param string $direction Gradient direction.
	 */
	private function get_gradient_intensity( float $position, string $direction ): float {
		$position = min( 1.0, max( 0.0, $position ) );

		switch ( $direction ) {
			case 'bottom_to_top':
			case 'right_to_left':
				return $position;

			case 'dark_center_light_edges_vertical':
			case 'dark_center_light_edges_horizontal':
				return 1.0 - min( 1.0, abs( $position - 0.5 ) * 2 );

			case 'top_to_bottom':
			case 'left_to_right':
			default:
				return 1.0 - $position;
		}
	}

	/**
	 * Draw a filled rectangle with optional antialiased rounded corners.
	 *
	 * @param resource $image  Image resource.
	 * @param int      $x1     Left coordinate.
	 * @param int      $y1     Top coordinate.
	 * @param int      $x2     Right coordinate.
	 * @param int      $y2     Bottom coordinate.
	 * @param int      $radius Corner radius.
	 * @param int      $color  Fill color.
	 */
	private function draw_rounded_filled_rectangle( $image, int $x1, int $y1, int $x2, int $y2, int $radius, int $color ): void {
		if ( $x2 <= $x1 || $y2 <= $y1 ) {
			return;
		}

		$radius = min( max( 0, $radius ), (int) floor( ( $x2 - $x1 ) / 2 ), (int) floor( ( $y2 - $y1 ) / 2 ) );
		if ( 0 === $radius ) {
			imagefilledrectangle( $image, $x1, $y1, $x2, $y2, $color );
			return;
		}

		$scale        = 4;
		$layer_width  = ( $x2 - $x1 + 1 ) * $scale;
		$layer_height = ( $y2 - $y1 + 1 ) * $scale;
		$layer        = imagecreatetruecolor( $layer_width, $layer_height );

		if ( ! $layer ) {
			imagefilledrectangle( $image, $x1, $y1, $x2, $y2, $color );
			return;
		}

		imagealphablending( $layer, false );
		imagesavealpha( $layer, true );
		$transparent = imagecolorallocatealpha( $layer, 0, 0, 0, 127 );
		imagefilledrectangle( $layer, 0, 0, $layer_width - 1, $layer_height - 1, $transparent );
		imagealphablending( $layer, true );
		if ( function_exists( 'imageantialias' ) ) {
			imageantialias( $layer, true );
		}

		$rgb         = imagecolorsforindex( $image, $color );
		$fill        = imagecolorallocatealpha( $layer, $rgb['red'], $rgb['green'], $rgb['blue'], $rgb['alpha'] ?? 0 );
		$scaled_r    = $radius * $scale;
		$scaled_w    = $layer_width - 1;
		$scaled_h    = $layer_height - 1;
		$diameter    = $scaled_r * 2;

		imagefilledrectangle( $layer, $scaled_r, 0, $scaled_w - $scaled_r, $scaled_h, $fill );
		imagefilledrectangle( $layer, 0, $scaled_r, $scaled_w, $scaled_h - $scaled_r, $fill );
		imagefilledellipse( $layer, $scaled_r, $scaled_r, $diameter, $diameter, $fill );
		imagefilledellipse( $layer, $scaled_w - $scaled_r, $scaled_r, $diameter, $diameter, $fill );
		imagefilledellipse( $layer, $scaled_w - $scaled_r, $scaled_h - $scaled_r, $diameter, $diameter, $fill );
		imagefilledellipse( $layer, $scaled_r, $scaled_h - $scaled_r, $diameter, $diameter, $fill );

		imagecopyresampled( $image, $layer, $x1, $y1, 0, 0, $x2 - $x1 + 1, $y2 - $y1 + 1, $layer_width, $layer_height );
		imagedestroy( $layer );
	}

	/**
	 * Draw a soft shadow behind a rounded rectangle.
	 *
	 * @param resource $image  Image resource.
	 * @param int      $x1     Left coordinate.
	 * @param int      $y1     Top coordinate.
	 * @param int      $x2     Right coordinate.
	 * @param int      $y2     Bottom coordinate.
	 * @param int      $radius Corner radius.
	 * @param int      $color  Shadow color with alpha.
	 * @param int      $offset Shadow offset.
	 * @param int      $blur   Shadow spread/blur radius.
	 */
	private function draw_shadowed_rounded_rectangle( $image, int $x1, int $y1, int $x2, int $y2, int $radius, int $color, int $offset, int $blur ): void {
		$shadow_layer = $this->create_transparent_layer_like( $image );
		if ( ! $shadow_layer ) {
			return;
		}

		$shadow_color = $this->copy_color_to_image( $shadow_layer, $image, $color );
		$this->draw_rounded_filled_rectangle( $shadow_layer, $x1 + $offset, $y1 + $offset, $x2 + $offset, $y2 + $offset, $radius, $shadow_color );
		$this->apply_shadow_blur( $shadow_layer, $blur );
		imagecopy( $image, $shadow_layer, 0, 0, 0, 0, imagesx( $image ), imagesy( $image ) );
		imagedestroy( $shadow_layer );
	}

	/**
	 * Create a transparent layer matching another image.
	 *
	 * @param resource $image Source image.
	 * @return resource|null
	 */
	private function create_transparent_layer_like( $image ) {
		$layer = imagecreatetruecolor( imagesx( $image ), imagesy( $image ) );
		if ( ! $layer ) {
			return null;
		}

		imagealphablending( $layer, false );
		imagesavealpha( $layer, true );
		$transparent = imagecolorallocatealpha( $layer, 0, 0, 0, 127 );
		imagefilledrectangle( $layer, 0, 0, imagesx( $layer ) - 1, imagesy( $layer ) - 1, $transparent );
		imagealphablending( $layer, true );

		return $layer;
	}

	/**
	 * Allocate a color on one image by copying the RGBA values from another.
	 *
	 * @param resource $target       Target image.
	 * @param resource $source       Source image.
	 * @param int      $source_color Source color index.
	 */
	private function copy_color_to_image( $target, $source, int $source_color ): int {
		$rgba = imagecolorsforindex( $source, $source_color );

		return imagecolorallocatealpha( $target, $rgba['red'], $rgba['green'], $rgba['blue'], $rgba['alpha'] ?? 0 );
	}

	/**
	 * Apply a multi-pass Gaussian blur to a shadow layer for smoother diffusion.
	 *
	 * @param resource $layer Shadow layer.
	 * @param int      $blur  Requested blur radius.
	 */
	private function apply_shadow_blur( $layer, int $blur ): void {
		if ( 0 >= $blur || ! defined( 'IMG_FILTER_GAUSSIAN_BLUR' ) ) {
			return;
		}

		$passes = max( 1, min( 12, (int) ceil( $blur / 6 ) ) );
		for ( $pass = 0; $pass < $passes; $pass++ ) {
			imagefilter( $layer, IMG_FILTER_GAUSSIAN_BLUR );
		}
	}

	/**
	 * Draw a rounded border with antialiasing and line style support.
	 *
	 * @param resource $image     Image resource.
	 * @param int      $x1        Left coordinate.
	 * @param int      $y1        Top coordinate.
	 * @param int      $x2        Right coordinate.
	 * @param int      $y2        Bottom coordinate.
	 * @param int      $radius    Corner radius.
	 * @param int      $thickness Border thickness.
	 * @param int      $color     Border color.
	 * @param string   $line_type Border line type.
	 */
	private function draw_rounded_border( $image, int $x1, int $y1, int $x2, int $y2, int $radius, int $thickness, int $color, string $line_type ): void {
		if ( 0 >= $thickness || $x2 <= $x1 || $y2 <= $y1 ) {
			return;
		}

		$canvas_width  = imagesx( $image );
		$canvas_height = imagesy( $image );
		$scale         = ( $canvas_width * $canvas_height > 1500000 ) ? 3 : 4;
		$border_layer  = imagecreatetruecolor( $canvas_width * $scale, $canvas_height * $scale );

		if ( ! $border_layer ) {
			return;
		}

		imagealphablending( $border_layer, false );
		imagesavealpha( $border_layer, true );
		$transparent = imagecolorallocatealpha( $border_layer, 0, 0, 0, 127 );
		imagefilledrectangle( $border_layer, 0, 0, ( $canvas_width * $scale ) - 1, ( $canvas_height * $scale ) - 1, $transparent );
		imagealphablending( $border_layer, true );
		if ( function_exists( 'imageantialias' ) ) {
			imageantialias( $border_layer, true );
		}

		$rgb          = imagecolorsforindex( $image, $color );
		$layer_color  = imagecolorallocatealpha( $border_layer, $rgb['red'], $rgb['green'], $rgb['blue'], $rgb['alpha'] ?? 0 );
		$points       = $this->get_rounded_rectangle_points( $x1 * $scale, $y1 * $scale, $x2 * $scale, $y2 * $scale, $radius * $scale );
		$line_type    = in_array( $line_type, array( 'solid', 'dashed', 'dotted' ), true ) ? $line_type : 'solid';
		$thick_scaled = max( 1, $thickness * $scale );

		if ( 'solid' === $line_type ) {
			imagesetthickness( $border_layer, $thick_scaled );
			$this->draw_polyline_segments( $border_layer, $points, $layer_color, 0, PHP_INT_MAX, $thick_scaled );
		} else {
			$dash_length = 'dotted' === $line_type ? $thick_scaled : max( $thick_scaled * 3, 24 * $scale );
			$gap_length  = 'dotted' === $line_type ? max( $thick_scaled * 2, 10 * $scale ) : max( $thick_scaled * 2, 14 * $scale );
			$this->draw_polyline_segments( $border_layer, $points, $layer_color, $dash_length, $gap_length, $thick_scaled );
		}

		imagecopyresampled( $image, $border_layer, 0, 0, 0, 0, $canvas_width, $canvas_height, $canvas_width * $scale, $canvas_height * $scale );
		imagedestroy( $border_layer );
	}

	/**
	 * Draw a soft shadow behind a rounded border.
	 *
	 * @param resource $image      Image resource.
	 * @param int      $x1         Left coordinate.
	 * @param int      $y1         Top coordinate.
	 * @param int      $x2         Right coordinate.
	 * @param int      $y2         Bottom coordinate.
	 * @param int      $radius     Corner radius.
	 * @param int      $thickness  Border thickness.
	 * @param int      $color      Shadow color with alpha.
	 * @param string   $line_type  Border line type.
	 * @param int      $offset     Shadow offset.
	 * @param int      $blur       Shadow spread/blur radius.
	 */
	private function draw_shadowed_rounded_border( $image, int $x1, int $y1, int $x2, int $y2, int $radius, int $thickness, int $color, string $line_type, int $offset, int $blur ): void {
		$shadow_layer = $this->create_transparent_layer_like( $image );
		if ( ! $shadow_layer ) {
			return;
		}

		$shadow_color = $this->copy_color_to_image( $shadow_layer, $image, $color );
		$this->draw_rounded_border( $shadow_layer, $x1 + $offset, $y1 + $offset, $x2 + $offset, $y2 + $offset, $radius, $thickness, $shadow_color, $line_type );
		$this->apply_shadow_blur( $shadow_layer, $blur );
		imagecopy( $image, $shadow_layer, 0, 0, 0, 0, imagesx( $image ), imagesy( $image ) );
		imagedestroy( $shadow_layer );
	}

	/**
	 * Get points along a rounded rectangle path.
	 *
	 * @return array<int,array{x:float,y:float}>
	 */
	private function get_rounded_rectangle_points( int $x1, int $y1, int $x2, int $y2, int $radius ): array {
		$radius = min( $radius, (int) floor( ( $x2 - $x1 ) / 2 ), (int) floor( ( $y2 - $y1 ) / 2 ) );
		$radius = max( 0, $radius );
		$points = array();

		if ( 0 === $radius ) {
			return array(
				array( 'x' => $x1, 'y' => $y1 ),
				array( 'x' => $x2, 'y' => $y1 ),
				array( 'x' => $x2, 'y' => $y2 ),
				array( 'x' => $x1, 'y' => $y2 ),
				array( 'x' => $x1, 'y' => $y1 ),
			);
		}

		$points[] = array( 'x' => $x1 + $radius, 'y' => $y1 );
		$points[] = array( 'x' => $x2 - $radius, 'y' => $y1 );
		$points   = array_merge( $points, $this->get_arc_points( $x2 - $radius, $y1 + $radius, $radius, 270, 360 ) );
		$points[] = array( 'x' => $x2, 'y' => $y2 - $radius );
		$points   = array_merge( $points, $this->get_arc_points( $x2 - $radius, $y2 - $radius, $radius, 0, 90 ) );
		$points[] = array( 'x' => $x1 + $radius, 'y' => $y2 );
		$points   = array_merge( $points, $this->get_arc_points( $x1 + $radius, $y2 - $radius, $radius, 90, 180 ) );
		$points[] = array( 'x' => $x1, 'y' => $y1 + $radius );
		$points   = array_merge( $points, $this->get_arc_points( $x1 + $radius, $y1 + $radius, $radius, 180, 270 ) );
		$points[] = array( 'x' => $x1 + $radius, 'y' => $y1 );

		return $points;
	}

	/**
	 * Get sampled points for an arc.
	 *
	 * @return array<int,array{x:float,y:float}>
	 */
	private function get_arc_points( int $center_x, int $center_y, int $radius, int $start_degrees, int $end_degrees ): array {
		$points = array();
		$steps  = max( 16, (int) ceil( $radius * abs( $end_degrees - $start_degrees ) / 180 ) );

		for ( $step = 1; $step <= $steps; $step++ ) {
			$degrees  = $start_degrees + ( ( $end_degrees - $start_degrees ) * ( $step / $steps ) );
			$radians  = deg2rad( $degrees );
			$points[] = array(
				'x' => $center_x + ( cos( $radians ) * $radius ),
				'y' => $center_y + ( sin( $radians ) * $radius ),
			);
		}

		return $points;
	}

	/**
	 * Draw solid, dashed, or dotted path segments through points.
	 *
	 * @param resource                       $image      Image resource.
	 * @param array<int,array{x:float,y:float}> $points     Path points.
	 * @param int                            $color      Line color.
	 * @param int                            $dash_len   Dash length, or 0 for solid.
	 * @param int                            $gap_len    Gap length.
	 * @param int                            $thickness  Line thickness.
	 */
	private function draw_polyline_segments( $image, array $points, int $color, int $dash_len, int $gap_len, int $thickness ): void {
		$draw_remaining = $dash_len;
		$gap_remaining  = $gap_len;
		$drawing        = true;
		$solid          = 0 >= $dash_len;

		imagesetthickness( $image, $thickness );

		for ( $i = 1, $count = count( $points ); $i < $count; $i++ ) {
			$from = $points[ $i - 1 ];
			$to   = $points[ $i ];
			$dx   = $to['x'] - $from['x'];
			$dy   = $to['y'] - $from['y'];
			$len  = sqrt( ( $dx * $dx ) + ( $dy * $dy ) );

			if ( 0.0 === $len ) {
				continue;
			}

			$pos = 0.0;
			while ( $pos < $len ) {
				$segment_remaining = $solid ? $len : ( $drawing ? $draw_remaining : $gap_remaining );
				$step              = min( $segment_remaining, $len - $pos );
				$start_ratio       = $pos / $len;
				$end_ratio         = ( $pos + $step ) / $len;
				$start_x           = $from['x'] + ( $dx * $start_ratio );
				$start_y           = $from['y'] + ( $dy * $start_ratio );
				$end_x             = $from['x'] + ( $dx * $end_ratio );
				$end_y             = $from['y'] + ( $dy * $end_ratio );

				if ( $solid || $drawing ) {
					imageline( $image, (int) round( $start_x ), (int) round( $start_y ), (int) round( $end_x ), (int) round( $end_y ), $color );
					imagefilledellipse( $image, (int) round( $start_x ), (int) round( $start_y ), $thickness, $thickness, $color );
					imagefilledellipse( $image, (int) round( $end_x ), (int) round( $end_y ), $thickness, $thickness, $color );
				}

				if ( $solid ) {
					break;
				}

				if ( $drawing ) {
					$draw_remaining -= $step;
					if ( 0 >= $draw_remaining ) {
						$drawing        = false;
						$gap_remaining  = $gap_len;
						$draw_remaining = $dash_len;
					}
				} else {
					$gap_remaining -= $step;
					if ( 0 >= $gap_remaining ) {
						$drawing        = true;
						$draw_remaining = $dash_len;
						$gap_remaining  = $gap_len;
					}
				}

				$pos += $step;
			}
		}
	}

	/**
	 * Draw the logo and site URL inside the generated graphic.
	 *
	 * @param resource      $image          Image resource.
	 * @param resource|null $logo           Logo resource.
	 * @param string        $font_path      Font path.
	 * @param array         $settings       Settings.
	 * @param int           $width          Canvas width.
	 * @param int           $height         Canvas height.
	 * @param int           $frame_left    Safe frame left coordinate.
	 * @param int           $frame_right   Safe frame right coordinate.
	 * @param int           $frame_bottom  Safe frame bottom coordinate.
	 * @param int           $inner_padding Content padding inside the border.
	 * @return int Reserved footer height in pixels.
	 */
	private function draw_logo_and_site_url( $image, $logo, string $font_path, array $settings, int $width, int $height, int $frame_left, int $frame_right, int $frame_bottom, int $inner_padding, bool $is_video = false ): int {
		$text_color       = $this->allocate_hex_color( $image, $settings['text_color'] );
		$font_size        = absint( $settings['url_font_size'] ) ?: max( 14, (int) round( $width * 0.018 ) );
		$content_left     = $frame_left + $inner_padding;
		$content_right    = $frame_right - $inner_padding;
		$content_width    = max( 1, $content_right - $content_left );
		$logo_max_height  = $logo ? max( 28, (int) round( $height * 0.055 ) ) : 0;
		$text_height      = $this->get_text_height( $font_path, $font_size );
		$footer_height    = max( $logo_max_height, $text_height ) + max( 18, (int) round( $height * 0.012 ) );
		$footer_center_y  = $frame_bottom - $inner_padding - (int) round( $footer_height / 2 );
		$baseline_y       = $footer_center_y + (int) round( $text_height / 2 );
		$url              = trim( (string) ( $settings['custom_site_url_text'] ?? '' ) );
		if ( '' === $url ) {
			$url = preg_replace( '#^https?://#i', '', home_url( '/' ) );
			$url = rtrim( (string) $url, '/' );
			$url = '' === $url ? wp_parse_url( home_url( '/' ), PHP_URL_HOST ) : $url;
		}
		$font_size        = $this->shrink_to_width( (string) $url, $font_path, $font_size, $content_width );
		$url              = $this->fit_text_to_width( (string) $url, $font_path, $font_size, $content_width );
		$url_width        = $this->measure_text_box( $url, $font_path, $font_size )['width'];
		$url_x            = max( $content_left, $content_right - $url_width );

		$this->clear_border_behind_label( $image, $url_x - 10, $baseline_y - $text_height - 8, $url_x + $url_width + 10, $baseline_y + 8, $settings );
		$this->draw_text( $image, $url, $url_x, $baseline_y, $font_size, $text_color, $font_path );

		if ( $is_video ) {
			$icon_size = max( 36, (int) round( min( $width, $height ) * 0.06 ) );
			$icon_gap  = max( 10, (int) round( $icon_size * 0.25 ) );
			$icon_cx   = $url_x + (int) round( $url_width / 2 );
			$icon_cy   = $baseline_y - $text_height - 8 - $icon_gap - (int) round( $icon_size / 2 );
			$icon_cx   = max( $content_left + (int) round( $icon_size / 2 ), min( $content_right - (int) round( $icon_size / 2 ), $icon_cx ) );
			$this->draw_play_icon( $image, $icon_cx, $icon_cy, $icon_size, $text_color );
			$footer_height += $icon_size + $icon_gap;
		}

		if ( ! $logo ) {
			return $footer_height;
		}

		$logo_width     = imagesx( $logo );
		$logo_height    = imagesy( $logo );
		$scaled_width   = (int) round( $logo_width * ( $logo_max_height / max( 1, $logo_height ) ) );
		$max_logo_width = max( 1, $content_width - $url_width - $inner_padding );
		if ( $scaled_width > $max_logo_width ) {
			$logo_max_height = max( 1, (int) round( $logo_max_height * ( $max_logo_width / $scaled_width ) ) );
			$scaled_width    = $max_logo_width;
		}

		$logo_x = $content_left;
		$logo_y = $footer_center_y - (int) round( $logo_max_height / 2 );

		$this->clear_border_behind_label( $image, $logo_x - 10, $logo_y - 10, $logo_x + $scaled_width + 10, $logo_y + $logo_max_height + 10, $settings );
		imagecopyresampled( $image, $logo, $logo_x, $logo_y, 0, 0, $scaled_width, $logo_max_height, $logo_width, $logo_height );

		return $footer_height;
	}

	/**
	 * Whether the post asks for its author on the graphics.
	 *
	 * @param int $post_id Post ID.
	 */
	private function shows_author( int $post_id ): bool {
		return $this->sanitize_boolean_meta( get_post_meta( $post_id, self::SHOW_AUTHOR_META, true ) );
	}

	/**
	 * Store the per-post author choice.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $value   Raw value.
	 */
	private function update_show_author( int $post_id, $value ): void {
		if ( $this->sanitize_boolean_meta( $value ) ) {
			update_post_meta( $post_id, self::SHOW_AUTHOR_META, '1' );
			return;
		}

		delete_post_meta( $post_id, self::SHOW_AUTHOR_META );
	}

	/**
	 * Authors of a post, aware of Molongui Authorship and Co-Authors Plus.
	 *
	 * @param WP_Post $post Post.
	 * @return array<int, array{name: string, attachment_id: int, user: int|string}>
	 */
	private function get_post_authors( WP_Post $post ): array {
		$authors = array();

		if ( class_exists( '\Molongui\Authorship\Post' ) && class_exists( '\Molongui\Authorship\Author' ) ) {
			try {
				$references = \Molongui\Authorship\Post::get_authors( (int) $post->ID );
				foreach ( $references ? $references : array() as $reference ) {
					$profile  = new \Molongui\Authorship\Author( $reference->id, $reference->type );
					$is_guest = 'guest' === $reference->type;

					$authors[] = array(
						'name'          => (string) $profile->get_display_name(),
						'attachment_id' => (int) ( $is_guest ? get_post_thumbnail_id( $reference->id ) : get_user_meta( $reference->id, 'molongui_author_image_id', true ) ),
						'user'          => $is_guest ? (string) $profile->get_email() : (int) $reference->id,
					);
				}
			} catch ( \Throwable $error ) {
				$authors = array();
			}
		}

		if ( ! $authors && function_exists( 'get_coauthors' ) ) {
			foreach ( get_coauthors( $post->ID ) as $coauthor ) {
				$is_guest  = isset( $coauthor->type ) && 'guest-author' === $coauthor->type;
				$authors[] = array(
					'name'          => (string) $coauthor->display_name,
					'attachment_id' => $is_guest ? (int) get_post_thumbnail_id( $coauthor->ID ) : 0,
					'user'          => $is_guest ? (string) $coauthor->user_email : (int) $coauthor->ID,
				);
			}
		}

		if ( ! $authors && $post->post_author ) {
			$authors[] = array(
				'name'          => (string) get_the_author_meta( 'display_name', (int) $post->post_author ),
				'attachment_id' => 0,
				'user'          => (int) $post->post_author,
			);
		}

		foreach ( $authors as &$author ) {
			$author['name'] = $this->decode_text_for_image( trim( $author['name'] ) );
		}
		unset( $author );

		$authors = array_values(
			array_filter(
				$authors,
				static function ( array $author ): bool {
					return '' !== $author['name'];
				}
			)
		);

		/**
		 * Filters the authors shown on generated graphics.
		 *
		 * @param array<int, array{name: string, attachment_id: int, user: int|string}> $authors Authors; `user` is a user ID or an email.
		 * @param WP_Post                                                               $post    Post.
		 */
		return (array) apply_filters( 'wpspg_post_authors', $authors, $post );
	}

	/**
	 * Join author names for one line.
	 *
	 * @param string[] $names Names.
	 */
	private function join_author_names( array $names ): string {
		$names = array_values( $names );
		if ( count( $names ) < 2 ) {
			return (string) ( $names[0] ?? '' );
		}

		$last = array_pop( $names );

		/* translators: 1: comma separated author names, 2: last author name */
		return sprintf( __( '%1$s and %2$s', 'wp-social-post-graphics' ), implode( ', ', $names ), $last );
	}

	/**
	 * Remote avatar URL for an author without a picture in the media library.
	 *
	 * @param int|string $user User ID or email.
	 */
	private function get_author_avatar_url( $user ): string {
		if ( ! $user || ! get_option( 'show_avatars' ) ) {
			return '';
		}

		$data = get_avatar_data(
			$user,
			array(
				'size'    => 256,
				'default' => '404',
			)
		);

		return (string) ( $data['url'] ?? '' );
	}

	/**
	 * Load an author's picture: media library first, then a local or remote avatar.
	 *
	 * @param array{name: string, attachment_id: int, user: int|string} $author Author.
	 * @return resource|\GdImage|null
	 */
	private function load_author_image( array $author ) {
		if ( $author['attachment_id'] ) {
			$path  = (string) get_attached_file( $author['attachment_id'] );
			$image = $this->is_readable_image_path( $path ) ? $this->create_image_from_file( $path ) : null;
			if ( $image ) {
				return $image;
			}
		}

		$url = $this->get_author_avatar_url( $author['user'] );
		if ( '' === $url ) {
			return null;
		}

		// Avatars stored by a plugin in uploads are read from disk; password-protected sites cannot fetch their own files.
		$uploads = wp_get_upload_dir();
		$base    = (string) preg_replace( '#^https?:#i', '', (string) $uploads['baseurl'] );
		$target  = (string) preg_replace( '#^https?:#i', '', strtok( $url, '?' ) );
		if ( '' !== $base && 0 === strpos( $target, $base . '/' ) && false === strpos( $target, '..' ) ) {
			$path  = $uploads['basedir'] . rawurldecode( substr( $target, strlen( $base ) ) );
			$image = $this->is_readable_image_path( $path ) ? $this->create_image_from_file( $path ) : null;

			return $image ? $image : null;
		}

		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 5,
				'limit_response_size' => 2 * 1024 * 1024,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = wp_remote_retrieve_body( $response );
		$size = '' !== $body && function_exists( 'getimagesizefromstring' ) ? @getimagesizefromstring( $body ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $size || $size[0] > 2048 || $size[1] > 2048 ) {
			return null;
		}

		$image = @imagecreatefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return $image ? $image : null;
	}

	/**
	 * Picture URLs for the editor preview; empty string means initials.
	 *
	 * @param WP_Post $post Post.
	 * @return string[]
	 */
	private function get_author_preview_avatars( WP_Post $post ): array {
		$urls = array();
		foreach ( array_slice( $this->get_post_authors( $post ), 0, 3 ) as $author ) {
			$url    = $author['attachment_id'] ? (string) wp_get_attachment_image_url( $author['attachment_id'], 'thumbnail' ) : '';
			$urls[] = $url ? $url : $this->get_author_avatar_url( $author['user'] );
		}

		return $urls;
	}

	/**
	 * Draw the author row: small round avatar(s) followed by the display name(s).
	 *
	 * Safe to call from any layout: draws nothing and returns 0 when the post does not ask for it.
	 *
	 * @param resource|\GdImage $image     Target image.
	 * @param WP_Post           $post      Post.
	 * @param int               $x         Row left.
	 * @param int               $y         Row top.
	 * @param int               $max_width Available width.
	 * @param int               $height    Row height, also the avatar diameter.
	 * @param string            $font_path Font file, or empty for the built-in font.
	 * @param int               $color     Text color.
	 * @return int Width drawn.
	 */
	private function draw_author_byline( $image, WP_Post $post, int $x, int $y, int $max_width, int $height, string $font_path, int $color, bool $shadow_allowed = true ): int {
		if ( ! $this->shows_author( $post->ID ) ) {
			return 0;
		}

		if ( ! isset( $this->byline_cache[ $post->ID ] ) ) {
			$this->byline_cache[ $post->ID ] = array();
			foreach ( $this->get_post_authors( $post ) as $index => $author ) {
				$this->byline_cache[ $post->ID ][] = array(
					'name'  => $author['name'],
					'image' => $index < 3 ? $this->load_author_image( $author ) : null,
				);
			}
		}

		$authors = $this->byline_cache[ $post->ID ];
		if ( ! $authors ) {
			return 0;
		}

		$shown   = array_slice( $authors, 0, 3 );
		$step    = (int) round( $height * 0.72 );
		$avatars = $height + $step * ( count( $shown ) - 1 );

		// Drawn right to left so the first author sits on top.
		foreach ( array_reverse( $shown, true ) as $index => $author ) {
			$this->draw_round_avatar( $image, $author, $x + $step * $index, $y, $height, $font_path );
		}

		$gap        = (int) round( $height * 0.27 );
		$text_width = max( 1, $max_width - $avatars - $gap );
		$text       = $this->join_author_names( wp_list_pluck( $authors, 'name' ) );
		$font_size  = max( 12, (int) round( $height * 0.4 ) );
		$min_size   = max( 10, (int) round( $font_size * 0.75 ) );
		while ( $font_size > $min_size && $this->measure_text_box( $text, $font_path, $font_size )['width'] > $text_width ) {
			--$font_size;
		}
		$text     = $this->fit_text_to_width( $text, $font_path, $font_size, $text_width );
		$text_x   = $x + $avatars + $gap;
		$baseline = $y + (int) round( ( $height + $this->get_text_height( $font_path, $font_size ) ) / 2 );
		$settings = $this->get_settings();

		if ( $shadow_allowed && ! empty( $settings['title_shadow_enabled'] ) ) {
			$shadow = $this->allocate_hex_color_alpha( $image, $settings['title_shadow_color'], $this->opacity_to_gd_alpha( absint( $settings['title_shadow_opacity'] ) ) );
			$this->draw_text_shadow( $image, $text, $text_x, $baseline, $font_size, $shadow, $font_path, absint( $settings['title_shadow_offset'] ), absint( $settings['title_shadow_blur'] ) );
		}
		$this->draw_text( $image, $text, $text_x, $baseline, $font_size, $color, $font_path );

		return $avatars + $gap + $this->measure_text_box( $text, $font_path, $font_size )['width'];
	}

	/**
	 * Draw one antialiased round avatar with a thin white ring; initials when there is no picture.
	 *
	 * @param resource|\GdImage                                $image     Target image.
	 * @param array{name: string, image: resource|\GdImage|null} $author    Author.
	 * @param int                                              $x         Left.
	 * @param int                                              $y         Top.
	 * @param int                                              $size      Diameter.
	 * @param string                                           $font_path Font for the initial.
	 */
	private function draw_round_avatar( $image, array $author, int $x, int $y, int $size, string $font_path ): void {
		$square = imagecreatetruecolor( $size, $size );
		if ( ! $square ) {
			return;
		}

		if ( $author['image'] ) {
			imagefill( $square, 0, 0, imagecolorallocate( $square, 255, 255, 255 ) );
			$this->copy_fit_width_cropped_image( $square, $author['image'], $size, $size );
		} else {
			$settings = $this->get_settings();
			imagefill( $square, 0, 0, $this->allocate_hex_color( $square, $settings['panel_color'] ) );
			$initial  = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $author['name'], 0, 1 ) ) : strtoupper( substr( $author['name'], 0, 1 ) );
			$font     = max( 10, (int) round( $size * 0.42 ) );
			$box      = $this->measure_text_box( $initial, $font_path, $font );
			$this->draw_text( $square, $initial, (int) round( ( $size - $box['width'] ) / 2 ), (int) round( ( $size + $this->get_text_height( $font_path, $font ) ) / 2 ), $font, imagecolorallocate( $square, 255, 255, 255 ), $font_path );
		}

		$radius = $size / 2;
		$ring   = max( 2.0, $size * 0.04 );
		imagealphablending( $image, true );
		for ( $py = 0; $py < $size; $py++ ) {
			for ( $px = 0; $px < $size; $px++ ) {
				$distance = sqrt( ( $px + 0.5 - $radius ) ** 2 + ( $py + 0.5 - $radius ) ** 2 );
				$coverage = min( 1.0, max( 0.0, $radius - $distance + 0.5 ) );
				if ( $coverage <= 0 ) {
					continue;
				}

				$rgb   = imagecolorat( $square, $px, $py );
				$white = min( 1.0, max( 0.0, $distance - ( $radius - $ring ) + 0.5 ) );
				$red   = (int) round( ( ( $rgb >> 16 ) & 0xFF ) * ( 1 - $white ) + 255 * $white );
				$green = (int) round( ( ( $rgb >> 8 ) & 0xFF ) * ( 1 - $white ) + 255 * $white );
				$blue  = (int) round( ( $rgb & 0xFF ) * ( 1 - $white ) + 255 * $white );
				imagesetpixel( $image, $x + $px, $y + $py, imagecolorallocatealpha( $image, $red, $green, $blue, (int) round( 127 * ( 1 - $coverage ) ) ) );
			}
		}
		imagedestroy( $square );
	}

	/**
	 * Draw the bundled play icon PNG (white, transparent) tinted to the icon color.
	 *
	 * @param resource $image Image resource.
	 * @param int      $cx    Center X.
	 * @param int      $cy    Center Y.
	 * @param int      $size  Diameter.
	 * @param int      $color Icon color.
	 * @return bool Whether the bundled icon was drawn.
	 */
	private function draw_play_icon_from_file( $image, int $cx, int $cy, int $size, int $color ): bool {
		$path = WPSPG_PATH . 'assets/images/play-icon.png';

		if ( ! is_readable( $path ) || ! function_exists( 'imagecreatefrompng' ) || ! function_exists( 'imagefilter' ) ) {
			return false;
		}

		$icon = @imagecreatefrompng( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $icon ) {
			return false;
		}

		imagealphablending( $icon, false );
		imagesavealpha( $icon, true );

		// The source is white, so adding (target - 255) per channel recolors it and keeps alpha.
		$rgb = imagecolorsforindex( $image, $color );
		imagefilter( $icon, IMG_FILTER_COLORIZE, $rgb['red'] - 255, $rgb['green'] - 255, $rgb['blue'] - 255, 0 );

		imagealphablending( $image, true );
		imagecopyresampled( $image, $icon, $cx - (int) floor( $size / 2 ), $cy - (int) floor( $size / 2 ), 0, 0, $size, $size, imagesx( $icon ), imagesy( $icon ) );
		imagedestroy( $icon );

		return true;
	}

	/**
	 * Draw a circular play icon.
	 *
	 * @param resource $image Image resource.
	 * @param int      $cx    Center X.
	 * @param int      $cy    Center Y.
	 * @param int      $size  Diameter.
	 * @param int      $color Icon color.
	 */
	private function draw_play_icon( $image, int $cx, int $cy, int $size, int $color ): void {
		if ( $this->draw_play_icon_from_file( $image, $cx, $cy, $size, $color ) ) {
			return;
		}

		$scale     = 4;
		$thickness = max( 2, (int) round( $size * 0.06 ) );
		$pad       = 2;
		$box       = $size + ( $pad * 2 );
		$left      = $cx - (int) floor( $box / 2 );
		$top       = $cy - (int) floor( $box / 2 );
		$layer     = imagecreatetruecolor( $box * $scale, $box * $scale );

		if ( ! $layer ) {
			return;
		}

		// Draw on a supersampled transparent layer, then downscale for smooth edges.
		imagealphablending( $layer, false );
		imagesavealpha( $layer, true );
		$transparent = imagecolorallocatealpha( $layer, 0, 0, 0, 127 );
		imagefilledrectangle( $layer, 0, 0, ( $box * $scale ) - 1, ( $box * $scale ) - 1, $transparent );

		$rgb  = imagecolorsforindex( $image, $color );
		$fill = imagecolorallocatealpha( $layer, $rgb['red'], $rgb['green'], $rgb['blue'], $rgb['alpha'] ?? 0 );
		$mid  = (int) round( ( $box * $scale ) / 2 );

		// Ring: filled outer disc with a transparent inner disc cut out.
		$outer = $size * $scale;
		$inner = max( 1, ( $size - ( $thickness * 2 ) ) * $scale );
		imagefilledellipse( $layer, $mid, $mid, $outer, $outer, $fill );
		imagefilledellipse( $layer, $mid, $mid, $inner, $inner, $transparent );

		// Triangle.
		$h = $size * 0.28 * $scale;
		$w = $size * 0.25 * $scale;
		imagealphablending( $layer, true );
		if ( function_exists( 'imageantialias' ) ) {
			imageantialias( $layer, true );
		}
		imagefilledpolygon(
			$layer,
			array(
				(int) round( $mid - $w * 0.5 ), (int) round( $mid - $h ),
				(int) round( $mid - $w * 0.5 ), (int) round( $mid + $h ),
				(int) round( $mid + $w * 1.1 ), $mid,
			),
			3,
			$fill
		);

		imagecopyresampled( $image, $layer, $left, $top, 0, 0, $box, $box, $box * $scale, $box * $scale );
		imagedestroy( $layer );
	}

	/**
	 * Whether a post is a video post.
	 *
	 * @param WP_Post $post Post object.
	 */
	private function is_video_post( WP_Post $post ): bool {
		$is_video = 'video' === get_post_format( $post ) || has_block( 'core/video', $post ) || has_block( 'core-embed/youtube', $post ) || has_block( 'core-embed/vimeo', $post );

		if ( ! $is_video && has_block( 'core/embed', $post ) ) {
			$is_video = (bool) preg_match( '#<!-- wp:(?:core/)?embed[^>]*"providerNameSlug":"(?:youtube|vimeo|dailymotion|videopress|tiktok)"#', $post->post_content );
		}

		if ( ! $is_video ) {
			$content  = (string) $post->post_content;
			$is_video = (bool) preg_match(
				'#<video\b|<iframe[^>]+(?:youtube|youtu\.be|vimeo|dailymotion|facebook\.com/plugins/video|player\.)|\[(?:video|youtube|vimeo)\b|(?:youtube\.com/(?:watch|embed|shorts|live)|youtu\.be/|vimeo\.com/\d|dailymotion\.com/video|facebook\.com/[^\s"\'<]*/videos/|fb\.watch/)#i',
				$content
			);
		}

		if ( ! $is_video ) {
			$video_types = (array) apply_filters( 'wpspg_video_post_types', array( 'video', 'videos' ), $post );
			$is_video    = in_array( $post->post_type, $video_types, true ) || has_term( array( 'video', 'videos', 'βίντεο', 'βιντεο' ), array( 'category', 'post_tag' ), $post );
		}

		/**
		 * Filters whether the post is treated as a video post.
		 *
		 * @param bool    $is_video Detected state.
		 * @param WP_Post $post     Post object.
		 */
		return (bool) apply_filters( 'wpspg_is_video_post', $is_video, $post );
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
	private function clear_border_behind_label( $image, int $x1, int $y1, int $x2, int $y2, array $settings ): void {
		$alpha = $this->opacity_to_gd_alpha( absint( $settings['url_background_opacity'] ?? 41 ) );
		$color = $this->allocate_hex_color_alpha( $image, $settings['url_background_color'] ?? '#000000', $alpha );
		$this->draw_rounded_filled_rectangle( $image, $x1, $y1, $x2, $y2, absint( $settings['url_background_radius'] ?? 0 ), $color );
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
			update_attached_file( $existing, $file_path );
			$this->refresh_attachment_metadata( $existing, $file_path );
			update_post_meta( $existing, self::DIMENSION_META, $dimension_key );
			return $existing;
		}

		$attachment_id = wp_insert_attachment(
			array(
				'guid'           => trailingslashit( $uploads['baseurl'] ) . 'wp-social-post-graphics/' . $post_id . '/' . $filename,
				'post_mime_type' => $filetype['type'] ?: 'image/jpeg',
				'post_title'     => sanitize_text_field( get_the_title( $post_id ) . ' - ' . $this->get_generated_dimension_label( $dimension_key ) ),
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

		$this->refresh_attachment_metadata( $attachment_id, $file_path );
		update_post_meta( $attachment_id, self::GENERATED_FOR_META, $post_id );
		update_post_meta( $attachment_id, self::DIMENSION_META, $dimension_key );

		return absint( $attachment_id );
	}

	/**
	 * Get a readable label for a generated dimension or carousel slide.
	 */
	private function get_generated_dimension_label( string $dimension_key ): string {
		$base_key = preg_replace( '/-carousel-[0-9]+$/', '', $dimension_key );
		$label    = isset( self::DIMENSIONS[ $base_key ] ) ? self::DIMENSIONS[ $base_key ]['label'] : $dimension_key;

		if ( preg_match( '/-carousel-([0-9]+)$/', $dimension_key, $matches ) ) {
			$label .= ' - ' . sprintf( __( 'Carousel slide %d', 'wp-social-post-graphics' ), absint( $matches[1] ) );
		}

		return (string) $label;
	}

	/**
	 * Save the category badge text override from the classic editor.
	 *
	 * @param int $post_id Post ID.
	 */
	public function save_article_badge_options( int $post_id ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! isset( $_POST['wpspg_category_badge_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wpspg_category_badge_nonce'] ) ), 'wpspg_category_badge_' . $post_id ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$this->update_category_badge_override( $post_id, wp_unslash( $_POST['wpspg_category_badge_text'] ?? '' ) );
		if ( isset( $_POST['wpspg_show_author_submitted'] ) ) {
			$this->update_show_author( $post_id, wp_unslash( $_POST['wpspg_show_author'] ?? '' ) );
		}
		if ( isset( $_POST['wpspg_dimensions_submitted'] ) ) {
			$this->update_post_dimensions( $post_id, wp_unslash( $_POST['wpspg_dimensions'] ?? array() ) );
		}
		if ( isset( $_POST['wpspg_layout_submitted'] ) ) {
			$this->update_post_layout( $post_id, wp_unslash( $_POST['wpspg_layout'] ?? '' ), wp_unslash( $_POST['wpspg_split_direction'] ?? '' ) );
		}
	}

	/**
	 * Render the category badge override field.
	 *
	 * @param int $post_id Post ID.
	 */
	private function render_category_badge_override_field( int $post_id ): void {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$badge_sources = $this->get_badge_source_values( $post_id );
		$dimensions     = $this->get_post_dimensions( $post_id );

		?>
		<div class="wpspg-category-badge-field">
			<?php wp_nonce_field( 'wpspg_category_badge_' . $post_id, 'wpspg_category_badge_nonce' ); ?>
			<label for="wpspg_category_badge_text"><?php esc_html_e( 'Badge text', 'wp-social-post-graphics' ); ?></label>
			<input type="text" id="wpspg_category_badge_text" name="wpspg_category_badge_text" value="<?php echo esc_attr( $this->get_category_badge_override( $post_id ) ); ?>" maxlength="120" class="widefat wpspg-category-badge-input" />
			<div class="wpspg-badge-source-options">
				<?php foreach ( $badge_sources as $source_key => $source ) : ?>
					<label><input type="checkbox" class="wpspg-badge-source-checkbox" value="<?php echo esc_attr( $source['value'] ); ?>" data-wpspg-source="<?php echo esc_attr( $source_key ); ?>" /> <?php echo esc_html( $source['label'] ); ?></label>
				<?php endforeach; ?>
			</div>
			<p class="description"><?php esc_html_e( 'Required one-line subtitle or description for the badge. Use the checkboxes to fill it from post metadata, then edit as needed.', 'wp-social-post-graphics' ); ?></p>
			<p class="wpspg-author-option">
				<input type="hidden" name="wpspg_show_author_submitted" value="1" />
				<label><input type="checkbox" id="wpspg_show_author" name="wpspg_show_author" value="1" <?php checked( $this->shows_author( $post_id ) ); ?> /> <?php esc_html_e( 'Show author (avatar and name)', 'wp-social-post-graphics' ); ?></label>
			</p>
			<div class="wpspg-layout-options">
				<p><strong><?php esc_html_e( 'Layout', 'wp-social-post-graphics' ); ?></strong></p>
				<input type="hidden" name="wpspg_layout_submitted" value="1" />
				<select id="wpspg_layout" name="wpspg_layout" class="widefat">
					<?php foreach ( $this->get_layout_options_for_editor() as $option ) : ?>
						<option value="<?php echo esc_attr( $option['key'] ); ?>" <?php selected( $this->sanitize_layout_meta( get_post_meta( $post_id, self::LAYOUT_META, true ) ), $option['key'] ); ?>><?php echo esc_html( $option['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="wpspg-split-direction-field"><label for="wpspg_split_direction_post"><?php esc_html_e( 'Panel direction', 'wp-social-post-graphics' ); ?></label>
				<select id="wpspg_split_direction_post" name="wpspg_split_direction" class="widefat">
					<?php foreach ( $this->get_split_direction_options_for_editor() as $option ) : ?>
						<option value="<?php echo esc_attr( $option['key'] ); ?>" <?php selected( $this->sanitize_split_direction_meta( get_post_meta( $post_id, self::SPLIT_DIRECTION_META, true ) ), $option['key'] ); ?>><?php echo esc_html( $option['label'] ); ?></option>
					<?php endforeach; ?>
				</select></p>
			</div>
			<div class="wpspg-dimension-options">
				<p><strong><?php esc_html_e( 'Graphics to generate', 'wp-social-post-graphics' ); ?></strong></p>
				<input type="hidden" name="wpspg_dimensions_submitted" value="1" />
				<?php foreach ( self::DIMENSIONS as $key => $dimension ) : ?>
					<label><input type="checkbox" name="wpspg_dimensions[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $dimensions, true ) ); ?> /> <?php echo esc_html( $dimension['label'] . ' (' . $dimension['width'] . ' × ' . $dimension['height'] . ')' ); ?></label>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Get admin preview markup for the selected logo.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function get_logo_preview_markup( int $attachment_id ): string {
		if ( ! $attachment_id ) {
			return '<span>' . esc_html__( 'No logo selected.', 'wp-social-post-graphics' ) . '</span>';
		}

		$image = wp_get_attachment_image( $attachment_id, 'medium', false, array( 'class' => 'wpspg-logo-preview-image' ) );

		return $image ?: '<span>' . esc_html__( 'Selected logo could not be previewed.', 'wp-social-post-graphics' ) . '</span>';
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
			add_query_arg(
				array(
					'action'  => 'wpspg_generate',
					'post_id' => absint( $post_id ),
				),
				admin_url( 'admin-post.php' )
			),
			'wpspg_generate_' . $post_id
		);
	}

	/**
	 * Get the filtered Media Library URL for a post's generated graphics.
	 *
	 * @param int $post_id Source post ID.
	 */
	private function get_media_library_url( int $post_id ): string {
		return add_query_arg(
			array(
				'wpspg_post' => absint( $post_id ),
				'mode'       => 'list',
			),
			admin_url( 'upload.php' )
		);
	}

	/**
	 * Regenerate attachment metadata after writing a generated image file.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $file_path     Image file path.
	 */
	private function refresh_attachment_metadata( int $attachment_id, string $file_path ): void {
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$limit_sizes = static function ( $sizes ) {
			$allowed = (array) apply_filters( 'wpspg_generated_image_sizes', array( 'thumbnail', 'medium' ) );

			return array_intersect_key( (array) $sizes, array_flip( $allowed ) );
		};

		// Generated graphics are final artwork; skip the site's other thumbnail sizes.
		add_filter( 'intermediate_image_sizes_advanced', $limit_sizes, PHP_INT_MAX );
		$metadata = wp_generate_attachment_metadata( $attachment_id, $file_path );
		remove_filter( 'intermediate_image_sizes_advanced', $limit_sizes, PHP_INT_MAX );

		if ( is_array( $metadata ) ) {
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}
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
				'errors' => array_map( 'sanitize_text_field', array_merge( $result['errors'] ?? array(), $result['warnings'] ?? array() ) ),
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
				'no_found_rows'  => true,
				'meta_key'       => self::GENERATED_FOR_META,
				'meta_value'     => $post_id,
			)
		);

		return array_map( 'absint', $query->posts );
	}

	/**
	 * Cheap check for whether a post has any generated graphics.
	 *
	 * @param int $post_id Source post ID.
	 */
	private function has_generated_attachments( int $post_id ): bool {
		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => self::GENERATED_FOR_META,
				'meta_value'     => $post_id,
			)
		);

		return ! empty( $query->posts );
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
				'no_found_rows'  => true,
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
	 * Get the badge label exactly as typed (no case conversion).
	 *
	 * @param WP_Post $post Source post.
	 */
	private function get_post_meta_label( WP_Post $post ): string {
		$label = $this->get_category_badge_override( $post->ID );

		return $this->decode_text_for_image( $label );
	}

	/**
	 * Make sure a post has badge text, falling back to its category (or post type).
	 *
	 * @param int $post_id Post ID.
	 * @return bool Whether badge text is available.
	 */
	private function ensure_badge_text( int $post_id ): bool {
		if ( '' !== $this->get_category_badge_override( $post_id ) ) {
			return true;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		$this->update_category_badge_override( $post_id, $this->get_default_category_badge_text( $post ) );

		return '' !== $this->get_category_badge_override( $post_id );
	}

	/**
	 * Get the default category badge text for a post.
	 *
	 * @param WP_Post $post Source post.
	 */
	private function get_default_category_badge_text( WP_Post $post ): string {
		$categories = get_the_category( $post->ID );

		return $categories ? wp_specialchars_decode( $categories[0]->name, ENT_QUOTES ) : get_post_type( $post );
	}

	/**
	 * Load the configured plugin logo image when available.
	 *
	 * @param int $configured_logo_id Attachment ID selected in plugin settings.
	 * @return resource|null
	 */
	private function get_logo_image( int $configured_logo_id = 0 ) {
		if ( ! $configured_logo_id ) {
			return null;
		}

		$logo_path = get_attached_file( $configured_logo_id );

		if ( ! $this->is_readable_image_path( $logo_path ) ) {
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
		if ( ! $this->is_readable_image_path( $path ) ) {
			return null;
		}

		$info = getimagesize( $path );
		if ( ! $info ) {
			return null;
		}

		/**
		 * Filters the maximum number of source-image pixels decoded by GD.
		 *
		 * @param int $max_pixels Maximum pixels. Zero disables the check.
		 */
		$max_pixels = (int) apply_filters( 'wpspg_max_source_image_pixels', 40000000 );
		if ( $max_pixels > 0 && (int) $info[0] * (int) $info[1] > $max_pixels ) {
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
			case 'image/webp':
				return function_exists( 'imagecreatefromwebp' ) ? imagecreatefromwebp( $path ) : null;
			case 'image/avif':
				return function_exists( 'imagecreatefromavif' ) ? imagecreatefromavif( $path ) : null;
			default:
				return null;
		}
	}

	/**
	 * Validate that a path points to a local, readable image file supported by GD.
	 *
	 * @param mixed $path Potential image path.
	 */
	private function is_readable_image_path( $path ): bool {
		if ( ! is_string( $path ) || '' === $path ) {
			return false;
		}

		$real_path = realpath( $path );
		if ( ! $real_path || ! is_file( $real_path ) || ! is_readable( $real_path ) ) {
			return false;
		}

		$filetype = wp_check_filetype( $real_path );

		return in_array( $filetype['type'], $this->get_supported_source_mime_types(), true );
	}

	/**
	 * Get source image MIME types this server can load through GD.
	 *
	 * @return string[]
	 */
	private function get_supported_source_mime_types(): array {
		$mime_types = array( 'image/jpeg', 'image/png', 'image/gif' );

		if ( function_exists( 'imagecreatefromwebp' ) ) {
			$mime_types[] = 'image/webp';
		}

		if ( function_exists( 'imagecreatefromavif' ) ) {
			$mime_types[] = 'image/avif';
		}

		return $mime_types;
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
		$words = is_array( $words ) ? array_filter( $words, 'strlen' ) : array();
		$lines = array();
		$line  = '';

		foreach ( $words as $word ) {
			$candidate = trim( $line . ' ' . $word );
			if ( '' === $line || $this->measure_text_box( $candidate, $font_path, $font_size )['width'] <= $max_width ) {
				$line = $candidate;
				continue;
			}

			$lines[] = $this->fit_text_to_width( $line, $font_path, $font_size, $max_width );
			$line    = $word;
		}

		if ( '' !== $line ) {
			$lines[] = $this->fit_text_to_width( $line, $font_path, $font_size, $max_width );
		}

		return $lines;
	}

	/**
	 * Whether any single word is wider than the available width.
	 */
	private function has_overflowing_word( string $text, string $font_path, int $font_size, int $max_width ): bool {
		foreach ( preg_split( '/\s+/', trim( $text ) ) ?: array() as $word ) {
			if ( '' !== $word && $this->measure_text_box( $word, $font_path, $font_size )['width'] > $max_width ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Reduce the font size until a single line of text fits the available width.
	 */
	private function shrink_to_width( string $text, string $font_path, int $font_size, int $max_width ): int {
		$readable = min( $font_size, 14 );
		while ( $font_size > self::MIN_FIT_FONT_SIZE && $this->measure_text_box( trim( $text ), $font_path, $font_size )['width'] > $max_width ) {
			--$font_size;
		}

		$this->record_fit_problem( $this->measure_text_box( trim( $text ), $font_path, $font_size )['width'] <= $max_width, $font_size, $readable );

		return $font_size;
	}

	/**
	 * Remember that the current graphic has text that was cut or is very small.
	 */
	private function record_fit_problem( bool $fits, int $font_size, int $readable_size ): void {
		if ( ! $fits ) {
			$this->fit_problems['cut'] = true;
		} elseif ( $font_size < $readable_size ) {
			$this->fit_problems['small'] = true;
		}
	}

	/**
	 * Trim text until it fits the available width.
	 *
	 * @param string $text      Text to fit.
	 * @param string $font_path Font file path.
	 * @param int    $font_size Font size.
	 * @param int    $max_width Maximum line width.
	 */
	private function fit_text_to_width( string $text, string $font_path, int $font_size, int $max_width ): string {
		$text = trim( $text );
		if ( '' === $text || $this->measure_text_box( $text, $font_path, $font_size )['width'] <= $max_width ) {
			return $text;
		}

		$ellipsis = '…';
		if ( $this->measure_text_box( $ellipsis, $font_path, $font_size )['width'] > $max_width ) {
			return '';
		}

		while ( '' !== $text && $this->measure_text_box( $text . $ellipsis, $font_path, $font_size )['width'] > $max_width ) {
			$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, -1 ) : substr( $text, 0, -1 );
			$text = rtrim( $text );
		}

		return '' === $text ? $ellipsis : $text . $ellipsis;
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
			$drawn = imagettftext( $image, $font_size, 0, $x, $baseline, $color, $font_path, $text );
			if ( false !== $drawn ) {
				return;
			}
		}

		$this->draw_scaled_builtin_text( $image, $text, $x, $baseline, $font_size, $color );
	}

	/**
	 * Draw a soft drop shadow behind text.
	 *
	 * @param resource $image     Image resource.
	 * @param string   $text      Text to draw.
	 * @param int      $x         X coordinate.
	 * @param int      $baseline  Text baseline Y coordinate.
	 * @param int      $font_size Font size.
	 * @param int      $color     Shadow color with alpha.
	 * @param string   $font_path Font file path.
	 * @param int      $offset    Shadow offset.
	 * @param int      $blur      Shadow blur radius.
	 */
	private function draw_text_shadow( $image, string $text, int $x, int $baseline, int $font_size, int $color, string $font_path, int $offset, int $blur ): void {
		$shadow_layer = $this->create_transparent_layer_like( $image );
		if ( ! $shadow_layer ) {
			return;
		}

		$shadow_color = $this->copy_color_to_image( $shadow_layer, $image, $color );
		$this->draw_text( $shadow_layer, $text, $x + $offset, $baseline + $offset, $font_size, $shadow_color, $font_path );
		$this->apply_shadow_blur( $shadow_layer, $blur );
		imagecopy( $image, $shadow_layer, 0, 0, 0, 0, imagesx( $image ), imagesy( $image ) );
		imagedestroy( $shadow_layer );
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

		$scale = $this->get_builtin_font_scale( $font_size );

		return array(
			'width'  => (int) ceil( strlen( $text ) * imagefontwidth( 5 ) * $scale ),
			'height' => (int) ceil( imagefontheight( 5 ) * $scale ),
		);
	}

	/**
	 * Draw proportionally scaled text with GD's built-in font.
	 *
	 * @param resource $image     Image resource.
	 * @param string   $text      Text to draw.
	 * @param int      $x         X coordinate.
	 * @param int      $baseline  Text baseline Y coordinate.
	 * @param int      $font_size Requested font size.
	 * @param int      $color     Text color.
	 */
	private function draw_scaled_builtin_text( $image, string $text, int $x, int $baseline, int $font_size, int $color ): void {
		if ( '' === $text ) {
			return;
		}

		$font           = 5;
		$natural_width  = max( 1, strlen( $text ) * imagefontwidth( $font ) );
		$natural_height = imagefontheight( $font );
		$scale          = $this->get_builtin_font_scale( $font_size );
		$target_width  = max( 1, (int) ceil( $natural_width * $scale ) );
		$target_height = max( 1, (int) ceil( $natural_height * $scale ) );
		$rgb           = imagecolorsforindex( $image, $color );
		$text_color    = imagecolorallocate( $image, $rgb['red'], $rgb['green'], $rgb['blue'] );

		if ( 1.0 === $scale ) {
			imagestring( $image, $font, $x, $baseline - $natural_height, $text, $text_color );
			return;
		}

		$text_image = imagecreatetruecolor( $natural_width, $natural_height );
		if ( ! $text_image ) {
			imagestring( $image, $font, $x, $baseline - $natural_height, $text, $text_color );
			return;
		}

		imagealphablending( $text_image, false );
		imagesavealpha( $text_image, true );

		$transparent = imagecolorallocatealpha( $text_image, 0, 0, 0, 127 );
		imagefilledrectangle( $text_image, 0, 0, $natural_width, $natural_height, $transparent );

		$source_color = imagecolorallocate( $text_image, $rgb['red'], $rgb['green'], $rgb['blue'] );
		imagestring( $text_image, $font, 0, 0, $text, $source_color );

		imagecopyresampled( $image, $text_image, $x, $baseline - $target_height, 0, 0, $target_width, $target_height, $natural_width, $natural_height );
		imagedestroy( $text_image );
	}

	/**
	 * Get the scale used when TrueType text is unavailable.
	 *
	 * @param int $font_size Requested font size.
	 */
	private function get_builtin_font_scale( int $font_size ): float {
		return max( 1.0, $font_size / imagefontheight( 5 ) );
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
	private function get_font_path( string $setting_key = 'custom_font_path' ): string {
		static $memo = array();

		$settings = $this->get_settings();
		$filtered = apply_filters( 'wpspg_font_path', '' );
		$memo_key = md5( $setting_key . '|' . wp_json_encode( array( $settings[ $setting_key ] ?? '', $settings['custom_font_path'] ?? '', is_string( $filtered ) ? $filtered : '', get_stylesheet(), get_template() ) ) );

		if ( ! isset( $memo[ $memo_key ] ) || ( '' !== $memo[ $memo_key ] && ! is_readable( $memo[ $memo_key ] ) ) ) {
			$memo[ $memo_key ] = $this->locate_font_path( $setting_key, $settings, $filtered );
		}

		return $memo[ $memo_key ];
	}

	/**
	 * Locate the font path for a setting without per-request memoization.
	 *
	 * @param string               $setting_key Setting key.
	 * @param array<string, mixed> $settings    Plugin settings.
	 * @param mixed                $filtered    Value of the wpspg_font_path filter.
	 */
	private function locate_font_path( string $setting_key, array $settings, $filtered ): string {
		$font     = '';

		if ( isset( $settings[ $setting_key ] ) && is_string( $settings[ $setting_key ] ) ) {
			$font = $this->resolve_font_path( $settings[ $setting_key ] );
		}

		if ( ! $font && 'custom_font_path' !== $setting_key && is_string( $settings['custom_font_path'] ) ) {
			$font = $this->resolve_font_path( $settings['custom_font_path'] );
		}

		if ( $font ) {
			return $font;
		}

		if ( is_string( $filtered ) ) {
			$font = $this->resolve_font_path( $filtered );
			if ( $font ) {
				return $font;
			}
		}

		foreach ( array( get_stylesheet_directory(), get_template_directory() ) as $theme_dir ) {
			$found = $this->find_first_font_file( $theme_dir );
			if ( $found ) {
				return $found;
			}
		}

		$fallback_fonts = array(
			'/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
			'/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
		);

		foreach ( $fallback_fonts as $fallback ) {
			$font = $this->resolve_font_path( $fallback );
			if ( $font ) {
				return $font;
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

		// Avoid walking the whole theme tree on every request.
		$cache_key = 'wpspg_theme_font_v2_' . md5( $directory );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) ) {
			if ( '' === $cached ) {
				return '';
			}
			$font = $this->resolve_font_path( $cached );
			if ( $font ) {
				return $font;
			}
		}

		$found = $this->scan_directory_for_font( $directory );
		set_transient( $cache_key, $found ? wp_normalize_path( $found['source'] ) : '', $found ? DAY_IN_SECONDS : HOUR_IN_SECONDS );

		return $found ? $found['font'] : '';
	}

	/**
	 * Check that a font actually draws Latin and Greek letters.
	 *
	 * @param string $font_path Resolved font path.
	 */
	private function font_renders_text( string $font_path ): bool {
		if ( ! function_exists( 'imagettftext' ) ) {
			return true;
		}

		foreach ( array( 'Hg', 'Αλ' ) as $sample ) {
			$image = imagecreatetruecolor( 80, 50 );
			if ( ! $image ) {
				return true;
			}

			imagefill( $image, 0, 0, imagecolorallocate( $image, 0, 0, 0 ) );
			imagettftext( $image, 28, 0, 4, 40, imagecolorallocate( $image, 255, 255, 255 ), $font_path, $sample );

			$drawn = false;
			for ( $x = 0; $x < 80 && ! $drawn; $x += 2 ) {
				for ( $y = 0; $y < 50; $y += 2 ) {
					if ( ( imagecolorat( $image, $x, $y ) & 0xFF ) > 128 ) {
						$drawn = true;
						break;
					}
				}
			}
			imagedestroy( $image );

			if ( ! $drawn ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Walk a directory tree for the first usable font.
	 *
	 * @param string $directory Directory to search.
	 * @return array{font:string,source:string}|null
	 */
	private function scan_directory_for_font( string $directory ): ?array {
		try {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory ) );
			foreach ( $iterator as $file ) {
				$font = $file->isFile() ? $this->resolve_font_path( $file->getPathname() ) : '';
				if ( $font && ! $this->font_renders_text( $font ) ) {
					// Icon fonts (e.g. theme icon sets) load fine but draw no letters.
					continue;
				}
				if ( $font ) {
					return array( 'font' => $font, 'source' => $file->getPathname() );
				}
			}
		} catch ( \UnexpectedValueException $exception ) {
			return null;
		}

		return null;
	}

	/**
	 * Sanitize the configured custom font path without converting it.
	 *
	 * The settings screen should preserve the administrator's path value.
	 * Rendering-time resolution handles readability checks, WOFF conversion, and
	 * fallback behavior so a typo does not make the setting appear unsaved.
	 *
	 * @param mixed $path Potential font path.
	 */
	private function sanitize_custom_font_path( $path ): string {
		if ( ! is_scalar( $path ) ) {
			return '';
		}

		$path = trim( wp_normalize_path( sanitize_text_field( (string) $path ) ) );
		if ( '' === $path || preg_match( '#^[a-z][a-z0-9+.-]*://#i', $path ) || ! preg_match( '/\.(ttf|otf|woff)$/i', $path ) ) {
			return '';
		}

		return $path;
	}

	/**
	 * Resolve a local, readable font path into a font file usable by GD.
	 *
	 * PHP GD can render TrueType/OpenType fonts directly. WOFF files are converted
	 * to a cached sfnt file first so theme webfont assets can also be used.
	 *
	 * @param string $path Potential font path.
	 */
	private function resolve_font_path( string $path ): string {
		$path = $this->sanitize_custom_font_path( $path );
		if ( '' === $path ) {
			return '';
		}

		$real_path = realpath( $path );
		if ( ! $real_path || ! is_file( $real_path ) || ! is_readable( $real_path ) ) {
			return '';
		}

		$real_path = wp_normalize_path( $real_path );
		if ( preg_match( '/\.woff$/i', $real_path ) ) {
			return $this->convert_woff_to_ttf( $real_path );
		}

		return $real_path;
	}

	/**
	 * Convert a WOFF 1.0 font into a cached sfnt file for GD/FreeType.
	 *
	 * @param string $path Readable WOFF file path.
	 */
	private function convert_woff_to_ttf( string $path ): string {
		$cache_path = $this->get_converted_font_cache_path( $path );
		if ( is_readable( $cache_path ) ) {
			return $cache_path;
		}

		$source = @file_get_contents( $path );
		if ( false === $source || strlen( $source ) < 44 || 'wOFF' !== substr( $source, 0, 4 ) ) {
			return '';
		}

		$header = unpack( 'Nflavor/Nlength/nnum_tables/nreserved/Ntotal_sfnt_size', substr( $source, 4, 20 ) );
		if ( ! is_array( $header ) || 0 !== $header['reserved'] || strlen( $source ) < $header['length'] ) {
			return '';
		}

		$num_tables = (int) $header['num_tables'];
		if ( 0 >= $num_tables || strlen( $source ) < 44 + ( $num_tables * 20 ) ) {
			return '';
		}

		$tables = array();
		for ( $index = 0; $index < $num_tables; $index++ ) {
			$entry = substr( $source, 44 + ( $index * 20 ), 20 );
			$tag   = substr( $entry, 0, 4 );
			$data  = unpack( 'Noffset/Ncomp_length/Norig_length/Nchecksum', substr( $entry, 4, 16 ) );

			if ( ! is_array( $data ) || ! preg_match( '/^[ -~]{4}$/', $tag ) ) {
				return '';
			}

			$offset      = (int) $data['offset'];
			$comp_length = (int) $data['comp_length'];
			$orig_length = (int) $data['orig_length'];
			if ( 0 > $offset || 0 >= $comp_length || $comp_length > $orig_length || strlen( $source ) < $offset + $comp_length ) {
				return '';
			}

			$table_data = substr( $source, $offset, $comp_length );
			if ( $comp_length < $orig_length ) {
				$decompressed = function_exists( 'gzuncompress' ) ? @gzuncompress( $table_data, $orig_length ) : false;
				if ( false === $decompressed ) {
					return '';
				}
				$table_data = $decompressed;
			}

			if ( strlen( $table_data ) !== $orig_length ) {
				return '';
			}

			$tables[] = array(
				'tag'      => $tag,
				'checksum' => (int) $data['checksum'],
				'data'     => $table_data,
				'length'   => $orig_length,
			);
		}

		usort(
			$tables,
			static function ( array $a, array $b ): int {
				return strcmp( $a['tag'], $b['tag'] );
			}
		);

		$max_power     = 1;
		$entry_selector = 0;
		while ( $max_power * 2 <= $num_tables ) {
			$max_power *= 2;
			$entry_selector++;
		}

		$offset       = 12 + ( $num_tables * 16 );
		$search_range = $max_power * 16;
		$output       = pack( 'Nnnnn', $header['flavor'], $num_tables, $search_range, $entry_selector, ( $num_tables * 16 ) - $search_range );
		$table_data   = '';

		foreach ( $tables as $table ) {
			$output     .= $table['tag'] . pack( 'NNN', $table['checksum'], $offset, $table['length'] );
			$padded_data = $table['data'] . str_repeat( "\0", ( 4 - ( $table['length'] % 4 ) ) % 4 );
			$table_data .= $padded_data;
			$offset     += strlen( $padded_data );
		}

		if ( false === @file_put_contents( $cache_path, $output . $table_data ) ) {
			return '';
		}

		return $cache_path;
	}

	/**
	 * Get the cache path for a converted WOFF font.
	 *
	 * @param string $path Source font path.
	 */
	private function get_converted_font_cache_path( string $path ): string {
		$uploads = wp_get_upload_dir();
		$base    = empty( $uploads['error'] ) ? trailingslashit( $uploads['basedir'] ) : trailingslashit( get_temp_dir() );
		$dir     = $base . 'wp-social-post-graphics/fonts';

		if ( ! wp_mkdir_p( $dir ) ) {
			return trailingslashit( get_temp_dir() ) . 'wpspg-font-' . md5( $path . '|' . filemtime( $path ) ) . '.ttf';
		}

		return trailingslashit( $dir ) . 'wpspg-font-' . md5( $path . '|' . filemtime( $path ) ) . '.ttf';
	}

	/**
	 * Read an integer from request data without accepting arrays or objects.
	 *
	 * @param mixed $value Request value.
	 */
	private function get_request_absint( $value ): int {
		if ( ! is_scalar( $value ) ) {
			return 0;
		}

		return absint( wp_unslash( $value ) );
	}

	/**
	 * Sanitize the configured logo attachment ID.
	 *
	 * @param mixed $value Raw attachment ID.
	 */
	private function sanitize_logo_attachment_id( $value ): int {
		$attachment_id = $this->get_request_absint( $value );

		return $attachment_id && $this->is_supported_logo_attachment( $attachment_id ) ? $attachment_id : 0;
	}

	/**
	 * Check whether an attachment can be loaded as a generated-graphic logo.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function is_supported_logo_attachment( int $attachment_id ): bool {
		$mime_type = get_post_mime_type( $attachment_id );
		if ( ! is_string( $mime_type ) || ! in_array( $mime_type, $this->get_supported_source_mime_types(), true ) ) {
			return false;
		}

		return $this->is_readable_image_path( get_attached_file( $attachment_id ) );
	}

	/**
	 * Sanitize category badge text.
	 *
	 * @param mixed $value Raw text.
	 */
	public function sanitize_category_badge_text( $value ): string {
		// Term names are stored HTML-encoded (e.g. "A &amp; B"); keep the badge as plain text.
		if ( is_scalar( $value ) ) {
			$value = wp_specialchars_decode( (string) $value, ENT_QUOTES );
		}

		return $this->sanitize_limited_text( $value, 120 );
	}

	/**
	 * Sanitize and length-limit a scalar text setting.
	 *
	 * @param mixed $value      Raw text.
	 * @param int   $max_length Maximum saved length.
	 */
	private function sanitize_limited_text( $value, int $max_length ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$text = sanitize_text_field( (string) $value );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max_length ) : substr( $text, 0, $max_length );
	}

	/**
	 * Sanitize a stored boolean meta value.
	 *
	 * @param mixed $value Raw value.
	 */
	public function sanitize_boolean_meta( $value ): bool {
		return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Get the stored category badge text override.
	 *
	 * @param int $post_id Post ID.
	 */
	private function get_category_badge_override( int $post_id ): string {
		$stored = get_post_meta( $post_id, self::CATEGORY_BADGE_META, true );
		$text   = $this->sanitize_category_badge_text( $stored );

		// Self-heal values saved HTML-encoded by earlier versions so the editor (which reads the meta directly) shows plain text.
		if ( is_string( $stored ) && '' !== $stored && $stored !== $text ) {
			update_post_meta( $post_id, self::CATEGORY_BADGE_META, $text );
		}

		return $text;
	}

	/**
	 * Update the stored category badge text override.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $value   Raw text.
	 */
	private function update_category_badge_override( int $post_id, $value ): void {
		$text = $this->sanitize_category_badge_text( $value );

		if ( '' === $text ) {
			delete_post_meta( $post_id, self::CATEGORY_BADGE_META );
			return;
		}

		update_post_meta( $post_id, self::CATEGORY_BADGE_META, $text );
	}


	/**
	 * Sanitize carousel slide settings stored with a post.
	 *
	 * @param mixed $value Raw slide settings.
	 * @return array<int,array{text:string,image_id:int}>
	 */
	public function sanitize_carousel_slides_meta( $value ): array {
		$value  = is_array( $value ) ? $value : array();
		$slides = array();

		foreach ( $value as $slide ) {
			if ( ! is_array( $slide ) ) {
				continue;
			}

			$text     = wp_kses_post( (string) ( $slide['text'] ?? '' ) );
			$badge    = $this->sanitize_limited_text( (string) ( $slide['badge'] ?? '' ), 120 );
			$image_id = absint( $slide['image_id'] ?? 0 );
			if ( $image_id && ! $this->can_use_carousel_image( $image_id ) ) {
				$image_id = 0;
			}
			if ( '' === trim( wp_strip_all_tags( $text ) ) && '' === $badge && ! $image_id ) {
				continue;
			}

			$slides[] = array(
				'text'     => $text,
				'badge'    => $badge,
				'image_id' => $image_id,
			);
		}

		return array_slice( $slides, 0, 10 );
	}

	/**
	 * Check that the current user may use an attachment as a carousel background.
	 *
	 * Without a logged-in user (cron, CLI) the check is skipped, since values were
	 * validated when they were saved.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function can_use_carousel_image( int $attachment_id ): bool {
		if ( 'attachment' !== get_post_type( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return false;
		}

		return ! is_user_logged_in() || current_user_can( 'read_post', $attachment_id ) || current_user_can( 'edit_post', $attachment_id );
	}

	/**
	 * Get carousel slides configured for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int,array{text:string,image_id:int}>
	 */
	private function get_carousel_slides( int $post_id ): array {
		$stored = get_post_meta( $post_id, self::CAROUSEL_SLIDES_META, true );

		return $this->sanitize_carousel_slides_meta( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Get image options attached to the post for the carousel editor.
	 */
	private function get_post_image_options( int $post_id ): array {
		$ids          = array_filter( array( get_post_thumbnail_id( $post_id ) ) );
		$attachments  = get_attached_media( 'image', $post_id );
		foreach ( $attachments as $attachment ) {
			$ids[] = absint( $attachment->ID );
		}
		$ids = array_values( array_unique( array_map( 'absint', $ids ) ) );

		return array_values( array_filter( array_map( function ( int $attachment_id ): array {
			return array(
				'id'    => $attachment_id,
				'label' => get_the_title( $attachment_id ) ?: sprintf( __( 'Image #%d', 'wp-social-post-graphics' ), $attachment_id ),
				'url'   => wp_get_attachment_image_url( $attachment_id, 'thumbnail' ) ?: '',
			);
		}, $ids ) ) );
	}

	/**
	 * Build renderable carousel items and load non-featured background images.
	 */
	private function get_carousel_render_items( array $slides, $default_image ): array {
		$items = array();
		foreach ( $slides as $index => $slide ) {
			$image   = $default_image;
			$destroy = false;
			if ( ! empty( $slide['image_id'] ) ) {
				$path = get_attached_file( absint( $slide['image_id'] ) );
				if ( $this->is_readable_image_path( $path ) ) {
					$loaded = $this->create_image_from_file( $path );
					if ( $loaded ) {
						$image   = $loaded;
						$destroy = true;
					}
				}
			}
			$items[] = array(
				'suffix'  => '-carousel-' . ( $index + 2 ),
				'label'   => sprintf( __( 'Carousel slide %d', 'wp-social-post-graphics' ), $index + 2 ),
				'text'    => (string) $slide['text'],
				'badge'   => (string) ( $slide['badge'] ?? '' ),
				'image'   => $image,
				'destroy' => $destroy,
			);
		}

		return $items;
	}

	/**
	 * Draw carousel text with lightweight Markdown-aware typography.
	 *
	 * @param resource             $image Image resource.
	 * @param string               $text Markdown-ish slide text.
	 * @param int                  $x Left coordinate.
	 * @param int                  $y Top coordinate.
	 * @param int                  $max_width Text area width.
	 * @param int                  $max_height Text area height.
	 * @param array<string, mixed> $settings Plugin settings.
	 * @param int                  $color Text color.
	 */
	private function draw_markup_text( $image, string $text, int $x, int $y, int $max_width, int $max_height, array $settings, int $color ): void {
		$heading_font = $this->get_font_path( 'carousel_heading_font_path' );
		$body_font    = $this->get_font_path( 'carousel_text_font_path' );
		$heading_size = absint( $settings['carousel_heading_font_size'] ) ?: max( 24, (int) round( imagesx( $image ) * 0.052 ) );
		$body_size    = absint( $settings['carousel_text_font_size'] ) ?: max( 18, (int) round( imagesx( $image ) * 0.032 ) );
		$readable     = min( $body_size, max( 14, (int) round( min( imagesx( $image ), imagesy( $image ) ) * 0.022 ) ) );
		$smallest     = min( $body_size, self::MIN_FIT_FONT_SIZE );
		$size         = $body_size;

		// Shrink headings and body together until the whole slide text fits.
		while ( true ) {
			$heading = max( $smallest, (int) round( $heading_size * ( $size / $body_size ) ) );
			$layout  = $this->layout_markup_text( $text, $heading_font, $heading, $body_font, $size, $max_width );
			$fits    = $layout['words_fit'] && $layout['height'] <= $max_height;

			if ( $fits || $size <= $smallest ) {
				break;
			}

			--$size;
		}

		$this->record_fit_problem( $fits, $size, $readable );

		$entries      = array();
		$total_height = 0;
		foreach ( $layout['entries'] as $entry ) {
			if ( $total_height + $entry['height'] > $max_height ) {
				// Only reachable when the text is too long even at the smallest size.
				$last = count( $entries ) - 1;
				if ( $last >= 0 && '' !== $entries[ $last ]['text'] ) {
					$entries[ $last ]['text'] = $this->fit_text_to_width( $entries[ $last ]['text'] . '…', $entries[ $last ]['font'], $entries[ $last ]['size'], $max_width );
				}
				break;
			}
			$entries[]     = $entry;
			$total_height += $entry['height'];
		}

		$cursor_y     = $this->get_aligned_block_y( $y, $max_height, $total_height, $settings['carousel_vertical_alignment'] ?? 'bottom' );
		$shadow_color = ! empty( $settings['carousel_shadow_enabled'] ) ? $this->allocate_hex_color_alpha( $image, $settings['carousel_shadow_color'] ?: $settings['title_shadow_color'], $this->opacity_to_gd_alpha( absint( $settings['carousel_shadow_opacity'] ) ) ) : 0;
		foreach ( $entries as $entry ) {
			if ( '' !== $entry['text'] ) {
				$baseline = $cursor_y + $this->get_text_height( $entry['font'], $entry['size'] );
				if ( ! empty( $settings['carousel_shadow_enabled'] ) ) {
					$this->draw_text_shadow( $image, $entry['text'], $x, $baseline, $entry['size'], $shadow_color, $entry['font'], absint( $settings['carousel_shadow_offset'] ), absint( $settings['carousel_shadow_blur'] ) );
				}
				$this->draw_text( $image, $entry['text'], $x, $baseline, $entry['size'], $color, $entry['font'] );
			}
			$cursor_y += $entry['height'];
		}
	}

	/**
	 * Wrap slide text at the given sizes and measure the resulting block.
	 *
	 * @return array{entries:array<int,array<string,mixed>>,height:int,words_fit:bool}
	 */
	private function layout_markup_text( string $text, string $heading_font, int $heading_size, string $body_font, int $body_size, int $max_width ): array {
		$entries   = array();
		$height    = 0;
		$words_fit = true;

		foreach ( preg_split( "/\r\n|\n|\r/", $text ) ?: array() as $raw_line ) {
			$line = trim( wp_strip_all_tags( $raw_line ) );
			if ( '' === $line ) {
				$blank_height = max( 4, (int) round( $body_size * 0.45 ) );
				$entries[]    = array( 'text' => '', 'height' => $blank_height );
				$height      += $blank_height;
				continue;
			}

			$is_heading  = (bool) preg_match( '/^#{1,6}\s+(.+)$/', $line, $matches );
			$is_list     = (bool) preg_match( '/^([-*+]|\d+[.)])\s+(.+)$/', $line, $list_matches );
			$draw_text   = $is_heading ? $matches[1] : ( $is_list ? '• ' . $list_matches[2] : $line );
			$draw_text   = $this->decode_text_for_image( $this->markdown_to_plain_text( $draw_text ) );
			$font        = $is_heading ? $heading_font : $body_font;
			$size        = $is_heading ? $heading_size : $body_size;
			$line_gap    = max( 3, (int) round( $size * ( $is_heading ? 0.26 : 0.34 ) ) );
			$line_height = $this->get_text_height( $font, $size ) + $line_gap;
			$words_fit   = $words_fit && ! $this->has_overflowing_word( $draw_text, $font, $size, $max_width );

			foreach ( $this->wrap_text( $draw_text, $font, $size, $max_width ) as $wrapped_line ) {
				$entries[] = array( 'text' => $wrapped_line, 'font' => $font, 'size' => $size, 'height' => $line_height );
				$height   += $line_height;
			}
		}

		return array( 'entries' => $entries, 'height' => $height, 'words_fit' => $words_fit );
	}

	/**
	 * Get the top coordinate for a vertically aligned text block.
	 */
	private function get_aligned_block_y( int $top, int $available_height, int $block_height, string $alignment ): int {
		$block_height = max( 0, $block_height );
		if ( 'top' === $alignment ) {
			return $top;
		}
		if ( 'middle' === $alignment ) {
			return $top + max( 0, (int) floor( ( $available_height - $block_height ) / 2 ) );
		}

		return $top + max( 0, $available_height - $block_height );
	}

	/**
	 * Convert a small subset of Markdown formatting to drawable plain text.
	 */
	private function markdown_to_plain_text( string $text ): string {
		$text = wp_strip_all_tags( $text );
		$text = preg_replace( '/(`|\*\*|__|\*|_|#+\s*)/', '', $text );
		$text = preg_replace( '/\[([^\]]+)\]\([^\)]+\)/', '$1', (string) $text );

		return trim( (string) $text );
	}

	/**
	 * Sanitize selected dimensions.
	 *
	 * @param mixed $value Raw selected dimensions.
	 * @return string[]
	 */
	public function sanitize_dimensions_meta( $value ): array {
		$value = is_array( $value ) ? $value : array();

		return array_values( array_intersect( array_map( 'sanitize_key', $value ), array_keys( self::DIMENSIONS ) ) );
	}

	/**
	 * Layout choices for how the article image is placed.
	 *
	 * @return array<string,string>
	 */
	private function get_layout_options(): array {
		return array(
			'photo_card'              => __( 'Whole image + white card (new site design)', 'wp-social-post-graphics' ),
			'split_panel'             => __( 'Image + title panel', 'wp-social-post-graphics' ),
			'typographic'             => __( 'Typographic (image as texture)', 'wp-social-post-graphics' ),
			'fit_width_cropped'       => __( 'Cover canvas with centered crop', 'wp-social-post-graphics' ),
			'centered_contained_blur' => __( 'Whole image over blurred fill', 'wp-social-post-graphics' ),
			'contained_in_frame_blur' => __( 'Contained inside frame with blurred fill', 'wp-social-post-graphics' ),
		);
	}

	/**
	 * Panel direction choices for the image + title panel layout.
	 *
	 * @return array<string,string>
	 */
	private function get_split_direction_options(): array {
		return array(
			'auto'  => __( 'Automatic (side by side on landscape, stacked otherwise)', 'wp-social-post-graphics' ),
			'side'  => __( 'Image left, title right', 'wp-social-post-graphics' ),
			'stack' => __( 'Image on top, title below', 'wp-social-post-graphics' ),
		);
	}

	/**
	 * Sanitize the per-post layout override ('' means use the default).
	 *
	 * @param mixed $value Raw value.
	 */
	public function sanitize_layout_meta( $value ): string {
		$value = sanitize_key( is_string( $value ) ? $value : '' );

		return isset( $this->get_layout_options()[ $value ] ) ? $value : '';
	}

	/**
	 * Sanitize the per-post panel direction override ('' means use the default).
	 *
	 * @param mixed $value Raw value.
	 */
	public function sanitize_split_direction_meta( $value ): string {
		$value = sanitize_key( is_string( $value ) ? $value : '' );

		return isset( $this->get_split_direction_options()[ $value ] ) ? $value : '';
	}

	/**
	 * Settings with the per-post layout overrides applied.
	 *
	 * @param int                  $post_id  Post ID.
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return array<string, mixed>
	 */
	private function apply_post_layout_overrides( int $post_id, array $settings ): array {
		$layout = $this->sanitize_layout_meta( get_post_meta( $post_id, self::LAYOUT_META, true ) );
		if ( '' !== $layout ) {
			$settings['image_display_mode'] = $layout;
		}

		$direction = $this->sanitize_split_direction_meta( get_post_meta( $post_id, self::SPLIT_DIRECTION_META, true ) );
		if ( '' !== $direction ) {
			$settings['split_direction'] = $direction;
		}

		return $settings;
	}

	/**
	 * Store the per-post layout choices.
	 *
	 * @param int   $post_id   Post ID.
	 * @param mixed $layout    Raw layout.
	 * @param mixed $direction Raw panel direction.
	 */
	private function update_post_layout( int $post_id, $layout, $direction ): void {
		foreach ( array(
			self::LAYOUT_META          => $this->sanitize_layout_meta( $layout ),
			self::SPLIT_DIRECTION_META => $this->sanitize_split_direction_meta( $direction ),
		) as $key => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, $value );
			}
		}
	}

	/**
	 * Get dimensions selected for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private function get_post_dimensions( int $post_id ): array {
		if ( ! metadata_exists( 'post', $post_id, self::POST_DIMENSIONS_META ) ) {
			return array_keys( self::DIMENSIONS );
		}

		$stored = get_post_meta( $post_id, self::POST_DIMENSIONS_META, true );

		return $this->sanitize_dimensions_meta( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Store dimensions selected for a post.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $value   Raw selected dimensions.
	 */
	private function update_post_dimensions( int $post_id, $value ): void {
		update_post_meta( $post_id, self::POST_DIMENSIONS_META, $this->sanitize_dimensions_meta( $value ) );
	}

	/**
	 * Get dynamic source values that can fill the badge text.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,array{label:string,value:string}>
	 */
	private function get_badge_source_values( int $post_id ): array {
		$categories = wp_get_post_terms( $post_id, 'category', array( 'fields' => 'names' ) );
		$tags       = wp_get_post_terms( $post_id, 'post_tag', array( 'fields' => 'names' ) );
		$categories = is_wp_error( $categories ) ? $categories : array_map( 'wp_specialchars_decode', $categories );
		$tags       = is_wp_error( $tags ) ? $tags : array_map( 'wp_specialchars_decode', $tags );

		return array(
			'category' => array(
				'label' => __( 'Use post category', 'wp-social-post-graphics' ),
				'value' => ! is_wp_error( $categories ) && $categories ? implode( ', ', $categories ) : '',
			),
			'tags'     => array(
				'label' => __( 'Use post tags', 'wp-social-post-graphics' ),
				'value' => ! is_wp_error( $tags ) && $tags ? implode( ', ', $tags ) : '',
			),
			'date'     => array(
				'label' => __( 'Use post date', 'wp-social-post-graphics' ),
				'value' => get_the_date( '', $post_id ),
			),
		);
	}

	/**
	 * Decode HTML entities before measuring or drawing text into images.
	 *
	 * @param string $text Text that may contain encoded entities.
	 */
	private function decode_text_for_image( string $text ): string {
		// All entities, not only the special characters: wptexturize() turns quotes and dashes into numeric ones.
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Sanitize an integer value and clamp it to a range.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $min   Minimum accepted value.
	 * @param int   $max   Maximum accepted value.
	 */
	private function sanitize_ranged_absint( $value, int $min, int $max ): int {
		return min( $max, max( $min, $this->get_request_absint( $value ) ) );
	}

	/**
	 * Sanitize a scalar setting against an allow-list.
	 *
	 * @param mixed    $value   Raw value.
	 * @param string[] $allowed Allowed values.
	 * @param string   $default Default value.
	 */
	private function sanitize_choice( $value, array $allowed, string $default ): string {
		$value = is_scalar( $value ) ? sanitize_key( wp_unslash( $value ) ) : '';

		return in_array( $value, $allowed, true ) ? $value : $default;
	}

	/**
	 * Check whether the current user can manually generate graphics for a post.
	 *
	 * @param int $post_id Source post ID.
	 */
	private function current_user_can_generate_for_post( int $post_id ): bool {
		$post = $post_id ? get_post( $post_id ) : null;

		return $post instanceof WP_Post
			&& $this->is_supported_post_type( $post->post_type )
			&& current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Check whether the current user can view generated graphics for a post.
	 *
	 * @param int $post_id Source post ID.
	 */
	private function current_user_can_view_generated_for_post( int $post_id ): bool {
		$post = $post_id ? get_post( $post_id ) : null;

		return $post instanceof WP_Post && current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Check whether a post type supports social graphic generation.
	 *
	 * @param string $post_type Post type name.
	 */
	private function is_supported_post_type( string $post_type ): bool {
		return in_array( $post_type, $this->get_supported_post_types(), true );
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
	 * Allocate a hex color with a GD alpha channel.
	 *
	 * @param resource $image Image resource.
	 * @param string   $hex   Hex color.
	 * @param int      $alpha GD alpha value, where 0 is opaque and 127 is transparent.
	 */
	private function allocate_hex_color_alpha( $image, string $hex, int $alpha ): int {
		$rgb = $this->hex_to_rgb( $hex );

		return imagecolorallocatealpha( $image, $rgb['red'], $rgb['green'], $rgb['blue'], min( 127, max( 0, $alpha ) ) );
	}

	/**
	 * Convert opacity percentage to GD alpha.
	 *
	 * @param int $opacity Opacity percentage.
	 */
	private function opacity_to_gd_alpha( int $opacity ): int {
		return (int) round( 127 - ( 127 * ( min( 100, max( 0, $opacity ) ) / 100 ) ) );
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
		$settings = is_array( $settings ) ? $settings : array();

		if ( ! isset( $settings['overlay_color'] ) && isset( $settings['gradient_color'] ) ) {
			$settings['overlay_color'] = $settings['gradient_color'];
		}

		foreach ( array( 'enabled', 'color', 'opacity', 'offset', 'blur' ) as $shadow_part ) {
			$carousel_key = 'carousel_shadow_' . $shadow_part;
			$title_key    = 'title_shadow_' . $shadow_part;
			if ( ! array_key_exists( $carousel_key, $settings ) && array_key_exists( $title_key, $settings ) ) {
				$settings[ $carousel_key ] = $settings[ $title_key ];
			}
		}

		$settings = wp_parse_args( $settings, $this->get_default_settings() );
		$settings['gradient_direction'] = $this->sanitize_choice(
			$settings['gradient_direction'],
			array_keys( $this->get_gradient_direction_options() ),
			$this->get_default_settings()['gradient_direction']
		);

		return $settings;
	}

	/**
	 * Get gradient direction choices.
	 *
	 * @return array<string, string>
	 */
	private function get_gradient_direction_options(): array {
		return array(
			'bottom_to_top'                      => __( 'Bottom to top', 'wp-social-post-graphics' ),
			'top_to_bottom'                      => __( 'Top to bottom', 'wp-social-post-graphics' ),
			'left_to_right'                      => __( 'Left to right', 'wp-social-post-graphics' ),
			'right_to_left'                      => __( 'Right to left', 'wp-social-post-graphics' ),
			'dark_center_light_edges_vertical'   => __( 'Dark center to light edges vertical', 'wp-social-post-graphics' ),
			'dark_center_light_edges_horizontal' => __( 'Dark center to light edges horizontal', 'wp-social-post-graphics' ),
		);
	}

	/**
	 * Get dimension option data for the editor UI.
	 *
	 * @return array<int,array{key:string,label:string}>
	 */
	private function get_dimension_options_for_editor(): array {
		$options = array();

		foreach ( self::DIMENSIONS as $key => $dimension ) {
			$ratio   = $dimension['width'] / max( 1, $dimension['height'] );
			$options[] = array(
				'key'    => $key,
				'label'  => sprintf( '%s (%d × %d)', $dimension['label'], $dimension['width'], $dimension['height'] ),
				'width'  => $dimension['width'],
				'height' => $dimension['height'],
				'safe'   => $dimension['safe_area'] ?? array(),
				'group'  => $ratio > 1.2 ? 'landscape' : ( $ratio < 0.95 ? 'portrait' : 'square' ),
			);
		}

		return $options;
	}

	/**
	 * Layout choices for the editor, with the site default first.
	 *
	 * @return array<int,array{key:string,label:string}>
	 */
	private function get_layout_options_for_editor(): array {
		$layouts = $this->get_layout_options();
		$default = $this->get_settings()['image_display_mode'] ?? '';
		$options = array(
			array(
				'key'   => '',
				/* translators: %s: name of the default layout */
				'label' => sprintf( esc_html__( 'Default (%s)', 'wp-social-post-graphics' ), $layouts[ $default ] ?? '' ),
			),
		);

		foreach ( $layouts as $key => $label ) {
			$options[] = array(
				'key'   => $key,
				'label' => $label,
			);
		}

		return $options;
	}

	/**
	 * Panel direction choices for the editor, with the site default first.
	 *
	 * @return array<int,array{key:string,label:string}>
	 */
	private function get_split_direction_options_for_editor(): array {
		$directions = $this->get_split_direction_options();
		$default    = $this->get_settings()['split_direction'] ?? 'auto';
		$options    = array(
			array(
				'key'   => '',
				/* translators: %s: name of the default panel direction */
				'label' => sprintf( esc_html__( 'Default (%s)', 'wp-social-post-graphics' ), $directions[ $default ] ?? '' ),
			),
		);

		foreach ( $directions as $key => $label ) {
			$options[] = array(
				'key'   => $key,
				'label' => $label,
			);
		}

		return $options;
	}

	/**
	 * Data the editor preview needs to draw this post's graphic.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>
	 */
	private function get_preview_data( int $post_id ): array {
		$post     = get_post( $post_id );
		$settings = $this->get_settings();
		$keys     = array( 'border_padding', 'border_thickness', 'border_radius', 'border_line_type', 'text_color', 'accent_color', 'card_accent_color', 'card_opacity', 'panel_color', 'overlay_color', 'overlay_opacity', 'gradient_direction', 'badge_background_color', 'badge_background_opacity', 'badge_background_radius', 'badge_font_size', 'url_font_size', 'title_font_size', 'title_vertical_alignment', 'split_direction', 'image_display_mode', 'typographic_texture', 'typographic_thumbnail' );
		$preview  = array();
		foreach ( $keys as $key ) {
			$preview[ $key ] = $settings[ $key ] ?? '';
		}

		$thumbnail_id = get_post_thumbnail_id( $post_id );
		$logo_id      = absint( $settings['logo_attachment_id'] ?? 0 );
		$url          = trim( (string) ( $settings['custom_site_url_text'] ?? '' ) );
		if ( '' === $url ) {
			$url = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}

		return array(
			'settings'   => $preview,
			'imageUrl'   => $thumbnail_id ? (string) wp_get_attachment_image_url( $thumbnail_id, 'large' ) : '',
			'logoUrl'    => $logo_id ? (string) wp_get_attachment_image_url( $logo_id, 'medium' ) : '',
			'title'      => $post instanceof WP_Post ? $this->decode_text_for_image( trim( get_the_title( $post ) ) ) : '',
			'badge'      => $post instanceof WP_Post ? $this->decode_text_for_image( $this->get_category_badge_override( $post_id ) ?: $this->get_default_category_badge_text( $post ) ) : '',
			'urlText'    => $url,
			'authorText' => $post instanceof WP_Post ? $this->join_author_names( wp_list_pluck( $this->get_post_authors( $post ), 'name' ) ) : '',
			'authorAvatars' => $post instanceof WP_Post ? $this->get_author_preview_avatars( $post ) : array(),
		);
	}

	/**
	 * Get default plugin settings.
	 *
	 * @return array<string, mixed>
	 */
	private function get_default_settings(): array {
		return array(
			'dimensions'                => array_keys( self::DIMENSIONS ),
			'auto_generate_enabled'     => true,
			'delete_graphics_on_uninstall' => false,
			'date_display_enabled'     => false,
			'text_color'                => '#ffffff',
			'carousel_text_color'       => '',
			'accent_color'              => '#ffffff',
			'overlay_color'             => '#000000',
			'overlay_opacity'           => 100,
			'gradient_color'            => '#000000',
			'gradient_direction'        => 'top_to_bottom',
			'badge_background_color'    => '#000000',
			'badge_background_opacity'  => 61,
			'badge_background_radius'   => 0,
			'badge_outline_width'       => 0,
			'badge_outline_color'       => '#ffffff',
			'frame_outline_width'       => 0,
			'frame_outline_color'       => '#000000',
			'url_background_color'      => '#000000',
			'url_background_opacity'    => 41,
			'url_background_radius'     => 0,
			'custom_site_url_text'      => '',
			'image_display_mode'        => 'fit_width_cropped',
			'split_direction'           => 'auto',
			'panel_color'               => '#14315c',
			'card_accent_color'         => '#00a1b9',
			'card_opacity'              => 100,
			'typographic_texture'       => true,
			'typographic_thumbnail'     => true,
			'logo_attachment_id'        => 0,
			'custom_font_path'          => '',
			'badge_font_path'           => '',
			'url_font_path'             => '',
			'carousel_heading_font_path'=> '',
			'carousel_text_font_path'   => '',
			'title_font_size'           => 0,
			'badge_font_size'           => 0,
			'url_font_size'             => 0,
			'carousel_heading_font_size'=> 0,
			'carousel_text_font_size'   => 0,
			'title_vertical_alignment'  => 'bottom',
			'carousel_vertical_alignment' => 'bottom',
			'frame_shadow_enabled'      => false,
			'frame_shadow_color'        => '#000000',
			'frame_shadow_opacity'      => 35,
			'frame_shadow_offset'       => 10,
			'frame_shadow_blur'         => 12,
			'badge_shadow_enabled'      => false,
			'badge_shadow_color'        => '#000000',
			'badge_shadow_opacity'      => 35,
			'badge_shadow_offset'       => 6,
			'badge_shadow_blur'         => 8,
			'title_shadow_enabled'      => false,
			'title_shadow_color'        => '#000000',
			'title_shadow_opacity'      => 50,
			'title_shadow_offset'       => 4,
			'title_shadow_blur'         => 6,
			'carousel_shadow_enabled'   => false,
			'carousel_shadow_color'     => '#000000',
			'carousel_shadow_opacity'   => 50,
			'carousel_shadow_offset'    => 4,
			'carousel_shadow_blur'      => 6,
			'border_thickness'          => 2,
			'border_padding'            => 20,
			'border_radius'             => 15,
			'border_line_type'          => 'solid',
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
