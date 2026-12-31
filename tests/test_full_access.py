# Full access keys: levels, access to every route, log, undo in wp-admin, uninstall. Run on a fresh site made by make-site.sh; see README.md.
from full_common import *

# ---------------------------------------------------------------- keys
section("Keys and levels")
html = admin.settings()
check("Settings page warns about full access keys", "almost as powerful as an administrator password" in html, html[:300])
check("Full site access is off on a fresh site", wp('echo json_encode(array_values(array_intersect_key(GAM_Settings::all(), array_flip(GAM_Settings::FULL_SWITCHES))));') == "[false,false,false,false]")
k, html = admin.create_key("No confirmation", level="full")
check("Full key without the confirmation tick is refused", k is None and "tick the box" in html, k)
k, html = admin.create_key("Plain")
check("A key is a blog key unless full is chosen", k and wp(f'echo GAM_Keys::get("{k[4:16]}")["level"];') == "blog", k)
k, html = admin.create_key("Odd level", level="FULL ", confirm_full="1")
check("An unknown level becomes blog", k and wp(f'echo GAM_Keys::get("{k[4:16]}")["level"];') == "blog", k)
s, html = admin.post("/wp-admin/admin-post.php", {"action": "gam_create_key", "label": "csrf", "level": "full", "confirm_full": "1"})
check("Creating a key without a nonce is refused (CSRF)", s == 403 and "gam_" + "0" not in html, s)
k, html = admin.create_key("Second full key", level="full", confirm_full="1")
check("Administrator creates a full key", k and "Full access" in html, html[-300:])
check("Only the hash of the key is stored", FULL.split(".")[1] not in wp('echo json_encode(get_option("gam_keys"));'))
out = wp('wp_set_current_user(1); $r = GAM_Keys::create("x", "full"); echo is_wp_error($r) ? $r->get_error_code() : "CREATED";')
check("Full keys cannot be created outside wp-admin", out == "gam_not_allowed", out)
shop = Admin("shop", "shop-pass")
k, html = shop.create_key("Shop", level="full", confirm_full="1")
check("A non-administrator with settings access cannot create a full key", k is None and "Only an administrator" in html, k)
shop.save(enabled=1, allow_full=1, allow_scripts=1)
check("... or switch full access on", wp('echo json_encode(GAM_Settings::get("allow_full") || GAM_Settings::get("allow_scripts"));') == "false")
check("A key record without a level is a blog key", wp('echo GAM_Keys::level(["id"=>"x"]) . GAM_Keys::level(["level"=>true]) . GAM_Keys::level(["level"=>1]) . GAM_Keys::level(null);') == "blog" * 4)

# ---------------------------------------------------------------- every route refuses blog keys
section("Access to full routes")
routes = json.loads(wp('$o=[]; foreach (GAM_Actions::all() as $n=>$a) { $o[]=[$n,$a[0],str_replace("(?P<id>\\d+)","1",$a[1])]; } echo json_encode($o);'))
check("All full routes are listed", len(routes) >= 40, len(routes))
registered = json.loads(wp('$o=[]; foreach (rest_get_server()->get_routes("get-aligned-manager/v1") as $r=>$hs) foreach ($hs as $h) $o[]=[$r, is_array($h["permission_callback"]??null) ? $h["permission_callback"][1] : "NONE"]; echo json_encode($o);'))
blog_routes = {"/status", "/posts", "/posts/(?P<id>\\d+)", "/categories", "/media", "/media/(?P<id>\\d+)", "/cache/purge", "/log"}
loose = [r for r in registered if r[1] != "check_full" and r[0].replace("/get-aligned-manager/v1", "") not in blog_routes | {""}]
check("Every route outside the original 8 paths needs a full key", not loose, loose)
before = wp('echo md5(json_encode([wp_count_posts("page"), get_option("blogname"), get_option("active_plugins"), get_stylesheet()]));')


def sweep(key):
    return [(m, p, s, code(r)) for _, m, p in routes for s, r in [call(m, p, {"dry_run": False, "title": "x", "content": "x"} if m != "GET" else None, key=key)]]


setting(allow_full=True)
got = sweep(BLOG)
for (name, m, p), g in zip(routes, got):
    check(f"Blog key refused: {m} {p}", g[2] == 403 and g[3] == "gam_full_required", g)
got = sweep(None)
check("No key: 401 or 429 on every full route", all(g[2] in (401, 429) for g in got), [g for g in got if g[2] not in (401, 429)])
wp('global $wpdb; $wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE \'%gam_fail_%\'");')
setting(allow_full=False)
got = sweep(FULL)
check("Site switch off: a full key is refused on every full route", all(g[2] == 403 and g[3] == "gam_full_off" for g in got), [g for g in got if g[3] != "gam_full_off"])
check("Nothing changed during those attempts", before == wp('echo md5(json_encode([wp_count_posts("page"), get_option("blogname"), get_option("active_plugins"), get_stylesheet()]));'))
s, r = call("GET", "", key=None)
check("Visitors cannot see the full routes in WordPress's API index", s == 200 and not [x for x in r["routes"] if "/plugins" in x or "/content" in x], list(r.get("routes", [])))
s, r = call("GET", "/status")
check("Switch off: the full key still works as a blog key", s == 200 and r["key_level"] == "full" and r["full_access"] is False and "page_builders" not in r, r)
s, r = call("PATCH", "/posts/1", {"title": "hacked"})
check("Switch off: PATCH /posts still only covers its own posts", s == 403 and code(r) == "gam_not_own", r)
s, r = call("GET", "/status", key=BLOG)
check("Blog key: /status is unchanged", s == 200 and set(r) == {"site", "url", "timezone", "wordpress", "plugin_version", "key", "publish_mode", "daily_post_limit", "posts_created_today", "posts_remaining_today", "allow_own_edits", "seo_plugins", "cache_plugins"}, r)
admin.save(enabled=1, allow_full=1)
check("Administrator switches full access on", wp('echo json_encode(GAM_Settings::get("allow_full"));') == "true")
setting(enabled=False)
s, r = call("GET", "/content")
check("The master switch also stops full keys", s == 503, r)
setting(enabled=True)
s, r = call("GET", "/status")
check("/status reports full access, theme and builders", s == 200 and r["full_access"] and r["theme"] == "classic-child" and r["page_builders"] == [], r)
s, r = call("GET", "/actions")
check("GET /actions describes the API", s == 200 and any(x["action"] == "theme.file" for x in r["items"]), r)
s, r = call("GET", SITE + "/wp-json/wp/v2/users/me")
check("Full key does not work on WordPress's own API", s == 401, r)
for m, p, b in (("POST", "/wp/v2/pages", {"title": "x", "status": "publish"}), ("POST", "/wp/v2/users", {"username": "x", "email": "x@example.com", "password": "x"}), ("GET", "/wp/v2/plugins", None), ("POST", "/wp/v2/settings", {"title": "x"})):
    s, r = call(m, SITE + "/wp-json" + p, b)
    check(f"Full key refused: {m} {p}", s in (401, 403), r)
s, r = call("POST", SITE + "/wp-json/batch/v1", {"requests": [{"method": "POST", "path": "/get-aligned-manager/v1/content", "body": {"title": "batch"}}]})
check("Plugin routes cannot be called through WordPress batch requests", "batch" not in wp('echo json_encode(wp_list_pluck(get_posts(["post_type"=>"page","post_status"=>"any","numberposts"=>-1]),"post_title"));'), r)
out = wp('$u=get_user_by("login","get-aligned-manager"); $r=get_role("gam_automation"); ksort($r->capabilities); echo json_encode([array_keys($r->capabilities), user_can($u,"edit_pages"), user_can($u,"activate_plugins"), user_can($u,"edit_others_posts")]);')
check("The stored role is unchanged and has no extra rights", out == '[["edit_posts","edit_published_posts","publish_posts","read","upload_files"],false,false,false]', out)
_, html = Admin("get-aligned-manager", "x").get("/wp-admin/")
check("The automation user has no wp-admin session", "wp-login" in html or "loginform" in html)
out = wp('''$c=[]; $m=new ReflectionProperty("GAM_Auth","current_key"); $m->setAccessible(true); $k=array_values(array_filter(get_option("gam_keys"),function($k){return $k["level"]==="full";}))[0]; $m->setValue(null,$k); wp_set_current_user($k["user_id"]);
GAM_Auth::with_caps(["edit_pages","manage_options","edit_users","unfiltered_html","create_users"], function() use (&$c){ foreach(["edit_pages","manage_options","edit_users","unfiltered_html","create_users","promote_users"] as $x) $c[]=current_user_can($x); }); $c[]=current_user_can("edit_pages"); echo json_encode($c);''')
check("Lent rights never include users, options or raw HTML, and end with the action", out == "[true,false,false,false,false,false,false]", out)

# ---------------------------------------------------------------- core, log, admin undo
section("WordPress, log and wp-admin")
s, r = call("GET", "/core")
check("Core version reported", s == 200 and r["version"] == wp('echo get_bloginfo("version");') and r["minor_update"] is None, r)
s, r = call("POST", "/core/update", {})
check("No minor update waiting -> 409", s == 409, r)
fake_core = lambda version, auto: wp('$o=(object)["response"=>"' + ("autoupdate" if auto else "upgrade") + '","current"=>"' + version + '","version"=>"' + version + '","locale"=>"en_US","packages"=>(object)["full"=>"https://downloads.wordpress.org/x.zip","no_content"=>false,"new_bundled"=>false,"partial"=>false,"rollback"=>false],"new_bundled"=>"6.7","partial_version"=>false]; set_site_transient("update_core",(object)["updates"=>[$o],"last_checked"=>time(),"version_checked"=>get_bloginfo("version"),"translations"=>[]]);')
fake_core("99.1", False)
s, r = call("GET", "/core")
check("A major update is reported", s == 200 and r["updates"] == ["99.1"] and r["minor_update"] is None, r)
s, r = call("POST", "/core/update", {})
check("... but never installed", s == 409, r)
fake_core(".".join(wp('echo get_bloginfo("version");').split(".")[:2]) + ".99", True)
s, r = call("POST", "/core/update", {"dry_run": True})
check("A minor update is offered (dry run)", s == 200 and r["new_version"].endswith(".99"), r)

# Something of every kind for the log.
page_ = call("POST", "/content", {"title": "Log page"})[1]
undo(call("PATCH", f"/content/{page_['id']}", {"title": "Log page 2"})[1])
menu = call("POST", "/menus", {"name": "Log menu"})[1]
call("PATCH", f"/menus/{menu['id']}", {"name": "Log menu 2"})
undo(call("PATCH", "/settings", {"tagline": "Log"})[1])
call("POST", "/plugins/update", {"plugin": "none/none.php"})
call("PUT", "/themes/files", {"theme": "classic-child", "path": "../x.css", "content": "x"})
s, r = call("GET", "/log?limit=500")
acts = {x["action"] for x in r}
check("Every kind of change is in the log with its key", {"content.update", "menu.update", "plugin.update", "theme.file", "settings.update", "undo"} <= acts and all(x["key_id"] == FULL[4:16] for x in r if x["action"] == "content.update"), acts)
check("Refused attempts are in the log", any(x["action"] == "full.denied" for x in r) and any(x["action"] == "theme.file" and x["result"] == "error" for x in r))
s, r = call("GET", "/log?limit=500", key=BLOG)
check("A blog key does not see what full keys did", s == 200 and {x["action"] for x in r} <= {"auth", "key.create", "key.revoke", "post.create", "post.update", "media.upload", "media.update", "cache.purge"}, {x["action"] for x in r})
raw = json.dumps(call("GET", "/log?limit=500")[1]) + json.dumps(call("GET", "/undo?per_page=200")[1])
check("No key secret in the log or undo list", FULL.split(".")[1] not in raw and BLOG.split(".")[1] not in raw)

s, r = call("PATCH", "/content/1", {"title": "For the admin to undo"})
html = admin.settings()
check("The settings page lists changes with Undo buttons", "For the admin" in html or f'name="change_id" value="{r["change_id"]}"' in html)
s, h = admin.post("/wp-admin/admin-post.php", {"action": "gam_undo", "change_id": r["change_id"], "_wpnonce": admin.nonce("gam_undo", f'name="change_id" value="{int(r["change_id"]) - 1}"') or "x"})
check("Undo with another change's nonce is refused (CSRF)", s == 403 and wp("echo get_the_title(1);") == "For the admin to undo", s)
s, h = shop.post("/wp-admin/admin-post.php", {"action": "gam_undo", "change_id": r["change_id"], "_wpnonce": "x"})
check("Undo in wp-admin needs an administrator", s == 403, s)
setting(allow_full=False)
s, h = admin.post("/wp-admin/admin-post.php", {"action": "gam_undo", "change_id": r["change_id"], "_wpnonce": admin.nonce("gam_undo", f'name="change_id" value="{r["change_id"]}"')})
check("The administrator can undo, also with full access off", "was undone" in h and wp("echo get_the_title(1);") == "Hello world!", h[-200:])
setting(allow_full=True)
last = call("GET", "/undo")[1]["items"][0]
s, u = call("POST", f"/undo/{last['id']}", {"force": True})
check("A key cannot reverse what the administrator undid", s == 403 and code(u) == "gam_admin_undo", u)
wp('global $wpdb; $wpdb->insert(GAM_Changes::table(), ["created_gmt"=>gmdate("Y-m-d H:i:s"),"actor"=>"<script>x</script>","action"=>"x","kind"=>"","target"=>"","summary"=>"<img src=x onerror=alert(1)>","status"=>"done","undo_note"=>"<script>y</script>","before_state"=>"","after_hash"=>""]);')
html = admin.settings()
check("The settings page escapes everything it lists", "<img src=x" not in html and "<script>x" not in html and "<script>y" not in html)
wp(f'global $wpdb; $wpdb->update(GAM_Changes::table(), ["created_gmt"=>"2001-01-01 00:00:00"], ["id"=>{r["change_id"]}]); do_action("gam_daily_prune");')
check("Old undo data is cleaned up", wp(f'echo json_encode(GAM_Changes::get({r["change_id"]}));') == "null")

kid = FULL[4:16]
wp(f'wp_set_current_user(1); GAM_Keys::revoke("{kid}");')
s, r = call("GET", "/content")
check("A revoked full key stops working at once", s == 401, r)
out = wp('define("WP_UNINSTALL_PLUGIN", 1); include WP_PLUGIN_DIR . "/get-aligned-manager/uninstall.php"; global $wpdb; $wpdb->suppress_errors(); echo json_encode([get_option("gam_keys"), get_option("gam_settings"), $wpdb->get_col("SHOW TABLES LIKE \'%gam_%\'"), get_role("gam_automation"), get_user_by("login","get-aligned-manager")]);')
check("Uninstall removes keys, settings, log, undo data, role and user", out == "[false,false,[],null,false]", out)

finish()
