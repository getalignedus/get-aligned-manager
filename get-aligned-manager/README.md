# Get Aligned Manager (WordPress plugin) v1.1.0

Gives automated tools (such as a scheduled Claude task) a **key-based API** for a client site. It doesn't rely on browser sessions or anyone's computer, and keys don't expire until you revoke them.

What a key can do depends on its **level**:

- **Blog key** (the default): publish posts and upload images. Nothing else on the site.
- **Full access key**: manage the whole site. Only an administrator can create one, in wp-admin, and it only works while **Allow full site access** is on for that site.
- **Administrator access key**: also users, deleting for good, and every setting. It needs a second switch, **Allow full administrator access**.

Keys made before version 1.1.0 are blog keys and stay blog keys. An update never gives a key more access.

## What a key can and can't do

| | Blog key | Full access key |
|---|---|---|
| Create blog posts, upload images, purge the cache | Yes | Yes |
| Change posts and images | Only ones the API created | Any |
| Pages and other content types: create, edit, schedule, trash, restore | No | Yes |
| Pages made with Elementor, Divi, Beaver Builder, WPBakery, Avada, Bricks, Oxygen or Breakdance | No | Yes, but most of these are tested with sample data only. See [Page builders](#page-builders). Pages made with other builders are recognised and protected |
| Divi Theme Builder | No | Yes |
| Divi global colors, variables, fonts and presets | No | Yes (Divi 5) |
| Menus, categories and tags | Assign categories and tags to its own posts | Create and edit |
| CSS, global styles, block templates | No | Yes |
| Files of a **child** theme | No | CSS and templates; PHP and JavaScript each need an extra switch |
| Plugins and themes | No | Install from WordPress.org, update, switch on and off |
| WordPress itself | No | Minor updates only |
| Site title, tagline, time zone, date format, homepage, permalinks | No | Yes |
| Scripts, embeds and other raw HTML | No | Only with an extra switch |

An **administrator access key** can do all of that, and also:

- create, change and delete users, and email them a password link;
- delete content, media, menus, terms, comments, plugins and themes for good;
- install a plugin or theme from a zip file or link (also needs the PHP switch);
- install major WordPress updates;
- change every WordPress setting, including the site address and admin email, and the settings of other plugins;
- moderate comments, edit widgets and Customizer settings, manage scheduled events, use other plugins' own APIs, and export and import content.

**The plugin gives no key a way to:** sign in to wp-admin or use WordPress's own API; read a password, or see one that a plugin has stored (see below); create, change or list keys; change this plugin's switches, or erase its log; change, switch off or delete Get Aligned Manager; or remove the last administrator.

Three things to weigh before turning the stronger switches on:

- **PHP code can do anything on a site**, including everything in that last list. With **Allow PHP code** on, those limits rest on trust in whoever holds the key. The same goes, less directly, for any plugin a key installs.
- **An administrator access key can make someone an administrator**, and that person can sign in and change anything, this plugin included. Every administrator gets an email when that happens.
- **Hidden passwords and keys** in other plugins' settings are recognised by their name and shape. Most are caught, but a plugin that stores one under an unusual name could still show it.

Every change is logged under **Settings → Get Aligned Manager → Recent activity**.

## Install on a client site

1. **Plugins → Add New → Upload Plugin**, choose `get-aligned-manager.zip`, then **Activate**.
2. Go to **Settings → Get Aligned Manager**.
3. Choose your settings:
   - **New posts:** *Publish live*, or *Save as drafts only* if the client wants to review posts first.
   - **Daily post limit:** default 3. Watchdog needs 1–2.
   - **Post author:** the byline on posts. If you leave it as *Automation*, posts show "Automation" as the author.
   - **Image download hosts** (optional), e.g. `*.fbcdn.net`.
4. Under **API keys**, enter a label (e.g. *Claude daily blog*), leave the level on **Blog key**, and click **Create key**. **Copy the key right away; it's shown only once.**
5. Store the key as a secret in the automation tool's settings. Don't email it or paste it into a chat.

**To stop automation immediately:** untick **Automation: On**, or click **Revoke** on the key.
**Uninstall** (delete the plugin) removes the keys, settings, log, undo history, role and automation user. Posts and images are kept and reassigned to the first administrator.

### Setting up full access

Only do this on sites where the whole site should be managed through the API.

1. Under **Settings**, tick **Allow full site access** and save.
2. Under **API keys**, choose **Full access key**, read the warning, tick the box that says you understand it, and click **Create key**.
3. Switch full access off again when the work is done. Full access keys then work like blog keys.

Two more switches are off by default and only matter for full access keys:

- **Allow scripts and embeds:** new scripts, iframes, forms and JavaScript files. While it's off, embeds that are already on a page can stay, but nothing new can be added.
- **Allow PHP code:** PHP files in the child theme, and zip files with administrator access. See the warning above. Turn it on only while a change needs it.

### Setting up administrator access

Only for work that really needs it, such as managing users. Use a full access key for everything else.

1. Under **Settings**, tick **Allow full site access**, **Allow full administrator access** and the box under it that says you understand, and save.
2. Under **API keys**, choose **Administrator access key**, tick its box, and click **Create key**. A full access key never becomes one.
3. Switch it off again when the work is done. The key then works like a full access key.

## Undo

Everything a full access key changes is listed under **Changes by full access keys** on the settings page, with an **Undo** button, for 90 days.

| Can be undone | Can't be undone |
|---|---|
| Pages, posts, custom fields, Elementor and Divi content, image details | Installing or updating a plugin or theme (the old version number is recorded) |
| Menus, categories and tags | WordPress updates (the old version number is recorded) |
| CSS, global styles, templates, Divi templates and global design | Image uploads (delete them in the media library) |
| Child theme files | |
| Site settings | |
| Switching a plugin or theme on or off | |
| *Administrator access:* user details and roles, comments, widgets, Customizer, settings, scheduled events | *Administrator access:* anything deleted for good, password links, zip installs, and what another plugin did through its own API |

- Undo refuses if the same thing was changed again later, unless you say to overwrite the later change.
- An undo is itself listed, and can be undone.
- After a plugin, theme, file or WordPress change, the plugin loads the homepage, a post, a page and a background page. If one that worked before is now broken, the change is rolled back: the old plugin or theme files, the old file, or the old theme come back. **WordPress updates can't be rolled back**; a failure is reported.
- Undo is not a backup. Keep the host's daily backups on.

## Updates

The plugin updates itself from the GitHub releases of `GAM_UPDATE_REPO` (set in `get-aligned-manager.php`; a site can override it in `wp-config.php`).

- WordPress checks for a new release about twice a day and installs it automatically, in the background, without deactivating the plugin.
- **Settings → Get Aligned Manager → Updates** shows the installed and latest versions, and has a **Check for updates now** button.
- To turn automatic installs off on one site, add `define( 'GAM_DISABLE_AUTO_UPDATE', true );` to `wp-config.php`. New versions still appear under **Plugins**.
- A release is only accepted if its tag looks like `v1.2.3`, it has `get-aligned-manager.zip` attached, the file is hosted on GitHub, and it isn't a draft or pre-release.
- **Security:** whoever can publish releases to the repository can change code on every client site. Turn on two-factor sign-in for the GitHub account, and give any automation token access to this one repository only.

## API reference

Base URL: `https://CLIENT-SITE/wp-json/get-aligned-manager/v1`
Send the key with either header:

```
X-GAM-Key: gam_xxxxxxxxxxxx.yyyy…
Authorization: Bearer gam_xxxxxxxxxxxx.yyyy…
```

Some hosts strip the `Authorization` header, so `X-GAM-Key` is the safer choice. HTTPS is required.

| Method & path | What it does |
|---|---|
| `GET /status` | Site name, time zone, publish mode, daily limit and posts remaining, active SEO and cache plugins |
| `GET /posts?per_page=60&search=…` | Recent published and scheduled posts (id, title, slug, date, link, featured_media, categories) |
| `GET /posts/{id}` | One post, with its SEO fields |
| `POST /posts` | Create a post (see below) |
| `PATCH /posts/{id}` | Update a post this API created: title, content, excerpt, slug, status, categories, tags, featured_media, seo |
| `GET /categories` | All categories, with their IDs |
| `GET /media?search=…&source_url=…` | Find images, e.g. to avoid uploading duplicates |
| `POST /media` | Upload an image (see below) |
| `PATCH /media/{id}` | Change alt, title or caption on an image this API uploaded |
| `POST /cache/purge` | Purge the page cache. Optional `{"urls": [...]}` (this site's own URLs only) |
| `GET /log?limit=50` | Recent activity |

The routes above work for every key. A full access key gets the full version of `PATCH /posts/{id}` and `PATCH /media/{id}` (any item, with undo), `dry_run` on every write, and more details in `GET /status`.

### Create a post

```json
POST /posts
{
  "title": "IKMF News: What's New for 2027",
  "slug": "ikmf-news-2027",
  "content": "<h2>…</h2><p>…</p>",
  "excerpt": "One or two sentences.",
  "status": "publish",
  "categories": [1],
  "tags": ["IKMF"],
  "featured_media": 4712,
  "seo": {
    "title": "IKMF News 2027 | Watchdog Krav Maga",
    "description": "120–155 characters …",
    "focus_keyword": "IKMF news"
  },
  "dry_run": false
}
```

- `status` is `publish`, `draft`, or `future` (with `"date": "2027-01-04T09:00:00-05:00"`). If the site is set to drafts only, the post is saved as a draft and `notes` says so.
- The social sharing image defaults to the featured image. Set `seo.og_image_id` to use a different one.
- `"dry_run": true` checks everything without creating the post.
- A reused slug, or an exact title that's already taken, returns **409**, so a retried run can't publish the same post twice. Send `"allow_duplicate_title": true` to override the title check.
- Returns **201** with the post's `id`, `link`, `status` and `seo`.

### Upload an image

```json
POST /media
{
  "url": "https://scontent.xx.fbcdn.net/…jpg",
  "filename": "watchdog-ikmf-seminar-columbia-md.jpg",
  "alt": "Students practising a release drill at Watchdog Krav Maga in Columbia, MD",
  "title": "IKMF seminar at Watchdog",
  "caption": "From our Facebook page",
  "source_page": "https://www.facebook.com/photo.php?fbid=…"
}
```

- Send `url` (public https) **or** `data` (base64, for when the tool already has the image bytes), not both. `alt` is required.
- The plugin checks the file is really a JPEG, PNG, WebP or GIF and fixes the extension if needed.
- If the same source URL or the same image bytes were uploaded before, the existing image is returned with `"duplicate": true` instead of a second copy.
- Private and local addresses are refused, so the site can't be used to probe its own network.
- The response includes `id`, `source_url` and `large_url` (for use in `<img>` tags).

### Full access routes

All of these answer **403** to a blog key, and to every key while **Allow full site access** is off. Every write takes `"dry_run": true`, which checks everything and changes nothing. Most writes return a `change_id` for undo. `GET /actions` returns this list. If a host blocks `PATCH` or `PUT`, use `POST` on the same path.

| Method & path | What it does |
|---|---|
| `GET /types` | Content types, with their taxonomies and page templates |
| `GET /content?type=page&status=…&search=…` | Pages, posts or another type, drafts included. Also `slug`, `parent`, `per_page`, `page` |
| `POST /content` | Create. `type` defaults to `page` and `status` to `draft` |
| `GET /content/{id}` | One item, with its raw content |
| `PATCH /content/{id}` | Edit any of the fields below |
| `POST /content` answer | Includes `edit_link` and `preview_link`, for someone signed in to wp-admin. WordPress gives a draft no `slug` until it is published, so there is a `suggested_slug` |
| `POST /content/{id}/copy` | Make a new draft from an existing item: content, builder layout, template, terms, image and custom fields. Takes the same fields as `POST /content`. SEO fields are not copied |
| `GET /content/{id}/fields`, `PATCH /content/{id}/fields` | Custom fields, Advanced Custom Fields included: `{"fields": {"city": "Denver"}}`. `null` empties one |
| `GET /authors` | ID and public name of everyone who can be an author |
| `POST /content/{id}/trash`, `POST /content/{id}/restore` | Move to the trash, and back (`as_draft`) |
| `GET /content/{id}/elementor` | Elementor data and page settings. `outline_only=1` for the structure; `css_id`, `css_class`, `element`, `widget` or `text` to find single elements |
| `PATCH /content/{id}/elementor` | Change single elements with `edits`, or replace `data` or `page_settings`. `convert: true` turns a normal page into an Elementor page |
| `GET /content/{id}/divi` | Divi 5 layout: an outline with the path of every block, and the block markup. `path=0.1.0` for one block, `outline_only=1` |
| `PATCH /content/{id}/divi` | Change a Divi 5 layout: `edits`, or `content` for the whole layout. `convert: true` replaces the content of a normal page |
| `GET /content/{id}/layout` | Layout of a page made with Divi 4, WPBakery, Avada, Beaver Builder, Bricks, Oxygen or Breakdance: an outline with paths, and the content. `path=0.1.0` for one element, `text=` to search, `outline_only=1` |
| `PATCH /content/{id}/layout` | Change such a layout: `edits`, or `content` for the whole layout. `convert: true` replaces the content of a normal page; name the `builder` if there are several |
| `GET /layouts` | Headers, footers, templates and library items of page builders. Change them with the routes above |
| `GET /divi/modules` | The Divi modules on this site, with the settings each one registers or that pages here use |
| `GET /divi/design`, `PATCH /divi/design` | Divi `colors`, `variables`, `theme_colors`, `theme_fonts`, `presets`. `full=1` shows presets with all their settings |
| `GET /divi/templates`, `POST /divi/templates`, `PATCH /divi/templates/{id}` | Theme Builder templates: `title`, `default`, `enabled`, `use_on`, `exclude_from`, `header`, `body`, `footer` |
| `POST /divi/templates/{id}/trash` | Take a template out of the Theme Builder. Its layouts are kept |
| `GET /library?search=…&missing_alt=1`, `GET /library/{id}` | All media. `search` looks at titles, captions, descriptions and filenames |
| `PATCH /library/{id}` | Change `alt`, `title` or `caption` of any item |
| `GET /terms?taxonomy=category`, `POST /terms`, `PATCH /terms/{id}` | Categories, tags and other terms: `name`, `slug`, `description`, `parent` |
| `GET /menus`, `POST /menus`, `PATCH /menus/{id}` | Menus: `name`, `items` (nested through `children`), `locations` |
| `GET /design/css`, `PUT /design/css` | Additional CSS: `css`, and `append: true` to add to what is there |
| `GET /design/styles`, `PUT /design/styles` | Global styles of a block theme: `settings`, `styles`. Each one replaces what is there |
| `GET /design/templates?type=…&id=…`, `PUT /design/templates` | Block templates: `type` is `wp_template`, `wp_template_part` or `wp_navigation`, plus `id` and `content` |
| `GET /plugins?refresh=1` | Plugins, versions and waiting updates |
| `POST /plugins/install` | `{"slug": "contact-form-7"}`, from WordPress.org. Installed but not switched on |
| `POST /plugins/update`, `/plugins/activate`, `/plugins/deactivate` | `{"plugin": "akismet/akismet.php"}` |
| `GET /themes?refresh=1` | Themes, versions and waiting updates |
| `POST /themes/install` | `{"slug": "astra"}`, from WordPress.org |
| `POST /themes/update`, `/themes/activate` | `{"theme": "astra"}` |
| `GET /themes/files?theme=…&path=…` | The files of a child theme, or one of them |
| `PUT /themes/files` | `theme`, `path`, `content`. Optional `if_sha1`, and `check_urls` (up to 3 more pages to check) |
| `GET /core?refresh=1`, `POST /core/update` | WordPress version and updates; install the waiting minor update |
| `GET /settings`, `PATCH /settings` | `title`, `tagline`, `timezone`, `date_format`, `homepage` (page ID or `"posts"`), `posts_page`, `permalink_structure` |
| `GET /undo`, `POST /undo/{change}` | Recent changes; undo one (`force: true` overwrites later changes) |

Fields for `/content`: `title`, `content`, `excerpt`, `slug`, `status`, `date`, `author`, `parent`, `menu_order`, `template`, `featured_media`, `categories`, `tags`, `terms` (`{"taxonomy": [ids]}`), `seo` (as for posts), and `if_modified_gmt` (refuse if someone changed it since you read it).

- **Small text changes:** send `replace` instead of `content`, e.g. `{"replace": [{"find": "water heaters", "with": "<a href=\"/heaters/\">water heaters</a>"}]}`. The rest of the content stays as it is. The text has to appear exactly once, unless you add `"all": true`.
- **Read before you write.** `content`, menu `items`, Elementor `data`, CSS and global styles replace what is there.
- **Menus:** send the `id` of every item you want to keep. Items you leave out are removed.
- **HTML is never cut silently.** Unsafe markup returns **422** and nothing is saved. What an administrator already put on a page may stay, be copied and be moved, but only in the same setting of the same type of element.
- **Drafts-only mode** also applies to blog posts by full access keys, but not to pages. The **daily limit** counts posts made with `POST /posts`, not `/content`.
- **Multisite networks:** plugins, themes, theme files and updates aren't available.
- `DISALLOW_FILE_MODS` and `DISALLOW_FILE_EDIT` in `wp-config.php` are respected.

### Administrator access routes

These answer **403** to every other key, and while **Allow full administrator access** is off. Those marked † need two requests:

1. The first changes nothing. It answers **409** `gam_confirm_needed` with a `plan` of exactly what would happen, and a `confirm` code.
2. Send the same request again with `"confirm": "<code>"`. The code only fits that key, that request and that outcome, for 15 minutes.

| Route | What it does |
|---|---|
| `GET /users` | Users and roles |
| `POST /users` † | `login`, `email`, `role`, optional `name`, `first_name`, `last_name`. The user gets a link to choose a password; passwords can't be sent |
| `PATCH /users/{id}` † | Name, email, `role` and so on |
| `POST /users/{id}/reset-password` † | Email a password link. `lock: true` also ends the old password |
| `POST /users/{id}/delete` † | `reassign`: ID of the user who gets their content |
| `GET /comments`, `POST /comments`, `PATCH /comments/{id}` | List, reply (`parent`, `content`), change `status` or `content` |
| `POST /content/{id}/delete` †, `/library/{id}/delete` †, `/terms/{id}/delete` †, `/menus/{id}/delete` †, `/comments/{id}/delete` † | Delete for good |
| `POST /plugins/upload` †, `POST /themes/upload` † | Install a zip file: `url` (https) or `data` (base64). `replace: true` overwrites an installed one, and rolls back if the site breaks |
| `POST /plugins/delete` †, `POST /themes/delete` † | `plugin` or `theme`. Not while it's in use |
| `POST /core/upgrade` † | Newest WordPress, major versions included. **Can't be rolled back; make a backup first** |
| `GET /settings/all`, `PATCH /settings/all` † | WordPress's own settings. A new site address is tested first, and the old one put back if this site doesn't answer there |
| `GET /options`, `PATCH /options` † | Settings of plugins and themes: `search`, or `name`. Change with `value` (all of it) or `merge` (a part). Passwords and keys show as `(hidden)` |
| `GET /content/{id}/meta`, `PATCH /content/{id}/meta` | Hidden fields that plugins keep with an item |
| `GET /rest`, `POST /rest` † | Another plugin's own API: `route`, `params`, `method`. Not WordPress's own, and not one for signing in |
| `GET /widgets`, `PATCH /widgets` | `sidebar` and `items`: `{"id": "text-2"}` keeps one, `{"type": "text", "settings": {...}}` adds one |
| `GET /customizer`, `PATCH /customizer` | `settings` of the active theme (`search` to find one). `null` puts one back to its default |
| `GET /cron`, `PATCH /cron`, `POST /cron/run` † | Scheduled events |
| `GET /export`, `POST /import` † | WordPress export files. Import makes drafts of pages and posts; images, categories, page builder layouts and hidden fields are left out |

### Page builders

`/status` lists the builders on the site under `page_builders`, with `editable` and how each one was `tested`.

| Builder | What a full access key can do | Tested |
|---|---|---|
| Elementor | Read and write, one element at a time or the whole page | With the real builder (free version, 3.35, 4.4.5 and 4.4.6) |
| Divi 5 | Read and write | **With sample data only.** Divi is paid software, so the tests use a stand-in built from Elegant Themes' documentation. Try it on a staging site first |
| Divi 4, Theme Builder included | Read and write | **With sample data only** |
| WPBakery | Read and write, except grids, which only WPBakery itself can change | **With sample data only** |
| Avada | Read and write, except square brackets in settings | **With sample data only** |
| Beaver Builder | Read and write | With the real builder (free version 2.12). Its paid extras, such as Beaver Themer, are not tested |
| Bricks 2.4 or later | Read and write, except code, queries in PHP and components | **With sample data only** |
| Oxygen (4 and 6) and Breakdance | Read and write, except code | **With sample data only** |
| Block editor, Site Editor and GenerateBlocks | Read and write through `/content` and `/design/templates` | With the real editor's format and the real GenerateBlocks 2.5 |
| GeneratePress Premium Elements | Block Elements: read and write through `/content` (type `gp_elements`). Other kinds: read only | **With sample data only** |
| Classic editor and classic themes | Pages, menus and extra CSS. Widgets and the Customizer need administrator access | With real WordPress and classic themes |
| All others, such as SiteOrigin, Brizy and Thrive | Recognised and protected; the title, SEO and other fields can be changed | Read-only |

A normal content edit never overwrites a builder page.

**Elementor.** Name an element by its ID (`element`), its CSS ID (`css_id`) or a CSS class (`css_class`). It has to match exactly one element, or nothing is changed. Everything else on the page stays the same.

```json
{"edits": [
  {"op": "replace_text", "css_id": "rebate", "find": "$50 off", "with": "$75 off"},
  {"op": "set", "css_class": "city-title", "settings": {"title": "Plumber in Boulder"}},
  {"op": "hide", "element": "1a2b3c4", "on": ["desktop", "tablet", "mobile"]}
]}
```

- `show` is the opposite of `hide`; without `on`, both mean every device. `insert`, `replace`, `copy`, `move` and `remove` take `parent`, `index` and `data` as needed.
- `set` replaces each setting you send, and `null` removes one.
- Elementor 4's new elements (names starting with `e-`) have strict value types, such as `{"$$type": "string", "value": "h3"}`. A wrong type is refused. They have no hide setting.
- Saved templates are content of the type `elementor_library`, and work the same way.

**Divi 5.** Each edit names a block by its path in the outline. Edits run in order, and each path refers to the layout as the edits before it left it. If one fails, nothing is saved.

```json
{"edits": [
  {"op": "set", "path": "0.0.0.1", "attrs": {"title": {"innerContent": {"desktop": {"value": "New heading"}}}}},
  {"op": "insert", "parent": "0.0.0", "index": 0, "content": "<!-- wp:divi/text {…} /-->"},
  {"op": "copy", "path": "0"},
  {"op": "move", "path": "1", "index": 0},
  {"op": "remove", "path": "2"}
]}
```

- `set` changes only the settings you send; `null` removes one. `replace` takes `path` and `content`. Blocks you don't touch stay the same, byte for byte. New and moved blocks get the line breaks the page already uses.
- Divi's own picture placeholder (a `data:image/svg+xml` address) can be used as a picture. An SVG with scripts, styles, animation or outside links is refused.
- `move` needs `parent` for a block that is inside another one, also when it stays there: `{"op": "move", "path": "0.0.0.4", "parent": "0.0.0", "index": 1}`. Without `parent`, the block goes to the top level of the page, where only sections may be, so the edit is refused (422).
- Read the module first and copy how its settings are written. Divi ignores settings it doesn't know.
- Theme Builder headers, bodies and footers, and Divi Library items, are edited with the same route, using their `layout_id`.
- A header or footer can be shared by several templates. To give one template its own, send `content` with `separate: true`.
- `use_on` takes Divi's conditions, such as `singular:post_type:page:all`, `singular:post_type:page:id:12`, `homepage` or `404`. Read an existing template to see how others are written.
- In `/divi/design`, `null` hides a color or variable from the editor; pages that use it keep working. Each part of the design is a separate change to undo (`change_ids`).
- An edit is refused while someone has the page open in the editor, because their next save would undo it.

**Divi 4, WPBakery and Avada.** These keep a page as shortcodes. An edit names an element by its path, and may name its `type` as a safety check:

```json
{ "edits": [
  { "op": "set", "path": "0.0.0.2", "type": "et_pb_button", "settings": { "button_text": "Book now" } },
  { "op": "set", "path": "0.0.0.1", "content": "<p>New text</p>" },
  { "op": "replace_text", "path": "0.0.0.0", "find": "2025", "with": "2026" },
  { "op": "insert", "parent": "0.0.0", "index": 0, "data": "[et_pb_text]<p>First</p>[/et_pb_text]" },
  { "op": "copy", "path": "0.0.0.2" },
  { "op": "move", "path": "0.0.0.4", "index": 1 },
  { "op": "remove", "path": "0.0.0.3" }
] }
```

- Unlike with Divi 5, `move` without `parent` keeps the element in the same place and only changes its order there.
- Send settings and text as plain text. The plugin packs them the way the builder does.
- A shared (global) Divi item can't be changed on one page. The error names the library item to edit instead.
- Undo also brings back what the builder keeps outside the layout, such as WPBakery's design options.

**Beaver Builder, Bricks, Oxygen and Breakdance.** The same route and the same edits, but elements are objects instead of shortcodes:

```json
{ "edits": [
  { "op": "set", "path": "0.0.0.0", "type": "heading", "settings": { "heading": "Plumber in Boulder" } },
  { "op": "insert", "parent": "0.0.0", "data": { "type": "rich-text", "settings": { "text": "<p>Call us today.</p>" } } }
] }
```

- An element is `{"type", "settings", "children"}`. Read a similar one first (`path=0.0.0.0`) and copy how its settings are written. `set` keeps the settings you don't send; `null` removes one.
- `content` is a list of elements. Keep the `id` of those that were already there.
- Saving goes through the builder's own functions. If those are missing, for example in an older Bricks, pages can only be read.
- Code these builders run (PHP, their code elements, `{echo:…}` and similar) can only be changed in the builder itself, whatever the switches say.
- Beaver Builder: an edit is refused while the page has unpublished changes in the builder. `discard_draft: true` drops those.

**Blocks.** Content is stored exactly as sent. Use `replace` to change a text without touching the rest. Synced patterns are content of the type `wp_block`. GenerateBlocks doesn't let access keys add new dynamic text such as `{{post_title}}`, because it can show private data. Existing dynamic text keeps working when you change something else on the page.

### Errors

Errors are JSON: `{"code": "...", "message": "...", "data": {"status": 4xx}}`. Common ones:

| Status | Code | Meaning |
|---|---|---|
| 401 | `gam_unauthorized` | Missing, wrong or revoked key |
| 403 | `gam_not_own` | Tried to change something the API didn't create |
| 403 | `gam_full_required` | This needs a full access key |
| 403 | `gam_full_off` | **Allow full site access** is off on this site |
| 403 | `gam_admin_required` / `gam_admin_off` | This needs an administrator access key / **Allow full administrator access** is off |
| 409 | `gam_confirm_needed` | Nothing was changed yet. Check `plan`, then send `confirm` |
| 409 | `gam_last_admin` | This would leave the site without an administrator |
| 403 | `gam_off_limits` | Belongs to WordPress or this plugin, or has its own route |
| 403 | `gam_scripts_off` / `gam_theme_php_off` | This needs one of the extra switches |
| 403 | `gam_file_mods_off` / `gam_file_edit_off` | `wp-config.php` doesn't allow file changes |
| 409 | `gam_duplicate_slug` / `gam_duplicate_title` | The post already exists |
| 409 | `gam_builder_content` | The page belongs to a page builder; its content can't be changed this way |
| 409 | `gam_text_not_found` / `gam_not_unique` | The text or element isn't there, or there is more than one |
| 500 | `gam_undo_incomplete` | Not everything could be put back. **Check that item** |
| 409 | `gam_being_edited` | Someone has this page open in the editor |
| 422 | `gam_bad_layout` | The page builder doesn't allow this structure, such as a module directly in a section |
| 409 | `gam_changed_since` / `gam_modified` | Someone changed this in the meantime |
| 409 | `gam_cannot_verify` | The site can't load its own pages, so a risky change was refused |
| 422 | `gam_unsafe_html` | Scripts or other unsafe markup; nothing was saved |
| 422 | `gam_rolled_back` | The change broke the site and was rolled back |
| 500 | `gam_site_broken` | The site is still broken after the rollback. **It needs attention now** |
| 429 | `gam_daily_limit` | The site's daily post limit has been reached |
| 429 | `gam_rate_limited` | Too many bad keys from one address (a valid key still works) |
| 503 | `gam_disabled` | Automation is switched off on this site |

## Security notes

- Only a SHA-256 hash of each key is stored; the full key is shown once.
- Keys are 40 random characters. More than 10 failed attempts from one address in 10 minutes get throttled, but a valid key is never blocked, because automation often runs from shared cloud addresses.
- The `get-aligned-manager` user can't sign in with a password or an application password.
- Both levels use that same user and its small role. A full access key borrows the extra permissions it needs in memory, for the length of one action. They're never stored, and permissions over users, options and raw HTML are only lent to administrator access routes.
- Full access keys, and the full access switches, can only be created or changed by someone signed in to wp-admin who can manage both settings and users.
- Treat a full access key like an administrator password. If one leaks, revoke it, then go through **Changes by full access keys**.
- On sites without HTTPS (local development only), add `add_filter( 'gam_allow_http', '__return_true' );` to a must-use plugin.

## Tested

Run on fresh test sites, on WordPress 7.2 (PHP 8.3, SQLite) and WordPress 6.0 (PHP 8.3 and 7.4, MariaDB):

- the 52 original checks for blog keys;
- 68 checks for Divi 4, WPBakery and Avada, and 96 for Bricks, Oxygen, Breakdance and GeneratePress Elements, **with sample data and stand-ins**;
- 41 checks with the real Beaver Builder (free version), GeneratePress and GenerateBlocks, on WordPress 7.2;
- 80 checks for Divi 5, **with sample data and a stand-in for Divi, not Divi itself**;
- 52 checks on a site with real plugins (Elementor 4.4.5 and 4.4.6, ElementsKit Lite, Advanced Custom Fields, Custom Post Type UI, Yoast SEO 29.1, Redirection and OceanWP with a child theme), on WordPress 7.2;
- 137 checks for administrator access: both switches, other keys refused on every route, the confirmation, the last administrator, hidden passwords, unsafe zip files, and a plugin that attacks the keys and switches;
- 399 checks for full access: every route, blog keys refused on each of them, the site switches, undo, path tricks, unsafe HTML, broken plugins and theme edits rolling back, and the wp-admin screen;
- the update from 1.0.1 through WordPress's own background updater: plugin stays active, settings are kept, old keys stay blog keys;
- a real minor WordPress update (7.1.4 to 7.1.5), and editing pages in real Elementor (3.35).

The suites use a stand-in for WordPress.org. Installing and updating a plugin, and installing a theme, from the real WordPress.org was checked separately.

Not tested: SiteGround or other live hosting, Elementor Pro, Rank Math with full access keys, and the real Divi, WPBakery, Avada, Bricks, Oxygen, Breakdance and GeneratePress Premium, which are paid.
