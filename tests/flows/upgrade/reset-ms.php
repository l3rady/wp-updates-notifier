<?php
/**
 * `make e2e-upgrade-ms`: puts the network back to a fresh, configured 2.0.0 before each test. Run with
 * `wp --skip-plugins eval-file reset-ms.php`, so no plugin code is loaded while its files are replaced.
 *
 * Restores the pristine copy of the real 2.0.0 that setup.sh installed from WordPress.org (not active) and forgets
 * everything an earlier test left, on the main site and on the network (options, cron, update leftovers). Then it stores,
 * on the main site, what a 2.0.0 site has: settings (settings version 13.0) and two email channels with ids of their own.
 * 2.0.0 stores these per site even when it is network-activated. The test activates 2.0.0 (on the network or on the main
 * site), lets it run one real check, and updates it. The stage mu-plugin offers the package as the 3.0.0 update of
 * 2.0.0's main file, uses the fake pending updates and stops the requests to WordPress.org.
 *
 * @package wp-updates-notifier
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound, WordPress.WP.GlobalVariablesOverride
if ( ! defined( 'WP_CLI' ) ) {
	exit( 1 );
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
global $wpdb;

$wpun_plugins = WP_PLUGIN_DIR . '/wp-updates-notifier';
foreach ( array( $wpun_plugins, WP_CONTENT_DIR . '/upgrade', WP_CONTENT_DIR . '/upgrade-temp-backup' ) as $wpun_path ) {
	exec( 'rm -rf ' . escapeshellarg( $wpun_path ) );
}
exec( 'cp -a ' . escapeshellarg( WP_CONTENT_DIR . '/wpun-2.0.0' ) . ' ' . escapeshellarg( $wpun_plugins ), $wpun_out, $wpun_code );
if ( 0 !== $wpun_code ) {
	WP_CLI::error( 'Could not restore 2.0.0.' );
}
if ( file_exists( WP_CONTENT_DIR . '/debug.log' ) ) {
	unlink( WP_CONTENT_DIR . '/debug.log' );
}

// Everything the plugin (either version) and the updater store, on the network and on the main site.
$wpun_names = array( 'sc_wpun_settings', 'sc_wpun_settings_ver', 'sc_wpun_channels', 'sc_wpun_state', 'sc_wpun_muted', 'auto_update_plugins', 'recently_activated', 'wpun_upgrade_stage', 'cron' );
foreach ( $wpun_names as $wpun_name ) {
	delete_option( $wpun_name );
	delete_site_option( $wpun_name );
}
update_option( 'active_plugins', array( 'example-contact-forms/example-contact-forms.php', 'example-gallery/example-gallery.php' ) );
update_site_option( 'active_sitewide_plugins', array() );
delete_site_transient( 'update_plugins' );
// WordPress's own core offer, fetched while the site was set up: only the fake core update of the stage mu-plugin counts.
delete_site_transient( 'update_core' );
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'sc\\_wpun\\_%'" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%sc\\_wpun%'" );

// What 2.0.0 stores, on the main site: its settings and two email channels (ids that a rename of anything must not change).
update_option(
	'sc_wpun_settings',
	array(
		'frequency'      => 'daily',
		'notify_core'    => 'all',
		'notify_plugins' => 'all',
		'notify_themes'  => 'all',
		'hide_updates'   => true,
	)
);
update_option( 'sc_wpun_settings_ver', '13.0' );
update_option(
	'sc_wpun_channels',
	array(
		'office_team' => array(
			'type'     => 'email',
			'label'    => 'Office team',
			'enabled'  => true,
			'settings' => array( 'to' => 'office@example.com' ),
			'routing'  => array(),
		),
		'ops_oncall'  => array(
			'type'     => 'email',
			'label'    => 'On call',
			'enabled'  => true,
			'settings' => array( 'to' => 'oncall@example.com' ),
			'routing'  => array(),
		),
	),
	false
);
update_option(
	'wpun_upgrade_stage',
	array(
		'fake'    => true,
		'version' => '3.0.0',
		'package' => home_url( '/wp-content/uploads/wpun-upgrade/wp-updates-notifier.zip' ),
	)
);
echo 'reset';
