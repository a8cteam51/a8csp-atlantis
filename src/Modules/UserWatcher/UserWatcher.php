<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher;

use A8C\SpecialProjects\Atlantis\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

/**
 * User Watcher module.
 *
 * Keeps a detailed audit log of everything one chosen user account does on the site: the URLs it
 * requests, the options, content, users, plugins and themes it changes, and so on. It is meant
 * for an account that is handed to an automated agent, where the site's owner wants a record of
 * what the agent did.
 *
 * The module is off by default and records nothing until a user has been chosen.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class UserWatcher extends AbstractModule {
	// region FIELDS AND CONSTANTS

	/**
	 * The module's human-readable name. Drives the settings option key.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	private const NAME = 'User Watcher';

	/**
	 * The number of days log entries are kept for unless the setting says otherwise.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	public const DEFAULT_RETENTION_DAYS = 90;

	/**
	 * The scheduled event that deletes old entries.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	public const PRUNE_HOOK = 'a8csp_atlantis_user_watcher_prune';

	/**
	 * Whether the module is in the middle of forgetting a watched user who has been deleted.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var bool
	 */
	private static bool $forgetting = false;

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function get_name(): string {
		return self::NAME;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function get_description(): string {
		return __( 'Keeps a detailed audit log of everything one chosen user account does on this site: the URLs it requests and the options, content, users, plugins and themes it changes. Meant for an account used by an automated agent. Off by default.', 'a8csp-atlantis' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Refuses to switch the module on before a user has been chosen.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function set_enabled( bool $enabled ): true|\WP_Error {
		if ( self::is_locked() ) {
			return self::refuse( $enabled ? 'enable' : 'disable' );
		}
		if ( $enabled && null === self::get_watched_user() ) {
			return new \WP_Error(
				'a8csp_atlantis_no_watched_user',
				__( 'Select a user to watch before enabling the User Watcher module.', 'a8csp-atlantis' )
			);
		}

		return parent::set_enabled( $enabled );
	}

	/**
	 * {@inheritDoc}
	 *
	 * The log screen is registered whether or not the module is on, so that what was recorded
	 * stays readable after the module is switched off.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function maybe_initialize(): void {
		( new LogScreen() )->initialize();

		// Old entries are deleted by a scheduled event whether or not the module is still on, so
		// that what was recorded does not outlive the time it was meant to be kept for.
		add_action( self::PRUNE_HOOK, array( self::class, 'prune' ) );

		// A deleted user is forgotten even while the module is off, so that switching it back on
		// cannot start watching whoever is given the same ID next.
		add_action( 'deleted_user', array( self::class, 'stop_watching_deleted_user' ) );

		parent::maybe_initialize();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	protected function initialize(): void {
		// Only the ID is read here, so that requests by everyone else do not pay for loading the
		// user. If the user has been deleted the ID matches nobody and nothing is recorded; the
		// settings screen and `wp atlantis module user-watcher status` both say so.
		$settings = a8csp_atlantis_get_module_settings( self::NAME );
		$user_id  = absint( $settings['user_id'] ?? 0 );
		if ( 0 === $user_id ) {
			return;
		}

		add_action( 'init', array( self::class, 'prepare_log' ) );

		( new Recorder( $user_id ) )->initialize();
	}

	/**
	 * {@inheritDoc}
	 *
	 * Unlike the other modules, this one starts switched off.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function maybe_set_default_settings(): void {
		$settings_key = a8csp_atlantis_generate_module_settings_key( self::NAME );

		if ( null === get_option( $settings_key, null ) ) {
			update_option( $settings_key, array( 'enabled' => '0' ) );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * Adds the user to watch and the number of days entries are kept for.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function register_settings(): void {
		( new SettingsScreen( $this ) )->register();
	}

	// endregion

	// region METHODS

	/**
	 * Returns the user being watched, or null when none is chosen or the chosen one is gone.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  \WP_User|null
	 */
	public static function get_watched_user(): ?\WP_User {
		$settings = a8csp_atlantis_get_module_settings( self::NAME );
		$user_id  = absint( $settings['user_id'] ?? 0 );
		$user     = 0 === $user_id ? false : get_userdata( $user_id );

		return false === $user ? null : $user;
	}

	/**
	 * Returns the name of the option the module's settings are stored in.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  string
	 */
	public static function get_option_name(): string {
		return a8csp_atlantis_generate_module_settings_key( self::NAME );
	}

	/**
	 * Creates the log table if it is not there yet, and schedules the deleting of old entries.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public static function prepare_log(): void {
		LogTable::maybe_create_table();

		if ( false === wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK );
		}
	}

	/**
	 * Deletes the entries that are older than the number of days they are kept for.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public static function prune(): void {
		$days = self::get_retention_days();
		if ( 0 < $days ) {
			LogTable::delete_older_than( $days, 20.0 );
		}
	}

	/**
	 * Stops watching when the watched user is deleted, and switches the module off. Otherwise a
	 * database that hands the same ID to the next new user would have that person watched.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int|string $user_id The ID of the user who was deleted.
	 *
	 * @return  void
	 */
	public static function stop_watching_deleted_user( int|string $user_id ): void {
		$settings = a8csp_atlantis_get_module_settings( self::NAME );
		if ( absint( $settings['user_id'] ?? 0 ) !== (int) $user_id ) {
			return;
		}

		$settings['user_id'] = 0;
		$settings['enabled'] = '0';

		// The watched user may be the one deleting the account, which is otherwise refused.
		self::$forgetting = true;
		try {
			update_option( self::get_option_name(), $settings );
		} finally {
			self::$forgetting = false;
		}
	}

	/**
	 * Checks whether the module is forgetting a watched user who has been deleted.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  bool
	 */
	public static function is_forgetting_user(): bool {
		return self::$forgetting;
	}

	/**
	 * Checks whether the settings are locked for the current user: the module is on and the
	 * current user is the one being watched. The account being watched cannot switch the watching
	 * off, choose somebody else, or change how long entries are kept.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  bool
	 */
	public static function is_locked(): bool {
		$settings = a8csp_atlantis_get_module_settings( self::NAME );
		$user_id  = absint( $settings['user_id'] ?? 0 );
		$user     = $GLOBALS['current_user'] ?? null;

		return '1' === (string) ( $settings['enabled'] ?? '0' ) && 0 !== $user_id && $user instanceof \WP_User && (int) $user->ID === $user_id;
	}

	/**
	 * Refuses the watched account a change to the watching: has the attempt recorded, and returns
	 * the error to give back.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $attempted A word for what was tried, e.g. `disable`.
	 *
	 * @return  \WP_Error
	 */
	public static function refuse( string $attempted ): \WP_Error {
		do_action( 'a8csp_atlantis_user_watcher_change_refused', $attempted );

		return new \WP_Error( 'a8csp_atlantis_watched_user_cannot_change', __( 'The account being watched cannot change the User Watcher settings.', 'a8csp-atlantis' ) );
	}

	/**
	 * Returns what fleet tooling is told about the module: whether anything is being recorded,
	 * and roughly how large the log is. It says nothing about who is watched or what is in the log.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  array{recording: bool, table_rows: int, table_bytes: int}
	 */
	public static function get_status(): array {
		$settings = a8csp_atlantis_get_module_settings( self::NAME );
		$size     = LogTable::get_size();

		return array(
			'recording'   => '1' === (string) ( $settings['enabled'] ?? '0' ) && null !== self::get_watched_user(),
			'table_rows'  => $size['rows'],
			'table_bytes' => $size['bytes'],
		);
	}

	/**
	 * Returns the number of days log entries are kept for. Zero keeps them forever.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  int
	 */
	public static function get_retention_days(): int {
		$settings = a8csp_atlantis_get_module_settings( self::NAME );

		return self::normalize_settings( $settings )['retention_days'];
	}

	/**
	 * Returns settings in the one shape they are compared and reported in, whatever wrote them.
	 * A number of days that is missing or is not a number becomes the default.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   mixed $settings The settings as stored or as about to be stored.
	 *
	 * @return  array{enabled: string, user_id: int, retention_days: int}
	 */
	public static function normalize_settings( mixed $settings ): array {
		$settings = is_array( $settings ) ? $settings : array();
		$days     = $settings['retention_days'] ?? null;

		return array(
			'enabled'        => '1' === (string) ( $settings['enabled'] ?? '0' ) ? '1' : '0',
			'user_id'        => absint( $settings['user_id'] ?? 0 ),
			'retention_days' => is_numeric( $days ) ? absint( $days ) : self::DEFAULT_RETENTION_DAYS,
		);
	}

	/**
	 * Finds a user from a user ID, an email address or a username, in that order.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $identifier The user ID, email address or username.
	 *
	 * @return  \WP_User|null
	 */
	public static function find_user( string $identifier ): ?\WP_User {
		$identifier = trim( $identifier );
		$user       = false;

		if ( ctype_digit( $identifier ) ) {
			$user = get_user_by( 'id', (int) $identifier );
		}
		if ( false === $user && false !== is_email( $identifier ) ) {
			$user = get_user_by( 'email', $identifier );
		}
		if ( false === $user && '' !== $identifier ) {
			$user = get_user_by( 'login', $identifier );
		}

		return false === $user ? null : $user;
	}

	/**
	 * Chooses the user to watch, keeping the module's other settings. This is the programmatic
	 * way in, used by the `wp atlantis module user-watcher set-user` command.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $identifier The user ID, email address or username.
	 *
	 * @return  \WP_User|\WP_Error The user now being watched, or an error if there is no such user.
	 */
	public static function set_watched_user( string $identifier ): \WP_User|\WP_Error {
		if ( self::is_locked() ) {
			return self::refuse( 'set-user' );
		}

		$user = self::find_user( $identifier );
		if ( null === $user ) {
			return new \WP_Error(
				'a8csp_atlantis_unknown_user',
				wp_sprintf(
					/* translators: %s: the user ID, email address or username that was given */
					__( 'No user was found for "%s".', 'a8csp-atlantis' ),
					$identifier
				)
			);
		}

		$settings            = a8csp_atlantis_get_module_settings( self::NAME );
		$settings['enabled'] = (string) ( $settings['enabled'] ?? '0' );
		$settings['user_id'] = $user->ID;

		update_option( a8csp_atlantis_generate_module_settings_key( self::NAME ), $settings );

		return $user;
	}

	// endregion

	// endregion
}
