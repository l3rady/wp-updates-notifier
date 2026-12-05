<?php
/**
 * Mutes in the update check (#82).
 *
 * @package wp-updates-notifier
 */

use WPUN\Channel_Instance;

/**
 * Muted items are left out of messages but still count as waiting.
 */
class Test_Mutes_Check extends WPUN_Test_Case {

	/**
	 * Fresh settings, no mutes, no ended-mute listeners.
	 */
	public function set_up() {
		parent::set_up();

		$this->save_settings();
		sc_wpun()->network_context()->delete_option( 'sc_wpun_muted' );
		sc_wpun()->network_context()->delete_option( 'sc_wpun_state' );
	}

	/**
	 * Run a check with the plugin (and optionally a theme) waiting.
	 *
	 * @param string      $plugin_version Plugin version waiting, or empty for none.
	 * @param string|null $theme          Theme stylesheet waiting, or null.
	 * @param string      $theme_version  Theme version.
	 */
	private function check( $plugin_version = '2.0', $theme = null, $theme_version = '5.0' ) {
		$plugins = '' === $plugin_version ? array() : array( 'hello.php' => array( 'new_version' => $plugin_version ) );
		$themes  = null === $theme ? array() : array( $theme => array( 'new_version' => $theme_version ) );
		$this->set_updates( null, $plugins, $themes );
		sc_wpun()->update_checker()->do_update_check();
	}

	/**
	 * Count calls of an action.
	 *
	 * @param string $hook Action.
	 * @return array Reference to the calls.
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

	/**
	 * A plugin and a theme muted always go to nobody and are not recorded.
	 */
	public function test_always_muted_plugin_and_theme_are_not_sent() {
		$theme = array_keys( wp_get_themes() )[0];
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		sc_wpun_mutes()->mute( 'theme', $theme );

		$this->check( '2.0', $theme );

		$this->assertSame( 0, $this->sent_mail_count() );
		$this->assertSame( '', $this->notified_version( 'plugin', 'hello.php' ) );
		$this->assertSame( '', $this->notified_version( 'theme', $theme ) );
		$this->assertArrayNotHasKey( 'ended_mutes', $this->stored_state() );
	}

	/**
	 * What was notified before the mute survives it, so unmuting does not send it again.
	 */
	public function test_unmuting_does_not_resend_what_was_notified() {
		$this->check( '2.0' );
		$this->assertSame( 1, $this->sent_mail_count() );

		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$this->check( '2.0' );
		$this->assertSame( '2.0', $this->notified_version( 'plugin', 'hello.php' ), 'History kept while muted.' );

		sc_wpun_mutes()->unmute( 'plugin', 'hello.php' );
		$this->check( '2.0' );
		$this->assertSame( 1, $this->sent_mail_count() );
	}

	/**
	 * An item never notified is sent on the next check after unmuting.
	 */
	public function test_unmuting_sends_what_was_never_notified() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$this->check( '2.0' );
		$this->assertSame( 0, $this->sent_mail_count() );

		sc_wpun_mutes()->unmute( 'plugin', 'hello.php' );
		$this->check( '2.0' );

		$this->assertSame( 1, $this->sent_mail_count() );
		$this->assertSame( '2.0', $this->notified_version( 'plugin', 'hello.php' ) );
	}

	/**
	 * A skip mute holds for equal and older offered versions and ends for a newer one, which is sent.
	 */
	public function test_skip_this_version() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0' );

		$this->check( '2.0' );
		$this->check( '1.9' );
		$this->assertSame( 0, $this->sent_mail_count() );

		$this->check( '2.1' );
		$this->assertSame( 1, $this->sent_mail_count() );
		$this->assertSame( '2.1', $this->notified_version( 'plugin', 'hello.php' ) );
	}

	/**
	 * Version comparison edge cases through the check.
	 */
	public function test_skip_version_edge_cases() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '1.9' );
		$this->check( '1.10' );
		$this->assertSame( 1, $this->sent_mail_count(), '1.10 is newer than 1.9.' );

		sc_wpun()->network_context()->delete_option( 'sc_wpun_state' );
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0' );
		$this->check( '2.0.0' );
		$this->assertSame( 2, $this->sent_mail_count(), '2.0.0 is newer than 2.0, so the mute ends.' );
	}

	/**
	 * The ended action fires once, after the state is saved, and not again.
	 */
	public function test_mute_ended_fires_once() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0' );
		$ended = &$this->record( 'sc_wpun_mute_ended' );

		$this->check( '2.0' );
		$this->assertCount( 0, $ended );

		$this->check( '2.1' );
		$this->check( '2.1' );
		$this->check( '2.2' );

		$this->assertCount( 1, $ended );
		$this->assertSame( '2.0', $ended[0][0]->get_until() );
		$this->assertSame( 'hello.php', $ended[0][1]->get_key() );
		$this->assertSame( '2.1', $ended[0][1]->get_new_version() );
		$this->assertSame( 'version', $ended[0][2] );
		$this->assertSame( array( 'plugin' => array( 'hello.php' => '2.0' ) ), $this->stored_state()['ended_mutes'] );
	}

	/**
	 * A dry run never fires the ended action nor records it.
	 */
	public function test_dry_run_does_not_fire_mute_ended() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0' );
		$ended = &$this->record( 'sc_wpun_mute_ended' );
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '2.1' ) ) );

		sc_wpun()->update_checker()->run_check( 'cli', true );
		$this->assertCount( 0, $ended );
		$this->assertArrayNotHasKey( 'ended_mutes', $this->stored_state() );

		sc_wpun()->update_checker()->run_check( 'cli' );
		$this->assertCount( 1, $ended );
	}

	/**
	 * Recorded ended mutes are dropped once the mute is gone or changed.
	 */
	public function test_ended_records_are_pruned() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.0' );
		$this->check( '2.1' );
		$this->assertArrayHasKey( 'ended_mutes', $this->stored_state() );

		sc_wpun_mutes()->mute( 'plugin', 'hello.php', '2.1' );
		$this->check( '2.1' );
		$this->assertArrayNotHasKey( 'ended_mutes', $this->stored_state(), 'Changed mute: forgotten.' );
	}

	/**
	 * Reminders leave muted items out.
	 *
	 * @dataProvider reminder_settings
	 *
	 * @param string $remind The `remind` routing value.
	 */
	public function test_reminders_leave_muted_items_out( $remind ) {
		sc_wpun_channels()->save( new Channel_Instance( 'email', 'email', 'Email', true, array(), array( 'remind' => $remind ) ) );
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$this->check( '2.0' );
		$state                                       = $this->stored_state();
		$state['channels']['email']['last_reminder'] = time() - 3 * DAY_IN_SECONDS;
		sc_wpun()->network_context()->update_option( 'sc_wpun_state', $state );

		$this->check( '2.0' );

		$this->assertSame( 0, $this->sent_mail_count() );
	}

	/**
	 * The reminder settings that repeat items.
	 *
	 * @return array<string, array<string>>
	 */
	public static function reminder_settings() {
		return array(
			'daily'       => array( 'daily' ),
			'every check' => array( 'every_check' ),
		);
	}

	/**
	 * An item that a filter added is muted too.
	 */
	public function test_an_item_added_by_a_filter_is_muted() {
		add_filter(
			'sc_wpun_update_items',
			function ( $items ) {
				$items[] = new WPUN\Notification_Item(
					array(
						'type'        => 'plugin',
						'key'         => 'extra/extra.php',
						'name'        => 'Extra',
						'new_version' => '3.0',
					)
				);
				return $items;
			}
		);
		sc_wpun_mutes()->mute( 'plugin', 'extra/extra.php' );

		$this->check( '' );

		$this->assertSame( 0, $this->sent_mail_count() );
	}

	/**
	 * Dry runs and forced runs respect mutes.
	 */
	public function test_dry_run_and_force_respect_mutes() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '2.0' ) ) );

		$dry   = sc_wpun()->update_checker()->run_check( 'cli', true );
		$force = sc_wpun()->update_checker()->run_check( 'cli', false, true );

		$this->assertSame( array(), $dry['email']['items'] );
		$this->assertSame( 0, $this->sent_mail_count() );
		$this->assertSame( array(), $force['email']['items'] );
	}

	/**
	 * The veto receives false for a muted item and can override it.
	 */
	public function test_the_veto_sees_the_mute_and_can_override_it() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		$seen = array();
		add_filter(
			'sc_wpun_should_notify_item',
			function ( $notify, $item ) use ( &$seen ) {
				$seen[ $item->get_key() ] = $notify;
				return $notify;
			},
			10,
			2
		);
		$this->check( '2.0' );
		$this->assertFalse( $seen['hello.php'] );
		$this->assertSame( 0, $this->sent_mail_count() );

		add_filter( 'sc_wpun_should_notify_item', '__return_true', 20 );
		$this->check( '2.0' );
		$this->assertSame( 1, $this->sent_mail_count() );
	}

	// Snoozes (#346).

	/**
	 * Put a snooze straight into the stored mutes, to control the time.
	 *
	 * @param int         $expires Expiry.
	 * @param string|null $until   Version bound.
	 */
	private function snooze( $expires, $until = null ) {
		sc_wpun()->network_context()->update_option(
			'sc_wpun_muted',
			array(
				'plugin' => array(
					'hello.php' => array(
						'until'   => $until,
						'time'    => 1,
						'user'    => 0,
						'expires' => $expires,
					),
				),
			)
		);
	}

	/**
	 * A snoozed item is not sent.
	 */
	public function test_a_snoozed_item_is_not_sent() {
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', null, 'api', time() + HOUR_IN_SECONDS );

		$this->check( '2.0' );

		$this->assertSame( 0, $this->sent_mail_count() );
		$this->assertSame( '', $this->notified_version( 'plugin', 'hello.php' ) );
	}

	/**
	 * After the snooze the waiting version is sent again, even if it was notified before.
	 */
	public function test_the_item_is_sent_again_after_the_snooze() {
		$this->check( '2.0' );
		$this->assertSame( 1, $this->sent_mail_count() );

		$this->snooze( time() + HOUR_IN_SECONDS );
		$this->check( '2.0' );
		$this->assertSame( 1, $this->sent_mail_count() );
		$this->assertSame( '2.0', $this->notified_version( 'plugin', 'hello.php' ), 'Kept while snoozed.' );
		$this->assertTrue( $this->stored_state()['channels']['email']['notified_meta']['plugin']['hello.php']['snoozed'], 'And flagged.' );

		$this->snooze( time() - 1 );
		$this->check( '2.0' );
		$this->assertSame( 2, $this->sent_mail_count() );
		$this->assertSame( '2.0', $this->notified_version( 'plugin', 'hello.php' ) );
		$this->assertArrayNotHasKey( 'snoozed', $this->stored_state()['channels']['email']['notified_meta']['plugin']['hello.php'], 'Sending clears the flag.' );

		$this->check( '2.0' );
		$this->assertSame( 2, $this->sent_mail_count(), 'Only once.' );
	}

	/**
	 * A failed send after the snooze keeps the flag, so the item is tried again.
	 */
	public function test_a_failed_send_after_the_snooze_keeps_the_flag() {
		$this->check( '2.0' );
		$this->snooze( time() + HOUR_IN_SECONDS );
		$this->check( '2.0' );
		$this->snooze( time() - 1 );

		add_filter( 'pre_wp_mail', '__return_false' );
		$this->check( '2.0' );
		$this->assertTrue( $this->stored_state()['channels']['email']['notified_meta']['plugin']['hello.php']['snoozed'] );

		remove_filter( 'pre_wp_mail', '__return_false' );
		$this->check( '2.0' );
		$this->assertSame( 2, $this->sent_mail_count() );
		$this->assertArrayNotHasKey( 'snoozed', $this->stored_state()['channels']['email']['notified_meta']['plugin']['hello.php'] );
	}

	/**
	 * The status report counts an item notified before a snooze as new once the snooze is over.
	 */
	public function test_the_status_report_marks_an_item_after_a_snooze_as_new() {
		$this->check( '2.0' );
		$this->snooze( time() + HOUR_IN_SECONDS );
		$this->check( '2.0' );
		$this->snooze( time() - 1 );

		$new = array();
		foreach ( sc_wpun()->status_report()->pending()[0]['items'] as $row ) {
			$new[ $row['key'] ] = $row['new'];
		}

		$this->assertTrue( $new['hello.php'] );
	}

	/**
	 * A snoozed item that the veto filter reports anyway is sent once, not at every check.
	 */
	public function test_a_snoozed_item_the_veto_reports_is_sent_once() {
		add_filter( 'sc_wpun_should_notify_item', '__return_true', 20 );
		$this->snooze( time() + HOUR_IN_SECONDS );

		$this->check( '2.0' );
		$this->check( '2.0' );

		$this->assertSame( 1, $this->sent_mail_count() );
		$this->assertSame( '2.0', $this->notified_version( 'plugin', 'hello.php' ) );
	}

	/**
	 * The snooze being pruned by another mute change before the check does not stop the resend.
	 */
	public function test_the_item_is_sent_again_when_the_expired_snooze_was_pruned() {
		$this->check( '2.0' );
		$this->snooze( time() + HOUR_IN_SECONDS );
		$this->check( '2.0' );
		$this->assertSame( 1, $this->sent_mail_count() );

		$this->snooze( time() - 1 );
		sc_wpun_mutes()->mute( 'plugin', 'other/other.php' ); // Writing the mutes drops the expired snooze.
		$this->assertArrayNotHasKey( 'hello.php', sc_wpun()->network_context()->get_option( 'sc_wpun_muted' )['plugin'] );

		$this->check( '2.0' );
		$this->assertSame( 2, $this->sent_mail_count() );
	}

	/**
	 * Unmuting a snooze early sends the item at the next check.
	 */
	public function test_unmuting_a_snooze_early_resends() {
		$this->check( '2.0' );
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', null, 'api', time() + HOUR_IN_SECONDS );
		$this->check( '2.0' );
		sc_wpun_mutes()->unmute( 'plugin', 'hello.php' );
		$this->check( '2.0' );

		$this->assertSame( 2, $this->sent_mail_count() );
	}

	/**
	 * The ended action fires once with expired, and never in a dry run.
	 */
	public function test_mute_ended_fires_once_for_an_expired_snooze() {
		$ended = &$this->record( 'sc_wpun_mute_ended' );
		$this->snooze( time() + HOUR_IN_SECONDS );
		$this->check( '2.0' );
		$this->assertCount( 0, $ended );

		$this->snooze( time() - 1 );
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '2.0' ) ) );
		sc_wpun()->update_checker()->run_check( 'cli', true );
		$this->assertCount( 0, $ended, 'Never in a dry run.' );
		$this->assertArrayNotHasKey( 'ended_snoozes', $this->stored_state() );

		$this->check( '2.0' );
		$this->check( '2.0' );
		$this->assertCount( 1, $ended );
		$this->assertSame( 'expired', $ended[0][2] );
		$this->assertSame( 'hello.php', $ended[0][1]->get_key() );
		$this->assertArrayHasKey( 'hello.php', $this->stored_state()['ended_snoozes']['plugin'] );
	}

	/**
	 * A mute ended by both a newer version and its time is reported once, as expired.
	 */
	public function test_mute_ended_by_both_is_reported_once() {
		$ended = &$this->record( 'sc_wpun_mute_ended' );
		$this->snooze( time() - 1, '1.0' );

		$this->check( '2.0' );
		$this->check( '2.0' );

		$this->assertCount( 1, $ended );
		$this->assertSame( 'expired', $ended[0][2] );
	}

	/**
	 * An old listener that takes two arguments still works.
	 */
	public function test_two_argument_listeners_still_work() {
		$seen = array();
		add_action(
			'sc_wpun_mute_ended',
			function ( $mute, $item ) use ( &$seen ) {
				$seen[] = $item->get_key();
			},
			10,
			2
		);
		$this->snooze( time() - 1 );
		$this->check( '2.0' );

		$this->assertSame( array( 'hello.php' ), $seen );
	}

	/**
	 * Reminders leave a snoozed item out, and have it back after the snooze.
	 *
	 * @dataProvider reminder_settings
	 *
	 * @param string $remind The `remind` routing value.
	 */
	public function test_reminders_leave_snoozed_items_out_until_the_snooze_ends( $remind ) {
		sc_wpun_channels()->save( new Channel_Instance( 'email', 'email', 'Email', true, array( 'to' => 'admin@example.org' ), array( 'remind' => $remind ) ) );
		$this->check( '2.0' );
		$this->assertSame( 1, $this->sent_mail_count() );

		$this->snooze( time() + HOUR_IN_SECONDS );
		$state                                       = $this->stored_state();
		$state['channels']['email']['last_reminder'] = time() - 3 * DAY_IN_SECONDS;
		sc_wpun()->network_context()->update_option( 'sc_wpun_state', $state );
		$this->check( '2.0' );
		$this->assertSame( 1, $this->sent_mail_count(), 'No reminder while snoozed.' );

		$this->snooze( time() - 1 );
		$this->check( '2.0' );
		$this->assertSame( 2, $this->sent_mail_count(), 'Back after the snooze.' );
	}

	/**
	 * Items, in the order given, for the update check to report through the items filter.
	 *
	 * @param array $keys Type => keys, each key a plugin file or stylesheet waiting at 2.0.
	 */
	private function report_items( array $keys ) {
		add_filter(
			'sc_wpun_update_items',
			static function () use ( $keys ) {
				$items = array();
				foreach ( $keys as $pair ) {
					$items[] = new \WPUN\Notification_Item(
						array(
							'type'            => $pair[0],
							'key'             => $pair[1],
							'name'            => $pair[1],
							'current_version' => '1.0',
							'new_version'     => '2.0',
						)
					);
				}
				return $items;
			},
			20
		);
	}

	/**
	 * Every ended mute is found, whatever comes before it in the list, and is reported once, whatever its type.
	 */
	public function test_every_ended_mute_is_found_and_reported_once() {
		$ended = &$this->record( 'sc_wpun_mute_ended' );
		$this->set_updates();
		$this->report_items(
			array(
				array( 'plugin', 'none/none.php' ),
				array( 'plugin', 'expired/expired.php' ),
				array( 'plugin', 'always/always.php' ),
				array( 'plugin', 'skipped/skipped.php' ),
				array( 'theme', 'skipped-theme' ),
			)
		);
		sc_wpun()->network_context()->update_option(
			'sc_wpun_muted',
			array(
				'plugin' => array(
					'expired/expired.php' => array(
						'until'   => null,
						'time'    => 1,
						'user'    => 0,
						'expires' => time() - 5,
					),
					'always/always.php'   => array(
						'until' => null,
						'time'  => 1,
						'user'  => 0,
					),
					'skipped/skipped.php' => array(
						'until' => '1.5',
						'time'  => 1,
						'user'  => 0,
					),
				),
				'theme'  => array(
					'skipped-theme' => array(
						'until' => '1.5',
						'time'  => 1,
						'user'  => 0,
					),
				),
			)
		);

		sc_wpun()->update_checker()->do_update_check();

		$this->assertSame(
			array( 'expired/expired.php', 'skipped/skipped.php', 'skipped-theme' ),
			array_map(
				static function ( $call ) {
					return $call[1]->get_key();
				},
				$ended
			)
		);
		$this->assertSame( array( 'plugin', 'theme' ), array_keys( $this->stored_state()['ended_mutes'] ) );

		sc_wpun()->update_checker()->do_update_check();

		$this->assertCount( 3, $ended, 'Once, not at every check.' );
		$this->assertSame( array( 'plugin', 'theme' ), array_keys( $this->stored_state()['ended_mutes'] ) );
	}

	/**
	 * Snoozed items of more than one type are all flagged, and an item notified without details gets empty ones.
	 */
	public function test_snoozed_items_of_every_type_are_flagged() {
		$theme = array_keys( wp_get_themes() )[0];
		$this->check( '2.0', $theme );

		$state = $this->stored_state();
		unset( $state['channels']['email']['notified_meta']['plugin'] );
		sc_wpun()->network_context()->update_option( 'sc_wpun_state', $state );
		sc_wpun_mutes()->mute( 'plugin', 'hello.php', null, 'api', time() + HOUR_IN_SECONDS );
		sc_wpun_mutes()->mute( 'theme', $theme, null, 'api', time() + HOUR_IN_SECONDS );

		$this->check( '2.0', $theme );

		$meta = $this->stored_state()['channels']['email']['notified_meta'];
		$this->assertSame(
			array(
				'name'            => '',
				'current_version' => '',
				'links'           => array(),
				'time'            => 0,
				'snoozed'         => true,
			),
			$meta['plugin']['hello.php']
		);
		$this->assertTrue( $meta['theme'][ $theme ]['snoozed'] );
	}

	/**
	 * The plan of an instance that is not waiting says so with 0.
	 */
	public function test_the_plan_of_an_instance_that_is_not_waiting_has_no_retry_time() {
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '2.0' ) ) );

		$plan = sc_wpun()->update_checker()->run_check( 'cli', true );

		$this->assertSame( 0, $plan['email']['retry_at'] );
	}

	/**
	 * A checker made with a context names the site as that context does.
	 */
	public function test_the_checker_uses_the_context_it_is_given() {
		$context = new class() extends \WPUN\Network_Context {
			/**
			 * A name of its own.
			 *
			 * @return string
			 */
			public function site_name(): string {
				return 'Context Site';
			}
		};
		$checker = new \WPUN\Update_Checker( sc_wpun()->settings(), sc_wpun()->state(), sc_wpun()->dispatcher(), sc_wpun()->channel_store(), sc_wpun()->mute_store(), new \WPUN\Auto_Update_Policy(), new \WPUN\Reminder_Clock(), $context );
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '2.0' ) ) );

		$checker->run_check( 'manual' );

		$this->assertSame( 'Context Site', $checker->last_notification()->get_site_name() );
	}
}
