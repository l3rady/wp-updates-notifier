#!/bin/sh
#
# `make dast`: build an isolated copy of the site, scan it with OWASP ZAP and throw it away.
#
# Runs as its own compose project (wpun-dast plus the checkout token, so each worktree has its own) with no published
# ports and no shared volumes or container names, so a running `make up` site is never touched. The project is removed,
# volumes included, when the script ends, whatever the outcome. Reports go to security-reports/ (zap-report.html,
# zap.sarif, and zap-report-full.json with each alert's request and response).
#
# DAST_MULTISITE=1 (`make dast-ms`) scans the network admin of a multisite with the plugin network-activated instead
# (tests/dast/compose.multisite.yml), as the project wpun-dast-ms.
#
# One run per checkout (tests/lib/suite.sh), make dast and make dast-ms together: a second one fails at once.
#
# Run from the repository root, by the Makefile. DAST_KEEP=1 leaves the site up afterwards (the script prints the
# `docker compose down -v` command that removes it). COMPOSE_EXTRA adds compose options (tests only).

set -eu

# shellcheck source=tests/lib/suite.sh
. tests/lib/suite.sh

PROJECT=wpun-dast
LABEL='make dast'
FILES='-f tests/dast/compose.yml'
if [ -n "${DAST_MULTISITE:-}" ]; then
	PROJECT=wpun-dast-ms
	LABEL='make dast-ms'
	FILES="$FILES -f tests/dast/compose.multisite.yml"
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
suite_start dast "$LABEL" "$PROJECT" "${DAST_KEEP:-}"

mkdir -p security-reports
rm -f security-reports/zap-report.html security-reports/zap.sarif.json security-reports/zap-report-full.json

# Start from nothing, in case an earlier run was killed.
teardown

# --wait: WP-CLI must not start before the WordPress container has copied core into the shared volume and is healthy.
compose up -d --wait --build db wordpress
compose run --rm -T --entrypoint sh wp-cli /usr/local/bin/wpun-site-setup
compose run --rm -T --entrypoint sh wp-cli /usr/local/bin/wpun-dast-seed

status=0
# WordPress's nonce field is named _wpnonce, which is not among ZAP's default anti-CSRF token names (it would report
# every form as unprotected). Token 15 is the first free slot after the 15 defaults.
compose run --rm -T zap zap.sh -cmd -silent \
	-config 'anticsrf.tokens.token(15).name=_wpnonce' -config 'anticsrf.tokens.token(15).enabled=true' \
	-autorun /zap/wrk/zap-plan.yaml || status=$?

case "$status" in
0) echo 'DAST: no Medium or High alerts, every test passed.' ;;
*) echo "DAST: failed (ZAP exit status $status). See security-reports/zap-report.html." >&2 ;;
esac
exit "$status"
