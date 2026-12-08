<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Listeners;

use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Records options being added, changed and deleted, with the values before and after.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class Options extends AbstractListener {
	// region FIELDS AND CONSTANTS

	/**
	 * The values of options that are about to be deleted, by option name.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var array<string, mixed>
	 */
	private array $deleting = array();

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function register(): void {
		$this->listen( 'added_option', $this->added( ... ), 2 );
		$this->listen( 'updated_option', $this->updated( ... ), 3 );
		$this->listen( 'delete_option', $this->before_delete( ... ) );
		$this->listen( 'deleted_option', $this->deleted( ... ) );
	}

	// endregion

	// region HOOKS

	/**
	 * Records a new option.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $option The option name.
	 * @param   mixed  $value  The option value.
	 *
	 * @return  void
	 */
	private function added( string $option, mixed $value ): void {
		if ( $this->is_ignored( $option ) ) {
			return;
		}

		$this->recorder->record( 'option.added', 'option', $option, array( 'new' => Sanitizer::value( $value, $option ) ) );
	}

	/**
	 * Records a changed option.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $option    The option name.
	 * @param   mixed  $old_value The value before.
	 * @param   mixed  $value     The value after.
	 *
	 * @return  void
	 */
	private function updated( string $option, mixed $old_value, mixed $value ): void {
		if ( $this->is_ignored( $option ) ) {
			return;
		}

		$this->recorder->record(
			'option.updated',
			'option',
			$option,
			array(
				'old' => Sanitizer::value( $old_value, $option ),
				'new' => Sanitizer::value( $value, $option ),
			)
		);
	}

	/**
	 * Keeps the value of an option that is about to be deleted.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $option The option name.
	 *
	 * @return  void
	 */
	private function before_delete( string $option ): void {
		if ( $this->is_ignored( $option ) || ! $this->recorder->is_watching() ) {
			return;
		}

		$this->deleting[ $option ] = get_option( $option );
	}

	/**
	 * Records a deleted option.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $option The option name.
	 *
	 * @return  void
	 */
	private function deleted( string $option ): void {
		if ( $this->is_ignored( $option ) ) {
			return;
		}

		$this->recorder->record( 'option.deleted', 'option', $option, array( 'old' => Sanitizer::value( $this->deleting[ $option ] ?? null, $option ) ) );
		unset( $this->deleting[ $option ] );
	}

	// endregion

	// region HELPERS

	/**
	 * Checks whether an option is one WordPress rewrites constantly as a side effect: transients
	 * and the cron schedule.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $option The option name.
	 *
	 * @return  bool
	 */
	private function is_ignored( string $option ): bool {
		return 'cron' === $option || str_starts_with( $option, '_transient_' ) || str_starts_with( $option, '_site_transient_' );
	}

	// endregion
}
