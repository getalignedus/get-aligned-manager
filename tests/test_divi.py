# Divi 5, with sample data and a stand-in for Divi (fixtures/gam-test-divi.php). Run on a fresh site; see README.md.
from full_common import *

shutil.copy(os.path.join(os.path.dirname(os.path.abspath(__file__)), "fixtures", "gam-test-divi.php"), os.path.join(CONTENT, "mu-plugins"))
time.sleep(3)  # The test server caches PHP files for 2 seconds.
admin.save(enabled=1, allow_full=1)


def b(name, attrs=None, inner=None):
    """One block, written the way WordPress and Divi write it."""
    a = json.dumps(attrs, separators=(",", ":"), ensure_ascii=False) + " " if attrs else ""
    for x, y in (("--", "\\u002d\\u002d"), ("<", "\\u003c"), (">", "\\u003e"), ("&", "\\u0026"), ('\\"', "\\u0022")):
        a = a.replace(x, y)
    return f"<!-- wp:divi/{name} {a}/-->" if inner is None else f"<!-- wp:divi/{name} {a}-->{inner}<!-- /wp:divi/{name} -->"


def v(value):
    return {"desktop": {"value": value}}


V = {"builderVersion": "5.19.1"}
COLOR = '$variable({"type":"color","value":{"name":"gcid-brand","settings":{}}})$'
text = lambda html: b("text", {"content": {"innerContent": v(html)}, **V})
layout = lambda *modules: b("placeholder", None, b("section", {"module": {"decoration": {"background": {}}}, **V}, "\n" + b("row", V, b("column", {"module": {"advanced": {"type": v("4_4")}}, **V}, "".join(modules))) + "\n"))
original = layout(
    b("heading", {"title": {"innerContent": v("Krav \"Maga\" & more — 日本")}, "customField": {"empty": {}, "list": []}, **V}),
    text('<p>Hello <strong>there</strong> \\ back</p><p><iframe src="https://maps.example/x"></iframe></p>'),
    b("button", {"button": {"innerContent": v({"text": "Go", "linkUrl": "https://x.example/?a=1&b=2"}), "decoration": {"background": v({"color": COLOR})}}, **V}))


def raw(i):
    return wp(f'echo get_post({i})->post_content;')


def store(content, title="Made in Divi", kind="page"):
    enc = base64.b64encode(content.encode()).decode()
    return int(wp(f'kses_remove_filters(); $id = wp_insert_post(["post_type"=>"{kind}","post_status"=>"publish","post_title"=>"{title}","post_content"=>wp_slash(base64_decode("{enc}"))]); update_post_meta($id,"_et_pb_use_builder","on"); update_post_meta($id,"_et_pb_use_divi_5","on"); echo $id;'))


# ---------------------------------------------------------------- access
section("Access")
pid = store(original)
D = f"/content/{pid}/divi"
ROUTES = [("GET", D), ("PATCH", D), ("GET", "/divi/modules"), ("GET", "/divi/design"), ("PATCH", "/divi/design"), ("GET", "/divi/templates"), ("POST", "/divi/templates"), ("PATCH", "/divi/templates/1"), ("POST", "/divi/templates/1/trash")]
check("A blog key is refused on every Divi route", all(call(m, p, {} if m != "GET" else None, key=BLOG)[0] == 403 for m, p in ROUTES))
setting(allow_full=False)
check("... and a full key while full access is off", all(code(call(m, p, {} if m != "GET" else None)[1]) == "gam_full_off" for m, p in ROUTES))
setting(allow_full=True)
s, r = call("GET", "/status")
divi = [x for x in r["page_builders"] if x["id"] == "divi"]
check("/status reports Divi, its version and how it was tested", divi and divi[0]["version"] == "5.19.1" and divi[0]["editable"] and divi[0]["tested"] == "with sample data only", r["page_builders"])

# ---------------------------------------------------------------- pages
section("Pages")
s, r = call("GET", D)
modules = r["outline"][0]["children"][0]["children"][0]["children"]
check("Read a layout with its outline", s == 200 and r["content"] == original and [m["path"] for m in modules] == ["0.0.0.0", "0.0.0.1", "0.0.0.2"] and modules[1]["text"].startswith("Hello there"), r)
s, r = call("GET", D + "?path=0.0.0.2")
check("Read one module", s == 200 and r["name"] == "divi/button" and r["attrs"]["button"]["innerContent"]["desktop"]["value"]["text"] == "Go", r)
s, r = call("PATCH", f"/content/{pid}", {"content": "<p>Gone</p>"})
check("A plain content edit is refused on a Divi page", s == 409 and code(r) == "gam_builder_content" and raw(pid) == original, r)
s, r = call("PATCH", f"/content/{pid}", {"title": "New title", "seo": {"title": "SEO"}})
check("... but the title and SEO can change, and the layout stays the same", s == 200 and raw(pid) == original, r)
s, r = call("PATCH", D, {"edits": [{"op": "set", "path": "0.0.0.2", "attrs": {"button": {"innerContent": v({"text": "Book now"})}}}], "dry_run": True})
check("Dry run changes nothing", s == 200 and r["dry_run"] and r["changed"] and raw(pid) == original, r)
s, r = call("PATCH", D, {"edits": [{"op": "set", "path": "0.0.0.2", "attrs": {"button": {"innerContent": v({"text": "Book now"})}}}]})
now = raw(pid)
first = r
check("Change one setting of one module", s == 200 and '"text":"Book now"' in now and '"linkUrl":"https://x.example/?a=1\\u0026b=2"' in now, r)
check("... and every other block stays the same, byte for byte", now[:now.index("<!-- wp:divi/button")] == original[:original.index("<!-- wp:divi/button")], now)
check("... and Divi rebuilds the CSS of that page only", wp('echo json_encode(get_option("gam_test_divi_cleared"));').endswith(f"{pid}]"))
_, html = page(SITE + f"/?page_id={pid}")
check("... and it shows on the site", "Book now" in html and "maps.example" in html)
check("... and there is a revision", int(wp(f'echo count(wp_get_post_revisions({pid}));')) >= 1)
s, u = undo(first)
check("Undo puts the layout back exactly", s == 200 and raw(pid) == original, u)

s, r = call("PATCH", D, {"edits": [
    {"op": "insert", "parent": "0.0.0", "index": 1, "content": b("text", {"content": {"innerContent": v("<p>Inserted</p>")}})},
    {"op": "copy", "path": "0"},
    {"op": "remove", "path": "1.0.0.0"},
    {"op": "move", "path": "1.0.0.0", "parent": "0.0.0", "index": 0},
    {"op": "set", "path": "0.0.0.3", "attrs": {"content": {"innerContent": {"tablet": {"value": "<p>Small</p>"}}}}},
    {"op": "replace", "path": "1.0.0.1", "content": b("heading", {"title": {"innerContent": v("Replaced")}})}]})
now = raw(pid)
names = lambda o: [o["name"].split("/")[1]] + [n for c in o.get("children", []) for n in names(c)]
s2, r2 = call("GET", D + "?outline_only=1")
check("Insert, copy, remove, move, set and replace in one request", s == 200 and [names(o)[3:] for o in r2["outline"]] == [["text", "heading", "text", "text", "button"], ["text", "heading"]], [r, r2])
check("... new blocks get Divi's version number", now.count("builderVersion") == now.count("<!-- wp:divi/") - 1, now)
check("... settings inside the copied parts survive", '"customField":{"empty":{},"list":[]}' in now and '"tablet"' in now)
undo(r)

bad = {
    "a module directly in a section": {"edits": [{"op": "insert", "parent": "0", "content": text("x")}]},
    "a row at the top": {"edits": [{"op": "insert", "content": b("row", V, "")}]},
    "a section inside a column": {"edits": [{"op": "copy", "path": "0", "parent": "0.0.0"}]},
    "loose text": {"content": layout("Some loose text")},
    "a page without sections": {"edits": [{"op": "remove", "path": "0"}]},
    "an unclosed block": {"content": "<!-- wp:divi/section -->"},
    "blocks closed in the wrong order": {"content": "<!-- wp:divi/section --><!-- wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/row -->"},
    "broken JSON": {"content": '<!-- wp:divi/section {"a":} --><!-- /wp:divi/section -->'},
    "a path that does not exist": {"edits": [{"op": "remove", "path": "0.9"}]},
    "a block moved into itself": {"edits": [{"op": "move", "path": "0.0", "parent": "0.0.0"}]},
    "an unknown operation": {"edits": [{"op": "explode", "path": "0"}]},
    "content and edits together": {"content": original, "edits": []},
}
answers = {k: call("PATCH", D, body) for k, body in bad.items()}
check("Refused: " + ", ".join(bad), all(s in (400, 422) for s, _ in answers.values()) and raw(pid) == original, {k: a for k, a in answers.items() if a[0] not in (400, 422)})

section("Scripts")
evil = {
    "a script": text("<p>x</p><script>alert(1)</script>"),
    "a code module": b("code", {"content": {"innerContent": v("<script>alert(1)</script>")}, **V}),
    "an event handler": text('<img src="x" onerror="alert(1)">'),
    "a script link": b("button", {"button": {"innerContent": v({"text": "x", "linkUrl": "java\tscript:alert(1)"})}}),
    "an onclick attribute": b("text", {"module": {"decoration": {"attributes": v({"attributes": [{"id": "1", "name": "onclick", "value": "alert(1)"}]})}}}),
    "CSS that closes its style tag": b("text", {"css": v({"freeForm": "</style><script>alert(1)</script>"})}),
    "a new iframe": text('<iframe src="https://evil.example/"></iframe>'),
}
answers = {k: call("PATCH", D, {"edits": [{"op": "insert", "parent": "0.0.0", "content": x}]}) for k, x in evil.items()}
check("Refused while scripts are off: " + ", ".join(evil), all(s == 422 and code(r) == "gam_unsafe_html" for s, r in answers.values()) and raw(pid) == original, answers)
s, r = call("PATCH", D, {"edits": [{"op": "set", "path": "0.0.0.1", "attrs": {"content": {"innerContent": v('<p>Changed</p><p><iframe src="https://maps.example/x"></iframe></p>')}}}]})
check("... but a map that is already on the page can stay", s == 200 and "Changed" in raw(pid), r)
undo(r)
admin.save(enabled=1, allow_full=1, allow_scripts=1)
s, r = call("PATCH", D, {"edits": [{"op": "insert", "parent": "0.0.0", "content": evil["a code module"]}]})
check("Allowed with the scripts switch on", s == 200 and "alert(1)" in raw(pid), r)
s, back = undo(r)
admin.save(enabled=1, allow_full=1)
s, u = undo(back)
check("Undo cannot bring the script back after the switch is off", s == 403 and code(u) == "gam_scripts_off" and raw(pid) == original, u)

section("Safety")
wp('update_option("gam_test_divi_filter", 1);')
s, r = call("PATCH", D, {"edits": [{"op": "insert", "parent": "0.0.0", "content": text("<p>FILTERME</p>")}]})
check("If Divi's own filter changes the layout, the page is put back", s == 422 and code(r) == "gam_save_failed" and raw(pid) == original, r)
wp('delete_option("gam_test_divi_filter");')
wp(f'update_post_meta({pid}, "_edit_lock", time() . ":1");')
s, r = call("PATCH", D, {"edits": [{"op": "copy", "path": "0"}]})
check("Refused while someone has the page open in the editor", s == 409 and code(r) == "gam_being_edited", r)
wp(f'delete_post_meta({pid}, "_edit_lock");')
s, r = call("PATCH", D, {"edits": [{"op": "copy", "path": "0"}], "if_modified_gmt": "2001-01-01 00:00:00"})
check("Refused if the page changed since it was read", s == 409 and raw(pid) == original, r)
old = store('[et_pb_section fb_built="1"][et_pb_row][et_pb_column type="4_4"][et_pb_text]Old[/et_pb_text][/et_pb_column][/et_pb_row][/et_pb_section]', "Divi 4")
s, r = call("PATCH", f"/content/{old}/divi", {"content": original, "convert": True})
s2, r2 = call("PATCH", f"/content/{old}", {"content": "x"})
check("A Divi 4 page is not overwritten", s == 409 and s2 == 409 and "[et_pb_text]Old" in raw(old), [r, r2])
s, r = call("GET", "/content/999999/divi")
check("Unknown page: 404", s == 404, r)

section("New pages")
s, r = call("POST", "/content", {"title": "x", "content": original})
check("A Divi layout sent as plain content is refused, with the right route", s == 409 and "/divi" in r["message"], r)
s, new = call("POST", "/content", {"title": "New Divi page"})
s, r = call("PATCH", f"/content/{new['id']}/divi", {"content": layout(text("<p>Fresh</p>"))})
check("Start a layout on an empty page", s == 200 and "Fresh" in raw(new["id"]) and wp(f'echo get_post_meta({new["id"]}, "_et_pb_use_divi_5", true), get_post_meta({new["id"]}, "_et_pb_use_builder", true);') == "onon", r)
s, r = undo(r)
check("... and undo empties it again", s == 200 and raw(new["id"]) == "" and wp(f'echo get_post_meta({new["id"]}, "_et_pb_use_divi_5", true);') == "", r)
s, classic = call("POST", "/content", {"title": "Classic", "type": "post", "content": "<p>Classic text</p>"})
s, r = call("PATCH", f"/content/{classic['id']}/divi", {"content": original})
s2, r2 = call("PATCH", f"/content/{classic['id']}/divi", {"content": layout(text("<p>Now Divi</p>")), "convert": True})
check("A classic post is only replaced with convert: true", s == 409 and s2 == 200 and "Now Divi" in raw(classic["id"]), [r, r2])
s, r = undo(r2)
check("... and undo brings the classic post back", s == 200 and raw(classic["id"]) == "<p>Classic text</p>", r)
s, r = call("PATCH", f"/content/{new['id']}/divi", {"content": layout(b("hedding", {}))})
check("A module name Divi does not know gets a warning", s == 200 and "hedding" in str(r["notes"]), r)

# ---------------------------------------------------------------- design
section("Global colors, variables, fonts and presets")
wp('''et_update_option("et_global_data", serialize(["global_colors"=>["gcid-brand"=>["color"=>"#112233","label"=>"Brand","status"=>"active","order"=>"1","usedInPosts"=>[5]]],"other"=>"keep"]));
et_update_option("builder_global_presets_d5", ["module"=>["divi/button"=>["default"=>"p1","items"=>["p1"=>["id"=>"p1","name"=>"Main","type"=>"module","moduleName"=>"divi/button","version"=>"5.0","attrs"=>["a"=>1],"extra"=>"keep"]]]],"group"=>[]], false, "", "", true);''')
state = 'echo md5(serialize([get_option("et_divi"), get_option("et_divi_global_variables"), get_option("et_divi_builder_global_presets_d5")]));'
s, r = call("GET", "/divi/design")
check("Read them", s == 200 and r["colors"]["gcid-brand"]["color"] == "#112233" and r["theme_colors"] == {"gcid-primary-color": "#2ea3f2"} and r["theme_fonts"] == {"--et_global_heading_font": "Open Sans"} and r["presets"]["module"]["divi/button"]["items"] == {"p1": {"name": "Main"}}, r)
before = wp(state)
change = {"colors": {"gcid-brand": {"color": "#445566"}, "gcid-new": {"color": "rgba(0,0,0,0.5)", "label": "Shade"}},
          "variables": {"numbers": {"gvid-gap": {"label": "Gap", "value": "clamp(1rem, 2vw, 3rem)"}}},
          "theme_colors": {"gcid-primary-color": "#abcdef"}, "theme_fonts": {"--et_global_heading_font": "Roboto Slab"},
          "presets": {"module": {"divi/button": {"items": {"p2": {"name": "Ghost", "attrs": {"button": {"decoration": {"background": v({"color": COLOR})}}}}}, "default": "p2"}}}}
s, r = call("PATCH", "/divi/design", dict(change, dry_run=True))
check("Dry run changes nothing", s == 200 and wp(state) == before, r)
s, r = call("PATCH", "/divi/design", change)
saved = json.loads(wp('echo json_encode([unserialize(get_option("et_divi")["et_global_data"]), get_option("et_divi"), get_option("et_divi_global_variables"), get_option("et_divi_builder_global_presets_d5")]);'))
check("Change them all in one request", s == 200 and len(r["change_ids"]) == 4, r)
check("... colors keep their other data and Divi's storage format", saved[0]["other"] == "keep" and saved[0]["global_colors"]["gcid-brand"]["usedInPosts"] == [5] and saved[0]["global_colors"]["gcid-new"]["order"] == "2", saved[0])
check("... theme colors and fonts, variables", saved[1]["accent_color"] == "#abcdef" and saved[1]["heading_font"] == "Roboto Slab" and saved[2]["numbers"]["gvid-gap"]["value"].startswith("clamp"), saved)
check("... presets", saved[3]["module"]["divi/button"]["default"] == "p2" and saved[3]["module"]["divi/button"]["items"]["p1"]["extra"] == "keep" and saved[3]["module"]["divi/button"]["items"]["p2"]["moduleName"] == "divi/button", saved[3])
check("... and the CSS of the whole site is rebuilt", '"all"' in wp('echo json_encode(array_slice(get_option("gam_test_divi_cleared"), -1));'))
for c in reversed(list(r["change_ids"].values())):
    s, u = call("POST", f"/undo/{c}", {})
check("Undo puts all of it back", s == 200 and json.loads(wp('echo json_encode([unserialize(get_option("et_divi")["et_global_data"])["global_colors"], get_option("et_divi")["accent_color"], get_option("et_divi_global_variables"), array_keys(get_option("et_divi_builder_global_presets_d5")["module"]["divi/button"]["items"])]);'))[1:] == ["#2ea3f2", [], ["p1"]], u)
wrong = [{"colors": {"gcid-x": {"color": "red;}</style>"}}}, {"colors": {"x": {"color": "#fff"}}}, {"colors": {"gcid-primary-color": {"color": "#fff"}}}, {"variables": {"widgets": {}}},
         {"theme_fonts": {"--et_global_heading_font": "x'}</style>"}}, {"theme_colors": {"siteurl": "#fff"}}, {"presets": {"module": {"divi/button": {"items": {"p1": None}}}}},
         {"presets": {"module": {"divi/button": {"default": "nope"}}}}, {"variables": {"strings": {"gvid-x": {"label": "x", "value": "<script>alert(1)</script>"}}}}, {}]
before = wp(state)
answers = [call("PATCH", "/divi/design", w) for w in wrong]
check("Wrong colors, ids, fonts, types and scripts are refused", all(s in (400, 422) for s, _ in answers) and wp(state) == before, answers)

# ---------------------------------------------------------------- Theme Builder
section("Theme Builder")
s, r = call("GET", "/divi/templates")
check("Empty at first", s == 200 and r["items"] == [], r)
s, main = call("POST", "/divi/templates", {"title": "Whole site", "default": True, "header": {"content": layout(text("<p>Header</p>"))}, "footer": {"content": layout(text("<p>Footer</p>"))}})
check("Create the default template with a header and footer", s == 201 and main["default"] and main["enabled"] and main["header"]["layout_id"] and main["body"] == {"layout_id": 0, "enabled": True}, main)
check("... stored where Divi looks for it", wp(f'$m = get_posts(["post_type"=>"et_theme_builder"])[0]->ID; echo json_encode([get_post_meta($m, "_et_template"), get_post_type({main["header"]["layout_id"]}), get_post_meta({main["header"]["layout_id"]}, "_et_pb_use_divi_5", true)]);') == json.dumps([[str(main["id"])], "et_header_layout", "on"], separators=(",", ":")))
s, t = call("POST", "/divi/templates", {"title": "Pages", "use_on": ["singular:post_type:page:all"], "exclude_from": ["singular:post_type:page:id:5"], "body": {"content": layout(text("<p>Body</p>"))}})
check("Another template takes over the default header and footer", s == 201 and t["header"]["layout_id"] == main["header"]["layout_id"] and t["body"]["layout_id"] and t["use_on"] == ["singular:post_type:page:all"], t)
H = f"/content/{main['header']['layout_id']}/divi"
s, r = call("PATCH", H, {"edits": [{"op": "set", "path": "0.0.0.0", "attrs": {"content": {"innerContent": v("<p>New header</p>")}}}]})
check("Edit a header like a page", s == 200 and "New header" in raw(main["header"]["layout_id"]) and '"all"' in wp('echo json_encode(array_slice(get_option("gam_test_divi_cleared"), -1));'), r)
s, r = undo(r)
check("... and undo it", s == 200 and "New header" not in raw(main["header"]["layout_id"]), r)
s, r = call("PATCH", f"/divi/templates/{t['id']}", {"title": "All pages", "use_on": ["homepage"], "header": {"enabled": False}})
check("Change where it applies, and hide its header", s == 200 and r["use_on"] == ["homepage"] and r["header"]["enabled"] is False and r["title"] == "All pages", r)
s, u = undo(r)
s, r = call("GET", "/divi/templates")
check("... and undo it", [i for i in r["items"] if i["id"] == t["id"]] == [{k: t[k] for k in r["items"][0]}], r)
wrong = [{"title": "x", "default": True}, {"title": "x"}, {"title": "x", "use_on": ["singular:post_type:page:all"]}, {"title": "x", "use_on": ["a b"]}, {"title": "x", "use_on": ["404"], "header": {"layout_id": pid}}, {"title": "x", "use_on": ["404"], "body": {"content": text("x")}}, {"use_on": ["404"]}]
answers = [call("POST", "/divi/templates", w) for w in wrong]
check("Refused: second default, no place, taken place, bad condition, wrong layout, bad markup, no title", all(400 <= s < 500 for s, _ in answers) and len(call("GET", "/divi/templates")[1]["items"]) == 2, answers)
s, r = call("PATCH", f"/divi/templates/{main['id']}", {"header": {"content": layout(text("x"))}})
check("An existing header is not replaced by accident", s == 409 and code(r) == "gam_layout_exists", r)
s, r = call("POST", f"/divi/templates/{t['id']}/trash", {})
s2, r2 = call("GET", "/divi/templates")
check("Take a template out", s == 200 and [i["id"] for i in r2["items"]] == [main["id"]], [r, r2])
s, u = undo(r)
s2, r2 = call("GET", "/divi/templates")
check("... and undo puts it back", s == 200 and {i["id"]: i["use_on"] for i in r2["items"]}.get(t["id"]) == t["use_on"], [u, r2])
s, u = undo(t)
check("Undo of creating a template takes it out", s == 200 and [i["id"] for i in call("GET", "/divi/templates")[1]["items"]] == [main["id"]], u)

section("Without Divi 5")
wp('update_option("gam_test_divi4", 1);')
check("Writing is refused when Divi 5 is not active", all(code(call(m, p, x)[1]) == "gam_no_divi" for m, p, x in [("PATCH", D, {"content": original}), ("PATCH", "/divi/design", change), ("POST", "/divi/templates", {"title": "x", "default": True})]) and raw(pid) == original)
s, r = call("GET", D)
check("... reading still works", s == 200 and r["divi"] is False, r)
finish()
