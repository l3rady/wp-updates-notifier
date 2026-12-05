<?php
/**
 * The tabs of the settings screen (#163).
 *
 * @package wp-updates-notifier
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM properties are camelCase.

/**
 * Tab bar, the current tab, and the hooks that add tabs.
 */
class Test_Settings_Tabs extends WPUN_Test_Case {

	/**
	 * Tests the plugin as one site's, so on a multisite it is not network-activated.
	 *
	 * @var bool
	 */
	protected $network_activated = false;

	/**
	 * The request URI before the test.
	 *
	 * @var string|null
	 */
	private $request_uri;

	/**
	 * Remember what tests change.
	 */
	public function set_up() {
		parent::set_up();
		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null;
	}

	/**
	 * Put back what tests changed.
	 */
	public function tear_down() {
		unset( $_GET['tab'] );
		if ( null === $this->request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->request_uri;
		}
		parent::tear_down();
	}

	/**
	 * The settings page HTML, as an administrator.
	 *
	 * @param int $user_id User to view it as. Default a new administrator.
	 *
	 * @return string
	 */
	private function html( int $user_id = 0 ): string {
		wp_set_current_user( $user_id ? $user_id : self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		sc_wpun()->settings_page()->admin_settings_init();
		ob_start();
		sc_wpun()->settings_page()->settings_page();

		return (string) ob_get_clean();
	}

	/**
	 * The page, parsed.
	 *
	 * @param string $html Page HTML.
	 *
	 * @return DOMXPath
	 */
	private function xpath( string $html ): DOMXPath {
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<html><body>' . $html . '</body></html>' );
		libxml_clear_errors();

		return new DOMXPath( $doc );
	}

	/**
	 * Add a tab through the hooks.
	 *
	 * @param string $slug  Slug.
	 * @param string $label Label.
	 */
	private function add_tab( string $slug, string $label ) {
		add_filter(
			'sc_wpun_settings_tabs',
			static function ( $tabs ) use ( $slug, $label ) {
				$tabs[ $slug ] = $label;
				return $tabs;
			}
		);
		add_action(
			"sc_wpun_settings_tab_{$slug}",
			static function () use ( $slug ) {
				echo '<p class="drawn-' . esc_attr( $slug ) . '">Drawn</p>';
			}
		);
	}

	/**
	 * The slugs of the tabs in the bar.
	 *
	 * @param DOMXPath $xpath Page.
	 *
	 * @return string[]
	 */
	private function tab_slugs( DOMXPath $xpath ): array {
		$slugs = array();
		foreach ( $xpath->query( '//nav[@class="nav-tab-wrapper"]/a' ) as $link ) {
			parse_str( (string) wp_parse_url( $link->getAttribute( 'href' ), PHP_URL_QUERY ), $query );
			$slugs[] = $query['tab'];
		}

		return $slugs;
	}

	/**
	 * With nothing added, General and Channels are the tabs, General is current and draws the settings.
	 */
	public function test_general_is_the_default_tab() {
		$xpath = $this->xpath( $this->html() );

		$this->assertSame( 1, $xpath->query( '//div[@class="wrap"]/h1' )->length );
		$this->assertSame( 1, $xpath->query( '//nav[@class="nav-tab-wrapper"][@aria-label]' )->length );
		$this->assertSame( array( 'general', 'channels', 'muted', 'about' ), $this->tab_slugs( $xpath ) );
		$active = $xpath->query( '//a[contains(@class,"nav-tab-active")]' );
		$this->assertSame( 1, $active->length );
		$this->assertSame( 'page', $active->item( 0 )->getAttribute( 'aria-current' ) );
		$this->assertStringContainsString( 'options-general.php?page=wp-updates-notifier&tab=general', $active->item( 0 )->getAttribute( 'href' ) );
		$this->assertSame( 1, $xpath->query( '//form[input[@name="action"][@value="sc_wpun_save_settings"]]' )->length );
		$this->assertSame( 1, $xpath->query( '//*[contains(@class,"sc-wpun-last-check")]' )->length );
	}

	/**
	 * The General tab puts the status and Check now under their own h2, before the Settings h2, with no skipped level.
	 */
	public function test_general_tab_heading_outline() {
		$xpath  = $this->xpath( $this->html() );
		$levels = array();
		foreach ( $xpath->query( '//h1 | //h2 | //h3 | //h4 | //h5 | //h6' ) as $heading ) {
			$levels[] = $heading->nodeName . ':' . trim( $heading->textContent );
		}

		$this->assertSame( array( 'h1:Updates Notifier', 'h2:Status', 'h2:Settings' ), $levels );
		$status = $xpath->query( '//h2[text()="Status"]' )->item( 0 );
		$this->assertSame( 1, $xpath->query( 'following::*[contains(@class,"sc-wpun-last-check")]', $status )->length );
		$this->assertSame( 1, $xpath->query( 'following::form[contains(@class,"sc-wpun-check-now")]', $status )->length );
		$this->assertSame( 0, $xpath->query( 'preceding::*[contains(@class,"sc-wpun-last-check")] | preceding::form[contains(@class,"sc-wpun-check-now")]', $status )->length );
	}

	/**
	 * The status is a panel with its heading as the title, and the settings a fieldset panel whose legend holds the heading.
	 */
	public function test_general_tab_panels() {
		$xpath = $this->xpath( $this->html() );

		$status = $xpath->query( '//section[@class="sc-wpun-panel"][h2[@class="sc-wpun-panel-title"][normalize-space()="Status"]]' );
		$this->assertSame( 1, $status->length );
		$this->assertSame( 'h2', $xpath->query( '*[1]', $status->item( 0 ) )->item( 0 )->nodeName, 'The heading is the first thing in the panel.' );
		$this->assertSame( 1, $xpath->query( './/*[contains(@class,"sc-wpun-last-check")]', $status->item( 0 ) )->length );
		$this->assertSame( 1, $xpath->query( './/form[contains(@class,"sc-wpun-check-now")]', $status->item( 0 ) )->length );

		$settings = $xpath->query( '//form[input[@name="action"][@value="sc_wpun_save_settings"]]/fieldset[@class="sc-wpun-panel"][legend/h2[normalize-space()="Settings"]]' );
		$this->assertSame( 1, $settings->length );
		$this->assertSame( 1, $xpath->query( 'table[@class="form-table"][@role="presentation"]', $settings->item( 0 ) )->length );
		$this->assertGreaterThan( 0, $xpath->query( 'table//input[starts-with(@name,"sc_wpun_settings[")]', $settings->item( 0 ) )->length );
		$this->assertSame( 0, $xpath->query( '//form[input[@name="action"][@value="sc_wpun_save_settings"]]//input[starts-with(@name,"sc_wpun_settings[")][not(ancestor::fieldset[@class="sc-wpun-panel"])]' )->length, 'Every setting is in the panel.' );
	}

	/**
	 * The Channels tab is listed, can be chosen and draws the channel list instead of the settings form.
	 */
	public function test_channels_is_listed_and_drawn() {
		$_GET['tab'] = 'channels';
		$xpath       = $this->xpath( $this->html() );

		$this->assertSame( array( 'general', 'channels', 'muted', 'about' ), $this->tab_slugs( $xpath ) );
		$this->assertSame( 1, $xpath->query( '//table[contains(@class,"sc-wpun-channels")]' )->length );
		$this->assertSame( 0, $xpath->query( '//form[input[@name="action"][@value="sc_wpun_save_settings"]]' )->length );
	}

	/**
	 * A tab added through the filter and the action is listed, drawn when chosen, and the only current one.
	 */
	public function test_an_added_tab_is_drawn_and_marked_current() {
		$this->add_tab( 'mine', 'Mine' );
		$_GET['tab'] = 'mine';
		$xpath       = $this->xpath( $this->html() );

		$this->assertSame( array( 'general', 'channels', 'muted', 'mine', 'about' ), $this->tab_slugs( $xpath ) );
		$this->assertSame( 1, $xpath->query( '//p[@class="drawn-mine"]' )->length );
		$this->assertSame( 0, $xpath->query( '//form[input[@name="action"][@value="sc_wpun_save_settings"]]' )->length );
		$this->assertSame( 1, $xpath->query( '//a[@aria-current]' )->length );
		$this->assertSame( 1, $xpath->query( '//a[contains(@class,"nav-tab-active")]' )->length );
		$this->assertSame( 1, $xpath->query( '//a[contains(@class,"nav-tab-active")][@aria-current="page"][contains(@href,"tab=mine")]' )->length );
	}

	/**
	 * An unknown slug shows General.
	 */
	public function test_an_unknown_tab_shows_general() {
		$this->add_tab( 'mine', 'Mine' );
		$_GET['tab'] = 'nope';
		$xpath       = $this->xpath( $this->html() );

		$this->assertSame( 1, $xpath->query( '//a[contains(@class,"nav-tab-active")][contains(@href,"tab=general")]' )->length );
		$this->assertSame( 0, $xpath->query( '//p[@class="drawn-mine"]' )->length );
	}

	/**
	 * A tab in the filter that nothing draws is not listed.
	 */
	public function test_a_tab_nothing_draws_is_not_listed() {
		add_filter(
			'sc_wpun_settings_tabs',
			static function ( $tabs ) {
				$tabs['empty'] = 'Empty';
				return $tabs;
			}
		);

		$this->assertSame( array( 'general', 'channels', 'muted', 'about' ), $this->tab_slugs( $this->xpath( $this->html() ) ) );
	}

	/**
	 * Labels are escaped.
	 */
	public function test_labels_are_escaped() {
		$this->add_tab( 'mine', 'A "quoted" <b>label</b>' );
		$html = $this->html();

		$this->assertStringNotContainsString( '<b>label</b>', $html );
		$this->assertSame( 'A "quoted" <b>label</b>', $this->xpath( $html )->query( '//a[contains(@href,"tab=mine")]' )->item( 0 )->textContent );
	}

	/**
	 * Invalid filter results are ignored.
	 */
	public function test_invalid_filter_output_is_ignored() {
		add_filter( 'sc_wpun_settings_tabs', '__return_false' );
		$this->assertSame( array( 'general' ), array_keys( sc_wpun()->settings_page()->tabs() ) );
		remove_all_filters( 'sc_wpun_settings_tabs' );

		$this->add_tab( 'Bad Slug', 'Bad' );
		$this->add_tab( 'good', 'Good' );
		add_filter(
			'sc_wpun_settings_tabs',
			static function ( $tabs ) {
				$tabs[0]       = 'Numeric';
				$tabs['array'] = array( 'x' );
				return $tabs;
			}
		);
		add_action( 'sc_wpun_settings_tab_array', '__return_true' );
		add_action( 'sc_wpun_settings_tab_0', '__return_true' );

		$this->assertSame( array( 'general', 'good' ), array_keys( sc_wpun()->settings_page()->tabs() ) );
	}

	/**
	 * General can not be removed, and stays first.
	 */
	public function test_general_cannot_be_removed() {
		add_filter( 'sc_wpun_settings_tabs', '__return_empty_array' );
		$this->add_tab( 'mine', 'Mine' );

		$this->assertSame( array( 'general', 'mine' ), array_keys( sc_wpun()->settings_page()->tabs() ) );
	}

	/**
	 * Notices show on every tab, above the tab bar.
	 */
	public function test_notices_show_above_the_tabs_on_other_tabs() {
		$this->add_tab( 'mine', 'Mine' );
		$_GET['tab'] = 'mine';
		$admin       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		sc_wpun()->notices()->add( true, 'Done.' );
		$xpath = $this->xpath( $this->html( $admin ) );

		$this->assertSame( 1, $xpath->query( '//div[contains(@class,"sc-wpun-notice")]/following-sibling::nav' )->length );
		$this->assertSame( 0, $xpath->query( '//nav/following-sibling::div[contains(@class,"sc-wpun-notice")]' )->length );
	}

	/**
	 * Saving goes back to the General tab: the form carries the page it is on, which the save goes back to.
	 */
	public function test_saving_returns_to_the_general_tab() {
		$_SERVER['REQUEST_URI'] = '/wp-admin/options-general.php?page=wp-updates-notifier&tab=general';
		$xpath                  = $this->xpath( $this->html() );

		$referer = $xpath->query( '//form[input[@name="action"][@value="sc_wpun_save_settings"]]//input[@name="_wp_http_referer"]' );
		$this->assertSame( 1, $referer->length );
		$this->assertStringContainsString( 'tab=general', $referer->item( 0 )->getAttribute( 'value' ) );
	}

	/**
	 * The page lists the tabs in a labelled bar, titles each setting with its label, and a tab slug must be a non-empty clean key.
	 */
	public function test_the_bar_is_labelled_and_slugs_must_be_clean_keys() {
		add_filter(
			'sc_wpun_settings_tabs',
			static function ( $tabs ) {
				$tabs['']      = 'Empty';
				$tabs['Mine!'] = 'Unclean';
				$tabs['mine']  = 'Mine';
				return $tabs;
			}
		);
		foreach ( array( '', 'Mine!', 'mine' ) as $slug ) {
			add_action( 'sc_wpun_settings_tab_' . $slug, '__return_empty_string' );
		}

		$this->assertSame( array( 'general', 'mine' ), array_keys( sc_wpun()->settings_page()->tabs() ) );
		$this->assertStringContainsString( 'aria-label="Settings sections"', $this->html() );
	}

	/**
	 * Each setting is titled with its label, or its name when it has none.
	 */
	public function test_settings_are_titled_with_their_labels() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'general';
		ob_start();
		sc_wpun()->settings_page()->settings_page();
		$html = (string) ob_get_clean();

		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<html><body>' . $html . '</body></html>' );
		libxml_clear_errors();
		$xpath = new DOMXPath( $doc );

		$this->assertSame( 1, $xpath->query( '//th[@scope="row"][normalize-space(.)="Frequency to check"]' )->length );
		$this->assertSame( 0, $xpath->query( '//*[@id="sc_wpun_settings_main_show_about"]' )->length, 'Code-only settings have no field.' );
		$this->assertSame( 1, $xpath->query( '//*[@id="sc_wpun_settings_main_hide_updates"]' )->length, 'The setting after the code-only one is still drawn.' );
	}

	/**
	 * A setting supplied from outside says where it is set, in a note the control points to.
	 */
	public function test_the_note_of_an_external_setting() {
		add_filter(
			'sc_wpun_config_sources',
			static function ( $sources ) {
				$sources[] = new Test_Config_Source( array( 'SC_WPUN_SETTING_FREQUENCY' => 'weekly' ) );
				return $sources;
			}
		);
		sc_wpun()->config()->flush();

		$html = sc_wpun()->settings_page()->main_control( 'frequency' );

		$this->assertMatchesRegularExpression( '#<span class="description sc-wpun-external" id="sc_wpun_settings_main_frequency-external">Set by [^<]+</span>#', $html );
		sc_wpun()->config()->flush();
	}

	/**
	 * A saved frequency that is not offered anymore is explained.
	 */
	public function test_an_unavailable_frequency_is_explained() {
		$this->save_settings( array( 'frequency' => 'schedule_from_a_removed_plugin' ) );

		$html = sc_wpun()->settings_page()->main_control( 'frequency' );

		$this->assertStringContainsString( 'checks run at the interval they were last scheduled with', $html );
	}

	/**
	 * Every setting of the page draws its own control, and an unknown or code-only one draws nothing.
	 */
	public function test_each_setting_draws_its_control() {
		$page = sc_wpun()->settings_page();

		foreach ( array( 'notify_plugins', 'notify_themes', 'hide_updates' ) as $name ) {
			$this->assertStringContainsString( 'name="sc_wpun_settings[' . $name . ']', $page->main_control( $name ), $name );
		}

		ob_start();
		echo $page->main_control( '' ), $page->main_control( 'unknown' ), $page->main_control( 'show_about' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A test.
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * The plugin row links to the settings and the documentation, and only on its own row.
	 */
	public function test_the_plugin_row_links() {
		$page = sc_wpun()->settings_page();
		$own  = plugin_basename( SC_WPUN_FILE );

		$this->assertMatchesRegularExpression( '#^<a href="[^"]*options-general\.php\?page=wp-updates-notifier">Settings</a>$#', $page->plugin_action_links( array(), $own )[0] );
		$this->assertSame( array( 'x' ), $page->plugin_action_links( array( 'x' ), 'other/other.php' ) );
		$this->assertMatchesRegularExpression( '#^<a href="[^"]+">Documentation</a>$#', $page->plugin_row_meta( array(), $own )[0] );
		$this->assertSame( array(), $page->plugin_row_meta( array(), 'other/other.php' ) );
	}

	/**
	 * The test email goes to the email instances.
	 */
	public function test_the_test_email() {
		$this->setExpectedDeprecated( 'SC_WP_Updates_Notifier::send_test_email' );
		$this->save_settings();

		$this->legacy_facade()->send_test_email();

		$this->assertSame( 1, $this->sent_mail_count() );
		$this->assertStringContainsString( 'This is a test message from WP Updates Notifier.', $this->sent_mail()->body );
	}

	/**
	 * The settings page is added to the Settings menu and draws itself.
	 */
	public function test_the_settings_page_is_added_to_the_menu() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		sc_wpun()->settings_page()->admin_settings_menu();

		$hook = get_plugin_page_hook( 'wp-updates-notifier', 'options-general.php' );
		$this->assertNotEmpty( $hook );
		$this->assertNotFalse( has_action( $hook ) );
	}

	/**
	 * The error of a setting, from the round trip of the last save, is drawn with it.
	 */
	public function test_the_error_of_a_setting_is_drawn() {
		$round = array(
			'settings' => array( 'frequency' => 'bogus' ),
			'groups'   => array(),
			'errors'   => array( 'main/frequency' => 'The error' ),
		);

		$html = sc_wpun()->settings_page()->main_control( 'frequency', $round );

		$this->assertStringContainsString( 'The error', $html );
		$this->assertStringContainsString( 'aria-invalid="true"', $html );
		$this->assertStringNotContainsString( 'bogus', $html, 'The submitted value of the field that failed is not drawn.' );
	}

	/**
	 * The icons of the tabs, as slug => class, from the links.
	 *
	 * @param DOMXPath $xpath Page.
	 *
	 * @return array<string, string>
	 */
	private function tab_icons( DOMXPath $xpath ): array {
		$icons = array();
		foreach ( $xpath->query( '//nav[@class="nav-tab-wrapper"]/a' ) as $link ) {
			parse_str( (string) wp_parse_url( $link->getAttribute( 'href' ), PHP_URL_QUERY ), $query );
			$span = $xpath->query( './span[@aria-hidden="true"]', $link );
			if ( $span->length > 0 ) {
				$icons[ $query['tab'] ] = str_replace( 'dashicons ', '', $span->item( 0 )->getAttribute( 'class' ) );
			}
		}

		return $icons;
	}

	/**
	 * Free's tabs have their icons, before the label, and the labels are unchanged.
	 */
	public function test_the_tabs_of_the_plugin_have_icons() {
		$xpath = $this->xpath( $this->html() );

		$this->assertSame(
			array(
				'general'  => 'dashicons-admin-generic',
				'channels' => 'dashicons-megaphone',
				'muted'    => 'dashicons-controls-volumeoff',
				'about'    => 'dashicons-info-outline',
			),
			$this->tab_icons( $xpath )
		);
		$this->assertSame( 'General', trim( $xpath->query( '//nav/a' )->item( 0 )->textContent ) );
		$this->assertSame( 'span', $xpath->query( '//nav/a' )->item( 0 )->firstChild->nodeName );
	}

	/**
	 * The filter adds, changes and removes icons.
	 */
	public function test_the_icon_filter_adds_changes_and_removes() {
		$this->add_tab( 'mine', 'Mine' );
		add_filter(
			'sc_wpun_settings_tab_icons',
			static function ( $icons ) {
				$icons['mine']  = 'dashicons-star-filled';
				$icons['muted'] = 'dashicons-hidden';
				unset( $icons['about'] );
				return $icons;
			}
		);

		$this->assertSame(
			array(
				'general'  => 'dashicons-admin-generic',
				'channels' => 'dashicons-megaphone',
				'muted'    => 'dashicons-hidden',
				'mine'     => 'dashicons-star-filled',
			),
			$this->tab_icons( $this->xpath( $this->html() ) )
		);
	}

	/**
	 * Bad slugs and bad values are ignored, and an icon for a tab that is not shown draws nothing.
	 */
	public function test_the_icon_filter_ignores_bad_entries() {
		add_filter(
			'sc_wpun_settings_tab_icons',
			static function () {
				return array(
					'general'  => 'dashicons-foo"><script>',
					'channels' => 5,
					'muted'    => 'Dashicons-Hidden',
					'about'    => 'https://example.com/x.png',
					'Bad Slug' => 'dashicons-flag',
					7          => 'dashicons-flag',
					'ghost'    => 'dashicons-flag',
				);
			}
		);
		$html  = $this->html();
		$xpath = $this->xpath( $html );

		$this->assertSame( array(), $this->tab_icons( $xpath ) );
		$this->assertStringNotContainsString( 'dashicons-flag', $html );
		$this->assertStringNotContainsString( '<script>', $html );
	}

	/**
	 * A filter that returns something else than an array leaves no icons.
	 */
	public function test_the_icon_filter_returning_a_non_array() {
		add_filter( 'sc_wpun_settings_tab_icons', '__return_false' );

		$this->assertSame( array(), $this->tab_icons( $this->xpath( $this->html() ) ) );
	}

	/**
	 * An icon for a hidden tab draws nothing, and the tab filter keeps its shape.
	 */
	public function test_an_icon_for_a_hidden_tab_and_the_tab_filter_shape() {
		$seen = null;
		add_filter(
			'sc_wpun_settings_tab_icons',
			static function ( $icons ) {
				$icons['nothing_draws_it'] = 'dashicons-flag';
				return $icons;
			}
		);
		add_filter(
			'sc_wpun_settings_tabs',
			static function ( $tabs ) use ( &$seen ) {
				$seen                     = $tabs;
				$tabs['nothing_draws_it'] = 'Hidden';
				return $tabs;
			}
		);
		$xpath = $this->xpath( $this->html() );

		$this->assertSame( array( 'general', 'channels', 'muted', 'about' ), $this->tab_slugs( $xpath ) );
		$this->assertSame( array( 'general', 'channels', 'muted', 'about' ), array_keys( $seen ) );
		$this->assertSame( array( 'General', 'Channels', 'Muted', 'About' ), array_values( $seen ) );
		$this->assertArrayNotHasKey( 'nothing_draws_it', $this->tab_icons( $xpath ) );
	}

	/**
	 * Icons are asked for the visible tabs only: a tab nothing shows gets none, even with a valid slug and icon.
	 */
	public function test_tab_icons_are_given_only_for_the_tabs_asked_for() {
		add_filter(
			'sc_wpun_settings_tab_icons',
			static function ( $icons ) {
				$icons['ghost'] = 'dashicons-flag';

				return $icons;
			}
		);

		$icons = sc_wpun()->settings_page()->tab_icons(
			array(
				'general' => 'General',
				'muted'   => 'Muted',
			)
		);

		$this->assertSame(
			array(
				'general' => 'dashicons-admin-generic',
				'muted'   => 'dashicons-controls-volumeoff',
			),
			$icons
		);
	}

	/**
	 * A setting that has choices is not given an extra choice for a value it does not offer, only the frequency is.
	 */
	public function test_only_the_frequency_gets_an_extra_choice_for_a_saved_value() {
		$round = array(
			'settings' => array( 'notify_core' => 'bogus' ),
			'groups'   => array(),
			'errors'   => array(),
		);

		$html = sc_wpun()->settings_page()->main_control( 'notify_core', $round );

		$this->assertStringNotContainsString( 'no longer available', $html );
		$this->assertStringNotContainsString( 'value="bogus"', $html );
		$this->assertStringContainsString( 'Scheduled checks run WordPress', $html );
	}
}
