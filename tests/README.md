# Tests

`test_api.py` runs 52 checks against a WordPress site served at http://localhost:8089 with the plugin active.

Setup used during development (no MySQL needed):

1. WordPress from `git clone --depth 1 --branch 7.2 https://github.com/WordPress/WordPress.git wp`, then `rm -rf wp/.git`.
2. SQLite: clone https://github.com/WordPress/sqlite-database-integration, copy `packages/plugin-sqlite-database-integration` to `wp-content/plugins/sqlite-database-integration`, replace its `wp-includes/database` symlink with a copy of `packages/mysql-on-sqlite/src`, and install `db.copy` as `wp-content/db.php` (fill in the two placeholders).
3. WP-CLI phar from the wp-cli GitHub releases; `wp core install`, activate the plugin, create a "Krav Maga" category, set pretty permalinks.
4. A must-use plugin with `add_filter( 'gam_allow_http', '__return_true' );` (the test site has no HTTPS).
5. `wp server --port=8089`, then create a key with
   `wp eval 'wp_set_current_user(1); $r = GAM_Keys::create("Test key"); echo $r["key"];' > key.txt`
   and edit the KEY path at the top of `test_api.py` if needed.

The last checks revoke the key and trigger throttling, so start from a fresh site each run.
