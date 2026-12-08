<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Listeners;

use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Records user accounts being created, changed and deleted, role changes, and application
 * passwords being created and revoked. Passwords themselves are never stored.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class Users extends AbstractListener {
	// region FIELDS AND CONSTANTS

	/**
	 * The account fields a change is reported for.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string[]
	 */
	private const FIELDS = array( 'user_login', 'user_nicename', 'user_email', 'user_url', 'display_name' );

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function register(): void {
		$this->listen( 'user_register', $this->user_created( ... ) );
		$this->listen( 'profile_update', $this->user_updated( ... ), 2 );
		$this->listen( 'delete_user', $this->user_deleted( ... ), 3 );
		$this->listen( 'after_password_reset', fn( \WP_User $user ) => $this->recorder->record( 'user.password_reset', 'user', $user->ID ) );

		$this->listen( 'set_user_role', $this->role_set( ... ), 3 );
		$this->listen( 'add_user_role', fn( $user_id, $role ) => $this->recorder->record( 'user.role_added', 'user', (int) $user_id, array( 'role' => (string) $role ) ), 2 );
		$this->listen( 'remove_user_role', fn( $user_id, $role ) => $this->recorder->record( 'user.role_removed', 'user', (int) $user_id, array( 'role' => (string) $role ) ), 2 );

		$this->listen( 'wp_create_application_password', fn( $user_id, $item ) => $this->application_password( 'user.application_password_created', (int) $user_id, (array) $item ), 2 );
		$this->listen( 'wp_delete_application_password', fn( $user_id, $item ) => $this->application_password( 'user.application_password_deleted', (int) $user_id, (array) $item ), 2 );
	}

	// endregion

	// region HOOKS

	/**
	 * Records a user account being created.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int $user_id The ID of the new user.
	 *
	 * @return  void
	 */
	private function user_created( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( false === $user ) {
			return;
		}

		$this->recorder->record(
			'user.created',
			'user',
			$user_id,
			array(
				'user_login' => $user->user_login,
				'user_email' => $user->user_email,
				'roles'      => array_values( $user->roles ),
			)
		);
	}

	/**
	 * Records a user account being changed, listing each field that differs. A new password is
	 * reported as changed, without either value.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int      $user_id  The ID of the user.
	 * @param   \WP_User $old_user The user before the change.
	 *
	 * @return  void
	 */
	private function user_updated( int $user_id, \WP_User $old_user ): void {
		$user = get_userdata( $user_id );
		if ( false === $user || ! $this->recorder->is_watching() ) {
			return;
		}

		$changes = array();
		foreach ( self::FIELDS as $field ) {
			if ( $old_user->get( $field ) !== $user->get( $field ) ) {
				$changes[ $field ] = array(
					'old' => Sanitizer::value( $old_user->get( $field ) ),
					'new' => Sanitizer::value( $user->get( $field ) ),
				);
			}
		}

		$this->recorder->record(
			'user.updated',
			'user',
			$user_id,
			array(
				'changes'          => $changes,
				'password_changed' => $old_user->user_pass !== $user->user_pass,
			)
		);
	}

	/**
	 * Records a user account being deleted.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int      $user_id  The ID of the user.
	 * @param   int|null $reassign The ID of the user their content was given to, if any.
	 * @param   \WP_User $user     The user being deleted.
	 *
	 * @return  void
	 */
	private function user_deleted( int $user_id, ?int $reassign, \WP_User $user ): void {
		$this->recorder->record(
			'user.deleted',
			'user',
			$user_id,
			array(
				'user_login'  => $user->user_login,
				'user_email'  => $user->user_email,
				'roles'       => array_values( $user->roles ),
				'reassign_to' => $reassign,
			)
		);
	}

	/**
	 * Records a user's role being replaced.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int      $user_id   The ID of the user.
	 * @param   string   $role      The new role.
	 * @param   string[] $old_roles The roles the user had before.
	 *
	 * @return  void
	 */
	private function role_set( int $user_id, string $role, array $old_roles ): void {
		$this->recorder->record(
			'user.role_changed',
			'user',
			$user_id,
			array(
				'old' => array_values( $old_roles ),
				'new' => $role,
			)
		);
	}

	// endregion

	// region HELPERS

	/**
	 * Records an application password being created or revoked, by name. The password is not
	 * stored.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string               $event   What happened.
	 * @param   int                  $user_id The ID of the user the application password belongs to.
	 * @param   array<string, mixed> $item    The application password's details.
	 *
	 * @return  void
	 */
	private function application_password( string $event, int $user_id, array $item ): void {
		$this->recorder->record(
			$event,
			'user',
			$user_id,
			array(
				'name' => (string) ( $item['name'] ?? '' ),
				'uuid' => (string) ( $item['uuid'] ?? '' ),
			)
		);
	}

	// endregion
}
