#!/bin/sh
#
# `make a11y`: build an isolated copy of the site, run the Playwright checks (axe and keyboard) against the settings
# screen and throw it away.
#
# Runs as its own compose project (wpun-e2e plus the checkout token, so each worktree has its own) with no published
# ports and no shared volumes or container names, so a running `make up` site is never touched. The project is removed,
# volumes included, when the script ends, whatever the outcome. Reports go to tests/e2e/reports/ (html/index.html, and
# the violations on the terminal).
#
# A11Y_MULTISITE=1 (`make a11y-ms`) checks the network settings screen instead, on a multisite with the plugin
# network-activated (tests/e2e/compose.multisite.yml), as the project wpun-e2e-ms.
#
# One run of the tests/e2e group per checkout (tests/lib/suite.sh): a second one fails at once.
#
# Run from the repository root, by the Makefile. E2E_KEEP=1 leaves the site up afterwards, to look at it (the script
# prints the `docker compose down -v` command that removes it). COMPOSE_EXTRA adds compose options (tests only).

set -eu

# shellcheck source=tests/lib/suite.sh
. tests/lib/suite.sh

PROJECT=wpun-e2e
LABEL='make a11y'
FILES='-f tests/e2e/compose.yml'
if [ -n "${A11Y_MULTISITE:-}" ]; then
	PROJECT=wpun-e2e-ms
	LABEL='make a11y-ms'
	FILES="$FILES -f tests/e2e/compose.multisite.yml"
fi

compose() {
	# FILES and COMPOSE_EXTRA are lists of options, so they must be split.
	# shellcheck disable=SC2086
	docker compose --progress quiet -p "$SUITE_PROJECT" $FILES ${COMPOSE_EXTRA:-} "$@"
}

teardown() {
	compose down --volumes --remove-orphans >/dev/null 2>&1 || true
}
SUITE_FILES="$FILES"
suite_start e2e "$LABEL" "$PROJECT" "${E2E_KEEP:-}"

# The host user owns the reports: the container runs as that user, and a directory made by Docker would be root's.
rm -rf tests/e2e/reports
mkdir -p tests/e2e/reports

# Start from nothing, in case an earlier run was killed.
teardown

# --wait: WP-CLI must not start before the WordPress container has copied core into the shared volume and is healthy.
compose up -d --wait --build db wordpress
compose run --rm -T --entrypoint sh wp-cli /usr/local/bin/wpun-site-setup
compose run --rm -T --entrypoint sh wp-cli /usr/local/bin/wpun-e2e-seed

status=0
compose run --rm -T playwright || status=$?

case "$status" in
0) echo 'A11Y: every axe and keyboard check passed.' ;;
*) echo "A11Y: failed (Playwright exit status $status). The violations are listed above; the report is tests/e2e/reports/html/index.html." >&2 ;;
esac
exit "$status"
