<?php
/**
 * The sc_wpun_update_check_failed action (#616).
 *
 * @package wp-updates-notifier
 */

use WPUN\Update_Check_Watcher;

/**
 * Tells a listener when WordPress could not get fresh update data.
 */
class Test_Update_Check_Failed extends WPUN_Test_Case {

	/**
	 * What the action was given, one entry per call.
	 *
	 * @var array
	 */
	private $fired = array();

	/**
	 * Listen to the action and start from settings that look at everything.
	 */
	public function set_up() {
		parent::set_up();

		$this->fired = array();
		add_action(
			'sc_wpun_update_check_failed',
			function ( $failed ) {
				$this->fired[] = $failed;
			}
		);
		$this->save_settings();
		sc_wpun()->network_context()->delete_option( 'sc_wpun_state' );
		$this->set_updates();
		reset_phpmailer_instance();

		// Core reports a failed lookup as a warning, which is not what these tests are about.
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_set_error_handler -- Test only.
			static function ( $level, $message ) {
				return E_USER_WARNING === $level && 1 === preg_match( '/^wp_(version_check|update_plugins|update_themes)\(\)/', $message );
			}
		);
	}

	/**
	 * Give the error handler back.
	 */
	public function tear_down() {
		restore_error_handler();
		parent::tear_down();
	}

	/**
	 * The HTTP fakes answer in the shape of the transport: the HTTP API reports each answer on http_api_debug.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request args.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function handle_http( $pre, $args, $url ) {
		$response = parent::handle_http( $pre, $args, $url );
		do_action( 'http_api_debug', $response, 'response', 'WP_Http_Curl', $args, $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, what the transport fires.
		return $response;
	}

	/**
	 * Make core, plugins and themes ask WordPress.org again.
	 */
	private function expire_all() {
		delete_site_transient( 'update_core' );
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
	}

	/**
	 * A valid answer body.
	 *
	 * @return string
	 */
	private function ok_body() {
		return wp_json_encode(
			array(
				'offers'       => array(),
				'translations' => array(),
				'plugins'      => array(),
				'themes'       => array(),
				'no_update'    => array(),
			)
		);
	}

	/**
	 * Fake a good answer for every update request.
	 */
	private function fake_all_ok() {
		foreach ( array( 'core/version-check', 'plugins/update-check', 'themes/update-check' ) as $path ) {
			$this->fake_http( $path, $this->fake_response( 200, $this->ok_body() ) );
		}
	}

	/**
	 * A core transport error is reported with its code.
	 */
	public function test_core_error() {
		$this->expire_all();
		$this->fake_http( 'core/version-check', new WP_Error( 'http_request_failed', 'cURL error 28: timed out at https://secret.example' ) );
		$this->fake_http( 'plugins/update-check', $this->fake_response( 200, $this->ok_body() ) );
		$this->fake_http( 'themes/update-check', $this->fake_response( 200, $this->ok_body() ) );

		sc_wpun()->update_checker()->run_check( 'manual' );

		$this->assertSame( array( array( 'core' => 'http_request_failed' ) ), $this->fired );
	}

	/**
	 * A status other than 200 and a body that is not JSON are told apart.
	 */
	public function test_status_and_invalid_body() {
		$this->expire_all();
		$this->fake_http( 'core/version-check', $this->fake_response( 500, 'oops' ) );
		$this->fake_http( 'plugins/update-check', $this->fake_response( 200, '<html>not json</html>' ) );
		$this->fake_http( 'themes/update-check', $this->fake_response( 200, 'null' ) );

		sc_wpun()->update_checker()->run_check( 'manual' );

		$this->assertSame(
			array(
				array(
					'core'    => 'http_500',
					'plugins' => 'invalid_response',
					'themes'  => 'invalid_response',
				),
			),
			$this->fired
		);
	}

	/**
	 * Plugins and themes failures are found, and the keys come in a fixed order.
	 */
	public function test_plugins_and_themes_failures_in_order() {
		$this->expire_all();
		$this->fake_http( 'themes/update-check', new WP_Error( 'Odd Code!', 'x' ) );
		$this->fake_http( 'plugins/update-check', $this->fake_response( 503, '' ) );
		$this->fake_http( 'core/version-check', new WP_Error( '', 'no code' ) );

		sc_wpun()->update_checker()->run_check( 'manual' );

		$this->assertCount( 1, $this->fired );
		$this->assertSame( array( 'core', 'plugins', 'themes' ), array_keys( $this->fired[0] ) );
		$this->assertSame( 'http_request_failed', $this->fired[0]['core'] );
		$this->assertSame( 'http_503', $this->fired[0]['plugins'] );
		$this->assertSame( 'oddcode', $this->fired[0]['themes'] );
	}

	/**
	 * Core tries plain HTTP after an HTTPS error: the last answer counts.
	 */
	public function test_retry_over_http_that_works_is_no_failure() {
		$this->expire_all();
		$this->fake_http( 'https://api.wordpress.org/core/version-check', new WP_Error( 'http_request_failed', 'ssl' ) );
		$this->fake_http( 'http://api.wordpress.org/core/version-check', $this->fake_response( 200, $this->ok_body() ) );
		$this->fake_http( 'plugins/update-check', $this->fake_response( 200, $this->ok_body() ) );
		$this->fake_http( 'themes/update-check', $this->fake_response( 200, $this->ok_body() ) );

		sc_wpun()->update_checker()->run_check( 'manual' );

		$this->assertSame( array(), $this->fired );
		$this->assertNotEmpty( $this->requests_to( 'http://api.wordpress.org/core/version-check' ), 'The retry was made.' );
	}

	/**
	 * A failure after a success is a failure.
	 */
	public function test_failure_after_success_counts() {
		$watcher = new Update_Check_Watcher();
		$watcher->start();
		$watcher->record( $this->fake_response( 200, $this->ok_body() ), 'response', 'X', array(), 'https://api.wordpress.org/core/version-check/1.7/' );
		$watcher->record( new WP_Error( 'timeout', 'x' ), 'response', 'X', array(), 'http://api.wordpress.org/core/version-check/1.7/' );

		$this->assertSame( array( 'core' => 'timeout' ), $watcher->stop() );
	}

	/**
	 * Good answers and no request at all fire nothing.
	 */
	public function test_success_and_no_request_fire_nothing() {
		$this->expire_all();
		$this->fake_all_ok();
		sc_wpun()->update_checker()->run_check( 'manual' );
		$this->assertSame( array(), $this->fired, 'Good answers.' );

		$this->reset_http();
		$this->set_updates();
		sc_wpun()->update_checker()->run_check( 'manual' );
		$this->assertSame( array(), $this->fired, 'Fresh data, no request.' );
	}

	/**
	 * A failing request that is not an update check is ignored.
	 */
	public function test_unrelated_requests_are_ignored() {
		$this->fake_http( 'api.wordpress.org/plugins/info', new WP_Error( 'http_request_failed', 'x' ) );
		add_action(
			'wp_version_check',
			static function () {
				wp_remote_get( 'https://api.wordpress.org/plugins/info/1.2/' );
				wp_remote_get( 'https://example.org/?next=/core/version-check/' );
			}
		);
		$this->fake_http( 'example.org', new WP_Error( 'http_request_failed', 'x' ) );

		sc_wpun()->update_checker()->run_check( 'manual' );

		$this->assertSame( array(), $this->fired );
	}

	/**
	 * A mirror counts: any host and scheme.
	 */
	public function test_mirror_host_counts() {
		$watcher = new Update_Check_Watcher();
		$watcher->start();
		$watcher->record( $this->fake_response( 502, '' ), 'response', 'X', array(), 'http://mirror.example.net/wp/plugins/update-check/1.1/' );
		$watcher->record( new WP_Error( 'x', 'y' ), 'request', 'X', array(), 'https://api.wordpress.org/themes/update-check/1.1/' );

		$this->assertSame( array( 'plugins' => 'http_502' ), $watcher->stop() );
	}

	/**
	 * A URL without a path is not an update request.
	 */
	public function test_url_without_path_is_ignored() {
		$watcher = new Update_Check_Watcher();
		$watcher->start();
		$watcher->record( new WP_Error( 'http_request_failed', 'x' ), 'response', 'X', array(), 'https://api.wordpress.org' );

		$this->assertSame( array(), $watcher->stop() );
	}

	/**
	 * A dry run fires nothing.
	 */
	public function test_dry_run_does_not_fire() {
		$this->expire_all();
		$this->fake_http( 'core/version-check', new WP_Error( 'http_request_failed', 'x' ) );
		$this->fake_http( 'plugins/update-check', $this->fake_response( 200, $this->ok_body() ) );
		$this->fake_http( 'themes/update-check', $this->fake_response( 200, $this->ok_body() ) );

		sc_wpun()->update_checker()->run_check( 'cli', true );

		$this->assertSame( array(), $this->fired );
		$this->assertFalse( has_action( 'http_api_debug' ), 'The listener is gone after a dry run.' );
	}

	/**
	 * The listener is removed when the check ends, and a request outside a check is not recorded.
	 */
	public function test_listener_is_removed_after_the_check() {
		$this->fake_all_ok();
		$this->expire_all();
		sc_wpun()->update_checker()->run_check( 'manual' );
		$this->assertFalse( has_action( 'http_api_debug' ) );

		$this->reset_http();
		$this->fake_http( 'core/version-check', new WP_Error( 'http_request_failed', 'x' ) );
		wp_remote_get( 'https://api.wordpress.org/core/version-check/1.7/' );
		$this->assertSame( array(), $this->fired );
	}

	/**
	 * The listener is removed when the check throws.
	 */
	public function test_listener_is_removed_when_the_check_throws() {
		add_action(
			'wp_version_check',
			static function () {
				throw new RuntimeException( 'boom' );
			}
		);

		try {
			sc_wpun()->update_checker()->run_check( 'manual' );
			$this->fail( 'The exception was swallowed.' );
		} catch ( RuntimeException $e ) {
			$this->assertFalse( has_action( 'http_api_debug' ) );
		}
	}

	/**
	 * A URL without a path is ignored quietly: PHP is not given null to search in.
	 */
	public function test_url_without_path_raises_no_deprecation() {
		$watcher = new Update_Check_Watcher();
		$watcher->start();
		$this->run_failing_on_deprecation(
			static function () use ( $watcher ) {
				$watcher->record( new WP_Error( 'http_request_failed', 'x' ), 'response', 'X', array(), 'https://api.wordpress.org' );
			}
		);

		$this->assertSame( array(), $watcher->stop() );
	}

	/**
	 * An address with two of the paths is one request: the first part found is the answer.
	 */
	public function test_an_address_is_one_part_only() {
		$watcher = new Update_Check_Watcher();
		$watcher->start();
		$watcher->record( new WP_Error( 'timeout', 'x' ), 'response', 'X', array(), 'https://mirror.example.net/core/version-check/plugins/update-check/' );

		$this->assertSame( array( 'core' => 'timeout' ), $watcher->stop() );
	}

	/**
	 * Only an answer for an update request counts, and only a string address is one.
	 */
	public function test_something_other_than_a_response_or_an_address_is_ignored() {
		$watcher = new Update_Check_Watcher();
		$watcher->start();
		$watcher->record( new WP_Error( 'x', 'y' ), 'request', 'X', array(), 'https://api.wordpress.org/core/version-check/1.7/' );
		$watcher->record( new WP_Error( 'x', 'y' ), 'response', 'X', array(), null );
		$watcher->record( new WP_Error( 'x', 'y' ), 'response', 'X', array(), array( 'https://api.wordpress.org/core/version-check/1.7/' ) );

		$this->assertSame( array(), $watcher->stop() );
	}

	/**
	 * A status as text is a status, a missing one is 0, and a body with stray bytes around the JSON is read.
	 */
	public function test_status_as_text_a_missing_status_and_a_padded_body() {
		$watcher = new Update_Check_Watcher();
		$watcher->start();
		$watcher->record(
			array(
				'response' => array( 'code' => '200' ),
				'body'     => '{}',
			),
			'response',
			'X',
			array(),
			'https://api.wordpress.org/core/version-check/1.7/'
		);
		$watcher->record( array(), 'response', 'X', array(), 'https://api.wordpress.org/plugins/update-check/1.1/' );
		$watcher->record(
			array(
				'response' => array( 'code' => 200 ),
				'body'     => "{}\0",
			),
			'response',
			'X',
			array(),
			'https://api.wordpress.org/themes/update-check/1.1/'
		);

		$this->assertSame( array( 'plugins' => 'http_0' ), $watcher->stop() );
	}
}
