<?php
/**
 * The public check of a posted row action: sc_wpun_verify_channel_action() (#625).
 *
 * @package wp-updates-notifier
 */

use WPUN\Channel_Instance;

/**
 * It returns an id only for a user who may manage the plugin, with a valid token for that action and id.
 */
class Test_Channel_Row_Action_Token extends WPUN_Security_Test_Case {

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
	 * An administrator and two instances.
	 */
	public function set_up() {
		parent::set_up();

		$this->save_settings();
		sc_wpun_channels()->save( new Channel_Instance( 'other', 'email', 'Other', true, array( 'to' => 'o@example.org' ) ) );
		wp_set_current_user( self::$admin_id );
	}

	/**
	 * Forget the request.
	 */
	public function tear_down() {
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * Post a request.
	 *
	 * @param string      $id       Posted id.
	 * @param string|null $nonce_id Token action; `myaddon_reset_<id>` by default.
	 */
	private function post( string $id, ?string $nonce_id = null ) {
		$_POST['id']       = $id;
		$_POST['_wpnonce'] = wp_create_nonce( $nonce_id ?? 'myaddon_reset_' . $id );
	}

	/**
	 * Everything right.
	 */
	public function test_returns_the_id() {
		$this->post( 'email' );

		$this->assertSame( 'email', sc_wpun_verify_channel_action( 'myaddon_reset' ) );
	}

	/**
	 * A user without the capability gets null.
	 */
	public function test_null_without_capability() {
		$this->post( 'email' );
		wp_set_current_user( self::$editor_id );

		$this->assertNull( sc_wpun_verify_channel_action( 'myaddon_reset' ) );
	}

	/**
	 * No id, an empty id and an id that is not a string get null.
	 */
	public function test_null_without_a_usable_id() {
		$this->post( 'email' );
		unset( $_POST['id'] );
		$this->assertNull( sc_wpun_verify_channel_action( 'myaddon_reset' ), 'missing' );

		$this->post( '' );
		$this->assertNull( sc_wpun_verify_channel_action( 'myaddon_reset' ), 'empty' );

		$this->post( '***', 'myaddon_reset_' );
		$this->assertNull( sc_wpun_verify_channel_action( 'myaddon_reset' ), 'sanitised to empty' );

		$this->post( 'email' );
		$_POST['id'] = array( 'email' );
		$this->assertNull( sc_wpun_verify_channel_action( 'myaddon_reset' ), 'array' );
	}

	/**
	 * A bad, missing or reused token gets null.
	 */
	public function test_null_for_a_bad_token() {
		$this->post( 'email' );
		$_POST['_wpnonce'] = 'bad';
		$this->assertNull( sc_wpun_verify_channel_action( 'myaddon_reset' ), 'bad' );

		unset( $_POST['_wpnonce'] );
		$this->assertNull( sc_wpun_verify_channel_action( 'myaddon_reset' ), 'missing' );

		$this->post( 'email', 'myaddon_reset_other' );
		$this->assertNull( sc_wpun_verify_channel_action( 'myaddon_reset' ), 'token for another id' );

		$this->post( 'email', 'myaddon_other_email' );
		$this->assertNull( sc_wpun_verify_channel_action( 'myaddon_reset' ), 'token for another action' );
	}

	/**
	 * An id that names no instance gets null even with a valid token.
	 */
	public function test_null_for_an_unknown_instance() {
		$this->post( 'nothing' );

		$this->assertNull( sc_wpun_verify_channel_action( 'myaddon_reset' ) );
	}
}
