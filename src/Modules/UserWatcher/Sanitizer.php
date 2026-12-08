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
	 * The most bytes of one piece of text that are stored. Anything longer is stored as a preview
	 * of this length with the full length and a hash.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	public const MAX_BYTES = 16384;

	/**
	 * The most bytes of text stored for one value, counting everything inside it. Once they are
	 * used up, the pieces of text that follow keep their length and hash but lose their preview.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const MAX_VALUE_BYTES = 65536;

	/**
	 * The most array items stored for one value, counting everything inside it.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const MAX_ITEMS = 500;

	/**
	 * How deep into a nested value the sanitizer goes.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const MAX_DEPTH = 12;

	/**
	 * The most fields of a value that are kept by name whatever else runs out.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const MAX_FIELDS = 2000;

	/**
	 * The most items looked at inside one piece of text that is JSON.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const MAX_JSON_ITEMS = 5000;

	/**
	 * The longest text that is checked for being JSON with secrets inside, in bytes.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const MAX_JSON_BYTES = 262144;

	/**
	 * Matches the names of options, meta keys, form fields and array keys whose values are secrets.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	private const SENSITIVE_KEY_PATTERN = '/pass|pwd|secret|token|nonce|salt|authorization|cookie|credential|signature|hmac|authcode|licen[cs]e|cvc|cvv|csc|(?:auth|logged[_-]?in|api|private|consumer|encryption|signing|access|activation|rp|confirm|reset)[_-]?key|(?:card|account)[_-]?number/i';

	/**
	 * The array keys that hold the name of a setting when it is sent as a name and a value side
	 * by side, as custom fields and many settings screens do.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string[]
	 */
	private const NAME_KEYS = array( 'key', 'name', 'id', 'option', 'option_name', 'meta_key', 'metakeyinput', 'metakeyselect' );

	/**
	 * The array keys that hold the value that goes with such a name.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string[]
	 */
	private const VALUE_KEYS = array( 'value', 'option_value', 'meta_value', 'metavalue' );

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
	 * Returns a value that is safe to store: secrets hidden, objects turned into arrays, and long
	 * text replaced with a preview.
	 *
	 * Each piece of text is cut on its own and every array key is kept, so that one large field
	 * cannot push the others out of the record.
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

		$bytes = self::MAX_VALUE_BYTES;
		$items = self::MAX_ITEMS;

		return self::clean( $value, 0, $bytes, $items );
	}

	/**
	 * Cuts text to a number of bytes without splitting a character.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $text  The text.
	 * @param   int    $bytes The most bytes to keep.
	 *
	 * @return  string
	 */
	public static function cut( string $text, int $bytes ): string {
		if ( strlen( $text ) <= $bytes ) {
			return $text;
		}

		// Without the extension a character may be split; it is replaced when the entry is encoded.
		return function_exists( 'mb_strcut' ) ? mb_strcut( $text, 0, $bytes, 'UTF-8' ) : substr( $text, 0, $bytes );
	}

	// endregion

	// region HELPERS

	/**
	 * Makes one value, and everything inside it, safe to store.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   mixed $value The value.
	 * @param   int   $depth How deeply nested the value is.
	 * @param   int   $bytes The bytes of text that may still be stored. Reduced as they are used.
	 * @param   int   $items The array items that may still be stored. Reduced as they are used.
	 *
	 * @return  mixed
	 */
	private static function clean( mixed $value, int $depth, int &$bytes, int &$items ): mixed {
		if ( is_string( $value ) ) {
			return self::clean_text( $value, $depth, $bytes );
		}
		if ( is_object( $value ) ) {
			$value = $value instanceof \JsonSerializable ? $value->jsonSerialize() : get_object_vars( $value );
			$value = is_object( $value ) ? get_object_vars( $value ) : $value;
		}
		if ( is_array( $value ) ) {
			return self::MAX_DEPTH <= $depth ? '[nested too deeply to store]' : self::clean_array( $value, $depth, $bytes, $items );
		}

		return null === $value || is_scalar( $value ) ? $value : '[' . gettype( $value ) . ']';
	}

	/**
	 * Makes an array safe to store, keeping every key until the limit on items is reached.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array<int|string, mixed> $values The array.
	 * @param   int                      $depth  How deeply nested the array is.
	 * @param   int                      $bytes  The bytes of text that may still be stored. Reduced as they are used.
	 * @param   int                      $items  The array items that may still be stored. Reduced as they are used.
	 *
	 * @return  array<int|string, mixed>
	 */
	private static function clean_array( array $values, int $depth, int &$bytes, int &$items ): array {
		$clean = array();

		foreach ( $values as $key => $item ) {
			// The fields of the value itself are all kept, by name at least, up to a generous
			// number: what runs out is the room for what is nested inside them.
			$kept = 0 === $depth && self::MAX_FIELDS > count( $clean );
			if ( 0 >= $items && ! $kept ) {
				$clean['[items left out]'] = count( $values ) - count( $clean );
				break;
			}

			$key           = is_string( $key ) ? self::cut( $key, 191 ) : $key;
			$clean[ $key ] = self::clean_item( $key, $item, $depth, $bytes, $items );
		}

		return self::hide_named_values( $clean );
	}

	/**
	 * Makes one item of an array safe to store.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int|string $key   The item's key.
	 * @param   mixed      $item  The item.
	 * @param   int        $depth How deeply nested the array is.
	 * @param   int        $bytes The bytes of text that may still be stored. Reduced as they are used.
	 * @param   int        $items The array items that may still be stored. Reduced as they are used.
	 *
	 * @return  mixed
	 */
	private static function clean_item( int|string $key, mixed $item, int $depth, int &$bytes, int &$items ): mixed {
		if ( is_string( $key ) && self::is_sensitive_key( $key ) ) {
			return self::REDACTED;
		}

		// With no room left, a field is still kept by name, and so is its value unless it is a
		// list or an object, which is where the room goes.
		if ( 0 >= $items && ( is_array( $item ) || is_object( $item ) ) ) {
			return '[left out: too many items]';
		}
		--$items;

		return self::clean( $item, $depth + 1, $bytes, $items );
	}

	/**
	 * Makes a piece of text safe to store.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $text  The text.
	 * @param   int    $depth How deeply nested the text is.
	 * @param   int    $bytes The bytes of text that may still be stored. Reduced as they are used.
	 *
	 * @return  string|array<string, mixed>
	 */
	private static function clean_text( string $text, int $depth, int &$bytes ): string|array {
		$length = strlen( $text );
		$hash   = sha1( $text );

		// JSON that cannot be looked inside gets no preview, since a secret could be in it.
		$checked = 1 === preg_match( '/^\s*[{\[]/', $text ) ? self::hide_in_json( $text, $depth ) : $text;
		$preview = null === $checked ? 0 : max( 0, min( self::MAX_BYTES, $bytes ) );
		$text    = $checked ?? $text;

		if ( strlen( $text ) <= $preview ) {
			$bytes -= strlen( $text );

			return $text;
		}

		$bytes -= $preview;

		return array(
			'truncated' => true,
			'bytes'     => $length,
			'sha1'      => $hash,
		) + ( 0 < $preview ? array( 'preview' => self::cut( $text, $preview ) ) : array() );
	}

	/**
	 * Hides the secrets inside text that is JSON. Settings are often sent or stored that way, and
	 * a secret in it would otherwise be stored under a name nothing recognises.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $text  The text, which may be JSON.
	 * @param   int    $depth How deeply nested the text is.
	 *
	 * @return  string|null The text as it was if it is not JSON or nothing in it had to be hidden, the JSON again
	 *                      without the secrets, or null if it is too long or too large to have been looked through.
	 */
	private static function hide_in_json( string $text, int $depth ): ?string {
		if ( self::MAX_JSON_BYTES < strlen( $text ) || self::MAX_DEPTH <= $depth ) {
			return null;
		}

		$decoded = json_decode( $text, true );
		if ( ! is_array( $decoded ) ) {
			return $text;
		}

		$bytes  = PHP_INT_MAX;
		$items  = self::MAX_JSON_ITEMS;
		$hidden = self::clean( $decoded, $depth + 1, $bytes, $items );
		if ( 0 >= $items ) {
			return null;
		}

		return $hidden === $decoded ? $text : (string) wp_json_encode( $hidden, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}

	/**
	 * Hides values that sit beside a secret-looking name rather than under it: a custom field
	 * sent as a `key` and a `value`, for instance, or the `key` of a password reset link.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array<int|string, mixed> $values The array, already cleaned.
	 *
	 * @return  array<int|string, mixed>
	 */
	private static function hide_named_values( array $values ): array {
		if ( isset( $values['key'], $values['login'] ) ) {
			$values['key'] = self::REDACTED;
		}

		foreach ( self::NAME_KEYS as $name_key ) {
			if ( ! isset( $values[ $name_key ] ) || ! is_string( $values[ $name_key ] ) || ! self::is_sensitive_key( $values[ $name_key ] ) ) {
				continue;
			}

			foreach ( self::VALUE_KEYS as $value_key ) {
				if ( array_key_exists( $value_key, $values ) ) {
					$values[ $value_key ] = self::REDACTED;
				}
			}
		}

		return $values;
	}

	// endregion
}
