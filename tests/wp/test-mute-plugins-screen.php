<?php
/**
 * Muting from the Plugins screen (#82): row actions, the update notice, row meta, bulk actions and handlers.
 *
 * @package wp-updates-notifier
 */

use WPUN\Admin\Plugins_Screen_Mutes;

// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's hook names have dashes.

/**
 * The links are added while the Plugins screen loads, and their handlers check the security token and the capability.
 */
class Test_Mute_Plugins_Screen extends WPUN_Test_Case {

	/**
	 * Tests the plugin as one site's, so on a multisite it is not network-activated.
	 *
	 * @var bool
	 */
	protected $network_activated = false;

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private static $admin_id;

	/**
	 * An editor.
	 *
	 * @var int
	 */
	private static $editor_id;

	/**
	 * Create the users.
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$admin_id  = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$editor_id = $factory->user->create( array( 'role' => 'editor' ) );
	}

	/**
	 * Status code of the last wp_die() call, if any.
	 *
	 * @var int|null
	 */
	private $died_with = null;

	/**
	 * Where the last redirect went.
	 *
	 * @var string|null
	 */
	private $redirected_to = null;

	/**
	 * An administrator, nothing muted, an update waiting for hello.php.
	 */
	public function set_up() {
		parent::set_up();

		sc_wpun()->network_context()->delete_option( 'sc_wpun_muted' );
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '2.0.0' ) ) );
		wp_set_current_user( self::$admin_id );
		set_current_screen( 'plugins' );
		sc_wpun()->notices()->take();

		add_filter(
			'wp_die_handler',
			function () {
				return function ( $message, $title, $args ) {
					$this->died_with = (int) ( $args['response'] ?? 0 );
					throw new WPDieException( 'wp_die' );
				};
			}
		);
		add_filter(
			'wp_redirect',
			function ( $location ) {
				$this->redirected_to = (string) $location;
				throw new RuntimeException( 'wpun-redirect' );
			}
		);
	}

	/**
	 * Forget the request.
	 */
	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['HTTP_REFERER'] );
		set_current_screen( 'front' );

		parent::tear_down();
	}

	/**
	 * Load the Plugins screen hooks, as `load-plugins.php` does.
	 */
	private function load_screen() {
		sc_wpun()->plugins_screen_mutes()->load();
	}

	/**
	 * The plugin row action links, as the list table builds them.
	 *
	 * @param string $file Plugin file.
	 * @return array
	 */
	private function action_links( $file = 'hello.php' ) {
		return apply_filters( 'plugin_action_links', array( 'activate' => '<a href="#">Activate</a>' ), $file, array( 'Name' => 'Hello Dolly' ), 'all' );
	}

	/**
	 * The row meta, as the list table builds it.
	 *
	 * @param string $file Plugin file.
	 * @return array
	 */
	private function row_meta( $file = 'hello.php' ) {
		return apply_filters( 'plugin_row_meta', array( 'By Someone' ), $file, array( 'Name' => 'Hello Dolly' ), 'all' );
	}

	/**
	 * What core prints in the update notice of a plugin.
	 *
	 * @param string $file Plugin file.
	 * @return string
	 */
	private function update_message( $file = 'hello.php' ) {
		ob_start();
		do_action( "in_plugin_update_message-{$file}", array(), (object) array() );

		return ob_get_clean();
	}

	/**
	 * A request to a handler, with a link made for the current user.
	 *
	 * @param string $action  Admin-post action.
	 * @param array  $fields  Query fields; `_wpnonce` is added unless given.
	 * @param string $token   Token action, or null for the one the link would have.
	 * @return string `died`, `redirected` or `returned`.
	 * @throws RuntimeException Any exception the handler throws other than the redirect.
	 */
	private function click( $action, array $fields = array(), $token = null ) {
		$fields = array_merge(
			array(
				'action' => $action,
				'type'   => 'plugin',
				'key'    => 'hello.php',
			),
			$fields
		);
		if ( ! isset( $fields['_wpnonce'] ) ) {
			$fields['_wpnonce'] = wp_create_nonce( $token ?? ( $action . '|plugin|' . $fields['key'] . ( isset( $fields['version'] ) ? '|' . $fields['version'] : ( isset( $fields['seconds'] ) ? '|' . $fields['seconds'] : '' ) ) ) );
		}
		$_GET     = $fields;
		$_REQUEST = $fields;

		$this->died_with     = null;
		$this->redirected_to = null;
		ob_start();
		try {
			do_action( 'admin_post_' . $action );
		} catch ( WPDieException $e ) {
			return 'died';
		} catch ( RuntimeException $e ) {
			if ( 'wpun-redirect' !== $e->getMessage() ) {
				throw $e;
			}

			return 'redirected';
		} finally {
			ob_end_clean();
		}

		return 'returned';
	}

	/**
	 * Register the admin hooks, which the handlers hang on.
	 */
	private function register_hooks() {
		sc_wpun()->register_admin_hooks();
	}

	/**
	 * Take the notice of the current user.
	 *
	 * @return array|null
	 */
	private function notice() {
		return sc_wpun()->notices()->take();
	}

	/**
	 * The screen's hooks are not there until the Plugins screen loads.
	 */
	public function test_nothing_is_hooked_before_the_screen_loads() {
		$this->assertFalse( has_filter( 'plugin_action_links' ) );
		$this->assertFalse( has_filter( 'bulk_actions-plugins' ) );
		$this->assertFalse( has_action( 'in_plugin_update_message-hello.php' ) );

		$this->register_hooks();
		$this->assertFalse( has_filter( 'plugin_action_links' ), 'Registering the admin hooks adds no generic link filter.' );

		do_action( 'load-plugins.php' );
		$this->assertNotFalse( has_filter( 'plugin_action_links' ) );
		$this->assertNotFalse( has_filter( 'bulk_actions-plugins' ) );
		$this->assertNotFalse( has_action( 'in_plugin_update_message-hello.php' ) );
	}

	/**
	 * The row action mutes; it becomes Unmute when the plugin is muted.
	 */
	public function test_the_row_action_mutes_and_unmutes() {
		$this->load_screen();

		$links = $this->action_links();
		$this->assertArrayHasKey( 'activate', $links );
		$this->assertStringContainsString( 'Mute update notifications', $links['sc_wpun_mute'] );
		$this->assertStringContainsString( 'aria-label="Mute update notifications for Hello Dolly"', $links['sc_wpun_mute'] );
		$this->assertStringContainsString( 'admin-post.php?action=sc_wpun_mute&#038;type=plugin&#038;key=hello.php&#038;_wpnonce=', $links['sc_wpun_mute'] );
		$this->assertArrayNotHasKey( 'sc_wpun_unmute', $links );

		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$links = $this->action_links();
		$this->assertArrayNotHasKey( 'sc_wpun_mute', $links );
		$this->assertStringContainsString( 'Unmute update notifications', $links['sc_wpun_unmute'] );
		$this->assertStringContainsString( 'Update notifications muted', implode( ' ', $this->row_meta() ) );
	}

	/**
	 * The must-use and drop-in lists get nothing.
	 */
	public function test_must_use_plugins_get_no_links() {
		$this->load_screen();

		$this->assertSame(
			array( 'x' => 'y' ),
			apply_filters( 'plugin_action_links', array( 'x' => 'y' ), 'a.php', array(), 'mustuse' )
		);
		$this->assertSame( array( 'x' ), apply_filters( 'plugin_row_meta', array( 'x' ), 'a.php', array(), 'dropins' ) );
	}

	/**
	 * A mute set in code has a note and no link to remove it.
	 */
	public function test_a_code_mute_has_a_note_and_no_unmute_link() {
		add_filter(
			'sc_wpun_mutes',
			static function ( $mutes ) {
				$mutes[] = new WPUN\Mute(
					array(
						'type' => 'plugin',
						'key'  => 'hello.php',
					)
				);
				return $mutes;
			}
		);
		$this->load_screen();

		$links = $this->action_links();
		$this->assertArrayNotHasKey( 'sc_wpun_mute', $links );
		$this->assertArrayNotHasKey( 'sc_wpun_unmute', $links );
		$this->assertStringContainsString( 'set in code', implode( ' ', $this->row_meta() ) );
	}

	/**
	 * Without the capability there are no links, no bulk actions and no skip link.
	 */
	public function test_nothing_is_shown_without_the_capability() {
		wp_set_current_user( self::$editor_id );
		$this->load_screen();

		$this->assertSame( array( 'activate' ), array_keys( $this->action_links() ) );
		$this->assertSame( array( 'By Someone' ), $this->row_meta() );
		$this->assertSame( array(), apply_filters( 'bulk_actions-plugins', array() ) );
		$this->assertSame( '', $this->update_message() );
	}

	/**
	 * The capability filter grants the links to users who can update plugins, and takes them from administrators.
	 */
	public function test_the_capability_filter_decides_who_sees_the_links() {
		$editor_with_cap = static function ( $allcaps ) {
			$allcaps['edit_theme_options'] = true;
			return $allcaps;
		};
		add_filter( 'sc_wpun_mute_capability', static fn() => 'edit_theme_options' );
		add_filter( 'user_has_cap', $editor_with_cap );

		wp_set_current_user( self::$editor_id );
		$this->load_screen();
		$this->assertArrayHasKey( 'sc_wpun_mute', $this->action_links(), 'A user with the filtered capability sees the link.' );
		$this->assertArrayHasKey( 'sc_wpun_bulk_mute', apply_filters( 'bulk_actions-plugins', array() ) );
		remove_filter( 'user_has_cap', $editor_with_cap );

		// The administrator holds manage_options but not the filtered capability.
		add_filter(
			'user_has_cap',
			static function ( $allcaps ) {
				$allcaps['edit_theme_options'] = false;
				return $allcaps;
			}
		);
		wp_set_current_user( self::$admin_id );
		remove_all_filters( 'plugin_action_links' );
		$this->load_screen();
		$this->assertArrayNotHasKey( 'sc_wpun_mute', $this->action_links() );
	}

	/**
	 * A non-string capability falls back to the default.
	 */
	public function test_a_junk_capability_falls_back_to_the_default() {
		add_filter( 'sc_wpun_mute_capability', '__return_empty_string' );
		$this->assertSame( WPUN\Admin\Settings_Page::capability(), WPUN\Admin\Mute_Actions::capability() );
		add_filter( 'sc_wpun_mute_capability', '__return_false', 11 );
		$this->assertSame( WPUN\Admin\Settings_Page::capability(), WPUN\Admin\Mute_Actions::capability() );
	}

	/**
	 * The skip link is in the update notice, only while an update is waiting.
	 */
	public function test_the_update_notice_offers_to_skip_the_waiting_version() {
		// A site administrator of a network cannot update plugins; a super admin can.
		if ( is_multisite() ) {
			grant_super_admin( self::$admin_id );
		}
		$this->assertTrue( current_user_can( 'update_plugins' ) );
		$this->load_screen();

		$html = $this->update_message();
		$this->assertStringContainsString( 'Don&#039;t notify me about version 2.0.0', $html );
		$this->assertStringContainsString( 'action=sc_wpun_skip&#038;type=plugin&#038;key=hello.php&#038;version=2.0.0&#038;_wpnonce=', $html );
		$this->assertStringNotContainsString( '<p', $html, 'Core prints it inside a paragraph.' );
		$this->assertStringNotContainsString( 'Don&#039;t notify', implode( ' ', $this->row_meta() ), 'The notice has it; the row meta does not.' );

		// No update waiting: no hook for the plugin at all.
		$this->set_updates();
		remove_all_actions( 'in_plugin_update_message-hello.php' );
		$this->load_screen();
		$this->assertFalse( has_action( 'in_plugin_update_message-hello.php' ) );
	}

	/**
	 * Loading the screen reads the plugin update data once, however many updates wait.
	 */
	public function test_loading_the_screen_reads_the_update_data_once() {
		$this->set_updates(
			null,
			array(
				'hello.php'       => array( 'new_version' => '2.0.0' ),
				'other/other.php' => array( 'new_version' => '3' ),
			)
		);
		$reads = 0;
		add_filter(
			'site_transient_update_plugins',
			static function ( $value ) use ( &$reads ) {
				++$reads;
				return $value;
			}
		);

		$this->load_screen();

		$this->assertSame( 1, $reads );
		$this->assertNotFalse( has_action( 'in_plugin_update_message-other/other.php' ) );
	}

	/**
	 * The skip link encodes its values, so a version with a + (build metadata) still works.
	 */
	public function test_the_skip_link_works_for_a_version_with_a_plus() {
		if ( is_multisite() ) {
			grant_super_admin( self::$admin_id );
		}
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '2.1.0+build5' ) ) );
		$this->load_screen();
		$this->register_hooks();

		$this->assertSame( 1, preg_match( '/href="([^"]+)"/', $this->update_message(), $match ) );
		parse_str( (string) wp_parse_url( html_entity_decode( $match[1] ), PHP_URL_QUERY ), $fields );
		$this->assertSame( '2.1.0+build5', $fields['version'] );

		$this->assertSame( 'redirected', $this->click( 'sc_wpun_skip', $fields ) );
		$this->assertSame( '2.1.0+build5', sc_wpun_mutes()->get( 'plugin', 'hello.php' )->get_until() );
	}

	/**
	 * Once skipped, the notice says so and offers the undo; muted for good, it says nothing.
	 */
	public function test_the_update_notice_after_skipping() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0.0' );
		$this->load_screen();

		$html = $this->update_message();
		$this->assertStringContainsString( 'Notifications for version 2.0.0 are skipped.', $html );
		$this->assertStringContainsString( 'action=sc_wpun_unmute', $html );
		$this->assertStringNotContainsString( 'Don&#039;t notify', $html );

		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$this->assertSame( '', $this->update_message() );
	}

	/**
	 * Core hides its update notice from users who cannot update plugins (and with DISALLOW_FILE_MODS); the link moves to the row meta.
	 */
	public function test_without_update_plugins_the_skip_link_is_in_the_row_meta() {
		add_filter(
			'user_has_cap',
			static function ( $allcaps ) {
				$allcaps['update_plugins'] = false;
				return $allcaps;
			}
		);
		$this->assertFalse( current_user_can( 'update_plugins' ) );
		$this->load_screen();

		$meta = implode( ' ', $this->row_meta() );
		$this->assertStringContainsString( 'Don&#039;t notify me about version 2.0.0', $meta );
		$this->assertStringContainsString( 'action=sc_wpun_skip', $meta );

		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0.0' );
		$meta = implode( ' ', $this->row_meta() );
		$this->assertStringContainsString( 'Notifications for version 2.0.0 are skipped', $meta );
		$this->assertStringContainsString( 'action=sc_wpun_unmute', $meta );
		$this->assertStringNotContainsString( 'Don&#039;t notify', $meta );
	}

	/**
	 * The network Plugins screen is left alone.
	 */
	public function test_the_network_plugins_screen_is_left_alone() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		set_current_screen( 'plugins-network' );
		grant_super_admin( self::$admin_id );
		$this->assertTrue( is_network_admin() );
		$this->load_screen();

		$this->assertFalse( has_filter( 'plugin_action_links' ) );
		$this->assertFalse( has_filter( 'handle_bulk_actions-plugins' ) );
	}

	/**
	 * The mute link mutes, says so, and returns to the page it came from.
	 */
	public function test_the_mute_handler_mutes_and_goes_back() {
		$this->register_hooks();
		$_SERVER['HTTP_REFERER'] = admin_url( 'plugins.php?plugin_status=active' );
		$fired                   = array();
		add_action(
			'sc_wpun_item_muted',
			static function ( $mute, $source ) use ( &$fired ) {
				$fired[] = array( $mute->get_key(), $source );
			},
			10,
			2
		);

		$this->assertSame( 'redirected', $this->click( 'sc_wpun_mute' ) );
		$this->assertSame( admin_url( 'plugins.php?plugin_status=active' ), $this->redirected_to );
		$this->assertTrue( sc_wpun_mutes()->get( 'plugin', 'hello.php' )->is_always() );
		$this->assertSame( array( array( 'hello.php', 'plugins_screen' ) ), $fired, 'Fired once.' );
		$notice = $this->notice();
		$this->assertTrue( $notice['success'] );
		$this->assertSame( 'Update notifications for Hello Dolly are muted.', $notice['message'] );
	}

	/**
	 * The skip link stores the version waiting and the unmute link removes it, each firing its action once.
	 */
	public function test_the_skip_and_unmute_handlers() {
		$this->register_hooks();
		$unmuted = array();
		add_action(
			'sc_wpun_item_unmuted',
			static function ( $mute, $source ) use ( &$unmuted ) {
				$unmuted[] = $source;
			},
			10,
			2
		);

		$this->assertSame( 'redirected', $this->click( 'sc_wpun_skip', array( 'version' => '2.0.0' ) ) );
		$this->assertSame( '2.0.0', sc_wpun_mutes()->get( 'plugin', 'hello.php' )->get_until() );
		$this->assertSame( 'Update notifications for Hello Dolly version 2.0.0 are skipped.', $this->notice()['message'] );

		$this->assertSame( 'redirected', $this->click( 'sc_wpun_unmute' ) );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
		$this->assertSame( array( 'plugins_screen' ), $unmuted );
		$this->assertSame( 'Update notifications for Hello Dolly are on again.', $this->notice()['message'] );
	}

	/**
	 * A foreign referrer is not followed.
	 */
	public function test_the_redirect_only_goes_to_a_safe_referrer() {
		$this->register_hooks();

		$_SERVER['HTTP_REFERER'] = 'https://evil.example.com/plugins.php';
		$this->click( 'sc_wpun_mute' );
		$this->assertSame( admin_url( 'plugins.php' ), $this->redirected_to );

		unset( $_SERVER['HTTP_REFERER'] );
		$this->click( 'sc_wpun_unmute' );
		$this->assertSame( admin_url( 'plugins.php' ), $this->redirected_to );
	}

	/**
	 * A bad or missing token, a token for another action, plugin or version, and a missing capability give a 403 and change nothing.
	 */
	public function test_refused_requests_change_nothing() {
		$this->register_hooks();

		$cases = array(
			'bad token'              => array( 'sc_wpun_mute', array( '_wpnonce' => 'abcdef1234' ) ),
			'wrong action token'     => array( 'sc_wpun_mute', array(), 'sc_wpun_unmute|plugin|hello.php' ),
			'wrong plugin token'     => array( 'sc_wpun_mute', array(), 'sc_wpun_mute_plugin_other.php' ),
			'wrong version token'    => array( 'sc_wpun_skip', array( 'version' => '2.0.0' ), 'sc_wpun_skip|plugin|hello.php|1.0.0' ),
			'skip without a version' => array( 'sc_wpun_skip', array(), 'sc_wpun_skip|plugin|hello.php' ),
			'type is not a plugin'   => array( 'sc_wpun_mute', array( 'type' => 'theme' ) ),
		);
		foreach ( $cases as $name => $case ) {
			$this->assertSame( 'died', $this->click( $case[0], $case[1], $case[2] ?? null ), $name );
			$this->assertSame( 403, $this->died_with, $name );
			$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ), "$name wrote the option." );
		}

		// No token at all.
		$_GET = array(
			'action' => 'sc_wpun_mute',
			'type'   => 'plugin',
			'key'    => 'hello.php',
		);
		$this->assertFalse( sc_wpun()->plugins_screen_mutes()->process_mute() );

		// A valid token of a user without the capability.
		wp_set_current_user( self::$editor_id );
		$this->assertSame( 'died', $this->click( 'sc_wpun_mute' ) );
		$this->assertSame( 403, $this->died_with );
		$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ) );
	}

	/**
	 * The capability filter grants the handlers to a user and revokes them from an administrator.
	 */
	public function test_the_capability_filter_decides_who_may_use_the_handlers() {
		$this->register_hooks();
		add_filter( 'sc_wpun_mute_capability', static fn() => 'edit_theme_options' );
		add_filter(
			'user_has_cap',
			static function ( $allcaps ) {
				$allcaps['edit_theme_options'] = ( get_current_user_id() === self::$editor_id );
				return $allcaps;
			}
		);

		$this->assertSame( 'died', $this->click( 'sc_wpun_mute' ), 'The administrator no longer may.' );
		$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ) );

		wp_set_current_user( self::$editor_id );
		$this->assertSame( 'redirected', $this->click( 'sc_wpun_mute' ), 'The editor now may.' );
		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
	}

	/**
	 * An unknown plugin is rejected with a notice, and nothing is stored.
	 */
	public function test_an_unknown_plugin_is_rejected() {
		$this->register_hooks();

		$this->assertSame( 'redirected', $this->click( 'sc_wpun_mute', array( 'key' => 'gone/gone.php' ) ) );
		$notice = $this->notice();
		$this->assertFalse( $notice['success'] );
		$this->assertSame( 'That plugin or theme is not installed.', $notice['message'] );
		$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ) );
	}

	/**
	 * Skipping needs an update to be waiting, and the version in the link to still be the one offered.
	 */
	public function test_skip_is_rejected_without_an_update_or_for_a_stale_version() {
		$this->register_hooks();

		$this->assertSame( 'redirected', $this->click( 'sc_wpun_skip', array( 'version' => '1.0.0' ) ) );
		$notice = $this->notice();
		$this->assertFalse( $notice['success'] );
		$this->assertStringContainsString( 'Reload the page', $notice['message'], 'A newer version arrived since the page loaded.' );
		$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ) );

		$this->set_updates();
		$this->assertSame( 'redirected', $this->click( 'sc_wpun_skip', array( 'version' => '2.0.0' ) ) );
		$notice = $this->notice();
		$this->assertFalse( $notice['success'] );
		$this->assertStringContainsString( 'No update is waiting for Hello Dolly', $notice['message'] );
		$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ) );
	}

	/**
	 * A refusal by sc_wpun_pre_mute or sc_wpun_pre_unmute shows its message.
	 */
	public function test_a_policy_refusal_reaches_the_notice() {
		$this->register_hooks();
		add_filter( 'sc_wpun_pre_mute', static fn() => new WP_Error( 'policy', 'Security updates must be reported.' ) );

		$this->click( 'sc_wpun_mute' );
		$notice = $this->notice();
		$this->assertFalse( $notice['success'] );
		$this->assertSame( 'Security updates must be reported.', $notice['message'] );

		remove_all_filters( 'sc_wpun_pre_mute' );
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		add_filter( 'sc_wpun_pre_unmute', static fn() => new WP_Error( 'policy', 'Ask the maintainer.' ) );
		$this->click( 'sc_wpun_unmute' );
		$this->assertSame( 'Ask the maintainer.', $this->notice()['message'] );
		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
	}

	/**
	 * A mute set in code cannot be removed from the link.
	 */
	public function test_a_code_mute_cannot_be_unmuted_by_the_link() {
		$this->register_hooks();
		add_filter(
			'sc_wpun_mutes',
			static function ( $mutes ) {
				$mutes[] = new WPUN\Mute(
					array(
						'type' => 'plugin',
						'key'  => 'hello.php',
					)
				);
				return $mutes;
			}
		);

		$this->click( 'sc_wpun_unmute' );
		$notice = $this->notice();
		$this->assertFalse( $notice['success'] );
		$this->assertStringContainsString( 'set in code', $notice['message'] );
	}

	/**
	 * The bulk actions are offered, and mute or unmute the selection with a summary.
	 */
	public function test_bulk_actions() {
		$this->load_screen();
		$actions = apply_filters( 'bulk_actions-plugins', array( 'activate-selected' => 'Activate' ) );
		$this->assertSame( 'Mute update notifications', $actions['sc_wpun_bulk_mute'] );
		$this->assertSame( 'Unmute update notifications', $actions['sc_wpun_bulk_unmute'] );

		$fired = array();
		add_action(
			'sc_wpun_item_muted',
			static function ( $mute, $source ) use ( &$fired ) {
				$fired[] = $source;
			},
			10,
			2
		);
		$back = admin_url( 'plugins.php' );
		$this->assertSame( $back, apply_filters( 'handle_bulk_actions-plugins', $back, 'sc_wpun_bulk_mute', array( 'hello.php', 'gone/gone.php' ) ) );
		$this->assertSame( array( 'plugins_screen' ), $fired );
		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
		$notice = $this->notice();
		$this->assertFalse( $notice['success'], 'One plugin was not installed.' );
		$this->assertStringContainsString( 'Update notifications muted for 1 plugin.', $notice['message'] );
		$this->assertStringContainsString( 'not installed', $notice['message'] );

		apply_filters( 'handle_bulk_actions-plugins', $back, 'sc_wpun_bulk_unmute', array( 'hello.php', 'akismet/akismet.php' ) );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
		$notice = $this->notice();
		$this->assertTrue( $notice['success'], 'A plugin that is not muted is left alone without complaint.' );
		$this->assertSame( 'Update notifications are on again for 1 plugin.', $notice['message'] );

		$this->assertSame( 'x', apply_filters( 'handle_bulk_actions-plugins', 'x', 'activate-selected', array( 'hello.php' ) ), 'Other actions are left to core.' );
	}

	/**
	 * Without the capability the bulk handler answers 403 and changes nothing.
	 */
	public function test_bulk_actions_need_the_capability() {
		wp_set_current_user( self::$editor_id );
		$this->load_screen();

		$this->expectException( WPDieException::class );
		try {
			apply_filters( 'handle_bulk_actions-plugins', '', 'sc_wpun_bulk_mute', array( 'hello.php' ) );
		} finally {
			$this->assertSame( 403, $this->died_with );
			$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ) );
		}
	}

	/**
	 * The notice is shown once on the Plugins screen.
	 */
	public function test_the_notice_is_shown_on_the_plugins_screen() {
		$this->load_screen();
		sc_wpun()->notices()->add( true, 'Done it.' );

		ob_start();
		do_action( 'admin_notices' );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Done it.', $html );

		ob_start();
		do_action( 'admin_notices' );
		$this->assertStringNotContainsString( 'Done it.', ob_get_clean(), 'Shown once.' );
		$this->assertSame( 'sc_wpun_mute', Plugins_Screen_Mutes::MUTE_ACTION );
	}

	// Snoozing (#346).

	/**
	 * Let the current user see core's update notice.
	 */
	private function can_update_plugins() {
		if ( is_multisite() ) {
			grant_super_admin( self::$admin_id );
		}
		$this->assertTrue( current_user_can( 'update_plugins' ) );
	}

	/**
	 * Take away the right to update plugins, so core hides its notice.
	 */
	private function cannot_update_plugins() {
		add_filter(
			'user_has_cap',
			static function ( $allcaps ) {
				$allcaps['update_plugins'] = false;
				return $allcaps;
			}
		);
	}

	/**
	 * The notice offers a snooze link for each length, after the skip link.
	 */
	public function test_the_update_notice_offers_snooze_links() {
		$this->can_update_plugins();
		$this->load_screen();

		$html = $this->update_message();
		$this->assertStringContainsString( 'Snooze:', $html );
		$this->assertGreaterThan( strpos( $html, 'sc_wpun_skip' ), strpos( $html, 'Snooze:' ) );
		foreach ( array(
			DAY_IN_SECONDS      => '1 day',
			WEEK_IN_SECONDS     => '1 week',
			30 * DAY_IN_SECONDS => '30 days',
		) as $seconds => $label ) {
			$this->assertStringContainsString( 'action=sc_wpun_snooze&#038;type=plugin&#038;key=hello.php&#038;seconds=' . $seconds . '&#038;_wpnonce=', $html );
			$this->assertStringContainsString( '>' . $label . '</a>', $html );
		}
		$this->assertStringNotContainsString( 'Snooze:', implode( ' ', $this->row_meta() ), 'The notice has them; the row meta does not.' );
		$this->assertStringNotContainsString( 'sc_wpun_snooze', implode( ' ', $this->action_links() ), 'Not a row action.' );
	}

	/**
	 * When core hides its notice the snooze links are in the row meta.
	 */
	public function test_without_update_plugins_the_snooze_links_are_in_the_row_meta() {
		$this->cannot_update_plugins();
		$this->load_screen();

		$meta = implode( ' ', $this->row_meta() );
		$this->assertStringContainsString( 'Snooze:', $meta );
		$this->assertStringContainsString( 'action=sc_wpun_snooze', $meta );

		$this->set_updates();
		$this->assertStringNotContainsString( 'Snooze:', implode( ' ', $this->row_meta() ), 'No update is waiting.' );
	}

	/**
	 * A muted plugin gets no snooze links, and a snoozed one says so and offers the undo.
	 */
	public function test_the_snoozed_note_and_undo() {
		$this->can_update_plugins();
		$this->load_screen();

		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$this->assertStringNotContainsString( 'Snooze:', $this->update_message() );

		$expires = time() + WEEK_IN_SECONDS;
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', null, 'api', $expires );
		$when = WPUN\Admin\Settings_Page::format_site_time( $expires );
		$html = $this->update_message();
		$this->assertStringContainsString( 'Notifications snoozed until ' . $when . '.', $html );
		$this->assertStringContainsString( 'action=sc_wpun_unmute', $html );
		$this->assertStringNotContainsString( 'Snooze:', $html );
		$this->assertStringContainsString( 'Notifications snoozed until ' . $when, implode( ' ', $this->row_meta() ) );

		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0.0', 'api', $expires );
		$this->assertStringContainsString( 'Notifications for version 2.0.0 are skipped until ' . $when . '.', $this->update_message() );
		$this->assertStringContainsString( 'action=sc_wpun_unmute', $this->update_message() );
		$this->assertStringContainsString( 'Unmute', implode( ' ', $this->action_links() ), 'The row action stays.' );
	}

	/**
	 * Row meta of a snoozed plugin offers the undo when core hides its notice.
	 */
	public function test_the_row_meta_of_a_snoozed_plugin_offers_the_undo() {
		$this->cannot_update_plugins();
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', null, 'api', time() + HOUR_IN_SECONDS );
		$this->load_screen();

		$meta = implode( ' ', $this->row_meta() );
		$this->assertStringContainsString( 'Notifications snoozed until', $meta );
		$this->assertStringContainsString( 'action=sc_wpun_unmute', $meta );
	}

	/**
	 * A snooze link mutes until about now plus its length, with the source, and says so.
	 */
	public function test_the_snooze_handler() {
		$this->register_hooks();
		$fired = array();
		add_action(
			'sc_wpun_item_muted',
			static function ( $mute, $source ) use ( &$fired ) {
				$fired[] = $source;
			},
			10,
			2
		);

		$before = time();
		$this->assertSame( 'redirected', $this->click( 'sc_wpun_snooze', array( 'seconds' => (string) WEEK_IN_SECONDS ) ) );
		$mute = sc_wpun_mutes()->get( 'plugin', 'hello.php' );
		$this->assertGreaterThanOrEqual( $before + WEEK_IN_SECONDS, $mute->get_expires() );
		$this->assertLessThanOrEqual( time() + WEEK_IN_SECONDS, $mute->get_expires() );
		$this->assertTrue( $mute->is_always() );
		$this->assertSame( 'plugins_screen', $mute->get_source() );
		$this->assertSame( array( 'plugins_screen' ), $fired );

		$notice = $this->notice();
		$this->assertTrue( $notice['success'] ?? true );
		$this->assertStringContainsString( 'Update notifications for Hello Dolly are snoozed until', $notice['message'] );
	}

	/**
	 * Only lengths from the filtered list are accepted, and the filter can add one.
	 */
	public function test_the_snooze_handler_accepts_only_listed_lengths() {
		$this->register_hooks();

		$this->assertSame( 'redirected', $this->click( 'sc_wpun_snooze', array( 'seconds' => '12345' ) ), 'A valid token for a length that is not offered.' );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
		$this->assertFalse( $this->notice()['success'] ?? true );

		foreach ( array( '0', '-5', '1.5', 'abc', '1e5', '' ) as $bad ) {
			$this->click( 'sc_wpun_snooze', array( 'seconds' => $bad ) );
			$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ), "'$bad' was accepted." );
		}
		$this->notice();

		add_filter(
			'sc_wpun_snooze_durations',
			static function ( $durations ) {
				$durations[ 4 * HOUR_IN_SECONDS ] = '4 hours';
				return $durations;
			}
		);
		$this->assertSame( 'redirected', $this->click( 'sc_wpun_snooze', array( 'seconds' => (string) ( 4 * HOUR_IN_SECONDS ) ) ) );
		$this->assertEqualsWithDelta( time() + 4 * HOUR_IN_SECONDS, sc_wpun_mutes()->get( 'plugin', 'hello.php' )->get_expires(), 5 );

		$this->can_update_plugins();
		$this->load_screen();
		$this->assertStringContainsString( 'seconds=' . ( 4 * HOUR_IN_SECONDS ), $this->update_message( 'other.php' ) . implode( ' ', $this->row_meta() ) . $this->snooze_notice_html() );
	}

	/**
	 * The notice html for a plugin with no mute, after unmuting hello.php.
	 *
	 * @return string
	 */
	private function snooze_notice_html() {
		sc_wpun_mutes()->unmute( 'plugin', 'hello.php' );

		return $this->update_message();
	}

	/**
	 * A bad token, a token for another length or plugin, and a missing capability give a 403 and change nothing.
	 */
	public function test_refused_snooze_requests_change_nothing() {
		$this->register_hooks();
		$week = (string) WEEK_IN_SECONDS;

		$cases = array(
			'bad token'          => array(
			array(
			'seconds'  => $week,
			'_wpnonce' => 'abcdef1234',
				),
				null,
			), // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
			'token of a skip'    => array( array( 'seconds' => $week ), 'sc_wpun_skip|plugin|hello.php|' . $week ),
			'other length token' => array( array( 'seconds' => $week ), 'sc_wpun_snooze|plugin|hello.php|' . DAY_IN_SECONDS ),
			'no seconds'         => array( array(), 'sc_wpun_snooze|plugin|hello.php' ),
			'other plugin token' => array( array( 'seconds' => $week ), 'sc_wpun_snooze|plugin|other.php|' . $week ),
		);
		foreach ( $cases as $name => $case ) {
			$this->assertSame( 'died', $this->click( 'sc_wpun_snooze', $case[0], $case[1] ), $name );
			$this->assertSame( 403, $this->died_with, $name );
			$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ), "$name wrote the option." );
		}

		wp_set_current_user( self::$editor_id );
		$this->assertSame( 'died', $this->click( 'sc_wpun_snooze', array( 'seconds' => $week ) ) );
		$this->assertSame( 403, $this->died_with );
		$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ) );
	}

	// Edge cases.

	/**
	 * Make wp_die() return, as a handler that records the answer and does not stop the request can, so what follows it can be seen.
	 */
	private function die_without_stopping() {
		add_filter(
			'wp_die_handler',
			function () {
				return function ( $message, $title, $args ) {
					$this->died_with = (int) ( $args['response'] ?? 0 );
				};
			},
			20
		);
	}

	/**
	 * A refused click answers 403 and ends there: it does not go on to a redirect.
	 */
	public function test_a_refused_click_answers_403_and_does_not_redirect() {
		$this->register_hooks();
		$this->die_without_stopping();
		wp_set_current_user( self::$editor_id );

		$this->assertSame( 'returned', $this->click( 'sc_wpun_mute' ) );

		$this->assertSame( 403, $this->died_with );
		$this->assertNull( $this->redirected_to );
		$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ) );
	}

	/**
	 * A refused bulk action answers 403 and hands back the address it was given, with nothing muted.
	 */
	public function test_a_refused_bulk_action_changes_nothing() {
		$this->load_screen();
		$this->die_without_stopping();
		wp_set_current_user( self::$editor_id );

		$back = admin_url( 'plugins.php' );
		$this->assertSame( $back, apply_filters( 'handle_bulk_actions-plugins', $back, 'sc_wpun_bulk_mute', array( 'hello.php' ) ) );

		$this->assertSame( 403, $this->died_with );
		$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ) );
	}

	/**
	 * A selection that holds something other than plugin files is skipped item by item.
	 */
	public function test_a_bulk_selection_skips_what_is_not_a_plugin_file() {
		$this->load_screen();
		$back = admin_url( 'plugins.php' );

		apply_filters( 'handle_bulk_actions-plugins', $back, 'sc_wpun_bulk_mute', array( 7, array( 'hello.php' ), 'hello.php' ) );

		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
		$this->assertCount( 1, sc_wpun_mutes()->all() );
		$this->assertStringContainsString( 'Update notifications muted for 1 plugin.', $this->notice()['message'] );
	}

	/**
	 * Another plugin's bulk list filter value that is not a list is passed on untouched.
	 */
	public function test_a_bulk_actions_list_that_is_not_an_array_is_left_alone() {
		$this->load_screen();

		$this->assertSame( 'not a list', apply_filters( 'bulk_actions-plugins', 'not a list' ) );
	}

	/**
	 * Without snooze lengths only the skip link is offered, and a notice whose update went away says nothing.
	 */
	public function test_the_update_notice_edge_cases() {
		$this->can_update_plugins();
		$this->load_screen();

		add_filter( 'sc_wpun_snooze_durations', '__return_empty_array' );
		$html = $this->update_message();
		$this->assertStringContainsString( 'sc_wpun_skip', $html );
		$this->assertStringNotContainsString( 'Snooze:', $html );
		$this->assertStringNotContainsString( 'sc_wpun_snooze', $html );

		// The update went away after the screen hooked the notice.
		$this->set_updates();
		$this->assertSame( '', $this->update_message(), 'No update is waiting any more.' );
	}

	// Mutation sweep (#640): hooks, guards, markup and return values.

	/**
	 * A screen with a context that answers as given.
	 *
	 * @param bool $network Whether the plugin runs for the network.
	 * @return Plugins_Screen_Mutes
	 */
	private function stub_screen( $network ) {
		$context = new class( $network ) extends WPUN\Network_Context {
			/**
			 * Whether it is network mode.
			 *
			 * @var bool
			 */
			private $stub_network;

			/**
			 * Set the answer.
			 *
			 * @param bool $network Network mode.
			 */
			public function __construct( $network ) {
				$this->stub_network = $network;
			}

			/**
			 * Network mode, as given.
			 *
			 * @return bool
			 */
			public function is_network(): bool {
				return $this->stub_network;
			}

			/**
			 * Admin screen address.
			 *
			 * @param string $path Path.
			 * @return string
			 */
			public function admin_page_url( string $path ): string {
				return admin_url( 'stub-' . $path );
			}
		};

		return new Plugins_Screen_Mutes( sc_wpun_mutes(), sc_wpun()->mute_actions(), sc_wpun()->notices(), $context );
	}

	/**
	 * The priority and the number of arguments a method is hooked with.
	 *
	 * @param string $hook   Hook.
	 * @param string $method Method of the screen.
	 * @return array|null
	 */
	private function hooked_with( $hook, $method ) {
		global $wp_filter;
		$screen = sc_wpun()->plugins_screen_mutes();
		foreach ( $wp_filter[ $hook ]->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $screen === $callback['function'][0] && $method === $callback['function'][1] ) {
					return array( $priority, $callback['accepted_args'] );
				}
			}
		}

		return null;
	}

	/**
	 * Set the query arguments of a request to a handler's process method.
	 *
	 * @param string $action Admin-post action.
	 * @param array  $fields Fields; the token is made for them unless given.
	 */
	private function request( $action, array $fields = array() ) {
		$fields = array_merge(
			array(
				'action' => $action,
				'type'   => 'plugin',
				'key'    => 'hello.php',
			),
			$fields
		);
		$value  = $fields['version'] ?? ( $fields['seconds'] ?? '' );
		if ( ! isset( $fields['_wpnonce'] ) ) {
			$fields['_wpnonce'] = wp_create_nonce( $action . '|plugin|' . $fields['key'] . ( '' === $value ? '' : '|' . $value ) );
		}
		$_GET     = $fields;
		$_REQUEST = $fields;
	}

	/**
	 * Run code with every PHP warning thrown, so a read of a missing value fails the test.
	 *
	 * @param callable $code The code.
	 */
	private function with_warnings_thrown( callable $code ) {
		set_error_handler(
			static function ( $number, $message ) {
				throw new ErrorException( $message, 0, $number ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A test.
			}
		);
		try {
			$code();
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * The hooks run at the usual priority, with the arguments the methods read.
	 */
	public function test_the_hooks_have_their_priority_and_arguments() {
		$this->load_screen();

		$this->assertSame( array( 10, 3 ), $this->hooked_with( 'handle_bulk_actions-plugins', 'handle_bulk_actions' ) );
		$this->assertSame( array( 10, 4 ), $this->hooked_with( 'plugin_action_links', 'action_links' ) );
		$this->assertSame( array( 10, 4 ), $this->hooked_with( 'plugin_row_meta', 'row_meta' ) );
	}

	/**
	 * The screen hooks only where the plugin runs: the site's list on a site, the network's list for a network.
	 */
	public function test_the_screen_hooks_only_where_the_plugin_runs() {
		$network = $this->stub_screen( true );
		$network->load();
		$this->assertFalse( has_filter( 'handle_bulk_actions-plugins-network', array( $network, 'handle_bulk_actions' ) ), 'A site admin screen, network mode.' );
		$this->assertFalse( has_filter( 'handle_bulk_actions-plugins', array( $network, 'handle_bulk_actions' ) ) );
		$this->assertFalse( has_action( 'network_admin_notices', array( sc_wpun()->notices(), 'render' ) ) );

		$site = $this->stub_screen( false );
		set_current_screen( 'plugins-network' );
		$site->load();
		$this->assertFalse( has_filter( 'handle_bulk_actions-plugins', array( $site, 'handle_bulk_actions' ) ), 'The network admin screen, site mode.' );

		set_current_screen( 'plugins' );
		$site->load();
		$this->assertNotFalse( has_filter( 'handle_bulk_actions-plugins', array( $site, 'handle_bulk_actions' ) ) );
	}

	/**
	 * Update data that is not a list of updates hooks nothing, and does not warn.
	 */
	public function test_update_data_that_is_not_a_list_hooks_nothing() {
		$cases = array(
			'missing'          => null,
			'not an object'    => 'text',
			'no response'      => (object) array(),
			'response a text'  => (object) array( 'response' => 'text' ),
			'response nothing' => (object) array( 'response' => null ),
		);
		foreach ( $cases as $label => $transient ) {
			delete_site_transient( 'update_plugins' );
			if ( null !== $transient ) {
				set_site_transient( 'update_plugins', $transient );
			}
			remove_all_actions( 'in_plugin_update_message-hello.php' );

			$this->with_warnings_thrown( array( $this, 'load_screen' ) );

			$this->assertFalse( has_action( 'in_plugin_update_message-hello.php' ), $label );
		}
	}

	/**
	 * The row links are exactly a link: its class, address, name and text.
	 */
	public function test_the_row_links_are_built_exactly() {
		$this->load_screen();

		$links = $this->action_links();
		$this->assertMatchesRegularExpression( '#^<a class="sc-wpun-mute" href="[^"]+" aria-label="Mute update notifications for Hello Dolly">Mute update notifications</a>$#', $links['sc_wpun_mute'] );

		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$links = $this->action_links();
		$this->assertMatchesRegularExpression( '#^<a class="sc-wpun-unmute" href="[^"]+" aria-label="Unmute update notifications for Hello Dolly">Unmute update notifications</a>$#', $links['sc_wpun_unmute'] );
	}

	/**
	 * The link names the plugin by its file when the data holds no usable name.
	 */
	public function test_the_link_names_the_plugin_by_its_file_without_a_name() {
		$this->load_screen();

		$this->with_warnings_thrown(
			function () {
				foreach ( array( 'text', null, array(), array( 'Name' => '' ), array( 'Name' => 5 ) ) as $data ) {
					$links = apply_filters( 'plugin_action_links', array(), 'hello.php', $data, 'all' );
					$this->assertStringContainsString( 'aria-label="Mute update notifications for hello.php"', $links['sc_wpun_mute'], wp_json_encode( $data ) );
				}
			}
		);
	}

	/**
	 * Links are left out for an empty or odd file, for something that is not a list, and in the lists core does not offer them for.
	 */
	public function test_the_filters_leave_what_they_cannot_use_alone() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$this->load_screen();

		$this->with_warnings_thrown(
			function () {
				$this->assertSame( array(), apply_filters( 'plugin_action_links', array(), '', array(), 'all' ), 'An empty file.' );
				$this->assertSame( array(), apply_filters( 'plugin_action_links', array(), 5, array(), 'all' ), 'Not a file.' );
				$this->assertSame( 'text', apply_filters( 'plugin_action_links', 'text', 'hello.php', array(), 'all' ), 'Not a list.' );
				$this->assertSame( array(), apply_filters( 'plugin_action_links', array(), 'hello.php', array(), 'mustuse' ) );

				$this->assertSame( array( 'x' ), apply_filters( 'plugin_row_meta', array( 'x' ), '', array(), 'all' ), 'An empty file.' );
				$this->assertSame( array( 'x' ), apply_filters( 'plugin_row_meta', array( 'x' ), 5, array(), 'all' ), 'Not a file.' );
				$this->assertSame( 'text', apply_filters( 'plugin_row_meta', 'text', 'hello.php', array(), 'all' ), 'Not a list.' );
				$this->assertSame( array( 'x' ), apply_filters( 'plugin_row_meta', array( 'x' ), 'hello.php', array(), 'mustuse' ) );
				$this->assertSame( array( 'x' ), apply_filters( 'plugin_row_meta', array( 'x' ), 'hello.php', array(), 'dropins' ) );
			}
		);
	}

	/**
	 * The row meta holds the note as one element, and the undo only for a skip or a snooze a user who cannot see core's notice may undo.
	 */
	public function test_the_row_meta_note_and_undo() {
		$this->can_update_plugins();
		$this->load_screen();

		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$this->assertSame( array( 'By Someone', '<span class="sc-wpun-muted-note">Update notifications muted</span>' ), $this->row_meta() );

		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0.0' );
		$this->assertSame( array( 'By Someone', '<span class="sc-wpun-muted-note">Notifications for version 2.0.0 are skipped</span>' ), $this->row_meta(), 'Core shows the notice, with the undo.' );

		if ( is_multisite() ) {
			revoke_super_admin( self::$admin_id ); // A super admin holds every capability, whatever the filter says.
		}
		$this->cannot_update_plugins();
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$this->assertSame( array( 'By Someone', '<span class="sc-wpun-muted-note">Update notifications muted</span>' ), $this->row_meta(), 'Muted for good: nothing to undo.' );

		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0.0' );
		$meta = $this->row_meta();
		$this->assertCount( 3, $meta );
		$this->assertMatchesRegularExpression( '#^<a class="sc-wpun-unmute" href="[^"]+" aria-label="Undo skipping the version">Undo</a>$#', $meta[2] );

		sc_wpun_mutes()->mute( 'plugin', 'hello.php', null, 'api', time() + HOUR_IN_SECONDS );
		$meta = $this->row_meta();
		$this->assertCount( 3, $meta );
		$this->assertMatchesRegularExpression( '#^<a class="sc-wpun-unmute" href="[^"]+" aria-label="Undo snoozing">Undo</a>$#', $meta[2] );
	}

	/**
	 * The update notice is a skip link and the snooze links, or what was skipped and the undo, with the spaces between them.
	 */
	public function test_the_update_notice_markup_is_exact() {
		$this->can_update_plugins();
		$this->load_screen();

		$this->assertMatchesRegularExpression(
			'#^ <a class="sc-wpun-skip" [^>]*>Don&\#039;t notify me about version 2\.0\.0</a> <span class="sc-wpun-snooze-links">Snooze: <a class="sc-wpun-snooze" [^>]*>1 day</a> &middot; <a class="sc-wpun-snooze" [^>]*>1 week</a> &middot; <a class="sc-wpun-snooze" [^>]*>30 days</a></span>$#',
			$this->update_message()
		);

		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0.0' );
		$this->assertMatchesRegularExpression( '#^ Notifications for version 2\.0\.0 are skipped\. <a class="sc-wpun-unmute" [^>]*>Undo</a>$#', $this->update_message() );
	}

	/**
	 * The update notice method is for anyone to call: it prints the links.
	 */
	public function test_the_update_notice_method_prints_the_links() {
		ob_start();
		sc_wpun()->plugins_screen_mutes()->update_message( 'hello.php' );

		$this->assertStringContainsString( 'sc_wpun_skip', ob_get_clean() );
	}

	/**
	 * A bulk action of core's, or of another plugin, is passed on: no notice, no change.
	 */
	public function test_other_bulk_actions_are_passed_on_without_a_notice() {
		$this->load_screen();
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );

		$this->assertSame( 'back', apply_filters( 'handle_bulk_actions-plugins', 'back', 'delete-selected', array( 'hello.php' ) ) );
		$this->assertNull( $this->notice() );
		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
	}

	/**
	 * Muting a selection leaves a plugin that is muted for good alone, goes on to the next, and adds what went wrong to the summary.
	 */
	public function test_a_bulk_mute_summary() {
		$this->load_screen();
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );

		apply_filters( 'handle_bulk_actions-plugins', 'back', 'sc_wpun_bulk_mute', array( 'hello.php', 'gone/gone.php' ) );
		$notice = $this->notice();

		$this->assertSame( 'Update notifications muted for 0 plugins. That plugin or theme is not installed.', $notice['message'] );
		$this->assertFalse( $notice['success'] );
	}

	/**
	 * Muting a selection with a plugin whose version is skipped mutes it for good.
	 */
	public function test_a_bulk_mute_replaces_a_skipped_version() {
		$this->load_screen();
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0.0' );

		apply_filters( 'handle_bulk_actions-plugins', 'back', 'sc_wpun_bulk_mute', array( 'hello.php' ) );

		$this->assertSame( 'Update notifications muted for 1 plugin.', $this->notice()['message'] );
		$this->assertTrue( sc_wpun_mutes()->get( 'plugin', 'hello.php' )->is_always() );
	}

	/**
	 * A bulk mute turns a snooze into a mute for good, as the row links and the Muted tab do: a snooze also has no
	 * version, but it ends.
	 */
	public function test_a_bulk_mute_replaces_a_snooze() {
		$this->load_screen();
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', null, 'api', time() + WEEK_IN_SECONDS );

		apply_filters( 'handle_bulk_actions-plugins', 'back', 'sc_wpun_bulk_mute', array( 'hello.php' ) );

		$this->assertSame( 'Update notifications muted for 1 plugin.', $this->notice()['message'] );
		$mute = sc_wpun_mutes()->get( 'plugin', 'hello.php' );
		$this->assertTrue( $mute->is_always() );
		$this->assertNull( $mute->get_expires(), 'The snooze no longer ends.' );
	}

	/**
	 * After a bulk action the user goes back to where the form sent them, or to the Plugins screen.
	 */
	public function test_a_bulk_action_goes_back_to_the_screen() {
		$screen = $this->stub_screen( false );
		$home   = admin_url( 'stub-plugins.php' );

		$this->assertSame( 'https://example.org/back', $screen->handle_bulk_actions( 'https://example.org/back', 'sc_wpun_bulk_mute', array() ) );
		$this->assertSame( $home, $screen->handle_bulk_actions( '', 'sc_wpun_bulk_mute', array() ) );
		$this->assertSame( $home, $screen->handle_bulk_actions( false, 'sc_wpun_bulk_unmute', array() ) );
	}

	/**
	 * A request for something other than a plugin is refused, even with a valid token for the plugin.
	 */
	public function test_a_request_for_a_theme_is_refused() {
		$this->request( 'sc_wpun_mute', array( 'type' => 'theme' ) );

		$this->assertFalse( sc_wpun()->plugins_screen_mutes()->process_mute() );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
	}

	/**
	 * The process methods say whether the request was allowed, and do their part.
	 */
	public function test_the_process_methods_say_whether_the_request_was_allowed() {
		$screen = sc_wpun()->plugins_screen_mutes();

		$this->request( 'sc_wpun_skip', array( 'version' => '2.0.0' ) );
		$this->assertTrue( $screen->process_skip() );
		$this->assertSame( '2.0.0', sc_wpun_mutes()->get( 'plugin', 'hello.php' )->get_until() );

		$this->request( 'sc_wpun_unmute' );
		$this->assertTrue( $screen->process_unmute() );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );

		$this->request( 'sc_wpun_unmute', array( '_wpnonce' => 'bad' ) );
		$this->assertFalse( $screen->process_unmute() );
	}

	/**
	 * A snooze length is a whole number the list offers: no leading zero, nothing after it, and not whatever a text counts as.
	 */
	public function test_a_snooze_length_must_be_a_plain_number_the_list_offers() {
		add_filter(
			'sc_wpun_snooze_durations',
			static function ( $durations ) {
				$durations[123] = '123 seconds';
				$durations[1]   = '1 second';
				return $durations;
			}
		);
		$screen = sc_wpun()->plugins_screen_mutes();

		foreach ( array( '0123', '86400abc', 'abc', '-5', '1.5' ) as $seconds ) {
			$this->request( 'sc_wpun_snooze', array( 'seconds' => $seconds ) );
			$this->assertTrue( $screen->process_snooze(), $seconds );
			$this->assertSame( 'That length of snooze is not offered. Reload the page and try again.', $this->notice()['message'], $seconds );
			$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ), $seconds );
		}

		$this->request( 'sc_wpun_snooze', array( 'seconds' => '123' ) );
		$this->assertTrue( $screen->process_snooze() );
		$this->assertEqualsWithDelta( time() + 123, sc_wpun_mutes()->get( 'plugin', 'hello.php' )->get_expires(), 5 );
	}

	/**
	 * A request whose extra value is empty is refused, though its token is valid.
	 */
	public function test_a_request_with_an_empty_extra_value_is_refused() {
		$screen = sc_wpun()->plugins_screen_mutes();

		$this->request( 'sc_wpun_skip', array( 'version' => '' ) );
		$this->assertFalse( $screen->process_skip() );

		$this->request( 'sc_wpun_snooze', array( 'seconds' => '' ) );
		$this->assertFalse( $screen->process_snooze() );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
	}

	/**
	 * A plugin with no file is not offered a skip link, though an update is recorded for that file.
	 */
	public function test_a_plugin_with_no_file_gets_no_skip_link() {
		$this->cannot_update_plugins();
		set_site_transient(
			'update_plugins',
			(object) array( 'response' => array( '' => (object) array( 'new_version' => '2.0.0' ) ) )
		);
		$this->load_screen();

		$this->assertSame( array( 'x' ), apply_filters( 'plugin_row_meta', array( 'x' ), '', array(), 'all' ) );
	}
}
