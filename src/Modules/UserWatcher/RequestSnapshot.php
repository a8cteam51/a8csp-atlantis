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
			'url'         => ( is_ssl() ? 'https://' : 'http://' ) . (string) wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) . $path,
			'query'       => Sanitizer::value( $query ),
			'status'      => (int) http_response_code(),
			'ip'          => (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ),
			'user_agent'  => Sanitizer::value( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ),
			'referer'     => (string) wp_parse_url( (string) wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ), PHP_URL_PATH ),
			'auth'        => $auth,
			'body'        => self::get_request_body(),
			'files'       => array_keys( $_FILES ),
			'duration_ms' => (int) round( ( microtime( true ) - (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) ) ) * 1000 ),
			'events'      => $events,
		);
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput

		return array_filter( $request, static fn( mixed $value ): bool => '' !== $value && array() !== $value );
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
	 * Returns the WP-CLI command line, with the values of secret-looking flags hidden.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  string
	 */
	private static function get_cli_command(): string {
		$arguments = array_slice( (array) ( $GLOBALS['argv'] ?? array() ), 1 );

		foreach ( $arguments as $index => $argument ) {
			$flag = explode( '=', (string) $argument, 2 );
			if ( 2 === count( $flag ) && Sanitizer::is_sensitive_key( $flag[0] ) ) {
				$arguments[ $index ] = $flag[0] . '=' . Sanitizer::REDACTED;
			}
		}

		return implode( ' ', $arguments );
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
