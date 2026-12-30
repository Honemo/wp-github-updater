<?php
declare(strict_types=1);

namespace honemo\updater\Tests;

use honemo\updater\Updater;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Test case for Updater class
 *
 * @package honemo\updater\Tests
 */
class UpdaterTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Setup which runs before each test.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// Mock WordPress functions.
		Functions\when( 'plugin_basename' )->alias(
			function ( $file ) {
				return basename( dirname( $file ) ) . '/' . basename( $file );
			}
		);
		Functions\when( 'plugin_dir_path' )->justReturn( '/path/to/plugin/' );
		Functions\when( 'is_plugin_active' )->justReturn( false );
		Functions\when( 'activate_plugin' )->justReturn( null );
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	/**
	 * Teardown which runs after each test.
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Builds a fake GitHub "releases" API response with one zip asset attached.
	 *
	 * @param array<string, mixed> $overrides Fields to override on the release.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function release_fixture( array $overrides = [] ): array {
		$release = array_merge(
			[
				'tag_name'     => 'v1.0.0',
				'body'         => 'Release notes',
				'published_at' => '2026-01-01',
				'assets'       => [
					[
						'name' => 'plugin-source.tar.gz',
						'url'  => 'https://api.github.com/repos/test/repo/releases/assets/1',
					],
					[
						'name' => 'test-repo.zip',
						'url'  => 'https://api.github.com/repos/test/repo/releases/assets/2',
					],
				],
			],
			$overrides
		);

		return [ $release ];
	}

	/**
	 * Test constructor sets properties correctly.
	 */
	public function test_constructor_sets_properties(): void {
		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo',
			'test-token'
		);

		$reflection = new ReflectionClass( $updater );

		$file_property = $reflection->getProperty( 'file' );
		$file_property->setAccessible( true );
		$this->assertSame( '/path/to/plugin.php', $file_property->getValue( $updater ) );

		$username_property = $reflection->getProperty( 'github_username' );
		$username_property->setAccessible( true );
		$this->assertSame( 'testuser', $username_property->getValue( $updater ) );

		$repo_property = $reflection->getProperty( 'github_repository' );
		$repo_property->setAccessible( true );
		$this->assertSame( 'test-repo', $repo_property->getValue( $updater ) );
	}

	/**
	 * Test constructor parses various URL formats.
	 */
	public function test_constructor_parses_various_url_formats(): void {
		// Test standard HTTPS URL.
		$updater1          = new Updater(
			'/path/to/plugin.php',
			'https://github.com/user1/repo1'
		);
		$reflection        = new ReflectionClass( $updater1 );
		$username_property = $reflection->getProperty( 'github_username' );
		$username_property->setAccessible( true );
		$this->assertSame( 'user1', $username_property->getValue( $updater1 ) );

		// Test URL with .git extension.
		$updater2      = new Updater(
			'/path/to/plugin.php',
			'https://github.com/user2/repo2.git'
		);
		$repo_property = $reflection->getProperty( 'github_repository' );
		$repo_property->setAccessible( true );
		$this->assertSame( 'repo2', $repo_property->getValue( $updater2 ) );

		// Test URL with trailing slash.
		$updater3 = new Updater(
			'/path/to/plugin.php',
			'https://github.com/user3/repo3/'
		);
		$this->assertSame( 'user3', $username_property->getValue( $updater3 ) );
		$this->assertSame( 'repo3', $repo_property->getValue( $updater3 ) );

		// Test URL without https://.
		$updater4 = new Updater(
			'/path/to/plugin.php',
			'github.com/user4/repo4'
		);
		$this->assertSame( 'user4', $username_property->getValue( $updater4 ) );
		$this->assertSame( 'repo4', $repo_property->getValue( $updater4 ) );
	}

	/**
	 * Test constructor throws exception for invalid URL.
	 */
	public function test_constructor_throws_exception_for_invalid_url(): void {
		$this->expectException( \InvalidArgumentException::class );

		new Updater(
			'/path/to/plugin.php',
			'https://gitlab.com/user/repo'
		);
	}

	/**
	 * Test get_secure_token uses passed token first.
	 */
	public function test_get_secure_token_uses_passed_token(): void {
		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo',
			'passed-token'
		);

		$reflection     = new ReflectionClass( $updater );
		$token_property = $reflection->getProperty( 'github_token' );
		$token_property->setAccessible( true );

		$this->assertSame( 'passed-token', $token_property->getValue( $updater ) );
	}

	/**
	 * Test get_secure_token uses constant when no token passed.
	 */
	public function test_get_secure_token_uses_constant(): void {
		define( 'GITHUB_UPDATER_TOKEN', 'constant-token' );

		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		$reflection     = new ReflectionClass( $updater );
		$token_property = $reflection->getProperty( 'github_token' );
		$token_property->setAccessible( true );

		$this->assertSame( 'constant-token', $token_property->getValue( $updater ) );
	}

	/**
	 * Test get_secure_token uses WordPress option when no other source.
	 */
	public function test_get_secure_token_uses_wordpress_option(): void {
		// Reset constant if defined in previous test.
		if ( defined( 'GITHUB_UPDATER_TOKEN' ) ) {
			$this->markTestSkipped( 'Cannot undefine constant in same process' );
		}

		Functions\expect( 'get_option' )
			->once()
			->with( 'github_updater_token', '' )
			->andReturn( 'option-token' );

		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		$reflection     = new ReflectionClass( $updater );
		$token_property = $reflection->getProperty( 'github_token' );
		$token_property->setAccessible( true );

		$this->assertSame( 'option-token', $token_property->getValue( $updater ) );
	}

	/**
	 * Test init adds WordPress filters.
	 */
	public function test_init_adds_filters(): void {
		// Reset the add_filter mock for this test.
		Monkey\tearDown();
		Monkey\setUp();

		// Mock WordPress functions needed by constructor.
		Functions\when( 'plugin_basename' )->alias(
			function ( $file ) {
				return basename( dirname( $file ) ) . '/' . basename( $file );
			}
		);
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );

		$hooks = [];
		Functions\when( 'add_filter' )->alias(
			function ( $hook ) use ( &$hooks ) {
				$hooks[] = $hook;
				return true;
			}
		);

		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		$updater->init();

		$this->assertSame(
			[
				'pre_set_site_transient_update_plugins',
				'upgrader_pre_download',
				'plugins_api',
				'upgrader_post_install',
			],
			$hooks
		);
	}

	/**
	 * Test normalize_version removes "v" prefix.
	 */
	public function test_normalize_version_removes_v_prefix(): void {
		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		$reflection = new ReflectionClass( $updater );
		$method     = $reflection->getMethod( 'normalize_version' );
		$method->setAccessible( true );

		$this->assertSame( '1.0.0', $method->invoke( $updater, 'v1.0.0' ) );
		$this->assertSame( '2.3.4', $method->invoke( $updater, 'V2.3.4' ) );
		$this->assertSame( '1.0.0', $method->invoke( $updater, '1.0.0' ) );
		$this->assertSame( '10.20.30', $method->invoke( $updater, 'v10.20.30' ) );
	}

	/**
	 * Test modify_transient returns early if checked property missing.
	 */
	public function test_modify_transient_returns_early_without_checked_property(): void {
		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		$transient = (object) [];
		$result    = $updater->modify_transient( $transient );

		$this->assertSame( $transient, $result );
		$this->assertObjectNotHasProperty( 'response', $result );
	}

	/**
	 * Test modify_transient does not add response when no update available.
	 */
	public function test_modify_transient_no_update_available(): void {
		Functions\expect( 'wp_remote_get' )
			->once()
			->andReturn( [ 'body' => json_encode( $this->release_fixture( [ 'tag_name' => 'v1.0.0' ] ) ) ] );

		Functions\expect( 'wp_remote_retrieve_body' )
			->once()
			->andReturnUsing(
				function ( $response ) {
					return $response['body'];
				}
			);

		Functions\expect( 'is_wp_error' )
			->once()
			->andReturn( false );

		Functions\expect( 'get_plugin_data' )
			->once()
			->andReturn(
				[
					'Name'        => 'Test Plugin',
					'PluginURI'   => 'https://example.com',
					'Version'     => '1.0.0',
					'Description' => 'Test plugin description',
				]
			);

		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		$transient = (object) [
			'checked' => [
				'to/plugin.php' => '1.0.0',
			],
		];

		$result = $updater->modify_transient( $transient );

		$this->assertObjectNotHasProperty( 'response', $result );
	}

	/**
	 * Test modify_transient adds response when update available, using the zip asset's URL.
	 */
	public function test_modify_transient_adds_update_when_available(): void {
		Functions\expect( 'wp_remote_get' )
			->once()
			->andReturn( [ 'body' => json_encode( $this->release_fixture( [ 'tag_name' => 'v2.0.0' ] ) ) ] );

		Functions\expect( 'wp_remote_retrieve_body' )
			->once()
			->andReturnUsing(
				function ( $response ) {
					return $response['body'];
				}
			);

		Functions\expect( 'is_wp_error' )
			->once()
			->andReturn( false );

		Functions\expect( 'get_plugin_data' )
			->once()
			->andReturn(
				[
					'Name'        => 'Test Plugin',
					'PluginURI'   => 'https://example.com',
					'Version'     => '1.0.0',
					'Description' => 'Test plugin description',
				]
			);

		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		$transient = (object) [
			'checked' => [
				'to/plugin.php' => '1.0.0',
			],
		];

		$result = $updater->modify_transient( $transient );

		$this->assertObjectHasProperty( 'response', $result );
		$this->assertIsArray( $result->response );
		$this->assertArrayHasKey( 'to/plugin.php', $result->response );
		$this->assertSame( '2.0.0', $result->response['to/plugin.php']->new_version );
		$this->assertSame(
			'https://api.github.com/repos/test/repo/releases/assets/2',
			$result->response['to/plugin.php']->package
		);
	}

	/**
	 * Test modify_transient does not offer an update when the release has no zip asset.
	 */
	public function test_modify_transient_ignores_release_without_zip_asset(): void {
		Functions\expect( 'wp_remote_get' )
			->once()
			->andReturn(
				[
					'body' => json_encode(
						[
							[
								'tag_name' => 'v2.0.0',
								'assets'   => [],
							],
						]
					),
				]
			);

		Functions\expect( 'wp_remote_retrieve_body' )
			->once()
			->andReturnUsing(
				function ( $response ) {
					return $response['body'];
				}
			);

		Functions\expect( 'is_wp_error' )
			->once()
			->andReturn( false );

		Functions\expect( 'get_plugin_data' )
			->once()
			->andReturn( [ 'Name' => 'Test Plugin' ] );

		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		$transient = (object) [
			'checked' => [
				'to/plugin.php' => '1.0.0',
			],
		];

		$result = $updater->modify_transient( $transient );

		$this->assertObjectNotHasProperty( 'response', $result );
	}

	/**
	 * Test plugin_popup returns false for wrong action.
	 */
	public function test_plugin_popup_returns_false_for_wrong_action(): void {
		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		$args   = (object) [ 'slug' => 'test-plugin' ];
		$result = $updater->plugin_popup( false, 'plugin_install', $args );

		$this->assertFalse( $result );
	}

	/**
	 * Test plugin_popup returns plugin information with the zip asset as the download link.
	 */
	public function test_plugin_popup_returns_plugin_information(): void {
		Functions\expect( 'wp_remote_get' )
			->once()
			->andReturn( [ 'body' => json_encode( $this->release_fixture( [ 'tag_name' => 'v1.5.0' ] ) ) ] );

		Functions\expect( 'wp_remote_retrieve_body' )
			->once()
			->andReturnUsing(
				function ( $response ) {
					return $response['body'];
				}
			);

		Functions\expect( 'is_wp_error' )
			->once()
			->andReturn( false );

		Functions\expect( 'get_plugin_data' )
			->once()
			->andReturn(
				[
					'Name'        => 'Test Plugin',
					'PluginURI'   => 'https://example.com',
					'Version'     => '1.0.0',
					'Description' => 'Test plugin description',
					'Author'      => 'Test Author',
					'AuthorURI'   => 'https://author.com',
					'AuthorName'  => 'Test Author',
					'RequiresWP'  => '6.0',
					'TestedUpTo'  => '6.4',
				]
			);

		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		// Basename will be 'to/plugin.php', first part is 'to'.
		$args   = (object) [ 'slug' => 'to' ];
		$result = $updater->plugin_popup( false, 'plugin_information', $args );

		$this->assertIsObject( $result );
		$this->assertSame( 'Test Plugin', $result->name );
		$this->assertSame( '1.5.0', $result->version );
		$this->assertSame( 'Test plugin description', $result->short_description );
		$this->assertSame( 'https://api.github.com/repos/test/repo/releases/assets/2', $result->download_link );
	}

	/**
	 * Test download_package ignores packages it is not responsible for.
	 */
	public function test_download_package_ignores_other_packages(): void {
		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo',
			'test-token'
		);

		$result = $updater->download_package( false, 'https://example.com/some-other-plugin.zip', (object) [] );

		$this->assertFalse( $result );
	}

	/**
	 * Test download_package authenticates the API request, follows the redirect
	 * without the token, and writes the asset to a temporary file.
	 */
	public function test_download_package_downloads_asset_without_forwarding_token_on_redirect(): void {
		$asset_url    = 'https://api.github.com/repos/test/repo/releases/assets/2';
		$redirect_url = 'https://objects.githubusercontent.com/signed/path?X-Amz-Signature=abc';
		$body         = 'PK...zip-bytes...';

		$calls = [];

		Functions\expect( 'wp_remote_get' )
			->twice()
			->andReturnUsing(
				function ( $url, $args ) use ( &$calls, $asset_url, $redirect_url, $body ) {
					$calls[] = [
						'url'     => $url,
						'headers' => $args['headers'] ?? [],
					];

					if ( $url === $asset_url ) {
						return [
							'response' => [ 'code' => 302 ],
							'headers'  => [ 'location' => $redirect_url ],
							'body'     => '',
						];
					}

					return [
						'response' => [ 'code' => 200 ],
						'headers'  => [],
						'body'     => $body,
					];
				}
			);

		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			function ( $response ) {
				return $response['response']['code'];
			}
		);
		Functions\when( 'wp_remote_retrieve_header' )->alias(
			function ( $response, $header ) {
				return $response['headers'][ $header ] ?? '';
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			function ( $response ) {
				return $response['body'];
			}
		);

		$tmp_path = tempnam( sys_get_temp_dir(), 'ghu_test_' );
		Functions\when( 'wp_tempnam' )->justReturn( $tmp_path );

		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo',
			'test-token'
		);

		// Make the updater aware of the asset URL, as fetch_github_repos() would.
		$reflection = new ReflectionClass( $updater );
		$property   = $reflection->getProperty( 'asset_download_url' );
		$property->setAccessible( true );
		$property->setValue( $updater, $asset_url );

		$result = $updater->download_package( false, $asset_url, (object) [] );

		$this->assertSame( $tmp_path, $result );
		$this->assertSame( $body, file_get_contents( $tmp_path ) );

		// First call (to the GitHub API) carries the auth header and asks for the raw asset.
		$this->assertSame( $asset_url, $calls[0]['url'] );
		$this->assertSame( 'token test-token', $calls[0]['headers']['Authorization'] );
		$this->assertSame( 'application/octet-stream', $calls[0]['headers']['Accept'] );

		// Second call (the redirected storage host) never receives the token.
		$this->assertSame( $redirect_url, $calls[1]['url'] );
		$this->assertArrayNotHasKey( 'Authorization', $calls[1]['headers'] );

		unlink( $tmp_path );
	}

	/**
	 * Test download_package returns a WP_Error when the final download fails.
	 */
	public function test_download_package_returns_error_on_failed_status(): void {
		$asset_url = 'https://api.github.com/repos/test/repo/releases/assets/2';

		Functions\expect( 'wp_remote_get' )
			->once()
			->andReturn(
				[
					'response' => [ 'code' => 404 ],
					'headers'  => [],
					'body'     => '',
				]
			);

		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			function ( $response ) {
				return $response['response']['code'];
			}
		);

		$updater = new Updater(
			'/path/to/plugin.php',
			'https://github.com/testuser/test-repo'
		);

		$reflection = new ReflectionClass( $updater );
		$property   = $reflection->getProperty( 'asset_download_url' );
		$property->setAccessible( true );
		$property->setValue( $updater, $asset_url );

		$result = $updater->download_package( false, $asset_url, (object) [] );

		$this->assertInstanceOf( \WP_Error::class, $result );
	}
}
