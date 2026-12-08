<?php
/**
 * Integration tests for the User Watcher module.
 */

declare(strict_types=1);

use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\LogTable;
use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Recorder;
use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\RequestSnapshot;
use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\Sanitizer;
use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\SettingsScreen;
use A8C\SpecialProjects\Atlantis\Modules\UserWatcher\UserWatcher;
use PHPUnit\Framework\Assert;
use Tests\Support\IntegrationTester;

/**
 * User Watcher module integration tests.
 */
class UserWatcherTestCest {
	/**
	 * The option the module's settings are stored in.
	 *
	 * @var string
	 */
	private const OPTION_NAME = 'a8csp_module_user-watcher';

	/**
	 * The user being watched in the current test.
	 *
	 * @var int
	 */
	private int $watched_id = 0;

	/**
	 * A second user, who is not being watched.
	 *
	 * @var int
	 */
	private int $other_id = 0;

	/**
	 * The module settings as they were before the test.
	 *
	 * @var mixed
	 */
	private mixed $original_settings = null;

	/**
	 * Creates the log table and two users, and starts each test with an empty log.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function _before( IntegrationTester $i ): void {
		global $wpdb;

		LogTable::maybe_create_table();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', LogTable::get_table_name() ) );

		$suffix           = wp_generate_password( 8, false );
		$this->watched_id = (int) wp_insert_user(
			array(
				'user_login' => "john_doe_$suffix",
				'user_email' => "john.doe.$suffix@example.com",
				'user_pass'  => wp_generate_password(),
				'role'       => 'administrator',
			)
		);
		$this->other_id   = (int) wp_insert_user(
			array(
				'user_login' => "jane_doe_$suffix",
				'user_email' => "jane.doe.$suffix@example.com",
				'user_pass'  => wp_generate_password(),
				'role'       => 'administrator',
			)
		);

		$this->original_settings = get_option( self::OPTION_NAME, null );
	}

	/**
	 * Removes the users and puts the module settings back.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function _after( IntegrationTester $i ): void {
		wp_set_current_user( 0 );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->watched_id );
		wp_delete_user( $this->other_id );

		if ( null === $this->original_settings ) {
			delete_option( self::OPTION_NAME );
		} else {
			update_option( self::OPTION_NAME, $this->original_settings );
		}
	}

	/**
	 * A site that has never stored settings for the module gets it switched off.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function module_is_off_by_default( IntegrationTester $i ): void {
		$module = new UserWatcher();
		delete_option( self::OPTION_NAME );

		$module->maybe_set_default_settings();

		Assert::assertSame( 'User Watcher', $module->get_name() );
		Assert::assertFalse( $module->is_mandatory() );
		Assert::assertSame( '0', get_option( self::OPTION_NAME )['enabled'] );
		Assert::assertFalse( $module->is_active() );
	}

	/**
	 * The module refuses to be switched on until a user has been chosen.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function module_cannot_be_enabled_without_a_user( IntegrationTester $i ): void {
		$module = new UserWatcher();
		update_option( self::OPTION_NAME, array( 'enabled' => '0' ) );

		$result = $module->set_enabled( true );
		Assert::assertInstanceOf( WP_Error::class, $result );
		Assert::assertSame( 'a8csp_atlantis_no_watched_user', $result->get_error_code() );
		Assert::assertFalse( $module->is_active() );

		$unknown = UserWatcher::set_watched_user( 'nobody-by-this-name' );
		Assert::assertInstanceOf( WP_Error::class, $unknown );
		Assert::assertSame( 'a8csp_atlantis_unknown_user', $unknown->get_error_code() );

		$user = UserWatcher::set_watched_user( get_userdata( $this->watched_id )->user_email );
		Assert::assertInstanceOf( WP_User::class, $user );
		Assert::assertSame( $this->watched_id, $user->ID );
		Assert::assertFalse( $module->is_active(), 'Choosing a user must not switch the module on.' );

		Assert::assertTrue( $module->set_enabled( true ) );
		Assert::assertTrue( $module->is_active() );
		Assert::assertSame( $this->watched_id, UserWatcher::get_watched_user()->ID );
	}

	/**
	 * Saving the settings form keeps the stored user when the selected one does not exist, and
	 * never enables the module without a user.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function settings_form_is_sanitized( IntegrationTester $i ): void {
		update_option( self::OPTION_NAME, array( 'enabled' => '0' ) );

		$saved = SettingsScreen::sanitize_settings(
			array(
				'enabled' => '1',
				'user_id' => '0',
			)
		);
		Assert::assertSame( '0', $saved['enabled'], 'No user: the module stays off.' );
		Assert::assertSame( 0, $saved['user_id'] );
		Assert::assertSame( UserWatcher::DEFAULT_RETENTION_DAYS, $saved['retention_days'] );

		$saved = SettingsScreen::sanitize_settings(
			array(
				'enabled'        => '1',
				'user_id'        => (string) $this->watched_id,
				'retention_days' => '14',
			)
		);
		Assert::assertSame( '1', $saved['enabled'] );
		Assert::assertSame( $this->watched_id, $saved['user_id'] );
		Assert::assertSame( 14, $saved['retention_days'] );

		update_option( self::OPTION_NAME, $saved );
		$saved = SettingsScreen::sanitize_settings(
			array(
				'enabled' => '1',
				'user_id' => '999999999',
			)
		);
		Assert::assertSame( $this->watched_id, $saved['user_id'], 'A user who does not exist keeps the stored one.' );
		Assert::assertSame( 14, $saved['retention_days'], 'A save without the field keeps the stored number of days.' );

		$saved = SettingsScreen::sanitize_settings(
			array(
				'enabled' => '0',
				'user_id' => $this->other_id,
			)
		);
		Assert::assertSame( $this->other_id, $saved['user_id'] );
	}

	/**
	 * Option changes are recorded with the values before and after, and only while the watched
	 * user is the current user.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function records_option_changes_by_the_watched_user_only( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();

		wp_set_current_user( $this->other_id );
		update_option( 'a8csp_test_watcher_option', 'by someone else' );
		$recorder->flush();
		Assert::assertCount( 0, $this->get_entries(), 'Nothing is recorded for another user.' );

		wp_set_current_user( $this->watched_id );
		update_option( 'a8csp_test_watcher_option', array( 'colour' => 'blue' ) );
		set_transient( 'a8csp_test_watcher_transient', 'noise' );
		delete_option( 'a8csp_test_watcher_option' );

		wp_set_current_user( $this->other_id );
		add_option( 'a8csp_test_watcher_option', 'by someone else again' );
		delete_option( 'a8csp_test_watcher_option' );
		delete_transient( 'a8csp_test_watcher_transient' );
		$recorder->flush();

		$entries = $this->get_entries();
		Assert::assertSame( array( 'option.updated', 'option.deleted' ), array_column( $entries, 'event' ), 'Transients are left out.' );

		Assert::assertSame( 'option', $entries[0]['object_type'] );
		Assert::assertSame( 'a8csp_test_watcher_option', $entries[0]['object_id'] );
		Assert::assertSame( (string) $this->watched_id, $entries[0]['user_id'] );
		Assert::assertSame( 'by someone else', $entries[0]['data']['old'] );
		Assert::assertSame( array( 'colour' => 'blue' ), $entries[0]['data']['new'] );
		Assert::assertSame( array( 'colour' => 'blue' ), $entries[1]['data']['old'] );
		Assert::assertSame( $entries[0]['request_id'], $entries[1]['request_id'] );
	}

	/**
	 * Secrets are hidden wherever they appear, and a changed password is reported without it.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function secrets_are_never_stored( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();
		wp_set_current_user( $this->watched_id );

		update_option( 'a8csp_test_watcher_api_key', 'sk_live_should_not_be_stored' );
		update_option(
			'a8csp_test_watcher_settings',
			array(
				'mode'     => 'live',
				'gateways' => array( 'client_secret' => 'should_not_be_stored_either' ),
			)
		);
		update_user_meta( $this->other_id, 'a8csp_test_access_token', 'nor_should_this' );
		wp_update_user(
			array(
				'ID'           => $this->other_id,
				'user_pass'    => 'a-new-password-nobody-should-see',
				'display_name' => 'Jane Smith',
			)
		);
		$recorder->flush();

		$stored = wp_json_encode( $this->get_entries() );
		Assert::assertStringNotContainsString( 'should_not_be_stored', $stored );
		Assert::assertStringNotContainsString( 'nor_should_this', $stored );
		Assert::assertStringNotContainsString( 'a-new-password-nobody-should-see', $stored );
		Assert::assertStringNotContainsString( get_userdata( $this->other_id )->user_pass, $stored );

		$settings = $this->get_entries( 'option.added', 'a8csp_test_watcher_settings' )[0]['data']['new'];
		Assert::assertSame( 'live', $settings['mode'], 'Only the secret is hidden.' );
		Assert::assertSame( Sanitizer::REDACTED, $settings['gateways']['client_secret'] );

		$user_update = $this->get_entries( 'user.updated' )[0];
		Assert::assertSame( (string) $this->other_id, $user_update['object_id'] );
		Assert::assertTrue( $user_update['data']['password_changed'] );
		Assert::assertSame( 'Jane Smith', $user_update['data']['changes']['display_name']['new'] );

		delete_option( 'a8csp_test_watcher_api_key' );
		delete_option( 'a8csp_test_watcher_settings' );
	}

	/**
	 * Creating, changing and deleting a post is recorded, with the fields that changed and the
	 * post's meta.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function records_content_changes( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();
		wp_set_current_user( $this->watched_id );

		$post_id = wp_insert_post(
			array(
				'post_title'   => 'First title',
				'post_content' => 'Some content.',
				'post_status'  => 'draft',
			)
		);
		update_post_meta( $post_id, 'a8csp_test_colour', 'blue' );
		update_post_meta( $post_id, 'a8csp_test_colour', 'green' );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_title'  => 'Second title',
				'post_status' => 'publish',
			)
		);
		wp_delete_post( $post_id, true );
		$recorder->flush();

		$created = $this->get_entries( 'post.created', (string) $post_id )[0];
		Assert::assertSame( 'First title', $created['data']['post_title'] );
		Assert::assertSame( 'draft', $created['data']['post_status'] );

		$updated = $this->get_entries( 'post.updated', (string) $post_id )[0];
		Assert::assertSame( 'First title', $updated['data']['changes']['post_title']['old'] );
		Assert::assertSame( 'Second title', $updated['data']['changes']['post_title']['new'] );
		Assert::assertSame( 'publish', $updated['data']['changes']['post_status']['new'] );
		Assert::assertArrayNotHasKey( 'post_content', $updated['data']['changes'], 'Unchanged fields are left out.' );

		$meta = $this->get_entries( 'meta.updated', (string) $post_id )[0];
		Assert::assertSame( 'post', $meta['object_type'] );
		Assert::assertSame( 'a8csp_test_colour', $meta['data']['key'] );
		Assert::assertSame( 'blue', $meta['data']['old'] );
		Assert::assertSame( 'green', $meta['data']['new'] );

		Assert::assertCount( 1, $this->get_entries( 'post.deleted', (string) $post_id ) );
	}

	/**
	 * A value too large to store whole is replaced by a preview, with its length and a hash.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function large_values_are_truncated( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();
		wp_set_current_user( $this->watched_id );

		update_option( 'a8csp_test_watcher_large', str_repeat( 'a', 5 * Sanitizer::MAX_BYTES ) );
		$recorder->flush();
		delete_option( 'a8csp_test_watcher_large' );

		$stored = $this->get_entries( 'option.added', 'a8csp_test_watcher_large' )[0]['data']['new'];
		Assert::assertTrue( $stored['truncated'] );
		Assert::assertSame( 5 * Sanitizer::MAX_BYTES, $stored['bytes'] );
		Assert::assertSame( Sanitizer::MAX_BYTES, strlen( $stored['preview'] ) );
		Assert::assertSame( sha1( str_repeat( 'a', 5 * Sanitizer::MAX_BYTES ) ), $stored['sha1'] );
	}

	/**
	 * A large field is cut on its own: the fields sent after it are still stored, however many
	 * large ones there are.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function one_large_field_does_not_hide_the_others( IntegrationTester $i ): void {
		$stored = Sanitizer::value(
			array(
				'padding'    => str_repeat( '/', 20 * Sanitizer::MAX_BYTES ),
				'newcontent' => str_repeat( 'b', 20 * Sanitizer::MAX_BYTES ),
				'file'       => 'functions.php',
				'theme'      => 'twentytwentyfive',
				'not_a_num'  => NAN,
			)
		);

		Assert::assertSame( 'functions.php', $stored['file'] );
		Assert::assertSame( 'twentytwentyfive', $stored['theme'] );
		Assert::assertSame( 20 * Sanitizer::MAX_BYTES, $stored['newcontent']['bytes'] );
		Assert::assertSame( sha1( str_repeat( 'b', 20 * Sanitizer::MAX_BYTES ) ), $stored['newcontent']['sha1'] );
		Assert::assertLessThan( 6 * Sanitizer::MAX_BYTES, strlen( (string) wp_json_encode( $stored, JSON_PARTIAL_OUTPUT_ON_ERROR ) ), 'The whole value stays small.' );

		// Very many items in one field, as JSON or as an array, do not hide the fields after it.
		$stored = Sanitizer::value(
			array(
				'customized' => (string) wp_json_encode( array_fill( 0, 600, 'x' ) ),
				'actions'    => array_fill( 0, 600, array( 'id' => 'x' ) ),
				'widgets'    => array( 'one', 'two' ),
				'post_title' => 'A title after the large fields',
				'status'     => 'publish',
			)
		);
		Assert::assertSame( (string) wp_json_encode( array_fill( 0, 600, 'x' ) ), $stored['customized'], 'JSON with nothing to hide is stored as it was.' );
		Assert::assertArrayHasKey( '[items left out]', $stored['actions'] );
		Assert::assertSame( '[left out: too many items]', $stored['widgets'] );
		Assert::assertSame( 'A title after the large fields', $stored['post_title'] );
		Assert::assertSame( 'publish', $stored['status'] );

		$many = Sanitizer::value( array_fill( 0, 5000, 'x' ) );
		Assert::assertLessThan( 2100, count( $many ), 'A value with very many fields of its own is cut short.' );
		Assert::assertArrayHasKey( '[items left out]', $many );
	}

	/**
	 * A secret is hidden when it sits beside its name rather than under it, when it is inside
	 * text that is JSON, and when it is the key of a password reset link.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function secrets_beside_a_name_or_inside_json_are_hidden( IntegrationTester $i ): void {
		$stored = Sanitizer::value(
			array(
				'meta'       => array(
					12 => array(
						'key'   => 'stripe_api_key',
						'value' => 'made-up-key-one',
					),
					13 => array(
						'key'   => 'subtitle',
						'value' => 'A plain custom field',
					),
				),
				'customized' => '{"client_secret":"made-up-secret-two","blogname":"A site name"}',
				'reset'      => array(
					'key'   => 'made-up-reset-key',
					'login' => 'john_doe',
				),
			)
		);
		$json   = (string) wp_json_encode( $stored );

		Assert::assertStringNotContainsString( 'made-up-key-one', $json );
		Assert::assertStringNotContainsString( 'made-up-secret-two', $json );
		Assert::assertStringNotContainsString( 'made-up-reset-key', $json );
		Assert::assertSame( 'stripe_api_key', $stored['meta'][12]['key'], 'The name of the field is kept.' );
		Assert::assertSame( 'A plain custom field', $stored['meta'][13]['value'] );
		Assert::assertStringContainsString( 'A site name', $stored['customized'] );
	}

	/**
	 * The recorder writes what it collected when the request ends, without being asked to. The
	 * other tests ask it to, so this one checks the hook that does it in a real request.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function the_log_is_written_when_the_request_ends( IntegrationTester $i ): void {
		global $wp_filter;

		$before = count( $wp_filter['shutdown']->callbacks[ PHP_INT_MAX ] ?? array() );
		$this->start_recorder();
		Assert::assertSame( $before + 1, count( $wp_filter['shutdown']->callbacks[ PHP_INT_MAX ] ?? array() ) );

		wp_set_current_user( $this->watched_id );
		update_option( 'a8csp_test_watcher_option', 'one' );
		delete_option( 'a8csp_test_watcher_option' );

		// Run only the callback this recorder added, as the end of the request would.
		$callbacks = $wp_filter['shutdown']->callbacks[ PHP_INT_MAX ];
		call_user_func( end( $callbacks )['function'] );

		Assert::assertSame( array( 'option.added', 'option.deleted', 'request' ), array_column( $this->get_entries(), 'event' ) );
	}

	/**
	 * The request itself is recorded once at the end, and only if the watched user was seen.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function records_the_request_when_the_watched_user_was_seen( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();
		wp_set_current_user( $this->other_id );
		$recorder->finish();
		Assert::assertCount( 0, $this->get_entries(), 'A request by someone else leaves no trace.' );

		wp_set_current_user( $this->watched_id );
		update_option( 'a8csp_test_watcher_option', 'one' );
		delete_option( 'a8csp_test_watcher_option' );
		$recorder->finish();

		$requests = $this->get_entries( 'request' );
		Assert::assertCount( 1, $requests );
		Assert::assertSame( 2, $requests[0]['data']['events'], 'The two option changes.' );
		Assert::assertSame( $requests[0]['request_id'], $requests[0]['object_id'] );
		Assert::assertCount( 3, array_keys( array_column( $this->get_entries(), 'request_id' ), $requests[0]['request_id'], true ) );
	}

	/**
	 * Logging in, and failing to, is recorded for the watched account even though it is not the
	 * current user at that point.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function records_logins_to_the_watched_account( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();
		$watched  = get_userdata( $this->watched_id );
		$other    = get_userdata( $this->other_id );

		do_action( 'wp_login', $other->user_login, $other );
		do_action( 'wp_login_failed', $other->user_login, new WP_Error( 'incorrect_password' ) );
		do_action( 'wp_login', $watched->user_login, $watched );
		do_action( 'wp_login_failed', $watched->user_email, new WP_Error( 'incorrect_password' ) );
		$recorder->flush();

		$entries = $this->get_entries();
		Assert::assertSame( array( 'auth.login', 'auth.login_failed' ), array_column( $entries, 'event' ) );
		Assert::assertSame( 'incorrect_password', $entries[1]['data']['error'] );

		// Logging in does not make the user the current user, but the request is still theirs.
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		$recorder->finish();
		unset( $_SERVER['REMOTE_ADDR'] );
		$request = $this->get_entries( 'request' )[0]['data'];
		Assert::assertSame( '192.0.2.10', $request['ip'] );
		Assert::assertArrayNotHasKey( 'made_by_user', $request );

		do_action( 'after_password_reset', $other, 'made-up-new-password' );
		do_action( 'after_password_reset', $watched, 'made-up-new-password' );
		$recorder->flush();
		Assert::assertCount( 1, $this->get_entries( 'user.password_reset' ) );
	}

	/**
	 * Anybody can try to log in as the watched user. Such attempts are recorded up to a limit,
	 * and the request of whoever is trying is not.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function failed_logins_cannot_fill_the_log( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();
		$watched  = get_userdata( $this->watched_id );

		for ( $attempt = 0; $attempt < 30; $attempt++ ) {
			do_action( 'wp_login_failed', $watched->user_login, new WP_Error( 'incorrect_password' ) );
			$recorder->flush();
		}
		$recorder->finish();

		Assert::assertSame( array_fill( 0, 20, 'auth.login_failed' ), array_column( $this->get_entries(), 'event' ) );
	}

	/**
	 * Code that makes the watched user the current user for a moment, during a request made by
	 * somebody else, does not get that person's request recorded as the watched user's.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function a_request_by_somebody_else_is_not_recorded_as_the_watched_users( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();
		wp_set_current_user( $this->other_id );
		wp_set_current_user( $this->watched_id );
		wp_set_current_user( $this->other_id );
		$recorder->finish();
		Assert::assertCount( 0, $this->get_entries(), 'Nothing was done meanwhile, so nothing is recorded.' );

		wp_set_current_user( $this->watched_id );
		update_option( 'a8csp_test_watcher_option', 'one' );
		wp_set_current_user( $this->other_id );
		delete_option( 'a8csp_test_watcher_option' );
		$recorder->finish();

		$entries = $this->get_entries();
		Assert::assertSame( array( 'option.added', 'request' ), array_column( $entries, 'event' ) );
		Assert::assertSame( $this->other_id, $entries[1]['data']['made_by_user'] );
		Assert::assertArrayNotHasKey( 'ip', $entries[1]['data'] );
		Assert::assertArrayNotHasKey( 'body', $entries[1]['data'] );
	}

	/**
	 * A change to the module's own settings is recorded whoever makes it, and deleting the
	 * watched user stops the watching.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function changes_to_the_watcher_itself_are_recorded( IntegrationTester $i ): void {
		update_option(
			self::OPTION_NAME,
			array(
				'enabled'        => '1',
				'user_id'        => $this->watched_id,
				'retention_days' => 30,
			)
		);
		$recorder = $this->start_recorder();

		wp_set_current_user( $this->other_id );
		UserWatcher::stop_watching_deleted_user( $this->other_id );
		Assert::assertSame( $this->watched_id, UserWatcher::get_watched_user()->ID, 'Deleting another user changes nothing.' );

		UserWatcher::stop_watching_deleted_user( (string) $this->watched_id );
		$recorder->finish();

		$settings = get_option( self::OPTION_NAME );
		Assert::assertSame( '0', $settings['enabled'] );
		Assert::assertSame( 0, $settings['user_id'] );

		$entries = $this->get_entries();
		Assert::assertSame( array( 'watcher.settings_changed' ), array_column( $entries, 'event' ) );
		Assert::assertSame( (string) $this->other_id, $entries[0]['object_id'], 'The entry names who made the change.' );
		Assert::assertSame( $this->watched_id, $entries[0]['data']['old']['user_id'] );
	}

	/**
	 * The account being watched cannot switch the watching off, choose somebody else, or delete
	 * the settings. Somebody else can.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function the_watched_account_cannot_change_the_settings( IntegrationTester $i ): void {
		$settings = array(
			'enabled'        => '1',
			'user_id'        => $this->watched_id,
			'retention_days' => 30,
		);
		update_option( self::OPTION_NAME, $settings );
		$recorder = $this->start_recorder();
		$module   = new UserWatcher();

		wp_set_current_user( $this->watched_id );
		update_option( self::OPTION_NAME, array( 'enabled' => '0' ) + $settings );
		update_option( self::OPTION_NAME, array( 'retention_days' => 1 ) + $settings );
		delete_option( self::OPTION_NAME );
		Assert::assertSame( $settings, get_option( self::OPTION_NAME ) );

		$disabled = $module->set_enabled( false );
		Assert::assertInstanceOf( WP_Error::class, $disabled );
		Assert::assertSame( 'a8csp_atlantis_watched_user_cannot_change', $disabled->get_error_code() );
		Assert::assertInstanceOf( WP_Error::class, UserWatcher::set_watched_user( (string) $this->other_id ) );
		$recorder->flush();

		// Two updates, a delete, switching off and choosing somebody else: each attempt is recorded.
		$refused = array_column( array_column( $this->get_entries( 'watcher.change_refused' ), 'data' ), 'attempted' );
		Assert::assertCount( 5, $refused );
		Assert::assertSame( array( 'delete', 'disable', 'set-user' ), array_slice( $refused, 2 ) );

		// Deleted, then put back: the log reads in the order things happened.
		$events = array_column( $this->get_entries(), 'event' );
		Assert::assertLessThan( array_search( 'option.added', $events, true ), array_search( 'option.deleted', $events, true ) );

		$status = UserWatcher::get_status();
		Assert::assertTrue( $status['recording'] );
		Assert::assertArrayHasKey( 'table_rows', $status );
		Assert::assertArrayHasKey( 'table_bytes', $status );

		wp_set_current_user( $this->other_id );
		Assert::assertTrue( $module->set_enabled( false ) );
		Assert::assertSame( '0', get_option( self::OPTION_NAME )['enabled'] );
		Assert::assertFalse( UserWatcher::get_status()['recording'] );

		// The watched user may be the one deleting the account, and then the module lets go.
		update_option( self::OPTION_NAME, $settings );
		wp_set_current_user( $this->watched_id );
		UserWatcher::stop_watching_deleted_user( $this->watched_id );
		Assert::assertSame( 0, get_option( self::OPTION_NAME )['user_id'] );
	}

	/**
	 * The modules screen saves every module's settings at once. The watched account saving it
	 * with these settings as they are is not an attempt to change them, even when they were
	 * stored by WP-CLI, which leaves out the number of days.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function saving_the_settings_unchanged_is_not_refused( IntegrationTester $i ): void {
		update_option(
			self::OPTION_NAME,
			array(
				'enabled' => '1',
				'user_id' => $this->watched_id,
			)
		);
		$recorder = $this->start_recorder();

		wp_set_current_user( $this->watched_id );
		update_option(
			self::OPTION_NAME,
			SettingsScreen::sanitize_settings(
				array(
					'enabled'        => '1',
					'user_id'        => (string) $this->watched_id,
					'retention_days' => (string) UserWatcher::DEFAULT_RETENTION_DAYS,
				)
			)
		);
		$recorder->flush();

		Assert::assertCount( 0, $this->get_entries( 'watcher.change_refused' ) );
		Assert::assertSame( $this->watched_id, UserWatcher::get_watched_user()->ID );
	}

	/**
	 * The module's own hooks are in place whether it is on or off, the scheduled event deletes
	 * what is older than the settings say, and a number of days that is not a number means the
	 * default, not "forever".
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function old_entries_are_deleted_on_schedule( IntegrationTester $i ): void {
		Assert::assertNotFalse( has_action( UserWatcher::PRUNE_HOOK, array( UserWatcher::class, 'prune' ) ) );
		Assert::assertNotFalse( has_action( 'deleted_user', array( UserWatcher::class, 'stop_watching_deleted_user' ) ) );

		$row = array(
			'request_id'  => 'abc',
			'user_id'     => $this->watched_id,
			'event'       => 'request',
			'object_type' => 'request',
			'object_id'   => 'abc',
			'data'        => '{}',
		);
		LogTable::insert_rows(
			LogTable::get_table_name(),
			array(
				$row + array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ),
				$row + array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS ) ),
			)
		);

		update_option( self::OPTION_NAME, array( 'retention_days' => 0 ) );
		UserWatcher::prune();
		Assert::assertSame( 2, LogTable::query()['total'], 'Zero days keeps everything.' );

		update_option( self::OPTION_NAME, array( 'retention_days' => 30 ) );
		UserWatcher::prune();
		Assert::assertSame( 1, LogTable::query()['total'] );

		update_option( self::OPTION_NAME, array( 'retention_days' => 'abc' ) );
		Assert::assertSame( UserWatcher::DEFAULT_RETENTION_DAYS, UserWatcher::get_retention_days() );
	}

	/**
	 * A WP-CLI command line is stored without the secrets that can be recognised in it.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function command_lines_are_stored_without_secrets( IntegrationTester $i ): void {
		$stored = RequestSnapshot::describe_command(
			array(
				'--user=john_doe',
				'post',
				'create',
				'--post_title=A title',
				'--meta_input={"stripe_secret_key":"made-up-secret-one","colour":"blue"}',
				'--user_pass=made-up-secret-two',
			)
		);
		Assert::assertStringNotContainsString( 'made-up-secret', $stored );
		Assert::assertStringContainsString( '--post_title=A title', $stored );
		Assert::assertStringContainsString( 'blue', $stored );

		$stored = RequestSnapshot::describe_command( array( 'option', 'update', 'some_api_key', 'made-up-secret-three', '--autoload=no' ) );
		Assert::assertSame( 'option update some_api_key ' . Sanitizer::REDACTED . ' --autoload=no', $stored );
	}

	/**
	 * A revision repeats the content of its post, so its content is stored as a length and a
	 * hash, when it is created and when an autosave changes it.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function revision_content_is_not_stored_again( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();
		$post_id  = (int) wp_insert_post( array( 'post_title' => 'A post with a revision' ) );

		wp_set_current_user( $this->watched_id );
		$revision_id = (int) wp_insert_post(
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $post_id,
				'post_content' => 'The first draft of the content.',
			)
		);
		wp_update_post(
			array(
				'ID'           => $revision_id,
				'post_content' => 'The second draft of the content.',
			)
		);
		$recorder->flush();
		wp_delete_post( $post_id, true );

		$json = (string) wp_json_encode( $this->get_entries( '', (string) $revision_id ) );
		Assert::assertStringNotContainsString( 'draft of the content', $json );
		Assert::assertStringContainsString( sha1( 'The second draft of the content.' ), $json );
	}

	/**
	 * Text with a slash or an accented letter in it can be searched for, and deleting one value
	 * of a meta key that has several reports that value.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function stored_values_can_be_searched_for( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();
		$post_id  = (int) wp_insert_post( array( 'post_title' => 'A post with custom fields' ) );
		add_post_meta( $post_id, 'a8csp_test_watcher_meta', 'one' );
		add_post_meta( $post_id, 'a8csp_test_watcher_meta', 'café/au-lait' );

		wp_set_current_user( $this->watched_id );
		delete_post_meta( $post_id, 'a8csp_test_watcher_meta', 'café/au-lait' );
		$recorder->flush();
		wp_delete_post( $post_id, true );

		$deleted = $this->get_entries( 'meta.deleted', (string) $post_id );
		Assert::assertCount( 1, $deleted );
		Assert::assertSame( 'café/au-lait', $deleted[0]['data']['old'] );

		Assert::assertSame( 1, LogTable::query( array( 'search' => 'café/au' ) )['total'] );
		Assert::assertSame( 0, LogTable::query( array( 'search' => 'tea/with-milk' ) )['total'] );
	}

	/**
	 * Writing the log in the middle of other database work leaves `$wpdb` as that work left it.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function writing_the_log_does_not_disturb_wpdb( IntegrationTester $i ): void {
		global $wpdb;

		$recorder = $this->start_recorder();
		wp_set_current_user( $this->watched_id );
		update_option( 'a8csp_test_watcher_option', 'one' );

		$post_id   = wp_insert_post( array( 'post_title' => 'A post' ) );
		$insert_id = $wpdb->insert_id;
		$recorder->flush();

		Assert::assertGreaterThan( 0, count( $this->get_entries() ) );
		Assert::assertSame( $insert_id, $wpdb->insert_id );

		wp_delete_post( $post_id, true );
		delete_option( 'a8csp_test_watcher_option' );
	}

	/**
	 * A hook fired by other code with arguments missing or of the wrong type is skipped rather
	 * than breaking the request, and a filter keeps its value.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function badly_fired_hooks_do_not_break_the_request( IntegrationTester $i ): void {
		$recorder = $this->start_recorder();

		// Before the watched user is seen: the hooks every request carries.
		do_action( 'wp_login', 'someone' );
		do_action( 'wp_logout' );
		do_action( 'application_password_did_authenticate', 'not a user' );

		wp_set_current_user( $this->watched_id );
		do_action( 'created_term', 'not a term ID' );
		do_action( 'switch_theme', 'A theme' );
		Assert::assertSame( 'kept', apply_filters( 'wp_handle_upload', 'kept' ) );

		update_option( 'a8csp_test_watcher_option', 'still recorded' );
		delete_option( 'a8csp_test_watcher_option' );
		$recorder->flush();

		Assert::assertSame( array( 'option.added', 'option.deleted' ), array_column( $this->get_entries(), 'event' ) );
	}

	/**
	 * Core passes many IDs to its hooks as numeric strings. Deleting a comment and a term are two
	 * such cases, and both are recorded.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function deletions_core_reports_with_string_ids_are_recorded( IntegrationTester $i ): void {
		$recorder   = $this->start_recorder();
		$post_id    = (int) wp_insert_post(
			array(
				'post_title'  => 'A post to comment on',
				'post_status' => 'publish',
			)
		);
		$comment_id = (int) wp_insert_comment(
			array(
				'comment_post_ID' => $post_id,
				'comment_content' => 'A comment to delete',
			)
		);
		$term       = wp_insert_term( 'A term to delete ' . wp_generate_password( 6, false ), 'category' );
		Assert::assertIsArray( $term );

		wp_set_current_user( $this->watched_id );
		wp_delete_comment( $comment_id, true );
		wp_delete_term( (int) $term['term_id'], 'category' );
		// A string ID, as code that reads IDs from the database passes.
		wp_delete_post( (string) $post_id, true );
		$recorder->flush();

		$events = array_column( $this->get_entries(), 'object_id', 'event' );
		Assert::assertSame( (string) $comment_id, $events['comment.deleted'] ?? null );
		Assert::assertSame( (string) $term['term_id'], $events['term.deleted'] ?? null );
		Assert::assertSame( (string) $post_id, $events['post.deleted'] ?? null );
	}

	/**
	 * Old entries are deleted; newer ones are kept.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function old_entries_are_deleted( IntegrationTester $i ): void {
		$row = array(
			'request_id'  => 'abc',
			'user_id'     => $this->watched_id,
			'event'       => 'request',
			'object_type' => 'request',
			'object_id'   => 'abc',
			'data'        => '{}',
		);

		LogTable::insert_rows(
			LogTable::get_table_name(),
			array(
				$row + array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ),
				$row + array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS ) ),
			)
		);

		Assert::assertSame( 1, LogTable::delete_older_than( 30 ) );
		Assert::assertSame( 1, LogTable::query()['total'] );
		Assert::assertSame( 1, LogTable::delete_older_than( 0 ) );
		Assert::assertSame( 0, LogTable::query()['total'] );
	}

	/**
	 * The names that mark a value as a secret.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function sensitive_keys_are_recognised( IntegrationTester $i ): void {
		foreach ( array( 'user_pass', 'pwd', '_wpnonce', 'session_tokens', 'stripe_api_key', 'client_secret', 'Authorization', 'consumer-key', 'auth_key', 'secure_auth_salt', 'logged_in_key', 'logged_in_salt' ) as $key ) {
			Assert::assertTrue( Sanitizer::is_sensitive_key( $key ), $key );
		}
		foreach ( array( 'post_author', 'blogname', 'meta_key', 'siteurl' ) as $key ) {
			Assert::assertFalse( Sanitizer::is_sensitive_key( $key ), $key );
		}
	}

	/**
	 * Starts a recorder watching this test's user.
	 *
	 * @return Recorder
	 */
	private function start_recorder(): Recorder {
		wp_set_current_user( 0 );

		$recorder = new Recorder( $this->watched_id );
		$recorder->initialize();

		return $recorder;
	}

	/**
	 * Returns the log, oldest entry first, with each entry's data decoded.
	 *
	 * @param string $event     Only return this event.
	 * @param string $object_id Only return entries about this object.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_entries( string $event = '', string $object_id = '' ): array {
		$entries = array();

		foreach ( array_reverse( LogTable::query( array( 'per_page' => 1000 ) )['items'] ) as $entry ) {
			if ( ( '' !== $event && $event !== $entry['event'] ) || ( '' !== $object_id && $object_id !== $entry['object_id'] ) ) {
				continue;
			}

			$entry['data'] = json_decode( $entry['data'], true );
			$entries[]     = $entry;
		}

		return $entries;
	}
}
