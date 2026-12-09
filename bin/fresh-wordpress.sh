#!/bin/sh
# Sourced by bin/test-dist.sh and bin/plugin-check.sh: a fresh WordPress in a
# temporary directory, on the database from docker-compose, driven by WP-CLI.
#
#   . "$(dirname "$0")/fresh-wordpress.sh"
#   fresh_wordpress            # sets $path; then use the wp function
#   fresh_wordpress network    # the same, as a subdirectory multisite
#
# Calling it again makes a second install (its own $path and database) and the wp function then drives that one;
# all of them are removed on exit.
#
# The database is wordpress_dist_<run token>: WPUN_RUN_TOKEN from the Makefile (checkout token and suite letter) and a
# random part, cleaned by docker/wp-tests-prefix.php, so two runs never share it (decision 0032). The caller sets $root
# (the repository). The database and $path are removed when the script exits, whatever the result.

# PHP notices go to stderr: they stay in the log, but out of the values read
# from WP-CLI (its own dependencies raise deprecations on the newest PHP).
wp() { php -d display_errors=stderr /usr/local/bin/wp --path="$path" --quiet "$@"; }

fresh_paths=""
fresh_dbs=""

fresh_wordpress_cleanup() {
	for dir in $fresh_paths; do
		rm -rf "$dir"
	done
	for name in $fresh_dbs; do
		php -r '$db = new mysqli( getenv( "WP_DB_HOST" ) ?: "db", "root", "root" ); $db->query( "DROP DATABASE IF EXISTS `" . $argv[1] . "`" );' "$name" 2>/dev/null || true
	done
}

fresh_wordpress() {
	path="$(mktemp -d)"
	fresh_paths="$fresh_paths $path"
	run="${WPUN_RUN_TOKEN:-x}_$(od -An -N3 -tx1 /dev/urandom | tr -d ' \n')"
	dbname="wordpress_dist_$(php -r 'require $argv[1]; echo wpun_tests_clean( $argv[2] );' "$root/docker/wp-tests-prefix.php" "$run")"
	fresh_dbs="$fresh_dbs $dbname"
	trap fresh_wordpress_cleanup EXIT
	trap 'exit 130' INT
	trap 'exit 143' TERM
	echo "WordPress ${WP_VERSION:-7.2.0} on PHP $(php -r 'echo PHP_VERSION;')"

	wp core download --version="${WP_VERSION:-7.2.0}" --skip-content
	wp config create --dbname="$dbname" --dbuser=root --dbpass=root --dbhost="${WP_DB_HOST:-db}" --skip-check

	# A database of its own for this run, without needing the mysql client.
	php -r '$db = new mysqli( getenv( "WP_DB_HOST" ) ?: "db", "root", "root" ); $db->query( "CREATE DATABASE `" . $argv[1] . "`" ) || exit( 1 );' "$dbname"

	if [ "${1:-}" = network ]; then
		wp core multisite-install --url=http://localhost --title=dist --admin_user=admin --admin_password=admin --admin_email=admin@example.org --skip-email
	else
		wp core install --url=http://localhost --title=dist --admin_user=admin --admin_password=admin --admin_email=admin@example.org --skip-email
	fi
}
