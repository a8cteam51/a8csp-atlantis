<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\REST;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller that reports the git blob hash of files under wp-content.
 *
 * Fleet tooling calls this over the authenticated Jetpack REST tunnel to compare a site's code with
 * the repository it deploys from, without downloading a single file: each hash is the one git gives
 * the same contents, so it compares directly with the object IDs of a repository tree. A symlink is
 * hashed as git stores one, by its target, and never followed.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class File_Hashes_Controller {
	/**
	 * The most paths one request may name.
	 *
	 * @var int
	 */
	protected const MAX_PATHS = 1000;

	/**
	 * The most files and folders one request may hold. They are listed and counted before any file is read.
	 *
	 * @var int
	 */
	protected const MAX_FILES = 20000;

	/**
	 * The most bytes one request may hash, so a few huge files are refused as a great many small ones are.
	 *
	 * @var int
	 */
	protected const MAX_BYTES = 1073741824;

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	private string $namespace = 'a8csp-atlantis/v1';

	/**
	 * REST base for this controller.
	 *
	 * @var string
	 */
	private string $rest_base = 'file-hashes';

	// region METHODS

	/**
	 * Registers the controller hooks.
	 *
	 * @return void
	 */
	public function initialize(): void {
		\add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the REST routes for this controller.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		\register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'callback'            => array( $this, 'create_item' ),
					'args'                => array(
						'paths'   => array(
							'description' => \__( 'Files or folders to hash, relative to wp-content.', 'a8csp-atlantis' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'minItems'    => 1,
							'maxItems'    => static::MAX_PATHS,
							'required'    => true,
						),
						'exclude' => array(
							'description' => \__( 'Files or folders to leave out of the folders in paths, relative to wp-content.', 'a8csp-atlantis' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'maxItems'    => static::MAX_PATHS,
							'default'     => array(),
						),
					),
				),
			)
		);
	}

	// endregion

	// region CALLBACKS

	/**
	 * Permission check: only site admins (or equivalents authenticated via Jetpack-tunneled WordPress.com
	 * calls) may read file hashes. A multisite network shares one wp-content, so there it takes a network
	 * admin: the admin of one site has no claim on the files of the others.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @param \WP_REST_Request $request The REST request (unused; declared for the conventional signature).
	 *
	 * @return true|\WP_Error
	 */
	public function create_item_permissions_check( \WP_REST_Request $request ): true|\WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( ! \current_user_can( \is_multisite() ? 'manage_network_options' : 'manage_options' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				\__( 'You do not have permission to read file hashes.', 'a8csp-atlantis' ),
				array( 'status' => \rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Hashes every file under the requested paths.
	 *
	 * A path that does not exist adds nothing, so the caller reads a missing folder as missing files. An
	 * excluded folder is never opened, so what it holds does not count towards the limits: a deploy leaves
	 * some folders alone, and one full of installed packages would otherwise cost the caller all the rest.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @param \WP_REST_Request $request The REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		// PHP remembers for minutes, across requests, where a symlink led, and would open a file through one that
		// has since become a real folder.
		\clearstatcache( true );
		$root = \realpath( WP_CONTENT_DIR );
		if ( false === $root ) {
			return new \WP_Error( 'a8csp_atlantis_no_content_dir', \__( 'The wp-content folder cannot be read.', 'a8csp-atlantis' ), array( 'status' => 500 ) );
		}

		$normalize = fn( mixed $path ): string|\WP_Error => $this->normalize_path( (string) $path );
		$paths     = \array_map( $normalize, (array) $request->get_param( 'paths' ) );
		$exclude   = \array_map( $normalize, (array) $request->get_param( 'exclude' ) );
		foreach ( \array_filter( \array_merge( $paths, $exclude ), '\is_wp_error' ) as $refusal ) {
			return $refusal;
		}

		$excluded   = \array_fill_keys( \array_filter( $exclude, '\is_string' ), true );
		$seen       = array();
		$found      = array();
		$unreadable = array();
		foreach ( \array_unique( \array_filter( $paths, '\is_string' ) ) as $relative ) {
			$within_limit = $this->is_reachable( $root, $relative, $unreadable ) ? $this->collect( $root, $relative, $excluded, $seen, $found, $unreadable ) : true;
			if ( ! $within_limit ) {
				return new \WP_Error(
					'a8csp_atlantis_too_many_files',
					/* translators: 1: the most files and folders one request may hold, 2: the most bytes, as a size such as "1 GB". */
					\sprintf( \__( 'The paths hold more than %1$d files and folders, or %2$s.', 'a8csp-atlantis' ), static::MAX_FILES, (string) \size_format( static::MAX_BYTES ) ),
					array( 'status' => 400 )
				);
			}
		}

		$files = array();
		\ksort( $found, SORT_STRING );
		foreach ( \array_keys( $found ) as $relative ) {
			$absolute = $root . '/' . $relative;
			$hash     = \is_link( $absolute ) ? $this->hash_link( $absolute ) : $this->hash_file( $absolute );
			if ( null === $hash ) {
				$unreadable[ $relative ] = true;
				continue;
			}
			$files[ $relative ] = $hash;
		}

		return \rest_ensure_response(
			array(
				// An object even when empty, or when a file is named like a number.
				'files'      => (object) $files,
				'unreadable' => \array_map( 'strval', \array_keys( $unreadable ) ),
			)
		);
	}

	// endregion

	// region HELPERS

	/**
	 * Returns a requested path relative to wp-content, refusing any that is not plainly inside it. Uploads
	 * are refused too: they are not code, and their names can be private.
	 *
	 * @param string $path The requested path.
	 *
	 * @return string|\WP_Error
	 */
	private function normalize_path( string $path ): string|\WP_Error {
		$relative = \rtrim( $path, '/' );
		$segments = \explode( '/', $relative );
		// An empty or absolute path has an empty segment.
		if ( \str_contains( $relative, "\0" ) || array() !== \array_intersect( array( '', '.', '..' ), $segments ) || 'uploads' === \strtolower( $segments[0] ) ) {
			return new \WP_Error(
				'a8csp_atlantis_invalid_path',
				/* translators: %s: the requested path. */
				\sprintf( \__( 'The path "%s" is not a code path inside wp-content.', 'a8csp-atlantis' ), $path ),
				array( 'status' => 400 )
			);
		}

		return $relative;
	}

	/**
	 * Whether there is anything at a path, and every folder above it is a real folder that can be entered.
	 *
	 * A symlinked folder is never followed, wherever it leads, and nothing can be said about what a locked
	 * one holds, so a path below either is noted as unreadable rather than taken to be missing.
	 *
	 * @param string              $root       The resolved wp-content folder.
	 * @param string              $relative   The path, relative to wp-content.
	 * @param array<string, bool> $unreadable The paths that could not be read so far, as keys.
	 *
	 * @return bool
	 */
	private function is_reachable( string $root, string $relative, array &$unreadable ): bool {
		$folder = $root;
		foreach ( \array_slice( \explode( '/', $relative ), 0, -1 ) as $segment ) {
			$folder .= '/' . $segment;
			if ( \is_link( $folder ) || ( \is_dir( $folder ) && ! \is_executable( $folder ) ) ) {
				$unreadable[ $relative ] = true;
				return false;
			}
		}

		return \is_link( $root . '/' . $relative ) || \file_exists( $root . '/' . $relative );
	}

	/**
	 * Lists a file, or every file under a folder, without reading any contents. Requested paths may overlap,
	 * so what an earlier one led to is neither walked nor counted again. An excluded path is left out of the
	 * folder that holds it, and a requested one is hashed whatever is excluded.
	 *
	 * @param string              $root       The resolved wp-content folder.
	 * @param string              $relative   The path, relative to wp-content.
	 * @param array<string, bool> $excluded   The files and folders to leave out, as keys.
	 * @param array<string, bool> $seen       The files and folders visited so far, as keys.
	 * @param array<string, int>  $found      The sizes of the files found so far, by path relative to wp-content.
	 * @param array<string, bool> $unreadable The paths that could not be read so far, as keys.
	 *
	 * @return bool False once the request holds more than it may.
	 */
	private function collect( string $root, string $relative, array $excluded, array &$seen, array &$found, array &$unreadable ): bool {
		$pending = \array_diff_key( array( $relative => true ), $seen );
		$bytes   = \array_sum( $found );
		while ( array() !== $pending ) {
			$path     = (string) \array_key_last( $pending );
			$absolute = $root . '/' . $path;
			unset( $pending[ $path ] );
			$seen[ $path ] = true;
			if ( \is_link( $absolute ) || \is_file( $absolute ) ) {
				$found[ $path ] = \is_link( $absolute ) ? 0 : (int) \filesize( $absolute );
				$bytes         += $found[ $path ];
			} else {
				// Something that went away since its folder listed it is no folder either, so it is noted as unreadable.
				$children = $this->children( $absolute, $path, $excluded );
				if ( null === $children ) {
					$unreadable[ $path ] = true;
				}
				$paths    = \array_map( static fn( string $child ): string => $path . '/' . $child, $children ?? array() );
				$pending += \array_diff_key( \array_fill_keys( $paths, true ), $seen );
			}

			if ( \count( $seen ) + \count( $pending ) > static::MAX_FILES || $bytes > static::MAX_BYTES ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Returns the names in a folder that are not excluded, or null when they cannot all be read or reported.
	 * A name that is not UTF-8 would be altered in the JSON answer, and a pipe, socket or device is no folder:
	 * reading one could wait forever.
	 *
	 * Reading stops one name past the limit for a whole request: that many refuse it whatever else it holds,
	 * and a huge folder's names are never all in memory. An excluded name is passed over before it is counted,
	 * or leaving it out afterwards could bring a list that was cut short back under the limit.
	 *
	 * @param string              $folder   The folder's absolute path.
	 * @param string              $relative The folder's path, relative to wp-content.
	 * @param array<string, bool> $excluded The files and folders to leave out, as keys.
	 *
	 * @return string[]|null
	 */
	private function children( string $folder, string $relative, array $excluded ): ?array {
		if ( ! \is_dir( $folder ) || ! \is_readable( $folder ) || ! \is_executable( $folder ) ) {
			return null;
		}

		$names = array();
		try {
			foreach ( new \FilesystemIterator( $folder, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME ) as $path ) {
				$name = \substr( (string) $path, \strlen( $folder ) + 1 );
				if ( 1 !== \preg_match( '//u', $name ) ) {
					return null;
				}
				if ( isset( $excluded[ $relative . '/' . $name ] ) ) {
					continue;
				}
				$names[] = $name;
				if ( \count( $names ) > static::MAX_FILES ) {
					break;
				}
			}
		} catch ( \UnexpectedValueException ) {
			return null;
		}

		return $names;
	}

	/**
	 * Returns the git blob hash of a file's contents.
	 *
	 * @param string $absolute The file's absolute path.
	 *
	 * @return string|null The hash, or null when the file cannot be read or changed while it was.
	 */
	private function hash_file( string $absolute ): ?string {
		$stream = \is_readable( $absolute ) ? \fopen( $absolute, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $stream ) {
			return null;
		}

		$size    = (int) ( \fstat( $stream )['size'] ?? -1 );
		$context = \hash_init( 'sha1' );
		\hash_update( $context, "blob $size\0" );
		$read = \hash_update_stream( $context, $stream );
		\fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $read === $size ? \hash_final( $context ) : null;
	}

	/**
	 * Returns the git blob hash of a symlink, which git stores as its target.
	 *
	 * @param string $absolute The symlink's absolute path.
	 *
	 * @return string|null The hash, or null when the link cannot be read.
	 */
	private function hash_link( string $absolute ): ?string {
		$target = \readlink( $absolute );
		if ( false === $target ) {
			return null;
		}

		return \sha1( 'blob ' . \strlen( $target ) . "\0" . $target );
	}

	// endregion
}
