<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\Autoupdates;

defined( 'ABSPATH' ) || exit;

/**
 * Brings a paired plugin level with its partner shortly after the partner updated.
 *
 * The partner's matching update cannot be installed in the request that updated the first plugin:
 * the update check that follows an update runs with the old code still loaded, and MailPoet offers
 * no Premium newer than the MailPoet it runs alongside. Left alone, the next check is up to twelve
 * hours away, and the pair stays broken until then.
 *
 * @since   1.6.0
 * @version 1.6.0
 */
class PairedCatchUp {

	/**
	 * Cron hook that runs the catch-up.
	 *
	 * @var string
	 */
	public const HOOK = 'a8csp_atlantis_paired_plugin_catch_up';

	/**
	 * How many times the catch-up runs, fifteen minutes apart, while the pair stays mismatched.
	 *
	 * @var int
	 */
	private const MAX_ATTEMPTS = 8;

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public function initialize(): void {
		add_action( 'upgrader_process_complete', array( $this, 'maybe_schedule_after_upgrade' ), 10, 2 );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Schedule a catch-up after a paired plugin was updated, or any plugin was installed from a zip.
	 *
	 * @param object                    $upgrader_object WP_Upgrader instance.
	 * @param array<string, mixed>|null $options         Array of bulk item update data.
	 *
	 * @return void
	 */
	public function maybe_schedule_after_upgrade( $upgrader_object, $options ): void {
		if ( ! is_array( $options ) || 'plugin' !== ( $options['type'] ?? '' ) ) {
			return;
		}

		// An uploaded zip can replace one plugin of a pair, and which one is not reported.
		if ( 'install' === ( $options['action'] ?? '' ) || $this->updated_a_paired_plugin( $options ) ) {
			$this->schedule( 0, MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Bring a mismatched pair level again: refresh the update check, then run the automatic updater.
	 *
	 * Retried while the pair stays mismatched, because the updater may still hold its lock from the run
	 * that updated the first plugin, and given up after a few attempts, because a partner whose license
	 * lapsed never gets an update at all.
	 *
	 * @param int $attempt How many attempts were made before this one.
	 *
	 * @return void
	 */
	public function run( $attempt = 0 ): void {
		if ( array() === PluginPairs::get_mismatched_pairs() ) {
			return;
		}

		$previous = get_site_transient( 'update_plugins' );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();

		// Core leaves a bare object behind when the check fails, so restore what was there rather than an empty list.
		$updates = get_site_transient( 'update_plugins' );
		if ( ( ! is_object( $updates ) || ! isset( $updates->no_update, $updates->translations ) ) && false !== $previous ) { // @phpstan-ignore property.notFound, property.notFound
			set_site_transient( 'update_plugins', $previous );
		}

		if ( PluginPairs::has_catch_up_offer() ) {
			wp_maybe_auto_update();
		}

		$attempt = (int) $attempt + 1;
		if ( $attempt < self::MAX_ATTEMPTS && array() !== PluginPairs::get_mismatched_pairs() ) {
			$this->schedule( $attempt, 15 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Determine whether an upgrade updated a paired plugin.
	 *
	 * @param array<string, mixed> $options Array of bulk item update data.
	 *
	 * @return bool
	 */
	private function updated_a_paired_plugin( array $options ): bool {
		if ( 'update' !== ( $options['action'] ?? '' ) ) {
			return false;
		}

		// Bulk upgrades report `plugins`; single upgrades, which is how the automatic updater runs, report `plugin`.
		$plugin_files = $options['plugins'] ?? array( $options['plugin'] ?? null );
		if ( ! is_array( $plugin_files ) ) {
			return false;
		}

		foreach ( $plugin_files as $plugin_file ) {
			if ( is_string( $plugin_file ) && null !== PluginPairs::get_partner( $plugin_file ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Schedule an attempt, unless the same one is already scheduled.
	 *
	 * @param int $attempt How many attempts were made before this one.
	 * @param int $delay   Seconds from now.
	 *
	 * @return void
	 */
	private function schedule( int $attempt, int $delay ): void {
		if ( false !== wp_next_scheduled( self::HOOK, array( $attempt ) ) ) {
			return;
		}

		wp_schedule_single_event( time() + $delay, self::HOOK, array( $attempt ) );
	}
}
