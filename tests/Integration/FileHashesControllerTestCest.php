<?php
/**
 * Integration tests for the File Hashes REST controller.
 */

declare(strict_types=1);

use A8C\SpecialProjects\Atlantis\REST\File_Hashes_Controller;
use PHPUnit\Framework\Assert;
use Tests\Support\IntegrationTester;

/**
 * File Hashes REST controller integration tests.
 *
 * The expected hashes come from `git hash-object`, so the route is checked against git itself.
 */
class FileHashesControllerTestCest {
	/**
	 * The fixture folder, relative to wp-content.
	 *
	 * @var string
	 */
	private const FIXTURE = 'atlantis-file-hashes-test';

	/**
	 * Builds a small fixture tree under wp-content.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function _before( IntegrationTester $i ): void { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
		$this->remove_fixture();

		$root = WP_CONTENT_DIR . '/' . self::FIXTURE;
		mkdir( $root . '/sub', 0777, true );
		file_put_contents( $root . '/hello.txt', "hello\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $root . '/empty.txt', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $root . '/sub/nested.php', "<?php\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		symlink( 'hello.txt', $root . '/link' );
	}

	/**
	 * Removes the fixture tree and the current user.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function _after( IntegrationTester $i ): void { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
		$this->remove_fixture();
		wp_set_current_user( 0 );
	}

	/**
	 * Only an admin gets an answer, asked through the REST server so the route's own wiring is what refuses.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function only_an_admin_is_answered( IntegrationTester $i ): void {
		$subscriber = wp_insert_user(
			array(
				'user_login' => 'file-hashes-subscriber',
				'user_pass'  => wp_generate_password(),
				'role'       => 'subscriber',
			)
		);
		Assert::assertIsInt( $subscriber );

		$statuses = array();
		foreach ( array( 0, $subscriber, 1 ) as $user_id ) {
			wp_set_current_user( $user_id );
			$statuses[] = rest_do_request( $this->make_request( array( self::FIXTURE ) ) )->get_status();
		}
		wp_delete_user( $subscriber );

		Assert::assertSame( array( 401, 403, 200 ), $statuses );
	}

	/**
	 * A request that names no paths, or too many, is refused by the route's schema.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function a_request_must_name_a_sane_number_of_paths( IntegrationTester $i ): void {
		wp_set_current_user( 1 );

		Assert::assertSame( 400, rest_do_request( new WP_REST_Request( 'POST', '/a8csp-atlantis/v1/file-hashes' ) )->get_status() );
		Assert::assertSame( 400, rest_do_request( $this->make_request( array() ) )->get_status() );
		Assert::assertSame( 400, rest_do_request( $this->make_request( array_fill( 0, 1001, self::FIXTURE ) ) )->get_status() );
	}

	/**
	 * A folder yields the git blob hash of every file under it, a symlink hashed by its target.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function folder_hashes_match_git( IntegrationTester $i ): void {
		$data = $this->request( array( self::FIXTURE ) );

		Assert::assertSame(
			array(
				self::FIXTURE . '/empty.txt'      => 'e69de29bb2d1d6434b8b29ae775ad8c2e48c5391',
				self::FIXTURE . '/hello.txt'      => 'ce013625030ba8dba906f756967f9e9ca394464a',
				self::FIXTURE . '/link'           => 'a5162f80d4a6782b7cb2a0a197f834e683cb9eb1',
				self::FIXTURE . '/sub/nested.php' => 'b3d9bbc7f3711e882119cd6b3af051245d859d04',
			),
			$data['files']
		);
		Assert::assertSame( array(), $data['unreadable'] );
	}

	/**
	 * A single file can be asked for, and a path that does not exist adds nothing.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function single_file_and_missing_path( IntegrationTester $i ): void {
		$data = $this->request( array( self::FIXTURE . '/sub/nested.php', self::FIXTURE . '/no-such-folder' ) );

		Assert::assertSame( array( self::FIXTURE . '/sub/nested.php' => 'b3d9bbc7f3711e882119cd6b3af051245d859d04' ), $data['files'] );
	}

	/**
	 * A symlinked folder is hashed as a link however it is reached, and never entered. A path below one is
	 * unreadable, and does not cost the request its other paths.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function symlinked_folder_is_not_followed( IntegrationTester $i ): void {
		$link = self::FIXTURE . '/outside';
		symlink( ABSPATH, WP_CONTENT_DIR . '/' . $link );

		$walked = $this->request( array( self::FIXTURE ) );
		Assert::assertCount( 5, $walked['files'] );
		Assert::assertArrayHasKey( $link, $walked['files'] );

		$asked = $this->request( array( $link ) );
		Assert::assertSame( array( $link => $walked['files'][ $link ] ), $asked['files'] );

		$below = $this->request( array( $link . '/wp-load.php', self::FIXTURE . '/hello.txt' ) );
		Assert::assertSame( array( self::FIXTURE . '/hello.txt' ), array_keys( $below['files'] ) );
		Assert::assertSame( array( $link . '/wp-load.php' ), $below['unreadable'] );
	}

	/**
	 * A symlinked folder that became a real one is read from the disk, not from where PHP remembers it led.
	 * The shell makes the swap, because PHP's own functions would clear that memory.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function a_replaced_symlink_is_read_afresh( IntegrationTester $i ): void {
		$root = WP_CONTENT_DIR . '/' . self::FIXTURE;
		symlink( 'sub', $root . '/swapped' );
		Assert::assertSame( "<?php\n", file_get_contents( $root . '/swapped/nested.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		exec( sprintf( 'cd %s && rm swapped && mkdir swapped && echo edited > swapped/nested.php', escapeshellarg( $root ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec

		$path = self::FIXTURE . '/swapped/nested.php';
		Assert::assertSame( array( $path => sha1( "blob 7\0edited\n" ) ), $this->request( array( $path ) )['files'] );
	}

	/**
	 * A locked folder or file is named itself, its readable siblings are still hashed, and a path asked for
	 * below the folder is unreadable rather than missing.
	 *
	 * @param IntegrationTester    $i        Tester instance.
	 * @param \Codeception\Scenario $scenario The running scenario.
	 *
	 * @return void
	 */
	public function a_locked_folder_hides_only_itself( IntegrationTester $i, \Codeception\Scenario $scenario ): void {
		$locked = WP_CONTENT_DIR . '/' . self::FIXTURE . '/sub';
		chmod( $locked, 0000 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		clearstatcache();
		if ( is_readable( $locked ) ) {
			chmod( $locked, 0777 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			$scenario->skip( 'The user running the tests can read every folder.' );
		}

		chmod( WP_CONTENT_DIR . '/' . self::FIXTURE . '/hello.txt', 0000 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		$walked = $this->request( array( self::FIXTURE ) );
		$below  = $this->request( array( self::FIXTURE . '/sub/nested.php' ) );
		chmod( $locked, 0777 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		Assert::assertCount( 2, $walked['files'] );
		Assert::assertEqualsCanonicalizing( array( self::FIXTURE . '/hello.txt', self::FIXTURE . '/sub' ), $walked['unreadable'] );
		Assert::assertSame( array( self::FIXTURE . '/sub/nested.php' ), $below['unreadable'] );
	}

	/**
	 * A pipe is unreadable, not waited on.
	 *
	 * @param IntegrationTester     $i        Tester instance.
	 * @param \Codeception\Scenario $scenario The running scenario.
	 *
	 * @return void
	 */
	public function a_pipe_is_not_read( IntegrationTester $i, \Codeception\Scenario $scenario ): void {
		if ( ! function_exists( 'posix_mkfifo' ) ) {
			$scenario->skip( 'The posix extension is missing.' );
		}
		posix_mkfifo( WP_CONTENT_DIR . '/' . self::FIXTURE . '/pipe', 0600 );

		$data = $this->request( array( self::FIXTURE ) );

		Assert::assertCount( 4, $data['files'] );
		Assert::assertSame( array( self::FIXTURE . '/pipe' ), $data['unreadable'] );
	}

	/**
	 * With nothing found, `files` is still a JSON object.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function files_is_always_an_object( IntegrationTester $i ): void {
		$response = ( new File_Hashes_Controller() )->create_item( $this->make_request( array( self::FIXTURE . '/no-such-folder' ) ) );

		Assert::assertInstanceOf( WP_REST_Response::class, $response );
		Assert::assertSame( '{"files":{},"unreadable":[]}', wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Paths that could reach outside wp-content, name all of it, or reach into uploads are refused.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function paths_outside_wp_content_are_refused( IntegrationTester $i ): void {
		foreach ( array( '../wp-config.php', '/etc/passwd', self::FIXTURE . '/../../wp-config.php', '', '/', '.', './' . self::FIXTURE, self::FIXTURE . '/./sub', self::FIXTURE . '//sub', self::FIXTURE . "\0", 'uploads', 'uploads/2026', 'Uploads/2026' ) as $path ) {
			$result = ( new File_Hashes_Controller() )->create_item( $this->make_request( array( $path ) ) );

			Assert::assertInstanceOf( WP_Error::class, $result, "The path \"$path\" must be refused." );
			Assert::assertSame( 'a8csp_atlantis_invalid_path', $result->get_error_code() );
		}
	}

	/**
	 * A request holding more files, or more bytes, than the limit is refused rather than cut short, and
	 * overlapping paths do not count twice. The fixture is six entries, itself and `sub` among them, and
	 * twelve bytes.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function too_many_files_are_refused( IntegrationTester $i ): void {
		$few_files = new class() extends File_Hashes_Controller {
			protected const MAX_FILES = 5;
		};
		$few_bytes = new class() extends File_Hashes_Controller {
			protected const MAX_BYTES = 11;
		};
		foreach ( array( $few_files, $few_bytes ) as $controller ) {
			$result = $controller->create_item( $this->make_request( array( self::FIXTURE ) ) );
			Assert::assertInstanceOf( WP_Error::class, $result );
			Assert::assertSame( 'a8csp_atlantis_too_many_files', $result->get_error_code() );
		}

		// A flat folder is refused however much of it was listed before the limit stopped the listing.
		$flat = new class() extends File_Hashes_Controller {
			protected const MAX_FILES = 2;
		};
		Assert::assertInstanceOf( WP_Error::class, $flat->create_item( $this->make_request( array( self::FIXTURE ) ) ) );

		$enough = new class() extends File_Hashes_Controller {
			protected const MAX_FILES = 6;
			protected const MAX_BYTES = 12;
		};
		foreach ( array( array( self::FIXTURE, self::FIXTURE . '/', self::FIXTURE . '/sub' ), array( self::FIXTURE . '/sub', self::FIXTURE ) ) as $paths ) {
			$result = $enough->create_item( $this->make_request( $paths ) );
			Assert::assertInstanceOf( WP_REST_Response::class, $result );
			Assert::assertCount( 4, (array) $result->get_data()['files'] );
		}

		// Whichever child the earlier paths left out must still be found, whatever order the folder lists them in.
		$children = \array_diff( (array) \scandir( WP_CONTENT_DIR . '/' . self::FIXTURE ), array( '.', '..' ) );
		foreach ( $children as $left_out ) {
			$paths   = \array_map( static fn( string $child ): string => self::FIXTURE . '/' . $child, \array_values( \array_diff( $children, array( $left_out ) ) ) );
			$paths[] = self::FIXTURE;
			$result  = $enough->create_item( $this->make_request( $paths ) );
			Assert::assertInstanceOf( WP_REST_Response::class, $result );
			Assert::assertCount( 4, (array) $result->get_data()['files'], "`$left_out` was asked for only through its folder." );
		}
	}

	/**
	 * An excluded file or folder is left out without a word, however it is written, and the rest is still
	 * hashed. One that does not exist changes nothing, and neither does excluding what was asked for by name.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function excluded_paths_are_left_out( IntegrationTester $i ): void {
		$data = $this->request( array( self::FIXTURE ), array( self::FIXTURE . '/sub/', self::FIXTURE . '/link', self::FIXTURE . '/no-such-folder' ) );

		Assert::assertSame( array( self::FIXTURE . '/empty.txt', self::FIXTURE . '/hello.txt' ), array_keys( $data['files'] ) );
		Assert::assertSame( array(), $data['unreadable'] );

		foreach ( array( '/sub', '/sub/nested.php' ) as $named ) {
			$data = $this->request( array( self::FIXTURE . $named ), array( self::FIXTURE . '/sub' ) );
			Assert::assertSame( array( self::FIXTURE . '/sub/nested.php' ), array_keys( $data['files'] ) );
		}
	}

	/**
	 * Neither an excluded folder nor what it holds counts towards the limit, so one huge folder does not cost
	 * the request everything beside it, and a long list of exclusions costs nothing. The fixture is six
	 * entries, two of them `sub` and the file in it.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function an_excluded_folder_is_not_counted( IntegrationTester $i ): void {
		$few_files = new class() extends File_Hashes_Controller {
			protected const MAX_FILES = 4;
		};
		$exclude   = array( self::FIXTURE . '/sub', self::FIXTURE . '/no-such-folder', 'themes/another-theme' );

		Assert::assertInstanceOf( WP_Error::class, $few_files->create_item( $this->make_request( array( self::FIXTURE ) ) ) );
		Assert::assertInstanceOf( WP_REST_Response::class, $few_files->create_item( $this->make_request( array( self::FIXTURE ), $exclude ) ) );
	}

	/**
	 * A folder too big to list whole is still refused when some of what it holds is excluded, whatever order
	 * its names come in. The fixture holds four names, so without any two of them it is still one over.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function a_list_cut_short_is_refused_whatever_is_excluded( IntegrationTester $i ): void {
		$two_files = new class() extends File_Hashes_Controller {
			protected const MAX_FILES = 2;
		};
		$children  = array( '/empty.txt', '/hello.txt', '/link', '/sub' );

		foreach ( $children as $first ) {
			foreach ( array_diff( $children, array( $first ) ) as $second ) {
				$result = $two_files->create_item( $this->make_request( array( self::FIXTURE ), array( self::FIXTURE . $first, self::FIXTURE . $second ) ) );
				Assert::assertInstanceOf( WP_Error::class, $result, "Excluding `$first` and `$second` must not hide the rest." );
			}
		}
	}

	/**
	 * An excluded path is held to the same rules as a requested one, so a mistyped one is not ignored, and
	 * the route's schema limits how many there may be.
	 *
	 * @param IntegrationTester $i Tester instance.
	 *
	 * @return void
	 */
	public function excluded_paths_are_checked( IntegrationTester $i ): void {
		wp_set_current_user( 1 );

		$result = ( new File_Hashes_Controller() )->create_item( $this->make_request( array( self::FIXTURE ), array( self::FIXTURE . '/../sub' ) ) );
		Assert::assertInstanceOf( WP_Error::class, $result );
		Assert::assertSame( 'a8csp_atlantis_invalid_path', $result->get_error_code() );

		Assert::assertSame( 200, rest_do_request( $this->make_request( array( self::FIXTURE ), array( self::FIXTURE . '/sub' ) ) )->get_status() );
		Assert::assertSame( 400, rest_do_request( $this->make_request( array( self::FIXTURE ), array_fill( 0, 1001, self::FIXTURE . '/sub' ) ) )->get_status() );
	}

	/**
	 * Runs the route's callback and returns its payload.
	 *
	 * @param string[] $paths   The paths to hash.
	 * @param string[] $exclude The paths to leave out.
	 *
	 * @return array{files: array<string, string>, unreadable: string[]}
	 */
	private function request( array $paths, array $exclude = array() ): array {
		$response = ( new File_Hashes_Controller() )->create_item( $this->make_request( $paths, $exclude ) );
		Assert::assertInstanceOf( WP_REST_Response::class, $response );

		$data          = $response->get_data();
		$data['files'] = (array) $data['files'];

		return $data;
	}

	/**
	 * Builds a request for the given paths.
	 *
	 * @param string[] $paths   The paths to hash.
	 * @param string[] $exclude The paths to leave out; none leaves the parameter out altogether.
	 *
	 * @return WP_REST_Request
	 */
	private function make_request( array $paths, array $exclude = array() ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/a8csp-atlantis/v1/file-hashes' );
		$request->set_param( 'paths', $paths );
		if ( array() !== $exclude ) {
			$request->set_param( 'exclude', $exclude );
		}

		return $request;
	}

	/**
	 * Deletes the fixture tree, symlinks included, without following them.
	 *
	 * @return void
	 */
	private function remove_fixture(): void {
		$root = WP_CONTENT_DIR . '/' . self::FIXTURE;
		if ( ! is_dir( $root ) ) {
			return;
		}

		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			/** @var SplFileInfo $item */
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
