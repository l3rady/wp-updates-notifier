<?php
/**
 * How the status report shows the value of a field.
 *
 * @package wp-updates-notifier
 */

/**
 * A secret shows only whether it is set; any other field shows its value.
 */
class Test_Status_Report_Display_Field extends WPUN_Test_Case {

	/**
	 * A secret that has a value shows `set`, never the value.
	 */
	public function test_a_secret_with_a_value_shows_set() {
		$text = sc_wpun()->status_report()->display_field( 'bad-SECRET-VALUE-123', array( 'secret' => true ) );

		$this->assertSame( 'set', $text );
	}

	/**
	 * A secret without a value shows `not set`.
	 */
	public function test_an_empty_secret_shows_not_set() {
		$report = sc_wpun()->status_report();

		$this->assertSame( 'not set', $report->display_field( '', array( 'secret' => true ) ) );
		$this->assertSame( 'not set', $report->display_field( null, array( 'secret' => true ) ) );
	}

	/**
	 * A field that is not secret shows its value as text.
	 */
	public function test_a_normal_field_shows_its_value() {
		$report = sc_wpun()->status_report();

		$this->assertSame( 'visible', $report->display_field( 'visible', array( 'type' => 'text' ) ) );
		$this->assertSame( '', $report->display_field( null, array( 'type' => 'text' ) ) );
		$this->assertSame( 'yes', $report->display_field( true, array( 'type' => 'text' ) ) );
	}

	/**
	 * The report lists an instance whose module cannot list its fields, without its field values, and does not fail.
	 */
	public function test_an_instance_whose_module_cannot_list_its_fields_has_no_field_rows() {
		$channel = new Test_Throwing_Fields_Channel( 'boom_report' );
		sc_wpun()->channels()->register( $channel );
		sc_wpun_channels()->save( new WPUN\Channel_Instance( 'broken_report', 'boom_report', 'Broken', true, array( 'behaviour' => 'stored' ) ) );
		$channel->explode = true;

		$rows = sc_wpun()->status_report()->channels();

		$by_id = array();
		foreach ( $rows as $row ) {
			$by_id[ $row['id'] ] = $row;
		}
		$this->assertArrayHasKey( 'broken_report', $by_id );
		$this->assertSame( array(), $by_id['broken_report']['fields'] );
		$this->assertSame( 'Broken', $by_id['broken_report']['label'] );
		$this->assertNotSame( array(), $by_id['email']['fields'], 'Another instance still has its fields.' );

		sc_wpun()->channels()->unregister( 'boom_report' );
	}

	/**
	 * Values are shown as text: nothing as empty, booleans as yes and no, lists as JSON. The method is public.
	 */
	public function test_display_shows_each_kind_of_value() {
		$report = sc_wpun()->status_report();

		$this->assertSame( '', $report->display( null ) );
		$this->assertSame( 'yes', $report->display( true ) );
		$this->assertSame( 'no', $report->display( false ) );
		$this->assertSame( '5', $report->display( 5 ) );
		$this->assertSame( 'text', $report->display( 'text' ) );
		$this->assertSame( '{"a":1}', $report->display( array( 'a' => 1 ) ) );
	}

	/**
	 * A field whose name is a number is listed under its name as text.
	 */
	public function test_a_field_with_a_numeric_name_has_a_text_name() {
		sc_wpun()->channels()->register( new Test_Fields_Channel( 'numfields', array( '7' => array( 'type' => 'text' ) ) ) );
		sc_wpun_channels()->save( new WPUN\Channel_Instance( 'numinst', 'numfields', 'Numbers', true, array( '7' => 'seven' ) ) );

		$by_id = array();
		foreach ( sc_wpun()->status_report()->channels() as $row ) {
			$by_id[ $row['id'] ] = $row;
		}

		$this->assertSame(
			array(
				array(
					'field'  => '7',
					'value'  => 'seven',
					'source' => 'database',
				),
			),
			$by_id['numinst']['fields']
		);
		sc_wpun()->channels()->unregister( 'numfields' );
	}

	/**
	 * A wait or a hold that ends this second is over, and one in the future shows its time.
	 */
	public function test_a_wait_that_ends_now_is_not_shown() {
		$state                      = sc_wpun()->state()->get();
		$state['channels']['email'] = array(
			'notified'     => array(),
			'skip_pending' => false,
			'retry_at'     => time(),
			'held_until'   => time(),
		);
		sc_wpun()->network_context()->update_option( 'sc_wpun_state', $state );
		$row = sc_wpun()->status_report()->channels()[0];

		$this->assertNull( $row['retry_at'] );
		$this->assertNull( $row['held_until'] );

		$state['channels']['email']['retry_at'] = time() + 3600;
		sc_wpun()->network_context()->update_option( 'sc_wpun_state', $state );
		$this->assertSame( WPUN\Status_Report::format_time( $state['channels']['email']['retry_at'] ), sc_wpun()->status_report()->channels()[0]['retry_at'] );
	}

	/**
	 * The pending updates of every instance, with its label and what a check would do, and not as a forced check would.
	 */
	public function test_pending_updates_of_every_instance() {
		sc_wpun_channels()->save( new WPUN\Channel_Instance( 'second', 'email', 'Second', true, array( 'to' => 'b@example.org' ) ) );
		$this->set_updates( null, array( 'hello.php' => array( 'new_version' => '2.0.0' ) ) );
		$this->save_channel_state( 'email', array( 'plugin' => array( 'hello.php' => '2.0.0' ) ) );

		$pending = sc_wpun()->status_report()->pending();

		$this->assertSame( array( 'email', 'second' ), wp_list_pluck( $pending, 'id' ) );
		$this->assertSame( array( 'Email', 'Second' ), wp_list_pluck( $pending, 'label' ) );
		$this->assertSame( array( 'nothing', 'send' ), wp_list_pluck( $pending, 'status' ), 'What was told is not sent again: the check is not forced.' );
		$item = $pending[1]['items'][0];
		$this->assertSame( array( 'type', 'key', 'name', 'current_version', 'new_version', 'new', 'auto_update' ), array_keys( $item ) );
		$this->assertSame( 'plugin', $item['type'] );
		$this->assertSame( 'hello.php', $item['key'] );
		$this->assertSame( '2.0.0', $item['new_version'] );
		$this->assertSame( get_plugins()['hello.php']['Version'], $item['current_version'] );
		$this->assertTrue( $item['new'] );
		$this->assertFalse( $pending[0]['items'][0]['new'] );
	}

	/**
	 * A field a source supplies shows the source, and the others show the database.
	 */
	public function test_a_field_shows_where_it_comes_from() {
		$source = new Test_Config_Source( array( 'SC_WPUN_CHANNEL_EMAIL__FORMAT' => 'html' ) );
		add_filter(
			'sc_wpun_config_sources',
			static function ( $sources ) use ( $source ) {
				$sources[] = $source;
				return $sources;
			}
		);
		sc_wpun()->config()->flush();

		$fields = array_column( sc_wpun()->status_report()->channels()[0]['fields'], 'source', 'field' );

		$this->assertSame( 'Test vault', $fields['format'] );
		$this->assertSame( 'database', $fields['to'] );
	}
}
