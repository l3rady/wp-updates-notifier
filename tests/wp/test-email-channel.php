<?php
/**
 * The email module (#97), tested through the mock mailer.
 *
 * Written the way a third-party channel would be tested: only the public API is used.
 *
 * @package wp-updates-notifier
 */

use WPUN\Channel_Instance;
use WPUN\Modules\Email\Email_Channel;
use WPUN\Notification;
use WPUN\Notification_Item;

/**
 * Email_Channel.
 */
class Test_Email_Channel extends WPUN_Test_Case {

	/**
	 * The channel under test.
	 *
	 * @var Email_Channel
	 */
	private $channel;

	/**
	 * Create the channel.
	 */
	public function set_up() {
		parent::set_up();

		$this->channel = new Email_Channel();
		update_option( 'blogname', "Bob & Sons' Shop" );
	}

	/**
	 * An email instance.
	 *
	 * @param array $settings Settings to override.
	 * @return Channel_Instance
	 */
	private function instance( array $settings = array() ) {
		return new Channel_Instance( 'email', 'email', 'Email', true, array_merge( array( 'to' => 'ops@example.org' ), $settings ) );
	}

	/**
	 * A notification with one plugin update.
	 *
	 * @param array $context Context.
	 * @return Notification
	 */
	private function notification( array $context = array() ) {
		$item = new Notification_Item(
			array(
				'type'            => 'plugin',
				'key'             => 'hello.php',
				'name'            => 'Hello & <Dolly>',
				'current_version' => '1.0',
				'new_version'     => '2.0',
				'links'           => array( 'details' => 'https://example.org/hello?a=1&b=2' ),
			)
		);

		return new Notification( get_bloginfo(), 'http://example.org', 'http://example.org/wp-admin/update-core.php', array( $item ), $context );
	}

	/**
	 * The mailer.
	 *
	 * @return MockPHPMailer
	 */
	private function mailer() {
		return tests_retrieve_phpmailer_instance();
	}

	/**
	 * Mail header lines of the first sent mail.
	 *
	 * @return string
	 */
	private function headers() {
		return $this->sent_mail()->header;
	}

	/**
	 * The channel is the email type, supports test messages and describes its fields with core types.
	 */
	public function test_the_channel_describes_itself() {
		$this->assertSame( 'email', $this->channel->get_type() );
		$this->assertSame( 'Email', $this->channel->get_label() );
		$this->assertTrue( $this->channel->supports( 'test_message' ) );
		$this->assertFalse( $this->channel->supports( 'anything_else' ) );

		$fields = $this->channel->get_fields();
		$this->assertSame( array( 'to', 'from', 'reply_to', 'format', 'subject_prefix' ), array_keys( $fields ) );
		$this->assertSame( 'email_list', $fields['to']['type'] );
		$this->assertTrue( $fields['to']['required'] );
		$this->assertSame( 'enum', $fields['format']['type'] );
		$this->assertSame( 'text', $fields['format']['default'] );
		$this->assertSame( array( 'text', 'html' ), array_keys( $fields['format']['options'] ) );
	}

	/**
	 * Mail goes to every address of the list.
	 */
	public function test_it_sends_to_every_recipient() {
		$result = $this->channel->send( $this->notification(), $this->instance( array( 'to' => 'a@example.org, b@example.org' ) ) );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 1, $this->sent_mail_count() );
		$this->assertSame( 'a@example.org', $this->mailer()->get_recipient( 'to', 0, 0 )->address );
		$this->assertSame( 'b@example.org', $this->mailer()->get_recipient( 'to', 0, 1 )->address );
	}

	/**
	 * Nothing forces the From address (#76).
	 */
	public function test_from_is_the_wordpress_default_unless_set() {
		$this->channel->send( $this->notification(), $this->instance() );

		$this->assertStringStartsWith( 'wordpress@', $this->mailer()->From );
		$this->assertStringNotContainsString( 'Reply-To', $this->headers() );
	}

	/**
	 * An explicit From and a Reply-To are set as headers, for this mail only.
	 */
	public function test_from_and_reply_to_are_set_when_asked_for() {
		$this->channel->send(
			$this->notification(),
			$this->instance(
				array(
					'from'     => 'ops@example.org',
					'reply_to' => 'help@example.org',
				)
			)
		);

		$this->assertSame( 'ops@example.org', $this->mailer()->From );
		$this->assertSame( 'WP Updates Notifier', $this->mailer()->FromName );
		$this->assertStringContainsString( 'Reply-To: help@example.org', $this->headers() );
		$this->assertFalse( has_filter( 'wp_mail_from' ) );
		$this->assertFalse( has_filter( 'wp_mail_from_name' ) );
	}

	/**
	 * Plain text is not escaped (#65).
	 */
	public function test_the_plain_body_has_no_html_entities() {
		$this->channel->send( $this->notification(), $this->instance() );

		$sent = $this->sent_mail();
		$this->assertStringContainsString( "Bob & Sons' Shop", $sent->body );
		$this->assertStringContainsString( 'Hello & <Dolly> from version 1.0', $sent->body );
		$this->assertStringNotContainsString( '&amp;', $sent->body );
		$this->assertStringNotContainsString( '&#039;', $sent->body );
		$this->assertSame( "WP Updates Notifier: updates available for Bob & Sons' Shop", $sent->subject );
		$this->assertSame( 'text/plain', $this->mailer()->ContentType );
	}

	/**
	 * HTML format sends text/html with every value escaped.
	 */
	public function test_the_html_format_escapes_values() {
		$this->channel->send( $this->notification(), $this->instance( array( 'format' => 'html' ) ) );

		$this->assertStringStartsWith( 'text/html', $this->mailer()->ContentType );
		$body = $this->sent_mail()->body;
		$this->assertStringContainsString( 'Hello &amp; &lt;Dolly&gt;', $body );
		$this->assertStringNotContainsString( '<Dolly>', $body );
		$this->assertStringContainsString( '<ul>', $body );
	}

	/**
	 * The HTML body is a document that declares its language, direction, charset and title, for notifications and the test message.
	 */
	public function test_the_html_body_is_a_document() {
		foreach ( array( false, true ) as $is_test ) {
			reset_phpmailer_instance();
			$this->channel->send( $this->notification( array( 'is_test' => $is_test ) ), $this->instance( array( 'format' => 'html' ) ) );
			$body = $this->sent_mail()->body;

			$this->assertStringStartsWith( '<!DOCTYPE html>', $body );
			$this->assertStringContainsString( '<html lang="en-US" dir="ltr">', $body );
			$this->assertStringContainsString( '<meta charset="' . get_bloginfo( 'charset' ) . '">', $body );
			$this->assertStringContainsString( '<title>WP Updates Notifier: ' . ( $is_test ? 'test message' : 'updates available' ) . ' for Bob &amp; Sons&#039; Shop</title>', $body );
			$this->assertSame( 1, substr_count( $body, '<body>' ) );
			$this->assertMatchesRegularExpression( '#<body>\s*<p>.*</p>\s*</body>\s*</html>\s*$#s', $body );
		}
	}

	/**
	 * A right-to-left locale sets the direction and its language.
	 */
	public function test_the_document_follows_the_locale_direction() {
		global $wp_locale;
		$direction                 = $wp_locale->text_direction;
		$locale                    = static fn() => 'ar';
		add_filter( 'locale', $locale );
		$wp_locale->text_direction = 'rtl';

		try {
			$this->channel->send( $this->notification(), $this->instance( array( 'format' => 'html' ) ) );
			$body = $this->sent_mail()->body;
		} finally {
			$wp_locale->text_direction = $direction;
			remove_filter( 'locale', $locale );
		}

		$this->assertStringContainsString( '<html lang="ar" dir="rtl">', $body );
	}

	/**
	 * A subject with markup characters is escaped in the title, and the plain text body is not a document.
	 */
	public function test_the_title_is_escaped_and_plain_text_is_unchanged() {
		$filter = static fn() => 'Fix <b> & more';
		add_filter( 'sc_wpun_email_subject', $filter );
		$this->channel->send( $this->notification(), $this->instance( array( 'format' => 'html' ) ) );
		$html = $this->sent_mail()->body;

		reset_phpmailer_instance();
		$this->channel->send( $this->notification(), $this->instance() );
		$plain = $this->sent_mail()->body;
		remove_filter( 'sc_wpun_email_subject', $filter );

		$this->assertStringContainsString( '<title>Fix &lt;b&gt; &amp; more</title>', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringNotContainsString( '<!DOCTYPE', $plain );
		$this->assertStringNotContainsString( '<html', $plain );
	}

	/**
	 * A site-wide HTML content type does not change a plain text email, and is left in place afterwards.
	 */
	public function test_a_global_html_filter_does_not_change_the_plain_format() {
		$html = static function () {
			return 'text/html';
		};
		add_filter( 'wp_mail_content_type', $html );

		$this->channel->send( $this->notification(), $this->instance() );

		$this->assertSame( 'text/plain', $this->mailer()->ContentType );
		$this->assertSame( 10, has_filter( 'wp_mail_content_type', $html ) );
		$this->assertSame( 'text/html', apply_filters( 'wp_mail_content_type', 'text/plain' ) );
	}

	/**
	 * The subject carries the site name, and the prefix when there is one.
	 */
	public function test_the_subject_prefix() {
		$this->channel->send( $this->notification(), $this->instance( array( 'subject_prefix' => '[Client]' ) ) );

		$this->assertSame( "[Client] WP Updates Notifier: updates available for Bob & Sons' Shop", $this->sent_mail()->subject );
	}

	/**
	 * A test notification gets the module's own short message.
	 */
	public function test_the_test_message() {
		$this->channel->send( $this->notification( array( 'is_test' => true ) ), $this->instance() );

		$sent = $this->sent_mail();
		$this->assertSame( "WP Updates Notifier: test message for Bob & Sons' Shop", $sent->subject );
		$this->assertStringContainsString( "This is a test message from WP Updates Notifier for Bob & Sons' Shop (http://example.org).", $sent->body );
		$this->assertStringNotContainsString( 'Hello', $sent->body );

		reset_phpmailer_instance();
		$this->channel->send( $this->notification( array( 'is_test' => true ) ), $this->instance( array( 'format' => 'html' ) ) );
		$this->assertStringContainsString( '<p>This is a test message', $this->sent_mail()->body );
		$this->assertStringContainsString( 'Bob &amp; Sons', $this->sent_mail()->body );
	}

	/**
	 * The legacy filters get the notification and the instance and can change the result.
	 */
	public function test_the_legacy_filters_receive_three_arguments() {
		$seen = array();
		add_filter(
			'sc_wpun_email_subject',
			static function ( $subject, $notification, $instance ) use ( &$seen ) {
				$seen[] = array( $notification, $instance );
				return $subject . ' (filtered)';
			},
			10,
			3
		);
		add_filter(
			'sc_wpun_email_content',
			static function ( $body, $notification, $instance ) use ( &$seen ) {
				$seen[] = array( $notification, $instance );
				return $body . "\nSent by filter";
			},
			10,
			3
		);
		$notification = $this->notification();
		$instance     = $this->instance();

		$this->channel->send( $notification, $instance );

		$this->assertCount( 2, $seen );
		$this->assertSame( array( $notification, $instance ), $seen[0] );
		$this->assertSame( array( $notification, $instance ), $seen[1] );
		$this->assertStringEndsWith( '(filtered)', $this->sent_mail()->subject );
		$this->assertStringContainsString( 'Sent by filter', $this->sent_mail()->body );
	}

	/**
	 * A mail wp_mail() cannot send is a failure with the code and no recipients in the context.
	 */
	public function test_a_wp_mail_failure_is_reported() {
		// Another plugin rewrites the recipient to something the mailer rejects, which fails inside wp_mail().
		add_filter(
			'wp_mail',
			static function ( $args ) {
				$args['to'] = 'not-an-address';
				return $args;
			}
		);

		$result = $this->channel->send( $this->notification(), $this->instance() );

		$this->assertFalse( $result->is_success() );
		$this->assertSame( 'wp_mail_failed', $result->get_code() );
		$this->assertSame( 'The email could not be sent (wp_mail_failed).', $result->get_message() );
		$this->assertSame( 0, $this->sent_mail_count() );
		$this->assertSame( array( 'error_code' => 'wp_mail_failed' ), $result->get_context() );
		$this->assertStringNotContainsString( 'ops@example.org', wp_json_encode( $result->get_context() ) );
		$this->assertFalse( has_action( 'wp_mail_failed' ), 'The listener is removed.' );
		$this->assertFalse( has_filter( 'wp_mail_content_type' ), 'The content type filter is removed.' );
	}

	/**
	 * A failure with no error to read (a short-circuited wp_mail) still gets a generic message.
	 */
	public function test_a_failure_without_an_error_has_a_generic_message() {
		add_filter( 'pre_wp_mail', '__return_false' );

		$result = $this->channel->send( $this->notification(), $this->instance() );

		$this->assertSame( 'wp_mail_failed', $result->get_code() );
		$this->assertSame( 'WordPress could not send the email.', $result->get_message() );
	}

	/**
	 * A listener left on wp_mail_failed by the site stays, and a thrown exception still cleans up.
	 */
	public function test_filters_are_removed_when_wp_mail_throws() {
		add_filter(
			'pre_wp_mail',
			static function () {
				throw new RuntimeException( 'boom' );
			}
		);

		try {
			$this->channel->send( $this->notification(), $this->instance() );
			$this->fail( 'The exception should reach the caller (the dispatcher handles it).' );
		} catch ( RuntimeException $e ) {
			$this->assertFalse( has_filter( 'wp_mail_content_type' ) );
			$this->assertFalse( has_action( 'wp_mail_failed' ) );
		}
	}

	/**
	 * No recipient: nothing is sent.
	 */
	public function test_an_instance_without_recipients_is_not_configured() {
		$result = $this->channel->send( $this->notification(), $this->instance( array( 'to' => ' , ' ) ) );

		$this->assertSame( 'not_configured', $result->get_code() );
		$this->assertSame( 0, $this->sent_mail_count() );
	}

	/**
	 * Valid settings are cleaned and returned.
	 */
	public function test_validate_settings_accepts_good_input() {
		$clean = $this->channel->validate_settings(
			array(
				'to'             => ' A@Example.org , b@example.org,',
				'from'           => 'ops@example.org',
				'reply_to'       => '',
				'format'         => 'html',
				'subject_prefix' => " <b>[Client]</b>\n",
			)
		);

		$this->assertSame(
			array(
				'to'             => 'A@Example.org,b@example.org',
				'from'           => 'ops@example.org',
				'reply_to'       => '',
				'format'         => 'html',
				'subject_prefix' => '[Client]',
			),
			$clean
		);
	}

	/**
	 * Bad input is refused with the field at fault.
	 *
	 * @dataProvider bad_settings
	 *
	 * @param array  $settings Settings.
	 * @param string $field    Field in the error data.
	 */
	public function test_validate_settings_rejects_bad_input( array $settings, $field ) {
		$result = $this->channel->validate_settings( $settings );

		$this->assertWPError( $result );
		$this->assertSame( array( 'field' => $field ), $result->get_error_data() );
	}

	/**
	 * Settings that must be refused.
	 *
	 * @return array
	 */
	public function bad_settings() {
		return array(
			'no recipients'  => array( array( 'to' => '' ), 'to' ),
			'only commas'    => array( array( 'to' => ' , ' ), 'to' ),
			'bad recipient'  => array( array( 'to' => 'a@example.org, nope' ), 'to' ),
			'bad from'       => array(
				array(
					'to'   => 'a@example.org',
					'from' => 'nope',
				),
				'from',
			),
			'bad reply to'   => array(
				array(
					'to'       => 'a@example.org',
					'reply_to' => 'nope',
				),
				'reply_to',
			),
			'unknown format' => array(
				array(
					'to'     => 'a@example.org',
					'format' => 'markdown',
				),
				'format',
			),
		);
	}

	/**
	 * An address that needed repairing is refused now, not saved repaired: the owner is told and nothing is stored.
	 *
	 * @dataProvider data_address_fields
	 *
	 * @param string $field The field.
	 */
	public function test_an_address_with_a_space_is_refused( $field ) {
		$result = $this->channel->validate_settings(
			array(
				'to'   => 'a@example.org',
				$field => 'a b@example.org',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_email', $result->get_error_code() );
		$this->assertSame( 'The email address is invalid.', $result->get_error_message() );
		$this->assertSame( array( 'field' => $field ), $result->get_error_data() );
	}

	/**
	 * The From and Reply-To fields.
	 *
	 * @return array<string, array{string}>
	 */
	public function data_address_fields() {
		return array(
			'from'     => array( 'from' ),
			'reply_to' => array( 'reply_to' ),
		);
	}

	/**
	 * An array posted for a text field is refused by the text type, like for every other text field.
	 *
	 * @dataProvider data_text_fields
	 *
	 * @param string $field The field.
	 */
	public function test_an_array_for_a_text_field_is_refused( $field ) {
		$result = $this->channel->validate_settings(
			array(
				'to'   => 'a@example.org',
				$field => array( 'x@example.org' ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( array( 'field' => $field ), $result->get_error_data() );
	}

	/**
	 * Text fields.
	 *
	 * @return array<string, array{string}>
	 */
	public function data_text_fields() {
		return array(
			'subject_prefix' => array( 'subject_prefix' ),
			'from'           => array( 'from' ),
			'reply_to'       => array( 'reply_to' ),
		);
	}

	/**
	 * The address check accepts an empty value or a valid address.
	 */
	public function test_check_address() {
		$this->assertTrue( $this->channel->check_address( '' ) );
		$this->assertTrue( $this->channel->check_address( 'ops@example.org' ) );
		$this->assertWPError( $this->channel->check_address( 'nope' ) );
	}

	/**
	 * Blank entries between addresses are skipped, not the end of the list.
	 */
	public function test_validate_settings_skips_blank_entries() {
		$clean = $this->channel->validate_settings( array( 'to' => 'a@example.org, ,, b@example.org' ) );

		$this->assertSame( 'a@example.org,b@example.org', $clean['to'] );
	}

	/**
	 * The From header names the sender and the address.
	 */
	public function test_the_from_header_has_the_name_and_the_address() {
		$this->channel->send( $this->notification(), $this->instance( array( 'from' => 'ops@example.org' ) ) );

		$this->assertStringContainsString( 'From: WP Updates Notifier <ops@example.org>', $this->headers() );
	}

	/**
	 * A failure does not carry the text the mailer gave, which can name the mail server or a user.
	 */
	public function test_a_failure_does_not_carry_the_text_of_the_mailer() {
		add_filter(
			'pre_wp_mail',
			static function () {
				do_action( 'wp_mail_failed', new WP_Error( 'smtp_error', 'SMTP connect() failed for smtp-user:s3cret@mail.internal.example' ) );
				return false;
			}
		);

		$result = $this->channel->send( $this->notification(), $this->instance() );

		$this->assertSame( 'The email could not be sent (smtp_error).', $result->get_message() );
		$this->assertSame( array( 'error_code' => 'smtp_error' ), $result->get_context() );
		$this->assertStringNotContainsString( 's3cret', $result->get_message() . wp_json_encode( $result->get_context() ) );
	}

	/**
	 * What a payload filter returns is used where it is the right type and ignored where it is not.
	 */
	public function test_the_payload_filter_may_only_return_safe_values() {
		add_filter(
			'sc_wpun_channel_payload',
			static function ( $payload ) {
				$payload['to']      = array( '   ', 5, "evil@example.org\nBcc: x@example.org", 'good@example.org' );
				$payload['headers'] = array( 'X-Ok: 1', "X-Bad: 1\nBcc: evil@example.org", 5 );
				$payload['message'] = array( 'not text' );
				$payload['subject'] = 7;
				return $payload;
			}
		);

		$result = $this->channel->send( $this->notification(), $this->instance() );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'good@example.org', $this->mailer()->get_recipient( 'to', 0, 0 )->address );
		$this->assertFalse( $this->mailer()->get_recipient( 'to', 0, 1 ) );
		$this->assertStringContainsString( 'X-Ok: 1', $this->headers() );
		$this->assertDoesNotMatchRegularExpression( '/^Bcc:/mi', $this->headers() );
		$this->assertStringContainsString( 'Hello & <Dolly>', $this->sent_mail()->body );
	}

	/**
	 * A payload filter that returns only some of the keys leaves the rest as they were.
	 */
	public function test_the_payload_filter_may_leave_keys_out() {
		add_filter(
			'sc_wpun_channel_payload',
			static function () {
				return array( 'message' => 'Only a message' );
			}
		);
		$errors = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting,WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Collecting what PHP reports.
			static function ( $number, $message ) use ( &$errors ) {
				$errors[] = $message;
				return true;
			}
		);
		try {
			$result = $this->channel->send( $this->notification(), $this->instance( array( 'from' => 'ops@example.org' ) ) );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( array(), $errors );
		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'ops@example.org', $this->mailer()->get_recipient( 'to', 0, 0 )->address );
		$this->assertStringContainsString( 'WP Updates Notifier', $this->sent_mail()->subject );
		$this->assertStringContainsString( 'From: WP Updates Notifier', $this->headers() );
	}

	/**
	 * A payload filter may replace the subject and the message with text.
	 */
	public function test_the_payload_filter_may_replace_the_subject_and_message() {
		add_filter(
			'sc_wpun_channel_payload',
			static function ( $payload ) {
				$payload['subject'] = 'A new subject';
				$payload['message'] = 'A new message';
				return $payload;
			}
		);

		$this->channel->send( $this->notification(), $this->instance() );

		$this->assertSame( 'A new subject', $this->sent_mail()->subject );
		$this->assertStringContainsString( 'A new message', $this->sent_mail()->body );
	}

	/**
	 * Spaces around the format are not part of it.
	 */
	public function test_validate_settings_trims_the_format() {
		$clean = $this->channel->validate_settings(
			array(
				'to'     => 'a@example.org',
				'format' => ' html ',
			)
		);

		$this->assertSame( 'html', $clean['format'] );
	}

	/**
	 * A field added to the email channel with the fields filter is validated and saved, as the default does.
	 */
	public function test_a_field_added_with_the_filter_is_validated_and_saved() {
		add_filter(
			'sc_wpun_channel_fields',
			static function ( $fields, $type ) {
				if ( 'email' === $type ) {
					$fields['cc'] = array(
						'type'  => 'email_list',
						'label' => 'Copy to',
					);
				}
				return $fields;
			},
			10,
			2
		);

		$clean = $this->channel->validate_settings(
			array(
				'to' => 'a@example.org',
				'cc' => ' b@example.org , c@example.org',
			)
		);
		$this->assertSame( 'b@example.org,c@example.org', $clean['cc'] );

		$result = $this->channel->validate_settings(
			array(
				'to' => 'a@example.org',
				'cc' => 'nope',
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( array( 'field' => 'cc' ), $result->get_error_data() );
	}

	/**
	 * An empty recipient list is a required error on the field, and a field left out stays out.
	 */
	public function test_validate_settings_requires_the_recipients_and_leaves_missing_fields_out() {
		$result = $this->channel->validate_settings( array( 'to' => ' , ' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'Send to is required.', $result->get_error_message() );
		$this->assertSame( array( 'field' => 'to' ), $result->get_error_data() );

		$this->assertSame( array( 'to' => 'a@example.org' ), $this->channel->validate_settings( array( 'to' => 'a@example.org' ) ) );
	}

	/**
	 * A notification with a plugin, a theme and core.
	 *
	 * @param array $context Context.
	 * @return Notification
	 */
	private function mixed_notification( array $context = array() ) {
		$items = array(
			new Notification_Item(
				array(
					'type'            => 'plugin',
					'key'             => 'hello/hello.php',
					'name'            => 'Hello Plugin',
					'current_version' => '1.0',
					'new_version'     => '2.0',
					'links'           => array( 'details' => 'https://example.org/hello' ),
					'notes'           => array( 'Needs PHP 9' ),
					'notified_at'     => 1700000000,
					'flags'           => array( 'active' => true ),
				)
			),
			new Notification_Item(
				array(
					'type'            => 'theme',
					'key'             => 'twenty',
					'name'            => 'Twenty Theme',
					'current_version' => '1.0',
					'new_version'     => '2.0',
				)
			),
			new Notification_Item(
				array(
					'type'            => 'core',
					'key'             => 'core',
					'name'            => 'WordPress',
					'current_version' => '6.0',
					'new_version'     => '6.1',
				)
			),
		);

		return new Notification( get_bloginfo(), 'http://example.org', 'http://example.org/wp-admin/update-core.php', $items, $context );
	}

	/**
	 * The plain text email links each plugin and theme to the Muted tab, and core has none.
	 */
	public function test_the_plain_email_has_mute_links_for_plugins_and_themes() {
		$this->channel->send( $this->mixed_notification(), $this->instance() );

		$body = $this->sent_mail()->body;
		$this->assertStringContainsString( 'Mute in WordPress: ' . sc_wpun_mute_url( 'plugin', 'hello/hello.php' ), $body );
		$this->assertStringContainsString( 'Mute in WordPress: ' . sc_wpun_mute_url( 'theme', 'twenty' ), $body );
		$this->assertSame( 2, substr_count( $body, 'Mute in WordPress' ) );
		// The data of the item survives the copy, and the other links keep their place before the new one.
		$this->assertStringContainsString( 'Needs PHP 9', $body );
		$this->assertStringContainsString( 'https://example.org/hello', $body );
		$this->assertLessThan( strpos( $body, 'Mute in WordPress' ), strpos( $body, 'https://example.org/hello' ) );
	}

	/**
	 * The HTML email names the plugin or theme in each link, with the address escaped.
	 */
	public function test_the_html_email_has_mute_links_for_plugins_and_themes() {
		$this->channel->send( $this->mixed_notification(), $this->instance( array( 'format' => 'html' ) ) );

		$body = $this->sent_mail()->body;
		$this->assertStringContainsString( '<a href="' . esc_url( sc_wpun_mute_url( 'plugin', 'hello/hello.php' ) ) . '">Mute Hello Plugin in WordPress</a>', $body );
		$this->assertStringContainsString( '<a href="' . esc_url( sc_wpun_mute_url( 'theme', 'twenty' ) ) . '">Mute Twenty Theme in WordPress</a>', $body );
		$this->assertStringNotContainsString( 'Mute WordPress in WordPress', $body );
		$this->assertSame( 2, substr_count( $body, 'in WordPress</a>' ) );
		$this->assertStringContainsString( '&#038;', $body );
		$this->assertStringContainsString( 'Needs PHP 9', $body );
	}

	/**
	 * A test message has no items to mute.
	 */
	public function test_the_test_message_has_no_mute_links() {
		$this->channel->send( $this->mixed_notification( array( 'is_test' => true ) ), $this->instance() );

		$this->assertStringNotContainsString( 'Mute', $this->sent_mail()->body );
	}

	/**
	 * The filter turns the links off and receives the notification and the instance.
	 */
	public function test_the_mute_links_filter_can_remove_the_links() {
		$seen = array();
		add_filter(
			'sc_wpun_email_mute_links',
			static function ( $show, $notification, $instance ) use ( &$seen ) {
				$seen[] = array( $show, $notification, $instance );
				return false;
			},
			10,
			3
		);
		$notification = $this->mixed_notification();
		$instance     = $this->instance();

		$this->channel->send( $notification, $instance );

		$this->assertSame( array( array( true, $notification, $instance ) ), $seen );
		$this->assertStringNotContainsString( 'Mute', $this->sent_mail()->body );
		$this->assertStringContainsString( 'Hello Plugin', $this->sent_mail()->body );
	}

	/**
	 * The content filter gets the notification as it was given, without the mute links.
	 */
	public function test_the_content_filter_receives_the_original_notification() {
		$seen = null;
		add_filter(
			'sc_wpun_email_content',
			static function ( $body, $notification ) use ( &$seen ) {
				$seen = $notification;
				return $body;
			},
			10,
			2
		);
		$notification = $this->mixed_notification();

		$this->channel->send( $notification, $this->instance() );

		$this->assertSame( $notification, $seen );
		$this->assertArrayNotHasKey( 'mute', $seen->get_items()[0]->get_links() );
		$this->assertNull( $seen->get_items()[1]->get_notified_at() );
	}

	/**
	 * In a network the links lead to the network admin.
	 */
	public function test_the_mute_links_point_to_the_network_admin_in_multisite() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (make test-wp-ms).' );
		}

		$this->channel->send( $this->mixed_notification(), $this->instance() );

		$this->assertStringContainsString( 'Mute in WordPress: ' . network_admin_url(), $this->sent_mail()->body );
	}

	// The deliverability panel (#623).

	/**
	 * The panel function returns a collapsed panel with the links.
	 */
	public function test_the_deliverability_panel() {
		$panel = sc_wpun_email_deliverability_panel();

		$this->assertSame( 'Make sure update emails arrive', $panel['label'] );
		$this->assertTrue( $panel['collapsed'] );
		$this->assertSame( 'dashicons-yes-alt', $panel['icon'] );
		foreach ( array( 'https://wordpress.org/plugins/fluent-smtp/', 'https://wordpress.org/plugins/wp-mail-smtp/', 'https://wordpress.org/plugins/post-smtp/', 'https://wpun.cariss.dev/users/troubleshooting/#why-does-the-email-not-arrive' ) as $url ) {
			$this->assertStringContainsString( 'href="' . $url . '"', $panel['content'] );
		}
		$this->assertStringContainsString( 'Send test', $panel['content'] );
	}

	/**
	 * Every link opens in a new tab safely and says so.
	 */
	public function test_the_deliverability_links_open_in_a_new_tab() {
		$content = sc_wpun_email_deliverability_panel()['content'];

		$this->assertSame( 4, preg_match_all( '/<a href="[^"]+" target="_blank" rel="noopener noreferrer">/', $content ) );
		$this->assertSame( 4, substr_count( $content, '<span class="screen-reader-text"> (opens in a new tab)</span></a>' ) );
	}

	/**
	 * Translated text is escaped.
	 */
	public function test_the_deliverability_panel_escapes_translations() {
		add_filter(
			'gettext',
			static function ( $text, $original, $domain ) {
				return 'wp-updates-notifier' === $domain ? $text . '<script>alert("x")</script>' : $text;
			},
			10,
			3
		);

		$content = sc_wpun_email_deliverability_panel()['content'];

		$this->assertStringNotContainsString( '<script>', $content );
		$this->assertStringContainsString( '&lt;script&gt;', $content );
	}

	/**
	 * The email channel shows the panel after the preview.
	 */
	public function test_the_email_channel_has_the_deliverability_panel_after_the_preview() {
		$panels = $this->channel->get_form_panels_filtered( $this->instance() );

		$this->assertSame( array( 'preview', 'deliverability' ), array_keys( $panels ) );
		$expected = sc_wpun_email_deliverability_panel();
		foreach ( array( 'label', 'icon', 'content', 'collapsed' ) as $key ) {
			$this->assertSame( $expected[ $key ], $panels['deliverability'][ $key ] );
		}
	}

	// Exact values.

	/**
	 * The preview lists the recipients, the subject and the body, each under its name.
	 */
	public function test_the_preview_markup() {
		$html = $this->channel->get_form_panels( $this->instance( array( 'subject_prefix' => '' ) ) )['preview']['content'];

		$this->assertStringStartsWith( '<dl class="sc-wpun-preview"><dt>To</dt><dd>ops@example.org</dd><dt>Subject</dt><dd>', $html );
		$this->assertMatchesRegularExpression( '#</dd><dt>Subject</dt><dd>[^<]+</dd><dt>Body</dt><dd><pre>.+</pre></dd></dl>$#Ds', $html );

		$none = $this->channel->get_form_panels( new Channel_Instance( 'email', 'email', 'Email', true, array( 'to' => '' ) ) )['preview']['content'];
		$this->assertStringContainsString( '<dt>To</dt><dd>No recipients set yet.</dd>', $none );

		$html_format = $this->channel->get_form_panels( $this->instance( array( 'format' => 'html' ) ) )['preview']['content'];
		$this->assertStringContainsString( '</dd><dt>Body (HTML source)</dt><dd><pre>&lt;p&gt;There are updates', $html_format );
	}

	/**
	 * The HTML document is laid out on lines: the head, then the body between its tags.
	 */
	public function test_the_html_document_layout() {
		$this->channel->send( $this->notification(), $this->instance( array( 'format' => 'html' ) ) );
		$body = str_replace( "\r\n", "\n", $this->sent_mail()->body );

		$this->assertStringContainsString( "<!DOCTYPE html>\n<html lang=\"en-US\" dir=\"ltr\">\n<head><meta charset=\"", $body );
		$this->assertStringContainsString( "</title></head>\n<body>\n<", $body );
		$this->assertStringEndsWith( ">\n</body>\n</html>\n", $body );
	}

	/**
	 * A content filter that returns something that is not text still gives a body of text.
	 */
	public function test_a_content_filter_that_returns_a_number_gives_a_text_body() {
		add_filter(
			'sc_wpun_email_content',
			static function () {
				return 42;
			}
		);

		$this->channel->send( $this->notification(), $this->instance() );

		$this->assertStringContainsString( '42', $this->sent_mail()->body );
		$html = $this->channel->get_form_panels( $this->instance() )['preview']['content'];
		$this->assertStringContainsString( '<pre>42</pre>', $html );
	}

	/**
	 * The recipients wp_mail() gets are those of a filter that are text, not blank and in one line, without the spaces around them.
	 */
	public function test_the_recipients_of_the_filter_are_clean_text() {
		add_filter(
			'sc_wpun_channel_payload',
			static function ( $payload ) {
				$payload['to'] = array( '', '   ', 5, array( 'a@example.org' ), "evil@example.org\nBcc: x@example.org", "bad@example.org\r", '  good@example.org ' );
				return $payload;
			}
		);
		$to = null;
		add_filter(
			'pre_wp_mail',
			static function ( $pre, $atts ) use ( &$to ) {
				$to = $atts['to'];
				return true;
			},
			10,
			2
		);

		$result = $this->channel->send( $this->notification(), $this->instance() );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( array( 'good@example.org' ), $to );
	}

	/**
	 * A format saved with spaces around it is still the format.
	 */
	public function test_the_format_is_read_without_spaces() {
		$this->channel->send( $this->notification(), $this->instance( array( 'format' => ' html ' ) ) );

		$this->assertStringStartsWith( 'text/html', $this->mailer()->ContentType );
	}

	/**
	 * The recipients, the sender, the reply address and the prefix can come from outside the form.
	 */
	public function test_the_fields_that_may_come_from_outside() {
		$fields = $this->channel->get_fields();

		foreach ( array( 'to', 'from', 'reply_to', 'subject_prefix' ) as $name ) {
			$this->assertTrue( $fields[ $name ]['show_external'], $name );
		}
	}
}
