<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher;

defined( 'ABSPATH' ) || exit;

/**
 * The custom table the User Watcher module writes its log to.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class LogTable {
	// region FIELDS AND CONSTANTS

	/**
	 * The name of the custom table, without the site prefix.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	private const TABLE_NAME = 'a8csp_atlantis_user_watcher_log';

	/**
	 * Current schema version. Increment this when making schema changes.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	private const SCHEMA_VERSION = '1.0.0';

	/**
	 * The option the installed schema version is stored in.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	private const SCHEMA_VERSION_OPTION = 'a8csp_atlantis_user_watcher_schema_version';

	/**
	 * The most rows written by one INSERT statement.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var int
	 */
	private const ROWS_PER_INSERT = 20;

	// endregion

	// region METHODS

	/**
	 * Returns the full table name including the site prefix.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  string
	 */
	public static function get_table_name(): string {
		return $GLOBALS['wpdb']->prefix . self::TABLE_NAME;
	}

	/**
	 * Checks whether the table has been created on this site, without querying for it.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  bool
	 */
	public static function is_installed(): bool {
		return '' !== (string) get_option( self::SCHEMA_VERSION_OPTION, '' );
	}

	/**
	 * Creates the table, or updates it when the schema version is behind.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public static function maybe_create_table(): void {
		if ( self::SCHEMA_VERSION === get_option( self::SCHEMA_VERSION_OPTION, '' ) ) {
			return;
		}

		global $wpdb;

		/* @phpstan-ignore requireOnce.fileNotFound */
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE `$table_name` (
				`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				`request_id` varchar(32) NOT NULL,
				`user_id` bigint(20) unsigned NOT NULL,
				`event` varchar(64) NOT NULL,
				`object_type` varchar(32) NOT NULL DEFAULT '',
				`object_id` varchar(191) NOT NULL DEFAULT '',
				`data` longtext NOT NULL,
				`created_at` datetime NOT NULL,
				PRIMARY KEY  (`id`),
				KEY `request_id` (`request_id`),
				KEY `event` (`event`),
				KEY `created_at` (`created_at`)
			) $charset_collate;"
		);

		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION );
	}

	/**
	 * Writes rows to the table.
	 *
	 * This can run in the middle of another piece of code's database work, so it puts back the
	 * state that code may be about to read from `$wpdb`, such as the last insert ID.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string                                $table_name The table to write to.
	 * @param   array<int, array<string, string|int>> $rows       The rows to write: one value for each column other than `id`.
	 *
	 * @return  void
	 */
	public static function insert_rows( string $table_name, array $rows ): void {
		global $wpdb;

		$insert_id     = $wpdb->insert_id;
		$rows_affected = $wpdb->rows_affected;
		$num_rows      = $wpdb->num_rows;
		$last_error    = $wpdb->last_error;
		$last_query    = $wpdb->last_query;
		$last_result   = $wpdb->last_result;

		foreach ( array_chunk( $rows, self::ROWS_PER_INSERT ) as $chunk ) {
			$values = array( $table_name );
			foreach ( $chunk as $row ) {
				array_push( $values, $row['request_id'], $row['user_id'], $row['event'], $row['object_type'], $row['object_id'], $row['data'], $row['created_at'] );
			}

			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '(%s, %d, %s, %s, %s, %s, %s)' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders holds only placeholders.
			$wpdb->query( $wpdb->prepare( "INSERT INTO %i (request_id, user_id, event, object_type, object_id, data, created_at) VALUES $placeholders", $values ) );
		}

		$wpdb->insert_id     = $insert_id;
		$wpdb->rows_affected = $rows_affected;
		$wpdb->num_rows      = $num_rows;
		$wpdb->last_error    = $last_error;
		$wpdb->last_query    = $last_query;
		$wpdb->last_result   = $last_result;
	}

	/**
	 * Returns one page of log entries, newest first, and the number of entries that match.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array{event?: string, request_id?: string, search?: string, per_page?: int, page?: int} $args The filters. An `event` ending in a dot matches every event that starts with it.
	 *
	 * @return  array{items: array<int, array<string, string>>, total: int}
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;

		if ( ! self::is_installed() ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}

		$where  = '1 = 1';
		$values = array( self::get_table_name() );

		$event = (string) ( $args['event'] ?? '' );
		if ( '' !== $event ) {
			$where   .= ' AND event LIKE %s';
			$values[] = str_ends_with( $event, '.' ) ? $wpdb->esc_like( $event ) . '%' : $wpdb->esc_like( $event );
		}

		$request_id = (string) ( $args['request_id'] ?? '' );
		if ( '' !== $request_id ) {
			$where   .= ' AND request_id = %s';
			$values[] = $request_id;
		}

		$search = (string) ( $args['search'] ?? '' );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where   .= ' AND ( object_id LIKE %s OR data LIKE %s )';
			$values[] = $like;
			$values[] = $like;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where holds only placeholders.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $where", $values ) );

		$per_page = max( 1, (int) ( $args['per_page'] ?? 50 ) );
		$values[] = $per_page;
		$values[] = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;

		$items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", $values ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Deletes entries older than a number of days. Zero days deletes every entry.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   int $days The age, in days, beyond which entries are deleted.
	 *
	 * @return  int The number of entries deleted.
	 */
	public static function delete_older_than( int $days ): int {
		global $wpdb;

		if ( ! self::is_installed() ) {
			return 0;
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 0, $days ) * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at <= %s', self::get_table_name(), $cutoff ) );
	}

	// endregion
}
