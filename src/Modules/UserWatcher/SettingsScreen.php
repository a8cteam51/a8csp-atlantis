<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher;

use A8C\SpecialProjects\Atlantis\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The User Watcher section of the Atlantis modules screen: whether the module is on, which user
 * is watched, and how long entries are kept.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class SettingsScreen {
	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   UserWatcher $module The module the settings belong to.
	 */
	public function __construct( private UserWatcher $module ) {}

	// endregion

	// region METHODS

	/**
	 * Registers the setting, its section and its fields.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public function register(): void {
		$option_name = UserWatcher::get_option_name();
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

		add_settings_section( $section, $this->module->get_name(), $this->render_section( ... ), $page );
		add_settings_field( "{$option_name}_enabled", __( 'Enabled', 'a8csp-atlantis' ), $this->render_enabled_field( ... ), $page, $section );
		add_settings_field( "{$option_name}_user", __( 'User to watch', 'a8csp-atlantis' ), $this->render_user_field( ... ), $page, $section, array( 'label_for' => "{$option_name}_user" ) );
		add_settings_field( "{$option_name}_retention_days", __( 'Keep entries for', 'a8csp-atlantis' ), $this->render_retention_field( ... ), $page, $section, array( 'label_for' => "{$option_name}_retention_days" ) );
	}

	/**
	 * Sanitizes the module settings on save.
	 *
	 * Registered as the option's `sanitize_callback` in the admin, so it sees every save made
	 * there. A save from WP-CLI or the REST API does not pass through it: those go through
	 * `UserWatcher::set_enabled()` and `UserWatcher::set_watched_user()`, which do their own
	 * checks. A user who does not exist keeps the one already stored, and the module cannot be
	 * switched on without a user.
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
		$stored = (array) get_option( UserWatcher::get_option_name(), array() );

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
			'retention_days' => absint( is_numeric( $input['retention_days'] ?? null ) ? $input['retention_days'] : ( $stored['retention_days'] ?? UserWatcher::DEFAULT_RETENTION_DAYS ) ),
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
			add_settings_error( UserWatcher::get_option_name(), $code, $message );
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
		settings_errors( UserWatcher::get_option_name() );

		echo wp_kses_post( wpautop( $this->module->get_description() ) );

		if ( UserWatcher::is_locked() ) {
			echo '<p><strong>' . esc_html__( 'You are logged in as the account being watched, which cannot change these settings.', 'a8csp-atlantis' ) . '</strong></p>';
		}

		if ( $this->module->is_active() && null === UserWatcher::get_watched_user() ) {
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
			esc_attr( UserWatcher::get_option_name() ),
			checked( $this->module->is_active(), true, false )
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
		$option_name = UserWatcher::get_option_name();
		$settings    = get_option( UserWatcher::get_option_name(), array() );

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
		$option_name = UserWatcher::get_option_name();

		printf(
			'<input type="number" class="small-text" min="0" step="1" id="%1$s_retention_days" name="%1$s[retention_days]" value="%2$d" /> %3$s',
			esc_attr( $option_name ),
			absint( UserWatcher::get_retention_days() ),
			esc_html__( 'days', 'a8csp-atlantis' )
		);
		echo '<p class="description">' . esc_html__( 'Older entries are deleted. Enter 0 to keep everything.', 'a8csp-atlantis' ) . '</p>';
	}

	// endregion
}
