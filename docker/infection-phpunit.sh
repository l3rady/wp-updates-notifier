#!/bin/sh
# WordPress's PHPUnit for Infection (infection.json5, phpUnit.customPath). Infection stops the initial test run as soon
# as the test process writes to stderr, and the suite writes "sh: 1: gs: not found" there (WordPress looks for
# Ghostscript, which the image does not have). That line is dropped; any other stderr output and the exit code stay.
#
# A mutant can make the code loop for ever. Infection gives each mutant min(5 + 5 x the time of its tests, timeout in
# infection.json5) seconds, often about ten, then kills this script with SIGKILL. That reaches this shell only: PHPUnit
# went on running, with the test's database transaction open, while Infection started the next mutant with the same
# worker number (TEST_TOKEN), so on the same tables. A renderer run had up to nine PHPUnit processes on one worker's
# tables at once, and mutants that a test kills were reported as escaped. So:
#
# - PHPUnit runs under timeout(1), which puts it in a process group of its own. The group's id is kept in a file for
#   the worker, and the next process of that worker kills the group before it starts, so one PHPUnit process at most
#   works on a worker's tables.
# - timeout(1) also stops PHPUnit after WPUN_MUTANT_TIMEOUT seconds (115, a little below Infection's own limit), so
#   the last process of a worker cannot run for ever either.
#
# The initial test run, the whole suite, has no worker number and no limit: Infection sets none for it either.
set -u

case " $* " in
*phpunitConfiguration.initial.infection.xml*) limit='' ;;
*) limit="${WPUN_MUTANT_TIMEOUT:-115}" ;;
esac

token="${TEST_TOKEN:-}"
group_file=''
if [ -n "$limit" ] && [ -n "$token" ]; then
	group_file="/tmp/wpun-mutant-${WPUN_RUN_TOKEN:-x}-${token}.pgid"
	if [ -f "$group_file" ]; then
		pgid="$(cat "$group_file")"
		# Only while that process is still the timeout(1) of this worker: a pid can be used again.
		if [ -n "$pgid" ] && [ -r "/proc/$pgid/environ" ] \
			&& tr '\0' '\n' < "/proc/$pgid/environ" | grep -qx "TEST_TOKEN=$token" \
			&& tr '\0' ' ' < "/proc/$pgid/cmdline" | grep -q '^timeout '; then
			# Kill each live process of the group (dash's kill cannot name a group), until none is left, so its database
			# connection is closed (a zombie holds none). /proc/<pid>/stat is "pid (name) state ppid pgrp ...".
			tries=0
			while [ "$tries" -lt 50 ]; do
				pids="$(for stat in /proc/[0-9]*/stat; do
					cat "$stat" 2> /dev/null
					echo
				done | sed -n 's/^\([0-9]*\) (.*) \([A-Za-z]\) [0-9-]* \([0-9-]*\) .*/\1 \2 \3/p' | awk -v g="$pgid" '$3 == g && $2 != "Z" { print $1 }')"
				[ -n "$pids" ] || break
				# shellcheck disable=SC2086 # One pid per word.
				kill -KILL $pids 2> /dev/null
				sleep 0.1
				tries=$((tries + 1))
			done
		fi
		rm -f "$group_file"
	fi
fi

status="$(mktemp)"
exec 3>&1
{
	if [ -n "$limit" ]; then
		timeout --kill-after=5 "$limit" php /opt/wordpress-develop/vendor/bin/phpunit "$@" &
		pid=$!
		[ -z "$group_file" ] || echo "$pid" > "$group_file"
		wait "$pid"
		code=$?
		[ -z "$group_file" ] || rm -f "$group_file"
		echo "$code" > "$status"
	else
		php /opt/wordpress-develop/vendor/bin/phpunit "$@"
		echo "$?" > "$status"
	fi
} 2>&1 1>&3 3>&- | grep -v '^sh: 1: gs: not found$' >&2
code="$(cat "$status")"
rm -f "$status"
exit "$code"
