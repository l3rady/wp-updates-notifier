#!/bin/sh
# Checks whether a push changed any plugin runtime file (the files that ship in
# the plugin zip besides the generated readme.txt). Used by the rolling `next`
# pre-release job in .github/workflows/release-please.yml.
#
#   sh bin/runtime-changes.sh BASE HEAD   paths changed between BASE and HEAD
#   sh bin/runtime-changes.sh -           paths on stdin, one per line
#
# Prints the matching runtime paths to stdout and exits 0 when at least one
# matches, exits 1 when none match, and exits 2 on bad arguments or git errors.
set -eu

fail() { echo "runtime-changes: $*" >&2; exit 2; }

root="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

if [ "$#" -eq 1 ] && [ "$1" = "-" ]; then
	cat > "$work/files"
elif [ "$#" -eq 2 ]; then
	base="$1"
	head="$2"
	[ -n "$head" ] || fail "HEAD is required"
	# Initial push or empty base: treat as changed so the build runs.
	case "$base" in
		''|0000000000000000000000000000000000000000)
			echo "wp-updates-notifier.php"
			exit 0
			;;
	esac
	git -C "$root" -c core.quotePath=false diff --name-only --no-renames "$base" "$head" > "$work/files" \
		|| fail "git diff failed for $base..$head"
else
	fail "usage: runtime-changes.sh BASE HEAD | runtime-changes.sh -"
fi

found=0
while IFS= read -r path; do
	[ -n "$path" ] || continue
	case "$path" in
		wp-updates-notifier.php|uninstall.php|LICENSE|includes/*|modules/*|assets/*|languages/*)
			printf '%s\n' "$path"
			found=1
			;;
	esac
done < "$work/files"

[ "$found" -eq 1 ]
