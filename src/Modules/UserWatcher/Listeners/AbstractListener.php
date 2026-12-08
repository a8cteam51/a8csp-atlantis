<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Listeners;

use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Recorder;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for the groups of hooks that turn site activity into log entries.
 *
 * A listener is only registered once the watched user has been seen in the request, and the
 * recorder ignores anything that happens while someone else is the current user.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
abstract class AbstractListener {
	/**
	 * Constructor.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   Recorder $recorder The recorder entries are passed to.
	 */
	public function __construct( protected Recorder $recorder ) {
	}

	/**
	 * Registers the listener's hooks.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	abstract public function register(): void;

	/**
	 * Hooks a callback to an action or filter, guarded so that it cannot break the request.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string   $hook          The action or filter.
	 * @param   \Closure $callback      The callback.
	 * @param   int      $accepted_args The number of arguments the callback takes.
	 *
	 * @return  void
	 */
	protected function listen( string $hook, \Closure $callback, int $accepted_args = 1 ): void {
		add_filter( $hook, Recorder::guard( $callback ), 10, $accepted_args );
	}
}
