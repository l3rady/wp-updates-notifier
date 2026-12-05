<?php
/**
 * The Site Health tests and the debug information (#80).
 *
 * @package wp-updates-notifier
 */

use WPUN\Channel_Instance;
use WPUN\Scheduler;
use WPUN\Site_Health;

/**
 * Every status of every test, their boundaries, and what the site info shows and never shows.
 */
class Test_Site_Health extends WPUN_Test_Case {

	const SECRET = 'bad-SECRET-VALUE-123';
	const HOUR   = 3600;

	/**
	 * Start with hourly checks and the email channel on.
	 */
	public function set_up() {
		parent::set_up();

		$this->save_settings();
		$this->save_state();
		wp_clear_scheduled_hook( Scheduler::CRON_NAME );
	}

	/**
	 * Remove what tests registered.
	 */
	public function tear_down() {
		sc_wpun()->channels()->unregister( 'test_secret' );
		wp_clear_scheduled_hook( Scheduler::CRON_NAME );
		parent::tear_down();
	}

	/**
	 * Schedule the check with its next run at a time.
	 *
	 * @param int    $timestamp When it is due.
	 * @param string $schedule  Schedule name.
	 */
	private function schedule( $timestamp, $schedule = 'hourly' ) {
		wp_clear_scheduled_hook( Scheduler::CRON_NAME );
		wp_schedule_event( $timestamp, $schedule, Scheduler::CRON_NAME );
	}

	/**
	 * Site Health with WP-Cron switched on or off, since the constant cannot be changed in a test.
	 *
	 * @param bool $disabled Whether DISABLE_WP_CRON is set.
	 * @return Site_Health
	 */
	private function site_health( $disabled ) {
		$plugin = sc_wpun();

		return new class( $plugin->settings(), $plugin->state(), $plugin->channel_store(), new WPUN\Config_Report( $plugin->config(), $plugin->settings(), $plugin->channel_store(), $plugin->settings_groups() ), $plugin->status_report(), $plugin->settings_groups(), $disabled ) extends Site_Health {
			/**
			 * Whether DISABLE_WP_CRON is set.
			 *
			 * @var bool
			 */
			private $disabled;

			/**
			 * Constructor.
			 *
			 * @param WPUN\Settings        $settings Settings.
			 * @param WPUN\State           $state    State.
			 * @param WPUN\Channel_Store   $store    Instances.
			 * @param WPUN\Config_Report   $config   Configuration report.
			 * @param WPUN\Status_Report   $report   Report.
			 * @param WPUN\Settings_Groups $groups  Settings groups.
			 * @param bool                 $disabled Whether DISABLE_WP_CRON is set.
			 */
			public function __construct( $settings, $state, $store, $config, $report, $groups, $disabled ) {
				parent::__construct( $settings, $state, $store, $config, $report, $groups );
				$this->disabled = $disabled;
			}

			/**
			 * Whether DISABLE_WP_CRON is set.
			 *
			 * @return bool
			 */
			protected function wp_cron_disabled(): bool {
				return $this->disabled;
			}
		};
	}

	/**
	 * The result of a test as the Site Health screen would get it.
	 *
	 * @param string           $name   Test name.
	 * @param Site_Health|null $health Site Health to ask, the plugin's own by default.
	 * @return array|null Null if the test is not added.
	 */
	private function result( $name, $health = null ) {
		$tests = null === $health ? apply_filters( 'site_status_tests', array( 'direct' => array() ) ) : $health->add_tests( array( 'direct' => array() ) );
		if ( ! isset( $tests['direct'][ $name ] ) ) {
			return null;
		}
		$result = call_user_func( $tests['direct'][ $name ]['test'] );
		$this->assertSame( $name, $result['test'] );
		$this->assertSame( 'Updates Notifier', $result['badge']['label'] );
		$this->assertSame(
			array(
				'good'        => 'blue',
				'recommended' => 'orange',
				'critical'    => 'red',
			)[ $result['status'] ],
			$result['badge']['color']
		);
		$this->assertStringContainsString( 'page=wp-updates-notifier', $result['actions'] );

		return $result;
	}

	/**
	 * Store a delivery result for an instance.
	 *
	 * @param string $id      Instance id.
	 * @param bool   $success Whether it worked.
	 * @param string $message Message.
	 */
	private function save_last_result( $id, $success, $message ) {
		$state                    = sc_wpun()->state()->get();
		$state['channels'][ $id ] = array(
			'notified'     => array(),
			'skip_pending' => false,
			'last_result'  => array(
				'success' => $success,
				'message' => $message,
				'time'    => time(),
			),
		);
		sc_wpun()->network_context()->update_option( 'sc_wpun_state', $state );
	}

	/**
	 * Register a module with a secret field and an enabled instance of it.
	 */
	private function add_secret_instance() {
		sc_wpun()->channels()->register(
			new Test_Fields_Channel(
				'test_secret',
				array(
					'token' => array(
						'type'   => 'secret',
						'secret' => true,
					),
					'label' => array( 'type' => 'text' ),
				)
			)
		);
		sc_wpun_channels()->save( new Channel_Instance( 'vault', 'test_secret', 'Vault', true, array( 'token' => self::SECRET ) ) );
	}

	/**
	 * Add a source of configuration values.
	 *
	 * @param array $values Values by key.
	 */
	private function add_source( array $values ) {
		$source = new Test_Config_Source( $values );
		add_filter(
			'sc_wpun_config_sources',
			static function ( $sources ) use ( $source ) {
				$sources[] = $source;
				return $sources;
			}
		);
		sc_wpun()->config()->flush();
	}

	/**
	 * The site info section, serialised.
	 *
	 * @return string
	 */
	private function debug_text() {
		return wp_json_encode( apply_filters( 'debug_information', array() )[ Site_Health::SECTION ] );
	}

	// The schedule.

	/**
	 * A scheduled check that is on time is good, and the description has the frequency, next and last check.
	 */
	public function test_schedule_is_good_when_on_time() {
		$this->schedule( time() + self::HOUR );
		$this->save_state( time() - 60 );

		$result = $this->result( 'sc_wpun_schedule' );

		$this->assertSame( 'good', $result['status'] );
		$this->assertStringContainsString( 'Frequency: hourly', $result['description'] );
		$this->assertStringContainsString( 'Next check: ', $result['description'] );
		$this->assertStringNotContainsString( 'Last check: never', $result['description'] );
		$this->assertEmpty( $this->http_requests, 'No request.' );
	}

	/**
	 * Without the event nothing is checked.
	 */
	public function test_schedule_is_critical_when_not_scheduled() {
		$this->save_state( time() - 60 );

		$result = $this->result( 'sc_wpun_schedule' );

		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'Next check: not scheduled', $result['description'] );
	}

	/**
	 * A check that was never made and is more than twice its interval late is critical; a minute inside the limit is not.
	 */
	public function test_schedule_overdue_boundary_without_a_last_check() {
		$this->schedule( time() - 2 * self::HOUR + 60 );
		$this->assertSame( 'good', $this->result( 'sc_wpun_schedule' )['status'], 'Just inside twice the interval.' );
		$this->assertStringContainsString( 'Last check: never', $this->result( 'sc_wpun_schedule' )['description'] );

		$this->schedule( time() - 2 * self::HOUR - 60 );
		$this->assertSame( 'critical', $this->result( 'sc_wpun_schedule' )['status'], 'Just outside twice the interval.' );
	}

	/**
	 * A recent check proves checks run even though the event never fires (a server cron runs them); an old one does not.
	 */
	public function test_schedule_last_check_boundary() {
		$this->schedule( time() - 10 * self::HOUR );

		$this->save_state( time() - 3 * self::HOUR + 60 );
		$this->assertSame( 'good', $this->result( 'sc_wpun_schedule' )['status'], 'Just inside three intervals.' );

		$this->save_state( time() - 3 * self::HOUR - 60 );
		$this->assertSame( 'critical', $this->result( 'sc_wpun_schedule' )['status'], 'Just outside three intervals.' );

		$this->save_state( false );
		$this->assertSame( 'critical', $this->result( 'sc_wpun_schedule' )['status'], 'Never checked.' );
	}

	/**
	 * The limits follow the frequency.
	 */
	public function test_schedule_uses_the_interval_of_the_frequency() {
		$this->save_settings( array( 'frequency' => 'daily' ) );
		$this->schedule( time() - 2 * DAY_IN_SECONDS + 60, 'daily' );

		$this->assertSame( 'good', $this->result( 'sc_wpun_schedule' )['status'] );

		$this->schedule( time() - 2 * DAY_IN_SECONDS - 60, 'daily' );
		$this->assertSame( 'critical', $this->result( 'sc_wpun_schedule' )['status'] );
	}

	/**
	 * A frequency that is no longer offered raises no notice: the event keeps its interval, or the default is used.
	 */
	public function test_schedule_with_a_frequency_that_is_not_offered() {
		$this->save_settings( array( 'frequency' => 'weekly' ) );
		add_filter( 'sc_wpun_frequencies', static fn() => array( 'hourly', 'daily' ) );

		// The event keeps the interval WordPress stored with it.
		$this->schedule( time() - 2 * WEEK_IN_SECONDS + 60, 'weekly' );
		$this->assertSame( 'good', $this->result( 'sc_wpun_schedule' )['status'] );
		$this->schedule( time() - 2 * WEEK_IN_SECONDS - 60, 'weekly' );
		$this->assertSame( 'critical', $this->result( 'sc_wpun_schedule' )['status'] );

		// Without an event it is critical, and nothing is undefined.
		wp_clear_scheduled_hook( Scheduler::CRON_NAME );
		$this->assertSame( 'critical', $this->result( 'sc_wpun_schedule' )['status'] );

		// An event whose schedule has gone is measured with the default frequency.
		wp_schedule_event( time() - 2 * self::HOUR - 60, 'hourly', Scheduler::CRON_NAME );
		$this->assertSame( 'critical', $this->result( 'sc_wpun_schedule' )['status'] );
	}

	// WP-Cron.

	/**
	 * The test is only there while WP-Cron is switched off.
	 */
	public function test_wp_cron_test_is_only_added_when_disabled() {
		$this->assertNull( $this->result( 'sc_wpun_wp_cron', $this->site_health( false ) ) );
		$this->assertNotNull( $this->result( 'sc_wpun_wp_cron', $this->site_health( true ) ) );
	}

	/**
	 * Switched off with no recent check is a recommendation; a recent check from a server cron makes it good.
	 */
	public function test_wp_cron_disabled_statuses() {
		$health = $this->site_health( true );

		$this->save_state( time() - 3 * self::HOUR - 60 );
		$result = $this->result( 'sc_wpun_wp_cron', $health );
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'wp updates-notifier check', $result['description'] );

		$this->save_state( false );
		$this->assertSame( 'recommended', $this->result( 'sc_wpun_wp_cron', $health )['status'] );

		$this->save_state( time() - 3 * self::HOUR + 60 );
		$result = $this->result( 'sc_wpun_wp_cron', $health );
		$this->assertSame( 'good', $result['status'] );
		$this->assertStringContainsString( 'server cron', $result['description'] );
	}

	// Channels.

	/**
	 * A channel that is on and available is good; nothing on is a recommendation, not critical.
	 */
	public function test_channels_statuses() {
		$this->assertSame( 'good', $this->result( 'sc_wpun_channels' )['status'] );

		$this->save_settings( array( 'email_notifications' => 0 ) );
		$result = $this->result( 'sc_wpun_channels' );
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'nothing will be sent', $result['description'] );
	}

	/**
	 * An enabled instance without its module cannot send, so it does not count.
	 */
	public function test_channels_ignores_an_instance_without_its_module() {
		$this->save_settings( array( 'email_notifications' => 0 ) );
		sc_wpun_channels()->save( new Channel_Instance( 'gone', 'gone_module', 'Gone', true ) );

		$this->assertSame( 'recommended', $this->result( 'sc_wpun_channels' )['status'] );
	}

	/**
	 * Instances that are on but whose module is missing are listed with the reason.
	 */
	public function test_channel_modules_statuses() {
		$this->assertSame( 'good', $this->result( 'sc_wpun_channel_modules' )['status'] );

		sc_wpun_channels()->save( new Channel_Instance( 'gone', 'gone_module', 'Gone <b>one</b>', true ) );
		sc_wpun_channels()->save( new Channel_Instance( 'off', 'off_module', 'Switched off', false ) );
		$result = $this->result( 'sc_wpun_channel_modules' );

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'Gone &lt;b&gt;one&lt;/b&gt;', $result['description'] );
		$this->assertStringContainsString( 'unknown module', $result['description'] );
		$this->assertStringNotContainsString( 'Switched off', $result['description'], 'A channel that is off is not a problem.' );
	}

	/**
	 * Slack is a channel like any other: a stored instance with a module is fine, and there is no test of its own.
	 */
	public function test_slack_has_no_test_of_its_own() {
		sc_wpun_channels()->save( new Channel_Instance( 'slack', 'slack', 'Slack', true, array( 'webhook_url' => 'https://hooks.slack.com/services/T000/B000/XXXX' ) ) );

		$this->assertSame( 'good', $this->result( 'sc_wpun_channel_modules' )['status'] );
		$this->assertNull( $this->result( 'sc_wpun_slack' ), 'The notice about Slack is gone.' );
	}

	/**
	 * An enabled instance whose module is gone is listed, whatever its type.
	 */
	public function test_an_instance_without_its_module_is_listed() {
		sc_wpun_channels()->save( new Channel_Instance( 'retired', 'retired', 'Retired', true ) );

		$result = $this->result( 'sc_wpun_channel_modules' );

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'retired', $result['description'] );
	}

	/**
	 * A failed last delivery of an enabled instance is listed with its message; a later success clears it.
	 */
	public function test_channel_delivery_statuses() {
		$this->assertSame( 'good', $this->result( 'sc_wpun_channel_delivery' )['status'] );

		$this->save_last_result( 'email', true, 'Sent.' );
		$this->assertSame( 'good', $this->result( 'sc_wpun_channel_delivery' )['status'] );

		$this->save_last_result( 'email', false, 'The server said <no>.' );
		$result = $this->result( 'sc_wpun_channel_delivery' );
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'The server said &lt;no&gt;.', $result['description'] );
		$this->assertStringContainsString( 'Email', $result['description'] );

		$this->save_settings( array( 'email_notifications' => 0 ) );
		$this->save_last_result( 'email', false, 'Old failure.' );
		$this->assertSame( 'good', $this->result( 'sc_wpun_channel_delivery' )['status'], 'A channel that is off is not reported.' );
		$this->assertEmpty( $this->http_requests, 'No request.' );
	}

	// Debug information.

	/**
	 * The section is public, not private, and lists settings with their source, the schedule and the channels.
	 */
	public function test_debug_info_lists_settings_schedule_and_channels() {
		$this->schedule( time() + self::HOUR );
		$this->save_state( time() - 60 );
		$this->save_last_result( 'email', false, 'It failed.' );

		$section = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ];

		$this->assertSame( 'WP Updates Notifier', $section['label'] );
		$this->assertArrayNotHasKey( 'private', $section );
		$this->assertSame( 'hourly (database)', $section['fields']['setting_frequency']['value'] );
		$this->assertSame( 'hourly', $section['fields']['schedule_frequency']['value'] );
		$this->assertStringNotContainsString( 'never', $section['fields']['schedule_last']['value'] );
		$this->assertContains( $section['fields']['wp_cron_disabled']['debug'], array( 'true', 'false' ) );
		$this->assertStringContainsString( 'Module: email', $section['fields']['channel_email']['value'], 'Shown in the site language.' );
		$this->assertStringContainsString( 'Enabled: Yes', $section['fields']['channel_email']['value'] );
		$channel = $section['fields']['channel_email']['debug'];
		$this->assertStringContainsString( 'module: email', $channel, 'Copied in English.' );
		$this->assertStringContainsString( 'availability: available', $channel );
		$this->assertStringContainsString( 'enabled: yes', $channel );
		$this->assertStringContainsString( 'failure', $channel );
		$this->assertStringContainsString( 'It failed.', $channel );
		$this->assertStringContainsString( 'format: text (database)', $channel );
		$this->assertEmpty( $this->http_requests, 'No request.' );
	}

	/**
	 * The muted items show by name and kind, without user names, and "None" when there are none.
	 */
	public function test_debug_info_lists_muted_items_without_users() {
		sc_wpun()->network_context()->delete_option( 'sc_wpun_muted' );
		$section = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ];
		$this->assertSame( 'None', $section['fields']['muted']['value'] );

		$user_id = self::factory()->user->create( array( 'user_login' => 'secretmuter' ) );
		wp_set_current_user( $user_id );
		sc_wpun_mutes()->mute( 'plugin', 'hello.php' );
		sc_wpun_mutes()->mute( 'plugin', 'gone/gone.php', '3.0.0' );

		$section = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ];

		$this->assertSame( 'Muted plugins and themes', $section['fields']['muted']['label'] );
		$this->assertSame( 'Hello Dolly (plugin, always); gone/gone.php (plugin, version 3.0.0)', $section['fields']['muted']['value'] );
		$this->assertStringNotContainsString( 'secretmuter', wp_json_encode( $section ) );
		sc_wpun()->network_context()->delete_option( 'sc_wpun_muted' );
	}

	/**
	 * The source of a setting shows, and a value that is not valid is listed by key and source only.
	 */
	public function test_debug_info_shows_sources_and_config_problems() {
		$this->add_source(
			array(
				'SC_WPUN_SETTING_FREQUENCY'   => 'daily',
				'SC_WPUN_SETTING_NOTIFY_CORE' => 'every-so-often',
			)
		);

		$section = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ];

		$this->assertStringStartsWith( 'daily (', $section['fields']['setting_frequency']['value'] );
		$this->assertStringNotContainsString( '(database)', $section['fields']['setting_frequency']['value'] );
		$this->assertSame( 'daily (Test vault)', $section['fields']['setting_frequency']['value'] );
		$this->assertSame( 'all (database)', $section['fields']['setting_notify_core']['value'], 'The invalid value is not used.' );
		$this->assertSame( 'Configuration problem', $section['fields']['problem_0']['label'] );
		$this->assertStringContainsString( 'SC_WPUN_SETTING_NOTIFY_CORE', $section['fields']['problem_0']['value'] );
		$this->assertStringNotContainsString( 'every-so-often', $this->debug_text() );
	}

	/**
	 * A secret is set or not set, whatever the source.
	 */
	public function test_debug_info_never_shows_a_secret() {
		$this->add_secret_instance();

		$text = $this->debug_text();
		$this->assertStringContainsString( 'token: set (database)', $text );
		$this->assertStringNotContainsString( self::SECRET, $text );

		sc_wpun_channels()->save( new Channel_Instance( 'vault', 'test_secret', 'Vault', true ) );
		$this->add_source( array( 'SC_WPUN_CHANNEL_VAULT__TOKEN' => self::SECRET ) );
		$text = $this->debug_text();
		$this->assertStringContainsString( 'token:', $text );
		$this->assertStringNotContainsString( self::SECRET, $text );
	}

	/**
	 * No email address is left anywhere in the section: not in values, labels, messages or encoded lists.
	 */
	public function test_debug_info_masks_email_addresses() {
		$this->save_settings(
			array(
				'notify_to'       => 'ops@example.org, admin@example.com',
				'notify_from'     => 'Notifier <notifier@example.org>',
				'notify_reply_to' => 'reply.to+tag@sub.example.co.uk',
			)
		);
		sc_wpun_channels()->save( new Channel_Instance( 'person', 'gone_module', 'Mail to boss@example.net', true ) );
		$this->save_last_result( 'email', false, 'Invalid address: (From): wordpress@localhost' );
		$this->add_source( array( 'SC_WPUN_SETTING_FREQUENCY' => 'bad@example.org' ) );

		$text = $this->debug_text();

		$this->assertDoesNotMatchRegularExpression( '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+/', $text, 'No address at all.' );
		foreach ( array( 'ops', 'admin@', 'notifier@', 'reply.to', 'boss', 'wordpress@', 'bad@' ) as $part ) {
			$this->assertStringNotContainsString( $part . ( '@' === substr( $part, -1 ) ? '' : '@' ), $text );
		}
		$this->assertStringContainsString( '[email redacted]', $text );
		$this->assertStringContainsString( 'Invalid address: (From): [email redacted]', $text );
	}

	/**
	 * DISABLE_WP_CRON shows in the site info.
	 */
	public function test_debug_info_shows_wp_cron_switched_off() {
		$info = $this->site_health( true )->add_debug_info( array() );

		$this->assertSame( 'true', $info[ Site_Health::SECTION ]['fields']['wp_cron_disabled']['debug'] );
	}

	/**
	 * Something other than arrays passes through untouched.
	 */
	public function test_filters_pass_other_values_through() {
		$health = $this->site_health( false );

		$this->assertSame( 'x', $health->add_tests( 'x' ) );
		$this->assertSame( 'x', $health->add_debug_info( 'x' ) );
	}

	// Exact texts.

	/**
	 * The schedule details as the tests print them.
	 *
	 * @return string
	 */
	private function schedule_details() {
		$schedule = sc_wpun()->status_report()->schedule();

		return '<ul><li>Frequency: ' . $schedule['frequency'] . '</li><li>Next check: ' . $schedule['next_run'] . '</li><li>Last check: ' . $schedule['last_check'] . '</li></ul>';
	}

	/**
	 * Each test has its label in the list of tests.
	 */
	public function test_the_labels_of_the_tests() {
		$tests = $this->site_health( true )->add_tests( array( 'direct' => array() ) )['direct'];

		$this->assertSame(
			array(
				'sc_wpun_schedule'         => 'WP Updates Notifier checks for updates',
				'sc_wpun_wp_cron'          => 'WP-Cron is switched off for WP Updates Notifier',
				'sc_wpun_channels'         => 'WP Updates Notifier has a channel to send through',
				'sc_wpun_channel_modules'  => 'The modules of the WP Updates Notifier channels are available',
				'sc_wpun_channel_delivery' => 'The last notification of each WP Updates Notifier channel was delivered',
			),
			wp_list_pluck( $tests, 'label' )
		);
	}

	/**
	 * The schedule test says what it found, with the schedule below.
	 */
	public function test_the_schedule_texts() {
		$this->schedule( time() + self::HOUR );
		$this->save_state( time() - 60 );
		$good = $this->result( 'sc_wpun_schedule' );

		$this->assertSame( 'WP Updates Notifier checks for updates', $good['label'] );
		$this->assertSame( '<p>The update check is scheduled and running.</p>' . $this->schedule_details(), $good['description'] );

		wp_clear_scheduled_hook( Scheduler::CRON_NAME );
		$missing = $this->result( 'sc_wpun_schedule' );
		$this->assertSame( 'WP Updates Notifier is not checking for updates', $missing['label'] );
		$this->assertSame( '<p>The update check is not scheduled, so no update will be reported.</p>' . $this->schedule_details(), $missing['description'] );

		$this->schedule( time() - 10 * self::HOUR );
		$this->save_state( false );
		$late = $this->result( 'sc_wpun_schedule' );
		$this->assertSame( 'WP Updates Notifier is not checking for updates', $late['label'] );
		$this->assertSame( '<p>The update checks are not running. The next one is long overdue and none ran lately. WP-Cron may not be running on this site.</p>' . $this->schedule_details(), $late['description'] );
	}

	/**
	 * The limit is the interval of the frequency of the settings, whatever the event was scheduled with.
	 */
	public function test_the_interval_is_the_one_of_the_frequency() {
		$this->save_settings( array( 'frequency' => 'daily' ) );
		$this->schedule( time() - 3 * self::HOUR, 'hourly' );

		$this->assertSame( 'good', $this->result( 'sc_wpun_schedule' )['status'] );
	}

	/**
	 * An event with no interval is measured with the default frequency, when its frequency is not offered.
	 */
	public function test_an_event_without_an_interval_gets_the_default() {
		$this->save_settings( array( 'frequency' => 'weekly' ) );
		add_filter( 'sc_wpun_frequencies', static fn() => array( 'hourly', 'daily' ) );
		add_filter(
			'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- A schedule with no interval is what the test is about.
			static function ( $schedules ) {
				$schedules['zero'] = array(
					'interval' => 0,
					'display'  => 'Zero',
				);
				return $schedules;
			}
		);
		wp_clear_scheduled_hook( Scheduler::CRON_NAME );
		wp_schedule_event( time() - 90 * MINUTE_IN_SECONDS, 'zero', Scheduler::CRON_NAME );

		$this->assertSame( 'good', $this->result( 'sc_wpun_schedule' )['status'], 'Ninety minutes late is inside twice the default hour.' );
	}

	/**
	 * The WP-Cron test says why.
	 */
	public function test_the_wp_cron_texts() {
		$health = $this->site_health( true );
		$this->save_state( false );
		$bad = $this->result( 'sc_wpun_wp_cron', $health );

		$this->assertSame( 'WP-Cron is switched off, so WP Updates Notifier may not check', $bad['label'] );
		$this->assertSame( '<p>DISABLE_WP_CRON is set and no update check ran lately. Make a server cron request wp-cron.php regularly, or run &quot;wp updates-notifier check&quot; from a server cron.</p>', $bad['description'] );

		$this->save_state( time() - 60 );
		$good = $this->result( 'sc_wpun_wp_cron', $health );
		$this->assertSame( 'WP Updates Notifier checks run from a server cron', $good['label'] );
		$this->assertSame( '<p>WP-Cron is switched off, and the update checks are running from a server cron.</p>', $good['description'] );
	}

	/**
	 * The channel tests say why.
	 */
	public function test_the_channel_texts() {
		$on = $this->result( 'sc_wpun_channels' );
		$this->assertSame( 'WP Updates Notifier has a channel to send through', $on['label'] );
		$this->assertSame( '<p>At least one channel is switched on and can send.</p>', $on['description'] );

		$modules = $this->result( 'sc_wpun_channel_modules' );
		$this->assertSame( 'The modules of the WP Updates Notifier channels are available', $modules['label'] );
		$this->assertSame( '<p>Every channel that is switched on has its module.</p>', $modules['description'] );

		$delivery = $this->result( 'sc_wpun_channel_delivery' );
		$this->assertSame( 'The last notification of each WP Updates Notifier channel was delivered', $delivery['label'] );
		$this->assertSame( '<p>No channel that is switched on failed its last delivery.</p>', $delivery['description'] );

		sc_wpun_channels()->save( new Channel_Instance( 'email', 'email', 'Email', false, array( 'to' => 'a@example.org' ) ) );
		$off = $this->result( 'sc_wpun_channels' );
		$this->assertSame( 'WP Updates Notifier has no channel to send through', $off['label'] );
		$this->assertSame( '<p>No channel is switched on and able to send, so nothing will be sent. Switch a channel on if you want to be told about updates.</p>', $off['description'] );
	}

	/**
	 * A channel without its module is listed with its type and why.
	 */
	public function test_the_channel_modules_text_with_a_problem() {
		sc_wpun_channels()->save( new Channel_Instance( 'gone', 'nomodule', 'Gone <b>', true ) );

		$result = $this->result( 'sc_wpun_channel_modules' );

		$this->assertSame( 'Some WP Updates Notifier channels cannot send', $result['label'] );
		$this->assertSame( '<p>These channels are switched on, but their module is not available, so nothing is sent through them. Activate the add-on that provides the module, or switch the channel off.</p><ul><li>Gone &lt;b&gt; (<code>nomodule</code>): unknown module</li></ul>', $result['description'] );
	}

	/**
	 * Every channel that failed is listed, with its label, the time and the message.
	 */
	public function test_the_delivery_text_lists_every_failure() {
		sc_wpun_channels()->save( new Channel_Instance( 'second', 'email', 'Second', true, array( 'to' => 'b@example.org' ) ) );
		$state                       = sc_wpun()->state()->get();
		$state['channels']['email']  = array(
			'notified'     => array(),
			'skip_pending' => false,
			'last_result'  => array(
				'success' => false,
				'message' => 'First <failed>',
				'time'    => 1700000000,
			),
		);
		$state['channels']['second'] = array(
			'notified'     => array(),
			'skip_pending' => false,
			'last_result'  => array(
				'success' => false,
				'message' => 'Second failed',
				'time'    => 1700000100,
			),
		);
		sc_wpun()->network_context()->update_option( 'sc_wpun_state', $state );
		$rows = array();
		foreach ( sc_wpun()->status_report()->channels() as $row ) {
			$rows[ $row['id'] ] = $row;
		}

		$result = $this->result( 'sc_wpun_channel_delivery' );

		$this->assertSame( 'Some WP Updates Notifier channels failed to deliver', $result['label'] );
		$this->assertSame(
			'<p>The last delivery of these channels failed. The update will be tried again at the next check.</p><ul>'
			. '<li>' . esc_html( $rows['email']['label'] ) . ' (' . $rows['email']['last_failure']['time'] . '): First &lt;failed&gt;</li>'
			. '<li>' . esc_html( $rows['second']['label'] ) . ' (' . $rows['second']['last_failure']['time'] . '): Second failed</li></ul>',
			$result['description']
		);
	}

	/**
	 * The actions of a result go to the settings address of the network context it was given.
	 */
	public function test_the_actions_use_the_given_network_context() {
		$plugin  = sc_wpun();
		$context = new class() extends WPUN\Network_Context {
			/**
			 * A fixed address.
			 *
			 * @param string $tab Tab.
			 * @return string
			 */
			public function settings_url( string $tab = '' ): string {
				return 'https://example.org/custom-settings';
			}
		};
		$health  = new Site_Health( $plugin->settings(), $plugin->state(), $plugin->channel_store(), new WPUN\Config_Report( $plugin->config(), $plugin->settings(), $plugin->channel_store(), $plugin->settings_groups() ), $plugin->status_report(), $plugin->settings_groups(), $context );

		$this->assertStringContainsString( 'https://example.org/custom-settings', $health->channels_result()['actions'] );
	}

	/**
	 * A waiting retry or hold is in the line of the channel, in both languages.
	 */
	public function test_the_channel_line_shows_when_it_waits() {
		$state                      = sc_wpun()->state()->get();
		$state['channels']['email'] = array(
			'notified'     => array(),
			'skip_pending' => false,
			'retry_at'     => time() + 3600,
			'held_until'   => time() + 7200,
		);
		sc_wpun()->network_context()->update_option( 'sc_wpun_state', $state );
		$row = sc_wpun()->status_report()->channels()[0];

		$fields = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ]['fields']['channel_email'];

		$this->assertStringContainsString( 'Next try after: ' . $row['retry_at'] . '; Held until: ' . $row['held_until'], $fields['value'] );
		$this->assertStringContainsString( 'retry at: ' . $row['retry_at'] . '; held until: ' . $row['held_until'], $fields['debug'] );
	}

	/**
	 * The labels of the lines of the site info, and the muted items set in code.
	 */
	public function test_the_labels_of_the_debug_info_and_the_mutes_from_code() {
		add_filter(
			'sc_wpun_mutes',
			static function ( $mutes ) {
				$mutes[] = new WPUN\Mute(
					array(
						'type' => 'plugin',
						'key'  => 'coded/coded.php',
					)
				);
				return $mutes;
			}
		);

		$fields = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ]['fields'];

		$this->assertSame( 'Next check', $fields['schedule_next']['label'] );
		$this->assertSame( 'WP-Cron switched off (DISABLE_WP_CRON)', $fields['wp_cron_disabled']['label'] );
		$this->assertSame( 'coded/coded.php (plugin, always, set in code)', $fields['muted']['value'] );
	}

	/**
	 * The copy for a support forum is in English whatever the language of the site.
	 */
	public function test_the_auto_update_line_is_copied_in_english() {
		add_filter(
			'gettext',
			static function ( $text, $original, $domain ) {
				return 'wp-updates-notifier' === $domain ? '[t] ' . $text : $text;
			},
			10,
			3
		);
		add_filter( 'automatic_updater_disabled', '__return_true' );

		$line = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ]['fields']['auto_updates'];
		$this->assertSame( '[t] Disabled by AUTOMATIC_UPDATER_DISABLED or the automatic_updater_disabled filter', $line['value'] );
		$this->assertSame( 'Disabled by AUTOMATIC_UPDATER_DISABLED or the automatic_updater_disabled filter', $line['debug'] );

		remove_filter( 'automatic_updater_disabled', '__return_true' );
		add_filter( 'file_mod_allowed', '__return_false' );
		$line = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ]['fields']['auto_updates'];
		$this->assertSame( '[t] Disabled by DISALLOW_FILE_MODS', $line['value'] );
		$this->assertSame( 'Disabled by DISALLOW_FILE_MODS', $line['debug'] );

		remove_filter( 'file_mod_allowed', '__return_false' );
		$line = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ]['fields']['auto_updates'];
		$this->assertContains( $line['debug'], array( 'Version control checkout', 'Can run' ), 'The checkout the tests run in may be under version control.' );
		$this->assertSame( '[t] ' . $line['debug'], $line['value'] );
	}

	/**
	 * The plugin's own Site Health follows the constant: the WP-Cron test is there only when it is set, and the site info says so.
	 */
	public function test_the_real_check_of_the_constant() {
		$set = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) );
		$field = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ]['fields']['wp_cron_disabled'];

		$this->assertSame( $set, isset( $tests['direct']['sc_wpun_wp_cron'] ) );
		$this->assertSame( $set ? 'true' : 'false', $field['debug'] );
		$this->assertSame( $set ? 'Yes' : 'No', $field['value'] );
	}

	/**
	 * Every channel without its module is listed.
	 */
	public function test_every_channel_without_its_module_is_listed() {
		sc_wpun_channels()->save( new Channel_Instance( 'gone_one', 'nomodule', 'One', true ) );
		sc_wpun_channels()->save( new Channel_Instance( 'gone_two', 'othermodule', 'Two', true ) );

		$description = $this->result( 'sc_wpun_channel_modules' )['description'];

		$this->assertStringContainsString( '<li>One (<code>nomodule</code>): unknown module</li><li>Two (<code>othermodule</code>): unknown module</li></ul>', $description );
	}

	/**
	 * The lines of the site info have a label of their own, and a channel says whether it is defined in code.
	 */
	public function test_the_labels_of_the_lines_of_the_site_info() {
		add_filter(
			'sc_wpun_channels',
			static function ( $channels ) {
				$channels[] = array(
					'id'       => 'codey',
					'type'     => 'email',
					'label'    => 'Codey',
					'enabled'  => true,
					'settings' => array( 'to' => 'c@example.org' ),
				);
				return $channels;
			}
		);
		sc_wpun()->config()->flush();

		$fields = apply_filters( 'debug_information', array() )[ Site_Health::SECTION ]['fields'];

		$this->assertSame( 'frequency', $fields['setting_frequency']['label'] );
		$this->assertSame( 'Check frequency', $fields['schedule_frequency']['label'] );
		$this->assertSame( 'Last check', $fields['schedule_last']['label'] );
		$this->assertSame( 'Codey', $fields['channel_codey']['label'] );
		$this->assertStringContainsString( 'Defined in code: Yes', $fields['channel_codey']['value'] );
		$this->assertStringContainsString( 'code-defined: yes', $fields['channel_codey']['debug'] );
		$this->assertStringContainsString( 'Defined in code: No', $fields['channel_email']['value'] );
		$this->assertStringContainsString( 'code-defined: no', $fields['channel_email']['debug'] );
	}
}
