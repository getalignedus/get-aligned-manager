"""Administrator access: the switch, the confirmation, users, deleting for good, zip files, settings, other
plugins, widgets, Customizer, scheduled events, import and export. See tests/README.md."""
import io, zipfile
from full_common import *

shutil.copy(os.path.join(os.path.dirname(os.path.abspath(__file__)), "fixtures", "gam-test-admin.php"), os.path.join(CONTENT, "mu-plugins"))
MAIL = os.path.join(CONTENT, "mail.log")
P = "/wp-admin/admin-post.php"


def mails():
    out = [json.loads(l) for l in open(MAIL)] if os.path.exists(MAIL) else []
    open(MAIL, "w").close()
    os.chmod(MAIL, 0o666)
    return out


def go(method, path, body=None, key=None):
    """Both requests: ask, then confirm."""
    s, r = call(method, path, body or {}, key or ADMIN)
    if s == 409 and code(r) == "gam_confirm_needed":
        return call(method, path, {**(body or {}), "confirm": r["data"]["confirm"]}, key or ADMIN)
    return 0, {"code": "not_asked", "was": [s, r]}


def a(method, path, body=None):
    return call(method, path, body, ADMIN)


def stored():
    # The test server answers at any address, so ask the database.
    return wp('global $wpdb; echo implode($wpdb->get_col("SELECT option_value FROM $wpdb->options WHERE option_name IN (\'home\',\'siteurl\')"));')


def zipped(files, link=None):
    b = io.BytesIO()
    with zipfile.ZipFile(b, "w") as z:
        for name, text in files.items():
            z.writestr(name, text)
        if link:
            info = zipfile.ZipInfo(link)
            info.create_system, info.external_attr = 3, 0o120777 << 16
            z.writestr(info, "/etc/passwd")
    return base64.b64encode(b.getvalue()).decode()


def plugin(name="Zip Plugin", version="1.0", code_="", folder="zip-plugin"):
    return zipped({f"{folder}/{folder}.php": f"<?php\n/*\nPlugin Name: {name}\nVersion: {version}\n*/\n{code_}"})


section("Key level and switch")
_, html = admin.post(P, {"action": "gam_create_key", "_wpnonce": admin.nonce("gam_create_key"), "label": "x", "level": "admin"})
check("No administrator key without the tick", "No key was created" in html and "gam_newkey" not in html)
ADMIN, html = admin.create_key("Admin key", level="admin", confirm_admin="1")
check("A signed-in administrator can make one", ADMIN and "Administrator access" in html)
shop = Admin("shop", "shop-pass")
k, html = shop.create_key("Nope", level="admin", confirm_admin="1")
check("Someone who only manages settings cannot", not k)
wp('GAM_Keys::create("cli", "admin");')
check("Code outside wp-admin cannot", wp('$r = GAM_Keys::create("cli", "admin"); echo is_wp_error($r) ? "no" : "yes";') == "no")
s, r = a("GET", "/users")
check("Full access off: refused", s == 403 and code(r) == "gam_full_off", r)
admin.save(enabled=1, allow_full=1)
s, r = a("GET", "/users")
check("Off by default, also with full access on", s == 403 and code(r) == "gam_admin_off", r)
s, r = a("GET", "/content?type=page")
check("Until then the key works like a full key", s == 200, r)
s, r = a("GET", "/status")
check("/status says so", r.get("key_level") == "admin" and r.get("admin_access") is False, r)
_, html = admin.save(enabled=1, allow_full=1, allow_admin=1)
check("The switch needs its second tick", a("GET", "/users")[0] == 403)
shop.save(enabled=1, allow_full=1, allow_admin=1, confirm_admin=1)
check("Someone who only manages settings cannot switch it on", a("GET", "/users")[0] == 403)
admin.save(enabled=1, allow_full=1, allow_admin=1, confirm_admin=1)
s, r = a("GET", "/users")
check("On: works", s == 200 and r["total"] >= 3, r)
check("No password or hash in the list", "$P$" not in json.dumps(r) and "$wp$" not in json.dumps(r) and "pass" not in json.dumps(r).lower(), r)
page_html = admin.settings()
check("The settings page shows that it is on", "Full administrator access is ON" in page_html)
listed = a("GET", "/actions")[1]["items"]
mine = [i for i in listed if i["action"] in ("user.create", "option.update", "rest.call")]
check("/actions lists the routes and which need confirming", len(mine) == 3 and all(i.get("confirm") for i in mine), mine)
full_list = [i["action"] for i in call("GET", "/actions")[1]["items"]]
check("/actions leaves them out for a full key", "user.create" not in full_list and "content.create" in full_list)

names = wp('foreach (GAM_Admin_Actions::all() as $n => $x) echo $n, "|", $x[0], "|", str_replace("(?P<id>\\\\d+)", "1", $x[1]), "\\n";').splitlines()
bad = []
for line in names:
    n, m, path = line.split("|")
    for who, want in ((BLOG, "gam_full_required"), (FULL, "gam_admin_required"), (None, "gam_unauthorized")):
        s, r = call(m, path, {} if m != "GET" else None, who)
        if code(r) != want and not (who is None and s == 429):
            bad.append((n, want, s, code(r)))
check(f"Blog key, full key and no key are refused on all {len(names)} routes", len(names) > 30 and not bad, bad)
wp('global $wpdb; $wpdb->query("DELETE FROM $wpdb->options WHERE option_name LIKE \'%gam_fail_%\'");')

section("Confirmation")
s, r = a("POST", "/users", {"login": "anna", "email": "anna@example.com", "role": "editor", "name": "Anna"})
check("The first request changes nothing and explains", s == 409 and code(r) == "gam_confirm_needed" and r["data"]["plan"]["role"] == "editor" and wp('echo (int) username_exists("anna");') == "0", r)
c = r["data"]["confirm"]
s, r2 = a("POST", "/users", {"login": "anna", "email": "anna@example.com", "role": "administrator", "name": "Anna", "confirm": c})
check("The code does not fit another request", s == 409 and code(r2) == "gam_confirm_needed", r2)
s, r2 = a("POST", "/users", {"login": "anna", "email": "anna@example.com", "role": "editor", "name": "Anna", "confirm": "true"})
check("Just saying true is not enough", s == 409, r2)
ADMIN2, _ = admin.create_key("Second", level="admin", confirm_admin="1")
s, r2 = call("POST", "/users", {"login": "anna", "email": "anna@example.com", "role": "editor", "name": "Anna", "confirm": c}, ADMIN2)
check("Nor another key", s == 409, r2)
old = f"{int(time.time()) - 1000}-" + c.split("-")[1]
check("Nor an old one", a("POST", "/users", {"login": "anna", "email": "anna@example.com", "role": "editor", "name": "Anna", "confirm": old})[0] == 409)
s, r = a("POST", "/users", {"login": "bob", "email": "bob@example.com", "role": "editor", "dry_run": True})
check("dry_run works too", s == 200 and r["dry_run"] and "confirm" in r and wp('echo (int) username_exists("bob");') == "0", r)

section("Users")
mails()
s, anna = a("POST", "/users", {"login": "anna", "email": "anna@example.com", "role": "editor", "name": "Anna", "confirm": c})
m = mails()
check("Confirmed: the user is made and gets a link, not a password", s == 201 and anna["roles"] == ["editor"] and any(x[0] == "anna@example.com" and "action=rp" in x[2] for x in m), (anna, m))
check("No warning email for an editor", not any("administrator account" in x[1] for x in m), m)
for name, body, want in (
    ("password in the request", {"login": "p", "email": "p@example.com", "role": "editor", "password": "x"}, "gam_no_passwords"),
    ("unknown role", {"login": "p", "email": "p@example.com", "role": "king"}, "gam_bad_role"),
    ("the automation role", {"login": "p", "email": "p@example.com", "role": "gam_automation"}, "gam_bad_role"),
    ("an email in use", {"login": "p", "email": "admin@example.com", "role": "editor"}, "gam_bad_email"),
    ("a user name in use", {"login": "admin", "email": "p@example.com", "role": "editor"}, "gam_bad_login"),
):
    s, r = a("POST", "/users", body)
    check("Refused: " + name, code(r) == want, r)
uid = anna["id"]
s, r = go("PATCH", f"/users/{uid}", {"name": "Anna B", "role": "author"})
check("Change name and role", s == 200 and r["name"] == "Anna B" and r["roles"] == ["author"], r)
s, u = call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("Undo puts both back", s == 200 and wp(f'$u=get_userdata({uid}); echo $u->display_name, implode(",",$u->roles);') == "Annaeditor", u)
check("A full key cannot undo it", call("POST", f"/undo/{u.get('change_id')}", {})[0] == 403)
mails()
s, r = a("PATCH", f"/users/{uid}", {"role": "administrator"})
check("Making an administrator comes with a warning", "warning" in r["data"]["plan"], r)
s, r = a("PATCH", f"/users/{uid}", {"role": "administrator", "confirm": r["data"]["confirm"]})
m = mails()
check("and the administrators get an email", s == 200 and any(x[0] == "admin@example.com" and "administrator account" in x[1] for x in m), (r, m))
s, r = go("PATCH", f"/users/{uid}", {"role": "editor"})
check("Another administrator can lose the role", s == 200, r)
s, r = a("PATCH", "/users/1", {"role": "editor"})
check("The last administrator cannot", s == 409 and code(r) == "gam_last_admin", r)
s, r = a("POST", "/users/1/delete", {"reassign": uid})
check("or be deleted", s == 409 and code(r) == "gam_last_admin", r)
auto = wp('echo get_user_by("login","get-aligned-manager")->ID;')
check("The automation account cannot be changed, reset or deleted", all(code(x) == "gam_self" for x in (
    a("PATCH", f"/users/{auto}", {"role": "administrator"})[1], a("POST", f"/users/{auto}/reset-password")[1], a("POST", f"/users/{auto}/delete", {"reassign": 1})[1])))
before = wp(f'echo get_userdata({uid})->user_pass;')
s, r = go("POST", f"/users/{uid}/reset-password")
m = mails()
check("Password link: emailed, old password kept", s == 200 and any("action=rp" in x[2] for x in m) and wp(f'echo get_userdata({uid})->user_pass;') == before, (r, m))
check("The link is not in the answer", "action=rp" not in json.dumps(r) and "key=" not in json.dumps(r), r)
s, r = go("POST", f"/users/{uid}/reset-password", {"lock": True})
check("lock: true ends the old password", s == 200 and wp(f'echo get_userdata({uid})->user_pass;') != before, r)
pid = wp(f'echo wp_insert_post(["post_title"=>"By Anna","post_status"=>"publish","post_author"=>{uid}]);')
s, r = a("POST", f"/users/{uid}/delete")
check("Deleting needs someone to take over the content", code(r) == "gam_missing_fields", r)
s, r = go("POST", f"/users/{uid}/delete", {"reassign": 1})
check("Delete a user, content moves", s == 200 and r["items"] >= 1 and wp(f'echo (int) (bool) get_userdata({uid}), get_post({pid})->post_author;') == "01", r)
s, u = call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("and says that it cannot be undone", code(u) == "gam_cannot_undo", u)
check("A full key does not see any of this", "anna" not in json.dumps(call("GET", "/undo?per_page=200")[1]).lower() and "anna" not in json.dumps(call("GET", "/log?limit=200")[1]).lower())
check("An administrator key does", "anna" in json.dumps(a("GET", "/undo?per_page=200")[1]).lower())

section("Settings")
s, r = a("GET", "/settings/all")
check("Read every setting", s == 200 and r["settings"]["admin_email"] == "admin@example.com" and "mailserver_pass" not in r["settings"], r)
s, r = go("PATCH", "/settings/all", {"posts_per_page": 7, "blog_public": False, "category_base": "topics"})
check("Change some", s == 200 and wp('echo get_option("posts_per_page"), get_option("blog_public"), get_option("category_base");') == "70topics", r)
s, u = call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("Undo", s == 200 and wp('echo get_option("posts_per_page"), get_option("blog_public"), get_option("category_base");') == "101", u)
mails()
s, r = go("PATCH", "/settings/all", {"admin_email": "new@example.com"})
m = mails()
check("Admin email, and the old address is told", s == 200 and any(x[0] == "admin@example.com" for x in m), (r, m))
wp('update_option("admin_email","admin@example.com");')
for name, body, want in (
    ("administrator as the default role", {"default_role": "administrator"}, "gam_bad_setting"),
    ("a site address with a password", {"home": "http://a:b@example.com"}, "gam_bad_setting"),
    ("an option from outside the list", {"active_plugins": []}, "gam_setting_not_allowed"),
):
    s, r = a("PATCH", "/settings/all", body)
    check("Refused: " + name, code(r) == want, r)
other = SITE.replace("localhost", "127.0.0.1")
s, r = go("PATCH", "/settings/all", {"home": "http://127.0.0.1:1", "siteurl": "http://127.0.0.1:1"})
check("A site address where nothing answers is put back", s == 422 and code(r) == "gam_rolled_back" and stored() == SITE + SITE, r)
s, r = go("PATCH", "/settings/all", {"home": other, "siteurl": other})
check("A site address that works is kept", s == 200 and stored() == other + other, r)
s, r = call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("Undo", s == 200 and stored() == SITE + SITE, r)

section("Settings of other plugins")
wp('''update_option("other_plugin", ["color"=>"red","smtp"=>["host"=>"mail.example.com","password"=>"hunter2"],"api_key"=>"abc123","list"=>[["name"=>"secret_token","value"=>"zzz9"]],"json"=>'{"token":"jjj","a":1}',"url"=>"https://x.example/?key=uuu&b=1","stripe"=>"sk_live_abcdefghijklmnop","on"=>true]);
update_option("other_object", (object) ["a"=>1]); add_option("other_thing","x");''')
s, r = a("GET", "/options?name=other_plugin")
t = json.dumps(r)
check("Passwords and keys are hidden, the rest is not", s == 200 and not any(x in t for x in ("hunter2", "abc123", "zzz9", "jjj", "uuu", "sk_live")) and r["value"]["color"] == "red" and r["value"]["smtp"]["host"] == "mail.example.com" and r["value"]["on"] is True, r)
s, r = go("PATCH", "/options", {"name": "other_plugin", "merge": {"color": "blue", "smtp": {"host": "smtp.example.com"}}})
check("Change a part of it", s == 200 and "hunter2" not in json.dumps(r) and wp('$o=get_option("other_plugin"); echo $o["color"],$o["smtp"]["host"],$o["smtp"]["password"],$o["api_key"];') == "bluesmtp.example.comhunter2abc123", r)
s, u = call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("Undo", s == 200 and wp('$o=get_option("other_plugin"); echo $o["color"],$o["smtp"]["host"];') == "redmail.example.com", u)
s, r = a("PATCH", "/options", {"name": "other_plugin", "merge": {"api_key": "(hidden)"}})
check("The stand-in is never saved as a password", code(r) == "gam_hidden_value", r)
check("Scripts need their switch", code(a("PATCH", "/options", {"name": "other_plugin", "merge": {"color": "<script>1</script>"}})[1]) == "gam_unsafe_html")
check("PHP code needs its switch", code(a("PATCH", "/options", {"name": "other_plugin", "merge": {"color": "<?php echo 1;"}})[1]) == "gam_theme_php_off")
check("Stored program objects are left alone", code(a("PATCH", "/options", {"name": "other_object", "merge": {"a": 2}})[1]) == "gam_not_plain")
bad = []
for n in ("gam_settings", "gam_keys", "GAM_KEYS", "gam_keys ", "g\u00e1m_keys", "active_plugins", "active_plugins ", "Active_Plugins", "wp_user_roles", "WP_USER_ROLES", "cron", "siteurl", "home", "admin_email", "default_role",
          "users_can_register", "template", "stylesheet", "uninstall_plugins", "auth_key", "mailserver_pass", "_transient_x", "_site_transient_update_plugins", "sidebars_widgets", "widget_text", "theme_mods_x", "recovery_keys", ["gam_keys"], ""):
    for body in ({"name": n, "value": "x"}, {"name": n, "value": "x", "new": True}):
        s, r = a("PATCH", "/options", body)
        if code(r) not in ("gam_off_limits", "gam_bad_name"):
            bad.append((n, s, r))
    if isinstance(n, str) and n:
        s, r = a("GET", "/options?name=" + urllib.parse.quote(n))
        if code(r) not in ("gam_off_limits", "gam_bad_name"):
            bad.append((n, "GET", r))
check("Keys, switches, roles, plugins list and other vital options are out of reach", not bad, bad[:3])
s, r = a("GET", "/options?search=other_")
check("List by name", [i["name"] for i in r["items"]] == ["other_object", "other_plugin", "other_thing"], r)
s, r = go("PATCH", "/options", {"name": "gone_plugin", "value": "x", "new": True})
check("A new setting", s == 200, r)
call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("Undo takes it away", wp('var_dump(get_option("gone_plugin"));') == "bool(false)")

s, pg = a("POST", "/content", {"type": "page", "title": "Meta page", "content": "<p>x</p>"})
wp(f'update_post_meta({pg["id"]}, "_plugin_box", ["a"=>1,"secret"=>"s3cret"]);')
s, r = a("GET", f"/content/{pg['id']}/meta")
check("Hidden fields of a page", s == 200 and any(i["name"] == "_plugin_box" and i["value"] == {"a": 1, "secret": "(hidden)"} for i in r["items"]), r)
s, r = a("PATCH", f"/content/{pg['id']}/meta", {"name": "_plugin_box", "merge": {"a": 2}})
check("Change one", s == 200 and wp(f'echo json_encode(get_post_meta({pg["id"]},"_plugin_box",true));') == '{"a":2,"secret":"s3cret"}', r)
call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("Undo", wp(f'echo json_encode(get_post_meta({pg["id"]},"_plugin_box",true));') == '{"a":1,"secret":"s3cret"}')
check("Not the fields of WordPress or page builders", all(code(a("PATCH", f"/content/{pg['id']}/meta", {"name": n, "value": "x", "new": True})[1]) == "gam_off_limits" for n in ("_wp_attached_file", "_elementor_data", "_gam_created", "_edit_lock")))

section("Other plugins' APIs")
s, r = a("GET", "/rest")
routes = [i["route"] for i in r["items"]]
check("List", "/other/v1/things" in routes and not any(x.startswith(("/wp/", "/get-aligned")) for x in routes), routes)
s, r = a("GET", "/rest?route=/other/v1/things")
check("Read, with keys hidden and without powers over users and plugins", s == 200 and r["data"] == {"color": "red", "api_key": "(hidden)", "can_users": False, "can_install": False}, r)
s, r = go("POST", "/rest", {"method": "POST", "route": "/other/v1/things", "params": {"word": "hey"}})
check("Write", s == 200 and wp('echo get_option("other_thing");') == "hey", r)
bad = [x for x in ("/wp/v2/users", "/WP/V2/users", "/wp/v2/settings", "/batch/v1", "/get-aligned-manager/v1/undo", "//wp/v2/users", "/wp-abilities/v1/abilities", "/other/../wp/v2/users", "/wp/v2/users?x=1", "/simple-jwt-login/v1/auth", "wp/v2/users", "/wp/v2/users\n")
       if code(a("POST", "/rest", {"method": "POST", "route": x})[1]) not in ("gam_off_limits", "gam_bad_route")]
check("WordPress's own API, this plugin and sign-in APIs are out of reach", not bad, bad)
check("Code snippet plugins need the PHP switch", code(a("POST", "/rest", {"method": "POST", "route": "/code-snippets/v1/snippets"})[1]) == "gam_theme_php_off")
s, r = go("POST", "/rest", {"method": "POST", "route": "/other/v1/crash"})
check("A crash is reported, not passed on", s == 502 and code(r) == "gam_plugin_error", r)
settings_before = wp('echo json_encode(get_option("gam_settings")), count(get_option("gam_keys"));')
s, r = go("POST", "/rest", {"method": "POST", "route": "/other/v1/attack"})
check("Other plugins' code cannot touch keys, switches, the last administrator or the automation account", s == 200 and r["data"] == ["refused"] * 3
      and wp('echo json_encode(get_option("gam_settings")), count(get_option("gam_keys"));') == settings_before
      and wp('echo implode(get_user_by("login","admin")->roles), implode(get_user_by("login","get-aligned-manager")->roles), (int) is_plugin_active("get-aligned-manager/get-aligned-manager.php");') == "administratorgam_automation1", r)
wp('activate_plugin("get-aligned-manager/get-aligned-manager.php");')

section("Zip files")
s, r = a("POST", "/plugins/upload", {"data": plugin()})
check("Needs the PHP switch as well", s == 403 and code(r) == "gam_theme_php_off", r)
admin.save(enabled=1, allow_full=1, allow_admin=1, allow_theme_php=1)
s, r = go("POST", "/plugins/upload", {"data": plugin()})
check("Install, not activated", s == 200 and r["plugin"] == "zip-plugin/zip-plugin.php" and r["version"] == "1.0" and wp('echo (int) is_plugin_active("zip-plugin/zip-plugin.php");') == "0", r)
s, r = a("POST", "/plugins/upload", {"data": plugin(version="2.0")})
check("Not over an installed one by accident", code(r) == "gam_installed", r)
wp('activate_plugin("zip-plugin/zip-plugin.php");')
s, r = go("POST", "/plugins/upload", {"data": plugin(version="2.0"), "replace": True})
check("Replace", s == 200 and r["old_version"] == "1.0" and wp('echo get_plugins()["zip-plugin/zip-plugin.php"]["Version"];') == "2.0", r)
s, r = go("POST", "/plugins/upload", {"data": plugin(version="3.0", code_="gam_missing_function();"), "replace": True})
check("A broken version is rolled back", s == 422 and wp('echo get_plugins()["zip-plugin/zip-plugin.php"]["Version"];') == "2.0" and page(SITE)[0] == 200, r)
for name, data, want in (
    ("path outside the folder", zipped({"evil/evil.php": "<?php\n// Plugin Name: E", "evil/../../x.php": "x"}), "gam_bad_zip"),
    ("absolute path", zipped({"/etc/x.php": "<?php\n// Plugin Name: E"}), "gam_bad_zip"),
    ("symbolic link", zipped({"evil/evil.php": "<?php\n// Plugin Name: E"}, link="evil/link"), "gam_bad_zip"),
    ("loose files", zipped({"evil.php": "<?php\n// Plugin Name: E"}), "gam_bad_zip"),
    ("no plugin inside", zipped({"evil/readme.txt": "x"}), "gam_bad_zip"),
    ("not a zip file", base64.b64encode(b"hello").decode(), "gam_bad_zip"),
    ("this plugin", plugin(folder="get-aligned-manager"), "gam_self"),
    ("this plugin under another folder", plugin(name="Get Aligned Manager", folder="other-folder"), "gam_self"),
):
    s, r = a("POST", "/plugins/upload", {"data": data, "replace": True})
    check("Refused: " + name, code(r) == want, r)
bad = [u for u in ("http://example.com/x.zip", "https://127.0.0.1/x.zip", "https://169.254.169.254/x.zip", "https://10.0.0.1/x.zip", "https://localhost/x.zip", "https://u:p@example.com/x.zip", "file:///etc/passwd", "https://[::1]/x.zip")
       if code(a("POST", "/plugins/upload", {"url": u})[1]) not in ("gam_bad_url", "gam_download_failed")]
check("Links to private addresses and plain http are refused", not bad, bad)
s, r = go("POST", "/themes/upload", {"data": zipped({"zip-theme/style.css": "/*\nTheme Name: Zip Theme\nVersion: 1.0\n*/", "zip-theme/index.php": "<?php"})})
check("Theme from a zip file", s == 200 and r["theme"] == "zip-theme", r)
s, r = a("POST", "/plugins/delete", {"plugin": "zip-plugin/zip-plugin.php"})
check("An active plugin is not deleted", code(r) == "gam_active", r)
wp('deactivate_plugins("zip-plugin/zip-plugin.php");')
s, r = go("POST", "/plugins/delete", {"plugin": "zip-plugin/zip-plugin.php"})
check("Delete a plugin", s == 200 and not os.path.exists(os.path.join(CONTENT, "plugins", "zip-plugin")), r)
check("Never this one", code(a("POST", "/plugins/delete", {"plugin": "get-aligned-manager/get-aligned-manager.php"})[1]) == "gam_self")
check("Not a theme in use, nor its parent", all(code(a("POST", "/themes/delete", {"theme": t})[1]) == "gam_active" for t in ("classic-child", "twentytwentyone")))
s, r = go("POST", "/themes/delete", {"theme": "zip-theme"})
check("Delete a theme", s == 200 and not os.path.exists(os.path.join(themes, "zip-theme")), r)
admin.save(enabled=1, allow_full=1, allow_admin=1)

section("Deleting for good")
s, r = go("POST", f"/content/{pg['id']}/delete")
check("Page", s == 200 and wp(f'var_dump(get_post({pg["id"]}));') == "NULL", r)
front = wp('$p=wp_insert_post(["post_type"=>"page","post_title"=>"Front","post_status"=>"publish"]); update_option("show_on_front","page"); update_option("page_on_front",$p); echo $p;')
check("Not the homepage", code(a("POST", f"/content/{front}/delete")[1]) == "gam_is_front")
wp('update_option("show_on_front","posts"); update_option("page_on_front",0);')
mid = wp('require_once ABSPATH."wp-admin/includes/image.php"; $u=wp_upload_bits("photo-1.png",null,base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==")); $a=wp_insert_attachment(["post_mime_type"=>"image/png","post_title"=>"p"],$u["file"]); wp_insert_post(["post_title"=>"Uses it","post_status"=>"publish","post_content"=>"<img src=\'".$u["url"]."\'>"]); echo $a;')
s, r = a("POST", f"/library/{mid}/delete")
check("Media: says where it is used", len(r["data"]["plan"]["used_on"]) == 1, r)
s, r = a("POST", f"/library/{mid}/delete", {"confirm": r["data"]["confirm"]})
check("Media", s == 200 and wp(f'var_dump(get_post({mid}));') == "NULL", r)
tid = wp('$t=wp_insert_term("Old","category"); echo $t["term_id"];')
check("Category", go("POST", f"/terms/{tid}/delete")[0] == 200 and wp(f'echo (int) (bool) term_exists({tid});') == "0")
check("Not the default category", code(a("POST", "/terms/1/delete")[1]) == "gam_needed")
nav = wp('echo wp_create_nav_menu("Old menu");')
check("Menu", go("POST", f"/menus/{nav}/delete")[0] == 200 and wp(f'echo (int) (bool) wp_get_nav_menu_object({nav});') == "0")

section("Comments")
cid = wp(f'echo wp_insert_comment(["comment_post_ID"=>{pid},"comment_content"=>"Nice","comment_author"=>"Visitor","comment_approved"=>0]);')
s, r = a("GET", "/comments?status=hold")
check("List", s == 200 and [i["id"] for i in r["items"]] == [int(cid)], r)
s, r = a("PATCH", f"/comments/{cid}", {"status": "approve"})
check("Approve", s == 200 and r["status"] == "approve", r)
s, u = call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("Undo", s == 200 and wp(f'echo get_comment({cid})->comment_approved;') == "0", u)
check("No scripts", code(a("POST", "/comments", {"parent": int(cid), "content": "<script>1</script>"})[1]) == "gam_unsafe_html")
s, r = a("POST", "/comments", {"parent": int(cid), "content": "Thanks!"})
check("Reply", s == 201 and r["parent"] == int(cid) and r["post"] == int(pid), r)
check("Delete", go("POST", f"/comments/{r['id']}/delete")[0] == 200 and wp(f'var_dump(get_comment({r["id"]}));') == "NULL")

section("Widgets and Customizer")
s, r = a("GET", "/widgets")
areas = [i for i in r["items"] if i["in_use"]]
check("Read widgets", s == 200 and areas and "block" in r["types"], r)
area, had = areas[0]["sidebar"], [i["id"] for i in areas[0]["items"]]
s, r = a("PATCH", "/widgets", {"sidebar": area, "items": [{"type": "text", "settings": {"title": "Hours", "text": "<p>Mon to Fri</p>", "filter": True, "visual": True}}] + [{"id": i} for i in had[:1]]})
check("Add one, keep one", s == 200 and r["items"][1:] == had[:1] and r["now_inactive"] == had[1:], r)
check("It shows on the site", "Mon to Fri" in page(SITE + f"/?p={pid}")[1])
s, w = a("PATCH", "/widgets", {"sidebar": area, "items": [{"id": r["items"][0], "settings": {"title": "Open"}}] + [{"id": i} for i in had[:1]]})
check("Change a setting, keep the others", s == 200 and any(x["settings"].get("title") == "Open" and "Mon" in x["settings"].get("text", "") for i in a("GET", "/widgets")[1]["items"] for x in i["items"]), w)
check("No scripts", code(a("PATCH", "/widgets", {"sidebar": area, "items": [{"type": "text", "settings": {"text": "<script>1</script>"}}]})[1]) == "gam_unsafe_html")
call("POST", f"/undo/{w['change_id']}", {}, ADMIN)
s, u = call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("Undo", s == 200 and [[x["id"] for x in i["items"]] for i in a("GET", "/widgets")[1]["items"] if i["sidebar"] == area] == [had] and "Mon to Fri" not in page(SITE + f"/?p={pid}")[1], u)
s, r = a("GET", "/customizer")
check("Read Customizer settings, from the theme itself", s == 200 and any(i["name"] == "background_color" for i in r["items"]), r)
s, r = a("GET", "/customizer?search=background_color")
check("Search them", s == 200 and [i["name"] for i in r["items"]] == ["background_color"], r)
s, r = a("PATCH", "/customizer", {"settings": {"background_color": "112233", "display_title_and_tagline": False}})
check("Change them", s == 200 and wp('echo get_theme_mod("background_color");') == "112233", r)
s, u = call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("Undo", s == 200 and wp('var_dump(get_theme_mod("background_color"));') == "bool(false)", u)
check("Unknown settings are refused", code(a("PATCH", "/customizer", {"settings": {"nope": 1}})[1]) == "gam_bad_setting")

section("Scheduled events")
wp('wp_schedule_event(time()+5000,"daily","other_event",["hello"]); wp_schedule_single_event(time()+5000,"gam_test_event",["x"]);')
s, r = a("GET", "/cron")
e = [i for i in r["items"] if i["hook"] == "other_event"][0]
check("List", s == 200 and e["recurrence"] == "daily" and e["args"] == ["hello"], e)
s, r = go("POST", "/cron/run", {"hook": "other_event", "id": e["id"]})
check("Run now, signed out as WordPress does it", s == 200 and wp('echo get_option("other_ran");') == "hello as 0", r)
s, r = a("PATCH", "/cron", {"hook": "other_event", "id": e["id"], "remove": True})
check("Take off", s == 200 and wp('var_dump(wp_next_scheduled("other_event",["hello"]));') == "bool(false)", r)
s, u = call("POST", f"/undo/{r['change_id']}", {}, ADMIN)
check("Undo", s == 200 and wp('echo wp_get_schedule("other_event",["hello"]);') == "daily", u)
check("This plugin's own events are out of reach", all(code(x) == "gam_off_limits" for x in (a("PATCH", "/cron", {"hook": "gam_daily_prune", "remove": True})[1], a("POST", "/cron/run", {"hook": "gam_test_event"})[1])))

section("Export and import")
wp('$p=wp_insert_post(["post_type"=>"page","post_title"=>"Export me","post_status"=>"publish","post_password"=>"pagepass","post_content"=>"<p>Hello export</p>"]); update_post_meta($p,"api_key","metakey1"); wp_insert_post(["post_type"=>"page","post_title"=>"With script","post_status"=>"publish"]); global $wpdb; $wpdb->update($wpdb->posts,["post_content"=>"<script>1</script>"],["post_title"=>"With script"]);')
s, r = a("GET", "/export?type=page")
check("Export without passwords and keys", s == 200 and "Hello export" in r["content"] and "pagepass" not in r["content"] and "metakey1" not in r["content"], str(r)[:400])
xml = r["content"]
s, r = a("POST", "/import", {"content": xml})
check("Import skips what is already there", s == 422 and "already exists" in r["message"], r)
wp('foreach (get_posts(["post_type"=>"page","title"=>"Export me","numberposts"=>-1]) as $p) wp_delete_post($p->ID, true);')
s, r = go("POST", "/import", {"content": xml})
made = [i for i in r.get("items", []) if i["title"] == "Export me"]
check("Import as drafts; unsafe items are skipped and named", s == 200 and made and wp(f'echo get_post({made[0]["id"]})->post_status;') == "draft" and any("With script" in x for x in r["skipped"]), r)
s, r = a("POST", "/import", {"content": '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><rss>&e;</rss>'})
check("No tricks with XML", code(r) == "gam_bad_file", r)

section("Switching off, and wp-admin")
admin.save(enabled=1, allow_full=1)
check("The switch works at once", code(a("GET", "/users")[1]) == "gam_admin_off")
check("and the key still works as a full key", a("GET", "/content?type=page")[0] == 200)
s, r = call("POST", f"/undo/{u['change_id']}", {}, ADMIN)
check("Undo of administrator changes stops too", s == 403, r)
check("A key still cannot use WordPress's own API", call("GET", SITE + "/wp-json/wp/v2/users/me", None, ADMIN)[0] == 401)
log = admin.settings()
check("Everything is in the log in wp-admin", "user.delete" in log or "cron.update" in log)
finish()
