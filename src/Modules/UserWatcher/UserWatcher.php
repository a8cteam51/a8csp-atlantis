<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher;

use A8C\SpecialProjects\Atlantis\Modules\AbstractModule;
use A8C\SpecialProjects\Atlantis\Settings;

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
		add_action( 'deleted_user', array( self::class, 'stop_watching_deleted_user' ) );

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
		$option_name = a8csp_atlantis_generate_module_settings_key( self::NAME );
		$section     = "{$option_name}_section";
		$page        = 'a8csp-atlantis-modules';

		register_setting(
			Settings::MODULES_OPTION_GROUP,
			$option_name,
			array(
				'capability'        => Settings::MANAGE_MODULES_CAP,
				'sanitize_callback' => array( self::class, 'sanitize_settings' ),
			)
		);

		add_settings_section( $section, self::NAME, $this->render_section( ... ), $page );
		add_settings_field( "{$option_name}_enabled", __( 'Enabled', 'a8csp-atlantis' ), $this->render_enabled_field( ... ), $page, $section );
		add_settings_field( "{$option_name}_user", __( 'User to watch', 'a8csp-atlantis' ), $this->render_user_field( ... ), $page, $section, array( 'label_for' => "{$option_name}_user" ) );
		add_settings_field( "{$option_name}_retention_days", __( 'Keep entries for', 'a8csp-atlantis' ), $this->render_retention_field( ... ), $page, $section, array( 'label_for' => "{$option_name}_retention_days" ) );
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
		update_option( a8csp_atlantis_generate_module_settings_key( self::NAME ), $settings );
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

		return absint( $settings['retention_days'] ?? self::DEFAULT_RETENTION_DAYS );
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

	/**
	 * Sanitizes the module settings on save.
	 *
	 * Registered as the option's `sanitize_callback`, so it sees every save: the settings form
	 * and programmatic ones alike. A user who does not exist keeps the one already stored, and
	 * the module cannot be switched on without a user.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   mixed $input The raw option value.
	 *
	 * @return  array{enabled: string, user_id: int, retention_days: int}
	 */
	public static function sanitize_settings( mixed $input ): array {
		$input  = is_array( $input ) ? $input : array();
		$stored = a8csp_atlantis_get_module_settings( self::NAME );

		$stored_user_id = absint( $stored['user_id'] ?? 0 );
		$user_id        = absint( $input['user_id'] ?? 0 );
		if ( 0 !== $user_id && $user_id !== $stored_user_id && false === get_userdata( $user_id ) ) {
			$user_id = $stored_user_id;
			self::add_settings_error( 'unknown_user', __( 'User Watcher: the selected user does not exist, so the user to watch was not changed.', 'a8csp-atlantis' ) );
		}

		$enabled = '1' === (string) ( $input['enabled'] ?? '0' ) ? '1' : '0';
		if ( '1' === $enabled && 0 === $user_id ) {
			$enabled = '0';
			self::add_settings_error( 'no_user', __( 'User Watcher: select a user to watch before enabling the module.', 'a8csp-atlantis' ) );
		}

		return array(
			'enabled'        => $enabled,
			'user_id'        => $user_id,
			// A field left empty keeps the number of days there was, not "forever".
			'retention_days' => absint( is_numeric( $input['retention_days'] ?? null ) ? $input['retention_days'] : ( $stored['retention_days'] ?? self::DEFAULT_RETENTION_DAYS ) ),
		);
	}

	/**
	 * Shows a message on the settings screen after a save. The settings API that carries it is
	 * only loaded in the admin, and a save from anywhere else has nobody to show it to.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $code    A slug for the message.
	 * @param   string $message The message.
	 *
	 * @return  void
	 */
	private static function add_settings_error( string $code, string $message ): void {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( a8csp_atlantis_generate_module_settings_key( self::NAME ), $code, $message );
		}
	}

	// endregion

	// region HOOKS

	/**
	 * Renders the settings section's introduction.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	private function render_section(): void {
		// The modules screen is not under Settings, so nothing else prints what a save reported.
		settings_errors( a8csp_atlantis_generate_module_settings_key( self::NAME ) );

		echo wp_kses_post( wpautop( $this->get_description() ) );

		if ( $this->is_active() && null === self::get_watched_user() ) {
			echo '<p><strong>' . esc_html__( 'The module is enabled but nothing is being recorded: no user is selected, or the selected user no longer exists.', 'a8csp-atlantis' ) . '</strong></p>';
		}

		if ( LogTable::is_installed() ) {
			printf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'admin.php?page=' . LogScreen::PAGE_SLUG ) ),
				esc_html__( 'View the log', 'a8csp-atlantis' )
			);
		}
	}

	/**
	 * Renders the Enabled checkbox.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	private function render_enabled_field(): void {
		printf(
			'<input type="checkbox" name="%s[enabled]" value="1" %s />',
			esc_attr( a8csp_atlantis_generate_module_settings_key( self::NAME ) ),
			checked( $this->is_active(), true, false )
		);
	}

	/**
	 * Renders the list of users to choose the watched user from.
	 *
	 * Only accounts that can edit content are listed, so that the list stays short on sites with
	 * very many subscribers or customers. The user already being watched is always listed.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	private function render_user_field(): void {
		$option_name = a8csp_atlantis_generate_module_settings_key( self::NAME );
		$settings    = a8csp_atlantis_get_module_settings( self::NAME );

		wp_dropdown_users(
			array(
				'name'              => $option_name . '[user_id]',
				'id'                => $option_name . '_user',
				'selected'          => absint( $settings['user_id'] ?? 0 ),
				'include_selected'  => true,
				'show'              => 'display_name_with_login',
				'show_option_none'  => __( '— Nobody —', 'a8csp-atlantis' ),
				'option_none_value' => 0,
				'capability'        => 'edit_posts',
			)
		);
		echo '<p class="description">' . wp_kses(
			__( 'Accounts that can edit content are listed. To watch any other account, use <code>wp atlantis module user-watcher set-user</code>.', 'a8csp-atlantis' ),
			array( 'code' => array() )
		) . '</p>';
	}

	/**
	 * Renders the field for the number of days entries are kept.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	private function render_retention_field(): void {
		$option_name = a8csp_atlantis_generate_module_settings_key( self::NAME );

		printf(
			'<input type="number" class="small-text" min="0" step="1" id="%1$s_retention_days" name="%1$s[retention_days]" value="%2$d" /> %3$s',
			esc_attr( $option_name ),
			absint( self::get_retention_days() ),
			esc_html__( 'days', 'a8csp-atlantis' )
		);
		echo '<p class="description">' . esc_html__( 'Older entries are deleted. Enter 0 to keep everything.', 'a8csp-atlantis' ) . '</p>';
	}

	// endregion
}
