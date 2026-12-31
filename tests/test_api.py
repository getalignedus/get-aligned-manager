# Usage: GAM_KEY_FILE=key.txt WP_CLI=/path/wp-cli.phar WP_PATH=/path/wp python3 tests/test_api.py
import base64, io, json, subprocess, sys, urllib.request, urllib.error

BASE = "http://localhost:8089/wp-json/get-aligned-manager/v1"
KEY = open(__import__("os").environ.get("GAM_KEY_FILE", "key.txt")).read().strip()
WP = ["php", __import__("os").environ.get("WP_CLI", "wp-cli.phar"), "--allow-root", "--path=" + __import__("os").environ.get("WP_PATH", "wp")]
results = []


def call(method, path, body=None, key=KEY, header="x"):
    url = path if path.startswith("http") else BASE + path
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, data=data, method=method)
    req.add_header("Content-Type", "application/json")
    if key:
        if header == "bearer":
            req.add_header("Authorization", "Bearer " + key)
        else:
            req.add_header("X-GAM-Key", key)
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            return r.status, json.loads(r.read() or b"null")
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read() or b"null")


def wp(code):
    return subprocess.run(WP + ["eval", code], capture_output=True, text=True).stdout.strip()


def check(name, cond, detail=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + ("" if cond else "  -> " + str(detail)[:400]))


def img(color, fmt="JPEG"):
    from PIL import Image
    b = io.BytesIO()
    Image.new("RGB", (1200, 800), color).save(b, fmt)
    return base64.b64encode(b.getvalue()).decode()


# Auth
s, r = call("GET", "/status", header="bearer")
check("Bearer header works", s == 200, r)
s, r = call("GET", "/status", key="gam_000000000000.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA")
check("Wrong key -> 401", s == 401, r)
s, r = call("GET", "http://localhost:8089/wp-json/wp/v2/users/me")
check("Key does NOT authenticate core REST API", s == 401, r)
s, r = call("POST", "http://localhost:8089/wp-json/wp/v2/posts", {"title": "x", "status": "publish"})
check("Key cannot use core /wp/v2/posts", s in (401, 403), r)

# Media
s, m1 = call("POST", "/media", {"data": img((200, 20, 60)), "filename": "watchdog-test-columbia-md.png", "alt": "Red test image", "title": "Test image"})
check("Upload base64 image -> 201", s == 201 and m1.get("id"), m1)
check("Extension corrected from real type (png->jpg)", m1.get("filename", "").endswith(".jpg"), m1.get("filename"))
check("Alt text saved", m1.get("alt") == "Red test image", m1)
s, r = call("POST", "/media", {"data": img((200, 20, 60)), "filename": "again.jpg", "alt": "Same"})
check("Same bytes -> duplicate returned, not re-uploaded", s == 200 and r.get("duplicate") and r.get("id") == m1["id"], r)
s, r = call("POST", "/media", {"data": base64.b64encode(b"<?php echo 1; ?>").decode(), "filename": "x.jpg", "alt": "x"})
check("Non-image rejected (415)", s == 415, r)
s, r = call("POST", "/media", {"data": img((1, 2, 3)), "filename": "x.jpg"})
check("Missing alt rejected", s == 400, r)
s, r = call("POST", "/media", {"url": "http://example.com/a.jpg", "alt": "x"})
check("Plain http URL rejected", s == 400, r)
s, r = call("POST", "/media", {"url": "https://127.0.0.1/a.jpg", "alt": "x"})
check("Local address refused (no SSRF)", s in (400, 502), r)
s, m2 = call("POST", "/media", {"data": img((20, 20, 200)), "filename": "inline.jpg", "alt": "Blue test image", "caption": "From our Facebook page"})
check("Second image upload", s == 201, m2)
s, r = call("GET", "/media?search=Test")
check("Media search finds upload", s == 200 and any(x["id"] == m1["id"] for x in r), r)

# Categories
s, cats = call("GET", "/categories")
krav = [c["id"] for c in cats if c["name"] == "Krav Maga"][0]
check("Categories listed", s == 200 and krav, cats)

# Post
content = (
    '<h2>Intro</h2><p>Hello <a href="/freeclass">free class</a>.</p>'
    '<script>alert(1)</script><p onclick="evil()">Click</p>'
    '<figure class="wd-social-img" style="max-width:640px;margin:24px auto;text-align:center">'
    f'<a href="https://facebook.com/x" target="_blank" rel="noopener"><img src="{m2["large_url"]}" alt="Blue" loading="lazy" style="width:100%;height:auto;border-radius:6px"></a>'
    '<figcaption style="font-size:14px;color:#666;margin-top:6px">Cap (from our Facebook page)</figcaption></figure>'
    '<div class="wd-local-post" style="background:#F4F4F4;border-left:4px solid #CD163F;padding:18px 22px;margin-top:30px"><h3 style="margin-top:0">Train Krav Maga in Columbia, MD</h3><p style="margin-bottom:0">Box</p></div>'
)
post = {
    "title": "IKMF News: Test Post", "slug": "ikmf-news-test", "content": content,
    "excerpt": "Short excerpt.", "categories": [krav], "tags": ["IKMF"], "featured_media": m1["id"],
    "seo": {"title": "IKMF News | Watchdog", "description": "D" * 140, "focus_keyword": "IKMF news"},
}
s, r = call("POST", "/posts", dict(post, dry_run=True))
check("Dry run validates without creating", s == 200 and r.get("dry_run") and r.get("valid"), r)
s, p1 = call("POST", "/posts", post)
check("Create post -> 201 publish", s == 201 and p1.get("status") == "publish", p1)
pid = p1.get("id")
check("SEO saved (title/desc/focus)", p1["seo"]["title"] == "IKMF News | Watchdog" and p1["seo"]["focus_keyword"] == "IKMF news", p1.get("seo"))
check("OG image defaults to featured image", p1["seo"]["og_image_id"] == m1["id"], p1.get("seo"))
check("Featured image + category set", p1["featured_media"] == m1["id"] and krav in p1["categories"], p1)
raw = wp(f'echo get_post({pid})->post_content;')
check("<script> stripped", "<script" not in raw, raw[:300])
check("onclick stripped", "onclick" not in raw, raw[:300])
check("Inline styles kept (local box, figure)", "border-left:4px solid #CD163F" in raw and "border-radius:6px" in raw and 'loading="lazy"' in raw, raw)
check("Image attached to the post", wp(f'echo wp_get_post_parent_id({m1["id"]});') == str(pid))
og = wp(f'echo get_post_meta({pid}, "_yoast_wpseo_opengraph-image", true);')
check("Yoast OG image URL meta written", og.startswith("http"), og)

s, r = call("POST", "/posts", post)
check("Duplicate slug -> 409", s == 409 and r["code"] == "gam_duplicate_slug", r)
s, r = call("POST", "/posts", dict(post, slug="other-slug"))
check("Duplicate title -> 409", s == 409 and r["code"] == "gam_duplicate_title", r)
s, r = call("POST", "/posts", dict(post, slug="x2", title="T2", categories=[99999]))
check("Unknown category -> 400", s == 400, r)
s, r = call("POST", "/posts", dict(post, slug="x3", title="T3", featured_media=pid))
check("Non-image featured_media -> 400", s == 400, r)

# Update own post
s, r = call("PATCH", f"/posts/{pid}", {"excerpt": "Updated excerpt.", "seo": {"description": "E" * 130}})
check("Update own post", s == 200 and r["excerpt"] == "Updated excerpt." and r["seo"]["description"] == "E" * 130, r)
other = wp('echo wp_insert_post(["post_title"=>"Owner post","post_content"=>"x","post_status"=>"publish","post_author"=>1]);')
s, r = call("PATCH", f"/posts/{other}", {"title": "hacked"})
check("Cannot edit posts it did not create (403)", s == 403, r)
check("Other post title unchanged", wp(f'echo get_the_title({other});') == "Owner post")
s, r = call("PATCH", "/posts/1", {"title": "hacked"})
check("Cannot edit default Hello World post", s == 403, r)
s, r = call("PATCH", f"/media/{m1['id']}", {"alt": "New alt"})
check("Update alt on own image", s == 200 and r["alt"] == "New alt", r)
admin_img = wp('$id = wp_insert_attachment(["post_title"=>"Admin img","post_mime_type"=>"image/jpeg","post_status"=>"inherit"], "/tmp/none.jpg"); echo $id;')
s, r = call("PATCH", f"/media/{admin_img}", {"alt": "hacked"})
check("Cannot change alt on images it did not upload", s == 403, r)

# Lists
s, r = call("GET", "/posts?per_page=60")
check("List posts", s == 200 and any(x["id"] == pid for x in r), r)
s, r = call("GET", f"/posts/{pid}")
check("Get post", s == 200 and r["created_by_api"], r)

# Daily limit (limit 3; one created so far)
for i in range(2):
    s, r = call("POST", "/posts", {"title": f"Limit {i}", "content": "<p>x</p>", "status": "draft"})
    check(f"Post {i+2} of 3 allowed", s == 201, r)
s, r = call("POST", "/posts", {"title": "Limit 3", "content": "<p>x</p>"})
check("4th post today -> 429 daily limit", s == 429 and r["code"] == "gam_daily_limit", r)

# Draft mode + kill switch
wp('update_option("gam_settings", array_merge(get_option("gam_settings"), ["publish_mode"=>"draft","daily_post_limit"=>10]));')
s, r = call("POST", "/posts", {"title": "Draft mode", "content": "<p>x</p>", "status": "publish"})
check("Draft-only mode forces draft", s == 201 and r["status"] == "draft" and r["notes"], r)
wp('update_option("gam_settings", array_merge(get_option("gam_settings"), ["enabled"=>false]));')
s, r = call("GET", "/status")
check("Switched off -> 503", s == 503, r)
wp('update_option("gam_settings", array_merge(get_option("gam_settings"), ["enabled"=>true,"publish_mode"=>"publish"]));')

# Future scheduling
s, r = call("POST", "/posts", {"title": "Scheduled", "content": "<p>x</p>", "status": "future", "date": "2030-01-04T09:00:00-05:00"})
check("Schedule a future post", s == 201 and r["status"] == "future" and r["date"] == "2030-01-04T14:00:00+00:00", r)

# Cache + log
s, r = call("POST", "/cache/purge", {"urls": ["http://localhost:8089/ikmf-news-test/", "https://evil.example/x"]})
check("Cache purge; foreign URLs dropped", s == 200 and r["urls"] == ["http://localhost:8089/ikmf-news-test/"], r)
s, r = call("GET", "/log?limit=200")
check("Log has entries for creates and denials", s == 200 and any(x["action"] == "post.create" and x["result"] == "ok" for x in r) and any(x["result"] == "error" for x in r), r[:3])

# Public page renders
with urllib.request.urlopen("http://localhost:8089/ikmf-news-test/") as resp:
    html = resp.read().decode()
check("Published post is live (200) with content", "Train Krav Maga in Columbia, MD" in html)

# Automation user cannot log in
out = wp('$u = wp_authenticate("get-aligned-manager", "anything"); echo is_wp_error($u) ? $u->get_error_code() : "LOGGED_IN";')
check("Automation user cannot sign in", out != "LOGGED_IN", out)
out = wp('$u = get_user_by("login","get-aligned-manager"); echo wp_is_application_passwords_available_for_user($u) ? "yes" : "no";')
check("Automation user cannot get an application password", out == "no", out)
out = wp('$u = get_user_by("login","get-aligned-manager"); echo json_encode([user_can($u,"edit_pages"), user_can($u,"manage_options"), user_can($u,"edit_others_posts"), user_can($u,"unfiltered_html"), user_can($u,"install_plugins")]);')
check("Role has no page/settings/others/unfiltered_html/plugin rights", out == "[false,false,false,false,false]", out)

# Revoke
kid = KEY.split(".")[0][4:]
wp(f'wp_set_current_user(1); GAM_Keys::revoke("{kid}");')
s, r = call("GET", "/status")
check("Revoked key -> 401", s == 401, r)

# Rate limit (run last: blocks this IP for 10 min)
for _ in range(12):
    s, r = call("GET", "/status", key="gam_000000000000.BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB")
check("Repeated bad keys -> 429", s == 429, r)
new_key = wp('wp_set_current_user(1); $r = GAM_Keys::create("Second key"); echo $r["key"];')
s, r = call("GET", "/status", key=new_key)
check("Valid key still works while bad attempts are throttled", s == 200, r)

passed = sum(1 for _, ok in results if ok)
print(f"\n{passed}/{len(results)} passed")
sys.exit(0 if passed == len(results) else 1)
