<?php declare( strict_types=1 );

namespace A8C\SpecialProjects\Atlantis;

use A8C\SpecialProjects\Atlantis\CLI\BotProtection_Command;
use A8C\SpecialProjects\Atlantis\CLI\Message_Command;
use A8C\SpecialProjects\Atlantis\CLI\Module_Command;
use A8C\SpecialProjects\Atlantis\CLI\Site_Command;
use A8C\SpecialProjects\Atlantis\REST\File_Hashes_Controller;
use A8C\SpecialProjects\Atlantis\REST\Force_Update_Check_Controller;
use A8C\SpecialProjects\Atlantis\REST\Status_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class.
 *
 * @since   1.0.0
 * @version 1.0.0
 *
 * @phpstan-ignore-next-line
 * @SuppressWarnings(PHPMD.LongVariable)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class Plugin {
	// region FIELDS AND CONSTANTS

	/**
	 * The encryption component.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @var Encryption
	 */
	public Encryption $encryption;

	/**
	 * The modules component.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @var Modules
	 */
	public Modules $modules;

	/**
	 * The settings component.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @var Settings
	 */
	public Settings $settings;

	/**
	 * The status REST controller.
	 *
	 * @since   1.2.0
	 * @version 1.2.0
	 *
	 * @var Status_Controller
	 */
	public Status_Controller $status_controller;

	/**
	 * The force-update-check REST controller.
	 *
	 * @since   1.3.0
	 * @version 1.3.0
	 *
	 * @var Force_Update_Check_Controller
	 */
	public Force_Update_Check_Controller $force_update_check_controller;

	/**
	 * The file-hashes REST controller.
	 *
	 * @since   1.7.0
	 * @version 1.7.0
	 *
	 * @var File_Hashes_Controller
	 */
	public File_Hashes_Controller $file_hashes_controller;

	// endregion

	// region MAGIC METHODS

	/**
	 * Plugin constructor.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 */
	protected function __construct() {
		/* Empty on purpose. */
	}

	/**
	 * Prevent cloning.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @return  void
	 */
	private function __clone() {
		/* Empty on purpose. */
	}

	/**
	 * Prevent unserializing.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @return  void
	 */
	public function __wakeup() {
		/* Empty on purpose. */
	}

	// endregion

	// region METHODS

	/**
	 * Returns the singleton instance of the plugin.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @return  Plugin
	 */
	public static function get_instance(): self {
		static $instance = null;

		if ( null === $instance ) {
			$instance = new self();
		}

		return $instance;
	}

	/**
	 * Returns true if all the plugin's dependencies are met.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @return  true|\WP_Error
	 */
	public function is_active(): bool|\WP_Error {
		return true;
	}

	/**
	 * Initializes the plugin components.
	 *
	 * @since   1.0.0
	 * @version 1.0.0
	 *
	 * @return  void
	 */
	protected function initialize(): void {
		$this->register_core_compat_filters();

		// Before the modules: several of them read the answer while they initialize.
		a8csp_atlantis_maybe_record_managed_site();

		$this->encryption = new Encryption();
		$this->encryption->initialize();

		$this->modules = new Modules();
		$this->modules->initialize();

		$this->settings = new Settings();
		$this->settings->initialize();

		$this->status_controller = new Status_Controller();
		$this->status_controller->initialize();

		$this->force_update_check_controller = new Force_Update_Check_Controller();
		$this->force_update_check_controller->initialize();

		$this->file_hashes_controller = new File_Hashes_Controller();
		$this->file_hashes_controller->initialize();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'atlantis module', Module_Command::class );
			\WP_CLI::add_command( 'atlantis message', Message_Command::class );
			// Nested under `module`: bot-protection's `state` is module
			// configuration (a sibling of activate/deactivate), so it lives with
			// the module registry rather than as a top-level command. Registered
			// after the parent `atlantis module` so the composite command exists.
			\WP_CLI::add_command( 'atlantis module bot-protection', BotProtection_Command::class );
			\WP_CLI::add_command( 'atlantis site', Site_Command::class );
		}
	}

	/**
	 * Registers temporary WordPress-core compatibility filters.
	 *
	 * A home for always-on mitigations that must roll out fleet-wide during an
	 * incident, independent of module settings. Add filters here when needed and
	 * remove them once the corresponding upstream fix has shipped.
	 *
	 * @since   1.2.2
	 * @version 1.7.1
	 *
	 * @return  void
	 */
	private function register_core_compat_filters(): void {
		// Any logged-in user can create an application password, and bots do it from subscriber accounts.
		\add_filter( 'map_meta_cap', array( $this, 'require_admin_to_create_application_passwords' ), 10, 2 );
		\add_action( 'load-authorize-application.php', array( $this, 'block_authorize_application_screen' ) );
	}

	// endregion

	// region HOOKS

	/**
	 * Initializes the plugin components if all prerequisites are met.
	 *
	 * @since   1.0.0
	 * @version 1.2.3
	 *
	 * @return  void
	 */
	public function maybe_initialize(): void {
		$is_active = $this->is_active();
		if ( is_wp_error( $is_active ) ) {
			a8csp_atlantis_output_requirements_error( $is_active );
			return;
		}

		try {
			$this->initialize();
		} catch ( \Throwable $e ) {
			// A plugin/core update replaces files one at a time, so the autoloader
			// can briefly fail to resolve a class mid-copy (or against stale
			// opcache right after). Skip init for this request rather than taking
			// down the whole site; the next request initializes normally once the
			// files have settled.
			error_log( 'A8CSP Atlantis: initialization skipped this request — ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Requires an administrator to create application passwords on a managed site.
	 *
	 * Existing application passwords keep working, and their owners can still list and revoke them. The
	 * `wp_is_application_passwords_available_for_user` filter is not used because WordPress also checks it
	 * at sign-in, which would lock out the passwords already in use.
	 *
	 * The parameters are untyped because this runs on every capability check, and some plugins pass values
	 * that are not strings.
	 *
	 * @since   1.7.1
	 * @version 1.7.1
	 *
	 * @param   string[] $caps The primitive capabilities required of the user.
	 * @param   string   $cap  The capability being checked.
	 *
	 * @return  string[]
	 */
	public function require_admin_to_create_application_passwords( $caps, $cap ) {
		if ( 'create_app_password' === $cap && a8csp_atlantis_is_managed_site() ) {
			$caps[] = 'manage_options';
		}

		return $caps;
	}

	/**
	 * Closes the Authorize Application screen to users who may not create application passwords.
	 *
	 * That screen creates one for the current user without checking the capability.
	 *
	 * @since   1.7.1
	 * @version 1.7.1
	 *
	 * @return  void
	 */
	public function block_authorize_application_screen(): void {
		if ( \current_user_can( 'create_app_password', \get_current_user_id() ) ) {
			return;
		}

		\wp_die(
			\esc_html__( 'Only administrators can create application passwords on this site.', 'a8csp-atlantis' ),
			\esc_html__( 'Cannot Authorize Application', 'a8csp-atlantis' ),
			array(
				'response'  => 403,
				'back_link' => true,
			)
		);
	}

	// endregion
}
