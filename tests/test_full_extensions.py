# Full access keys: plugins, themes and theme files. Run on a fresh site made by make-site.sh; see README.md.
from full_common import *


def constant(name, on):
    subprocess.run(WP + ["config"] + (["set", name, "true", "--raw"] if on else ["delete", name]), capture_output=True)
    time.sleep(3)  # PHP caches wp-config.php for two seconds.


setting(allow_full=True)

# ---------------------------------------------------------------- plugins
section("Plugins")
s, r = call("GET", "/plugins")
check("List plugins", s == 200 and any(x["plugin"].startswith("get-aligned-manager/") and not x["editable"] for x in r["items"]), r)
s, r = call("POST", "/plugins/install", {"slug": "good-plugin", "dry_run": True})
check("Install dry run", s == 200 and r["dry_run"] and not os.path.exists(CONTENT + "/plugins/good-plugin"), r)
s, r = call("POST", "/plugins/install", {"slug": "good-plugin"})
check("Install from WordPress.org", s == 201 and r["plugin"] == "good-plugin/good-plugin.php" and r["active"] is False, r)
s, u = undo(r)
check("An install is plainly marked as not undoable", s == 409 and "cannot be undone" in u["message"], u)
for slug in ("https://evil.example/x.zip", "../evil", "Good-Plugin", "a/b", "", "get-aligned-manager", "evil-host", "no-such-plugin"):
    s, r = call("POST", "/plugins/install", {"slug": slug})
    check(f"Install refused: {slug!r}", s in (400, 403, 404, 502), r)
gp = "good-plugin/good-plugin.php"
s, r = call("POST", "/plugins/activate", {"plugin": gp})
check("Activate, with the site checked", s == 200 and r["health"]["status"] == "ok" and wp(f'echo json_encode(is_plugin_active("{gp}"));') == "true", r)
s, r = call("GET", "/plugins?refresh=1")
check("Updates are listed", [x["update"] for x in r["items"] if x["plugin"] == gp] == ["2.0"], r)
s, r = call("POST", "/plugins/update", {"plugin": gp, "dry_run": True})
check("Update dry run", s == 200 and r["old_version"] == "1.0" and "Version: 1.0" in open(CONTENT + "/plugins/" + gp).read(), r)
s, r = call("POST", "/plugins/update", {"plugin": gp})
check("Update a plugin; it stays active", s == 200 and r["old_version"] == "1.0" and r["new_version"] == "2.0" and r["active"], r)
s, u = undo(r)
check("An update is not undoable; the old version is recorded", s == 409 and "1.0" in u["message"], u)
s, r = call("POST", "/plugins/update", {"plugin": gp})
check("No update waiting -> 409", s == 409, r)
s, r = call("POST", "/plugins/deactivate", {"plugin": gp})
check("Deactivate", s == 200 and wp(f'echo json_encode(is_plugin_active("{gp}"));') == "false", r)
s, u = undo(r)
check("Undo a deactivation", s == 200 and wp(f'echo json_encode(is_plugin_active("{gp}"));') == "true", u)
me = "get-aligned-manager/get-aligned-manager.php"
for p in ("deactivate", "update", "activate"):
    s, r = call("POST", "/plugins/" + p, {"plugin": me})
    check(f"Get Aligned Manager itself is protected: {p}", s == 403 and code(r) == "gam_self", r)
for f in ("../../wp-config.php", "good-plugin/../get-aligned-manager/get-aligned-manager.php", "./get-aligned-manager/get-aligned-manager.php", "GET-ALIGNED-MANAGER/get-aligned-manager.php"):
    s, r = call("POST", "/plugins/deactivate", {"plugin": f})
    check(f"Plugin path trick refused: {f}", s in (403, 404), r)
check("Get Aligned Manager is still active", wp(f'echo json_encode(is_plugin_active("{me}"));') == "true")

for slug in ("crash-on-load", "crash-on-front"):
    call("POST", "/plugins/install", {"slug": slug})
    s, r = call("POST", "/plugins/activate", {"plugin": f"{slug}/{slug}.php"})
    check(f"A plugin that breaks the site is switched off again: {slug}", s == 422 and r["data"]["rolled_back"] and wp(f'echo json_encode(is_plugin_active("{slug}/{slug}.php"));') == "false" and page(SITE + "/")[0] == 200, r)
s, _ = call("POST", "/plugins/install", {"slug": "broken-update"})
call("POST", "/plugins/activate", {"plugin": "broken-update/broken-update.php"})
call("GET", "/plugins?refresh=1")
s, r = call("POST", "/plugins/update", {"plugin": "broken-update/broken-update.php"})
check("An update that breaks the site is rolled back to the old version", s == 422 and code(r) == "gam_rolled_back" and "Version: 1.0" in open(CONTENT + "/plugins/broken-update/broken-update.php").read() and page(SITE + "/")[0] == 200, r)
check("... the plugin is still active and no backup is left behind", wp('echo json_encode(is_plugin_active("broken-update/broken-update.php"));') == "true" and not [x for x in os.listdir(CONTENT + "/upgrade-temp-backup") if x.startswith("gam-")])
s, r = call("GET", "/undo")
check("The failed update is recorded as rolled back", any(x["action"] == "plugin.update" and x["status"] == "rolled_back" for x in r["items"]), r["items"][:2])

# ---------------------------------------------------------------- themes
section("Themes and theme files")
s, r = call("GET", "/themes")
check("List themes", s == 200 and any(x["theme"] == "classic-child" and x["active"] and x["files"] == "editable" for x in r["items"]), r)
s, r = call("POST", "/themes/install", {"slug": "good-theme"})
check("Install a theme from WordPress.org", s == 201, r)
call("GET", "/themes?refresh=1")
s, r = call("POST", "/themes/update", {"theme": "good-theme"})
check("Update a theme", s == 200 and r["old_version"] == "1.0" and "Version: 2.0" in open(themes + "/good-theme/style.css").read(), r)
s, r = call("POST", "/themes/activate", {"theme": "good-theme"})
check("Activate a theme", s == 200 and wp("echo get_stylesheet();") == "good-theme", r)
s, u = undo(r)
check("Undo a theme switch", s == 200 and wp("echo get_stylesheet();") == "classic-child", u)
call("POST", "/themes/install", {"slug": "broken-theme"})
s, r = call("POST", "/themes/activate", {"theme": "broken-theme"})
check("A theme that breaks the site is switched back", s == 422 and wp("echo get_stylesheet();") == "classic-child" and page(SITE + "/")[0] == 200, r)

root = themes + "/classic-child/"
s, r = call("GET", "/themes/files?theme=classic-child")
names = [x["path"] for x in r.get("items", [])]
check("List files of a child theme, without hidden files or links out of it", s == 200 and "style.css" in names and "inc/extra.txt" in names and not [n for n in names if n.startswith(("outside", "config", "."))], names)
s, r = call("GET", "/themes/files?theme=classic-child&path=style.css")
check("Read a file", s == 200 and "Template: twentytwentyone" in r["content"], r)
style = r["content"]
s, r = call("GET", "/themes/files?theme=twentytwentyone&path=style.css")
check("Files of a normal theme refused", s == 403 and code(r) == "gam_not_child_theme", r)
tricks = ["../twentytwentyone/style.css", "../../../wp-config.php", "inc/../../../../wp-config.php", "/etc/passwd", "..\\..\\wp-config.php", "outside/passwd", "outside/hosts.txt", "config.txt", ".htaccess", "inc/.user.ini",
          "style.css/../../x.php", "inc//extra.txt", "./style.css", "style.css\u0000.txt", "php://filter/x.txt", "..%2f..%2fwp-config.php", "%2e%2e/x.txt", "x.phtml", "x.php.txt", "inc", "a" * 300 + ".css", "style.css\n", "wp-config.php/x.txt", ""]
config = open(PATH + "/wp-config.php").read()
for t in tricks:
    s1, r1 = call("GET", "/themes/files?theme=classic-child&path=" + urllib.parse.quote(t)) if t else (400, {})
    s2, r2 = call("PUT", "/themes/files", {"theme": "classic-child", "path": t, "content": "x"})
    check(f"Path trick refused: {t[:40]!r}", s1 in (400, 404) and s2 == 400 and "content" not in r1, (r1, r2))
for th in ("../plugins/get-aligned-manager", "classic-child/../twentytwentyone", ["x"], ""):
    s, r = call("PUT", "/themes/files", {"theme": th, "path": "style.css", "content": "x"})
    check(f"Theme name trick refused: {th!r}", s == 404, r)
check("Nothing outside the theme was touched", config == open(PATH + "/wp-config.php").read() and not os.path.exists("/etc/hosts.txt"))
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "style.css", "content": style + "\n.x { color: red; }\n", "dry_run": True})
check("File dry run", s == 200 and r["dry_run"] and open(root + "style.css").read() == style, r)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "style.css", "content": style + "\n.x { color: red; }\n"})
check("Edit a stylesheet", s == 200 and r["health"]["status"] == "ok" and ".x {" in open(root + "style.css").read(), r)
s, u = undo(r)
check("Undo a file edit", s == 200 and open(root + "style.css").read() == style, u)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "style.css", "content": style.replace("twentytwentyone", "twentytwenty")})
check("The parent theme line is protected", s == 422, r)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "assets/new.css", "content": "a{}"})
check("Create a file in a new folder", s == 200 and r["created"] and os.path.exists(root + "assets/new.css"), r)
s, u = undo(r)
check("Undo removes the new file", s == 200 and not os.path.exists(root + "assets/new.css"), u)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "notes.txt", "content": "<?php echo 1;"})
check("PHP code in another file type refused", s == 422, r)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "functions.php", "content": "<?php\n// ok\n"})
check("PHP edits need their own switch", s == 403 and code(r) == "gam_theme_php_off", r)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "x.js", "content": "alert(1)"})
check("JavaScript edits need the scripts switch", s == 403 and code(r) == "gam_scripts_off", r)
admin.save(enabled=1, allow_full=1, allow_theme_php=1)
fn = open(root + "functions.php").read()
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "functions.php", "content": "<?php\nfunction x( {\n"})
check("PHP syntax error refused before saving", s == 422 and code(r) == "gam_syntax_error" and open(root + "functions.php").read() == fn, r)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "functions.php", "content": "<?php\ngam_missing_function();\n"})
check("A broken theme edit is rolled back", s == 422 and code(r) == "gam_rolled_back" and open(root + "functions.php").read() == fn and page(SITE + "/")[0] == 200, r)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "functions.php", "content": "<?php\nadd_action( 'wp_footer', function () { echo 'half'; exit; }, 1 );\n"})
check("An edit that cuts pages off half-way is rolled back", s == 422 and open(root + "functions.php").read() == fn, r)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "page.php", "content": "<?php\ngam_missing_function();\n"})
check("A template that only breaks pages is caught too", s == 422 and not os.path.exists(root + "page.php"), r)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "functions.php", "content": "<?php\nadd_action( 'wp_footer', function () { echo '<!-- gam-footer -->'; } );\n", "if_sha1": "0"})
check("if_sha1 protects newer edits", s == 409, r)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "functions.php", "content": "<?php\nadd_action( 'wp_footer', function () { echo '<!-- gam-footer -->'; } );\n"})
check("A good PHP edit works", s == 200 and "gam-footer" in page(SITE + "/")[1], r)
good = r
mu = os.path.join(CONTENT, "mu-plugins", "block-loopback.php")
open(mu, "w").write('<?php add_filter("pre_http_request", function($p,$a,$u){ return false!==strpos($u,"gam_check=") ? new WP_Error("x","blocked") : $p; }, 1, 3);')
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "functions.php", "content": "<?php\n// other\n"})
check("PHP edit refused when the site cannot be checked", s == 409 and code(r) == "gam_cannot_verify", r)
s, r = call("POST", "/plugins/deactivate", {"plugin": gp})
check("Other changes say clearly that they could not be checked", s == 200 and r["health"]["status"] == "unverified" and r["notes"], r)
os.remove(mu)
constant("DISALLOW_FILE_EDIT", True)
s, r = call("PUT", "/themes/files", {"theme": "classic-child", "path": "style.css", "content": style + "/* */"})
check("DISALLOW_FILE_EDIT is respected", s == 403 and code(r) == "gam_file_edit_off", r)
s, r = undo(good)
check("... also by undo", s == 403, r)
constant("DISALLOW_FILE_EDIT", False)
constant("DISALLOW_FILE_MODS", True)
for m_, p_, b_ in (("PUT", "/themes/files", {"theme": "classic-child", "path": "style.css", "content": style + "/* */"}), ("POST", "/plugins/install", {"slug": "good-plugin"}), ("POST", "/plugins/update", {"plugin": gp}), ("POST", "/themes/install", {"slug": "good-theme"}), ("POST", "/themes/update", {"theme": "good-theme"}), ("POST", "/core/update", {})):
    s, r = call(m_, p_, b_)
    check(f"DISALLOW_FILE_MODS is respected: {p_}", s == 403 and code(r) == "gam_file_mods_off", r)
constant("DISALLOW_FILE_MODS", False)

finish()
