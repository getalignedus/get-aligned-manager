# Tests

Every suite needs its own **fresh** WordPress site, because the last checks revoke keys and uninstall the plugin. `make-site.sh` builds one in a few seconds:

```bash
tests/make-site.sh ~/gam-test 8089
```

It needs git, PHP 7.4+ (with sqlite3 and zip) and access to github.com. It downloads WordPress, a SQLite driver and WP-CLI, installs the plugin from this folder, makes a blog key, starts the site and prints the `export` lines the suites read. Keep the work folder outside this repository, and never commit anything from it.

Options: `make-site.sh WORK_DIR [PORT] [WORDPRESS_VERSION] [PLUGIN_FOLDER]`. Set `GAM_MYSQL=user:password@localhost` for MySQL or MariaDB instead of SQLite (needed for old WordPress versions such as 6.0; it drops and recreates the database `gamtest_PORT`), and `PHP=/path/to/php` for another PHP version.

| Suite | Checks | Site |
|---|---|---|
| `test_api.py` | 52: everything a blog key can do. Always uses port 8089 | default |
| `test_admin_access.py` | 137: administrator access | default |
| `test_full_access.py` | 146: levels, blog keys refused on every full route, switches, log, wp-admin screen, uninstall | default |
| `test_full_content.py` | 155: pages, Elementor data, media, terms, menus, CSS, settings, block themes, undo | default |
| `test_full_extensions.py` | 98: plugins, themes, theme files, path tricks, rollback | default |
| `test_divi.py` | 80: Divi 5 pages, Theme Builder and global design, with a stand-in for Divi | default |
| `test_layouts.py` | 68: Divi 4, WPBakery and Avada pages, with stand-ins | default |
| `test_trees.py` | 96: Bricks, Oxygen, Breakdance and GeneratePress Elements, with stand-ins | default |
| `test_site_beaver.py` | 41: the real Beaver Builder (free version), GeneratePress and GenerateBlocks | `beaver-builder-lite-version` and `generateblocks` copied into `wp-content/plugins`, and `generatepress` into `wp-content/themes` |
| `test_upgrade.py` | 19: update from an older release by WordPress's background updater | made with the old plugin |
| `test_core.py FOLDER` | 5: a real minor WordPress update | an older WordPress, e.g. 7.1.4 |
| `test_elementor.py` | 11: real Elementor 3 | Elementor installed and active |
| `test_site_elementor.py` | 52: a site with real plugins. Blog posts, copied city pages, and single Elementor elements | `elementor` (4.x), `advanced-custom-fields`, `custom-post-type-ui` and `wordpress-seo` copied into `wp-content/plugins`. Optional: `elementskit-lite`, `redirection` and the `oceanwp` theme |

The suites are independent, so give each one its own port and run them side by side:

```bash
(eval "$(tests/make-site.sh ~/gam-test 8101 | grep ^export)" && python3 tests/test_full_access.py)
```

For `test_upgrade.py`, take the old plugin out of git first:

```bash
mkdir -p ~/gam-old && git archive v1.0.1 get-aligned-manager | tar -x -C ~/gam-old
```

```bash
(eval "$(tests/make-site.sh ~/gam-test 8102 7.2 ~/gam-old/get-aligned-manager | grep ^export)" && python3 tests/test_upgrade.py)
```

`fixtures/gam-test-site.php` is a must-use plugin for test sites only. It allows plain http and stands in for WordPress.org, with packages that are broken on purpose.

`fixtures/gam-test-divi.php` stands in for Divi 5, which is paid software. It uses the names and storage format from Elegant Themes' documentation, but it can't prove that real Divi agrees. `test_divi.py` installs it on its own site.

PHP 7.4's built-in web server sometimes leaves requests waiting until they time out, which makes the extensions suite fail. Put the site behind a real web server (for example lighttpd with php-cgi) to test PHP 7.4.

`fixtures/gam-test-builders.php` does the same for WPBakery and Avada, and `gam-test-divi.php` also plays Divi 4. `fixtures/gam-test-trees.php` stands in for Bricks, Oxygen and Breakdance.
