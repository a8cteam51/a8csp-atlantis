<?php
/**
 * Integration tests for who may create application passwords on a managed site.
 */

declare(strict_types=1);

use A8C\SpecialProjects\Atlantis\Plugin;
use PHPUnit\Framework\Assert;
use Tests\Support\IntegrationTester;

/**
 * Application password creation tests.
 */
class ApplicationPasswordCreationTestCest {
	/**
	 * Marks the site as managed, which is where the restriction applies.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function _before( IntegrationTester $i ): void { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
		update_option( 'a8csp_atlantis_managed_site', '1' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
	}

	/**
	 * Clears the managed flag and the current user.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function _after( IntegrationTester $i ): void { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		delete_option( 'a8csp_atlantis_managed_site' );
		wp_set_current_user( 0 );
	}

	/**
	 * The REST route behind the profile screen refuses everyone below administrator.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function only_administrators_can_create_one_over_rest( IntegrationTester $i ): void {
		foreach ( array( 'subscriber', 'contributor', 'author', 'editor' ) as $role ) {
			$user_id = $this->create_user( $role );

			Assert::assertSame( 403, $this->create_over_rest( $user_id, $user_id )->get_status(), "A user with the $role role is refused." );
			Assert::assertCount( 0, WP_Application_Passwords::get_user_application_passwords( $user_id ) );
		}

		$admin_id = $this->create_user( 'administrator' );
		$user_id  = $this->create_user( 'editor' );

		Assert::assertSame( 201, $this->create_over_rest( $admin_id, $admin_id )->get_status() );
		Assert::assertSame( 201, $this->create_over_rest( $admin_id, $user_id )->get_status(), 'An administrator can create one for someone else.' );
	}

	/**
	 * The Authorize Application screen creates one without checking the capability, so it is closed.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function only_administrators_can_open_the_authorize_screen( IntegrationTester $i ): void {
		Assert::assertNotFalse( has_action( 'load-authorize-application.php', array( Plugin::get_instance(), 'block_authorize_application_screen' ) ) );

		wp_set_current_user( $this->create_user( 'subscriber' ) );
		Assert::assertTrue( $this->is_authorize_screen_blocked() );

		wp_set_current_user( $this->create_user( 'administrator' ) );
		Assert::assertFalse( $this->is_authorize_screen_blocked() );
	}

	/**
	 * A password created before the restriction keeps signing its owner in, and can be revoked.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function existing_passwords_keep_working( IntegrationTester $i ): void {
		$user_id            = $this->create_user( 'subscriber' );
		list( $pass, $row ) = WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => 'Existing' ) );

		add_filter( 'application_password_is_api_request', '__return_true' );
		$signed_in = wp_authenticate_application_password( null, get_userdata( $user_id )->user_login, $pass );
		remove_filter( 'application_password_is_api_request', '__return_true' );

		Assert::assertInstanceOf( WP_User::class, $signed_in );
		Assert::assertSame( $user_id, $signed_in->ID );

		wp_set_current_user( $user_id );
		Assert::assertTrue( current_user_can( 'list_app_passwords', $user_id ) );
		Assert::assertSame( 200, rest_do_request( new WP_REST_Request( 'DELETE', "/wp/v2/users/$user_id/application-passwords/{$row['uuid']}" ) )->get_status() );
	}

	/**
	 * A site the team does not manage keeps WordPress's own behaviour.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function an_unmanaged_site_is_not_restricted( IntegrationTester $i ): void {
		update_option( 'a8csp_atlantis_managed_site', '0' );
		$user_id = $this->create_user( 'subscriber' );

		Assert::assertSame( 201, $this->create_over_rest( $user_id, $user_id )->get_status() );
		Assert::assertFalse( $this->is_authorize_screen_blocked() );
	}

	/**
	 * Creates a user with the given role.
	 *
	 * @param string $role The role.
	 *
	 * @return int
	 */
	private function create_user( string $role ): int {
		$login   = uniqid( "app-pass-$role-" );
		$user_id = wp_insert_user(
			array(
				'user_login' => $login,
				'user_email' => "$login@example.com",
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		Assert::assertIsInt( $user_id );

		return $user_id;
	}

	/**
	 * Asks the REST API to create an application password.
	 *
	 * @param int $actor_id The user making the request.
	 * @param int $user_id  The user the password is for.
	 *
	 * @return WP_REST_Response
	 */
	private function create_over_rest( int $actor_id, int $user_id ): WP_REST_Response {
		wp_set_current_user( $actor_id );
		$request = new WP_REST_Request( 'POST', "/wp/v2/users/$user_id/application-passwords" );
		$request->set_param( 'name', uniqid( 'App ' ) );

		return rest_do_request( $request );
	}

	/**
	 * Tells whether the current user is turned away from the Authorize Application screen.
	 *
	 * @return bool
	 */
	private function is_authorize_screen_blocked(): bool {
		$handler = static fn() => static function (): void {
			throw new RuntimeException( 'blocked' );
		};

		add_filter( 'wp_die_handler', $handler );
		try {
			Plugin::get_instance()->block_authorize_application_screen();
			return false;
		} catch ( RuntimeException $e ) {
			return 'blocked' === $e->getMessage();
		} finally {
			remove_filter( 'wp_die_handler', $handler );
		}
	}
}
