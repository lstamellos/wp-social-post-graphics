<?php
/**
 * GitHub-based updater for WP Social Post Graphics.
 *
 * Checks the latest GitHub release and exposes it through the standard
 * WordPress plugin update mechanism.
 *
 * For a private repository, define WPSPG_GITHUB_TOKEN in wp-config.php with a
 * fine-grained token that has read-only "Contents" access to the repository,
 * or supply one through the `wpspg_github_token` filter.
 *
 * @package WPSocialPostGraphics
 */

namespace WPSocialPostGraphics;

defined( 'ABSPATH' ) || exit;

/**
 * Updater class.
 */
final class Updater {
	private const REPO          = 'lstamellos/wp-social-post-graphics';
	private const TRANSIENT     = 'wpspg_latest_release';
	private const CACHE_SECONDS = 6 * HOUR_IN_SECONDS;

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		$self = new self();

		add_filter( 'pre_set_site_transient_update_plugins', array( $self, 'inject_update' ) );
		add_filter( 'plugins_api', array( $self, 'plugin_information' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $self, 'download_package' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( $self, 'fix_source_directory' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $self, 'clear_cache' ), 10, 0 );
	}

	/**
	 * Plugin basename, e.g. wp-social-post-graphics/wp-social-post-graphics.php.
	 */
	private function basename(): string {
		return plugin_basename( WPSPG_FILE );
	}

	/**
	 * GitHub token, if one is configured.
	 */
	private function get_token(): string {
		$token = defined( 'WPSPG_GITHUB_TOKEN' ) ? (string) WPSPG_GITHUB_TOKEN : '';

		return (string) apply_filters( 'wpspg_github_token', $token );
	}

	/**
	 * Build GitHub API request arguments.
	 *
	 * @param array<string, mixed> $extra Extra arguments.
	 * @return array<string, mixed>
	 */
	private function request_args( array $extra = array() ): array {
		$headers = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'WP-Social-Post-Graphics-Updater',
		);
		$token   = $this->get_token();

		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		return array_merge(
			array(
				'timeout' => 15,
				'headers' => $headers,
			),
			$extra
		);
	}

	/**
	 * Fetch (and cache) the latest release.
	 *
	 * @return array<string, mixed>|null
	 */
	private function get_latest_release(): ?array {
		$cached = get_site_transient( self::TRANSIENT );
		if ( is_array( $cached ) ) {
			return empty( $cached ) ? null : $cached;
		}

		$response = wp_remote_get( 'https://api.github.com/repos/' . self::REPO . '/releases/latest', $this->request_args() );
		$release  = array();

		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $data ) && ! empty( $data['tag_name'] ) && empty( $data['draft'] ) && empty( $data['prerelease'] ) ) {
				$package = '';
				foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
					if ( isset( $asset['name'], $asset['url'] ) && '.zip' === substr( (string) $asset['name'], -4 ) ) {
						$package = (string) $asset['url'];
						break;
					}
				}

				$release = array(
					'version' => ltrim( (string) $data['tag_name'], 'vV' ),
					'package' => '' !== $package ? $package : (string) ( $data['zipball_url'] ?? '' ),
					'url'     => (string) ( $data['html_url'] ?? '' ),
					'notes'   => (string) ( $data['body'] ?? '' ),
				);
			}
		}

		// Cache failures briefly so a blocked/misconfigured API is not hammered.
		set_site_transient( self::TRANSIENT, $release, empty( $release ) ? HOUR_IN_SECONDS : self::CACHE_SECONDS );

		return empty( $release ) ? null : $release;
	}

	/**
	 * Add the plugin to the update transient when a newer release exists.
	 *
	 * @param mixed $transient Update transient.
	 * @return mixed
	 */
	public function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$release = $this->get_latest_release();
		if ( ! $release || '' === $release['package'] ) {
			return $transient;
		}

		$item = (object) array(
			'id'          => 'github.com/' . self::REPO,
			'slug'        => dirname( $this->basename() ),
			'plugin'      => $this->basename(),
			'new_version' => $release['version'],
			'url'         => $release['url'],
			'package'     => $release['package'],
		);

		if ( version_compare( $release['version'], WPSPG_VERSION, '>' ) ) {
			$transient->response[ $this->basename() ] = $item;
			unset( $transient->no_update[ $this->basename() ] );
		} else {
			$transient->no_update[ $this->basename() ] = $item;
		}

		return $transient;
	}

	/**
	 * Provide data for the "View details" modal.
	 *
	 * @param mixed  $result Existing result.
	 * @param string $action API action.
	 * @param object $args   API arguments.
	 * @return mixed
	 */
	public function plugin_information( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || dirname( $this->basename() ) !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$release = $this->get_latest_release();
		if ( ! $release ) {
			return $result;
		}

		return (object) array(
			'name'          => 'WP Social Post Graphics',
			'slug'          => dirname( $this->basename() ),
			'version'       => $release['version'],
			'homepage'      => 'https://github.com/' . self::REPO,
			'download_link' => $release['package'],
			'sections'      => array(
				'changelog' => '' !== $release['notes'] ? nl2br( esc_html( $release['notes'] ) ) : esc_html__( 'See the GitHub release page.', 'wp-social-post-graphics' ),
			),
		);
	}

	/**
	 * Download the package ourselves so the token is sent to GitHub.
	 *
	 * @param bool|\WP_Error $reply   Existing reply.
	 * @param string         $package Package URL.
	 * @param object         $upgrader Upgrader instance.
	 * @return bool|string|\WP_Error
	 */
	public function download_package( $reply, $package, $upgrader ) {
		if ( ! is_string( $package ) || 0 !== strpos( $package, 'https://api.github.com/repos/' . self::REPO . '/' ) ) {
			return $reply;
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$file = wp_tempnam( $package );
		if ( ! $file ) {
			return new \WP_Error( 'wpspg_tempfile', __( 'Could not create a temporary file for the update.', 'wp-social-post-graphics' ) );
		}

		$args     = $this->request_args(
			array(
				'timeout'  => 300,
				'stream'   => true,
				'filename' => $file,
			)
		);
		$args['headers']['Accept'] = false !== strpos( $package, '/releases/assets/' ) ? 'application/octet-stream' : 'application/vnd.github+json';
		$response = wp_remote_get( $package, $args );

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			wp_delete_file( $file );
			return new \WP_Error( 'wpspg_download_failed', __( 'The update package could not be downloaded from GitHub.', 'wp-social-post-graphics' ) );
		}

		// Refuse anything that is not a zip archive (e.g. an HTML error page).
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$magic  = $handle ? (string) fread( $handle, 4 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( $handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( 0 !== strpos( $magic, 'PK' ) ) {
			wp_delete_file( $file );
			return new \WP_Error( 'wpspg_bad_package', __( 'The downloaded update is not a valid zip archive.', 'wp-social-post-graphics' ) );
		}

		return $file;
	}

	/**
	 * GitHub zipballs unpack into owner-repo-hash; rename to the plugin folder.
	 *
	 * @param string       $source        Extracted source path.
	 * @param string       $remote_source Remote source path.
	 * @param object       $upgrader      Upgrader instance.
	 * @param array<mixed> $hook_extra    Extra data.
	 * @return string|\WP_Error
	 */
	public function fix_source_directory( $source, $remote_source, $upgrader, $hook_extra ) {
		if ( ! is_array( $hook_extra ) || ( $hook_extra['plugin'] ?? '' ) !== $this->basename() ) {
			return $source;
		}

		global $wp_filesystem;

		$desired = trailingslashit( $remote_source ) . dirname( $this->basename() ) . '/';
		if ( trailingslashit( $source ) === $desired || ! $wp_filesystem ) {
			return $source;
		}

		if ( ! $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $desired ), true ) ) {
			return new \WP_Error( 'wpspg_rename_failed', __( 'Could not rename the update folder.', 'wp-social-post-graphics' ) );
		}

		return $desired;
	}

	/**
	 * Clear the cached release after an upgrade.
	 */
	public function clear_cache(): void {
		delete_site_transient( self::TRANSIENT );
	}
}
