=== Get Aligned Manager ===
Contributors: getaligned
Tags: automation, rest api, blog, seo
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later

A key-based API that lets your agency's automated tools publish blog posts or, if you allow it, manage the whole site.

== Description ==

What a key can do depends on its level.

* Blog keys (the default) can create blog posts, upload images, set SEO fields and purge the cache. They can only change posts and images the API created, and can't touch pages, menus, plugins, themes or settings.
* Full access keys can manage the whole site: pages, menus, design, plugins, themes, minor WordPress updates and a few settings. Only an administrator can create one, and it only works while "Allow full site access" is on.

* Administrator access keys can also manage users, delete things for good, install zip files and change every setting. They need a second switch, "Allow full administrator access", which is off by default. Dangerous actions have to be confirmed.

No key can sign in to wp-admin, read passwords, or change keys and this plugin's switches. Every action is logged, most changes by full access keys can be undone, and one switch turns everything off.

See README.md for setup and the API reference.

== Changelog ==

= 1.1.0 =
* New: key levels. Existing keys stay blog keys, with exactly the same access as before.
* New: full access keys for managing the whole site. They have to be created by an administrator, and switched on per site under "Allow full site access" (off by default).
* New: full access keys can edit Elementor pages, and Divi 5 pages, Theme Builder templates and global colors, variables, fonts and presets. Divi support has been tested with sample data only.
* New: full access keys can edit pages made with Divi 4 (Theme Builder included), WPBakery, Avada, Bricks, Oxygen and Breakdance. Tested with sample data only.
* New: full access keys can edit pages made with Beaver Builder, synced patterns, and block Elements of GeneratePress Premium.
* New: administrator access keys, with their own switch per site (off by default) and a confirmation for dangerous actions. Existing keys don't get this.
* New: change single Elementor elements, copy an item, edit custom fields (Advanced Custom Fields included), choose the author, and replace a piece of text without touching the rest.
* New: undo for changes by full access keys, on the settings page and through the API.
* New: after plugin, theme and file changes the site is checked, and the change is rolled back if the site stopped loading.
* New: separate switches for scripts and embeds, and for PHP code. Both are off by default.

= 1.0.1 =
* Updates now come from Get Aligned's GitHub releases.

= 1.0.0 =
* First release.
