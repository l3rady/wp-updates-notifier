#!/bin/sh
# Installs the zip built by `make dist` into a fresh WordPress with WP-CLI and
# checks it activates, schedules its check and uninstalls cleanly: on a single
# site, then network-activated on a subdirectory multisite. Runs in the `dist`
# container (database from docker-compose). Run with `make test-dist`.
set -eu

fail() { echo "FAIL: $*" >&2; exit 1; }

root="$(cd "$(dirname "$0")/.." && pwd)"
slug="wp-updates-notifier"
version="$(sed -n 's/^ \* Version: //p' "$root/wp-updates-notifier.php" | head -n 1)"
zip="$root/build/$slug-$version.zip"

[ -f "$zip" ] || fail "$zip not found; run make dist first"

. "$root/bin/fresh-wordpress.sh"
fresh_wordpress

wp plugin install "$zip" --activate
wp plugin is-active "$slug" || fail "the plugin is not active"
echo "ok: installed and activated from the zip"

installed="$(wp plugin get "$slug" --field=version)"
[ "$installed" = "$version" ] || fail "installed version is not $version: got '$installed'"
wp cron event list --fields=hook --format=csv | grep -qx sc_wpun_update_check || fail "activation did not schedule the update check"
echo "ok: version $version, update check scheduled"

wp plugin deactivate "$slug"
wp cron event list --fields=hook --format=csv | grep -qx sc_wpun_update_check && fail "deactivation left the update check scheduled"
wp plugin uninstall "$slug"
[ -z "$(wp option list --search='sc_wpun_*' --field=option_name)" ] || fail "uninstall left options behind"
echo "ok: deactivated and uninstalled cleanly"

echo "== multisite =="
fresh_wordpress network

# The rows the plugin left, in the network options and in the options of every site. The options of settings groups
# (sc_wpun_settings_<group>) are kept on purpose (decision 0031); sc_wpun_settings_ver is the plugin's own and is not.
leftovers() {
	wp eval '
		global $wpdb;
		$like = $wpdb->esc_like( "sc_wpun_" ) . "%";
		$rows = array();
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $like ) ) as $name ) {
			$rows[] = "network option " . $name;
		}
		foreach ( get_sites( array( "fields" => "ids", "number" => 0 ) ) as $id ) {
			switch_to_blog( $id );
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ) as $name ) {
				if ( 0 === strpos( $name, "sc_wpun_settings_" ) && "sc_wpun_settings_ver" !== $name ) {
					continue;
				}
				$rows[] = "option " . $name . " on site " . $id;
			}
			restore_current_blog();
		}
		echo implode( "\n", $rows );
	'
}

wp site create --slug=second --quiet
wp plugin install "$zip" --activate-network
wp plugin is-active "$slug" --network || fail "the plugin is not network-active"
wp cron event list --fields=hook --format=csv | grep -qx sc_wpun_update_check || fail "network activation did not schedule the update check on the main site"
echo "ok: network-activated from the zip, update check scheduled on the main site"

wp site option update sc_wpun_settings '{"probe":1}' --format=json
[ -n "$(wp eval 'echo get_site_option( "sc_wpun_settings" ) ? "yes" : "";')" ] || fail "the network options were not written"
wp option update sc_wpun_state x
wp --url=http://localhost/second option update sc_wpun_data_probe x
[ -n "$(leftovers)" ] || fail "the check cannot see the rows it wrote"

wp plugin deactivate "$slug" --network
wp cron event list --fields=hook --format=csv | grep -qx sc_wpun_update_check && fail "network deactivation left the update check scheduled"
wp plugin uninstall "$slug"
left="$(leftovers)"
[ -z "$left" ] || fail "uninstall on the network left behind: $(echo "$left" | tr '\n' ',')"
echo "ok: network-deactivated and uninstalled cleanly"

echo "OK"
