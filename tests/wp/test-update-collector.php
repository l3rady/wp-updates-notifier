<?php
/**
 * What the update collector reads from WordPress: the shape of the data it returns, and what it leaves out.
 *
 * @package wp-updates-notifier
 */

use WPUN\Auto_Update_Policy;
use WPUN\Update_Collector;

/**
 * Update_Collector, driven directly.
 */
class Test_Update_Collector extends WPUN_Test_Case {

	/**
	 * A theme folder made for a test, to remove again.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	/**
	 * Start with no updates waiting.
	 */
	public function set_up() {
		parent::set_up();

		$this->set_updates();
	}

	/**
	 * Remove the theme folder of a test.
	 */
	public function tear_down() {
		if ( '' !== $this->theme_dir ) {
			$this->remove_dir( $this->theme_dir );
			wp_clean_themes_cache();
		}

		parent::tear_down();
	}

	/**
	 * A collector, and what it collects for the given settings.
	 *
	 * @param array $options Settings to override: all the parts are looked at, with download links.
	 * @return array The collected items and keys still waiting.
	 */
	private function collect( array $options = array() ): array {
		$collector = new Update_Collector( new Auto_Update_Policy(), sc_wpun()->network_context() );

		return $collector->collect(
			$options + array(
				'notify_core'    => 'all',
				'notify_plugins' => 'all',
				'notify_themes'  => 'all',
				'download_links' => true,
			)
		);
	}

	/**
	 * Only one part is looked at.
	 *
	 * @param string $part Core, plugins or themes.
	 * @return array The options.
	 */
	private function only( string $part ): array {
		return array(
			'notify_core'    => 'core' === $part ? 'all' : 'none',
			'notify_plugins' => 'plugins' === $part ? 'all' : 'none',
			'notify_themes'  => 'themes' === $part ? 'all' : 'none',
		);
	}

	/**
	 * Make WordPress offer a core update with the properties given.
	 *
	 * @param array $offer Properties of the offer, over an upgrade to 99.0.0.
	 */
	private function offer_core( array $offer ) {
		$core                  = new stdClass();
		$core->last_checked    = time();
		$core->version_checked = wp_get_wp_version();
		$core->translations    = array();
		$core->updates         = array(
			(object) ( $offer + array(
				'response' => 'upgrade',
				'current'  => '99.0.0',
				'version'  => '99.0.0',
			) ),
		);
		set_site_transient( 'update_core', $core );
	}

	/**
	 * Make WordPress offer the plugin updates given, by plugin file, as the stored transient holds them.
	 *
	 * @param array $response Plugin file => entry.
	 */
	private function offer_plugins( array $response ) {
		set_site_transient(
			'update_plugins',
			(object) array(
				'last_checked' => time(),
				'checked'      => wp_list_pluck( get_plugins(), 'Version' ),
				'response'     => $response,
				'translations' => array(),
				'no_update'    => array(),
			)
		);
	}

	/**
	 * Make WordPress offer the theme updates given, by stylesheet.
	 *
	 * @param array $response Stylesheet => entry.
	 */
	private function offer_themes( array $response ) {
		set_site_transient(
			'update_themes',
			(object) array(
				'last_checked' => time(),
				'checked'      => array_map(
					static function ( $theme ) {
						return $theme->get( 'Version' );
					},
					wp_get_themes()
				),
				'response'     => $response,
				'translations' => array(),
			)
		);
	}

	/**
	 * The stylesheet of a theme the site has.
	 *
	 * @return string
	 */
	private function a_theme(): string {
		return (string) array_key_first( wp_get_themes() );
	}

	/**
	 * The installed themes give a name and a version, also for a theme folder WordPress cannot read.
	 */
	public function test_installed_themes_have_a_name_and_a_version_as_text() {
		$collector = new Update_Collector( new Auto_Update_Policy(), sc_wpun()->network_context() );
		$theme     = $this->a_theme();
		$expected  = wp_get_theme( $theme );

		$this->theme_dir = get_theme_root() . '/wpun-broken-theme';
		wp_mkdir_p( $this->theme_dir );
		wp_clean_themes_cache();

		$installed = $collector->installed( 'theme' );

		$this->assertSame(
			array(
				'name'    => (string) $expected->get( 'Name' ),
				'version' => (string) $expected->get( 'Version' ),
			),
			$installed[ $theme ]
		);
		$this->assertArrayHasKey( 'wpun-broken-theme', $installed, 'A theme with no style.css is installed too.' );
		$this->assertSame( 'wpun-broken-theme', $installed['wpun-broken-theme']['name'] );
		$this->assertSame( '', $installed['wpun-broken-theme']['version'], 'No version is text, not false.' );
	}

	/**
	 * A core update that the filter turns down is still waiting.
	 */
	public function test_a_core_update_a_filter_refuses_is_still_waiting() {
		$this->set_updates( '99.0.0' );
		add_filter( 'sc_wpun_core_needs_update', '__return_false' );

		$result = $this->collect( $this->only( 'core' ) );

		$this->assertSame( array(), $result['items'] );
		$this->assertSame( array( 'core' => array( 'core' ) ), $result['checked'] );
	}

	/**
	 * The version a core offer gives is text, whatever type the data holds.
	 */
	public function test_a_core_version_that_is_a_number_is_text() {
		$this->offer_core(
			array(
				'current' => 99,
				'version' => 99,
			)
		);
		$seen = null;
		add_filter(
			'sc_wpun_core_needs_update',
			static function ( $needs, $new_version ) use ( &$seen ) {
				$seen = $new_version;
				return $needs;
			},
			10,
			2
		);

		$result = $this->collect( $this->only( 'core' ) );

		$this->assertSame( '99', $seen );
		$this->assertSame( '99', $result['items'][0]->get_new_version() );
	}

	/**
	 * The download of a core update: its `download` address, else the `full` package, else none.
	 */
	public function test_the_core_download_address() {
		$this->offer_core(
			array(
				'download' => false,
				'packages' => (object) array( 'full' => 'https://downloads.example.org/full.zip' ),
			)
		);
		$this->assertSame( 'https://downloads.example.org/full.zip', $this->collect( $this->only( 'core' ) )['items'][0]->get_links()['download'], 'An empty download is not an address.' );

		$this->offer_core( array( 'download' => 'https://downloads.example.org/own.zip' ) );
		$this->assertSame( 'https://downloads.example.org/own.zip', $this->collect( $this->only( 'core' ) )['items'][0]->get_links()['download'] );

		$this->offer_core( array() );
		$this->assertArrayNotHasKey( 'download', $this->collect( $this->only( 'core' ) )['items'][0]->get_links(), 'No address at all.' );

		$this->offer_core( array( 'packages' => (object) array( 'other' => 'https://downloads.example.org/other.zip' ) ) );
		$this->assertArrayNotHasKey( 'download', $this->collect( $this->only( 'core' ) )['items'][0]->get_links(), 'Packages without a full one.' );

		$this->offer_core( array( 'packages' => 'junk' ) );
		$this->assertArrayNotHasKey( 'download', $this->collect( $this->only( 'core' ) )['items'][0]->get_links() );
	}

	/**
	 * A filter of the download address can empty it with anything that is not text, and a number becomes text.
	 */
	public function test_the_download_address_filter_may_return_other_types() {
		$this->offer_core( array( 'download' => 'https://downloads.example.org/own.zip' ) );

		add_filter( 'sc_wpun_item_download_url', '__return_false' );
		$this->assertArrayNotHasKey( 'download', $this->collect( $this->only( 'core' ) )['items'][0]->get_links() );
		remove_filter( 'sc_wpun_item_download_url', '__return_false' );

		add_filter(
			'sc_wpun_item_download_url',
			static function () {
				return 5;
			}
		);
		$this->assertSame( '5', $this->collect( $this->only( 'core' ) )['items'][0]->get_links()['download'] );
	}

	/**
	 * What still waits is given as text keys, also when the key is a number, and also when a filter reports nothing.
	 */
	public function test_the_keys_that_wait_are_text() {
		// A plugin and a theme that are not installed make WordPress ask again: it is not asked here.
		remove_all_actions( 'wp_update_plugins' );
		remove_all_actions( 'wp_update_themes' );
		$this->offer_plugins( array( '123' => (object) array( 'new_version' => '2' ) ) );
		$this->offer_themes( array( '2024' => array( 'new_version' => '3' ) ) );

		$result = $this->collect();

		$this->assertSame( array( '123' ), $result['checked']['plugin'] );
		$this->assertSame( array( '2024' ), $result['checked']['theme'] );
	}

	/**
	 * When the filters leave nothing to report, the keys that wait are still given.
	 */
	public function test_nothing_to_report_still_gives_the_keys_that_wait() {
		$this->offer_plugins( array( 'hello.php' => (object) array( 'new_version' => '9.9.9' ) ) );
		$this->offer_themes( array( $this->a_theme() => array( 'new_version' => '9.9.9' ) ) );
		add_filter( 'sc_wpun_plugins_need_update', '__return_empty_array' );
		add_filter( 'sc_wpun_themes_need_update', '__return_empty_array' );

		$this->assertSame(
			array(
				'items'   => array(),
				'checked' => array( 'plugin' => array( 'hello.php' ) ),
			),
			$this->collect( $this->only( 'plugins' ) )
		);
		$this->assertSame(
			array(
				'items'   => array(),
				'checked' => array( 'theme' => array( $this->a_theme() ) ),
			),
			$this->collect( $this->only( 'themes' ) )
		);
	}

	/**
	 * A theme that is installed and waiting is reported with the keys that wait.
	 */
	public function test_a_theme_waiting_is_reported_with_the_keys_that_wait() {
		$theme = $this->a_theme();
		$this->offer_themes( array( $theme => array( 'new_version' => '9.9.9' ) ) );

		$result = $this->collect( $this->only( 'themes' ) );

		$this->assertCount( 1, $result['items'] );
		$this->assertSame( $theme, $result['items'][0]->get_key() );
		$this->assertSame( array( 'theme' => array( $theme ) ), $result['checked'] );
	}

	/**
	 * With no theme update waiting the theme filter is not asked.
	 */
	public function test_no_theme_update_waiting_does_not_ask_the_filter() {
		$asked = false;
		add_filter(
			'sc_wpun_themes_need_update',
			static function ( $themes ) use ( &$asked ) {
				$asked = true;
				return $themes;
			}
		);

		$result = $this->collect( $this->only( 'themes' ) );

		$this->assertFalse( $asked );
		$this->assertSame(
			array(
				'items'   => array(),
				'checked' => array( 'theme' => array() ),
			),
			$result
		);
	}

	/**
	 * The active plugins option can hold anything: it is read as a list of files.
	 */
	public function test_an_active_plugins_option_that_is_not_a_list_is_nothing() {
		$this->offer_plugins( array( 'hello.php' => (object) array( 'new_version' => '9.9.9' ) ) );
		update_option( 'active_plugins', 'junk' );

		$result = $this->collect( array( 'notify_plugins' => 'active' ) + $this->only( 'plugins' ) );

		$this->assertSame( array(), $result['items'] );
	}

	/**
	 * A plugin entry whose version is empty text, also as false, is dropped, and every property is text.
	 */
	public function test_plugin_entries_are_normalised() {
		$updates = Update_Collector::normalise_plugin_updates(
			array(
				'false.php' => (object) array( 'new_version' => false ),
				'zero.php'  => (object) array( 'new_version' => 0 ),
				'array.php' => array(
					'new_version' => 2,
					'url'         => 12,
					'slug'        => 3.5,
					'package'     => array( 'x' ),
				),
			)
		);

		$this->assertSame( array( 'zero.php', 'array.php' ), array_keys( $updates ) );
		$this->assertSame( '0', $updates['zero.php']->new_version );
		$this->assertSame( '2', $updates['array.php']->new_version );
		$this->assertSame( '12', $updates['array.php']->url );
		$this->assertSame( '3.5', $updates['array.php']->slug );
		$this->assertSame( '', $updates['array.php']->package );
		$this->assertSame( '', $updates['array.php']->id );
	}

	/**
	 * A theme entry is dropped without a usable version, and its properties are text.
	 */
	public function test_theme_entries_are_normalised() {
		$updates = Update_Collector::normalise_theme_updates(
			array(
				'false'    => array( 'new_version' => false ),
				'list'     => array( 'new_version' => array( '1' ) ),
				'numbers'  => array(
					'new_version' => 5,
					'url'         => 12,
					'package'     => 3.5,
				),
				'bare'     => array( 'new_version' => '1' ),
				'bad_url'  => (object) array(
					'new_version' => '2',
					'url'         => array( 'x' ),
				),
				'2024'     => array( 'new_version' => '3' ),
				'no_entry' => 'junk',
				'missing'  => array( 'url' => 'https://example.org' ),
			)
		);

		$this->assertSame( array( 'numbers', 'bare', 'bad_url', '2024' ), array_map( 'strval', array_keys( $updates ) ) );
		$this->assertSame( '5', $updates['numbers']['new_version'] );
		$this->assertSame( '12', $updates['numbers']['url'] );
		$this->assertSame( '3.5', $updates['numbers']['package'] );
		$this->assertSame( '', $updates['bare']['url'] );
		$this->assertSame( '', $updates['bare']['package'] );
		$this->assertSame( '', $updates['bad_url']['url'] );
	}

	/**
	 * Only a plugin or a theme has an offered version: core has none, even when the theme data lists a key called core.
	 */
	public function test_core_has_no_offered_version() {
		$this->offer_themes( array( 'core' => array( 'new_version' => '9.9.9' ) ) );

		$this->assertNull( Update_Collector::offered_version( 'core', 'core' ) );
		$this->assertSame( '9.9.9', Update_Collector::offered_version( 'theme', 'core' ) );
	}

	/**
	 * With no plugin update waiting the plugin filter is not asked.
	 */
	public function test_no_plugin_update_waiting_does_not_ask_the_filter() {
		$asked = false;
		add_filter(
			'sc_wpun_plugins_need_update',
			static function ( $plugins ) use ( &$asked ) {
				$asked = true;
				return $plugins;
			}
		);

		$result = $this->collect( $this->only( 'plugins' ) );

		$this->assertFalse( $asked );
		$this->assertSame( array( 'plugin' => array() ), $result['checked'] );
	}

	/**
	 * Update data that has no response gives no offered version.
	 */
	public function test_update_data_without_a_response_has_no_offered_version() {
		set_site_transient( 'update_themes', (object) array( 'last_checked' => time() ) );
		set_site_transient( 'update_plugins', (object) array( 'last_checked' => time() ) );

		$this->assertNull( Update_Collector::offered_version( 'theme', 'any' ) );
		$this->assertNull( Update_Collector::offered_version( 'plugin', 'any.php' ) );
	}
}
