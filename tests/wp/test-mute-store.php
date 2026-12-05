<?php
/**
 * The mute value object and its store (#82).
 *
 * @package wp-updates-notifier
 */

use WPUN\Mute;
use WPUN\Mute_Store;
use WPUN\Notification_Item;

/**
 * Mute and Mute_Store.
 */
class Test_Mute_Store extends WPUN_Test_Case {

	/**
	 * Start with nothing muted and no updates waiting.
	 */
	public function set_up() {
		parent::set_up();

		sc_wpun()->network_context()->delete_option( 'sc_wpun_muted' );
		$this->set_updates();
	}

	/**
	 * An item with the given type, key and new version.
	 *
	 * @param string $type    Type.
	 * @param string $key     Key.
	 * @param string $version New version.
	 * @return Notification_Item
	 */
	private function item( $type, $key, $version = '2.0' ) {
		return new Notification_Item(
			array(
				'type'        => $type,
				'key'         => $key,
				'new_version' => $version,
			)
		);
	}

	/**
	 * Fire-counting listener for an action.
	 *
	 * @param string $hook Action.
	 * @return array Reference to the calls (each the arguments).
	 */
	private function &record( $hook ) {
		$calls = array();
		add_action(
			$hook,
			function () use ( &$calls ) {
				$calls[] = func_get_args();
			},
			10,
			3
		);

		return $calls;
	}

	// The value object.

	/**
	 * Which versions a mute covers.
	 *
	 * @dataProvider data_applies_to
	 *
	 * @param string|null $until   Mute version.
	 * @param string      $offered Offered version.
	 * @param bool        $applies Expected.
	 */
	public function test_applies_to( $until, $offered, $applies ) {
		$mute = new Mute(
			array(
				'type'  => 'plugin',
				'key'   => 'a/a.php',
				'until' => $until,
			)
		);

		$this->assertSame( $applies, $mute->applies_to( $offered ) );
	}

	/**
	 * Cases.
	 *
	 * @return array
	 */
	public function data_applies_to() {
		return array(
			'always'             => array( null, '99', true ),
			'equal'              => array( '5.3', '5.3', true ),
			'older'              => array( '5.3', '5.2', true ),
			'newer'              => array( '5.3', '5.4', false ),
			'1.10 beats 1.9'     => array( '1.9', '1.10', false ),
			'1.9 below 1.10'     => array( '1.10', '1.9', true ),
			'2.0.0 beats 2.0'    => array( '2.0', '2.0.0', false ),
			'unknown is covered' => array( '2.0', '', true ),
		);
	}

	/**
	 * Invalid arguments are refused.
	 *
	 * @dataProvider data_invalid
	 *
	 * @param array $data Arguments.
	 */
	public function test_invalid_arguments_throw( $data ) {
		$this->expectException( InvalidArgumentException::class );
		new Mute( $data );
	}

	/**
	 * Cases.
	 *
	 * @return array
	 */
	public function data_invalid() {
		return array(
			'bad type'                          => array(
				array(
					'type' => 'Plug in',
					'key'  => 'a',
				),
			),
			'no key'                            => array(
				array(
					'type' => 'plugin',
					'key'  => '',
				),
			),
			'empty until'                       => array(
				array(
					'type'  => 'plugin',
					'key'   => 'a',
					'until' => '',
				),
			),
			'no type'                           => array( array( 'key' => 'a' ) ),
			'number type'                       => array(
				array(
					'type' => 5,
					'key'  => 'a',
				),
			),
			'type ends in a symbol'             => array(
				array(
					'type' => 'plug in',
					'key'  => 'a',
				),
			),
			'no key at all'                     => array( array( 'type' => 'plugin' ) ),
			'number key'                        => array(
				array(
					'type' => 'plugin',
					'key'  => 5,
				),
			),
			'type with a line break at the end' => array(
				array(
					'type' => "plugin\n",
					'key'  => 'a',
				),
			),
		);
	}

	/**
	 * The expiry and the source default to none, and the getters return what was given.
	 */
	public function test_expires_and_source() {
		$plain = new Mute(
			array(
				'type' => 'plugin',
				'key'  => 'a',
			)
		);
		$this->assertNull( $plain->get_expires() );
		$this->assertSame( '', $plain->get_source() );
		$this->assertFalse( $plain->is_expired( PHP_INT_MAX ) );

		$snooze = new Mute(
			array(
				'type'    => 'plugin',
				'key'     => 'a',
				'expires' => '1700000000',
				'source'  => 'cli',
			)
		);
		$this->assertSame( 1700000000, $snooze->get_expires(), 'A numeric string from storage is accepted.' );
		$this->assertSame( 'cli', $snooze->get_source() );
	}

	/**
	 * A mute is expired from its expiry on.
	 */
	public function test_is_expired_before_at_and_after() {
		$snooze = new Mute(
			array(
				'type'    => 'plugin',
				'key'     => 'a',
				'expires' => 1700000000,
			)
		);
		$this->assertFalse( $snooze->is_expired( 1699999999 ) );
		$this->assertTrue( $snooze->is_expired( 1700000000 ) );
		$this->assertTrue( $snooze->is_expired( 1700000001 ) );
		$this->assertFalse(
			( new Mute(
				array_merge(
					array(
						'type' => 'plugin',
						'key'  => 'a',
					),
					array( 'expires' => time() + 100 )
				)
			) )->is_expired()
		);
		$this->assertTrue(
			( new Mute(
				array_merge(
					array(
						'type' => 'plugin',
						'key'  => 'a',
					),
					array( 'expires' => time() - 100 )
				)
			) )->is_expired()
		);
	}

	/**
	 * Bad expiries throw.
	 *
	 * @dataProvider data_bad_expires
	 *
	 * @param mixed $expires Expiry.
	 */
	public function test_bad_expires_throw( $expires ) {
		$this->expectException( InvalidArgumentException::class );
		new Mute(
			array(
				'type'    => 'plugin',
				'key'     => 'a',
				'expires' => $expires,
			)
		);
	}

	/**
	 * Cases.
	 *
	 * @return array
	 */
	public function data_bad_expires() {
		return array(
			'zero'      => array( 0 ),
			'negative'  => array( -5 ),
			'text'      => array( 'soon' ),
			'float'     => array( 1.5 ),
			'array'     => array( array( 1 ) ),
			'empty'     => array( '' ),
			'bool true' => array( true ),
		);
	}

	// The store.

	/**
	 * Junk in the option is dropped or normalised.
	 */
	public function test_junk_in_the_option_is_normalised() {
		sc_wpun()->network_context()->update_option(
			'sc_wpun_muted',
			array(
				'plugin'   => array(
					'ok/ok.php'   => array(
						'until' => '1.5',
						'time'  => '100',
						'user'  => '3',
					),
					'bad/bad.php' => 'junk',
					'empty/e.php' => array( 'until' => '' ),
				),
				'Bad Type' => array( 'x' => array( 'until' => null ) ),
				'theme'    => 'junk',
			)
		);

		$all = sc_wpun_mutes()->all();

		$this->assertCount( 1, $all );
		$this->assertSame( 'ok/ok.php', $all[0]->get_key() );
		$this->assertSame( '1.5', $all[0]->get_until() );
		$this->assertSame( 100, $all[0]->get_time() );
		$this->assertSame( 3, $all[0]->get_user_id() );
		$this->assertFalse( $all[0]->is_from_code() );
	}

	/**
	 * A version stored as a number, as a JSON round trip can leave it, is read as the text of that version.
	 */
	public function test_a_numeric_until_is_read_as_text() {
		sc_wpun()->network_context()->update_option(
			'sc_wpun_muted',
			array(
				'plugin' => array(
					'int/int.php'     => array( 'until' => 2 ),
					'float/float.php' => array( 'until' => 1.5 ),
				),
			)
		);

		$this->assertSame( '2', sc_wpun_mutes()->get( 'plugin', 'int/int.php' )->get_until() );
		$this->assertSame( '1.5', sc_wpun_mutes()->get( 'plugin', 'float/float.php' )->get_until() );
	}

	/**
	 * A core entry in the option is ignored, also when a filter supplies it: core cannot be muted.
	 */
	public function test_a_stored_core_mute_is_ignored() {
		sc_wpun()->network_context()->update_option( 'sc_wpun_muted', array( 'core' => array( 'core' => array( 'until' => null ) ) ) );
		$core = new \WPUN\Notification_Item(
			array(
				'type'            => 'core',
				'key'             => 'core',
				'name'            => 'WordPress',
				'current_version' => '6.7',
				'new_version'     => '6.8',
			)
		);

		$this->assertSame( array(), sc_wpun_mutes()->all() );
		$this->assertNull( sc_wpun_mutes()->get( 'core', 'core' ) );
		$this->assertFalse( sc_wpun_mutes()->is_muted( $core ) );
	}

	/**
	 * Mute and unmute plugins, themes and an add-on type.
	 */
	public function test_mute_and_unmute_by_type_and_key() {
		add_filter(
			'sc_wpun_item_types',
			function ( $types ) {
				$types['php'] = 'PHP';
				return $types;
			}
		);
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$muted   = &$this->record( 'sc_wpun_item_muted' );
		$unmuted = &$this->record( 'sc_wpun_item_unmuted' );

		foreach ( array( array( 'plugin', 'a/a.php' ), array( 'theme', 'twentytwentyfive' ), array( 'php', 'php' ) ) as $pair ) {
			$mute = sc_wpun_mutes()->mute( $pair[0], $pair[1], null, 'cli' );
			$this->assertInstanceOf( Mute::class, $mute );
			$this->assertSame( $user, $mute->get_user_id() );
			$this->assertEqualsWithDelta( time(), $mute->get_time(), 5 );
			$this->assertTrue( sc_wpun_mutes()->is_muted( $this->item( $pair[0], $pair[1] ) ) );
		}
		$this->assertCount( 3, sc_wpun_mutes()->all() );
		$this->assertCount( 3, $muted );
		$this->assertSame( 'cli', $muted[0][1] );
		$this->assertFalse( sc_wpun_mutes()->is_muted( $this->item( 'plugin', 'b/b.php' ) ) );
		$this->assertFalse( sc_wpun()->network_context()->get_option( 'sc_wpun_muted' ) === false, 'Stored.' );

		$this->assertTrue( sc_wpun_mutes()->unmute( 'theme', 'twentytwentyfive', 'settings' ) );
		$this->assertNull( sc_wpun_mutes()->get( 'theme', 'twentytwentyfive' ) );
		$this->assertCount( 1, $unmuted );
		$this->assertSame( 'settings', $unmuted[0][1] );
		$this->assertSame( 'twentytwentyfive', $unmuted[0][0]->get_key() );
	}

	/**
	 * The option is not autoloaded.
	 */
	public function test_the_option_is_not_autoloaded() {
		sc_wpun_mutes()->mute( 'plugin', 'a/a.php' );

		$this->assertNotContains( 'sc_wpun_muted', array_keys( wp_load_alloptions( true ) ) );
	}

	/**
	 * Refusals.
	 */
	public function test_refusals() {
		$store = sc_wpun_mutes();

		$this->assertWPError( $store->mute( 'core', 'core' ) );
		$this->assertWPError( $store->mute( 'nonsense', 'x' ) );
		$this->assertWPError( $store->mute( 'plugin', '' ) );
		$this->assertWPError( $store->mute( 'plugin', 'a/a.php', '' ) );
		$this->assertWPError( $store->unmute( 'plugin', 'a/a.php' ), 'Not muted.' );
		$this->assertSame( 'sc_wpun_mute_core', $store->mute( 'core', 'core' )->get_error_code() );
		$this->assertSame( array(), $store->all() );
	}

	/**
	 * Muting a muted item replaces the mute and fires again.
	 */
	public function test_muting_again_replaces_the_mute() {
		$muted = &$this->record( 'sc_wpun_item_muted' );

		sc_wpun_mutes()->mute( 'plugin', 'a/a.php', '1.5' );
		sc_wpun_mutes()->mute( 'plugin', 'a/a.php' );

		$this->assertCount( 1, sc_wpun_mutes()->all() );
		$this->assertTrue( sc_wpun_mutes()->get( 'plugin', 'a/a.php' )->is_always() );
		$this->assertCount( 2, $muted );
	}

	/**
	 * Code mutes apply, are marked, and cannot be changed or removed.
	 */
	public function test_code_mutes() {
		add_filter(
			'sc_wpun_mutes',
			function ( $mutes ) {
				$mutes[] = new Mute(
					array(
						'type' => 'plugin',
						'key'  => 'code/code.php',
					)
				);
				$mutes[] = new Mute(
					array(
						'type' => 'core',
						'key'  => 'core',
					)
				);
				$mutes[] = new Mute(
					array(
						'type' => 'nonsense',
						'key'  => 'x',
					)
				);
				$mutes[] = 'junk';
				return $mutes;
			}
		);

		$all = sc_wpun_mutes()->all();

		$this->assertCount( 1, $all, 'Core, unregistered types and junk are dropped.' );
		$this->assertTrue( $all[0]->is_from_code() );
		$this->assertTrue( sc_wpun_mutes()->is_muted( $this->item( 'plugin', 'code/code.php' ) ) );
		$this->assertWPError( sc_wpun_mutes()->unmute( 'plugin', 'code/code.php' ) );
		$this->assertWPError( sc_wpun_mutes()->mute( 'plugin', 'code/code.php' ) );
	}

	/**
	 * A code mute replaces the stored one of the same item, and the later of two wins.
	 */
	public function test_a_code_mute_replaces_a_stored_one() {
		sc_wpun_mutes()->mute( 'plugin', 'a/a.php' );
		add_filter(
			'sc_wpun_mutes',
			function ( $mutes ) {
				$mutes[] = new Mute(
					array(
						'type'  => 'plugin',
						'key'   => 'a/a.php',
						'until' => '1.0',
					)
				);
				$mutes[] = new Mute(
					array(
						'type'  => 'plugin',
						'key'   => 'a/a.php',
						'until' => '2.0',
					)
				);
				return $mutes;
			}
		);

		$mute = sc_wpun_mutes()->get( 'plugin', 'a/a.php' );

		$this->assertTrue( $mute->is_from_code() );
		$this->assertSame( '2.0', $mute->get_until() );
		$this->assertCount( 1, sc_wpun_mutes()->all() );
	}

	/**
	 * A filter cannot hide a stored mute.
	 */
	public function test_a_filter_cannot_hide_a_stored_mute() {
		sc_wpun_mutes()->mute( 'plugin', 'a/a.php' );
		add_filter( 'sc_wpun_mutes', '__return_empty_array' );

		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'a/a.php' ) );
		$this->assertFalse( sc_wpun_mutes()->get( 'plugin', 'a/a.php' )->is_from_code() );
		$this->assertTrue( sc_wpun_mutes()->unmute( 'plugin', 'a/a.php' ) );
	}

	/**
	 * A WP_Error from the pre-mute filter refuses, and so does junk.
	 */
	public function test_pre_mute_refuses() {
		$muted = &$this->record( 'sc_wpun_item_muted' );
		add_filter(
			'sc_wpun_pre_mute',
			function ( $mute, $source ) {
				return 'refuse' === $source ? new WP_Error( 'my_policy', 'No.' ) : ( 'junk' === $source ? 'junk' : $mute );
			},
			10,
			2
		);

		$error = sc_wpun_mutes()->mute( 'plugin', 'a/a.php', null, 'refuse' );
		$this->assertWPError( $error );
		$this->assertSame( 'my_policy', $error->get_error_code() );
		$this->assertWPError( sc_wpun_mutes()->mute( 'plugin', 'a/a.php', null, 'junk' ) );
		$this->assertSame( array(), sc_wpun_mutes()->all() );
		$this->assertCount( 0, $muted );
		$this->assertInstanceOf( Mute::class, sc_wpun_mutes()->mute( 'plugin', 'a/a.php' ) );
	}

	/**
	 * The pre-mute filter can change the mute, but not the item, and cannot turn a refusal into a mute.
	 */
	public function test_pre_mute_cannot_mute_something_else() {
		$replacement = null;
		add_filter(
			'sc_wpun_pre_mute',
			function () use ( &$replacement ) {
				return $replacement;
			}
		);

		$replacement = new Mute(
			array(
				'type' => 'plugin',
				'key'  => 'other/other.php',
			)
		);
		$this->assertWPError( sc_wpun_mutes()->mute( 'plugin', 'a/a.php' ) );

		$replacement = new Mute(
			array(
				'type'  => 'plugin',
				'key'   => 'a/a.php',
				'until' => '3.0',
			)
		);
		$this->assertInstanceOf( Mute::class, sc_wpun_mutes()->mute( 'plugin', 'a/a.php' ), 'Same item, changed mute.' );
		$this->assertSame( '3.0', sc_wpun_mutes()->get( 'plugin', 'a/a.php' )->get_until() );

		$replacement = new Mute(
			array(
				'type' => 'core',
				'key'  => 'core',
			)
		);
		$this->assertWPError( sc_wpun_mutes()->mute( 'core', 'core' ), 'A refusal stays one.' );
		$replacement = new Mute(
			array(
				'type' => 'nonsense',
				'key'  => 'x',
			)
		);
		$this->assertWPError( sc_wpun_mutes()->mute( 'nonsense', 'x' ) );
	}

	/**
	 * The pre-unmute filter refuses.
	 */
	public function test_pre_unmute_refuses() {
		sc_wpun_mutes()->mute( 'plugin', 'a/a.php' );
		$unmuted = &$this->record( 'sc_wpun_item_unmuted' );
		add_filter(
			'sc_wpun_pre_unmute',
			function ( $allow, $mute, $source ) {
				return 'ui' === $source ? new WP_Error( 'my_policy', 'No.' ) : $allow;
			},
			10,
			3
		);

		$this->assertSame( 'my_policy', sc_wpun_mutes()->unmute( 'plugin', 'a/a.php', 'ui' )->get_error_code() );
		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'a/a.php' ) );
		$this->assertCount( 0, $unmuted );
		$this->assertTrue( sc_wpun_mutes()->unmute( 'plugin', 'a/a.php' ) );
	}

	/**
	 * Anything but true from the pre-unmute filter refuses, with a message of its own.
	 */
	public function test_pre_unmute_refuses_with_anything_but_true() {
		sc_wpun_mutes()->mute( 'plugin', 'a/a.php' );
		add_filter( 'sc_wpun_pre_unmute', '__return_false' );

		$result = sc_wpun_mutes()->unmute( 'plugin', 'a/a.php' );

		$this->assertWPError( $result );
		$this->assertSame( 'sc_wpun_unmute_refused', $result->get_error_code() );
		$this->assertSame( 'Removing the mute was refused.', $result->get_error_message() );
		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'a/a.php' ) );
	}

	/**
	 * A skip mute is hidden once a newer version is offered, and pruned on the next write.
	 */
	public function test_an_ended_skip_mute_is_hidden_and_pruned() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '1.5' );
		sc_wpun_mutes()->mute( 'plugin', 'b/b.php' );

		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '1.5' ) ) );
		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ), 'Equal version: still in effect.' );

		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '1.6' ) ) );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
		$this->assertCount( 1, sc_wpun_mutes()->all() );
		$this->assertArrayHasKey( 'hello.php', sc_wpun()->network_context()->get_option( 'sc_wpun_muted' )['plugin'], 'Reading does not write.' );
		$this->assertWPError( sc_wpun_mutes()->unmute( 'plugin', 'hello.php' ), 'It is not muted any more.' );

		sc_wpun_mutes()->mute( 'plugin', 'c/c.php' );
		$this->assertArrayNotHasKey( 'hello.php', sc_wpun()->network_context()->get_option( 'sc_wpun_muted' )['plugin'] );
	}

	/**
	 * A skip mute for a version that a newer one already replaced would end at once, so it is refused: nothing is
	 * stored and nothing fires. Also when the pre-mute filter lowers the version. The offered version, always and a
	 * snooze still save.
	 */
	public function test_a_skip_mute_for_a_superseded_version_is_refused() {
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '2.0' ) ) );
		$muted = 0;
		add_action(
			'sc_wpun_item_muted',
			static function () use ( &$muted ) {
				++$muted;
			}
		);

		$result = sc_wpun_mutes()->mute( 'plugin', 'hello.php', '1.0' );
		$this->assertWPError( $result );
		$this->assertSame( 'sc_wpun_mute_superseded', $result->get_error_code() );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
		$this->assertSame( 0, $muted );

		add_filter(
			'sc_wpun_pre_mute',
			static function ( $mute, $source ) {
				return 'lower' === $source ? new Mute( array( 'until' => '1.0' ) + $mute->to_array() ) : $mute;
			},
			10,
			2
		);
		$this->assertSame( 'sc_wpun_mute_superseded', sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0', 'lower' )->get_error_code() );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
		$this->assertSame( 0, $muted );

		$this->assertInstanceOf( Mute::class, sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0' ), 'The offered version.' );
		$this->assertInstanceOf( Mute::class, sc_wpun_mutes()->mute( 'plugin', 'hello.php' ), 'Always.' );
		$this->assertInstanceOf( Mute::class, sc_wpun_mutes()->mute( 'plugin', 'hello.php', null, 'api', time() + HOUR_IN_SECONDS ), 'A snooze.' );
		$this->assertSame( 3, $muted );
		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
	}

	/**
	 * A version another updater stores as a number counts, as it does for the update check.
	 */
	public function test_a_numeric_offered_version_ends_a_skip_mute() {
		list( $theme ) = array_keys( wp_get_themes() );
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => 2.1 ) ), array( $theme => array( 'new_version' => 5 ) ) );
		$store = new Mute_Store();

		$store->mute( 'plugin', 'hello.php', '2.0' );
		$store->mute( 'theme', $theme, '4.0' );
		$this->assertNull( $store->get( 'plugin', 'hello.php' ), 'A newer version ends a "skip this version" mute.' );
		$this->assertNull( $store->get( 'theme', $theme ) );
	}

	/**
	 * Deleting a plugin or theme removes its mute, but only when it was deleted.
	 */
	public function test_deleting_removes_the_mute() {
		sc_wpun_mutes()->mute( 'plugin', 'a/a.php' );
		sc_wpun_mutes()->mute( 'theme', 'gone' );
		$unmuted = &$this->record( 'sc_wpun_item_unmuted' );
		$pre     = &$this->record( 'sc_wpun_pre_unmute' );

		do_action( 'deleted_plugin', 'a/a.php', false );
		do_action( 'deleted_theme', 'gone', false );
		$this->assertCount( 2, sc_wpun_mutes()->all(), 'Not deleted.' );

		do_action( 'deleted_plugin', 'a/a.php', true );
		do_action( 'deleted_theme', 'gone', true );
		$this->assertSame( array(), sc_wpun_mutes()->all() );
		$this->assertCount( 2, $unmuted );
		$this->assertSame( 'deleted', $unmuted[0][1] );
		$this->assertSame( 'a/a.php', $unmuted[0][0]->get_key() );
		$this->assertCount( 0, $pre );
	}

	/**
	 * Deleting a plugin or theme that was never muted changes nothing and announces nothing.
	 */
	public function test_deleting_something_never_muted_changes_nothing() {
		sc_wpun_mutes()->mute( 'plugin', 'a/a.php' );
		$unmuted = &$this->record( 'sc_wpun_item_unmuted' );

		do_action( 'deleted_plugin', 'other/other.php', true );
		do_action( 'deleted_theme', 'other-theme', true );

		$this->assertCount( 1, sc_wpun_mutes()->all() );
		$this->assertCount( 0, $unmuted );
	}

	// Snoozes (#346).

	/**
	 * Put a stored mute row straight into the option, to control the time.
	 *
	 * @param string      $key     Plugin file.
	 * @param int|null    $expires Expiry.
	 * @param string|null $until   Version.
	 */
	private function put( $key, $expires, $until = null ) {
		$option = (array) sc_wpun()->network_context()->get_option( 'sc_wpun_muted' );
		$row    = array(
			'until' => $until,
			'time'  => 1,
			'user'  => 0,
		);
		if ( null !== $expires ) {
			$row['expires'] = $expires;
		}
		$option['plugin'][ $key ] = $row;
		sc_wpun()->network_context()->update_option( 'sc_wpun_muted', $option );
	}

	/**
	 * A snooze stores and reloads its expiry and source.
	 */
	public function test_a_snooze_is_stored_with_expiry_and_source() {
		$expires = time() + HOUR_IN_SECONDS;
		$mute    = sc_wpun_mutes()->mute( 'plugin', 'a/a.php', null, 'cli', $expires );

		$this->assertInstanceOf( Mute::class, $mute );
		$this->assertSame( $expires, $mute->get_expires() );
		$this->assertSame( 'cli', $mute->get_source() );

		$row = sc_wpun()->network_context()->get_option( 'sc_wpun_muted' )['plugin']['a/a.php'];
		$this->assertSame( $expires, $row['expires'] );
		$this->assertSame( 'cli', $row['source'] );

		$loaded = sc_wpun_mutes()->get( 'plugin', 'a/a.php' );
		$this->assertSame( $expires, $loaded->get_expires() );
		$this->assertSame( 'cli', $loaded->get_source() );
	}

	/**
	 * The four-argument call stores no expiry, and old rows have no keys.
	 */
	public function test_old_calls_and_old_rows() {
		$mute = sc_wpun_mutes()->mute( 'plugin', 'a/a.php', '2.0', 'ui' );
		$this->assertNull( $mute->get_expires() );
		$this->assertArrayNotHasKey( 'expires', sc_wpun()->network_context()->get_option( 'sc_wpun_muted' )['plugin']['a/a.php'] );

		sc_wpun()->network_context()->update_option(
			'sc_wpun_muted',
			array(
				'plugin' => array(
					'old/old.php' => array(
						'until' => null,
						'time'  => 5,
						'user'  => 2,
					),
				),
			)
		);
		$old = sc_wpun_mutes()->get( 'plugin', 'old/old.php' );
		$this->assertNull( $old->get_expires() );
		$this->assertSame( '', $old->get_source() );
	}

	/**
	 * A time that is not in the future is refused.
	 */
	public function test_a_past_or_present_expiry_is_refused() {
		$this->assertSame( 'sc_wpun_mute_expired', sc_wpun_mutes()->mute( 'plugin', 'a/a.php', null, 'api', time() - 10 )->get_error_code() );
		$this->assertWPError( sc_wpun_mutes()->mute( 'plugin', 'a/a.php', null, 'api', time() ) );
		$this->assertSame( array(), sc_wpun_mutes()->all() );
	}

	/**
	 * The pre-mute filter can cap a snooze, and cannot make it past.
	 */
	public function test_pre_mute_caps_a_snooze_and_cannot_expire_it() {
		$latest = time() + DAY_IN_SECONDS;
		add_filter(
			'sc_wpun_pre_mute',
			function ( $mute, $source ) use ( $latest ) {
				if ( 'past' === $source ) {
					return new Mute(
						array(
							'type'    => $mute->get_type(),
							'key'     => $mute->get_key(),
							'expires' => time() - 5,
						)
					);
				}
				if ( $mute->get_expires() > $latest ) {
					return new Mute(
						array(
							'type'    => $mute->get_type(),
							'key'     => $mute->get_key(),
							'time'    => $mute->get_time(),
							'source'  => $mute->get_source(),
							'expires' => $latest,
						)
					);
				}
				return $mute;
			},
			10,
			2
		);

		$capped = sc_wpun_mutes()->mute( 'plugin', 'a/a.php', null, 'cli', time() + 30 * DAY_IN_SECONDS );
		$this->assertSame( $latest, $capped->get_expires() );
		$this->assertSame( $latest, sc_wpun_mutes()->get( 'plugin', 'a/a.php' )->get_expires() );

		$this->assertSame( 'sc_wpun_mute_expired', sc_wpun_mutes()->mute( 'plugin', 'b/b.php', null, 'past', time() + 100 )->get_error_code() );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'b/b.php' ) );
	}

	/**
	 * Mutes set in code keep their expiry and source.
	 */
	public function test_code_mutes_keep_expires_and_source() {
		$expires = time() + HOUR_IN_SECONDS;
		add_filter(
			'sc_wpun_mutes',
			function ( $mutes ) use ( $expires ) {
				$mutes[] = new Mute(
					array(
						'type'    => 'plugin',
						'key'     => 'code/code.php',
						'expires' => $expires,
						'source'  => 'api',
					)
				);
				return $mutes;
			}
		);

		$mute = sc_wpun_mutes()->get( 'plugin', 'code/code.php' );
		$this->assertTrue( $mute->is_from_code() );
		$this->assertSame( $expires, $mute->get_expires() );
		$this->assertSame( 'api', $mute->get_source() );
	}

	/**
	 * An expired snooze is hidden, still found, and pruned on the next write.
	 */
	public function test_an_expired_snooze_is_hidden_found_and_pruned() {
		$this->put( 'gone/gone.php', time() - 5 );
		$this->put( 'live/live.php', time() + 1000 );

		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'gone/gone.php' ) );
		$this->assertCount( 1, sc_wpun_mutes()->all() );
		$this->assertNotNull( sc_wpun_mutes()->find( 'plugin', 'gone/gone.php' ) );
		$this->assertArrayHasKey( 'gone/gone.php', sc_wpun()->network_context()->get_option( 'sc_wpun_muted' )['plugin'], 'Reading does not write.' );
		$this->assertWPError( sc_wpun_mutes()->unmute( 'plugin', 'gone/gone.php' ) );

		sc_wpun_mutes()->mute( 'plugin', 'c/c.php' );
		$option = sc_wpun()->network_context()->get_option( 'sc_wpun_muted' );
		$this->assertArrayNotHasKey( 'gone/gone.php', $option['plugin'] );
		$this->assertArrayHasKey( 'live/live.php', $option['plugin'] );
	}

	/**
	 * The item is not muted once the expiry has passed, before any clean-up.
	 */
	public function test_is_muted_before_and_after_the_expiry() {
		$item = $this->item( 'plugin', 'a/a.php' );

		$this->put( 'a/a.php', time() + 1000 );
		$this->assertTrue( sc_wpun_mutes()->is_muted( $item ) );

		$this->put( 'a/a.php', time() );
		$this->assertFalse( sc_wpun_mutes()->is_muted( $item ), 'At the expiry it has ended.' );

		$this->put( 'a/a.php', time() - 1000 );
		$this->assertFalse( sc_wpun_mutes()->is_muted( $item ) );
	}

	/**
	 * With a version bound and an expiry, whichever comes first ends the mute.
	 */
	public function test_a_version_bound_and_an_expiry_end_at_whichever_is_first() {
		$item = $this->item( 'plugin', 'hello.php', '1.5' );

		$this->put( 'hello.php', time() + 1000, '1.5' );
		$this->assertTrue( sc_wpun_mutes()->is_muted( $item ) );

		$this->assertFalse( sc_wpun_mutes()->is_muted( $this->item( 'plugin', 'hello.php', '1.6' ) ), 'The version ends it first.' );

		$this->put( 'hello.php', time() - 1, '1.5' );
		$this->assertFalse( sc_wpun_mutes()->is_muted( $item ), 'The time ends it first.' );

		$this->put( 'hello.php', time() + 1000, '1.5' );
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '1.6' ) ) );
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '1.5' ) ) );
		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'hello.php' ) );
	}

	/**
	 * The snooze lengths and their filter.
	 */
	public function test_snooze_durations() {
		$this->assertSame( array( DAY_IN_SECONDS, WEEK_IN_SECONDS, 30 * DAY_IN_SECONDS ), array_keys( Mute_Store::snooze_durations() ) );
		$this->assertSame( array( '1 day', '1 week', '30 days' ), array_values( Mute_Store::snooze_durations() ) );

		add_filter(
			'sc_wpun_snooze_durations',
			function ( $durations ) {
				$durations[ 4 * HOUR_IN_SECONDS ] = '4 hours';
				$durations[0]                     = 'zero';
				$durations[-5]                    = 'negative';
				$durations[99]                    = '';
				$durations[98]                    = 5;
				$durations['soon']                = 'text key';
				return $durations;
			}
		);
		$this->assertSame( array( DAY_IN_SECONDS, WEEK_IN_SECONDS, 30 * DAY_IN_SECONDS, 4 * HOUR_IN_SECONDS ), array_keys( Mute_Store::snooze_durations() ) );
		$this->assertSame( '4 hours', Mute_Store::snooze_durations()[ 4 * HOUR_IN_SECONDS ] );

		add_filter( 'sc_wpun_snooze_durations', '__return_null', 20 );
		$this->assertSame( array(), Mute_Store::snooze_durations() );
	}

	/**
	 * The source labels and their filter.
	 */
	public function test_source_labels() {
		$this->assertSame( 'Plugins screen', Mute_Store::source_label( 'plugins_screen' ) );
		$this->assertSame( 'Muted tab', Mute_Store::source_label( 'settings' ) );
		$this->assertSame( 'WP-CLI', Mute_Store::source_label( 'cli' ) );
		$this->assertSame( 'Code', Mute_Store::source_label( 'api' ) );
		$this->assertSame( '', Mute_Store::source_label( '' ) );
		$this->assertSame( 'helpdesk', Mute_Store::source_label( 'helpdesk' ) );

		add_filter(
			'sc_wpun_mute_source_label',
			function ( $label, $source ) {
				return 'helpdesk' === $source ? 'Helpdesk' : ( 'cli' === $source ? array() : $label );
			},
			10,
			2
		);
		$this->assertSame( 'Helpdesk', Mute_Store::source_label( 'helpdesk' ) );
		$this->assertSame( 'WP-CLI', Mute_Store::source_label( 'cli' ), 'A bad value keeps the default.' );
		$this->assertSame( 'Code', Mute_Store::source_label( 'api' ) );
	}

	/**
	 * Mute::to_array() gives back what the constructor takes, so a copy keeps every field.
	 */
	public function test_mute_to_array_round_trips() {
		$mute = new Mute(
			array(
				'type'      => 'plugin',
				'key'       => 'hello.php',
				'until'     => '2.0',
				'time'      => 1700000000,
				'user'      => 7,
				'from_code' => true,
				'expires'   => 1900000000,
				'source'    => 'cli',
			)
		);

		$this->assertSame( array( 'type', 'key', 'until', 'time', 'user', 'from_code', 'expires', 'source' ), array_keys( $mute->to_array() ) );
		$this->assertEquals( $mute, new Mute( $mute->to_array() ) );

		$copy = new Mute( array( 'expires' => 1800000000 ) + $mute->to_array() );
		$this->assertSame( 1800000000, $copy->get_expires() );
		$this->assertSame( 'cli', $copy->get_source() );
		$this->assertTrue( $copy->is_from_code() );
		$this->assertSame( '2.0', $copy->get_until() );
	}

	/**
	 * The time and the user are whole numbers, never below zero, and 0 when missing or not a number.
	 */
	public function test_time_and_user_are_whole_numbers_from_zero() {
		$read = function ( array $data ) {
			return $this->run_failing_on_deprecation(
				static function () use ( $data ) {
					$mute = new Mute(
						array(
							'type' => 'plugin',
							'key'  => 'a',
						) + $data
					); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
					return array( $mute->get_time(), $mute->get_user_id() );
				}
			);
		};

		$this->assertSame( array( 0, 0 ), $read( array() ), 'Missing.' );
		$this->assertSame(
			array( 0, 0 ),
			$read(
				array(
					'time' => 'soon',
					'user' => 'me',
				)
			),
			'Not numbers.'
		);
		$this->assertSame(
			array( 0, 0 ),
			$read(
				array(
					'time' => -5,
					'user' => -3,
				)
			),
			'Below zero.'
		);
		$this->assertSame(
			array( 12, 7 ),
			$read(
				array(
					'time' => '12.9',
					'user' => 7.9,
				)
			),
			'A fraction is cut.'
		);
		$this->assertSame(
			array( 1700000000, 4 ),
			$read(
				array(
					'time' => '1700000000',
					'user' => '4',
				)
			)
		);
	}

	/**
	 * A stored mute with no time and no user has 0 for both.
	 */
	public function test_a_stored_mute_without_time_and_user_has_zero() {
		sc_wpun()->network_context()->update_option( 'sc_wpun_muted', array( 'plugin' => array( 'a/a.php' => array( 'until' => null ) ) ) );

		$mute = sc_wpun_mutes()->get( 'plugin', 'a/a.php' );

		$this->assertSame( 0, $mute->get_time() );
		$this->assertSame( 0, $mute->get_user_id() );
	}

	/**
	 * Junk in the option, before a good mute, does not stop the mutes after it from being read.
	 */
	public function test_junk_in_the_option_does_not_hide_the_mutes_after_it() {
		sc_wpun()->network_context()->update_option(
			'sc_wpun_muted',
			array(
				'core'   => array( 'core' => array( 'until' => null ) ),
				'plugin' => array(
					'junk/junk.php' => 'junk',
					'empty/e.php'   => array( 'until' => '' ),
					'ok/ok.php'     => array( 'until' => null ),
				),
			)
		);

		$all = sc_wpun_mutes()->all();

		$this->assertCount( 1, $all );
		$this->assertSame( 'ok/ok.php', $all[0]->get_key() );
	}

	/**
	 * Values a filter adds that are not mutes, or are for core or an unknown type, do not stop the mutes after them.
	 */
	public function test_code_mutes_after_a_dropped_value_are_kept() {
		add_filter(
			'sc_wpun_mutes',
			function ( $mutes ) {
				$mutes[] = 'junk';
				$mutes[] = new Mute(
					array(
						'type' => 'core',
						'key'  => 'core',
					)
				);
				$mutes[] = new Mute(
					array(
						'type' => 'nonsense',
						'key'  => 'x',
					)
				);
				$mutes[] = new Mute(
					array(
						'type' => 'plugin',
						'key'  => 'code/code.php',
					)
				);
				return $mutes;
			}
		);

		$all = sc_wpun_mutes()->all();

		$this->assertCount( 1, $all );
		$this->assertSame( 'code/code.php', $all[0]->get_key() );
	}

	/**
	 * The filter is given the stored mutes as a list.
	 */
	public function test_the_filter_gets_the_stored_mutes_as_a_list() {
		sc_wpun_mutes()->mute( 'plugin', 'a/a.php' );
		sc_wpun_mutes()->mute( 'plugin', 'b/b.php' );
		$seen = null;
		add_filter(
			'sc_wpun_mutes',
			function ( $mutes ) use ( &$seen ) {
				$seen = $mutes;
				return $mutes;
			}
		);

		sc_wpun_mutes()->all();

		$this->assertSame( array( 0, 1 ), array_keys( $seen ) );
	}

	/**
	 * Two types whose names run into the key of the other are still two mutes.
	 */
	public function test_items_of_two_types_with_joined_names_that_match_are_two_mutes() {
		add_filter(
			'sc_wpun_item_types',
			function ( $types ) {
				$types['pluginx'] = 'Plugin X';
				return $types;
			}
		);

		sc_wpun_mutes()->mute( 'plugin', 'xa' );
		sc_wpun_mutes()->mute( 'pluginx', 'a' );
		sc_wpun_mutes()->mute( 'theme', 'same' );
		sc_wpun_mutes()->mute( 'plugin', 'same' );

		$this->assertCount( 4, sc_wpun_mutes()->all() );
		$this->assertNotNull( sc_wpun_mutes()->get( 'plugin', 'xa' ) );
		$this->assertNotNull( sc_wpun_mutes()->get( 'pluginx', 'a' ) );
	}

	/**
	 * Each refusal says why, with its own code.
	 */
	public function test_refusals_have_their_own_codes() {
		$store = sc_wpun_mutes();
		sc_wpun()->network_context()->delete_option( 'sc_wpun_muted' );
		add_filter(
			'sc_wpun_mutes',
			static function ( $mutes ) {
				$mutes[] = new Mute(
					array(
						'type' => 'plugin',
						'key'  => 'code/code.php',
					)
				);
				return $mutes;
			}
		);

		$this->assertSame( 'sc_wpun_mute_unknown_type', $store->mute( 'nonsense', 'x' )->get_error_code() );
		$this->assertSame( 'sc_wpun_mute_empty_key', $store->mute( 'plugin', '' )->get_error_code() );
		$this->assertSame( 'sc_wpun_mute_empty_version', $store->mute( 'plugin', 'a/a.php', '' )->get_error_code() );
		$this->assertSame( 'sc_wpun_mute_from_code', $store->mute( 'plugin', 'code/code.php' )->get_error_code() );
		$this->assertSame( 'sc_wpun_mute_expired', $store->mute( 'plugin', 'a/a.php', null, 'cli', time() - 5 )->get_error_code() );
	}

	/**
	 * An end time that is now or past is refused before the filter can change the mute.
	 */
	public function test_an_end_time_now_or_past_is_refused_before_the_filter() {
		add_filter(
			'sc_wpun_pre_mute',
			static function () {
				return new Mute(
					array(
						'type' => 'plugin',
						'key'  => 'a/a.php',
					)
				);
			}
		);

		foreach ( array( time(), time() - 100 ) as $expires ) {
			$result = sc_wpun_mutes()->mute( 'plugin', 'a/a.php', null, 'cli', $expires );
			$this->assertWPError( $result );
			$this->assertSame( 'sc_wpun_mute_expired', $result->get_error_code() );
		}
		$this->assertNull( sc_wpun_mutes()->get( 'plugin', 'a/a.php' ) );
	}

	/**
	 * What the pre-mute filter returns is stored as a mute of this site, whatever it says about its origin.
	 */
	public function test_a_mute_from_the_filter_is_not_marked_as_from_code() {
		add_filter(
			'sc_wpun_pre_mute',
			static function () {
				return new Mute(
					array(
						'type'      => 'plugin',
						'key'       => 'a/a.php',
						'from_code' => true,
					)
				);
			}
		);

		$mute = sc_wpun_mutes()->mute( 'plugin', 'a/a.php' );

		$this->assertFalse( $mute->is_from_code() );
		$this->assertTrue( sc_wpun_mutes()->unmute( 'plugin', 'a/a.php' ), 'It can be removed again.' );
	}

	/**
	 * A store made with a context reads that context's option.
	 */
	public function test_the_store_reads_through_the_context_it_is_given() {
		$context = new class() extends \WPUN\Network_Context {
			/**
			 * A stored option of its own.
			 *
			 * @param string $name Option name.
			 * @return mixed
			 */
			public function read( string $name ) {
				return array( 'plugin' => array( 'ctx/ctx.php' => array( 'until' => null ) ) );
			}
		};

		$all = ( new Mute_Store( $context ) )->all();

		$this->assertCount( 1, $all );
		$this->assertSame( 'ctx/ctx.php', $all[0]->get_key() );
	}

	/**
	 * Lengths whose seconds are text that only looks like a whole number are dropped.
	 */
	public function test_snooze_lengths_that_are_not_whole_numbers_are_dropped() {
		add_filter(
			'sc_wpun_snooze_durations',
			function ( $durations ) {
				$durations['1.5'] = 'fraction';
				$durations[' 7']  = 'space';
				return $durations;
			}
		);

		$this->assertSame( array( DAY_IN_SECONDS, WEEK_IN_SECONDS, 30 * DAY_IN_SECONDS ), array_keys( Mute_Store::snooze_durations() ) );
	}
}
