# Updating from an older release. The site must have been made with the OLD plugin (see README.md).
# WordPress's own background updater installs the version in this repository, from a pretend GitHub release.
import json, os, subprocess, sys, time, urllib.error, urllib.request, zipfile

SITE, PATH = os.environ["GAM_URL"], os.environ["WP_PATH"]
KEY = open(os.environ["GAM_KEY_FILE"]).read().strip()
WP = [os.environ.get("PHP", "php"), os.environ["WP_CLI"], "--allow-root", "--path=" + PATH]
REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
results = []


def wp(code):
    r = subprocess.run(WP + ["eval", code], capture_output=True, text=True)
    return (r.stdout + ("" if r.returncode == 0 else r.stderr[:800])).strip()


def call(method, path, body=None):
    req = urllib.request.Request(SITE + "/wp-json/get-aligned-manager/v1" + path, data=json.dumps(body).encode() if body is not None else None, method=method,
                                 headers={"Content-Type": "application/json", "X-GAM-Key": KEY})
    try:
        with urllib.request.urlopen(req, timeout=120) as r:
            return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read())


def check(name, cond, detail=""):
    results.append(bool(cond))
    print(("PASS " if cond else "FAIL ") + name + ("" if cond else "  -> " + str(detail)[:900]), flush=True)


new = [l.split(":")[1].strip() for l in open(REPO + "/get-aligned-manager/get-aligned-manager.php") if "Version:" in l][0]
old = wp("echo GAM_VERSION;")
check(f"The site starts on an older version ({old}, new is {new})", old != new, old)
wp('update_option("gam_settings", array_merge(GAM_Settings::all(), ["daily_post_limit"=>7,"publish_mode"=>"draft"]));')
s, r = call("POST", "/posts", {"title": "Before the update", "content": "<p>x</p>"})
check("The old version works", s == 201, r)
post = r["id"]
state = 'echo md5(json_encode([get_option("gam_keys")[array_key_first(get_option("gam_keys"))]["hash"], get_role("gam_automation")->capabilities, get_user_by("login","get-aligned-manager")->ID]));'
before, settings, status = wp(state), json.loads(wp('echo json_encode(get_option("gam_settings"));')), call("GET", "/status")[1]
check("Old keys have no level", "level" not in json.loads(wp('echo json_encode(current(get_option("gam_keys")));')))

up = os.path.join(PATH, "wp-content", "uploads")
os.makedirs(up, exist_ok=True)
with zipfile.ZipFile(up + "/get-aligned-manager.zip", "w", zipfile.ZIP_DEFLATED) as z:
    for d, _, files in os.walk(REPO + "/get-aligned-manager"):
        for f in files:
            z.write(os.path.join(d, f), os.path.relpath(os.path.join(d, f), REPO))
json.dump({"tag_name": "v" + new, "assets": [{"name": "get-aligned-manager.zip", "browser_download_url": SITE + "/wp-content/uploads/get-aligned-manager.zip"}]}, open(up + "/release.json", "w"))
open(PATH + "/wp-content/mu-plugins/release.php", "w").write(f"<?php add_filter('gam_update_api_url', function () {{ return '{SITE}/wp-content/uploads/release.json'; }}); add_filter('gam_update_allow_any_host', '__return_true'); add_filter('pre_wp_mail', '__return_true');")
wp('GAM_Updater::check_now();')
wp('delete_option("auto_updater.lock"); delete_transient("doing_cron"); wp_clear_scheduled_hook("wp_maybe_auto_update"); wp_schedule_single_event(time() - 5, "wp_maybe_auto_update");')
time.sleep(3)  # PHP caches files for two seconds.
out = urllib.request.urlopen(SITE + "/wp-cron.php", timeout=120).read()
got = wp("echo GAM_VERSION;")
check("The background updater installed the new version", got == new, (got, out))
check("The plugin is still active", wp('echo json_encode(is_plugin_active("get-aligned-manager/get-aligned-manager.php"));') == "true")

s, r = call("GET", "/status")
check("The old key still works, and /status is the same", s == 200 and {**r, "plugin_version": 0} == {**status, "plugin_version": 0}, r)
check("The old key is a blog key", wp('echo GAM_Keys::level(current(get_option("gam_keys")));') == "blog")
check("Key hash, role and automation user are unchanged", wp(state) == before)
now = json.loads(wp('echo json_encode(GAM_Settings::all());'))
check("Settings are kept", all(now[k] == v for k, v in settings.items()), now)
check("Full access, scripts and PHP edits are off", not (now["allow_full"] or now["allow_scripts"] or now["allow_theme_php"]), now)
for m, p in (("GET", "/content"), ("POST", "/content"), ("POST", "/plugins/install"), ("PUT", "/themes/files"), ("PATCH", "/settings")):
    s, r = call(m, p, {"title": "x"} if m != "GET" else None)
    check(f"The old key is refused on {m} {p}", s == 403 and r["code"] == "gam_full_required", r)
wp('update_option("gam_settings", array_merge(GAM_Settings::all(), ["allow_full"=>true]));')
s, r = call("GET", "/content")
check("... also after full access is switched on for the site", s == 403 and r["code"] == "gam_full_required", r)
s, r = call("PATCH", f"/posts/{post}", {"title": "After the update"})
check("The old key can still edit its own post", s == 200 and r["title"] == "After the update", r)
s, r = call("PATCH", "/posts/1", {"title": "x"})
check("... and nobody else's", s == 403, r)
check("The undo table was made", wp('global $wpdb; echo $wpdb->query("SELECT * FROM " . GAM_Changes::table());') == "0")

print(f"\n{sum(results)}/{len(results)} passed")
sys.exit(0 if all(results) else 1)
