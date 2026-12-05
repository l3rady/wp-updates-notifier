<?php
/**
 * Plugin Name: WPUN DAST plugins guard
 * Description: Keeps the scan of `make dast` from changing which plugins are active. Must-use plugin of the DAST site only.
 *
 * The scan visits the Plugins screen for the plugin's mute, unmute and skip links, and so it also submits core's bulk
 * action form there and fuzzes it. Core's own actions (activate, deactivate, delete, update, auto-updates) would turn
 * plugins on and off in the middle of the scan, this plugin among them, and the rest of the scan would then attack a
 * screen that is gone. This refuses every action on the Plugins screen except the plugin's own (`sc_wpun_*`), with a
 * 403, before core runs it. Mounted by tests/dast/compose.yml; never part of the plugin.
 *
 * @package WPUpdatesNotifier
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'load-plugins.php',
	static function () {
		foreach ( array( 'action', 'action2' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A test guard that only refuses; it reads nothing else.
			$value = isset( $_REQUEST[ $key ] ) && is_string( $_REQUEST[ $key ] ) ? sanitize_key( wp_unslash( $_REQUEST[ $key ] ) ) : '';
			if ( '' !== $value && '-1' !== $value && 0 !== strpos( $value, 'sc_wpun_' ) ) {
				wp_die( 'The DAST site does not change plugins.', '', array( 'response' => 403 ) );
			}
		}
	},
	0
);
