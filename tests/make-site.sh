#!/usr/bin/env bash
# Usage: tests/make-site.sh WORK_DIR [PORT] [WORDPRESS_VERSION] [PLUGIN_FOLDER]
#
# Builds a fresh WordPress test site with SQLite (no MySQL needed), starts it on http://localhost:PORT
# and writes a blog key to WORK_DIR/site-PORT.key. Run it again for a clean site.
# To use MySQL or MariaDB instead, set GAM_MYSQL=user:password@host; the user must own databases named
# gamtest_*, and gamtest_PORT is dropped and made again. WordPress before 6.4 needs this.
# PHP=/path/to/php picks another PHP version.
# Needs git, php (sqlite3 or mysqli, zip) and network access to github.com. Keep WORK_DIR outside this repository.
set -euo pipefail
WORK="${1:?a folder outside the repository}"; PORT="${2:-8089}"; VERSION="${3:-7.2}"
REPO="$(cd "$(dirname "$0")/.." && pwd)"; PLUGIN="${4:-$REPO/get-aligned-manager}"; PHP="${PHP:-php}"
mkdir -p "$WORK/src"; WORK="$(cd "$WORK" && pwd)"; SITE="$WORK/site-$PORT"; SRC="$WORK/src"
case "$WORK/" in "$REPO"/*) echo "WORK_DIR must be outside the repository"; exit 1;; esac

[ -d "$SRC/wp-$VERSION" ] || git clone -q -c advice.detachedHead=false --depth 1 --branch "$VERSION" https://github.com/WordPress/WordPress "$SRC/wp-$VERSION"
[ -d "$SRC/sqlite" ] || git clone -q --depth 1 https://github.com/WordPress/sqlite-database-integration "$SRC/sqlite"
[ -f "$SRC/wpcli/phar/wp-cli.phar" ] || { git clone -q --depth 1 --filter=blob:none --sparse https://github.com/wp-cli/builds "$SRC/wpcli"; git -C "$SRC/wpcli" sparse-checkout set --no-cone /phar/wp-cli.phar; }

if [ -f "$SITE.pid" ]; then kill -- "-$(cat "$SITE.pid")" 2>/dev/null || true; sleep 1; fi
rm -rf "$SITE"; cp -r "$SRC/wp-$VERSION" "$SITE"; rm -rf "$SITE/.git"
wp() { "$PHP" "$SRC/wpcli/phar/wp-cli.phar" --allow-root --path="$SITE" "$@"; }
if [ -n "${GAM_MYSQL:-}" ]; then
  LOGIN="${GAM_MYSQL%@*}"
  wp config create --dbname="gamtest_$PORT" --dbuser="${LOGIN%%:*}" --dbpass="${LOGIN#*:}" --dbhost="${GAM_MYSQL##*@}" --skip-check --quiet
  "$PHP" -r '$l = explode( ":", $argv[1], 2 ); $m = new mysqli( $argv[2], $l[0], $l[1] ); $m->query( "DROP DATABASE IF EXISTS $argv[3]" ); $m->query( "CREATE DATABASE $argv[3]" );' "$LOGIN" "${GAM_MYSQL##*@}" "gamtest_$PORT"
else
  SQL="$SITE/wp-content/plugins/sqlite-database-integration"
  cp -r "$SRC/sqlite/packages/plugin-sqlite-database-integration" "$SQL"
  rm -rf "$SQL/wp-includes/database"; cp -rL "$SRC/sqlite/packages/mysql-on-sqlite/src" "$SQL/wp-includes/database"
  sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$SQL#" -e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" "$SQL/db.copy" > "$SITE/wp-content/db.php"
  wp config create --dbname=x --dbuser=x --dbpass=x --skip-check --quiet
fi
wp config set WP_DEBUG true --raw --quiet; wp config set WP_DEBUG_LOG true --raw --quiet; wp config set WP_DEBUG_DISPLAY false --raw --quiet
mkdir -p "$SITE/wp-content/mu-plugins"; cp "$REPO/tests/fixtures/gam-test-site.php" "$SITE/wp-content/mu-plugins/"
wp core install --url="http://localhost:$PORT" --title="Test Site" --admin_user=admin --admin_password=admin-pass --admin_email=admin@example.com --skip-email --quiet
cp -r "$PLUGIN" "$SITE/wp-content/plugins/get-aligned-manager"
wp plugin activate get-aligned-manager --quiet
wp term create category "Krav Maga" --quiet
wp rewrite structure '/%postname%/' --quiet
wp eval 'wp_set_current_user( 1 ); $r = GAM_Keys::create( "Test key" ); echo $r["key"];' > "$SITE.key"

# Several workers, because the plugin asks the site for its own pages while handling a request.
cd "$SITE"
PHP_CLI_SERVER_WORKERS=8 setsid "$PHP" "$SRC/wpcli/phar/wp-cli.phar" --allow-root --path="$SITE" server --port="$PORT" > "$SITE.log" 2>&1 &
echo $! > "$SITE.pid"
for _ in $(seq 20); do curl -s -o /dev/null "http://localhost:$PORT/" && break; sleep 0.5; done
echo "Ready: http://localhost:$PORT (admin / admin-pass). Stop with: kill -- -$(cat "$SITE.pid")"
echo "export WP_CLI=$SRC/wpcli/phar/wp-cli.phar WP_PATH=$SITE PHP=$PHP GAM_KEY_FILE=$SITE.key GAM_URL=http://localhost:$PORT"
