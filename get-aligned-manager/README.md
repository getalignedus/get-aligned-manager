# Get Aligned Manager (WordPress plugin) v1.0.1

Gives automated tools (such as a scheduled Claude task) a **limited, key-based API** for publishing blog posts on a client site. It doesn't rely on browser sessions or anyone's computer, and keys don't expire until you revoke them.

## What a key can and can't do

| Can | Can't |
|---|---|
| Create blog posts (publish, draft or scheduled) | Edit or delete pages, menus, widgets, themes, plugins, settings or users |
| Upload images (from an https URL or as base64) and set their alt text, title and caption | Edit or delete posts or images it didn't create |
| Set categories, tags, the featured image, and Yoast SEO / Rank Math title, description, focus keyphrase and social image | Sign in to wp-admin, or use WordPress's own REST API |
| Update posts and images **it created itself** (can be turned off) | Add scripts or unsafe HTML (WordPress filters these out, because the role has no `unfiltered_html`) |
| Purge the page cache (SiteGround Speed Optimizer, WP Rocket, W3TC, LiteSpeed, WP Super Cache) | Go over the site's daily post limit |

Every call is logged under **Settings → Get Aligned Manager → Recent activity**.

## Install on a client site

1. **Plugins → Add New → Upload Plugin**, choose `get-aligned-manager.zip`, then **Activate**.
2. Go to **Settings → Get Aligned Manager**.
3. Choose your settings:
   - **New posts:** *Publish live*, or *Save as drafts only* if the client wants to review posts first.
   - **Daily post limit:** default 3. Watchdog needs 1–2.
   - **Post author:** the byline on posts. If you leave it as *Automation*, posts show "Automation" as the author.
   - **Image download hosts** (optional), e.g. `*.fbcdn.net`.
4. Under **API keys**, enter a label (e.g. *Claude daily blog*) and click **Create key**. **Copy the key right away; it's shown only once.**
5. Store the key as a secret in the automation tool's settings. Don't email it or paste it into a chat.

**To stop automation immediately:** untick **Automation: On**, or click **Revoke** on the key.
**Uninstall** (delete the plugin) removes the keys, settings, log, role and automation user. Posts and images are kept and reassigned to the first administrator.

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

### Errors

Errors are JSON: `{"code": "...", "message": "...", "data": {"status": 4xx}}`. Common ones:

| Status | Code | Meaning |
|---|---|---|
| 401 | `gam_unauthorized` | Missing, wrong or revoked key |
| 403 | `gam_not_own` | Tried to change something the API didn't create |
| 409 | `gam_duplicate_slug` / `gam_duplicate_title` | The post already exists |
| 429 | `gam_daily_limit` | The site's daily post limit has been reached |
| 429 | `gam_rate_limited` | Too many bad keys from one address (a valid key still works) |
| 503 | `gam_disabled` | Automation is switched off on this site |

## Security notes

- Only a SHA-256 hash of each key is stored; the full key is shown once.
- Keys are 40 random characters. More than 10 failed attempts from one address in 10 minutes get throttled, but a valid key is never blocked, because automation often runs from shared cloud addresses.
- The `get-aligned-manager` user can't sign in with a password or an application password.
- On sites without HTTPS (local development only), add `add_filter( 'gam_allow_http', '__return_true' );` to a must-use plugin.

## Tested

Automatic update from 1.0.0 to 1.0.1 run end to end through WordPress's own background updater (plugin stays active; keys and settings kept), plus 52 automated checks against WordPress 7.2 (PHP 8.3): authentication, uploads, duplicates, the content filter, SEO fields, permissions, the daily limit, drafts-only mode, the off switch, revoking, throttling and uninstall.
