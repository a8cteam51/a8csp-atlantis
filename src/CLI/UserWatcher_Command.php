<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\CLI;

use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\LogTable;
use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\UserWatcher;
use WP_CLI\Formatter;

defined( 'ABSPATH' ) || exit;

/**
 * Manage the User Watcher module and read its log from the command line.
 *
 * ## EXAMPLES
 *
 *     # Choose the user to watch, then switch the module on.
 *     $ wp atlantis module user-watcher set-user agent@example.com
 *     $ wp atlantis module activate user-watcher
 *
 *     # Show who is being watched and how much has been recorded.
 *     $ wp atlantis module user-watcher status
 *
 *     # Read the newest entries, or export option changes as JSON.
 *     $ wp atlantis module user-watcher log
 *     $ wp atlantis module user-watcher log --event=option. --format=json
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class UserWatcher_Command {
	// region SUBCOMMANDS

	/**
	 * Shows who is being watched and how much has been recorded.
	 *
	 * ## OPTIONS
	 *
	 * [--field=<field>]
	 * : Output just this field's value.
	 *
	 * [--format=<format>]
	 * : Render output in the given format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## AVAILABLE FIELDS
	 *
	 * * enabled        - Whether the module is switched on.
	 * * recording      - Whether anything is being recorded: the module is on and the user exists.
	 * * user_id        - The ID of the watched user, or 0.
	 * * user_login     - The username of the watched user.
	 * * retention_days - How many days entries are kept for. 0 keeps them forever.
	 * * entries        - How many entries the log holds.
	 * * table_bytes    - Roughly how much space the log table takes, as the database estimates it.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp atlantis module user-watcher status
	 *     $ wp atlantis module user-watcher status --field=user_login
	 *
	 * @param array<int, string>         $args       Positional args (unused).
	 * @param array<string, string|bool> $assoc_args Flags.
	 */
	public function status( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$user    = UserWatcher::get_watched_user();
		$enabled = ( new UserWatcher() )->is_active();

		$row = array(
			'enabled'        => $enabled,
			'recording'      => $enabled && null !== $user,
			'user_id'        => null === $user ? 0 : $user->ID,
			'user_login'     => null === $user ? '' : $user->user_login,
			'retention_days' => UserWatcher::get_retention_days(),
			'entries'        => LogTable::query( array( 'per_page' => 1 ) )['total'],
			'table_bytes'    => LogTable::get_size()['bytes'],
		);

		$formatter = new Formatter( $assoc_args, array_keys( $row ) );
		$formatter->display_items( array( $row ) );
	}

	/**
	 * Chooses the user to watch.
	 *
	 * This does not switch the module on: run `wp atlantis module activate user-watcher` for that.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : The user ID, email address or username.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp atlantis module user-watcher set-user agent@example.com
	 *
	 * @subcommand set-user
	 *
	 * @param array<int, string>         $args       Positional args: <user>.
	 * @param array<string, string|bool> $assoc_args Flags (unused).
	 */
	public function set_user( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$user = UserWatcher::set_watched_user( $args[0] ?? '' );
		if ( \is_wp_error( $user ) ) {
			\WP_CLI::error( $user->get_error_message() );
		}

		\WP_CLI::success( \sprintf( "The user to watch is now '%s' (user ID %d).", $user->user_login, $user->ID ) );

		if ( ! ( new UserWatcher() )->is_active() ) {
			\WP_CLI::log( "The module is off. Run 'wp atlantis module activate user-watcher' to start recording." );
		}
	}

	/**
	 * Lists what has been recorded, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--event=<event>]
	 * : Only show this event, e.g. `option.updated`. End it with a dot to match a whole group, e.g. `option.`.
	 *
	 * [--request=<request>]
	 * : Only show entries from the request with this ID.
	 *
	 * [--search=<search>]
	 * : Only show entries containing this text.
	 *
	 * [--per-page=<number>]
	 * : How many entries to show.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--page=<number>]
	 * : Which page of entries to show.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Comma-separated list of fields to show.
	 * ---
	 * default: id,created_at,event,object_type,object_id,request_id
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in the given format. JSON and YAML always include the recorded data.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## AVAILABLE FIELDS
	 *
	 * * id          - The entry's ID.
	 * * created_at  - When it happened, in UTC.
	 * * event       - What happened, e.g. `request` or `option.updated`.
	 * * object_type - The kind of thing it happened to.
	 * * object_id   - Which one: an option name, a post ID, a plugin file.
	 * * request_id  - The request it happened in. Every entry from one request shares it.
	 * * user_id     - The ID of the watched user.
	 * * data        - Everything recorded about it (opt-in).
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp atlantis module user-watcher log
	 *     $ wp atlantis module user-watcher log --event=request --per-page=200
	 *     $ wp atlantis module user-watcher log --event=option. --format=json
	 *
	 * @param array<int, string>         $args       Positional args (unused).
	 * @param array<string, string|bool> $assoc_args Flags.
	 */
	public function log( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$results = LogTable::query(
			array(
				'event'      => (string) ( $assoc_args['event'] ?? '' ),
				'request_id' => (string) ( $assoc_args['request'] ?? '' ),
				'search'     => (string) ( $assoc_args['search'] ?? '' ),
				'per_page'   => (int) ( $assoc_args['per-page'] ?? 50 ),
				'page'       => (int) ( $assoc_args['page'] ?? 1 ),
			)
		);

		if ( 'count' === ( $assoc_args['format'] ?? '' ) ) {
			\WP_CLI::line( (string) $results['total'] );
			return;
		}

		$structured = \in_array( $assoc_args['format'] ?? 'table', array( 'json', 'yaml' ), true );
		$fields     = \array_map( 'trim', \explode( ',', (string) ( $assoc_args['fields'] ?? 'id,created_at,event,object_type,object_id,request_id' ) ) );
		if ( $structured && ! \in_array( 'data', $fields, true ) ) {
			$fields[] = 'data';
		}

		$rows = array();
		foreach ( $results['items'] as $row ) {
			if ( $structured ) {
				$row['data'] = \json_decode( $row['data'], true );
			}
			$rows[] = $row;
		}

		// The formatter prefers the flag over its own argument, so the added field has to go there.
		$assoc_args['fields'] = $fields;

		$formatter = new Formatter( $assoc_args, $fields );
		$formatter->display_items( $rows );
	}

	/**
	 * Deletes every entry in the log.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp atlantis module user-watcher clear
	 *
	 * @param array<int, string>         $args       Positional args (unused).
	 * @param array<string, string|bool> $assoc_args Flags.
	 */
	public function clear( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( UserWatcher::is_locked() ) {
			\WP_CLI::error( UserWatcher::refuse( 'clear' )->get_error_message() );
		}

		\WP_CLI::confirm( 'Delete every entry in the User Watcher log?', $assoc_args );

		$deleted = LogTable::delete_older_than( 0 );

		// The log says that it was emptied, how much went, and who did it.
		LogTable::insert_rows(
			LogTable::get_table_name(),
			array(
				array(
					'request_id'  => \bin2hex( \random_bytes( 8 ) ),
					'user_id'     => (int) ( UserWatcher::get_watched_user()->ID ?? 0 ),
					'event'       => 'watcher.log_cleared',
					'object_type' => 'user',
					'object_id'   => (string) \get_current_user_id(),
					'data'        => (string) \wp_json_encode( array( 'entries' => $deleted ) ),
					'created_at'  => \gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);

		\WP_CLI::success( \sprintf( 'Deleted %d entries.', $deleted ) );
	}

	// endregion
}
