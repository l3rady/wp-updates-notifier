#!/bin/sh
#
# Seeds the multisite of the second `make screenshots` pass after docker/site-setup.sh (SITE_KIND=network, SITE_MODE=e2e)
# has installed it: the same made-up plugins as seed.sh, a sub-site, and one email channel. On a network the plugin
# keeps its options as network options under the same names (includes/class-network-context.php), so they are written
# with `wp network meta`, not `wp option`. Everything here is fake.
# Runs in the wp-cli container, in /var/www/html. Nothing is checked here: run.sh runs the update check afterwards.

set -eu

wp network meta update 1 site_name 'Example Network' --quiet
wp site list --field=path | grep -qx /alpha/ || wp site create --slug=alpha --title='Alpha' --email=a@example.com --quiet

# The field showcase is a developer tool, not something to show.
wp plugin deactivate wpun-field-showcase --network --quiet

# make_plugin <slug> <name> <version> <active|inactive>: a plugin that does nothing, named in fake-updates.php.
make_plugin() {
	mkdir -p "wp-content/plugins/$1"
	printf '<?php\n/**\n * Plugin Name: %s\n * Version: %s\n * Author: Example Author\n */\n' "$2" "$3" >"wp-content/plugins/$1/$1.php"
	if [ "$4" = active ]; then
		wp plugin is-active "$1" || wp plugin activate "$1" --quiet
	fi
}
make_plugin example-contact-forms 'Example Contact Forms' 3.4.1 active
make_plugin example-gallery 'Example Gallery' 2.1.0 active
make_plugin example-backup 'Example Backup' 1.8.3 inactive

wp network meta update 1 sc_wpun_channels '{
	"office": {
		"type": "email",
		"label": "Office email",
		"enabled": true,
		"settings": { "to": "office@example.com", "format": "html", "subject_prefix": "[Example Network]" },
		"routing": { "remind": "daily" }
	}
}' --format=json --quiet
wp eval 'wp_remote_request( "http://mailpit:8025/api/v1/messages", array( "method" => "DELETE" ) );'
echo 'Screenshots network seeded: channel office'
