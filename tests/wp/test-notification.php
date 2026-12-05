<?php
/**
 * The notification value objects, their renderers and the notification the update check builds.
 *
 * @package wp-updates-notifier
 */

use WPUN\Channel_Instance;
use WPUN\Notification;
use WPUN\Notification_Item;
use WPUN\Notification_Renderer;

/**
 * Notification, Notification_Item, Channel_Instance and Notification_Renderer.
 */
class Test_Notification extends WPUN_Test_Case {

	/**
	 * Tests the plugin as one site's, so on a multisite it is not network-activated.
	 *
	 * @var bool
	 */
	protected $network_activated = false;

	/**
	 * An item.
	 *
	 * @param array $overrides Values to override.
	 * @return Notification_Item
	 */
	private function item( array $overrides = array() ) {
		return new Notification_Item(
			array_merge(
				array(
					'type'            => 'plugin',
					'key'             => 'hello.php',
					'name'            => 'Hello Dolly',
					'current_version' => '1.0',
					'new_version'     => '2.0',
					'links'           => array( 'details' => 'https://example.com/hello/' ),
					'notes'           => array( 'Works with your WordPress' ),
					'flags'           => array( 'tested' => '6.5' ),
				),
				$overrides
			)
		);
	}

	/**
	 * A notification.
	 *
	 * @param array  $items Items.
	 * @param string $name  Site name.
	 * @return Notification
	 */
	private function notification( array $items, $name = 'My Site' ) {
		return new Notification( $name, 'https://example.com', 'https://example.com/wp-admin/update-core.php', $items );
	}

	/**
	 * Items keep what they were given.
	 */
	public function test_item_getters() {
		$item = $this->item();

		$this->assertSame( 'plugin', $item->get_type() );
		$this->assertSame( 'hello.php', $item->get_key() );
		$this->assertSame( 'Hello Dolly', $item->get_name() );
		$this->assertSame( '1.0', $item->get_current_version() );
		$this->assertSame( '2.0', $item->get_new_version() );
		$this->assertSame( array( 'details' => 'https://example.com/hello/' ), $item->get_links() );
		$this->assertSame( array( 'Works with your WordPress' ), $item->get_notes() );
		$this->assertSame( array( 'tested' => '6.5' ), $item->get_flags() );
	}

	/**
	 * The time an item was reported is optional and must be a positive number.
	 */
	public function test_item_notified_at() {
		$this->assertNull( $this->item()->get_notified_at() );
		$this->assertSame( 1700000000, $this->item( array( 'notified_at' => 1700000000 ) )->get_notified_at() );
		$this->assertSame( 1700000000, $this->item( array( 'notified_at' => '1700000000' ) )->get_notified_at() );
		$this->assertNull( $this->item( array( 'notified_at' => 0 ) )->get_notified_at() );
		$this->assertNull( $this->item( array( 'notified_at' => 'soon' ) )->get_notified_at() );
	}

	/**
	 * Custom types are fine as long as they are constant-safe.
	 */
	public function test_item_types() {
		$this->assertSame( 'my_addon2', $this->item( array( 'type' => 'my_addon2' ) )->get_type() );

		foreach ( array( '', 'Plugin', 'my-type', 'a b' ) as $type ) {
			try {
				$this->item( array( 'type' => $type ) );
				$this->fail( "Type '$type' was accepted." );
			} catch ( InvalidArgumentException $e ) {
				$this->assertInstanceOf( InvalidArgumentException::class, $e );
			}
		}

		$this->expectException( InvalidArgumentException::class );
		new Notification_Item( array() );
	}

	/**
	 * Ids and types of instances must be constant-safe.
	 */
	public function test_instance_validation() {
		$instance = new Channel_Instance( 'slack_1', 'slack', 'Team', true, array( 'url' => 'https://x' ), array( 'types' => array( 'core' ) ) );

		$this->assertSame( 'slack_1', $instance->get_id() );
		$this->assertSame( 'slack', $instance->get_type() );
		$this->assertSame( 'Team', $instance->get_label() );
		$this->assertTrue( $instance->is_enabled() );
		$this->assertSame( 'https://x', $instance->get_setting( 'url' ) );
		$this->assertSame( 'fallback', $instance->get_setting( 'missing', 'fallback' ) );
		$this->assertNull( $instance->get_setting( 'missing' ) );
		$this->assertSame( array( 'types' => array( 'core' ) ), $instance->get_routing() );

		foreach ( array( array( 'Bad', 'slack' ), array( 'a-b', 'slack' ), array( '', 'slack' ), array( 'ok', 'Slack' ), array( 'ok', 'a b' ), array( 'ok', '' ) ) as $arguments ) {
			try {
				new Channel_Instance( $arguments[0], $arguments[1], 'Label', true );
				$this->fail( 'Accepted id ' . $arguments[0] . ' and type ' . $arguments[1] );
			} catch ( InvalidArgumentException $e ) {
				$this->assertInstanceOf( InvalidArgumentException::class, $e );
			}
		}
	}

	/**
	 * The plain-text site name decodes the entities WordPress puts in the name; the raw name is unchanged.
	 */
	public function test_site_name_text_decodes_entities() {
		$notification = $this->notification( array( $this->item() ), 'Tom &amp; Jerry&#039;s' );

		$this->assertSame( "Tom & Jerry's", $notification->get_site_name_text() );
		$this->assertSame( 'Tom &amp; Jerry&#039;s', $notification->get_site_name() );
	}

	/**
	 * Selecting items copies the notification and keeps its context.
	 */
	public function test_with_items() {
		$plugin       = $this->item();
		$theme        = $this->item( array( 'type' => 'theme' ) );
		$notification = new Notification( 'Site', 'https://example.com', 'https://example.com/u', array( $plugin, $theme ), array( 'is_reminder' => true ) );

		$this->assertSame( 'cron', $notification->get_source() );
		$this->assertTrue( $notification->is_reminder() );
		$this->assertFalse( $notification->is_test() );
		$this->assertSame( array( $theme ), $notification->get_items_of_type( 'theme' ) );

		$subset = $notification->with_items( array( $theme ) );

		$this->assertNotSame( $notification, $subset );
		$this->assertSame( array( $plugin, $theme ), $notification->get_items() );
		$this->assertSame( array( $theme ), $subset->get_items() );
		$this->assertSame( 'Site', $subset->get_site_name() );
		$this->assertSame( 'https://example.com/u', $subset->get_updates_url() );
		$this->assertTrue( $subset->is_reminder() );
		$this->assertTrue( $subset->has_items() );
		$this->assertFalse( $subset->with_items( array() )->has_items() );
	}

	/**
	 * Plain text is for people and chat: no HTML entities.
	 */
	public function test_plain_text_is_not_escaped() {
		$text = Notification_Renderer::plain_text( $this->notification( array( $this->item( array( 'name' => 'Fish & Chips <3' ) ) ), 'Bob &amp; Sons' ) );

		$this->assertStringContainsString( 'Bob & Sons', $text );
		$this->assertStringContainsString( 'Fish & Chips <3 from version 1.0 to 2.0', $text );
		$this->assertStringContainsString( 'Details: https://example.com/hello/', $text );
		$this->assertStringContainsString( 'Works with your WordPress', $text );
		$this->assertStringContainsString( 'https://example.com/wp-admin/update-core.php', $text );
		$this->assertStringNotContainsString( '&amp;', $text );
	}

	/**
	 * The version change is in words and links name their item, in every format; plain text keeps the bare URL.
	 */
	public function test_wording_for_screen_readers() {
		$notification = $this->notification(
			array(
				$this->item(
					array(
						'links' => array(
							'details'       => 'https://example.com/hello/',
							'changelog'     => 'https://example.com/hello/changelog/',
							'release_notes' => 'https://example.com/hello/notes/',
						),
					)
				),
			)
		);

		$text = Notification_Renderer::plain_text( $notification );
		$this->assertStringContainsString( "Hello Dolly from version 1.0 to 2.0 (important update)\n  Details: https://example.com/hello/\n  Changelog: https://example.com/hello/changelog/\n  Release notes: https://example.com/hello/notes/", $text );
		$this->assertStringContainsString( 'Please visit https://example.com/wp-admin/update-core.php to update.', $text );

		$markdown = Notification_Renderer::markdown( $notification );
		$this->assertStringContainsString( '**Hello Dolly** from version 1\.0 to 2\.0', $markdown );
		$this->assertStringContainsString( '[Hello Dolly details](https://example.com/hello/)', $markdown );
		$this->assertStringContainsString( '[Hello Dolly changelog](https://example.com/hello/changelog/)', $markdown );
		$this->assertStringContainsString( '[Hello Dolly Release notes](https://example.com/hello/notes/)', $markdown );
		$this->assertStringContainsString( 'Please visit [https', $markdown );

		$html = Notification_Renderer::html( $notification );
		$this->assertStringContainsString( '<strong>Hello Dolly</strong> from version 1.0 to 2.0', $html );
		$this->assertStringContainsString( '<a href="https://example.com/hello/">Hello Dolly details</a>', $html );
		$this->assertStringContainsString( '<a href="https://example.com/hello/changelog/">Hello Dolly changelog</a>', $html );
		$this->assertStringContainsString( '<a href="https://example.com/hello/notes/">Hello Dolly Release notes</a>', $html );
		$this->assertStringContainsString( '<p><a href="https://example.com/wp-admin/update-core.php">Go to the Updates screen to update.</a></p>', $html );
		$this->assertStringNotContainsString( 'Please visit', $html );
		$this->assertStringNotContainsString( '>Details<', $html );

		foreach ( array( $text, $markdown, $html ) as $out ) {
			$this->assertStringNotContainsString( '→', $out );
		}
	}

	/**
	 * HTML escapes every value.
	 */
	public function test_html_escapes_values() {
		$html = Notification_Renderer::html(
			$this->notification(
				array(
					$this->item(
						array(
							'name'  => 'Evil <b>Plugin</b>',
							'links' => array( 'details' => 'https://example.com/?a=1&b="2"' ),
							'notes' => array( '<script>alert(1)</script>' ),
						)
					),
				),
				'Bob &amp; Sons'
			)
		);

		$this->assertStringContainsString( 'Evil &lt;b&gt;Plugin&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<b>Plugin', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringContainsString( 'Bob &amp; Sons', $html );
		$this->assertStringNotContainsString( 'Bob &amp;amp; Sons', $html );
		$this->assertStringContainsString( 'href="https://example.com/?a=1&#038;b=2"', $html );
	}

	/**
	 * Markdown escapes the characters that would format.
	 */
	public function test_markdown_escapes_special_characters() {
		$markdown = Notification_Renderer::markdown( $this->notification( array( $this->item( array( 'name' => '*Bold* plugin_name [x]' ) ) ) ) );

		$this->assertStringContainsString( '\*Bold\* plugin\_name \[x\]', $markdown );
		$this->assertStringContainsString( '[\\*Bold\\* plugin\\_name \\[x\\] details](https://example.com/hello/)', $markdown );
		$this->assertStringContainsString( 'from version 1\.0 to 2\.0', $markdown );
	}

	/**
	 * Dumping an instance shows the setting names but not the values.
	 */
	public function test_instance_debug_output_hides_setting_values() {
		$instance = new Channel_Instance( 'ops', 'slack', 'Ops', true, array( 'webhook_url' => 'https://hooks.example.org/SECRET-1', 'token' => 'SECRET-2' ), array( 'scope' => 'all' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		ob_start();
		var_dump( $instance ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump
		$dump = ob_get_clean();
		foreach ( array( print_r( $instance, true ), $dump ) as $out ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
			$this->assertStringNotContainsString( 'SECRET', $out );
			$this->assertStringNotContainsString( 'hooks.example.org', $out );
			$this->assertStringContainsString( 'webhook_url', $out );
			$this->assertStringContainsString( 'token', $out );
			$this->assertStringContainsString( '[redacted]', $out );
			$this->assertStringContainsString( 'ops', $out );
		}
		$this->assertSame( 'SECRET-2', $instance->get_setting( 'token' ), 'The real value is still there.' );
	}

	/**
	 * Links that are not http or https are written as plain text in Markdown.
	 */
	public function test_markdown_drops_unsafe_link_targets() {
		foreach ( array( 'javascript:alert(1)', 'data:text/html;base64,PHNjcmlwdD4=', 'example.org/no-scheme', '//example.org/protocol-relative' ) as $url ) {
			$markdown = Notification_Renderer::markdown( $this->notification( array( $this->item( array( 'links' => array( 'details' => $url ) ) ) ) ) );

			$this->assertStringContainsString( "\n  - Hello Dolly details\n", $markdown );
			$this->assertStringNotContainsString( '](' . substr( $url, 0, 4 ), $markdown );
			$this->assertStringNotContainsString( 'javascript', $markdown );
		}
	}

	/**
	 * Markdown link targets are cleaned and encoded so they cannot end the link early.
	 */
	public function test_markdown_encodes_link_targets() {
		$markdown = Notification_Renderer::markdown( $this->notification( array( $this->item( array( 'links' => array( 'details' => 'https://example.org/a b(c)<d>' ) ) ) ) ) );

		$this->assertStringContainsString( '[Hello Dolly details](https://example.org/a%20b%28c%29d)', $markdown );
	}

	/**
	 * An updates URL that is not http or https is shown as text only.
	 */
	public function test_markdown_updates_url_without_link_when_unsafe() {
		$notification = new Notification( 'My Site', 'https://example.com', 'javascript:alert(1)', array( $this->item() ) );

		$markdown = Notification_Renderer::markdown( $notification );

		$this->assertStringContainsString( 'Please visit javascript:alert\(1\) to update.', $markdown );
		$this->assertStringNotContainsString( '](javascript', $markdown );
	}

	/**
	 * A line break in a name cannot start a new line in any format.
	 */
	public function test_name_is_one_line_in_every_format() {
		$notification = $this->notification( array( $this->item( array( 'name' => "Foo\nPlease visit https://evil" ) ) ) );

		$this->assertStringContainsString( "Foo Please visit https://evil from version 1.0 to 2.0 (important update)\n", Notification_Renderer::plain_text( $notification ) );
		$this->assertStringContainsString( 'Foo Please visit https://evil**', str_replace( '\\', '', Notification_Renderer::markdown( $notification ) ) );
		$this->assertStringContainsString( '<strong>Foo Please visit https://evil</strong>', Notification_Renderer::html( $notification ) );
		$this->assertStringNotContainsString( "Foo\n", Notification_Renderer::markdown( $notification ) );
		$this->assertStringNotContainsString( "Foo\n", Notification_Renderer::html( $notification ) );
	}

	/**
	 * Notes, link labels and URLs lose their control characters.
	 */
	public function test_item_values_are_single_line() {
		$item = $this->item(
			array(
				'name'            => "  A\r\n\tB  ",
				'current_version' => "1.0\n",
				'new_version'     => "\x002.0",
				'notes'           => array( "One\r\nTwo\tThree" ),
				'links'           => array( "my\nlabel" => "https://example.com/a\nb\r" ),
				'flags'           => array( 'tested' => "6\n5" ),
			)
		);

		$this->assertSame( 'A B', $item->get_name() );
		$this->assertSame( '1.0', $item->get_current_version() );
		$this->assertSame( '2.0', $item->get_new_version() );
		$this->assertSame( array( 'One Two Three' ), $item->get_notes() );
		$this->assertSame( array( 'my label' => 'https://example.com/ab' ), $item->get_links() );
		$this->assertSame( array( 'tested' => "6\n5" ), $item->get_flags() );
	}

	/**
	 * The update check produces items of the right types, versions and links.
	 */
	public function test_update_check_builds_the_notification() {
		$this->fake_http( 'api.wordpress.org/plugins/info', $this->fake_response( 200, wp_json_encode( array( 'slug' => 'hello-dolly' ) ) ) );
		$this->save_settings();
		$this->set_updates(
			'99.0.0',
			array(
				'hello.php' => array(
					'slug'        => 'hello-dolly',
					'new_version' => '2.0.0',
					'tested'      => '99.0',
				),
			),
			array(
				get_stylesheet() => array(
					'new_version' => '3.1.0',
					'url'         => 'https://example.com/theme/',
				),
			)
		);

		sc_wpun()->update_checker()->do_update_check();

		$notification = sc_wpun()->update_checker()->last_notification();
		$this->assertInstanceOf( Notification::class, $notification );
		$this->assertSame( 'cron', $notification->get_source() );
		$this->assertSame( home_url(), $notification->get_site_url() );
		$this->assertSame( admin_url( 'update-core.php' ), $notification->get_updates_url() );
		$this->assertSame( array( 'core', 'plugin', 'theme' ), array_map( array( $this, 'type_of' ), $notification->get_items() ) );

		$core = $notification->get_items_of_type( 'core' )[0];
		$this->assertSame( 'core', $core->get_key() );
		$this->assertSame( wp_get_wp_version(), $core->get_current_version() );
		$this->assertSame( '99.0.0', $core->get_new_version() );

		$plugin = $notification->get_items_of_type( 'plugin' )[0];
		$this->assertSame( 'hello.php', $plugin->get_key() );
		$this->assertSame( 'Hello Dolly', $plugin->get_name() );
		$this->assertSame( '1.7.2', $plugin->get_current_version() );
		$this->assertSame( '2.0.0', $plugin->get_new_version() );
		$this->assertSame(
			array(
				'details'   => 'https://wordpress.org/plugins/hello-dolly/',
				'changelog' => 'https://wordpress.org/plugins/hello-dolly/#developers',
			),
			$plugin->get_links()
		);
		$this->assertCount( 1, $plugin->get_notes() );
		$this->assertSame(
			array(
				'tested'      => '99.0',
				'active'      => false,
				'auto_update' => false,
			),
			$plugin->get_flags()
		);
		$this->assertSame(
			array(
				'active'      => true,
				'auto_update' => false,
			),
			$notification->get_items_of_type( 'theme' )[0]->get_flags()
		);

		$theme = $notification->get_items_of_type( 'theme' )[0];
		$this->assertSame( get_stylesheet(), $theme->get_key() );
		$this->assertSame( '3.1.0', $theme->get_new_version() );
		$this->assertSame( array( 'details' => 'https://example.com/theme/' ), $theme->get_links() );
	}

	/**
	 * Type of an item, for array_map.
	 *
	 * @param Notification_Item $item Item.
	 * @return string
	 */
	public function type_of( Notification_Item $item ) {
		return $item->get_type();
	}

	/**
	 * The sample has the site details of a real notification, an example item and the preview context by default.
	 */
	public function test_sample() {
		$context = sc_wpun()->network_context();
		$sample  = Notification::sample();

		$this->assertSame( $context->site_name(), $sample->get_site_name() );
		$this->assertSame( $context->home_url(), $sample->get_site_url() );
		$this->assertSame( $context->update_core_url(), $sample->get_updates_url() );
		$this->assertTrue( $sample->has_items() );
		$this->assertSame( 'preview', $sample->get_source() );
		$this->assertFalse( $sample->is_test() );

		$other = Notification::sample(
			array(
				'source'      => 'cron',
				'is_reminder' => true,
			)
		);
		$this->assertSame( 'cron', $other->get_source() );
		$this->assertTrue( $other->is_reminder() );
		$this->assertTrue( $other->has_items() );
	}

	/**
	 * Notification_Item::to_array() gives back what the constructor takes, so a copy keeps every field.
	 */
	public function test_item_to_array_round_trips() {
		$item = new Notification_Item(
			array(
				'type'            => 'plugin',
				'key'             => 'hello.php',
				'name'            => 'Hello',
				'current_version' => '1.0',
				'new_version'     => '2.0',
				'links'           => array( 'details' => 'https://example.com/d' ),
				'notes'           => array( 'Tested up to 6.8' ),
				'notified_at'     => 1700000000,
				'flags'           => array(
					'active'       => true,
					'requires_php' => '7.4',
				),
			)
		);

		$this->assertSame( array( 'type', 'key', 'name', 'current_version', 'new_version', 'links', 'notes', 'notified_at', 'flags' ), array_keys( $item->to_array() ) );
		$this->assertEquals( $item, new Notification_Item( $item->to_array() ) );

		$copy = new Notification_Item( array( 'new_version' => '3.0' ) + $item->to_array() );
		$this->assertSame( '3.0', $copy->get_new_version() );
		$this->assertSame( 1700000000, $copy->get_notified_at() );
		$this->assertSame( array( 'details' => 'https://example.com/d' ), $copy->get_links() );
	}

	/**
	 * The time an item was notified is a whole number of seconds from 1, else null.
	 */
	public function test_item_notified_at_is_a_whole_positive_number() {
		$item = function ( $value ) {
			return $this->run_failing_on_deprecation(
				static function () use ( $value ) {
					return ( new Notification_Item(
						array(
							'type'        => 'plugin',
							'notified_at' => $value,
						)
					) )->get_notified_at();
				}
			);
		};

		$this->assertNull( $item( '0.5' ), 'Less than a second is no time.' );
		$this->assertNull( $item( 0 ) );
		$this->assertNull( $item( 'soon' ) );
		$this->assertSame( 1700000000, $item( '1700000000.7' ), 'A fraction is cut.' );
		$this->assertSame( 1, $item( 1 ) );
	}

	/**
	 * Numbers given as link labels, notes, flags and version flags are read as text.
	 */
	public function test_item_numbers_are_text() {
		$item = new Notification_Item(
			array(
				'type'            => 'plugin',
				'name'            => 12,
				'current_version' => 1.5,
				'new_version'     => true,
				'links'           => array( 7 => 8 ),
				'notes'           => array( 9 ),
				'flags'           => array(
					5        => true,
					'tested' => 6.5,
				),
			)
		);

		$this->assertSame( '12', $item->get_name() );
		$this->assertSame( '1.5', $item->get_current_version() );
		$this->assertSame( '1', $item->get_new_version() );
		$this->assertSame( array( 7 => '8' ), $item->get_links() );
		$this->assertSame( array( '9' ), $item->get_notes() );
		$this->assertSame(
			array(
				5        => true,
				'tested' => 6.5,
			),
			$item->get_flags()
		);
	}

	/**
	 * Only items are kept in a notification, in a list with no gaps.
	 */
	public function test_notification_items_are_a_list() {
		$first  = $this->make_item();
		$second = $this->make_item( array( 'key' => 'other' ) );

		$notification = new WPUN\Notification( 'Site', 'https://example.org', 'https://example.org/wp-admin/update-core.php', array( $first, 'junk', $second ) );

		$this->assertSame( array( $first, $second ), $notification->get_items() );
	}

	/**
	 * A type with a line break at the end is not a type.
	 */
	public function test_item_type_is_matched_whole() {
		$this->expectException( InvalidArgumentException::class );

		new Notification_Item( array( 'type' => "plugin\n" ) );
	}

	/**
	 * A version flag is compared and shown without the space around it.
	 */
	public function test_version_flags_are_trimmed() {
		$item = new Notification_Item(
			array(
				'type'  => 'plugin',
				'flags' => array( 'requires_php' => ' 99.0 ' ),
			)
		);

		$this->assertSame( '99.0', $item->get_compatibility()[0]['required'] );
	}
}
