<?php
/**
 * Integration tests for Autoupdates module behavior.
 */

declare(strict_types=1);

use A8C\SpecialProjects\Atlantis\Modules\Autoupdates\AutoUpdatePluginsFilter;
use A8C\SpecialProjects\Atlantis\Modules\Autoupdates\PairedCatchUp;
use A8C\SpecialProjects\Atlantis\Modules\Autoupdates\PluginFilterAdminUI;
use A8C\SpecialProjects\Atlantis\Modules\Autoupdates\PluginPairs;
use PHPUnit\Framework\Assert;
use Tests\Support\IntegrationTester;

/**
 * Autoupdates module integration tests.
 */
class AutoupdatesTestCest {
	/**
	 * The centralized settings endpoint these tests configure. Nothing is ever sent to it: every
	 * request is answered by a `pre_http_request` filter.
	 *
	 * @var string
	 */
	private const SETTINGS_URL = 'https://settings.test/wp-json/example/v1/settings/';

	/**
	 * The free plugin of the fake pair the pairing tests install.
	 *
	 * @var string
	 */
	private const PAIRED_FREE = 'example/example.php';

	/**
	 * The premium plugin of the fake pair the pairing tests install.
	 *
	 * @var string
	 */
	private const PAIRED_PREMIUM = 'example-premium/example-premium.php';

	/**
	 * Configures a settings endpoint, since the module ships with none and most of what is
	 * tested here is what it does with one.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function _before( IntegrationTester $i ): void { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
		update_option( 'a8csp_atlantis_autoupdate_settings_url', self::SETTINGS_URL );
	}

	/**
	 * Removes the configured endpoint.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function _after( IntegrationTester $i ): void { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
		delete_option( 'a8csp_atlantis_autoupdate_settings_url' );
		delete_option( 'a8csp_atlantis_managed_site' );
	}

	/**
	 * Basic module metadata should be stable.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function module_metadata_is_stable( IntegrationTester $i ): void {
		$module = new AutoUpdatePluginsFilter();

		Assert::assertSame( 'Autoupdates', $module->get_name() );
		Assert::assertStringContainsString( 'auto-update', strtolower( $module->get_description() ) );
	}

	/**
	 * Ensure per-plugin disabled entries bypass Atlantis autoupdate overrides.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function respects_per_plugin_filter_toggle( IntegrationTester $i ): void {
		$this->set_current_user_as_admin();

		$disabled_plugin = 'akismet/akismet.php';
		$previous_disabled_plugins = get_site_option( 'plugin_autoupdate_filter_disabled_plugins', array() );
		update_site_option( 'plugin_autoupdate_filter_disabled_plugins', array( $disabled_plugin ) );

		try {
			$module = new AutoUpdatePluginsFilter();
			$item   = (object) array(
				'plugin'      => $disabled_plugin,
				'slug'        => 'akismet',
				'new_version' => '1.0.0',
			);

			Assert::assertTrue( $module->filter_auto_update_specific_times( true, $item ) );
			Assert::assertTrue( $module->filter_enforce_delay( true, $item ) );

			$admin_ui = new PluginFilterAdminUI();
			$html     = $admin_ui->filter_custom_setting_html( 'Current setting', $disabled_plugin, array() );
			Assert::assertStringContainsString( 'Enable PAF updates', $html );
		} finally {
			update_site_option( 'plugin_autoupdate_filter_disabled_plugins', $previous_disabled_plugins );
		}
	}

	/**
	 * Ensure autoupdate decision helpers work for core paths.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function core_decision_filters_behave_as_expected( IntegrationTester $i ): void {
		$module = new AutoUpdatePluginsFilter();
		$this->set_module_settings(
			$module,
			(object) array(
				'disable_all'   => true,
				'canary_sites'  => array(),
			)
		);

		Assert::assertFalse( $module->filter_maybe_disable_all_autoupdates( true ) );
		Assert::assertFalse( $module->filter_maybe_disable_all_autoupdates( null ) );

	}

	/**
	 * Update emails go wherever the centralized settings say, and nowhere else: with no recipient
	 * named, the address core chose is left alone.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function update_emails_follow_the_centrally_configured_recipient( IntegrationTester $i ): void {
		$module = new AutoUpdatePluginsFilter();
		$email  = array( 'to' => 'admin@example.com' );

		$this->set_module_settings( $module, (object) array( 'notification_email' => 'updates@example.org' ) );
		Assert::assertSame( 'updates@example.org', $module->filter_custom_update_emails( $email, '', array(), array() )['to'] );
		Assert::assertSame( 'updates@example.org', $module->filter_custom_debug_email( $email, 0, array() )['to'] );

		$unusable = array(
			new \stdClass(),
			(object) array( 'notification_email' => '' ),
			(object) array( 'notification_email' => 'not-an-address' ),
			(object) array( 'notification_email' => array( 'updates@example.org' ) ),
			// Two addresses must not be run together into one that nobody owns.
			(object) array( 'notification_email' => 'updates@example.org, other@example.org' ),
			(object) array( 'notification_email' => 'updates@example.org other@example.org' ),
		);
		foreach ( $unusable as $settings ) {
			$this->set_module_settings( $module, $settings );
			Assert::assertSame( 'admin@example.com', $module->filter_custom_update_emails( $email, '', array(), array() )['to'] );
			Assert::assertSame( 'admin@example.com', $module->filter_custom_debug_email( $email, 0, array() )['to'] );
		}
	}

	/**
	 * The module only takes over update emails when a recipient is configured. Without one it
	 * must not force sends back on either, because whether they are sent is then the host's call.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function update_emails_are_only_forced_on_when_a_recipient_is_configured( IntegrationTester $i ): void {
		$recipient_hooks = array( 'auto_plugin_theme_update_email', 'auto_core_update_email', 'automatic_updates_debug_email', 'send_core_update_notification_email' );
		$send_hooks      = array( 'automatic_updates_send_debug_email', 'auto_core_update_send_email', 'auto_plugin_update_send_email', 'auto_theme_update_send_email' );

		// Everything initialize() hooks into, cloned so that none of it leaks into other tests.
		$touched  = array_merge( $recipient_hooks, $send_hooks, array( 'auto_update_plugin', 'auto_update_core', 'auto_update_theme', 'plugin_auto_update_setting_html', 'admin_init', 'admin_notices', 'upgrader_process_complete', 'wp_doing_cron' ) );
		$snapshot = array();
		foreach ( $touched as $hook ) {
			$snapshot[ $hook ] = isset( $GLOBALS['wp_filter'][ $hook ] ) ? clone $GLOBALS['wp_filter'][ $hook ] : null;
		}

		try {
			foreach ( array( false, true ) as $with_recipient ) {
				foreach ( array_merge( $recipient_hooks, $send_hooks ) as $hook ) {
					unset( $GLOBALS['wp_filter'][ $hook ] );
				}

				$payload = $with_recipient ? array( 'notification_email' => 'updates@example.org' ) : array( 'disabled_plugins' => array() );
				set_transient( 'wpcpmsp_auto_update_settings', (object) $payload, 5 * MINUTE_IN_SECONDS );

				// initialize() only runs in an autoupdate context; cron is the one a test can simulate.
				add_filter( 'wp_doing_cron', '__return_true' );

				$module = new AutoUpdatePluginsFilter();
				$method = new ReflectionMethod( $module, 'initialize' );
				$method->setAccessible( true );
				$method->invoke( $module );

				foreach ( array_merge( $recipient_hooks, $send_hooks ) as $hook ) {
					Assert::assertSame(
						$with_recipient,
						has_filter( $hook ),
						$with_recipient ? "$hook should be filtered once a recipient is configured." : "$hook must be left alone without a recipient."
					);
				}
			}
		} finally {
			foreach ( $snapshot as $hook => $value ) {
				if ( null === $value ) {
					unset( $GLOBALS['wp_filter'][ $hook ] );
				} else {
					$GLOBALS['wp_filter'][ $hook ] = $value;
				}
			}
			$this->reset_settings_storage();
		}
	}

	/**
	 * With no endpoint configured the module asks nobody: it makes no request, holds nothing
	 * back, and is not fail-closed. This is what a site nobody set up centrally gets.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function no_configured_endpoint_means_no_request_and_no_fail_closed( IntegrationTester $i ): void {
		delete_option( 'a8csp_atlantis_autoupdate_settings_url' );
		$this->reset_settings_storage();

		// A fail-safe cached while an endpoint was configured must not outlive it.
		set_transient( 'wpcpmsp_auto_update_settings', (object) array( 'disable_all' => true ), 5 * MINUTE_IN_SECONDS );

		$http_calls = 0;
		$count_http = static function () use ( &$http_calls ) {
			++$http_calls;
			return new WP_Error( 'unexpected_http', 'No remote request should be made without a configured endpoint.' );
		};
		add_filter( 'pre_http_request', $count_http, 10, 3 );

		try {
			Assert::assertSame( '', AutoUpdatePluginsFilter::get_settings_endpoint() );

			$module   = new AutoUpdatePluginsFilter();
			$settings = $this->fetch_settings( $module );

			Assert::assertIsObject( $settings );
			Assert::assertSame( array(), (array) $settings, 'No endpoint means no centralized settings at all.' );
			Assert::assertSame( 0, $http_calls );

			$this->set_module_settings( $module, $settings );
			Assert::assertTrue( $module->filter_maybe_disable_all_autoupdates( true ), 'Nothing is held back without centralized settings.' );

			$state = AutoUpdatePluginsFilter::get_settings_state();
			Assert::assertFalse( $state['settings_url_configured'] );
			Assert::assertFalse( $state['fail_closed'], 'A site that never fetches cannot be fail-closed.' );
			Assert::assertNull( $state['last_success'] );
		} finally {
			remove_filter( 'pre_http_request', $count_http, 10 );
			$this->reset_settings_storage();
		}
	}

	/**
	 * The stored option is where the endpoint comes from, and only an http(s) URL counts as one.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function settings_endpoint_is_read_from_the_stored_option( IntegrationTester $i ): void {
		Assert::assertSame( self::SETTINGS_URL, AutoUpdatePluginsFilter::get_settings_endpoint() );

		update_option( 'a8csp_atlantis_autoupdate_settings_url', '  ' . self::SETTINGS_URL . '  ' );
		Assert::assertSame( self::SETTINGS_URL, AutoUpdatePluginsFilter::get_settings_endpoint(), 'Surrounding whitespace is not part of the URL.' );

		// A bare host is refused too: read as a URL it would be an endpoint that never answers.
		// So is plain http: whoever can answer for the endpoint decides the site's updates.
		foreach ( array( '', 'javascript:alert(1)', 'ftp://settings.test/settings', 'settings.test/settings', 'not-a-url', 'https://', 'http://settings.test/settings', array( self::SETTINGS_URL ) ) as $invalid ) {
			update_option( 'a8csp_atlantis_autoupdate_settings_url', $invalid );
			Assert::assertSame( '', AutoUpdatePluginsFilter::get_settings_endpoint() );
		}
	}

	/**
	 * What was fetched from one endpoint must not go on deciding updates once the site reads
	 * another, however the option was changed. Saving the endpoint it already has must keep the
	 * last known good payload, which is what carries the site through an outage.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function cached_settings_are_dropped_only_when_the_endpoint_changes( IntegrationTester $i ): void {
		$seed = function (): void {
			set_transient( 'wpcpmsp_auto_update_settings', (object) array( 'disable_all' => true ), 5 * MINUTE_IN_SECONDS );
			$this->store_last_known_good( array( 'disabled_plugins' => array( 'akismet/akismet.php' ) ), time() );
		};
		$is_cached = static fn(): bool => false !== get_transient( 'wpcpmsp_auto_update_settings' ) && false !== get_option( 'a8csp_atlantis_autoupdate_last_good_settings' );

		try {
			// The same endpoint again, exactly and with stray whitespace: nothing is dropped.
			$seed();
			update_option( 'a8csp_atlantis_autoupdate_settings_url', self::SETTINGS_URL );
			update_option( 'a8csp_atlantis_autoupdate_settings_url', self::SETTINGS_URL . ' ' );
			Assert::assertTrue( $is_cached(), 'Saving the same endpoint must keep the last known good payload.' );

			// A different endpoint.
			update_option( 'a8csp_atlantis_autoupdate_settings_url', 'https://other.test/wp-json/example/v1/settings/' );
			Assert::assertFalse( get_transient( 'wpcpmsp_auto_update_settings' ) );
			Assert::assertFalse( get_option( 'a8csp_atlantis_autoupdate_last_good_settings' ) );

			// The endpoint removed.
			$seed();
			delete_option( 'a8csp_atlantis_autoupdate_settings_url' );
			Assert::assertFalse( $is_cached(), 'Removing the endpoint must drop what was fetched from it.' );

			// An endpoint given to a site that had none.
			$seed();
			add_option( 'a8csp_atlantis_autoupdate_settings_url', self::SETTINGS_URL );
			Assert::assertFalse( $is_cached(), 'A newly configured endpoint must not inherit an earlier payload.' );
		} finally {
			$this->reset_settings_storage();
		}
	}

	/**
	 * Who to ask before updating by hand is the team on a managed site, and nobody in particular
	 * anywhere else.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function manual_update_caution_only_names_the_team_on_a_managed_site( IntegrationTester $i ): void {
		$method = new ReflectionMethod( AutoUpdatePluginsFilter::class, 'get_manual_update_caution' );
		$method->setAccessible( true );

		update_option( 'a8csp_atlantis_managed_site', '1' );
		Assert::assertSame( 'Please contact the WordPress Special Projects team before manually updating plugins.', $method->invoke( null, ' plugins' ) );

		update_option( 'a8csp_atlantis_managed_site', '0' );
		Assert::assertStringNotContainsString( 'Special Projects', $method->invoke( null ) );
		Assert::assertStringEndsWith( 'before manually updating.', $method->invoke( null ) );
	}

	/**
	 * Plugin-specific centralized settings should disable matching plugin autoupdates only.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function centralized_plugin_blocks_disable_only_selected_plugins( IntegrationTester $i ): void {
		$module = new AutoUpdatePluginsFilter();
		$this->set_module_settings(
			$module,
			(object) array(
				'canary_sites'      => array(),
				'disabled_plugins'  => array(
					'akismet/akismet.php',
				),
			)
		);

		$blocked_plugin_item = (object) array(
			'plugin' => 'akismet/akismet.php',
			'slug'   => 'akismet',
		);
		$allowed_plugin_item = (object) array(
			'plugin' => 'hello-dolly/hello.php',
			'slug'   => 'hello-dolly',
		);

		Assert::assertFalse( $module->filter_maybe_disable_all_autoupdates( true, $blocked_plugin_item ) );
		Assert::assertTrue( $module->filter_maybe_disable_all_autoupdates( true, $allowed_plugin_item ) );
	}

	/**
	 * Centrally blocked plugins should not display PAF toggle actions.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function centralized_plugin_blocks_hide_plugin_column_toggle_action( IntegrationTester $i ): void {
		$this->set_current_user_as_admin();

		$settings = (object) array(
			'disabled_plugins' => array(
				'akismet/akismet.php',
			),
		);

		$admin_ui = new PluginFilterAdminUI( $settings );
		$html     = $admin_ui->filter_custom_setting_html( 'Current setting', 'akismet/akismet.php', array() );

		Assert::assertStringContainsString( 'Autoupdates have been explicitly deactivated for this plugin via centralized settings.', $html );
		Assert::assertStringNotContainsString( 'Disable PAF updates', $html );
	}

	/**
	 * Ensure schedule filters can be controlled through hooks.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function schedule_filters_respect_hour_and_day_filters( IntegrationTester $i ): void {
		$module = new AutoUpdatePluginsFilter();
		$item   = (object) array(
			'plugin'      => 'akismet/akismet.php',
			'slug'        => 'akismet',
			'new_version' => '1.0.0',
		);

		$holidays_filter = function () {
			return array();
		};
		$hours_filter = function () {
			return array(
				'start'      => '00',
				'end'        => '23',
				'friday_end' => '23',
			);
		};
		$days_filter = function () {
			return array();
		};

		add_filter( 'plugin_autoupdate_filter_holidays', $holidays_filter );
		add_filter( 'plugin_autoupdate_filter_hours', $hours_filter );
		add_filter( 'plugin_autoupdate_filter_days_off', $days_filter );

		Assert::assertTrue( $module->filter_auto_update_specific_times( true, $item ) );

		remove_filter( 'plugin_autoupdate_filter_holidays', $holidays_filter );
		remove_filter( 'plugin_autoupdate_filter_hours', $hours_filter );
		remove_filter( 'plugin_autoupdate_filter_days_off', $days_filter );
	}

	/**
	 * Core auto-updates are only ever held back: never turned on, never outside the window, and
	 * never attempted where core files cannot be overwritten.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function core_autoupdates_are_held_back_but_never_turned_on( IntegrationTester $i ): void {
		$module = new AutoUpdatePluginsFilter();
		$item   = (object) array(
			'response'  => 'autoupdate',
			'current'   => '7.1.5',
			'new_files' => '',
		);

		$always_open = function () {
			return array(
				'start'      => '00',
				'end'        => '23',
				'friday_end' => '23',
			);
		};
		$never_open  = function () {
			return array(
				'start'      => '24',
				'end'        => '24',
				'friday_end' => '24',
			);
		};
		$no_days_off = function () {
			return array();
		};
		$no_holidays = function () {
			return array();
		};

		add_filter( 'plugin_autoupdate_filter_holidays', $no_holidays );
		add_filter( 'plugin_autoupdate_filter_days_off', $no_days_off );

		add_filter( 'plugin_autoupdate_filter_hours', $always_open );
		Assert::assertFalse( $module->filter_auto_update_core( false, $item ) );
		Assert::assertFalse( $module->filter_auto_update_core( null, $item ) );

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$writable = 'direct' !== get_filesystem_method( array(), ABSPATH, true ) || wp_is_writable( ABSPATH . 'wp-admin/includes/update-core.php' );
		Assert::assertSame( $writable, $module->filter_auto_update_core( true, $item ) );
		Assert::assertSame( $writable, $module->filter_core_update_notification_email( true, $item ) );
		Assert::assertFalse( $module->filter_core_update_notification_email( false, $item ) );
		remove_filter( 'plugin_autoupdate_filter_hours', $always_open );

		add_filter( 'plugin_autoupdate_filter_hours', $never_open );
		Assert::assertFalse( $module->filter_auto_update_core( true, $item ) );
		remove_filter( 'plugin_autoupdate_filter_hours', $never_open );

		remove_filter( 'plugin_autoupdate_filter_holidays', $no_holidays );
		remove_filter( 'plugin_autoupdate_filter_days_off', $no_days_off );
	}

	/**
	 * Delay cleanup should remove plugin entries once updates complete.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function delay_cleanup_clears_saved_delay_entries( IntegrationTester $i ): void {
		update_option(
			'plugin_update_delays',
			array(
				'akismet/akismet.php' => array(
					'1.0.0' => time() + HOUR_IN_SECONDS,
				),
			)
		);

		$module = new AutoUpdatePluginsFilter();
		$module->cleanup_plugin_delay_after_update_complete(
			(object) array(),
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'plugins' => array( 'akismet/akismet.php' ),
			)
		);

		$delays = get_option( 'plugin_update_delays', array() );
		Assert::assertIsArray( $delays );
		Assert::assertArrayNotHasKey( 'akismet/akismet.php', $delays );
	}

	/**
	 * Only the update that brings a paired plugin back to its partner's major.minor counts as a catch-up.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function paired_catch_up_is_only_the_update_that_levels_the_pair( IntegrationTester $i ): void {
		$this->with_fake_pair(
			'5.47.0',
			'5.46.0',
			true,
			function () {
				Assert::assertTrue( PluginPairs::is_catch_up( self::PAIRED_PREMIUM, '5.47.0' ) );
				Assert::assertTrue( PluginPairs::is_catch_up( self::PAIRED_PREMIUM, '5.47.2' ), 'Any patch of the matching minor levels the pair.' );
				Assert::assertFalse( PluginPairs::is_catch_up( self::PAIRED_PREMIUM, '5.46.1' ), 'A patch of the old minor leaves the pair mismatched.' );
				Assert::assertFalse( PluginPairs::is_catch_up( self::PAIRED_FREE, '5.48.0' ), 'The plugin that is ahead is not catching up.' );
				Assert::assertFalse( PluginPairs::is_catch_up( 'akismet/akismet.php', '5.47.0' ), 'An unpaired plugin is never a catch-up.' );

				Assert::assertSame(
					array(
						array(
							'plugin'          => self::PAIRED_FREE,
							'version'         => '5.47.0',
							'partner'         => self::PAIRED_PREMIUM,
							'partner_version' => '5.46.0',
						),
					),
					PluginPairs::get_mismatched_pairs()
				);
			}
		);

		$this->with_fake_pair(
			'5.46.0',
			'5.47.0',
			true,
			function () {
				Assert::assertTrue( PluginPairs::is_catch_up( self::PAIRED_FREE, '5.47.0' ), 'Either plugin can be the one behind.' );
			}
		);

		$this->with_fake_pair(
			'5.46.0',
			'5.46.0',
			true,
			function () {
				Assert::assertFalse( PluginPairs::is_catch_up( self::PAIRED_FREE, '5.46.1' ) );
				Assert::assertSame( array(), PluginPairs::get_mismatched_pairs() );
			}
		);

		$this->with_fake_pair(
			'5.47.0',
			'5.46.0',
			false,
			function () {
				Assert::assertFalse( PluginPairs::is_catch_up( self::PAIRED_PREMIUM, '5.47.0' ), 'An inactive partner breaks nothing.' );
				Assert::assertSame( array(), PluginPairs::get_mismatched_pairs() );
			}
		);
	}

	/**
	 * A catch-up waits for neither the update window nor the release delay, while any other update still does.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function paired_catch_up_skips_the_window_and_the_delay( IntegrationTester $i ): void {
		$module    = new AutoUpdatePluginsFilter();
		$catch_up  = (object) array(
			'plugin'      => self::PAIRED_PREMIUM,
			'slug'        => 'example-premium',
			'new_version' => '5.47.0',
		);
		$leap      = (object) array(
			'plugin'      => self::PAIRED_FREE,
			'slug'        => 'example',
			'new_version' => '5.48.0',
		);
		$no_window = function () {
			return array( 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun' );
		};
		$requests  = 0;
		$count     = function () use ( &$requests ) {
			++$requests;
			return new WP_Error( 'http_request_blocked', 'Blocked in tests.' );
		};

		$this->set_module_settings( $module, new \stdClass() );
		add_filter( 'plugin_autoupdate_filter_days_off', $no_window );
		add_filter( 'pre_http_request', $count );

		try {
			$this->with_fake_pair(
				'5.47.0',
				'5.46.0',
				true,
				function () use ( $module, $catch_up, $leap, &$requests ) {
					Assert::assertTrue( $module->filter_auto_update_specific_times( false, $catch_up ) );
					Assert::assertFalse( $module->filter_auto_update_specific_times( true, $leap ), 'Other updates still wait for the window.' );

					Assert::assertTrue( $module->filter_enforce_delay( true, $catch_up ) );
					Assert::assertSame( 0, $requests, 'A catch-up does not look up a release date.' );
				}
			);
		} finally {
			remove_filter( 'plugin_autoupdate_filter_days_off', $no_window );
			remove_filter( 'pre_http_request', $count );
		}
	}

	/**
	 * Updating a paired plugin, or installing one from a zip, schedules a catch-up; updating anything else does not.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function updating_a_paired_plugin_schedules_a_catch_up( IntegrationTester $i ): void {
		$catch_up = new PairedCatchUp();
		$pairs    = function () {
			return array( array( self::PAIRED_FREE, self::PAIRED_PREMIUM ) );
		};

		add_filter( 'a8csp_atlantis_autoupdate_plugin_pairs', $pairs );
		wp_clear_scheduled_hook( PairedCatchUp::HOOK, array( 0 ) );

		try {
			$catch_up->maybe_schedule_after_upgrade(
				(object) array(),
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'plugins' => array( 'akismet/akismet.php' ),
				)
			);
			Assert::assertFalse( wp_next_scheduled( PairedCatchUp::HOOK, array( 0 ) ) );

			$catch_up->maybe_schedule_after_upgrade(
				(object) array(),
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'plugins' => array( 'akismet/akismet.php', self::PAIRED_FREE ),
				)
			);
			Assert::assertIsInt( wp_next_scheduled( PairedCatchUp::HOOK, array( 0 ) ) );

			// The automatic updater upgrades one plugin at a time, which reports `plugin`, not `plugins`.
			wp_clear_scheduled_hook( PairedCatchUp::HOOK, array( 0 ) );
			$catch_up->maybe_schedule_after_upgrade(
				(object) array(),
				array(
					'action' => 'update',
					'type'   => 'plugin',
					'plugin' => 'akismet/akismet.php',
				)
			);
			Assert::assertFalse( wp_next_scheduled( PairedCatchUp::HOOK, array( 0 ) ) );

			$catch_up->maybe_schedule_after_upgrade(
				(object) array(),
				array(
					'action' => 'update',
					'type'   => 'plugin',
					'plugin' => self::PAIRED_FREE,
				)
			);
			Assert::assertIsInt( wp_next_scheduled( PairedCatchUp::HOOK, array( 0 ) ) );

			wp_clear_scheduled_hook( PairedCatchUp::HOOK, array( 0 ) );
			$catch_up->maybe_schedule_after_upgrade(
				(object) array(),
				array(
					'action' => 'install',
					'type'   => 'plugin',
				)
			);
			Assert::assertIsInt( wp_next_scheduled( PairedCatchUp::HOOK, array( 0 ) ) );
		} finally {
			remove_filter( 'a8csp_atlantis_autoupdate_plugin_pairs', $pairs );
			wp_clear_scheduled_hook( PairedCatchUp::HOOK, array( 0 ) );
		}
	}

	/**
	 * With every pair level, the catch-up neither checks for updates nor schedules another attempt.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function paired_catch_up_stops_once_the_pair_is_level( IntegrationTester $i ): void {
		$catch_up = new PairedCatchUp();
		$requests = 0;
		$count    = function () use ( &$requests ) {
			++$requests;
			return new WP_Error( 'http_request_blocked', 'Blocked in tests.' );
		};

		add_filter( 'pre_http_request', $count );

		try {
			$this->with_fake_pair(
				'5.47.0',
				'5.47.1',
				true,
				function () use ( $catch_up ) {
					$catch_up->run( 0 );
				}
			);

			Assert::assertSame( 0, $requests );
			Assert::assertFalse( wp_next_scheduled( PairedCatchUp::HOOK, array( 1 ) ) );
		} finally {
			remove_filter( 'pre_http_request', $count );
			wp_clear_scheduled_hook( PairedCatchUp::HOOK, array( 1 ) );
		}
	}

	/**
	 * A failed settings fetch negative-caches the fail-safe default instead of refetching on every request.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function failed_settings_fetch_negative_caches_safe_default( IntegrationTester $i ): void {
		delete_transient( 'wpcpmsp_auto_update_settings' );

		$force_failure = static function () {
			return new WP_Error( 'http_request_failed', 'Simulated endpoint outage' );
		};
		add_filter( 'pre_http_request', $force_failure, 10, 3 );

		try {
			$module = new AutoUpdatePluginsFilter();
			$method = new ReflectionMethod( $module, 'get_auto_update_settings' );
			$method->setAccessible( true );

			$threw = false;
			try {
				$method->invoke( $module );
			} catch ( \Exception $exception ) {
				$threw = true;
			}

			Assert::assertTrue( $threw, 'A failed remote fetch should surface an exception to the caller.' );

			$cached = get_transient( 'wpcpmsp_auto_update_settings' );
			Assert::assertIsObject( $cached );
			Assert::assertTrue( ! empty( $cached->disable_all ) );
		} finally {
			remove_filter( 'pre_http_request', $force_failure, 10 );
			delete_transient( 'wpcpmsp_auto_update_settings' );
		}
	}

	/**
	 * A warm settings transient is returned without making a remote request.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function warm_settings_transient_skips_remote_request( IntegrationTester $i ): void {
		set_transient( 'wpcpmsp_auto_update_settings', (object) array( 'disable_all' => true ), 5 * MINUTE_IN_SECONDS );

		$http_calls = 0;
		$count_http = static function ( $pre ) use ( &$http_calls ) {
			++$http_calls;
			return new WP_Error( 'unexpected_http', 'No remote request should be made when the transient is warm.' );
		};
		add_filter( 'pre_http_request', $count_http, 10, 3 );

		try {
			$module = new AutoUpdatePluginsFilter();
			$method = new ReflectionMethod( $module, 'get_auto_update_settings' );
			$method->setAccessible( true );

			$settings = $method->invoke( $module );

			Assert::assertIsObject( $settings );
			Assert::assertTrue( ! empty( $settings->disable_all ) );
			Assert::assertSame( 0, $http_calls, 'A warm transient must not trigger a remote request.' );
		} finally {
			remove_filter( 'pre_http_request', $count_http, 10 );
			delete_transient( 'wpcpmsp_auto_update_settings' );
		}
	}

	/**
	 * Auto-update context gating returns false on a front-end request and true during cron.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function autoupdate_context_gating_distinguishes_request_types( IntegrationTester $i ): void {
		$module = new AutoUpdatePluginsFilter();
		$method = new ReflectionMethod( $module, 'is_autoupdate_context' );
		$method->setAccessible( true );

		// Front-end request: none of the three contexts apply.
		Assert::assertFalse( is_admin(), 'Test precondition: not an admin request.' );
		Assert::assertFalse( wp_doing_cron(), 'Test precondition: not a cron request.' );
		Assert::assertFalse( defined( 'WP_CLI' ) && WP_CLI, 'Test precondition: not a WP-CLI request.' );
		Assert::assertFalse( $method->invoke( $module ), 'A front-end request is not an autoupdate context.' );

		// Cron request: wp_doing_cron() is filterable, so simulate it without loading admin includes.
		add_filter( 'wp_doing_cron', '__return_true' );
		try {
			Assert::assertTrue( $method->invoke( $module ), 'A cron request is an autoupdate context.' );
		} finally {
			remove_filter( 'wp_doing_cron', '__return_true' );
		}
	}

	/**
	 * On a front-end request, initialize() short-circuits before fetching the centralized settings.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function front_end_initialize_makes_no_remote_request( IntegrationTester $i ): void {
		Assert::assertFalse( is_admin(), 'Test precondition: not an admin request.' );
		delete_transient( 'wpcpmsp_auto_update_settings' );

		$http_calls = 0;
		$count_http = static function ( $pre ) use ( &$http_calls ) {
			++$http_calls;
			return new WP_Error( 'unexpected_http', 'initialize() must not call the settings endpoint on a front-end request.' );
		};
		add_filter( 'pre_http_request', $count_http, 10, 3 );

		try {
			$module = new AutoUpdatePluginsFilter();
			$method = new ReflectionMethod( $module, 'initialize' );
			$method->setAccessible( true );
			$method->invoke( $module );

			Assert::assertSame( 0, $http_calls, 'No remote request should be made on a front-end request.' );
			Assert::assertFalse( get_transient( 'wpcpmsp_auto_update_settings' ), 'No settings transient should be written on a front-end request.' );
		} finally {
			remove_filter( 'pre_http_request', $count_http, 10 );
			delete_transient( 'wpcpmsp_auto_update_settings' );
		}
	}

	/**
	 * The settings endpoint must be overridable so a site can be pointed elsewhere.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function settings_endpoint_is_overridable( IntegrationTester $i ): void {
		$this->reset_settings_storage();

		$requested_url = null;
		$capture       = static function ( $pre, $args, $url ) use ( &$requested_url ) {
			$requested_url = $url;
			return new WP_Error( 'http_request_failed', 'Captured.' );
		};
		$override = static function () {
			return 'https://override.test/wp-json/example/v1/settings/';
		};

		add_filter( 'a8csp_atlantis_autoupdate_settings_url', $override );
		add_filter( 'pre_http_request', $capture, 10, 3 );

		try {
			$this->fetch_settings( new AutoUpdatePluginsFilter() );

			Assert::assertSame(
				'https://override.test/wp-json/example/v1/settings/',
				$requested_url,
				'The settings request must use the filtered endpoint.'
			);
		} finally {
			remove_filter( 'pre_http_request', $capture, 10 );
			remove_filter( 'a8csp_atlantis_autoupdate_settings_url', $override );
			$this->reset_settings_storage();
		}
	}

	/**
	 * A successful fetch must be recorded so it can be reused while the endpoint is unreachable.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function successful_fetch_records_last_known_good_settings( IntegrationTester $i ): void {
		$this->reset_settings_storage();

		$respond = $this->http_response( array( 'disabled_plugins' => array( 'akismet/akismet.php' ) ) );
		add_filter( 'pre_http_request', $respond, 10, 3 );

		try {
			$settings = $this->fetch_settings( new AutoUpdatePluginsFilter() );

			Assert::assertIsObject( $settings );
			Assert::assertSame( array( 'akismet/akismet.php' ), (array) $settings->disabled_plugins );

			$last_good = get_option( 'a8csp_atlantis_autoupdate_last_good_settings' );
			Assert::assertIsArray( $last_good, 'A successful fetch must be recorded as the last known good settings.' );
			Assert::assertArrayHasKey( 'settings', $last_good );
			Assert::assertArrayHasKey( 'timestamp', $last_good );
			Assert::assertGreaterThan( 0, $last_good['timestamp'] );
		} finally {
			remove_filter( 'pre_http_request', $respond, 10 );
			$this->reset_settings_storage();
		}
	}

	/**
	 * A payload the module cannot read is a failed fetch: the last known good settings stay in
	 * force and stay stored, instead of being replaced by something read as "no restrictions".
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function malformed_payload_is_a_failed_fetch_not_settings( IntegrationTester $i ): void {
		$malformed = array(
			'an empty list'              => '[]',
			'null'                       => 'null',
			'a string'                   => '"ok"',
			'an unreadable disable_all'  => '{"disable_all":"maybe","disabled_plugins":[]}',
			'a disable_all list'         => '{"disable_all":[true],"disabled_plugins":[]}',
			'a disabled_plugins string'  => '{"disabled_plugins":"hello-dolly/hello.php"}',
			'a disabled_plugins object'  => '{"disabled_plugins":{"0":"hello-dolly/hello.php"}}',
			'a canary_sites string'      => '{"canary_sites":"example.org","disabled_plugins":[]}',
		);

		foreach ( $malformed as $label => $body ) {
			$this->reset_settings_storage();
			$this->store_last_known_good( array( 'disabled_plugins' => array( 'akismet/akismet.php' ) ), time() - HOUR_IN_SECONDS );
			$stored = get_option( 'a8csp_atlantis_autoupdate_last_good_settings' );

			$respond = $this->raw_http_response( $body );
			add_filter( 'pre_http_request', $respond, 10, 3 );

			try {
				$settings = $this->fetch_settings( new AutoUpdatePluginsFilter() );

				Assert::assertIsObject( $settings, "A payload holding $label must fall back to the last known good settings." );
				Assert::assertSame( array( 'akismet/akismet.php' ), (array) $settings->disabled_plugins, "A payload holding $label must not lift the blocks." );
				Assert::assertEquals( $stored, get_option( 'a8csp_atlantis_autoupdate_last_good_settings' ), "A payload holding $label must not replace the last known good settings." );
			} finally {
				remove_filter( 'pre_http_request', $respond, 10 );
			}
		}

		$this->reset_settings_storage();
	}

	/**
	 * A kill switch written as a string or a number still stops updates, and one that says
	 * false in any of those forms does not.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function disable_all_is_read_as_a_boolean( IntegrationTester $i ): void {
		$cases = array(
			'{"disable_all":true}'    => true,
			'{"disable_all":"true"}'  => true,
			'{"disable_all":1}'       => true,
			'{"disable_all":"1"}'     => true,
			'{"disable_all":false}'   => false,
			'{"disable_all":"false"}' => false,
			'{"disable_all":0}'       => false,
		);

		foreach ( $cases as $body => $expected ) {
			$this->reset_settings_storage();

			$respond = $this->raw_http_response( $body );
			add_filter( 'pre_http_request', $respond, 10, 3 );

			try {
				$module   = new AutoUpdatePluginsFilter();
				$settings = $this->fetch_settings( $module );

				Assert::assertIsObject( $settings, "$body must be read as settings." );
				Assert::assertSame( $expected, $settings->disable_all, "$body must be read as " . ( $expected ? 'true' : 'false' ) . '.' );

				$this->set_module_settings( $module, $settings );
				Assert::assertSame( ! $expected, $module->filter_maybe_disable_all_autoupdates( true ), "$body must decide whether updates run." );
			} finally {
				remove_filter( 'pre_http_request', $respond, 10 );
			}
		}

		$this->reset_settings_storage();
	}

	/**
	 * Every key is optional, and an endpoint that writes a missing one as null must not have its
	 * payload thrown away as malformed.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function null_keys_are_read_as_missing( IntegrationTester $i ): void {
		$this->reset_settings_storage();
		$this->store_last_known_good( array( 'disabled_plugins' => array( 'akismet/akismet.php' ) ), time() - HOUR_IN_SECONDS );

		$respond = $this->raw_http_response( '{"disable_all":null,"disabled_plugins":null,"canary_sites":null}' );
		add_filter( 'pre_http_request', $respond, 10, 3 );

		try {
			$module   = new AutoUpdatePluginsFilter();
			$settings = $this->fetch_settings( $module );

			Assert::assertEquals( new stdClass(), $settings, 'Null keys must be read as missing, not as a failed fetch.' );

			$this->set_module_settings( $module, $settings );
			Assert::assertTrue( $module->filter_maybe_disable_all_autoupdates( true ), 'A null kill switch must not stop updates.' );
		} finally {
			remove_filter( 'pre_http_request', $respond, 10 );
			$this->reset_settings_storage();
		}
	}

	/**
	 * A brief outage must reuse the last known good payload rather than stopping every update.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function failed_fetch_falls_back_to_last_known_good_within_grace( IntegrationTester $i ): void {
		$this->reset_settings_storage();
		$this->store_last_known_good(
			array( 'disabled_plugins' => array( 'akismet/akismet.php' ) ),
			time() - HOUR_IN_SECONDS
		);

		$fail = static function () {
			return new WP_Error( 'http_request_failed', 'Simulated endpoint outage' );
		};
		add_filter( 'pre_http_request', $fail, 10, 3 );

		try {
			$settings = $this->fetch_settings( new AutoUpdatePluginsFilter() );

			Assert::assertIsObject( $settings, 'A recent last known good payload must be used instead of failing closed.' );
			Assert::assertTrue( empty( $settings->disable_all ), 'A brief outage must not disable every autoupdate.' );
			Assert::assertSame(
				array( 'akismet/akismet.php' ),
				(array) $settings->disabled_plugins,
				'Deliberate blocks must still be honoured while serving stale settings.'
			);
		} finally {
			remove_filter( 'pre_http_request', $fail, 10 );
			$this->reset_settings_storage();
		}
	}

	/**
	 * A prolonged outage must still end in the conservative state.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function failed_fetch_falls_closed_once_the_grace_period_expires( IntegrationTester $i ): void {
		$this->reset_settings_storage();
		$this->store_last_known_good(
			array( 'disabled_plugins' => array() ),
			time() - ( 25 * HOUR_IN_SECONDS )
		);

		$fail = static function () {
			return new WP_Error( 'http_request_failed', 'Simulated endpoint outage' );
		};
		add_filter( 'pre_http_request', $fail, 10, 3 );

		try {
			$settings = $this->fetch_settings( new AutoUpdatePluginsFilter() );

			Assert::assertNull( $settings, 'An expired last known good payload must surface an exception to the caller.' );

			$cached = get_transient( 'wpcpmsp_auto_update_settings' );
			Assert::assertIsObject( $cached );
			Assert::assertTrue( ! empty( $cached->disable_all ), 'The fail-safe must still be negative-cached.' );
		} finally {
			remove_filter( 'pre_http_request', $fail, 10 );
			$this->reset_settings_storage();
		}
	}

	/**
	 * The grace window must be adjustable without a code change.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function grace_period_is_filterable( IntegrationTester $i ): void {
		$this->reset_settings_storage();
		$this->store_last_known_good( array( 'disabled_plugins' => array() ), time() );

		$no_grace = static function () {
			return 0;
		};
		$fail = static function () {
			return new WP_Error( 'http_request_failed', 'Simulated endpoint outage' );
		};

		add_filter( 'a8csp_atlantis_autoupdate_settings_grace', $no_grace );
		add_filter( 'pre_http_request', $fail, 10, 3 );

		try {
			$settings = $this->fetch_settings( new AutoUpdatePluginsFilter() );

			Assert::assertNull( $settings, 'A zero grace window must fail closed immediately.' );
		} finally {
			remove_filter( 'pre_http_request', $fail, 10 );
			remove_filter( 'a8csp_atlantis_autoupdate_settings_grace', $no_grace );
			$this->reset_settings_storage();
		}
	}

	/**
	 * The fail-closed state must be readable from storage, because the REST status request
	 * is not an autoupdate context and so never populates the module's settings property.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function settings_state_is_readable_without_initializing_the_module( IntegrationTester $i ): void {
		$this->reset_settings_storage();

		$state = AutoUpdatePluginsFilter::get_settings_state();

		Assert::assertTrue( $state['settings_url_configured'] );
		Assert::assertTrue( $state['fail_closed'], 'With nothing stored, the site is fail-closed.' );
		Assert::assertNull( $state['last_success'] );
		Assert::assertNull( $state['seconds_since_success'] );

		$this->store_last_known_good( array( 'disabled_plugins' => array() ), time() - HOUR_IN_SECONDS );

		$state = AutoUpdatePluginsFilter::get_settings_state();

		Assert::assertFalse( $state['fail_closed'], 'A last known good payload inside the grace window is not fail-closed.' );
		Assert::assertIsInt( $state['last_success'] );
		Assert::assertGreaterThanOrEqual( HOUR_IN_SECONDS, $state['seconds_since_success'] );

		$this->store_last_known_good( array( 'disabled_plugins' => array() ), time() - ( 25 * HOUR_IN_SECONDS ) );

		$state = AutoUpdatePluginsFilter::get_settings_state();

		Assert::assertTrue( $state['fail_closed'], 'A last known good payload older than the grace window is fail-closed.' );

		$this->reset_settings_storage();
	}

	/**
	 * Invokes the private settings fetch, returning null when it throws.
	 *
	 * @param AutoUpdatePluginsFilter $module Module instance.
	 *
	 * @return \stdClass|null
	 */
	private function fetch_settings( AutoUpdatePluginsFilter $module ): ?\stdClass {
		$method = new ReflectionMethod( $module, 'get_auto_update_settings' );
		$method->setAccessible( true );

		try {
			return $method->invoke( $module );
		} catch ( \Exception $exception ) {
			return null;
		}
	}

	/**
	 * Builds a `pre_http_request` callback returning a successful response with the given body.
	 *
	 * @param string $body Response body.
	 *
	 * @return callable
	 */
	private function raw_http_response( string $body ): callable {
		return static function () use ( $body ) {
			return array(
				'headers'  => array(),
				'body'     => $body,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
	}

	/**
	 * Builds a `pre_http_request` callback returning a successful JSON response.
	 *
	 * @param array $payload Response payload.
	 *
	 * @return callable
	 */
	private function http_response( array $payload ): callable {
		return static function () use ( $payload ) {
			return array(
				'headers'  => array(),
				'body'     => (string) wp_json_encode( $payload ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
	}

	/**
	 * Seeds the last known good settings option.
	 *
	 * @param array $payload   Settings payload.
	 * @param int   $timestamp When the payload was last fetched successfully.
	 *
	 * @return void
	 */
	private function store_last_known_good( array $payload, int $timestamp ): void {
		update_option(
			'a8csp_atlantis_autoupdate_last_good_settings',
			array(
				'settings'  => (object) $payload,
				'timestamp' => $timestamp,
			)
		);
	}

	/**
	 * Clears both the settings transient and the last known good option.
	 *
	 * @return void
	 */
	private function reset_settings_storage(): void {
		delete_transient( 'wpcpmsp_auto_update_settings' );
		delete_option( 'a8csp_atlantis_autoupdate_last_good_settings' );
	}

	/**
	 * Set current user as admin to satisfy capability checks.
	 *
	 * @return void
	 */
	private function set_current_user_as_admin(): void {
		$admin_user = get_user_by( 'login', 'admin' );

		if ( $admin_user instanceof WP_User ) {
			wp_set_current_user( $admin_user->ID );
			return;
		}

		$user_id = wp_create_user( 'admin', 'password', 'admin@example.com' );
		if ( is_wp_error( $user_id ) ) {
			return;
		}

		$user = new WP_User( $user_id );
		$user->set_role( 'administrator' );
		wp_set_current_user( $user_id );
	}

	/**
	 * Run a test with a fake pair of plugins installed, at the given versions, and the free one active.
	 *
	 * @param string   $version         Version of the free plugin.
	 * @param string   $partner_version Version of the premium plugin.
	 * @param bool     $partner_active  Whether the premium plugin is active too.
	 * @param callable $test            The test.
	 *
	 * @return void
	 */
	private function with_fake_pair( string $version, string $partner_version, bool $partner_active, callable $test ): void {
		$pairs  = function () {
			return array( array( self::PAIRED_FREE, self::PAIRED_PREMIUM ) );
		};
		$active = function () use ( $partner_active ) {
			return $partner_active ? array( self::PAIRED_FREE, self::PAIRED_PREMIUM ) : array( self::PAIRED_FREE );
		};

		add_filter( 'a8csp_atlantis_autoupdate_plugin_pairs', $pairs );
		add_filter( 'pre_option_active_plugins', $active );
		wp_cache_set(
			'plugins',
			array(
				'' => array(
					self::PAIRED_FREE    => array(
						'Name'    => 'Example',
						'Version' => $version,
					),
					self::PAIRED_PREMIUM => array(
						'Name'    => 'Example Premium',
						'Version' => $partner_version,
					),
				),
			),
			'plugins'
		);

		try {
			$test();
		} finally {
			remove_filter( 'a8csp_atlantis_autoupdate_plugin_pairs', $pairs );
			remove_filter( 'pre_option_active_plugins', $active );
			wp_cache_delete( 'plugins', 'plugins' );
		}
	}

	/**
	 * Inject settings into module without running remote initialization.
	 *
	 * @param AutoUpdatePluginsFilter $module   Module instance.
	 * @param \stdClass               $settings Settings object.
	 *
	 * @return void
	 */
	private function set_module_settings( AutoUpdatePluginsFilter $module, \stdClass $settings ): void {
		$reflection = new ReflectionClass( $module );
		$property   = $reflection->getProperty( 'settings' );
		$property->setAccessible( true );
		$property->setValue( $module, $settings );
	}
}
