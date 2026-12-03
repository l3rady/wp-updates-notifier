#!/bin/sh
# Computes the rolling `next` pre-release version (<next-version>-dev.<timestamp>)
# and optionally stamps it into wp-updates-notifier.php (both the Version header
# and SC_WPUN_VERSION) for a build on the runner. Never committed to main.
#
#   sh bin/next-version.sh [--stamp] [TARGET_VERSION]
#
# TARGET_VERSION is the next X.Y.Z version from the open Release PR. When it is
# omitted or empty (no Release PR is open yet), the patch number of the current
# version in wp-updates-notifier.php is incremented so PHP's version_compare()
# still sorts the build above the last stable release and below the next one.
#
# The timestamp comes from SOURCE_DATE_EPOCH (default: the HEAD commit time) in
# UTC as YYYYMMDDHHMMSS.
set -eu

fail() { echo "next-version: $*" >&2; exit 1; }

stamp=false
if [ "${1:-}" = "--stamp" ]; then
	stamp=true
	shift
fi

if [ "$#" -gt 1 ]; then
	fail "usage: next-version.sh [--stamp] [TARGET_VERSION]"
fi

root="$(cd "$(dirname "$0")/.." && pwd)"
main="$root/wp-updates-notifier.php"
[ -f "$main" ] || fail "$main not found"

target="${1:-}"
if [ -n "$target" ]; then
	printf '%s\n' "$target" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+$' \
		|| fail "invalid target version '$target' (expected X.Y.Z)"
	base="$target"
else
	current="$(sed -n 's/^ \* Version: //p' "$main" | head -n 1)"
	printf '%s\n' "$current" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+$' \
		|| fail "current plugin Version '$current' is not X.Y.Z"
	major="${current%%.*}"
	rest="${current#*.}"
	minor="${rest%%.*}"
	patch="${rest#*.}"
	base="$major.$minor.$((patch + 1))"
fi

epoch="${SOURCE_DATE_EPOCH:-$(git -C "$root" log -1 --format=%ct)}"
printf '%s\n' "$epoch" | grep -Eq '^[0-9]+$' || fail "invalid SOURCE_DATE_EPOCH '$epoch'"
ts="$(TZ=UTC date -u -d "@$epoch" +%Y%m%d%H%M%S)"
version="$base-dev.$ts"

if [ "$stamp" = true ]; then
	tmp="$(mktemp "$main.XXXXXX")"
	trap 'rm -f "$tmp"' EXIT
	awk -v v="$version" '
		/^ \* Version: / {
			print " * Version: " v
			h++
			next
		}
		/^defined\( '\''SC_WPUN_VERSION'\'' \) \|\| define\( '\''SC_WPUN_VERSION'\'', / {
			print "defined( '\''SC_WPUN_VERSION'\'' ) || define( '\''SC_WPUN_VERSION'\'', '\''" v "'\'' );"
			c++
			next
		}
		{ print }
		END {
			if (h != 1 || c != 1) {
				exit 1
			}
		}
	' "$main" > "$tmp" || fail "could not stamp Version and SC_WPUN_VERSION in $main"
	mv "$tmp" "$main"
fi

printf '%s\n' "$version"
