#!/bin/sh
# WordPress's PHPUnit for Infection (infection.json5, phpUnit.customPath). Infection stops the initial test run as soon
# as the test process writes to stderr, and the suite writes "sh: 1: gs: not found" there (WordPress looks for
# Ghostscript, which the image does not have). That line is dropped; any other stderr output and the exit code stay.
#
# A mutant can make the code loop for ever. Infection then gives up on the test process after its timeout, but it only
# stops this script: PHPUnit went on running, with the test's database transaction open, so every later process of
# the same worker waited for ever on its tables, and each of their mutants timed out in turn. So PHPUnit runs under
# timeout(1) here, a little shorter than the timeout in infection.json5 (WPUN_MUTANT_TIMEOUT, in seconds), and is
# killed with its transaction. The initial test run, the whole suite, has no limit: Infection sets none for it either.
set -u

case " $* " in
*phpunitConfiguration.initial.infection.xml*) limit='' ;;
*) limit="${WPUN_MUTANT_TIMEOUT:-115}" ;;
esac

status="$(mktemp)"
exec 3>&1
{
	if [ -n "$limit" ]; then
		timeout --kill-after=5 "$limit" php /opt/wordpress-develop/vendor/bin/phpunit "$@"
	else
		php /opt/wordpress-develop/vendor/bin/phpunit "$@"
	fi
	echo "$?" > "$status"
} 2>&1 1>&3 3>&- | grep -v '^sh: 1: gs: not found$' >&2
code="$(cat "$status")"
rm -f "$status"
exit "$code"
