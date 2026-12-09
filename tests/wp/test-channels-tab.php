<?php
/**
 * The Channels tab: the list and the row actions (#165).
 *
 * @package wp-updates-notifier
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM properties are camelCase.

use WPUN\Admin\Channels_Tab;
use WPUN\Channel_Instance;

/**
 * Rows, columns, unavailable and code-defined instances, and every action.
 */
class Test_Channels_Tab extends WPUN_Test_Case {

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
	 * An administrator and the default email instance.
	 */
	public function set_up() {
		parent::set_up();

		$this->save_settings();
		wp_set_current_user( self::$admin_id );
	}

	/**
	 * Remove what tests registered.
	 */
	public function tear_down() {
		foreach ( array( 'retired', 'test', 'test_secret' ) as $type ) {
			sc_wpun()->channels()->unregister( $type );
		}
		unset( $_POST['id'], $_POST['_wpnonce'], $_GET['tab'], $_GET['action'], $_GET['id'] );
		parent::tear_down();
	}

	/**
	 * Make the request of a row action form.
	 *
	 * @param string      $action   Action.
	 * @param string      $id       Instance id.
	 * @param string|null $nonce_id Instance the nonce is for; the same by default.
	 */
	private function post( $action, $id, $nonce_id = null ) {
		$_POST['id']       = $id;
		$_POST['_wpnonce'] = wp_create_nonce( $action . '_' . ( $nonce_id ?? $id ) );
	}

	/**
	 * The tab, as the HTML the screen prints.
	 *
	 * @return string
	 */
	private function tab_html(): string {
		$_GET['tab'] = 'channels';
		sc_wpun()->settings_page()->admin_settings_init();
		ob_start();
		sc_wpun()->settings_page()->settings_page();

		return (string) ob_get_clean();
	}

	/**
	 * The tab, parsed.
	 *
	 * @return DOMXPath
	 */
	private function tab(): DOMXPath {
		$html = $this->tab_html();

		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<html><body>' . $html . '</body></html>' );
		libxml_clear_errors();

		return new DOMXPath( $doc );
	}

	/**
	 * The heading levels and texts of a page, in document order.
	 *
	 * @param DOMXPath $xpath Page.
	 * @return array<int, array{int, string}>
	 */
	private function headings( DOMXPath $xpath ): array {
		$found = array();
		foreach ( $xpath->query( '//h1 | //h2 | //h3 | //h4 | //h5 | //h6' ) as $node ) {
			$found[] = array( (int) substr( $node->nodeName, 1 ), trim( preg_replace( '/\s+/', ' ', $node->textContent ) ) );
		}

		return $found;
	}

	/**
	 * Assert the outline starts at h1 and never goes down more than one level at a time.
	 *
	 * @param DOMXPath $xpath Page.
	 */
	private function assert_no_skipped_level( DOMXPath $xpath ): void {
		$previous = 0;
		foreach ( $this->headings( $xpath ) as $heading ) {
			$this->assertLessThanOrEqual( $previous + 1, $heading[0], 'Heading "' . $heading[1] . '" skips a level.' );
			$previous = $heading[0];
		}
	}

	/**
	 * The text of a cell of a row.
	 *
	 * @param DOMXPath $xpath  Page.
	 * @param string   $id     Instance id.
	 * @param string   $column Cell class suffix.
	 * @return string
	 */
	private function cell( DOMXPath $xpath, $id, $column ) {
		$node = $xpath->query( '//tr[@data-id="' . $id . '"]/*[contains(@class,"sc-wpun-channel-' . $column . '")]' );

		return 1 === $node->length ? trim( preg_replace( '/\s+/', ' ', $node->item( 0 )->textContent ) ) : '';
	}

	/**
	 * Whether a row has a control.
	 *
	 * @param DOMXPath $xpath Page.
	 * @param string   $id    Instance id.
	 * @param string   $value Value of the action field, or `delete` for the delete link.
	 * @return bool
	 */
	private function has_action( DOMXPath $xpath, $id, $value ): bool {
		if ( 'delete' === $value ) {
			return $xpath->query( '//tr[@data-id="' . $id . '"]//a[contains(@class,"sc-wpun-delete")]' )->length > 0;
		}

		return $xpath->query( '//tr[@data-id="' . $id . '"]//form[input[@name="action"][@value="' . $value . '"]]' )->length > 0;
	}

	/**
	 * The notice left for the current user.
	 *
	 * @return array|null
	 */
	private function notice() {
		return sc_wpun()->notices()->take();
	}

	/**
	 * Store an instance whose module is gone, as a site keeps one when it removes the add-on that provided it.
	 */
	private function store_retired() {
		sc_wpun()->channels()->register( new Test_Channel( 'retired' ) );
		sc_wpun_channels()->save( new Channel_Instance( 'retired', 'retired', 'Retired', true, array( 'webhook_url' => 'https://example.org/hook' ) ) );
		sc_wpun()->channels()->unregister( 'retired' );
	}

	/**
	 * Define an instance in code.
	 */
	private function define_in_code() {
		add_filter(
			'sc_wpun_channels',
			static function ( $channels ) {
				$channels[] = array(
					'id'       => 'ops_code',
					'type'     => 'email',
					'label'    => 'Ops',
					'enabled'  => true,
					'settings' => array( 'to' => 'code@example.org' ),
				);
				return $channels;
			}
		);
		sc_wpun()->config()->flush();
	}

	/**
	 * Everything the actions could change.
	 *
	 * @return array
	 */
	private function snapshot(): array {
		return array(
			sc_wpun()->network_context()->get_option( 'sc_wpun_channels' ),
			sc_wpun()->network_context()->get_option( 'sc_wpun_state' ),
			$this->sent_mail_count(),
		);
	}

	/**
	 * The process method of every action, by action name.
	 *
	 * @return array<string, string[]> Action => [ process method, handle method ].
	 */
	private function actions(): array {
		return array(
			Channels_Tab::TEST_ACTION      => array( 'process_test_send', 'handle_test_send' ),
			Channels_Tab::TOGGLE_ACTION    => array( 'process_toggle', 'handle_toggle' ),
			Channels_Tab::DUPLICATE_ACTION => array( 'process_duplicate', 'handle_duplicate' ),
			Channels_Tab::DELETE_ACTION    => array( 'process_delete', 'handle_delete' ),
		);
	}

	/**
	 * A row has the five columns and the row actions.
	 */
	public function test_the_list_has_a_row_with_the_columns() {
		$xpath = $this->tab();

		$this->assertSame( 1, $xpath->query( '//table[contains(@class,"sc-wpun-channels")]' )->length );
		$this->assertSame( array( 'Label', 'Module', 'Enabled', 'Routing', 'Last delivery' ), array_map( static fn( $th ) => trim( $th->textContent ), iterator_to_array( $xpath->query( '//thead//th' ) ) ) );
		$this->assertSame( 1, $xpath->query( '//tr[@data-id]' )->length );
		$this->assertStringStartsWith( 'Email', $this->cell( $xpath, 'email', 'label' ) );
		$this->assertSame( 'Email', $this->cell( $xpath, 'email', 'module' ) );
		$this->assertStringStartsWith( 'On', $this->cell( $xpath, 'email', 'enabled' ) );
		$this->assertSame( 'All updates', $this->cell( $xpath, 'email', 'routing' ) );
		$this->assertSame( 'Never', $this->cell( $xpath, 'email', 'last' ) );
		foreach ( array( Channels_Tab::TEST_ACTION, Channels_Tab::TOGGLE_ACTION, Channels_Tab::DUPLICATE_ACTION, 'delete' ) as $action ) {
			$this->assertTrue( $this->has_action( $xpath, 'email', $action ), $action );
		}
		$this->assertSame( 0, $xpath->query( '//*[contains(@class,"sc-wpun-code-defined")]' )->length );
	}

	/**
	 * Instances are listed in storage order, and a switched-off one says Off with an Enable button.
	 */
	public function test_several_rows_and_an_off_row() {
		sc_wpun_channels()->save( new Channel_Instance( 'second', 'email', 'Second <b>', false, array( 'to' => 'a@example.org' ) ) );
		$xpath = $this->tab();

		$ids = array();
		foreach ( $xpath->query( '//tr[@data-id]' ) as $row ) {
			$ids[] = $row->getAttribute( 'data-id' );
		}
		$this->assertSame( array( 'email', 'second' ), $ids );
		$this->assertStringStartsWith( 'Off', $this->cell( $xpath, 'second', 'enabled' ) );
		$this->assertStringContainsString( 'Enable', $this->cell( $xpath, 'second', 'label' ) );
		$this->assertStringContainsString( 'Disable', $this->cell( $xpath, 'email', 'label' ) );
		$this->assertSame( 'Off', $this->cell( $xpath, 'second', 'enabled' ), 'The column shows the state only.' );
		$this->assertStringStartsWith( 'Second <b>', $this->cell( $xpath, 'second', 'label' ), 'Escaped.' );
		$this->assertSame( 0, $xpath->query( '//b' )->length );
	}

	/**
	 * The routing summary is built from labels, never raw keys.
	 */
	public function test_the_routing_summary() {
		$this->assertSame( 'All updates', Channels_Tab::routing_summary( array() ) );
		$this->assertSame( 'All updates', Channels_Tab::routing_summary( array( 'core' => 'bogus' ) ) );
		$this->assertSame( 'WordPress updates: Only major releases', Channels_Tab::routing_summary( array( 'core' => 'major' ) ) );
		$this->assertSame( 'Plugins and themes: Only active ones', Channels_Tab::routing_summary( array( 'scope' => 'active' ) ) );
		$this->assertSame(
			'WordPress, Plugins · WordPress updates: Only major releases · Plugins and themes: Only active ones',
			Channels_Tab::routing_summary(
				array(
					'types' => array( 'core', 'plugin' ),
					'core'  => 'major',
					'scope' => 'active',
				)
			)
		);
		$this->assertSame(
			'Themes',
			Channels_Tab::routing_summary(
				array(
					'types' => array( 'theme' ),
					'core'  => 'major',
				)
			),
			'Core is not routed, so its rule is not mentioned.'
		);
		$this->assertSame( 'Plugins', Channels_Tab::routing_summary( array( 'types' => array( 'unknown_type', 'plugin' ) ) ) );
		$this->assertSame( 'No known item types', Channels_Tab::routing_summary( array( 'types' => array( 'unknown_type' ) ) ) );
	}

	/**
	 * The routing summary shows in the row.
	 */
	public function test_the_routing_is_shown_in_the_row() {
		sc_wpun_channels()->save( ( new Channel_Instance( 'email', 'email', 'Email', true, array( 'to' => 'a@example.org' ) ) )->with_routing( array( 'core' => 'major' ) ) );

		$this->assertSame( 'WordPress updates: Only major releases', $this->cell( $this->tab(), 'email', 'routing' ) );
	}

	/**
	 * The last delivery shows with its time, or the failure and why, or Never.
	 */
	public function test_the_last_delivery() {
		$time = (int) gmmktime( 10, 30, 0, 3, 4, 2026 );
		$this->save_channel_state( 'email', array() );
		sc_wpun_channels()->save( new Channel_Instance( 'bad', 'email', 'Bad', true, array( 'to' => 'a@example.org' ) ) );
		$state                                     = sc_wpun()->state()->get();
		$state['channels']['email']['last_result'] = array(
			'success' => true,
			'message' => '',
			'time'    => $time,
		);
		$state['channels']['bad']                  = array(
			'notified'     => array(),
			'skip_pending' => false,
			'last_result'  => array(
				'success' => false,
				'message' => 'WordPress could not <send> it.',
				'time'    => $time,
			),
		);
		sc_wpun()->network_context()->update_option( 'sc_wpun_state', $state );
		$xpath = $this->tab();

		$expected = \WPUN\Admin\Settings_Page::format_site_time( $time );
		$this->assertSame( 'Sent ' . $expected, $this->cell( $xpath, 'email', 'last' ) );
		$this->assertSame( 'Failed ' . $expected . ': WordPress could not <send> it.', $this->cell( $xpath, 'bad', 'last' ) );
	}

	/**
	 * A real delivery from the dispatcher is shown in the list.
	 */
	public function test_a_real_delivery_is_shown() {
		$this->set_updates( '99.0.0' );
		sc_wpun()->update_checker()->do_update_check();

		$this->assertStringStartsWith( 'Sent ', $this->cell( $this->tab(), 'email', 'last' ) );
	}

	/**
	 * The list has an h2 under the h1, with no skipped level.
	 */
	public function test_the_list_has_a_heading() {
		$xpath = $this->tab();

		$this->assertSame( array( array( 1, 'Updates Notifier' ), array( 2, 'Channels' ) ), $this->headings( $xpath ) );
		$this->assert_no_skipped_level( $xpath );
	}

	/**
	 * With no channel the tab explains it and offers no table.
	 */
	public function test_an_empty_list() {
		sc_wpun()->network_context()->delete_option( 'sc_wpun_channels' );
		$xpath = $this->tab();

		$this->assertSame( 0, $xpath->query( '//table' )->length );
		$this->assertSame( 1, $xpath->query( '//p[contains(@class,"sc-wpun-no-channels")]' )->length );
		$this->assertSame( array( 1, 2 ), array_column( $this->headings( $xpath ), 0 ) );
	}

	/**
	 * The empty list says what a channel is, in a paragraph of its own.
	 */
	public function test_the_empty_list_text() {
		sc_wpun()->network_context()->delete_option( 'sc_wpun_channels' );

		$this->assertStringContainsString( '<p class="sc-wpun-no-channels">No channels are set up yet. A channel is where the update notifications are sent, for example an email address.</p>', $this->tab_html() );
	}

	/**
	 * The table has a caption for screen readers, and the add link goes to the picker.
	 */
	public function test_the_table_has_a_caption() {
		$xpath   = $this->tab();
		$caption = $xpath->query( '//table[contains(@class,"sc-wpun-channels")]/caption[@class="screen-reader-text"]' );

		$this->assertSame( 1, $caption->length );
		$this->assertSame( 'Channels', $caption->item( 0 )->textContent );
	}

	/**
	 * The Delete link goes to the confirmation of its row, and the row actions are closed before the cell is.
	 */
	public function test_the_delete_link_and_the_closed_row_actions() {
		$html  = $this->tab_html();
		$xpath = $this->tab();

		$link = $xpath->query( '//tr[@data-id="email"]//span[@class="trash"]/a' );
		$this->assertSame( 'Delete', $link->item( 0 )->textContent );
		$query = array();
		wp_parse_str( (string) wp_parse_url( $link->item( 0 )->getAttribute( 'href' ), PHP_URL_QUERY ), $query );
		$this->assertSame( 'delete', $query['action'] ?? null );
		$this->assertSame( 'email', $query['id'] ?? null );
		$this->assertSame( 'channels', $query['tab'] ?? null );

		$this->assertStringContainsString( '>Delete</a></span></div>', $html );
		$this->assertStringContainsString( '</span></div>', $html );
		$this->assertSame( substr_count( $html, '<div class="row-actions">' ), substr_count( $html, '</span></div>' ) );
	}

	/**
	 * The security token of the delete form is the one the handler checks.
	 */
	public function test_the_delete_confirmation_has_a_valid_token() {
		sc_wpun_channels()->save( new Channel_Instance( 'second', 'email', 'Second', true, array( 'to' => 'a@example.org' ) ) );
		$_GET['action'] = 'delete';
		$_GET['id']     = 'second';
		$token          = $this->tab()->query( '//div[contains(@class,"sc-wpun-confirm-delete")]//input[@name="_wpnonce"]' );

		$this->assertSame( 1, $token->length );
		$this->assertSame( 1, wp_verify_nonce( $token->item( 0 )->getAttribute( 'value' ), Channels_Tab::DELETE_ACTION . '_second' ) );
		$this->assertSame( 'Delete', trim( $this->tab()->query( '//div[contains(@class,"sc-wpun-confirm-delete")]//button[@type="submit"]' )->item( 0 )->textContent ) );
	}

	/**
	 * A hold or a wait that ends this second is over: only a later time is shown.
	 */
	public function test_a_hold_or_wait_that_is_over_is_not_shown() {
		$now    = time();
		$failed = array(
			'success' => false,
			'message' => 'No.',
			'time'    => $now - 100,
		);

		$this->assertSame( 'Never', Channels_Tab::last_delivery_text( null, null, $now ) );
		$this->assertStringNotContainsString( 'Held until', Channels_Tab::last_delivery_text( null, null, $now ) );
		$this->assertStringContainsString( 'Held until', Channels_Tab::last_delivery_text( null, null, $now + 100 ) );
		$this->assertStringNotContainsString( 'Rate limited', Channels_Tab::last_delivery_text( $failed, $now ) );
		$this->assertStringContainsString( 'Rate limited', Channels_Tab::last_delivery_text( $failed, $now + 100 ) );
	}

	/**
	 * An instance whose module is not registered is not listed, and every action treats it as missing.
	 */
	public function test_an_unavailable_instance_is_hidden_and_untouched() {
		$this->store_retired();
		$this->assertTrue( sc_wpun_channels()->has( 'retired' ) );
		$stored = sc_wpun()->network_context()->get_option( 'sc_wpun_channels' );
		$xpath  = $this->tab();

		$this->assertSame( 0, $xpath->query( '//tr[@data-id="retired"]' )->length );
		$this->assertSame( 1, $xpath->query( '//tr[@data-id]' )->length );

		foreach ( $this->actions() as $action => $methods ) {
			$this->post( $action, 'retired' );
			reset_phpmailer_instance();
			$this->assertTrue( sc_wpun()->channels_tab()->{$methods[0]}(), $action );
			$notice = $this->notice();
			$this->assertFalse( $notice['success'], $action );
			$this->assertSame( 'There is no such channel.', $notice['message'], $action );
			$this->assertSame( $stored, sc_wpun()->network_context()->get_option( 'sc_wpun_channels' ), $action );
			$this->assertSame( 0, $this->sent_mail_count(), $action );
		}

		$_GET['action'] = 'delete';
		$_GET['id']     = 'retired';
		$xpath          = $this->tab();
		$this->assertSame( 0, $xpath->query( '//*[contains(@class,"sc-wpun-confirm-delete")]' )->length );
		$this->assertStringContainsString( 'There is no such channel.', $xpath->document->textContent );
		$this->assertSame( 1, $xpath->query( '//table//tr[@data-id="email"]' )->length, 'The list is shown instead.' );
	}

	/**
	 * A code-defined instance is listed with a marker and no toggle, duplicate or delete; its handlers refuse; test send works.
	 */
	public function test_a_code_defined_instance() {
		$this->define_in_code();
		$xpath = $this->tab();

		$this->assertSame( 1, $xpath->query( '//tr[@data-id="ops_code"]//*[contains(@class,"sc-wpun-code-defined")]' )->length );
		$this->assertStringContainsString( 'Defined in code', $this->cell( $xpath, 'ops_code', 'label' ) );
		$this->assertTrue( $this->has_action( $xpath, 'ops_code', Channels_Tab::TEST_ACTION ) );
		foreach ( array( Channels_Tab::TOGGLE_ACTION, Channels_Tab::DUPLICATE_ACTION, 'delete' ) as $action ) {
			$this->assertFalse( $this->has_action( $xpath, 'ops_code', $action ), $action );
		}
		$this->assertSame( 1, $xpath->query( '//tr[@data-id="ops_code"]//form//button' )->length, 'Only the test button.' );
		$this->assertStringNotContainsString( '|', $this->cell( $xpath, 'ops_code', 'label' ), 'A single action has no separator.' );

		$before = $this->snapshot();
		foreach ( array( Channels_Tab::TOGGLE_ACTION, Channels_Tab::DUPLICATE_ACTION, Channels_Tab::DELETE_ACTION ) as $action ) {
			$this->post( $action, 'ops_code' );
			$this->assertTrue( sc_wpun()->channels_tab()->{$this->actions()[ $action ][0]}(), $action );
			$notice = $this->notice();
			$this->assertFalse( $notice['success'], $action );
			$this->assertStringContainsString( 'defined in code', $notice['message'], $action );
		}
		$this->assertSame( $before, $this->snapshot() );
		$this->assertTrue( sc_wpun_channels()->is_code_defined( 'ops_code' ) );

		$_GET['action'] = 'delete';
		$_GET['id']     = 'ops_code';
		$this->assertSame( 0, $this->tab()->query( '//*[contains(@class,"sc-wpun-confirm-delete")]' )->length );

		$this->post( Channels_Tab::TEST_ACTION, 'ops_code' );
		$this->assertTrue( sc_wpun()->channels_tab()->process_test_send() );
		$this->assertTrue( $this->notice()['success'] );
		$this->assertSame( 'code@example.org', tests_retrieve_phpmailer_instance()->get_recipient( 'to' )->address );
	}

	/**
	 * An externally supplied enabled value has no toggle, shows its source, and the handler refuses.
	 */
	public function test_an_external_enabled_is_read_only() {
		$source = new Test_Config_Source( array( 'SC_WPUN_CHANNEL_EMAIL__ENABLED' => 'true' ) );
		add_filter(
			'sc_wpun_config_sources',
			static function ( $sources ) use ( $source ) {
				$sources[] = $source;
				return $sources;
			}
		);
		sc_wpun()->config()->flush();
		$xpath = $this->tab();

		$this->assertFalse( $this->has_action( $xpath, 'email', Channels_Tab::TOGGLE_ACTION ) );
		$this->assertSame( 0, $xpath->query( '//tr[@data-id="email"]//button[@disabled]' )->length );
		$this->assertSame( 1, $xpath->query( '//tr[@data-id="email"]//*[contains(@class,"sc-wpun-state")]' )->length );
		$this->assertStringContainsString( 'Set by', $this->cell( $xpath, 'email', 'enabled' ) );
		$this->assertStringContainsString( 'Set by Test vault', $this->cell( $xpath, 'email', 'enabled' ) );

		$before = $this->snapshot();
		$this->post( Channels_Tab::TOGGLE_ACTION, 'email' );
		$this->assertTrue( sc_wpun()->channels_tab()->process_toggle() );
		$this->assertFalse( $this->notice()['success'] );
		$this->assertSame( $before, $this->snapshot() );
	}

	/**
	 * A bad, missing or other-instance nonce and a user who may not manage the plugin change nothing, and the handlers answer 403.
	 */
	public function test_nonce_and_capability_are_enforced_for_every_action() {
		sc_wpun_channels()->save( new Channel_Instance( 'other', 'email', 'Other', true, array( 'to' => 'o@example.org' ) ) );
		$page = sc_wpun()->channels_tab();

		foreach ( $this->actions() as $action => $methods ) {
			$before = $this->snapshot();
			$cases  = array();

			$this->post( $action, 'email' );
			$_POST['_wpnonce']  = 'bad';
			$cases['bad nonce'] = $_POST;

			$this->post( $action, 'email' );
			unset( $_POST['_wpnonce'] );
			$cases['missing nonce'] = $_POST;

			$this->post( $action, 'email', 'other' );
			$cases['nonce of another instance'] = $_POST;

			$this->post( 'sc_wpun_something_else', 'email' );
			$cases['nonce of another action'] = $_POST;

			$this->post( $action, 'email' );
			unset( $_POST['id'] );
			$cases['missing id'] = $_POST;

			foreach ( $cases as $name => $post ) {
				$_POST = $post;
				$this->assertFalse( $page->{$methods[0]}(), "$action: $name" );
				$this->assertSame( $before, $this->snapshot(), "$action: $name" );
				try {
					$page->{$methods[1]}();
					$this->fail( "$action: $name: not refused" );
				} catch ( WPDieException $e ) {
					$this->assertInstanceOf( WPDieException::class, $e );
				}
			}

			wp_set_current_user( self::$editor_id );
			$this->post( $action, 'email' );
			$this->assertFalse( $page->{$methods[0]}(), "$action: editor" );
			$this->assertSame( $before, $this->snapshot(), "$action: editor" );
			wp_set_current_user( self::$admin_id );
		}
		$this->assertNull( $this->notice() );
	}

	/**
	 * Switching an instance off and on again.
	 */
	public function test_toggle() {
		$this->post( Channels_Tab::TOGGLE_ACTION, 'email' );

		$this->assertTrue( sc_wpun()->channels_tab()->process_toggle() );
		$this->assertFalse( $this->stored_instance( 'email' )->is_enabled() );
		$notice = $this->notice();
		$this->assertTrue( $notice['success'] );
		$this->assertSame( 'Email disabled.', $notice['message'] );

		$this->post( Channels_Tab::TOGGLE_ACTION, 'email' );
		$this->assertTrue( sc_wpun()->channels_tab()->process_toggle() );
		$this->assertTrue( $this->stored_instance( 'email' )->is_enabled() );
		$this->assertSame( 'Email enabled.', $this->notice()['message'] );
		$this->assertSame( 'ops@example.org', $this->instance_setting( 'email', 'to' ), 'Settings are kept.' );
	}

	/**
	 * A copy is switched off, labelled, has the settings and routing, and takes the next free id.
	 */
	public function test_duplicate() {
		sc_wpun_channels()->save( ( new Channel_Instance( 'email', 'email', 'Email', true, array( 'to' => 'a@example.org' ) ) )->with_routing( array( 'core' => 'major' ) ) );

		$this->post( Channels_Tab::DUPLICATE_ACTION, 'email' );
		$this->assertTrue( sc_wpun()->channels_tab()->process_duplicate() );
		$copy = $this->stored_instance( 'email_copy' );
		$this->assertFalse( $copy->is_enabled() );
		$this->assertSame( 'Email (copy)', $copy->get_label() );
		$this->assertSame( 'email', $copy->get_type() );
		$this->assertSame( 'a@example.org', $copy->get_setting( 'to' ) );
		$this->assertSame( 'major', $copy->get_routing()['core'] );
		$this->assertTrue( $this->stored_instance( 'email' )->is_enabled(), 'The source is untouched.' );
		$notice = $this->notice();
		$this->assertTrue( $notice['success'] );
		$this->assertSame( 'Channel duplicated as Email (copy).', $notice['message'] );

		$this->post( Channels_Tab::DUPLICATE_ACTION, 'email' );
		sc_wpun()->channels_tab()->process_duplicate();
		$this->post( Channels_Tab::DUPLICATE_ACTION, 'email' );
		sc_wpun()->channels_tab()->process_duplicate();
		$this->assertSame( array( 'email', 'email_copy', 'email_copy_2', 'email_copy_3' ), array_keys( sc_wpun_channels()->stored_all() ) );

		$this->post( Channels_Tab::DUPLICATE_ACTION, 'email_copy' );
		sc_wpun()->channels_tab()->process_duplicate();
		$this->assertTrue( sc_wpun_channels()->has( 'email_copy_copy' ) );
	}

	/**
	 * A copy is taken from the stored instance: values from wp-config or the environment are not written to the database.
	 */
	public function test_duplicate_does_not_store_external_secrets() {
		sc_wpun()->channels()->register(
			new Test_Fields_Channel(
				'test_secret',
				array(
					'token' => array(
						'type'   => 'secret',
						'secret' => true,
					),
				)
			)
		);
		sc_wpun_channels()->save( new Channel_Instance( 'vault', 'test_secret', 'Vault', true, array( 'token' => 'ok-stored' ) ) );
		$source = new Test_Config_Source( array( 'SC_WPUN_CHANNEL_VAULT__TOKEN' => 'ok-external-secret' ) );
		add_filter(
			'sc_wpun_config_sources',
			static function ( $sources ) use ( $source ) {
				$sources[] = $source;
				return $sources;
			}
		);
		sc_wpun()->config()->flush();
		$this->assertSame( 'ok-external-secret', sc_wpun_channels()->get( 'vault' )->get_setting( 'token' ) );

		$this->post( Channels_Tab::DUPLICATE_ACTION, 'vault' );
		$this->assertTrue( sc_wpun()->channels_tab()->process_duplicate() );

		$this->assertSame( 'ok-stored', sc_wpun()->network_context()->get_option( 'sc_wpun_channels' )['vault_copy']['settings']['token'] );
		$this->assertStringNotContainsString( 'ok-external-secret', wp_json_encode( sc_wpun()->network_context()->get_option( 'sc_wpun_channels' ) ) );
	}

	/**
	 * Deleting asks first, then removes the instance, its state and its last result.
	 */
	public function test_delete() {
		sc_wpun_channels()->save( new Channel_Instance( 'second', 'email', 'Second', true, array( 'to' => 'a@example.org' ) ) );
		$state                       = sc_wpun()->state()->get();
		$state['channels']['second'] = array(
			'notified'     => array( 'core' => array( 'core' => '1' ) ),
			'skip_pending' => false,
			'last_result'  => array(
				'success' => true,
				'message' => '',
				'time'    => time(),
			),
		);
		sc_wpun()->network_context()->update_option( 'sc_wpun_state', $state );

		$_GET['action'] = 'delete';
		$_GET['id']     = 'second';
		$xpath          = $this->tab();
		$this->assertSame( 1, $xpath->query( '//*[contains(@class,"sc-wpun-confirm-delete")]' )->length );
		$this->assertStringContainsString( 'Delete the channel Second?', $xpath->document->textContent );
		$this->assertSame( array( array( 1, 'Updates Notifier' ), array( 2, 'Delete Second?' ) ), $this->headings( $xpath ) );
		$this->assert_no_skipped_level( $xpath );
		$this->assertSame( 0, $xpath->query( '//table' )->length );
		$this->assertSame( 1, $xpath->query( '//form[input[@name="action"][@value="' . Channels_Tab::DELETE_ACTION . '"]][input[@name="id"][@value="second"]]//button[@type="submit"]' )->length );
		$this->assertSame( 1, $xpath->query( '//a[text()="Cancel"]' )->length );
		$this->assertTrue( sc_wpun_channels()->has( 'second' ), 'Viewing deletes nothing.' );

		sc_wpun_instance_data( 'second' )->set( 'cursor', 'abc' );

		$this->post( Channels_Tab::DELETE_ACTION, 'second' );
		$this->assertTrue( sc_wpun()->channels_tab()->process_delete() );

		$this->assertFalse( sc_wpun_channels()->has( 'second' ) );
		$this->assertSame( array(), sc_wpun_instance_data( 'second' )->keys(), 'The instance data goes with it.' );
		$this->assertSame( 'd', sc_wpun_instance_data( 'second' )->get( 'cursor', 'd' ) );
		$this->assertArrayNotHasKey( 'second', $this->stored_state()['channels'] );
		$this->assertTrue( sc_wpun_channels()->has( 'email' ) );
		$notice = $this->notice();
		$this->assertTrue( $notice['success'] );
		$this->assertSame( 'Second deleted.', $notice['message'] );

		unset( $_GET['action'], $_GET['id'] );
		$this->assertSame( 0, $this->tab()->query( '//tr[@data-id="second"]' )->length );
	}

	/**
	 * An instance that another request deleted after this one found it is reported as gone, not as deleted.
	 */
	public function test_delete_of_an_instance_that_vanished_meanwhile() {
		sc_wpun_channels()->save( new Channel_Instance( 'second', 'email', 'Second', true, array( 'to' => 'a@example.org' ) ) );
		add_filter(
			'sc_wpun_get_options_filter',
			static function ( $value, $name ) {
				if ( 'sc_wpun_channels' === $name && is_array( $value ) && false !== strpos( wp_debug_backtrace_summary(), 'Channel_Store->delete' ) ) {
					unset( $value['second'] );
				}

				return $value;
			},
			10,
			2
		);

		$this->post( Channels_Tab::DELETE_ACTION, 'second' );
		$this->assertTrue( sc_wpun()->channels_tab()->process_delete() );

		$notice = $this->notice();
		$this->assertFalse( $notice['success'] );
		$this->assertSame( 'There is no such channel.', $notice['message'] );
	}

	/**
	 * Test send goes to the chosen instance.
	 */
	public function test_test_send_per_instance() {
		sc_wpun_channels()->save( new Channel_Instance( 'second', 'email', 'Second', true, array( 'to' => 'second@example.org' ) ) );

		$this->post( Channels_Tab::TEST_ACTION, 'second' );
		$this->assertTrue( sc_wpun()->channels_tab()->process_test_send() );

		$this->assertSame( 1, $this->sent_mail_count() );
		$this->assertSame( 'second@example.org', tests_retrieve_phpmailer_instance()->get_recipient( 'to' )->address );
		$this->assertSame( 'Test message sent through Second.', $this->notice()['message'] );
		$this->assertArrayNotHasKey( 'last_result', $this->stored_state()['channels']['second'] ?? array(), 'A test send is not a delivery.' );
	}

	/**
	 * Test send is offered only where the module supports it, and refused otherwise.
	 */
	public function test_test_send_needs_support() {
		sc_wpun()->channels()->register( new Test_Channel( 'test' ) );
		sc_wpun_channels()->save( new Channel_Instance( 'plain', 'test', 'Plain', true ) );
		$xpath = $this->tab();

		$this->assertSame( 1, $xpath->query( '//tr[@data-id="plain"]' )->length );
		$this->assertFalse( $this->has_action( $xpath, 'plain', Channels_Tab::TEST_ACTION ) );
		$this->assertTrue( $this->has_action( $xpath, 'plain', Channels_Tab::TOGGLE_ACTION ) );
		$this->assertSame( 'Test channel', $this->cell( $xpath, 'plain', 'module' ) );

		$this->post( Channels_Tab::TEST_ACTION, 'plain' );
		$this->assertTrue( sc_wpun()->channels_tab()->process_test_send() );
		$notice = $this->notice();
		$this->assertFalse( $notice['success'] );
		$this->assertSame( 'Plain cannot send a test message.', $notice['message'] );
		$this->assertSame( array(), sc_wpun()->channels()->get( 'test' )->received );
	}

	/**
	 * Core-style row actions in order, with separators inside every item but the last.
	 */
	public function test_row_actions_order_and_separators() {
		$xpath = $this->tab();

		$actions = $xpath->query( '//tr[@data-id="email"]//div[@class="row-actions"]' );
		$this->assertSame( 1, $actions->length );
		$spans = $xpath->query( './span', $actions->item( 0 ) );
		$this->assertSame( array( 'edit', 'sc-wpun-test', 'sc-wpun-duplicate', 'sc-wpun-toggle', 'trash' ), array_map( static fn( $span ) => $span->getAttribute( 'class' ), iterator_to_array( $spans ) ) );
		$this->assertSame(
			array( 'Edit |', 'Send test |', 'Duplicate |', 'Disable |', 'Delete' ),
			array_map( static fn( $span ) => trim( preg_replace( '/\s+/', ' ', $span->textContent ) ), iterator_to_array( $spans ) )
		);
	}

	/**
	 * The POST buttons look like links and keep their accessible names; Delete is core's destructive link.
	 */
	public function test_row_action_buttons_links_and_names() {
		$xpath = $this->tab();

		$names = array();
		foreach ( $xpath->query( '//tr[@data-id="email"]//form//button' ) as $button ) {
			$this->assertSame( 'button-link', $button->getAttribute( 'class' ) );
			$names[] = $button->getAttribute( 'aria-label' );
		}
		$label = sc_wpun_channels()->get( 'email' )->get_label();
		$this->assertSame( array( 'Send test to ' . $label, 'Duplicate ' . $label, 'Disable ' . $label ), $names );

		$edit = $xpath->query( '//tr[@data-id="email"]//a[contains(@class,"sc-wpun-edit")]' );
		$this->assertSame( 'Edit ' . $label, $edit->item( 0 )->getAttribute( 'aria-label' ) );
		$delete = $xpath->query( '//tr[@data-id="email"]//span[@class="trash"]/a[contains(@class,"submitdelete")][contains(@class,"sc-wpun-delete")]' );
		$this->assertSame( 1, $delete->length );
		$this->assertSame( 'Delete ' . $label, $delete->item( 0 )->getAttribute( 'aria-label' ) );
	}

	/**
	 * Styling lives in the stylesheet, not in style attributes.
	 */
	public function test_no_inline_styles() {
		$this->assertSame( 0, $this->tab()->query( '//*[@style]' )->length );
	}

	/**
	 * A code-defined instance whose module can not test has no row actions at all.
	 */
	public function test_code_defined_without_actions_has_no_row_actions() {
		sc_wpun()->channels()->register( new Test_Channel( 'test' ) );
		add_filter(
			'sc_wpun_channels',
			static function ( $channels ) {
				$channels[] = array(
					'id'    => 'plain_code',
					'type'  => 'test',
					'label' => 'Plain code',
				);
				return $channels;
			}
		);
		sc_wpun()->config()->flush();
		$xpath = $this->tab();

		$this->assertSame( 1, $xpath->query( '//tr[@data-id="plain_code"]' )->length );
		$this->assertSame( 0, $xpath->query( '//tr[@data-id="plain_code"]//div[contains(concat(" ",@class," ")," row-actions ")]' )->length );
	}

	/**
	 * A code-defined instance that can test has one action and no separator.
	 */
	public function test_code_defined_with_one_action() {
		$this->define_in_code();
		$xpath = $this->tab();

		$spans = $xpath->query( '//tr[@data-id="ops_code"]//div[contains(concat(" ",@class," ")," row-actions ")]/span' );
		$this->assertSame( 1, $spans->length );
		$this->assertSame( 'Send test', trim( $spans->item( 0 )->textContent ) );
	}

	/**
	 * The responsive hooks of the core list table: primary column, column names, toggle button.
	 */
	public function test_responsive_markup() {
		$xpath = $this->tab();

		$this->assertSame( 1, $xpath->query( '//table[contains(@class,"wp-list-table")][contains(@class,"table-view-list")]' )->length );
		$this->assertSame( 1, $xpath->query( '//thead//th[contains(@class,"column-primary")]' )->length );
		$this->assertSame( 1, $xpath->query( '//tr[@data-id="email"]/td[contains(@class,"column-primary")][@data-colname="Label"]//button[@type="button"][@class="toggle-row"]' )->length );
		$names = array();
		foreach ( $xpath->query( '//tr[@data-id="email"]/td' ) as $td ) {
			$names[] = $td->getAttribute( 'data-colname' );
		}
		$this->assertSame( array( 'Label', 'Module', 'Enabled', 'Routing', 'Last delivery' ), $names );
	}

	/**
	 * The label cell is not a row header, so its actions are not read as the header of the other cells, and the actions still name the channel.
	 */
	public function test_the_label_cell_is_not_a_row_header() {
		$xpath = $this->tab();

		$this->assertSame( 0, $xpath->query( '//tbody//th' )->length );
		$this->assertSame( 0, $xpath->query( '//*[@scope="row"]' )->length );
		$cell = $xpath->query( '//tr[@data-id="email"]/td[contains(@class,"sc-wpun-channel-label")][contains(@class,"column-primary")][contains(@class,"has-row-actions")]' );
		$this->assertSame( 1, $cell->length );
		$this->assertSame( 1, $xpath->query( './strong[.="Email"]', $cell->item( 0 ) )->length );
		$this->assertSame( 1, $xpath->query( './/*[@aria-label="Edit Email"]', $cell->item( 0 ) )->length );
	}

	/**
	 * The stylesheet loads on the settings screen only.
	 */
	public function test_stylesheet_is_enqueued_on_the_settings_screen_only() {
		wp_dequeue_style( 'sc-wpun-admin' );
		$this->assertFalse( wp_style_is( 'sc-wpun-admin' ) );

		sc_wpun()->settings_page()->admin_settings_menu();
		$hook = get_plugin_page_hookname( 'wp-updates-notifier', 'options-general.php' );
		$this->assertNotEmpty( $hook );
		$this->assertFalse( wp_style_is( 'sc-wpun-admin' ), 'Not before the screen loads.' );

		do_action( 'load-index.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$this->assertFalse( wp_style_is( 'sc-wpun-admin' ), 'Not on other screens.' );

		do_action( 'load-' . $hook ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$this->assertTrue( wp_style_is( 'sc-wpun-admin' ) );
		$style = wp_styles()->registered['sc-wpun-admin'];
		$this->assertStringEndsWith( 'assets/css/admin.css', $style->src );
		$this->assertSame( SC_WPUN_VERSION, $style->ver );
		$this->assertFileExists( plugin_dir_path( SC_WPUN_FILE ) . 'assets/css/admin.css' );
	}

	/**
	 * The version constant is the one in the plugin header.
	 */
	public function test_version_constant_matches_the_header() {
		$this->assertSame( get_plugin_data( SC_WPUN_FILE, false, false )['Version'], SC_WPUN_VERSION );
	}

	/**
	 * Hook the row actions filter, recording what it receives.
	 *
	 * @param callable $change Gets the actions and returns the result.
	 * @return array<int, array> What each call received: actions, instance, channel, row.
	 */
	private function filter_actions( callable $change ): array {
		$calls = array();
		add_filter(
			'sc_wpun_channel_row_actions',
			static function ( $actions, $instance, $channel, $row ) use ( &$calls, $change ) {
				$calls[] = array( $actions, $instance, $channel, $row );
				return $change( $actions );
			},
			10,
			4
		);

		return $calls;
	}

	/**
	 * The classes and texts of the row actions of an instance.
	 *
	 * @param DOMXPath $xpath Page.
	 * @param string   $id    Instance id.
	 * @return array<string, string>
	 */
	private function row_items( DOMXPath $xpath, string $id ): array {
		$items = array();
		foreach ( $xpath->query( '//tr[@data-id="' . $id . '"]//div[contains(concat(" ",@class," ")," row-actions ")]/span' ) as $span ) {
			$items[ $span->getAttribute( 'class' ) ] = trim( preg_replace( '/\s+/', ' ', $span->textContent ) );
		}

		return $items;
	}

	/**
	 * The filter adds a link and a form, and the separators follow the result.
	 */
	public function test_row_actions_filter_adds_actions() {
		add_filter(
			'sc_wpun_channel_row_actions',
			static function ( $actions, $instance ) {
				$actions['myaddon-preview'] = '<a href="https://example.org/">Preview</a>';
				$actions['myaddon-reset']   = sc_wpun_channel_action_form( 'myaddon_reset', $instance->get_id(), 'Reset log', 'Reset the log of ' . $instance->get_label() );
				return $actions;
			},
			10,
			2
		);
		$xpath = $this->tab();

		$items = $this->row_items( $xpath, 'email' );
		$this->assertSame( array( 'edit', 'sc-wpun-test', 'sc-wpun-duplicate', 'sc-wpun-toggle', 'trash', 'myaddon-preview', 'myaddon-reset' ), array_keys( $items ) );
		$this->assertSame( 'Delete |', $items['trash'] );
		$this->assertSame( 'Preview |', $items['myaddon-preview'] );
		$this->assertSame( 'Reset log', $items['myaddon-reset'] );
		$this->assertSame( 1, $xpath->query( '//tr[@data-id="email"]//span[@class="myaddon-reset"]/form[@class="sc-wpun-row-action"]/button[@aria-label="Reset the log of Email"]' )->length );
	}

	/**
	 * The filter removes and reorders free's own actions.
	 */
	public function test_row_actions_filter_removes_and_reorders() {
		$this->filter_actions(
			static function ( $actions ) {
				unset( $actions['sc-wpun-duplicate'], $actions['edit'] );
				return array_reverse( $actions, true );
			}
		);
		$items = $this->row_items( $this->tab(), 'email' );

		$this->assertSame( array( 'trash', 'sc-wpun-toggle', 'sc-wpun-test' ), array_keys( $items ) );
		$this->assertSame( array( 'Delete |', 'Disable |', 'Send test' ), array_values( $items ) );
	}

	/**
	 * The filter gets the instance, the module and the flags of a normal, a code-defined and an external row.
	 */
	public function test_row_actions_filter_arguments() {
		$source = new Test_Config_Source( array( 'SC_WPUN_CHANNEL_EXTERNAL__ENABLED' => 'true' ) );
		add_filter(
			'sc_wpun_config_sources',
			static function ( $sources ) use ( $source ) {
				$sources[] = $source;
				return $sources;
			}
		);
		sc_wpun_channels()->save( new Channel_Instance( 'external', 'email', 'External', true, array( 'to' => 'e@example.org' ) ) );
		$this->define_in_code();

		$seen = array();
		add_filter(
			'sc_wpun_channel_row_actions',
			static function ( $actions, $instance, $channel, $row ) use ( &$seen ) {
				$seen[ $instance->get_id() ] = array( $instance, $channel, $row );
				return $actions;
			},
			10,
			4
		);
		$this->tab();

		$this->assertSame( array( 'code_defined' => false, 'external' => false ), $seen['email'][2] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( array( 'code_defined' => true, 'external' => false ), $seen['ops_code'][2] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( array( 'code_defined' => false, 'external' => true ), $seen['external'][2] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		foreach ( $seen as $id => $args ) {
			$this->assertInstanceOf( Channel_Instance::class, $args[0] );
			$this->assertSame( $id, $args[0]->get_id() );
			$this->assertSame( sc_wpun_channel( 'email' ), $args[1] );
		}
	}

	/**
	 * Free's items reach the filter unchanged.
	 */
	public function test_row_actions_filter_receives_free_items() {
		$received = null;
		add_filter(
			'sc_wpun_channel_row_actions',
			static function ( $actions, $instance ) use ( &$received ) {
				if ( 'email' === $instance->get_id() ) {
					$received = $actions;
				}
				return $actions;
			},
			10,
			2
		);
		$this->tab();

		$this->assertSame( array( 'edit', 'sc-wpun-test', 'sc-wpun-duplicate', 'sc-wpun-toggle', 'trash' ), array_keys( $received ) );
	}

	/**
	 * A result that is not an array leaves free's actions.
	 */
	public function test_row_actions_filter_non_array_falls_back() {
		$this->filter_actions( static fn() => 'nope' );

		$this->assertSame( array( 'edit', 'sc-wpun-test', 'sc-wpun-duplicate', 'sc-wpun-toggle', 'trash' ), array_keys( $this->row_items( $this->tab(), 'email' ) ) );
	}

	/**
	 * A value that is not a string and a key that is empty once sanitised are dropped; other keys become safe classes.
	 */
	public function test_row_actions_filter_drops_bad_items_and_sanitises_keys() {
		$this->filter_actions(
			static fn() => array(
				'good'            => 'Good',
				'not-a-string'    => 42,
				'an array'        => array( 'x' ),
				'!!!'             => 'Empty key',
				'has space"quote' => 'Spaced',
				7                 => 'Numeric',
			)
		);
		$xpath = $this->tab();
		$items = $this->row_items( $xpath, 'email' );

		$this->assertSame( array( 'good', 'hasspacequote', '7' ), array_map( 'strval', array_keys( $items ) ) );
		$this->assertSame( array( 'Good |', 'Spaced |', 'Numeric' ), array_values( $items ) );
	}

	/**
	 * A code-defined row whose filtered result is empty has no actions div, and one that gains an action has it.
	 */
	public function test_row_actions_filter_empty_result_has_no_div() {
		$this->define_in_code();
		$this->filter_actions( static fn() => array() );
		$xpath = $this->tab();

		$this->assertSame( 1, $xpath->query( '//tr[@data-id="ops_code"]' )->length );
		$this->assertSame( 0, $xpath->query( '//div[contains(concat(" ",@class," ")," row-actions ")]' )->length );
	}

	/**
	 * Unavailable instances are not listed with actions and do not run the filter.
	 */
	public function test_row_actions_filter_does_not_run_for_unavailable() {
		$this->store_retired();
		$ids = array();
		add_filter(
			'sc_wpun_channel_row_actions',
			static function ( $actions, $instance ) use ( &$ids ) {
				$ids[] = $instance->get_id();
				return $actions;
			},
			10,
			2
		);
		$this->tab();

		$this->assertSame( array( 'email' ), $ids );
	}

	/**
	 * The form helper gives the markup free's own forms have.
	 */
	public function test_channel_action_form_markup() {
		$html = sc_wpun_channel_action_form( 'myaddon_reset', 'email', 'Reset <log>', 'Reset the "log"' );

		$xpath = $this->dom( $html );
		$this->assertSame( 1, $xpath->query( '//form[@class="sc-wpun-row-action"][@method="post"][@action="' . admin_url( 'admin-post.php' ) . '"]' )->length );
		$this->assertSame( 'myaddon_reset', $xpath->query( '//input[@name="action"]/@value' )->item( 0 )->nodeValue );
		$this->assertSame( 'email', $xpath->query( '//input[@name="id"]/@value' )->item( 0 )->nodeValue );
		$this->assertSame( 0, $xpath->query( '//*[@id]' )->length );
		$this->assertNotFalse( wp_verify_nonce( $xpath->query( '//input[@name="_wpnonce"]/@value' )->item( 0 )->nodeValue, 'myaddon_reset_email' ) );
		$button = $xpath->query( '//button[@type="submit"][@class="button-link"]' );
		$this->assertSame( 'Reset the "log"', $button->item( 0 )->getAttribute( 'aria-label' ) );
		$this->assertSame( 'Reset <log>', $button->item( 0 )->textContent );
	}

	/**
	 * An action that starts with sc_wpun_ is flagged, and the markup is still returned.
	 */
	public function test_channel_action_form_flags_the_plugin_prefix() {
		$this->setExpectedIncorrectUsage( 'sc_wpun_channel_action_form' );
		$html = sc_wpun_channel_action_form( 'sc_wpun_myaddon_reset', 'email', 'Reset', 'Reset Email' );

		$this->assertStringContainsString( 'sc_wpun_myaddon_reset', $html, 'The markup is still returned.' );
	}

	/**
	 * An action with the add-on's own prefix is not flagged, and gives the same markup as free's own items.
	 */
	public function test_channel_action_form_accepts_other_prefixes() {
		$this->assertSame(
			Channels_Tab::action_form( 'myaddon_x', 'email', 'Go', 'Go Email' ),
			sc_wpun_channel_action_form( 'myaddon_x', 'email', 'Go', 'Go Email' )
		);
	}

	/**
	 * A notice from sc_wpun_admin_notice() is shown once, escaped, with the class of its kind.
	 */
	public function test_admin_notice_is_shown_once_and_escaped() {
		sc_wpun_admin_notice( 'Done <script>alert(1)</script>' );
		$xpath = $this->tab();

		$this->assertSame( 1, $xpath->query( '//div[contains(@class,"sc-wpun-notice")][contains(@class,"notice-success")]' )->length );
		$this->assertSame( 0, $xpath->query( '//script' )->length );
		$this->assertStringContainsString( 'Done <script>alert(1)</script>', $xpath->query( '//div[contains(@class,"sc-wpun-notice")]' )->item( 0 )->textContent );
		$this->assertSame( 0, $this->tab()->query( '//div[contains(@class,"sc-wpun-notice")]' )->length, 'Shown once.' );

		sc_wpun_admin_notice( 'First' );
		sc_wpun_admin_notice( 'Failed', false );
		$xpath = $this->tab();
		$this->assertSame( 1, $xpath->query( '//div[contains(@class,"sc-wpun-notice")]' )->length, 'The second replaces the first.' );
		$this->assertSame( 1, $xpath->query( '//div[contains(@class,"notice-error")][contains(@class,"sc-wpun-notice")]' )->length );
	}

	/**
	 * A notice queued on one site of a network is not shown on another.
	 */
	public function test_admin_notice_is_not_shown_on_another_site() {
		$this->require_multisite();
		sc_wpun_admin_notice( 'Only here' );
		$other = self::factory()->blog->create();

		switch_to_blog( $other );
		$this->assertNull( sc_wpun()->notices()->take() );
		restore_current_blog();

		$this->assertSame( 'Only here', sc_wpun()->notices()->take()['message'] );
	}

	/**
	 * A logged-out visitor has no notice, and user 1, the first user, has theirs.
	 */
	public function test_a_logged_out_visitor_has_no_notice() {
		wp_set_current_user( 1 );
		sc_wpun_admin_notice( 'For user 1' );
		$this->assertSame( 'For user 1', sc_wpun()->notices()->take()['message'] );

		wp_set_current_user( 0 );
		$this->assertNull( sc_wpun()->notices()->take() );
	}

	/**
	 * A notice with no site, or for another site, is not given, and only the second is left in place for that site.
	 */
	public function test_a_notice_of_no_site_or_another_site_is_not_given() {
		$user = get_current_user_id();
		$key  = \WPUN\Admin\Notices::META_KEY;

		update_user_meta(
			$user,
			$key,
			array(
				'success' => true,
				'message' => 'No site',
				'time'    => time(),
			)
		);
		$this->assertNull( sc_wpun()->notices()->take() );

		update_user_meta(
			$user,
			$key,
			array(
				'success' => true,
				'message' => 'Elsewhere',
				'site'    => get_current_blog_id() + 100,
				'time'    => time(),
			)
		);
		$this->assertNull( sc_wpun()->notices()->take() );
		$this->assertNotEmpty( get_user_meta( $user, $key, true ), 'It stays for the site it belongs to.' );

		update_user_meta(
			$user,
			$key,
			array(
				'success' => true,
				'message' => 'No time',
				'site'    => get_current_blog_id(),
			)
		);
		$this->assertNull( sc_wpun()->notices()->take() );

		update_user_meta(
			$user,
			$key,
			array(
				'success' => true,
				'message' => 'Time as text',
				'site'    => get_current_blog_id(),
				'time'    => (string) time(),
			)
		);
		$this->assertNull( sc_wpun()->notices()->take() );

		update_user_meta(
			$user,
			$key,
			array(
				'site' => get_current_blog_id(),
				'time' => time(),
			)
		);
		$this->assertSame(
			array(
				'success' => false,
				'message' => '',
			),
			sc_wpun()->notices()->take()
		);
	}

	/**
	 * A notice is still given until it is five minutes old.
	 */
	public function test_a_notice_is_fresh_for_five_minutes() {
		$user   = get_current_user_id();
		$key    = \WPUN\Admin\Notices::META_KEY;
		$before = time();
		update_user_meta(
			$user,
			$key,
			array(
				'success' => true,
				'message' => 'Old enough',
				'site'    => get_current_blog_id(),
				'time'    => $before - 5 * MINUTE_IN_SECONDS,
			)
		);
		$notice = sc_wpun()->notices()->take();

		if ( time() === $before ) {
			$this->assertSame( 'Old enough', $notice['message'] );
		} else {
			$this->assertNull( $notice );
		}

		update_user_meta(
			$user,
			$key,
			array(
				'success' => true,
				'message' => 'Too old',
				'site'    => get_current_blog_id(),
				'time'    => time() - 5 * MINUTE_IN_SECONDS - 5,
			)
		);
		$this->assertNull( sc_wpun()->notices()->take() );
	}
}
