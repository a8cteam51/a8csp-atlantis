<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Listeners;

use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Records changes to the site's code and what leaves it: plugins and themes, uploads, emails,
 * exports and Abilities API calls.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class Site extends AbstractListener {
	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function register(): void {
		$this->listen( 'activated_plugin', fn( $plugin ) => $this->recorder->record( 'plugin.activated', 'plugin', (string) $plugin ) );
		$this->listen( 'deactivated_plugin', fn( $plugin ) => $this->recorder->record( 'plugin.deactivated', 'plugin', (string) $plugin ) );
		$this->listen( 'deleted_plugin', fn( $plugin, $deleted ) => $this->recorder->record( 'plugin.deleted', 'plugin', (string) $plugin, array( 'deleted' => (bool) $deleted ) ), 2 );
		$this->listen( 'switch_theme', $this->theme_switched( ... ), 3 );
		$this->listen( 'deleted_theme', fn( $stylesheet, $deleted ) => $this->recorder->record( 'theme.deleted', 'theme', (string) $stylesheet, array( 'deleted' => (bool) $deleted ) ), 2 );
		$this->listen( 'upgrader_process_complete', $this->upgrader_finished( ... ), 2 );

		$this->listen( 'wp_handle_upload', $this->file_uploaded( ... ), 2 );
		$this->listen( 'wp_mail_succeeded', fn( $mail ) => $this->mail( 'mail.sent', (array) $mail ) );
		$this->listen( 'wp_mail_failed', fn( \WP_Error $error ) => $this->mail( 'mail.failed', (array) $error->get_error_data() + array( 'error' => $error->get_error_message() ) ) );
		$this->listen( 'export_wp', fn( $args ) => $this->recorder->record( 'export.started', 'export', '', array( 'args' => Sanitizer::value( $args ) ) ) );
		$this->listen( 'wp_before_execute_ability', fn( $name, $input ) => $this->recorder->record( 'ability.executed', 'ability', (string) $name, array( 'input' => Sanitizer::value( $input ) ) ), 2 );
	}

	// endregion

	// region HOOKS

	/**
	 * Records the active theme being changed.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string    $new_name  The name of the new theme.
	 * @param   \WP_Theme $new_theme The new theme.
	 * @param   \WP_Theme $old_theme The theme before.
	 *
	 * @return  void
	 */
	private function theme_switched( string $new_name, \WP_Theme $new_theme, \WP_Theme $old_theme ): void {
		$this->recorder->record( 'theme.switched', 'theme', $new_theme->get_stylesheet(), array( 'old' => $old_theme->get_stylesheet() ) );
	}

	/**
	 * Records a plugin, theme, translation or core install or update finishing.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   object               $upgrader   The upgrader that ran.
	 * @param   array<string, mixed> $hook_extra What it was asked to do.
	 *
	 * @return  void
	 */
	private function upgrader_finished( object $upgrader, array $hook_extra ): void {
		$result = property_exists( $upgrader, 'result' ) && is_array( $upgrader->result ) ? $upgrader->result : array();

		$this->recorder->record(
			'upgrader.completed',
			(string) ( $hook_extra['type'] ?? '' ),
			(string) ( $hook_extra['plugin'] ?? $hook_extra['theme'] ?? $result['destination_name'] ?? '' ),
			array( 'request' => Sanitizer::value( $hook_extra ) )
		);
	}

	/**
	 * Records a file being uploaded.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array<string, mixed> $upload  The uploaded file's path, URL and type.
	 * @param   string               $context Whether the file was uploaded or sideloaded.
	 *
	 * @return  array<string, mixed> The upload, unchanged.
	 */
	private function file_uploaded( array $upload, string $context ): array {
		$this->recorder->record(
			'file.uploaded',
			'file',
			wp_basename( (string) ( $upload['file'] ?? '' ) ),
			array(
				'url'     => (string) ( $upload['url'] ?? '' ),
				'type'    => (string) ( $upload['type'] ?? '' ),
				'context' => $context,
			)
		);

		return $upload;
	}

	// endregion

	// region HELPERS

	/**
	 * Records an email the site sent, or failed to send, by recipient and subject. The message
	 * itself is not stored.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string               $event What happened.
	 * @param   array<string, mixed> $mail  The email's details.
	 *
	 * @return  void
	 */
	private function mail( string $event, array $mail ): void {
		$this->recorder->record(
			$event,
			'mail',
			'',
			array_filter(
				array(
					'to'      => Sanitizer::value( $mail['to'] ?? '' ),
					'subject' => Sanitizer::value( $mail['subject'] ?? '' ),
					'error'   => (string) ( $mail['error'] ?? '' ),
				),
				static fn( mixed $value ): bool => '' !== $value && array() !== $value
			)
		);
	}

	// endregion
}
