<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis\Modules\UserWatcher;

defined( 'ABSPATH' ) || exit;

/**
 * The admin screen that lists what the User Watcher module has recorded.
 *
 * @since   1.7.0
 * @version 1.7.0
 */
class LogScreen {
	// region FIELDS AND CONSTANTS

	/**
	 * The slug of the admin page.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var string
	 */
	public const PAGE_SLUG = 'a8csp-atlantis-user-watcher';

	// endregion

	// region METHODS

	/**
	 * Initializes the log screen.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public function initialize(): void {
		add_action( 'a8csp/atlantis/admin_menu_registered', array( $this, 'register_admin_menu' ) );
	}

	// endregion

	// region HOOKS

	/**
	 * Registers the admin menu, once there is a log to show.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public function register_admin_menu(): void {
		if ( ! LogTable::is_installed() ) {
			return;
		}

		add_submenu_page(
			'a8csp-atlantis',
			_x( 'Atlantis User Watcher', 'page title', 'a8csp-atlantis' ),
			_x( 'User Watcher', 'menu title', 'a8csp-atlantis' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Renders the log.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @return  void
	 */
	public function render_admin_page(): void {
		if ( ! a8csp_atlantis_current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'a8csp-atlantis' ) );
		}

		$list_table = new LogListTable();
		$list_table->prepare_items();
		$user = UserWatcher::get_watched_user();
		?>
		<style>
			.wp-list-table .column-created_at { width: 11em; }
			.wp-list-table .column-event { width: 16em; }
			.wp-list-table .column-object { width: 18em; }
			.wp-list-table .column-request { width: 7em; }
			.wp-list-table .column-details { word-break: break-word; }
		</style>
		<div class="wrap">
			<h1><?php esc_html_e( 'User Watcher', 'a8csp-atlantis' ); ?></h1>
			<p>
				<?php
				if ( null === $user ) {
					esc_html_e( 'No user is selected to watch.', 'a8csp-atlantis' );
				} else {
					echo esc_html(
						wp_sprintf(
							/* translators: 1: display name, 2: username, 3: user ID */
							__( 'Selected user: %1$s (%2$s, user ID %3$d).', 'a8csp-atlantis' ),
							$user->display_name,
							$user->user_login,
							$user->ID
						)
					);
				}
				?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=a8csp-atlantis-modules' ) ); ?>"><?php esc_html_e( 'Settings', 'a8csp-atlantis' ); ?></a>
			</p>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
				<?php
				$list_table->search_box( __( 'Search the log', 'a8csp-atlantis' ), 'a8csp-atlantis-user-watcher' );
				$list_table->display();
				?>
			</form>
		</div>
		<?php
	}

	// endregion
}
