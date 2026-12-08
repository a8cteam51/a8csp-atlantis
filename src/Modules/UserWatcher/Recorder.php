<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher;

defined( 'ABSPATH' ) || exit;

/**
 * Notices when the watched user is behind the current request, collects what they do, and writes
 * it to the log table.
 *
 * Requests from anyone else cost a handful of hook registrations and one comparison: the
 * listeners that do the real work are only registered once the watched user is seen.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class Recorder {
	// region FIELDS AND CONSTANTS

	/**
	 * The listeners registered once the watched user is seen.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var array<int, class-string<Listeners\AbstractListener>>
	 */
	private const LISTENERS = array(
		Listeners\Options::class,
		Listeners\Meta::class,
		Listeners\Content::class,
		Listeners\Users::class,
		Listeners\Site::class,
	);

	/**
	 * The number of collected entries at which they are written out without waiting for the end
	 * of the request, so that a bulk operation cannot exhaust memory.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const FLUSH_AT = 100;

	/**
	 * The most failed attempts to log in as the watched user that are recorded in an hour. Anyone
	 * can make such an attempt, so without a limit anyone could fill the log.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const FAILED_LOGINS_PER_HOUR = 20;

	/**
	 * An identifier shared by every entry written during this request.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	private string $request_id;

	/**
	 * The table to write to, fixed at the start so that a later `switch_to_blog()` cannot move it.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	private string $table_name;

	/**
	 * Whether the watched user has been seen during this request.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var bool
	 */
	private bool $seen = false;

	/**
	 * Whether the watched user logged out during this request.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var bool
	 */
	private bool $logged_out = false;

	/**
	 * Whether the watched user logged in during this request. Logging in does not make the user
	 * the current user until the next request.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var bool
	 */
	private bool $logged_in = false;

	/**
	 * The site the request started on, on a multisite network.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private int $blog_id;

	/**
	 * Entries waiting to be written.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var array<int, array<string, string|int>>
	 */
	private array $buffer = array();

	/**
	 * The number of entries recorded during this request.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private int $recorded = 0;

	/**
	 * How the watched user authenticated, when that is known.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var array<string, string>
	 */
	private array $auth = array();

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int $user_id The ID of the watched user.
	 */
	public function __construct( private int $user_id ) {
		$this->request_id = bin2hex( random_bytes( 8 ) );
		$this->table_name = LogTable::get_table_name();
		$this->blog_id    = get_current_blog_id();
	}

	// endregion

	// region METHODS

	/**
	 * Registers the hooks that notice the watched user.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public function initialize(): void {
		add_action( 'set_current_user', self::guard( $this->maybe_start( ... ) ), 0 );
		add_action( 'application_password_did_authenticate', self::guard( $this->note_application_password( ... ) ), 10, 2 );
		add_action( 'wp_login', self::guard( $this->record_login( ... ) ), 10, 2 );
		add_action( 'wp_login_failed', self::guard( $this->record_failed_login( ... ) ), 10, 2 );
		add_action( 'wp_logout', self::guard( $this->record_logout( ... ) ) );
		add_action( 'after_password_reset', self::guard( $this->record_password_reset( ... ) ) );

		add_action( 'shutdown', self::guard( $this->finish( ... ) ), PHP_INT_MAX );

		( new SettingsWatch( $this, $this->user_id ) )->register();

		// Another plugin may have set the current user before this one loaded.
		$this->maybe_start();
	}

	/**
	 * Wraps a hook callback so that nothing it throws can break the request being recorded.
	 *
	 * Other code sometimes fires a core hook with arguments missing or of the wrong type. Recording
	 * is then skipped for that one call, the first argument is handed back so that a filter keeps
	 * its value, and the failure goes to the PHP error log.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   \Closure $callback The hook callback.
	 *
	 * @return  \Closure
	 */
	public static function guard( \Closure $callback ): \Closure {
		// Called through reflection so that the arguments are coerced as they are when WordPress
		// calls a callback itself. A direct call from this file would be a strict one, and would
		// refuse the numeric strings that core passes for many IDs.
		$reflection = new \ReflectionFunction( $callback );

		return static function ( mixed ...$arguments ) use ( $reflection ): mixed {
			try {
				return $reflection->invokeArgs( $arguments );
			} catch ( \Throwable $throwable ) {
				error_log( '[A8CSP Atlantis] User Watcher could not record ' . current_filter() . ': ' . $throwable->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

				return $arguments[0] ?? null;
			}
		};
	}

	/**
	 * Checks whether the watched user is the current user right now.
	 *
	 * Reads the global rather than calling `wp_get_current_user()`, which would make WordPress
	 * work out who the user is earlier than it otherwise would.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  bool
	 */
	public function is_watching(): bool {
		$user = $GLOBALS['current_user'] ?? null;

		return $user instanceof \WP_User && $this->user_id === (int) $user->ID;
	}

	/**
	 * Records something the watched user did. Ignored when someone else is the current user.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string               $event       What happened, e.g. `option.updated`.
	 * @param   string               $object_type The kind of thing it happened to, e.g. `option`.
	 * @param   string|int           $object_id   Which one, e.g. the option name or the post ID.
	 * @param   array<string, mixed> $data        The detail. Values must already be sanitized.
	 *
	 * @return  void
	 */
	public function record( string $event, string $object_type = '', string|int $object_id = '', array $data = array() ): void {
		if ( $this->is_watching() ) {
			$this->add( $event, $object_type, $object_id, $data );
		}
	}

	/**
	 * Records something whoever the current user is. For the few things that concern the watched
	 * user without being done by them, such as a change to the watching itself.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string               $event       What happened.
	 * @param   string               $object_type The kind of thing it happened to.
	 * @param   string|int           $object_id   Which one.
	 * @param   array<string, mixed> $data        The detail. Values must already be sanitized.
	 *
	 * @return  void
	 */
	public function note( string $event, string $object_type = '', string|int $object_id = '', array $data = array() ): void {
		$this->add( $event, $object_type, $object_id, $data );
	}

	/**
	 * Writes the collected entries to the log table.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public function flush(): void {
		if ( array() === $this->buffer ) {
			return;
		}

		$rows         = $this->buffer;
		$this->buffer = array();

		LogTable::insert_rows( $this->table_name, $rows );
	}

	// endregion

	// region HOOKS

	/**
	 * Writes out what was collected, then records the request itself, at the end of a request the
	 * watched user was seen in.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public function finish(): void {
		// What was collected is written first, so that nothing that goes wrong while describing
		// the request can lose it.
		$this->flush();

		if ( ! $this->seen ) {
			return;
		}

		// Some code makes another user the current one for a moment, to send them an email in
		// their own language for instance. If that is all that happened, the request is somebody
		// else's: it is recorded only if something was done meanwhile, and then without the
		// details of the person who made it. A request of the watched user's own is always
		// recorded, unless it is one a browser makes by itself and nothing came of it.
		$own_request = $this->is_watching() || $this->logged_in || $this->logged_out;
		$worthwhile  = $own_request ? ! RequestSnapshot::is_background_noise() : false;
		if ( 0 === $this->recorded && ! $worthwhile ) {
			return;
		}

		$this->add( 'request', 'request', $this->request_id, $own_request ? RequestSnapshot::capture( $this->get_auth(), $this->recorded ) : RequestSnapshot::capture_for_another_user( $this->recorded ) );
		$this->flush();
	}

	/**
	 * Starts recording as soon as the watched user becomes the current user.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	private function maybe_start(): void {
		if ( $this->is_watching() ) {
			$this->start();
		}
	}

	/**
	 * Remembers which application password the watched user authenticated with.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   \WP_User             $user The user who authenticated.
	 * @param   array<string, mixed> $item The application password that was used.
	 *
	 * @return  void
	 */
	private function note_application_password( \WP_User $user, array $item ): void {
		if ( $this->user_id !== (int) $user->ID ) {
			return;
		}

		$this->auth = array(
			'method' => 'application_password',
			'name'   => (string) ( $item['name'] ?? '' ),
			'uuid'   => (string) ( $item['uuid'] ?? '' ),
		);
	}

	/**
	 * Records the watched user logging in.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string   $user_login The username.
	 * @param   \WP_User $user       The user who logged in.
	 *
	 * @return  void
	 */
	private function record_login( string $user_login, \WP_User $user ): void {
		if ( $this->user_id !== (int) $user->ID ) {
			return;
		}

		$this->start();
		$this->logged_in = true;
		$this->add( 'auth.login', 'user', $this->user_id, array( 'user_login' => $user_login ) );
	}

	/**
	 * Records a failed attempt to log in as the watched user.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string         $username The username or email address that was tried.
	 * @param   \WP_Error|null $error    Why the attempt failed.
	 *
	 * @return  void
	 */
	private function record_failed_login( string $username, ?\WP_Error $error = null ): void {
		$user = get_userdata( $this->user_id );
		if ( false === $user || ! in_array( strtolower( $username ), array( strtolower( $user->user_login ), strtolower( $user->user_email ) ), true ) ) {
			return;
		}
		if ( self::FAILED_LOGINS_PER_HOUR <= LogTable::count_recent( 'auth.login_failed', HOUR_IN_SECONDS ) ) {
			return;
		}

		// Whoever is trying is not the watched user, so the request is not recorded: only that an
		// attempt was made, and from where.
		$this->add( 'auth.login_failed', 'user', $this->user_id, array( 'error' => null === $error ? '' : (string) $error->get_error_code() ) + RequestSnapshot::capture_origin() );
	}

	/**
	 * Records the watched user logging out.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int $user_id The ID of the user who logged out.
	 *
	 * @return  void
	 */
	private function record_logout( int $user_id ): void {
		if ( $this->user_id !== $user_id ) {
			return;
		}

		$this->start();
		$this->logged_out = true;
		$this->add( 'auth.logout', 'user', $this->user_id );
	}

	/**
	 * Records the watched user's password being reset through the "Lost your password?" link.
	 * Nobody is logged in when that happens.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   \WP_User $user The user whose password was reset.
	 *
	 * @return  void
	 */
	private function record_password_reset( \WP_User $user ): void {
		if ( $this->user_id === (int) $user->ID ) {
			$this->add( 'user.password_reset', 'user', $this->user_id, RequestSnapshot::capture_origin() );
		}
	}

	// endregion

	// region HELPERS

	/**
	 * Marks the request as one to record and registers the listeners.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	private function start(): void {
		if ( $this->seen ) {
			return;
		}

		$this->seen = true;

		foreach ( self::LISTENERS as $listener ) {
			( new $listener( $this ) )->register();
		}
	}

	/**
	 * Adds an entry without checking who the current user is.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string               $event       What happened.
	 * @param   string               $object_type The kind of thing it happened to.
	 * @param   string|int           $object_id   Which one.
	 * @param   array<string, mixed> $data        The detail.
	 *
	 * @return  void
	 */
	private function add( string $event, string $object_type, string|int $object_id, array $data = array() ): void {
		if ( is_multisite() && get_current_blog_id() !== $this->blog_id ) {
			$data['blog_id'] = get_current_blog_id();
		}

		// Slashes are left as they are so that paths can be searched for, and a value that cannot
		// be encoded costs only itself, not the entry.
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR );

		$this->buffer[] = array(
			'request_id'  => $this->request_id,
			'user_id'     => $this->user_id,
			'event'       => substr( $event, 0, 64 ),
			'object_type' => substr( $object_type, 0, 32 ),
			// Control characters are removed: the ID is printed as it is by the `log` command.
			'object_id'   => mb_substr( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $object_id ), 0, 191 ),
			'data'        => false === $json ? '{}' : $json,
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
		);
		++$this->recorded;

		if ( self::FLUSH_AT <= count( $this->buffer ) ) {
			$this->flush();
		}
	}

	/**
	 * Returns how the watched user authenticated.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  array<string, string>
	 */
	private function get_auth(): array {
		if ( array() !== $this->auth ) {
			return $this->auth;
		}

		return array( 'method' => defined( 'LOGGED_IN_COOKIE' ) && isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) ? 'cookie' : 'other' );
	}

	// endregion
}
