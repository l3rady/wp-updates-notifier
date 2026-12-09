<?php
/**
 * The plugin.
 *
 * @package wp-updates-notifier
 */

namespace WPUN;

use WPUN\Admin\About_Tab;
use WPUN\Admin\Channel_Form;
use WPUN\Admin\Settings_Group_Form;
use WPUN\Admin\Channels_Tab;
use WPUN\Admin\Check_Now;
use WPUN\Admin\Mute_Actions;
use WPUN\Admin\Muted_Tab;
use WPUN\Admin\Network_Activation_Notice;
use WPUN\Admin\Notices;
use WPUN\Admin\Plugins_Screen_Mutes;
use WPUN\Admin\Settings_Page;
use WPUN\Admin\Plugin_Requirements;
use WPUN\Admin\Update_Nag;
use WPUN\CLI\Channels_Command;
use WPUN\CLI\Updates_Notifier_Command;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Not loaded by WordPress.
}

/**
 * Owns the components of the plugin and registers their hooks.
 *
 * @internal
 */
class Plugin {
	/**
	 * The plugin header an add-on declares the API version it needs in, as a version constraint.
	 *
	 * @var string
	 */
	public const API_HEADER = 'Requires WPUN API';

	/**
	 * The plugin's website, with the documentation. The root opens the newest release's docs.
	 *
	 * @var string
	 */
	public const SITE_URL = 'https://wpun.cariss.dev/';

	/**
	 * Whether the plugin has been initialised in this request.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Channel instance storage.
	 *
	 * @var Channel_Store
	 */
	private $channel_store;

	/**
	 * Run state.
	 *
	 * @var State
	 */
	private $state;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	private $scheduler;

	/**
	 * Notifier.
	 *
	 * @var Notifier
	 */
	private $notifier;

	/**
	 * Update checker.
	 *
	 * @var Update_Checker
	 */
	private $update_checker;

	/**
	 * Notification channels.
	 *
	 * @var Channel_Registry
	 */
	private $channels;

	/**
	 * Dispatcher.
	 *
	 * @var Dispatcher
	 */
	private $dispatcher;

	/**
	 * Settings page.
	 *
	 * @var Settings_Page|null
	 */
	private $settings_page = null;

	/**
	 * Channels tab.
	 *
	 * @var Channels_Tab|null
	 */
	private $channels_tab = null;

	/**
	 * The About tab.
	 *
	 * @var About_Tab|null
	 */
	private $about_tab = null;

	/**
	 * The Check now button.
	 *
	 * @var Check_Now|null
	 */
	private $check_now = null;

	/**
	 * The add and edit forms of a channel.
	 *
	 * @var Channel_Form|null
	 */
	private $channel_form = null;

	/**
	 * Panels and forms of the settings groups, built on first use.
	 *
	 * @var Settings_Group_Form|null
	 */
	private $settings_group_form = null;

	/**
	 * Notices about what an admin action did.
	 *
	 * @var Notices|null
	 */
	private $notices = null;

	/**
	 * Update nag.
	 *
	 * @var Update_Nag|null
	 */
	private $update_nag = null;

	/**
	 * The notices about the API requirement of add-ons on the Plugins screen.
	 *
	 * @var Plugin_Requirements|null
	 */
	private $plugin_requirements = null;

	/**
	 * What muting shares between the Plugins screen and the Muted tab.
	 *
	 * @var Mute_Actions|null
	 */
	private $mute_actions = null;

	/**
	 * The Muted tab.
	 *
	 * @var Muted_Tab|null
	 */
	private $muted_tab = null;

	/**
	 * Muting from the Plugins screen.
	 *
	 * @var Plugins_Screen_Mutes|null
	 */
	private $plugins_screen_mutes = null;

	/**
	 * The notice of a copy that is not network-activated.
	 *
	 * @var Network_Activation_Notice|null
	 */
	private $network_activation_notice = null;

	/**
	 * Resolver of configuration supplied from outside the database.
	 *
	 * @var Config
	 */
	private $config;

	/**
	 * Report of configuration problems.
	 *
	 * @var Config_Report
	 */
	private $config_report;

	/**
	 * Site Health tests and debug information.
	 *
	 * @var Site_Health
	 */
	private $site_health;

	/**
	 * Report of modules refused for needing a newer API.
	 *
	 * @var Rejected_Channels
	 */
	private $rejected_channels;

	/**
	 * Bundled translations.
	 *
	 * @var Translations
	 */
	private $translations;

	/**
	 * Storage of the mutes.
	 *
	 * @var Mute_Store
	 */
	private $mute_store;

	/**
	 * Where the plugin's options are stored.
	 *
	 * @var Network_Context
	 */
	private $network_context;

	/**
	 * Settings groups registered by add-ons.
	 *
	 * @var Settings_Groups
	 */
	private $settings_groups;

	/**
	 * What muting shares between the Plugins screen and the Muted tab, built on first use.
	 *
	 * @return Mute_Actions
	 */
	public function mute_actions(): Mute_Actions {
		$this->mute_actions ??= new Mute_Actions( $this->mute_store );

		return $this->mute_actions;
	}

	/**
	 * The Muted tab, built on first use: front-end requests never need it.
	 *
	 * @return Muted_Tab
	 */
	public function muted_tab(): Muted_Tab {
		$this->muted_tab ??= new Muted_Tab( $this->mute_actions(), $this->notices(), $this->status_report(), $this->network_context );

		return $this->muted_tab;
	}

	/**
	 * Muting from the Plugins screen, built on first use: front-end requests never need it.
	 *
	 * @return Plugins_Screen_Mutes
	 */
	public function plugins_screen_mutes(): Plugins_Screen_Mutes {
		$this->plugins_screen_mutes ??= new Plugins_Screen_Mutes( $this->mute_store, $this->mute_actions(), $this->notices(), $this->network_context );

		return $this->plugins_screen_mutes;
	}

	/**
	 * The notice of a copy that is not network-activated, built on first use: only such a copy needs it.
	 *
	 * @return Network_Activation_Notice
	 */
	public function network_activation_notice(): Network_Activation_Notice {
		$this->network_activation_notice ??= new Network_Activation_Notice();

		return $this->network_activation_notice;
	}

	/**
	 * Channels tab, built on first use: front-end requests never need it.
	 *
	 * @return Channels_Tab
	 */
	public function channels_tab(): Channels_Tab {
		$this->channels_tab ??= new Channels_Tab( $this->channel_store, $this->channels, $this->dispatcher, $this->state, $this->notices(), $this->channel_form() );

		return $this->channels_tab;
	}

	/**
	 * The About tab, built on first use: front-end requests never need it.
	 *
	 * @return About_Tab
	 */
	public function about_tab(): About_Tab {
		$this->about_tab ??= new About_Tab();

		return $this->about_tab;
	}

	/**
	 * The Check now button, built on first use: front-end requests never need it.
	 *
	 * @return Check_Now
	 */
	public function check_now(): Check_Now {
		$this->check_now ??= new Check_Now( $this->channel_store, $this->status_report(), $this->notices(), $this->update_checker, $this->state, $this->network_context );

		return $this->check_now;
	}

	/**
	 * The add and edit forms of a channel, built on first use: front-end requests never need them.
	 *
	 * @return Channel_Form
	 */
	public function channel_form(): Channel_Form {
		$this->channel_form ??= new Channel_Form( $this->channel_store, $this->channels, $this->dispatcher, $this->state, $this->notices(), $this->settings(), $this->network_context );

		return $this->channel_form;
	}

	/**
	 * Panels and forms of the settings groups.
	 *
	 * @internal
	 *
	 * @return Settings_Group_Form
	 */
	public function settings_group_form(): Settings_Group_Form {
		$this->settings_group_form ??= new Settings_Group_Form( $this->settings_groups );

		return $this->settings_group_form;
	}

	/**
	 * Notices about what an admin action did, built on first use.
	 *
	 * @return Notices
	 */
	public function notices(): Notices {
		$this->notices ??= new Notices();

		return $this->notices;
	}

	/**
	 * The Site Health reports.
	 *
	 * @internal
	 *
	 * @return Site_Health
	 */
	public function site_health(): Site_Health {
		return $this->site_health;
	}

	/**
	 * The data of the WP-CLI status and channels commands.
	 *
	 * @return Status_Report
	 */
	public function status_report(): Status_Report {
		return new Status_Report( $this->settings, $this->channel_store, $this->channels, $this->dispatcher, $this->state, $this->update_checker, $this->mute_store );
	}

	/**
	 * Build the components. Nothing is hooked until register() runs.
	 */
	public function __construct() {
		$this->translations      = new Translations();
		$this->network_context   = new Network_Context();
		$this->state             = new State( $this->network_context );
		$this->config            = new Config();
		$this->channels          = new Channel_Registry();
		$this->channel_store     = new Channel_Store( $this->config, $this->channels, $this->network_context );
		$this->settings          = new Settings( $this->state, $this->channel_store, $this->config, $this->network_context );
		$this->settings_groups   = new Settings_Groups( $this->config, $this->channels, $this->settings, $this->network_context );
		$this->config_report     = new Config_Report( $this->config, $this->settings, $this->channel_store, $this->settings_groups, $this->network_context );
		$this->rejected_channels = new Rejected_Channels( $this->channels, $this->network_context );
		$this->scheduler         = new Scheduler( $this->settings, $this->network_context );
		$this->notifier          = new Notifier( $this->channel_store, $this->state, $this->network_context );
		$this->dispatcher        = new Dispatcher( $this->channels, $this->channel_store, $this->network_context );
		$this->mute_store        = new Mute_Store( $this->network_context );
		$this->update_checker    = new Update_Checker( $this->settings, $this->state, $this->dispatcher, $this->channel_store, $this->mute_store, new Auto_Update_Policy(), new Reminder_Clock(), $this->network_context );
		$this->site_health       = new Site_Health( $this->settings, $this->state, $this->channel_store, $this->config_report, $this->status_report(), $this->settings_groups, $this->network_context );
	}

	/**
	 * Put the components back to what they were after boot, for tests.
	 *
	 * The channel registry goes back to the snapshot taken once after the registration action fired: the action
	 * does not fire again. Settings groups register again on their next use.
	 *
	 * @internal
	 *
	 * @param array<string, mixed> $channels What Channel_Registry::snapshot() returned after boot.
	 *
	 * @return void
	 */
	public function reset_for_tests( array $channels ): void {
		$this->channels->restore( $channels );
		$this->update_checker->forget_last_check();
		$this->config->flush();
		$this->settings_groups->forget();
		Field_Types::forget_warnings();
		Version_Constraint::forget_reported();
	}

	/**
	 * Where the plugin's options are stored.
	 *
	 * @internal
	 *
	 * @return Network_Context
	 */
	public function network_context(): Network_Context {
		return $this->network_context;
	}

	/**
	 * Settings.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Channel instance storage.
	 *
	 * @return Channel_Store
	 */
	public function channel_store(): Channel_Store {
		return $this->channel_store;
	}

	/**
	 * Mute storage.
	 *
	 * @return Mute_Store
	 */
	public function mute_store(): Mute_Store {
		return $this->mute_store;
	}

	/**
	 * Settings groups registered by add-ons.
	 *
	 * @internal
	 *
	 * @return Settings_Groups
	 */
	public function settings_groups(): Settings_Groups {
		return $this->settings_groups;
	}

	/**
	 * Resolver of configuration supplied from outside the database.
	 *
	 * @return Config
	 */
	public function config(): Config {
		return $this->config;
	}

	/**
	 * Run state.
	 *
	 * @return State
	 */
	public function state(): State {
		return $this->state;
	}

	/**
	 * Scheduler.
	 *
	 * @return Scheduler
	 */
	public function scheduler(): Scheduler {
		return $this->scheduler;
	}

	/**
	 * Update checker.
	 *
	 * @return Update_Checker
	 */
	public function update_checker(): Update_Checker {
		return $this->update_checker;
	}

	/**
	 * Notifier.
	 *
	 * @return Notifier
	 */
	public function notifier(): Notifier {
		return $this->notifier;
	}

	/**
	 * Notification channels.
	 *
	 * @return Channel_Registry
	 */
	public function channels(): Channel_Registry {
		return $this->channels;
	}

	/**
	 * Dispatcher.
	 *
	 * @return Dispatcher
	 */
	public function dispatcher(): Dispatcher {
		return $this->dispatcher;
	}

	/**
	 * Settings page, built on first use: front-end requests never need it.
	 *
	 * @return Settings_Page
	 */
	public function settings_page(): Settings_Page {
		$this->settings_page ??= new Settings_Page( $this->settings, $this->state, $this->config_report, $this->rejected_channels, $this->channels_tab(), $this->notices(), $this->check_now(), $this->about_tab(), $this->muted_tab(), $this->network_context, $this->settings_group_form() );

		return $this->settings_page;
	}

	/**
	 * Report of modules refused for needing a newer API.
	 *
	 * @return Rejected_Channels
	 */
	public function rejected_channels(): Rejected_Channels {
		return $this->rejected_channels;
	}

	/**
	 * Update nag, built on first use: front-end requests never need it.
	 *
	 * @return Update_Nag
	 */
	public function update_nag(): Update_Nag {
		$this->update_nag ??= new Update_Nag( $this->settings );

		return $this->update_nag;
	}

	/**
	 * Plugins screen notices, built on first use: front-end requests never need them.
	 *
	 * @return Plugin_Requirements
	 */
	public function plugin_requirements(): Plugin_Requirements {
		$this->plugin_requirements ??= new Plugin_Requirements();

		return $this->plugin_requirements;
	}

	/**
	 * Add the plugin header an add-on declares the API version it needs in.
	 *
	 * It is registered on every request so `get_plugins()` and `get_plugin_data()` return it anywhere.
	 *
	 * @param mixed $headers The extra plugin headers.
	 * @return mixed
	 */
	public function add_plugin_header( $headers ) {
		if ( ! is_array( $headers ) ) {
			return $headers;
		}
		$headers[] = self::API_HEADER;

		return $headers;
	}

	/**
	 * Initialise the plugin when all plugins are loaded.
	 *
	 * The activation and deactivation hooks are registered here, when the file
	 * loads: on the activation request WordPress includes the file after
	 * `plugins_loaded` has already fired, so hooks registered from `boot()` would
	 * never exist in that request.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'plugins_loaded', array( $this, 'boot' ) );
		add_filter( 'extra_plugin_headers', array( $this, 'add_plugin_header' ) ); // Let add-ons declare the API version they need.
		register_activation_hook( SC_WPUN_FILE, array( $this, 'activate' ) );
		register_deactivation_hook( SC_WPUN_FILE, array( $this, 'deactivate' ) );
	}

	/**
	 * Register the plugin's hooks and load its translations, once per request.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// Kept in step for code that read the original class's flag.
		\SC_WP_Updates_Notifier::$did_init = true;

		if ( is_multisite() && ! $this->network_context->is_network() ) {
			$this->boot_dormant();
			return;
		}

		// Check settings are up to date.
		$this->settings->maybe_upgrade();
		// Internationalization: the bundled translations load just in time, with a language pack's strings first.
		$this->translations->register();
		// Add Actions.
		add_action( 'switch_blog', array( $this->config, 'flush' ) ); // Values are resolved per site.
		add_action( 'deleted_plugin', array( $this->mute_store, 'plugin_deleted' ), 10, 2 ); // Deleting a plugin removes its mute.
		add_action( 'deleted_theme', array( $this->mute_store, 'theme_deleted' ), 10, 2 ); // Deleting a theme removes its mute.
		add_action( 'sc_wpun_channel_deleted', array( $this->state, 'forget_channel' ) ); // Deleting an instance deletes its delivery state.
		add_action( 'sc_wpun_notification_sent', array( $this->state, 'record_delivery' ), 10, 3 ); // Remember each instance's latest delivery result.
		add_action( 'sc_wpun_notification_failed', array( $this->state, 'record_delivery' ), 10, 3 );
		add_action( 'sc_wpun_notification_deferred', array( $this->state, 'record_delivery' ), 10, 3 );
		/**
		 * Schedules the update check. Handled by the `Scheduler` class.
		 *
		 * Kept from 1.x. Schedules the check at the saved frequency, unless it is already scheduled at it.
		 * The plugin does this itself on every request (on `init`), so there is rarely a reason to call it.
		 * Pass a frequency to schedule at it instead of the saved one; `manual` stops the checks, as
		 * `sc_wpun_disable_cron` does.
		 *
		 *     do_action( 'sc_wpun_enable_cron' );
		 *     do_action( 'sc_wpun_enable_cron', 'daily' );
		 *
		 * @hook-listened
		 *
		 * @since 1.0.0
		 *
		 * @param string $frequency Optional. A frequency key from `sc_wpun_frequencies`, such as `daily`, or `manual`. Default is the saved frequency.
		 */
		add_action( 'sc_wpun_enable_cron', array( $this->scheduler, 'enable_cron' ) ); // action to enable cron.
		add_action( 'sc_wpun_disable_cron', array( $this->scheduler, 'disable_cron' ) ); // action to disable cron.
		/**
		 * Runs the update check now.
		 *
		 * It works as a scheduled run does: same routing, per-instance dedupe, delivery state and
		 * hooks, so items an instance was already told about are not sent again. The notification
		 * source is `manual` and the schedule is not changed. Use it from a deploy script. From a
		 * system cron, run `wp updates-notifier check` instead: it has a dry run, a force option and an
		 * exit status.
		 *
		 * There is no lock: a run that overlaps another check, scheduled or manual, can send an
		 * update the other is also sending, so it may arrive twice. A channel that must never
		 * deliver twice can keep its own record of what it sent.
		 *
		 *     do_action( 'sc_wpun_run_check' );
		 *
		 * There is no capability check. Before firing it from anything a user can reach, check
		 * `current_user_can()` with the capability from the `sc_wpun_capability` filter.
		 *
		 * @hook-listened
		 *
		 * @since 2.0.0
		 */
		add_action( 'sc_wpun_run_check', array( $this->update_checker, 'run_manual_check' ) );
		$runs_check_here = ! $this->network_context->is_network() || get_current_blog_id() === $this->network_context->main_site_id();
		if ( ! $runs_check_here ) {
			// Only the main site checks in network mode: an event a site kept from before just removes itself.
			add_action( Scheduler::CRON_NAME, array( $this->scheduler, 'clear_leftover_event' ) );
		} else {
			add_action( Scheduler::CRON_NAME, array( $this->update_checker, 'do_update_check' ) ); // action to link cron task to actual task.
		}
		if ( $runs_check_here ) {
			// Network-activated, the network has one check, so only the main site reports on it.
			add_filter( 'site_status_tests', array( $this->config_report, 'add_site_health_test' ) ); // Site Health test while a supplied value cannot be used.
			add_filter( 'site_status_tests', array( $this->rejected_channels, 'add_site_health_test' ) ); // Site Health test while a module is refused for needing a newer API.
			add_filter( 'site_status_tests', array( $this->site_health, 'add_tests' ) ); // Site Health tests of the update check and the channels.
			add_filter( 'debug_information', array( $this->site_health, 'add_debug_info' ) ); // Settings, schedule and channels in the site info, without secrets or addresses.
			add_filter( 'debug_information', array( $this->site_health, 'add_group_debug_info' ), Site_Health::GROUP_PRIORITY ); // The fields of settings groups, after an add-on added its own section.
		}
		add_action( 'init', array( $this->scheduler, 'maybe_schedule' ) ); // Put the check back on the schedule if it is missing.
		$this->network_context->on_option_updated( Settings::OPT_FIELD, array( $this->scheduler, 'settings_updated' ) ); // Reschedule when the frequency changes.

		if ( is_admin() ) {
			$this->register_admin_hooks();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$this->register_cli();
		}

		/**
		 * Fires when the plugin has loaded and its hooks are registered.
		 *
		 * Add-ons can use it as the moment to start talking to the plugin's API.
		 *
		 * @since 2.0.0
		 */
		do_action( 'sc_wpun_loaded' );
	}

	/**
	 * Boot a copy that is activated on single sites of a multisite instead of the network.
	 *
	 * It does nothing but ask for network activation: no check, schedule, settings screen, mutes or WP-CLI
	 * commands, and it touches no options (the site's 2.x ones stay as they are). WP-CLI gets no commands rather
	 * than commands that refuse. `sc_wpun_loaded` still fires, so add-ons that register channels there load as before.
	 * A check event the site kept removes itself when it fires, which costs nothing on other requests.
	 *
	 * @return void
	 */
	private function boot_dormant(): void {
		$this->translations->register();
		add_action( Scheduler::CRON_NAME, array( $this->scheduler, 'clear_leftover_event' ) );
		add_action( 'sc_wpun_disable_cron', array( $this->scheduler, 'disable_cron' ) ); // Deactivating the copy removes the site's event.
		add_filter( 'site_status_tests', array( $this->network_activation_notice(), 'add_site_health_test' ) );
		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this->network_activation_notice(), 'render' ) );
			add_action( 'network_admin_notices', array( $this->network_activation_notice(), 'render' ) );
		}

		/** This action is documented in includes/class-plugin.php */
		do_action( 'sc_wpun_loaded' );
	}

	/**
	 * Register the WP-CLI commands. Only WP-CLI requests need them, so other requests never load their classes.
	 *
	 * @internal
	 *
	 * @return void
	 */
	public function register_cli(): void {
		\WP_CLI::add_command( 'updates-notifier', Updates_Notifier_Command::class );
		\WP_CLI::add_command( 'updates-notifier channels', Channels_Command::class );
	}

	/**
	 * Register the hooks of the admin components.
	 *
	 * Only admin requests (which include `admin-post.php` and `admin-ajax.php`) need the settings page
	 * and the update nag, so front-end requests never load their classes. Read `Channels_Tab::TEST_ACTION`
	 * only here: reading a class constant loads the class.
	 *
	 * @return void
	 */
	public function register_admin_hooks(): void {
		$network = $this->network_context->is_network();

		// Network-activated, the settings are in the network admin: its plugin list gets the link, the sites' lists none.
		add_filter( ( $network ? 'network_admin_plugin_action_links_' : 'plugin_action_links_' ) . plugin_basename( SC_WPUN_FILE ), array( $this->settings_page(), 'plugin_action_links' ), 10, 2 ); // Add settings link to plugin in plugin list.
		add_filter( 'plugin_row_meta', array( $this->settings_page(), 'plugin_row_meta' ), 10, 2 ); // Link the documentation from the plugin's row.
		add_action( 'after_plugin_row', array( $this->plugin_requirements(), 'render_row' ), 10, 2 ); // Notice below an add-on that needs another API version.
		add_action( $network ? 'network_admin_menu' : 'admin_menu', array( $this->settings_page(), 'admin_settings_menu' ) ); // Add menu to options.
		add_action( 'admin_init', array( $this->settings_page(), 'admin_settings_init' ) ); // Add admin init functions.
		add_action( 'admin_init', array( $this->update_nag(), 'remove_update_nag_for_nonadmins' ) ); // See if we remove update nag for non admins.
		add_filter( 'option_page_capability_' . Settings::OPT_FIELD, array( Settings_Page::class, 'capability' ) ); // options.php accepts saves with the same capability.
		add_action( 'admin_post_' . Channels_Tab::TEST_ACTION, array( $this->channels_tab(), 'handle_test_send' ) ); // Send a test message through a channel.
		add_action( 'admin_post_' . Channels_Tab::TOGGLE_ACTION, array( $this->channels_tab(), 'handle_toggle' ) ); // Switch a channel on or off.
		add_action( 'admin_post_' . Channels_Tab::DUPLICATE_ACTION, array( $this->channels_tab(), 'handle_duplicate' ) ); // Duplicate a channel.
		add_action( 'admin_post_' . Channels_Tab::DELETE_ACTION, array( $this->channels_tab(), 'handle_delete' ) ); // Delete a channel.
		add_action( 'admin_post_' . Check_Now::ACTION, array( $this->check_now(), 'handle' ) ); // Run the update check on demand.
		add_action( 'admin_post_' . Channel_Form::SAVE_ACTION, array( $this->channel_form(), 'handle_save' ) ); // Add or edit a channel.
		add_action( 'admin_post_' . Settings_Page::SAVE_ACTION, array( $this->settings_page(), 'handle_save' ) ); // Save the settings of a tab: the plugin's own and the add-ons' groups, in one request.
		add_action( 'load-plugins.php', array( $this->plugins_screen_mutes(), 'load' ) ); // Mute links and bulk actions, on the Plugins screen only.
		add_action( 'admin_post_' . Plugins_Screen_Mutes::MUTE_ACTION, array( $this->plugins_screen_mutes(), 'handle_mute' ) ); // Mute a plugin for good.
		add_action( 'admin_post_' . Plugins_Screen_Mutes::UNMUTE_ACTION, array( $this->plugins_screen_mutes(), 'handle_unmute' ) ); // Unmute a plugin.
		add_action( 'admin_post_' . Plugins_Screen_Mutes::SKIP_ACTION, array( $this->plugins_screen_mutes(), 'handle_skip' ) ); // Skip the waiting version of a plugin.
		add_action( 'admin_post_' . Plugins_Screen_Mutes::SNOOZE_ACTION, array( $this->plugins_screen_mutes(), 'handle_snooze' ) ); // Snooze a plugin for a while.
		add_action( 'admin_post_' . Muted_Tab::ADD_ACTION, array( $this->muted_tab(), 'handle_add' ) ); // Mute a plugin or theme from the Muted tab.
		add_action( 'admin_post_' . Muted_Tab::REMOVE_ACTION, array( $this->muted_tab(), 'handle_remove' ) ); // Unmute from the Muted tab.
	}

	/**
	 * Function that deals with activation of this plugin
	 *
	 * On a multisite only a network activation sets anything up: a copy activated on a single site is
	 * dormant, so it neither creates options nor schedules a check.
	 *
	 * @param bool $network_wide Whether the plugin is being activated for the whole network.
	 *
	 * @return void
	 */
	public function activate( $network_wide = false ): void {
		if ( $network_wide ) {
			// WordPress records a network activation after this hook runs, so say it here.
			$this->network_context->assume_network_activated();
		}

		try {
			if ( ! is_multisite() || $this->network_context->is_network() ) {
				// `plugins_loaded` has not run on the activation request, so a new install has no settings yet.
				// On a network the upgrade also copies the main site's options on the first activation.
				$this->settings->maybe_upgrade();
				$this->scheduler->enable_cron();
			}
		} finally {
			$this->network_context->assume_network_activated( false );
		}
	}

	/**
	 * Function that deals with de-activation of this plugin
	 *
	 * @param bool $network_wide Whether the plugin is being deactivated for the whole network.
	 *
	 * @return void
	 */
	public function deactivate( $network_wide = false ): void {
		// A copy on a single site going while the plugin stays network-activated must leave the network's check alone.
		if ( ! $network_wide && $this->network_context->is_network() ) {
			return;
		}

		/**
		 * Fires when the plugin is deactivated, to turn the scheduled check off.
		 *
		 * @since 1.0.0
		 */
		do_action( 'sc_wpun_disable_cron' ); // Disable cron.
	}
}
