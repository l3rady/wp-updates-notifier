<?php
/**
 * The About tab and the code-only show_about setting (#185).
 *
 * A PHP constant cannot be undefined in one PHPUnit run, so the constant is covered by its name and the
 * other ways of supplying the value (test source, environment, filter) are tested in full.
 *
 * @package wp-updates-notifier
 */

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The tests set environment variables.

use WPUN\Admin\About_Tab;
use WPUN\Config_Context;
use WPUN\Plugin;

/**
 * Tab, setting, storage and the link list.
 */
class Test_About_Tab extends WPUN_Test_Case {

	/**
	 * Clean up the environment, the request and the resolver.
	 */
	public function tear_down() {
		putenv( 'SC_WPUN_SETTING_SHOW_ABOUT' );
		putenv( 'SC_WPUN_LOAD_FROM_ENV' );
		unset( $_ENV['SC_WPUN_SETTING_SHOW_ABOUT'], $_ENV['SC_WPUN_LOAD_FROM_ENV'], $_GET['tab'] );
		parent::tear_down();
	}

	/**
	 * The settings page HTML, as an administrator.
	 *
	 * @return string
	 */
	private function html(): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		sc_wpun()->settings_page()->admin_settings_init();
		ob_start();
		sc_wpun()->settings_page()->settings_page();

		return (string) ob_get_clean();
	}

	/**
	 * Supply show_about from a test source.
	 *
	 * @param mixed $value Value.
	 */
	private function supply( $value ) {
		$source = new Test_Config_Source( array( 'SC_WPUN_SETTING_SHOW_ABOUT' => $value ) );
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
	 * The slugs of the tabs in the bar.
	 *
	 * @param string $html Page HTML.
	 *
	 * @return string[]
	 */
	private function tab_slugs( string $html ): array {
		preg_match_all( '/<a class="nav-tab[^"]*" href="[^"]*&#038;tab=([a-z]+)"/', $html, $found );

		return $found[1];
	}

	/**
	 * Shown by default, last, with every link escaped and each marked as external for screen readers.
	 */
	public function test_shown_by_default_and_last() {
		$html = $this->html();

		$this->assertTrue( sc_wpun()->settings()->show_about() );
		$this->assertSame( array( 'general', 'channels', 'muted', 'about' ), $this->tab_slugs( $html ) );

		$_GET['tab'] = 'about';
		$html        = $this->html();
		$this->assertStringContainsString( 'sc-wpun-about', $html );
		$this->assertSame( 1, preg_match_all( '/<h1[ >]/', $html ) );

		// Each block is a panel whose first child is its heading.
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<html><body>' . $html . '</body></html>' );
		libxml_clear_errors();
		$xpath = new DOMXPath( $doc );
		$this->assertSame( 6, $xpath->query( '//div[@class="sc-wpun-about"]//h2' )->length );
		$this->assertSame( 6, $xpath->query( '//div[@class="sc-wpun-about"]/section[@class="sc-wpun-panel"][*[1][self::h2][@class="sc-wpun-panel-title"]]' )->length );
		$this->assertSame( 0, $xpath->query( '//div[@class="sc-wpun-about"]/*[not(self::section)]' )->length );
		foreach ( About_Tab::links() as $slug => $url ) {
			$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $html, $slug );
		}
		$this->assertSame( count( About_Tab::links() ), substr_count( $html, 'class="screen-reader-text"> (external link)</span></a>' ) );
		$this->assertStringContainsString( "define( 'SC_WPUN_SETTING_SHOW_ABOUT', false );", $html );
		$this->assertStringContainsString( 'Scott Cariss', $html );
	}

	/**
	 * Every link is an https address.
	 */
	public function test_links_are_secure_addresses() {
		foreach ( About_Tab::links() as $slug => $url ) {
			$this->assertStringStartsWith( 'https://', $url, $slug );
			$this->assertSame( esc_url_raw( $url ), $url, $slug );
		}
	}

	/**
	 * The addresses are on the documentation home page too, so one changed in only one place fails here.
	 */
	public function test_links_match_the_documentation_home_page() {
		$home = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/index.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$this->assertNotSame( '', $home );

		$links = About_Tab::links();
		$this->assertSame( Plugin::SITE_URL, $links['documentation'], 'The site root.' );
		$this->assertSame( Plugin::SITE_URL . '#support-the-project', $links['donate'] );
		$this->assertMatchesRegularExpression( '/^## Support the project$/m', $home, 'The fragment of the donate link.' );

		foreach ( $links as $slug => $url ) {
			if ( str_starts_with( $url, Plugin::SITE_URL ) ) {
				continue; // The home page is the site root.
			}
			$this->assertStringContainsString( $url, $home, $slug );
		}
	}

	/**
	 * The generated readme's Donate link and the plugin header's Author URI point at the same sections of the documentation home page.
	 */
	public function test_readme_and_header_link_the_documentation_home_page() {
		$root = dirname( __DIR__, 2 );
		require_once $root . '/bin/readme.php';

		$home   = (string) file_get_contents( $root . '/docs/index.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$readme = wpun_render_readme( $root );
		$header = get_file_data( SC_WPUN_FILE, array( 'author_uri' => 'Author URI' ) );

		$this->assertSame( 1, preg_match( '/^Donate link: *(\S+)$/m', $readme, $donate ) );
		$this->assertSame( About_Tab::links()['donate'], $donate[1] );
		$this->assertSame( Plugin::SITE_URL . '#about-the-developer', $header['author_uri'] );
		$this->assertMatchesRegularExpression( '/^## About the developer$/m', $home, 'The fragment of the Author URI.' );
	}

	/**
	 * Values that turn the setting off are honoured however they are supplied; the tab and its link go.
	 *
	 * @dataProvider data_hidden_by
	 *
	 * @param callable $hide Hides the tab.
	 */
	public function test_it_can_be_hidden( callable $hide ) {
		$hide( $this );

		$this->assertFalse( sc_wpun()->settings()->show_about() );
		$this->assertSame( array(), wp_list_pluck( sc_wpun()->config()->problems(), 'key' ) );
		$this->assertSame( array( 'general', 'channels', 'muted' ), $this->tab_slugs( $this->html() ) );

		// The request for the tab falls back to General.
		$_GET['tab'] = 'about';
		$html        = $this->html();
		$this->assertStringNotContainsString( 'sc-wpun-about', $html );
		$this->assertStringContainsString( 'sc-wpun-last-check', $html );
		$this->assertMatchesRegularExpression( '/nav-tab-active" href="[^"]*tab=general"/', $html );
	}

	/**
	 * The ways of hiding the tab.
	 *
	 * @return array<string, array<int, callable>>
	 */
	public function data_hidden_by() {
		return array(
			'a configuration source'  => array(
				static function ( $test ) {
					$test->supply( false );
				},
			),
			'a source with a string'  => array(
				static function ( $test ) {
					$test->supply( 'off' );
				},
			),
			'an environment variable' => array(
				static function () {
					putenv( 'SC_WPUN_LOAD_FROM_ENV=1' );
					putenv( 'SC_WPUN_SETTING_SHOW_ABOUT=0' );
					sc_wpun()->config()->flush();
				},
			),
			'the config value filter' => array(
				static function () {
					add_filter(
						'sc_wpun_config_value',
						static function ( $value, $context ) {
							return 'show_about' === $context->get_setting() ? false : $value;
						},
						10,
						2
					);
					sc_wpun()->config()->flush();
				},
			),
		);
	}

	/**
	 * Without the opt-in the environment is not read.
	 */
	public function test_the_environment_needs_the_opt_in() {
		putenv( 'SC_WPUN_SETTING_SHOW_ABOUT=0' );
		sc_wpun()->config()->flush();

		$this->assertTrue( sc_wpun()->settings()->show_about() );
	}

	/**
	 * The constant is read under this name, and a source for the setting is named in the screen's terms.
	 */
	public function test_the_constant_name() {
		$this->assertSame( 'SC_WPUN_SETTING_SHOW_ABOUT', Config_Context::setting( 'show_about' )->get_key() );
		$this->assertSame( 'Test vault', ( new Test_Config_Source( array() ) )->get_label( 'SC_WPUN_SETTING_SHOW_ABOUT' ) );
		$this->supply( false );
		$this->assertSame( 'Test vault', sc_wpun()->settings()->external_source( 'show_about' ) );
	}

	/**
	 * An add-on's tab comes before About.
	 */
	public function test_addon_tabs_come_before_about() {
		add_filter(
			'sc_wpun_settings_tabs',
			static function ( $tabs ) {
				$tabs['mine'] = 'Mine';
				return $tabs;
			}
		);
		add_action( 'sc_wpun_settings_tab_mine', '__return_empty_string' );

		$this->assertSame( array( 'general', 'channels', 'muted', 'mine', 'about' ), $this->tab_slugs( $this->html() ) );
		$this->assertSame( 'about', array_key_last( sc_wpun()->settings_page()->tabs() ) );
	}

	/**
	 * The General tab has no control for the setting.
	 */
	public function test_the_general_tab_has_no_control() {
		$html = $this->html();

		$this->assertStringNotContainsString( 'show_about', $html );
		$this->assertArrayHasKey( 'show_about', sc_wpun()->settings()->schemas() );
	}

	/**
	 * Saving never writes the setting, and a stray stored value does not change the tab.
	 */
	public function test_it_is_never_stored() {
		$this->save_settings();
		$page = sc_wpun()->settings_page();

		$valid = $page->sc_wpun_settings_validate(
			array(
				'frequency'  => 'daily',
				'show_about' => '0',
			)
		);
		$this->assertArrayNotHasKey( 'show_about', $valid );
		$this->assertSame( 'daily', $valid['frequency'] );

		$page->admin_settings_init();
		sc_wpun()->network_context()->update_option( 'sc_wpun_settings', array_merge( $this->global_settings(), array( 'show_about' => '0' ) ) );
		$this->assertArrayNotHasKey( 'show_about', $this->stored_settings() );
		$this->assertArrayNotHasKey( 'show_about', sc_wpun()->settings()->stored() );
		$this->assertArrayNotHasKey( 'show_about', sc_wpun()->settings()->get() );
		$this->assertArrayNotHasKey( 'show_about', sc_wpun()->settings()->default_settings() );
		$this->assertTrue( sc_wpun()->settings()->show_about() );
	}

	/**
	 * The upgrade drops a stored show_about.
	 */
	public function test_the_upgrade_drops_a_stray_stored_value() {
		sc_wpun()->network_context()->update_option( 'sc_wpun_settings', array_merge( $this->global_settings(), array( 'show_about' => '0' ) ) );
		sc_wpun()->network_context()->update_option( 'sc_wpun_settings_ver', '12.0' );

		sc_wpun()->settings()->maybe_upgrade();

		$this->assertArrayNotHasKey( 'show_about', $this->stored_settings() );
		$this->assertTrue( sc_wpun()->settings()->show_about() );
	}

	/**
	 * An invalid value leaves the tab shown and is reported with the right fallback, without the value.
	 */
	public function test_an_invalid_value_is_reported() {
		$this->supply( 'maybe' );

		$this->assertTrue( sc_wpun()->settings()->show_about() );
		// Nothing resolved the setting through the page yet: the report does it.
		$tests  = apply_filters( 'site_status_tests', array( 'direct' => array() ) );
		$result = call_user_func( $tests['direct']['sc_wpun_config']['test'] );
		$this->assertStringContainsString( 'SC_WPUN_SETTING_SHOW_ABOUT', $result['description'] );
		$this->assertStringContainsString( 'so the default is used', $result['description'] );
		$this->assertStringNotContainsString( 'maybe', $result['description'] );
		$this->assertStringNotContainsString( 'so the saved one is used', $result['description'] );

		$this->assertStringContainsString( 'SC_WPUN_SETTING_SHOW_ABOUT', $this->html() );
	}

	/**
	 * An invalid value of a stored setting still says the saved one is used.
	 */
	public function test_stored_settings_keep_their_message() {
		$source = new Test_Config_Source( array( 'SC_WPUN_SETTING_HIDE_UPDATES' => 'maybe' ) );
		add_filter(
			'sc_wpun_config_sources',
			static function ( $sources ) use ( $source ) {
				$sources[] = $source;
				return $sources;
			}
		);
		sc_wpun()->config()->flush();
		sc_wpun()->settings()->get();

		$this->assertStringContainsString( 'saved one', sc_wpun()->config()->problems()[0]['message'] );
	}

	/**
	 * Every heading and paragraph is there, each link keeps its address, its words and its hidden "(external link)" text.
	 */
	public function test_the_tab_has_all_its_texts_and_whole_links() {
		$xpath = $this->dom( $this->render( array( sc_wpun()->about_tab(), 'render' ) ) );

		$this->assertSame(
			array( 'About the plugin', 'Help and bugs', 'Leave a review', 'Donate', 'About the developer', 'For power users' ),
			array_map( static fn( $node ) => trim( $node->textContent ), iterator_to_array( $xpath->query( '//h2[@class="sc-wpun-panel-title"]' ) ) ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		);
		$texts = array_map( static fn( $node ) => trim( preg_replace( '/\s+/', ' ', $node->textContent ) ), iterator_to_array( $xpath->query( '//section/p' ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertContains( 'WP Updates Notifier checks your site for WordPress core, plugin and theme updates and tells you about each new version once. It is free and open source, with no tracking and no account to sign up for.', $texts );
		$this->assertContains( 'WP Updates Notifier is free. If it saves you time and you would like to say thanks, a donation helps keep it maintained.', $texts );
		$this->assertContains( 'Scott Cariss', $texts );
		$this->assertContains( 'I have been a software engineer for over 20 years and I am now a Lead Platform Engineer, building the platforms other engineers ship on. I first released WP Updates Notifier on WordPress.org in 2011, and it now runs on around 30,000 sites.', $texts );
		$this->assertContains( 'You can hide this tab with a line in wp-config.php:', $texts );
		$this->assertContains( 'The setting is never stored and has no field on the settings screen. An environment variable, a configuration source or the sc_wpun_config_value filter can set it too. If you hide the tab, please consider a donation or a review in return.', $texts );

		$links = $xpath->query( '//div[@class="sc-wpun-about"]//a' );
		$this->assertSame( count( About_Tab::links() ), $links->length );
		foreach ( $links as $link ) {
			$this->assertStringStartsWith( 'https://', $link->getAttribute( 'href' ) );
			$this->assertSame( 1, $xpath->query( './span[@class="screen-reader-text"]', $link )->length );
			$this->assertSame( XML_TEXT_NODE, $link->firstChild->nodeType, 'The link has words of its own before the hidden text.' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$this->assertNotSame( '', trim( $link->firstChild->textContent ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$this->assertSame( '(external link)', trim( $xpath->query( './span', $link )->item( 0 )->textContent ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
	}

	/**
	 * The General tab has a row for each setting that has a field, and none for the code-only About tab setting.
	 */
	public function test_the_general_tab_has_no_row_for_the_code_only_setting() {
		$expected = count(
			array_filter(
				sc_wpun()->settings()->schemas(),
				static fn( $schema ) => false !== ( $schema['storage'] ?? true )
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		sc_wpun()->settings_page()->admin_settings_init();
		$xpath = $this->dom( $this->render( array( sc_wpun()->settings_page(), 'render_general_tab' ) ) );

		$this->assertSame( $expected, $xpath->query( '//fieldset[@class="sc-wpun-panel"][legend/h2="Settings"]//tr' )->length );
		$this->assertSame( 0, $xpath->query( '//*[contains(@id,"show_about")]' )->length );
	}
}
