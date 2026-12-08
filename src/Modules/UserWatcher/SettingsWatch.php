<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher;

defined( 'ABSPATH' ) || exit;

/**
 * Looks after the module's own settings while it is on: the account being watched cannot change
 * or delete them, and a change by anybody else is recorded.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class SettingsWatch {
	// region FIELDS AND CONSTANTS

	/**
	 * The module's settings as they were before the watched user deleted them, to be put back.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var mixed
	 */
	private mixed $deleted_settings = null;

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   Recorder $recorder The recorder to report to.
	 * @param   int      $user_id  The ID of the watched user.
	 */
	public function __construct( private Recorder $recorder, private int $user_id ) {}

	// endregion

	// region METHODS

	/**
	 * Registers the hooks around the module's settings option.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public function register(): void {
		$option = UserWatcher::get_option_name();

		add_filter( "pre_update_option_{$option}", Recorder::guard( $this->refuse_settings_change( ... ) ), 10, 2 );
		add_action( "update_option_{$option}", Recorder::guard( $this->record_settings_change( ... ) ), 10, 2 );
		add_action( 'delete_option', Recorder::guard( $this->before_settings_deleted( ... ) ) );
		// After the listener that records the deletion, so that the log reads in the order things
		// happened: deleted, then put back.
		add_action( 'deleted_option', Recorder::guard( $this->settings_deleted( ... ) ), 20 );
		add_action( 'a8csp_atlantis_user_watcher_change_refused', Recorder::guard( $this->record_refusal( ... ) ) );
	}

	// endregion

	// region HOOKS

	/**
	 * Keeps the module's settings as they are when the watched user tries to change them, and
	 * records the attempt.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   mixed $value     The settings the change would store.
	 * @param   mixed $old_value The settings as they are.
	 *
	 * @return  mixed
	 */
	private function refuse_settings_change( mixed $value, mixed $old_value ): mixed {
		if ( ! $this->recorder->is_watching() || UserWatcher::is_forgetting_user() ) {
			return $value;
		}

		// The shared modules screen saves every module's settings at once. Saving it with these
		// settings as they are is not an attempt to change them, even when the stored copy is
		// written a little differently.
		if ( UserWatcher::normalize_settings( $value ) === UserWatcher::normalize_settings( $old_value ) ) {
			return $old_value;
		}

		// The settings stay as they were even if the attempt cannot be recorded.
		try {
			$this->record_refusal( Sanitizer::value( $value ) );

			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( UserWatcher::get_option_name(), 'refused', __( 'User Watcher: the account being watched cannot change these settings.', 'a8csp-atlantis' ) );
			}
		} catch ( \Throwable ) {
			return $old_value;
		}

		return $old_value;
	}

	/**
	 * Records that the watched user tried to change the watching and was refused.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   mixed $attempted What was tried: the settings that would have been stored, or a word for the action.
	 *
	 * @return  void
	 */
	private function record_refusal( mixed $attempted ): void {
		$this->recorder->note( 'watcher.change_refused', 'user', $this->user_id, array( 'attempted' => $attempted ) );
	}

	/**
	 * Keeps the module's settings when the watched user is about to delete them.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $option The option about to be deleted.
	 *
	 * @return  void
	 */
	private function before_settings_deleted( string $option ): void {
		if ( UserWatcher::get_option_name() === $option && $this->recorder->is_watching() ) {
			$this->deleted_settings = get_option( $option, null );
		}
	}

	/**
	 * Puts the module's settings back when the watched user deleted them, and records the
	 * deletion when it was anybody else.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $option The option that was deleted.
	 *
	 * @return  void
	 */
	private function settings_deleted( string $option ): void {
		if ( UserWatcher::get_option_name() !== $option ) {
			return;
		}
		if ( null === $this->deleted_settings ) {
			$this->recorder->note( 'watcher.settings_deleted', 'user', get_current_user_id() );
			return;
		}

		add_option( UserWatcher::get_option_name(), $this->deleted_settings );
		$this->deleted_settings = null;

		$this->record_refusal( 'delete' );
	}

	/**
	 * Records a change to the module's own settings, whoever makes it.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   mixed $old_value The settings before.
	 * @param   mixed $new_value The settings after, or null when they were deleted.
	 *
	 * @return  void
	 */
	private function record_settings_change( mixed $old_value, mixed $new_value ): void {
		$this->recorder->note(
			'watcher.settings_changed',
			'user',
			get_current_user_id(),
			array(
				'old' => Sanitizer::value( $old_value ),
				'new' => Sanitizer::value( $new_value ),
			)
		);
	}

	// endregion
}
