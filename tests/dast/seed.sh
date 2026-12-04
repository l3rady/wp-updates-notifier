#!/bin/sh
#
# Seeds the DAST site (`make dast`) after docker/site-setup.sh (SITE_MODE=dast) has installed it: a channel of each
# built-in type (email, webhook, Slack), so the list, edit and delete screens have something to show and each module's
# form is fuzzed, one of the field showcase's channel, so every field type is rendered and fuzzed, and two mutes, so
# the Muted tab lists them with their remove buttons. Runs in the wp-cli container, in /var/www/html.
#
# On the network of `make dast-ms` the plugin keeps its data in site options (Network_Context), so they go there.

set -eu

# save_option <name> <json>
save_option() {
	if wp core is-installed --network 2>/dev/null; then
		wp site option update "$1" "$2" --format=json --quiet
	else
		wp option update "$1" "$2" --format=json --autoload=no --quiet
	fi
}

# Hello Dolly shows a random lyric on every admin page. Answers that differ on each request make ZAP's boolean SQL
# injection check report a false positive, so it stays off here (docker/site-setup.sh activates it for the local site).
! wp plugin is-active hello || wp plugin deactivate hello --quiet
# Akismet, active on the site docker/site-setup.sh makes, puts its activation banner and settings link on the Plugins
# screen, which the scan visits: forms and pages that are Akismet's, not the plugin's. Inactive, it is still an
# outdated plugin with an update row.
! wp plugin is-active akismet || wp plugin deactivate akismet --quiet

save_option sc_wpun_channels '{
	"dast_email": {
		"type": "email",
		"label": "DAST email",
		"enabled": true,
		"settings": { "to": "dast@example.com" },
		"routing": []
	},
	"dast_webhook": {
		"type": "webhook",
		"label": "DAST webhook",
		"enabled": false,
		"settings": {
			"url": "https://hooks.example.com/in/dast-token",
			"signing_secret": "whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw",
			"headers": "X-Api-Key: dast-key"
		},
		"routing": []
	},
	"dast_slack": {
		"type": "slack",
		"label": "DAST Slack",
		"enabled": false,
		"settings": { "webhook_url": "https://hooks.slack.com/services/T000/B000/XXXX" },
		"routing": []
	},
	"dast_showcase": {
		"type": "field_showcase",
		"label": "DAST field showcase",
		"enabled": false,
		"settings": {},
		"routing": []
	}
}'
echo 'DAST site seeded: channels dast_email, dast_webhook, dast_slack and dast_showcase'

# Two mutes, so the Muted tab shows its table: Hello Dolly for good, and the field showcase until a version.
save_option sc_wpun_muted '{
	"plugin": {
		"hello.php": { "until": null, "time": 1761700000, "user": 1 },
		"wpun-field-showcase/wpun-field-showcase.php": { "until": "9.9.9", "time": 1761700000, "user": 1 }
	}
}'
echo 'DAST site seeded: mutes for hello.php and the field showcase'
