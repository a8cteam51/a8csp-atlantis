<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher;

defined( 'ABSPATH' ) || exit;

/**
 * Describes the current request for the log: the URL, how it was made and what was sent.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
final class RequestSnapshot {
	// region FIELDS AND CONSTANTS

	/**
	 * The most of a request body that is read, in bytes.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const MAX_BODY_BYTES = 262144;

	/**
	 * The most of a URL, referring path or user agent that is stored, in bytes.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const MAX_HEADER_BYTES = 1024;

	// endregion

	// region METHODS

	/**
	 * Describes the current request: where it went, how, and what was sent.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array<string, string> $auth   How the watched user authenticated.
	 * @param   int                   $events The number of entries recorded during the request.
	 *
	 * @return  array<string, mixed>
	 */
	public static function capture( array $auth, int $events ): array {
		$type = self::get_request_type();
		if ( 'cli' === $type ) {
			return array(
				'type'    => $type,
				'command' => self::get_cli_command(),
				'events'  => $events,
			);
		}

		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Read for the record only, and stored through Sanitizer::value().
		$query = wp_unslash( $_GET );
		$path  = (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );

		$request = array(
			'type'        => $type,
			'method'      => (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ),
			'url'         => Sanitizer::cut( ( is_ssl() ? 'https://' : 'http://' ) . (string) wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) . $path, self::MAX_HEADER_BYTES ),
			'query'       => Sanitizer::value( $query ),
			'status'      => (int) http_response_code(),
			'referer'     => Sanitizer::cut( (string) wp_parse_url( (string) wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ), PHP_URL_PATH ), self::MAX_HEADER_BYTES ),
			'auth'        => $auth,
			'body'        => self::get_request_body(),
			'files'       => array_keys( $_FILES ),
			'duration_ms' => (int) round( ( microtime( true ) - (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) ) ) * 1000 ),
			'events'      => $events,
		);
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput

		return array_filter( $request + self::capture_origin(), static fn( mixed $value ): bool => '' !== $value && array() !== $value );
	}

	/**
	 * Says where the current request came from: the IP address and the user agent.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  array{ip: string, user_agent: string}
	 */
	public static function capture_origin(): array {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- Read for the record only, and cut to length.
		return array(
			'ip'         => Sanitizer::cut( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ), 64 ),
			'user_agent' => Sanitizer::cut( (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ), self::MAX_HEADER_BYTES ),
		);
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput
	}

	/**
	 * Describes a request made by somebody else, during which the watched user was made the
	 * current user for a while. What that person sent, and where from, is theirs and is left out.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int $events The number of entries recorded during the request.
	 *
	 * @return  array<string, mixed>
	 */
	public static function capture_for_another_user( int $events ): array {
		return array(
			'type'         => self::get_request_type(),
			'made_by_user' => get_current_user_id(),
			'note'         => 'The watched user was made the current user for part of a request made by somebody else.',
			'events'       => $events,
		);
	}

	/**
	 * Checks whether the request is one a browser makes on its own while a wp-admin screen is
	 * left open. Such a request is only worth recording if it changed something.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  bool
	 */
	public static function is_background_noise(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- Read to recognise the request only.
		return wp_doing_ajax() && 'heartbeat' === ( $_POST['action'] ?? '' );
	}

	/**
	 * Returns the kind of request this is.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  string
	 */
	private static function get_request_type(): string {
		return match ( true ) {
			defined( 'WP_CLI' ) && constant( 'WP_CLI' )                 => 'cli',
			wp_doing_cron()                                             => 'cron',
			defined( 'REST_REQUEST' ) && constant( 'REST_REQUEST' )     => 'rest',
			defined( 'XMLRPC_REQUEST' ) && constant( 'XMLRPC_REQUEST' ) => 'xmlrpc',
			wp_doing_ajax()                                             => 'ajax',
			is_admin()                                                  => 'admin',
			'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' )            => 'login',
			default                                                     => 'front',
		};
	}

	/**
	 * Returns the WP-CLI command line of the current process, with recognisable secrets hidden.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  string
	 */
	private static function get_cli_command(): string {
		return self::describe_command( array_map( 'strval', array_slice( (array) ( $GLOBALS['argv'] ?? array() ), 1 ) ) );
	}

	/**
	 * Returns a command line with the secrets that can be recognised hidden: the value of a
	 * secret-looking flag, a secret inside JSON passed as a value, and whatever follows a
	 * secret-looking name, as in `wp option update some_api_key <value>`. Code passed to
	 * `wp eval` cannot be checked.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string[] $arguments The arguments, without the name of the program.
	 *
	 * @return  string
	 */
	public static function describe_command( array $arguments ): string {
		$hide = false;

		foreach ( $arguments as $index => $argument ) {
			$flag = str_starts_with( $argument, '--' ) ? explode( '=', $argument, 2 ) : array();
			if ( 2 === count( $flag ) ) {
				$arguments[ $index ] = $flag[0] . '=' . self::describe_argument( $flag[1], $flag[0] );
				continue;
			}

			$arguments[ $index ] = $hide ? Sanitizer::REDACTED : self::describe_argument( $argument );
			$hide                = $hide || ( array() === $flag && Sanitizer::is_sensitive_key( $argument ) );
		}

		return implode( ' ', $arguments );
	}

	/**
	 * Returns one argument of a command line as it is stored.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $argument The argument, or the value of a flag.
	 * @param   string $name     The name of the flag the value belongs to, if any.
	 *
	 * @return  string
	 */
	private static function describe_argument( string $argument, string $name = '' ): string {
		$stored = Sanitizer::value( $argument, $name );

		return is_string( $stored ) ? $stored : '[long argument]';
	}

	/**
	 * Returns what was sent in the request body: the form fields, or the decoded JSON.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  mixed
	 */
	private static function get_request_body(): mixed {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Read for the record only, and stored through Sanitizer::value().
		if ( array() !== $_POST ) {
			return Sanitizer::value( wp_unslash( $_POST ) );
		}

		$content_type = (string) wp_unslash( $_SERVER['CONTENT_TYPE'] ?? '' );
		$length       = (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 );
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput

		$body = (string) file_get_contents( 'php://input', false, null, 0, self::MAX_BODY_BYTES );
		if ( '' === $body ) {
			return '';
		}

		$decoded = json_decode( $body, true );
		if ( null !== $decoded ) {
			return Sanitizer::value( $decoded );
		}

		// Not JSON, or too long to have been read whole: say what it was rather than store it raw,
		// since nothing in it can be checked for secrets.
		return sprintf( '[%d bytes of %s]', max( $length, strlen( $body ) ), '' === $content_type ? 'unknown content' : $content_type );
	}

	// endregion
}
