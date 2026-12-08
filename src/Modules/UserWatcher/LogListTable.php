<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	/* @phpstan-ignore requireOnce.fileNotFound */
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists the User Watcher log in an admin table, newest entry first.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class LogListTable extends \WP_List_Table {
	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'entry',
				'plural'   => 'entries',
				'ajax'     => false,
			)
		);
	}

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$per_page              = 50;

		$results = LogTable::query(
			array(
				'event'      => self::get_filter( 'event' ),
				'request_id' => self::get_filter( 'request' ),
				'search'     => self::get_filter( 's' ),
				'per_page'   => $per_page,
				'page'       => $this->get_pagenum(),
			)
		);

		$this->items = $results['items'];
		$this->set_pagination_args(
			array(
				'total_items' => $results['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'created_at' => __( 'Time', 'a8csp-atlantis' ),
			'event'      => __( 'Event', 'a8csp-atlantis' ),
			'object'     => __( 'Object', 'a8csp-atlantis' ),
			'details'    => __( 'Details', 'a8csp-atlantis' ),
			'request'    => __( 'Request', 'a8csp-atlantis' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 */
	public function no_items(): void {
		esc_html_e( 'Nothing has been recorded.', 'a8csp-atlantis' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array<mixed>|object $item        The log entry to display.
	 * @param   string              $column_name The name of the column to display.
	 */
	public function column_default( $item, $column_name ): string {
		$item = (array) $item;
		$data = json_decode( (string) $item['data'], true );
		$data = is_array( $data ) ? $data : array();

		return match ( $column_name ) {
			'created_at' => esc_html( get_date_from_gmt( $item['created_at'] ) ),
			'event'      => '<code>' . esc_html( $item['event'] ) . '</code>',
			'object'     => esc_html( 'request' === $item['event'] ? ( $data['type'] ?? '' ) : trim( $item['object_type'] . ' ' . $item['object_id'] ) ),
			'details'    => self::render_details( $item, $data ),
			'request'    => wp_sprintf(
				'<a href="%s"><code>%s</code></a>',
				esc_url(
					add_query_arg(
						array(
							'page'    => LogScreen::PAGE_SLUG,
							'request' => $item['request_id'],
						),
						admin_url( 'admin.php' )
					)
				),
				esc_html( substr( $item['request_id'], 0, 8 ) )
			),
			default      => '',
		};
	}

	/**
	 * {@inheritDoc}
	 *
	 * Adds the filter by kind of event, and the way back from a single request.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $which Whether this is the navigation above or below the table.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		$current = self::get_filter( 'event' );

		echo '<div class="alignleft actions">';
		echo '<select name="event"><option value="">' . esc_html__( 'All events', 'a8csp-atlantis' ) . '</option>';
		foreach ( self::get_event_groups() as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'a8csp-atlantis' ), '', '', false );

		if ( '' !== self::get_filter( 'request' ) ) {
			printf(
				'<input type="hidden" name="request" value="%s" /> %s <a href="%s">%s</a>',
				esc_attr( self::get_filter( 'request' ) ),
				esc_html__( 'Showing one request.', 'a8csp-atlantis' ),
				esc_url( admin_url( 'admin.php?page=' . LogScreen::PAGE_SLUG ) ),
				esc_html__( 'Show everything', 'a8csp-atlantis' )
			);
		}
		echo '</div>';
	}

	// endregion

	// region HELPERS

	/**
	 * Returns one of the filters from the address bar.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   string $name The name of the query argument.
	 *
	 * @return  string
	 */
	private static function get_filter( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters on a screen that changes nothing.
		return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
	}

	/**
	 * Returns the kinds of event the log can be filtered by. A value ending in a dot stands for
	 * every event that starts with it.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  array<string, string>
	 */
	private static function get_event_groups(): array {
		return array(
			'request'   => __( 'Requests', 'a8csp-atlantis' ),
			'auth.'     => __( 'Logging in and out', 'a8csp-atlantis' ),
			'option.'   => __( 'Options', 'a8csp-atlantis' ),
			'post.'     => __( 'Posts, pages and media', 'a8csp-atlantis' ),
			'meta.'     => __( 'Meta', 'a8csp-atlantis' ),
			'term.'     => __( 'Terms', 'a8csp-atlantis' ),
			'comment.'  => __( 'Comments', 'a8csp-atlantis' ),
			'user.'     => __( 'Users', 'a8csp-atlantis' ),
			'plugin.'   => __( 'Plugins', 'a8csp-atlantis' ),
			'theme.'    => __( 'Themes', 'a8csp-atlantis' ),
			'upgrader.' => __( 'Installs and updates', 'a8csp-atlantis' ),
			'file.'     => __( 'Uploads', 'a8csp-atlantis' ),
			'mail.'     => __( 'Emails', 'a8csp-atlantis' ),
			'export.'   => __( 'Exports', 'a8csp-atlantis' ),
			'ability.'  => __( 'Abilities', 'a8csp-atlantis' ),
			'watcher.'  => __( 'The watcher itself', 'a8csp-atlantis' ),
		);
	}

	/**
	 * Renders a one-line summary of an entry, with everything that was recorded folded underneath.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array<string, mixed> $item The log entry.
	 * @param   array<string, mixed> $data The entry's decoded data.
	 *
	 * @return  string
	 */
	private static function render_details( array $item, array $data ): string {
		$summary = 'request' === $item['event'] ? self::summarize_request( $data ) : self::summarize_change( $data );

		if ( array() === $data ) {
			return esc_html( $summary );
		}

		return wp_sprintf(
			'%1$s<details><summary>%2$s</summary><pre style="white-space: pre-wrap; word-break: break-word;">%3$s</pre></details>',
			esc_html( $summary ),
			esc_html__( 'Everything recorded', 'a8csp-atlantis' ),
			esc_html( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) )
		);
	}

	/**
	 * Sums up a request in one line: the method, the address and the response status.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array<string, mixed> $data The entry's decoded data.
	 *
	 * @return  string
	 */
	private static function summarize_request( array $data ): string {
		$query   = isset( $data['query'] ) && is_array( $data['query'] ) ? '?' . urldecode( http_build_query( $data['query'] ) ) : '';
		$summary = trim( ( $data['method'] ?? '' ) . ' ' . ( $data['url'] ?? $data['command'] ?? $data['note'] ?? '' ) . $query );

		return isset( $data['status'] ) ? $summary . ' → ' . $data['status'] : $summary;
	}

	/**
	 * Sums up a change in one line: the fields that changed, or the meta key.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @param   array<string, mixed> $data The entry's decoded data.
	 *
	 * @return  string
	 */
	private static function summarize_change( array $data ): string {
		if ( isset( $data['changes'] ) && is_array( $data['changes'] ) ) {
			return implode( ', ', array_keys( $data['changes'] ) );
		}

		return isset( $data['key'] ) && is_string( $data['key'] ) ? $data['key'] : '';
	}

	// endregion
}
