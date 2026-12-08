<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher;

defined( 'ABSPATH' ) || exit;

/**
 * Prepares values for storage in the log: hides secrets and caps the size.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
final class Sanitizer {
	// region FIELDS AND CONSTANTS

	/**
	 * What a hidden value is replaced with.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	public const REDACTED = '[redacted]';

	/**
	 * The largest JSON-encoded value stored whole, in bytes. Anything bigger is stored as a
	 * preview of this length with the full length and a hash.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	public const MAX_BYTES = 16384;

	/**
	 * Matches the names of options, meta keys, form fields and array keys whose values are secrets.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	private const SENSITIVE_KEY_PATTERN = '/pass|pwd|secret|token|nonce|salt|authorization|cookie|auth[_-]?key|logged[_-]?in[_-]?key|api[_-]?key|private[_-]?key|consumer[_-]?key|license[_-]?key|credential|card[_-]?number|cvc|cvv/i';

	// endregion

	// region METHODS

	/**
	 * Checks whether a key names a secret.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $key The option name, meta key, field name or array key.
	 *
	 * @return  bool
	 */
	public static function is_sensitive_key( string $key ): bool {
		return 1 === preg_match( self::SENSITIVE_KEY_PATTERN, $key );
	}

	/**
	 * Returns a value that is safe to store: secrets hidden, objects turned into arrays, and
	 * anything too large replaced with a preview.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   mixed  $value The value to store.
	 * @param   string $key   The name the value is stored under, if it has one.
	 *
	 * @return  mixed
	 */
	public static function value( mixed $value, string $key = '' ): mixed {
		if ( '' !== $key && self::is_sensitive_key( $key ) ) {
			return self::REDACTED;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}

		$json = wp_json_encode( $value );
		if ( false === $json ) {
			return '[' . gettype( $value ) . ' that could not be encoded]';
		}

		// Decoding gives plain arrays and valid UTF-8 whatever went in.
		$value = self::redact( json_decode( $json, true ) );
		if ( strlen( $json ) <= self::MAX_BYTES ) {
			return $value;
		}

		// The preview is cut from the redacted copy so that it cannot leak a secret.
		$redacted_json = (string) wp_json_encode( $value );

		return array(
			'truncated' => true,
			'bytes'     => strlen( $redacted_json ),
			'sha1'      => sha1( $redacted_json ),
			'preview'   => mb_strcut( $redacted_json, 0, self::MAX_BYTES, 'UTF-8' ),
		);
	}

	/**
	 * Hides the values of secret-looking keys anywhere inside an array.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   mixed $value The decoded value.
	 *
	 * @return  mixed
	 */
	private static function redact( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		foreach ( $value as $key => $item ) {
			$value[ $key ] = is_string( $key ) && self::is_sensitive_key( $key ) ? self::REDACTED : self::redact( $item );
		}

		return $value;
	}

	// endregion
}
