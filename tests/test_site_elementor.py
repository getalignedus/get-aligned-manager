# The work an agency does on a site with real plugins: Elementor 4, ACF, Custom Post Type UI and Yoast SEO.
# Usage: on a fresh site where those four are in wp-content/plugins (not active yet). See README.md.
from full_common import *

plain_wp = wp


def wp(code):
    return re.split(r"\n?(?:PHP )?(?:Notice|Warning|Deprecated): ", plain_wp(code))[0].strip()


PLUGINS = ["elementor/elementor.php", "advanced-custom-fields/acf.php", "custom-post-type-ui/custom-post-type-ui.php", "wordpress-seo/wp-seo.php"]
EXTRA = [p for p in ("elementskit-lite/elementskit-lite.php", "redirection/redirection.php") if os.path.exists(os.path.join(CONTENT, "plugins", p))]
for p in PLUGINS + EXTRA:
    subprocess.run(WP + ["plugin", "activate", p.split("/")[0], "--quiet"], capture_output=True)
subprocess.run(WP + ["option", "update", "cptui_post_types", "--format=json", json.dumps({"service-areas": {
    "name": "service-areas", "label": "Service Areas", "singular_label": "Service Area", "public": "true", "publicly_queryable": "true", "show_ui": "true", "show_in_menu": "true", "description": "", "show_in_rest": "true",
    "has_archive": "false", "hierarchical": "true", "rewrite": "true", "rewrite_slug": "", "rewrite_withfront": "true", "query_var": "true", "capability_type": "post", "map_meta_cap": "true",
    "supports": ["title", "editor", "thumbnail", "page-attributes", "custom-fields", "revisions"], "taxonomies": [], "labels": {}}})], capture_output=True)
if os.path.isdir(os.path.join(CONTENT, "themes", "oceanwp")):
    d = os.path.join(CONTENT, "themes", "oceanwp-child")
    os.makedirs(d, exist_ok=True)
    open(os.path.join(d, "style.css"), "w").write("/*\nTheme Name: OceanWP Child\nTemplate: oceanwp\n*/\n")
    open(os.path.join(d, "functions.php"), "w").write("<?php\n")
    wp('switch_theme("oceanwp-child");')
os.makedirs(os.path.join(CONTENT, "mu-plugins"), exist_ok=True)
open(os.path.join(CONTENT, "mu-plugins", "gam-test-acf.php"), "w").write('''<?php
add_action( "acf/include_fields", function () {
	acf_add_local_field_group( array( "key" => "group_area", "title" => "Area", "location" => array( array( array( "param" => "post_type", "operator" => "==", "value" => "service-areas" ) ) ), "fields" => array(
		array( "key" => "field_city", "name" => "city", "label" => "City", "type" => "text" ),
		array( "key" => "field_size", "name" => "size", "label" => "Size", "type" => "select", "choices" => array( "s" => "Small", "l" => "Large" ) ),
		array( "key" => "field_info", "name" => "info", "label" => "Info", "type" => "group", "sub_fields" => array( array( "key" => "field_zip", "name" => "zip", "label" => "ZIP", "type" => "text" ) ) ),
	) ) );
} );
''')
time.sleep(3)
wp('flush_rewrite_rules(); update_option("elementor_cpt_support", ["page","post","service-areas"]);')
for _ in range(8):  # New plugins send the first visits to wp-admin to their welcome screens.
    if "gam_settings_group" in admin.settings():
        break
admin.save(enabled=1, allow_full=1)
s, st = call("GET", "/status")
el = [b for b in st["page_builders"] if b["id"] == "elementor"]
check("All plugins run together", s == 200 and el and "yoast" in st["seo_plugins"], st)
print("Elementor " + el[0]["version"] + ", theme " + st["theme"] + ", also " + ", ".join(EXTRA))


def widget(i, kind, **settings):
    return {"id": i, "elType": "widget", "widgetType": kind, "settings": settings, "elements": []}


def typed(kind, value):
    return {"$$type": kind, "value": value}


def raw(i):
    return wp(f'echo get_post_meta({i}, "_elementor_data", true);')


def elements(i):
    """Every element of a page by id, without its children."""
    out = {}

    def walk(items):
        for e in items:
            out[e["id"]] = {k: v for k, v in e.items() if k != "elements"}
            walk(e["elements"])
    walk(json.loads(raw(i)))
    return out


def elementor_page(title, kind, elements_, library=None):
    """Saved by Elementor itself, as its editor does."""
    enc = base64.b64encode(json.dumps(elements_).encode()).decode()
    make = f'create("{library}", ["post_title"=>"{title}","post_status"=>"publish"])' if library else f'get(wp_insert_post(["post_type"=>"{kind}","post_title"=>"{title}","post_status"=>"publish"]))'
    r = plain_wp(f'wp_set_current_user(1); $d = \\Elementor\\Plugin::$instance->documents->{make}; $d->set_is_built_with_elementor(true); $d->save(["elements"=>json_decode(base64_decode("{enc}"), true), "settings"=>["custom_css"=>""]]); echo "[[", $d->get_main_id(), "]]";')
    return int(re.search(r"\[\[(\d+)\]\]", r).group(1))


def shown(i):
    _, html = page(SITE + f"/?p={i}")
    return html


style = {"e-aaaaa10-1111111": {"id": "e-aaaaa10-1111111", "label": "local", "type": "class", "variants": [{"meta": {"breakpoint": "desktop", "state": None}, "props": {"color": typed("color", "#123456")}, "custom_css": None}]}}
BODY = [
    {"id": "aaaaaa1", "elType": "container", "isInner": False, "settings": {"css_classes": "hero dark", "background_background": "classic", "background_color": "#112233"}, "elements": [
        widget("aaaaaa2", "heading", title="Plumber in Denver", _css_classes="city-title big"),
        widget("aaaaaa3", "text-editor", editor='<p>Areas: <a href="https://x.example/denver/">Denver</a></p><p>Rebate: $50 off</p>', _element_id="rebate"),
        widget("aaaaaa4", "html", html="<iframe src=\"https://maps.example/x\"></iframe><script>var gam=1;</script>")]},
    {"id": "aaaaaa5", "elType": "container", "isInner": False, "settings": {"css_classes": "offers"}, "elements": [widget("aaaaaa6", "heading", title="Offers"), widget("aaaaaa7", "button", text="Call", link={"url": "tel:1", "is_external": "", "nofollow": "", "custom_attributes": ""}, size="md")]},
    {"id": "aaaaaa9", "elType": "e-div-block", "settings": {"classes": typed("classes", [])}, "elements": [
        {"id": "aaaaa10", "elType": "widget", "widgetType": "e-heading", "settings": {"title": typed("escaped-html", "Atomic title"), "classes": typed("classes", ["e-aaaaa10-1111111"]), "tag": typed("string", "h3"),
         "attributes": typed("attributes", [typed("key-value", {"key": typed("string", "onfocus"), "value": typed("string", "gam()")})])}, "styles": style, "elements": []}]},
]

# ---------------------------------------------------------------- 1. weekly blog
section("1. Weekly blog")
wp('wp_insert_user(["user_login"=>"jane","user_pass"=>"x","user_email"=>"jane@example.com","display_name"=>"Jane Writer","role"=>"author"]); wp_insert_user(["user_login"=>"sub","user_pass"=>"x","user_email"=>"sub@example.com","display_name"=>"Only Reads","role"=>"subscriber"]);')
s, r = call("GET", "/authors")
jane = [a["id"] for a in r["items"] if a["name"] == "Jane Writer"]
check("List authors: only IDs and names, only people who write", s == 200 and jane and "Only Reads" not in str(r) and all(set(a) == {"id", "name"} for a in r["items"]) and "@" not in str(r), r)
png = base64.b64encode(base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==")).decode()
img = int(wp(f'$f = wp_upload_bits("t.png", null, base64_decode("{png}")); $i = wp_insert_attachment(["post_mime_type"=>"image/png","post_title"=>"t"], $f["file"]); echo $i;'))
cat = int(wp('echo get_term_by("name", "Krav Maga", "category")->term_id;'))
s, post = call("POST", "/content", {"type": "post", "title": "Weekly post", "content": "<p>News</p>", "status": "future", "date": "2032-03-01T09:00:00Z", "author": jane[0], "categories": [cat], "featured_media": img,
                                    "seo": {"title": "SEO title", "description": "SEO text", "focus_keyword": "plumber denver"}})
check("Schedule a post with author, category, image and SEO", s == 201 and post["status"] == "future" and post["author"] == jane[0] and post["categories"] == [cat] and post["featured_media"] == img, post)
yoast = wp(f'$m = YoastSEO()->meta->for_post({post["id"]}); echo json_encode([get_post_meta({post["id"]}, "_yoast_wpseo_focuskw", true), get_post_meta({post["id"]}, "_yoast_wpseo_metadesc", true), $GLOBALS["wpdb"]->get_var("SELECT title FROM {{$GLOBALS["wpdb"]->prefix}}yoast_indexable WHERE object_type=\'post\' AND object_id={post["id"]}")]);')
check("... and the real Yoast SEO has them in its own index", yoast == '["plumber denver","SEO text","SEO title"]', yoast)
s, r = call("PATCH", f"/content/{post['id']}", {"author": 999999})
s2, r2 = call("PATCH", f"/content/{post['id']}", {"author": int(wp('echo get_user_by("login","sub")->ID;'))})
check("Someone who cannot write cannot be the author", s == 400 and s2 == 400, [r, r2])
old_html = "Old   text without paragraphs & a \"quote\".\n\n<b>Water heaters</b> last long.\n<IMG src='/a.png' ALT=x>\n\n[gallery ids=\"1\"]\n\n<iframe src=\"https://maps.example/old\"></iframe>\n\nThe end."
enc = base64.b64encode(old_html.encode()).decode()
old = int(wp(f'kses_remove_filters(); echo wp_insert_post(["post_type"=>"post","post_status"=>"publish","post_title"=>"Old post","post_content"=>wp_slash(base64_decode("{enc}"))]);'))
link = '<b><a href="https://x.example/heaters/">Water heaters</a></b>'
s, r = call("PATCH", f"/content/{old}", {"replace": [{"find": "<b>Water heaters</b>", "with": link}]})
check("Add a link inside an old post; everything else stays the same to the letter", s == 200 and r["content"] == old_html.replace("<b>Water heaters</b>", link), r)
check("... wrong or unclear text is refused, and so are scripts", [call("PATCH", f"/content/{old}", {"replace": [x]})[0] for x in ({"find": "nowhere", "with": "x"}, {"find": "the", "with": "x"}, {"find": "e", "with": "x"}, {"find": "The end", "with": "<script>1</script>"}, {"find": "ALT=x", "with": "onerror=alert(1)"})] == [409, 409, 409, 422, 422])
undo(r)
check("... and undo", wp(f'echo get_post({old})->post_content;') == old_html)
wp('for ($i = 0; $i < 25; $i++) wp_insert_post(["post_title"=>"Bulk $i","post_status"=>"publish"]);')
seen, n = [], 1
while True:
    s, r = call("GET", f"/content?type=post&per_page=10&page={n}")
    seen += [i["id"] for i in r["items"]]
    n += 1
    if n > r["pages"]:
        break
check("List every post page by page, scheduled ones included", len(seen) == len(set(seen)) == r["total"] >= 27 and post["id"] in seen, (len(seen), r["total"]))

# ---------------------------------------------------------------- 2. city pages
section("2. City pages")
area = elementor_page("Denver", "service-areas", BODY)
wp(f'update_field("field_city", "Denver", {area}); update_field("field_size", "s", {area}); update_field("field_info", ["zip"=>"80201"], {area}); update_post_meta({area}, "plain_field", "abc"); update_post_meta({area}, "_yoast_wpseo_title", "Denver SEO"); update_post_meta({area}, "_wp_page_template", "elementor_header_footer");')
source = raw(area)
check("Elementor saved the atomic elements too", '"e-heading"' in source and "Atomic title" in source, source[-600:])
s, r = call("GET", "/types")
check("The post type is available", "service-areas" in [t["type"] for t in r["items"]], r)
s, r = call("GET", f"/content/{area}/fields")
got = {i["name"]: (i["source"], i["value"]) for i in r["items"]}
check("Read the custom fields", s == 200 and got.get("city") == ("acf", "Denver") and got.get("plain_field") == ("wordpress", "abc") and "info_zip" not in got and not [n for n in got if n.startswith("_")], r)
s, r = call("POST", f"/content/{area}/copy", {"title": "Boulder", "dry_run": True})
check("Dry run of a copy makes nothing", s == 200 and wp('echo wp_count_posts("service-areas")->draft;') == "0", r)
s, copy = call("POST", f"/content/{area}/copy", {"title": "Boulder", "slug": "boulder", "status": "future", "date": "2032-03-01T09:00:00Z", "seo": {"title": "Boulder SEO", "description": "B", "focus_keyword": "boulder"}})
cid = copy.get("id", 0)
check("Copy an Elementor item to a scheduled new one", s == 201 and copy["type"] == "service-areas" and copy["status"] == "future" and copy["builder"] == "elementor" and copy["template"] == "elementor_header_footer" and copy["seo"]["title"] == "Boulder SEO", copy)
check("... with the same layout and custom fields", raw(cid) == source and wp(f'echo json_encode([get_field("city", {cid}), get_field("info", {cid}), get_post_meta({cid}, "plain_field", true)]);') == '["Denver",{"zip":"80201"},"abc"]')
s, r = call("PATCH", f"/content/{cid}/elementor", {"edits": [
    {"op": "set", "css_class": "city-title", "settings": {"title": "Plumber in Boulder"}},
    {"op": "replace_text", "element": "aaaaaa3", "find": '<a href="https://x.example/denver/">Denver</a>', "with": '<a href="https://x.example/boulder/">Boulder</a>'},
    {"op": "replace_text", "element": "aaaaa10", "find": "Atomic title", "with": "Boulder title"}]})
before, after = elements(area), elements(cid)
check("Change three elements of the copy", s == 200 and sorted(r["changed"]) == ["aaaaa10", "aaaaaa2", "aaaaaa3"] and [i for i in before if before[i] != after[i]] == ["aaaaaa2", "aaaaaa3", "aaaaa10"], [r, [i for i in before if before[i] != after.get(i)]])
s, f = call("PATCH", f"/content/{cid}/fields", {"fields": {"city": "Boulder", "size": "l", "info": {"field_zip": "80301"}, "plain_field": "say \"hi\" \\ there"}})
check("Change its custom fields", s == 200 and wp(f'echo json_encode([get_field("city", {cid}), get_field("size", {cid}), get_field("info", {cid})["zip"], get_post_meta({cid}, "plain_field", true)]);') == json.dumps(["Boulder", "l", "80301", 'say "hi" \\ there'], separators=(",", ":")), f)
wrong = [{"size": "xl"}, {"_city": "x"}, {"info_zip": "x"}, {"rank_math_title": "x"}, {"ct_builder_json": "x"}, {"city": "<script>alert(1)</script>"}, {"plain_field": ["x"]}, {"_elementor_data": "[]"}, {}]
answers = [call("PATCH", f"/content/{cid}/fields", {"fields": w}) for w in wrong]
check("Wrong choices, hidden fields, builder data and scripts are refused", all(s in (400, 422) for s, _ in answers), answers)
s, r = undo(f)
check("Undo puts the fields back", s == 200 and wp(f'echo json_encode([get_field("city", {cid}), get_field("size", {cid}), get_field("info", {cid})["zip"], get_post_meta({cid}, "plain_field", true)]);') == '["Denver","s","80201","abc"]', r)
s, r = call("PATCH", f"/content/{cid}", {"status": "publish", "parent": area})
html = shown(cid)
check("Publish it: the new text shows, the old does not", s == 200 and r["parent"] == area and "Plumber in Boulder" in html and "Boulder title" in html and "Plumber in Denver" not in html and "maps.example" in html, r)
other = wp('$i = wp_insert_post(["post_type"=>"page","post_title"=>"SiteOrigin page","post_content"=>"x"]); update_post_meta($i, "panels_data", ["widgets" => []]); echo $i;')
s, r = call("POST", f"/content/{other}/copy", {"title": "SiteOrigin copy"})
check("A page of a builder that is not supported is not copied", s == 409 and code(r) == "gam_builder_content", r)
check("The original is untouched", raw(area) == source)

# ---------------------------------------------------------------- 3. rebates
section("3. Monthly rebates")
pid = elementor_page("Rebates", "page", BODY)
E = f"/content/{pid}/elementor"
original = raw(pid)
first = elements(pid)
wp(f'update_post_meta({pid}, "_elementor_data_last_editor", 1);')
s, r = call("GET", E + "?outline_only=1")
check("Outline of a page", s == 200 and [e["id"] for e in r["outline"]] == ["aaaaaa1", "aaaaaa5", "aaaaaa9"] and r["outline"][0]["children"][0]["text"] == "Plumber in Denver", r)
s, r = call("GET", E + "?css_id=rebate")
check("Find a widget by its CSS ID", s == 200 and [m["id"] for m in r["matches"]] == ["aaaaaa3"] and r["matches"][0]["inside"] == ["aaaaaa1"] and "$50" in r["matches"][0]["element"]["settings"]["editor"], r)
finds = {"css_class=offers": ["aaaaaa5"], "css_class=big": ["aaaaaa2"], "widget=heading": ["aaaaaa2", "aaaaaa6"], "text=rebate:": ["aaaaaa3"], "element=aaaaaa7": ["aaaaaa7"], "css_class=nope": []}
check("... by class, type, text or element ID", all([m["id"] for m in call("GET", E + "?" + q)[1]["matches"]] == ids for q, ids in finds.items()))
s, r = call("PATCH", E, {"edits": [{"op": "replace_text", "css_id": "rebate", "find": "$50 off", "with": "$75 off"}], "dry_run": True})
check("Dry run changes nothing", s == 200 and r["changed"] == ["aaaaaa3"] and raw(pid) == original, r)
s, r = call("PATCH", E, {"edits": [{"op": "replace_text", "css_id": "rebate", "find": "$50 off", "with": "$75 off"}]})
one = r
check("Change only that widget's text; the rest is the same to the letter", s == 200 and raw(pid) == original.replace("$50 off", "$75 off"), r)
html = shown(pid)
check("... and it shows on the site", "$75 off" in html and "$50 off" not in html and "var gam=1" in html)
check("... and Elementor still trusts what an administrator added elsewhere on the page", "onfocus" in raw(pid) and wp(f'echo get_post_meta({pid}, "_elementor_data_last_editor", true);') == "1")
s, r = undo(one)
check("Undo gives back exactly what Elementor saved", s == 200 and raw(pid) == original and "$50 off" in shown(pid), r)
had = "var gam=1" in html and "maps.example" in original
s, r = call("PATCH", E, {"data": json.loads(original)[1:2]})
s2, u = undo(r)
check("Undo brings back maps, scripts and attributes that an administrator put there", had and s == 200 and s2 == 200 and raw(pid) == original, [r, u])
s, r = call("PATCH", E, {"edits": [{"op": "hide", "css_class": "offers"}]})
hidden = elements(pid)["aaaaaa5"]["settings"]
html = shown(pid)
check("Hide a section on every device", s == 200 and {k: v for k, v in hidden.items() if k.startswith("hide_")} == {"hide_desktop": "hidden-desktop", "hide_tablet": "hidden-tablet", "hide_mobile": "hidden-mobile"} and all(f"elementor-hidden-{d}" in html for d in ("desktop", "tablet", "mobile")), [r, hidden])
s, r = call("PATCH", E, {"edits": [{"op": "show", "css_class": "offers"}]})
check("... and show it again, back to the original", s == 200 and raw(pid) == original, r)
s, r = call("PATCH", E, {"edits": [{"op": "copy", "element": "aaaaaa9"}, {"op": "move", "element": "aaaaaa6", "parent": "aaaaaa1", "index": 0}, {"op": "remove", "element": "aaaaaa7"},
                                   {"op": "insert", "parent": "aaaaaa5", "data": widget("bbbbbb1", "button", text="New button")}, {"op": "replace", "element": "aaaaaa2", "data": widget("aaaaaa2", "heading", title="Replaced")}]})
data = json.loads(raw(pid))
twin = data[3]["elements"][0]
check("Copy, move, remove, insert and replace", s == 200 and [e["id"] for e in data[0]["elements"]] == ["aaaaaa6", "aaaaaa2", "aaaaaa3", "aaaaaa4"] and [e["id"] for e in data[1]["elements"]] == ["bbbbbb1"], r)
new_style = list(twin["styles"])[0]
check("... a copy gets new IDs, for its styles too", twin["id"] != "aaaaa10" and twin["id"] in new_style and twin["settings"]["classes"]["value"] == [new_style] and twin["styles"][new_style]["id"] == new_style, twin)
html = shown(pid)
css = html + "".join(page(u.replace("&#038;", "&"))[1] for u in re.findall(r"href=['\"]([^'\"]+/elementor/css/[^'\"]+)['\"]", html))
check("... and it all shows, styles included", "New button" in html and "Replaced" in html and len(re.findall(r"<h3[^>]*>Atomic title", html)) == 2 and new_style in css and "#123456" in css, (html.count("Atomic title"), new_style in css))
ok = wp(f'wp_set_current_user(1); $d = \\Elementor\\Plugin::$instance->documents->get({pid}); echo json_encode($d->save(["elements"=>$d->get_elements_data()]));')
check("... and Elementor can open and save the page", ok == "true", ok)
undo(r, force=True)

bad = {
    "two matches": {"op": "set", "css_class": "e-none"}, "no match": {"op": "remove", "element": "zzz"}, "no element named": {"op": "remove"}, "an ID that is used": {"op": "insert", "data": widget("aaaaaa2", "heading", title="x")},
    "into a widget": {"op": "move", "element": "aaaaaa6", "parent": "aaaaaa2"}, "into itself": {"op": "move", "element": "aaaaaa1", "parent": "aaaaaa1"}, "unknown device": {"op": "hide", "element": "aaaaaa1", "on": ["fridge"]},
    "hiding an atomic element": {"op": "hide", "element": "aaaaaa9"}, "wrong value type for an atomic element": {"op": "set", "element": "aaaaa10", "settings": {"tag": "h3"}}, "bad atomic tag": {"op": "set", "element": "aaaaa10", "settings": {"tag": typed("string", "script")}},
}
now = raw(pid)
answers = {k: call("PATCH", E, {"edits": [e]}) for k, e in bad.items()}
s, r = call("PATCH", E, {"edits": [{"op": "set", "widget": "heading", "settings": {"title": "x"}}]})
check("Refused: " + ", ".join(bad), all(400 <= x[0] < 500 for x in answers.values()) and s == 400 and raw(pid) == now, {k: a for k, a in answers.items() if not 400 <= a[0] < 500})
older = json.dumps(json.loads(now)).replace(json.dumps(typed("escaped-html", "Atomic title")), json.dumps(typed("html-v3", {"content": typed("string", "Atomic title"), "children": []})))
enc = base64.b64encode(older.encode()).decode()
wp(f'update_post_meta({pid}, "_elementor_data", wp_slash(base64_decode("{enc}")));')
s, r = call("PATCH", E, {"edits": [{"op": "replace_text", "element": "aaaaa10", "find": "Atomic title", "with": "Older title"}]})
check("Elements in the format of an older Elementor 4 can be edited", s == 200 and "html-v3" in older and elements(pid)["aaaaa10"]["settings"]["title"]["value"]["content"]["value"] == "Older title", r)
enc = base64.b64encode(now.encode()).decode()
wp(f'update_post_meta({pid}, "_elementor_data", wp_slash(base64_decode("{enc}")));')
css64 = base64.b64encode(b"</style><script>alert(1)</script>").decode()
evil = {
    "a script": {"op": "set", "element": "aaaaaa3", "settings": {"editor": "<script>alert(1)</script>"}},
    "an atomic onclick attribute": {"op": "set", "element": "aaaaa10", "settings": {"attributes": typed("attributes", [typed("key-value", {"key": typed("string", "onclick"), "value": typed("string", "alert(1)")})])}},
    "a script link": {"op": "set", "element": "aaaaaa7", "settings": {"link": {"url": "javascript:alert(1)"}}},
    "a script added through replace_text": {"op": "replace_text", "element": "aaaaaa3", "find": "Rebate", "with": "<img src=x onerror=alert(1)>"},
    "packed CSS with a script": {"op": "insert", "data": {"id": "ccccccc", "elType": "e-div-block", "settings": {}, "styles": {"e-c-1": {"id": "e-c-1", "label": "local", "type": "class", "variants": [{"meta": {"breakpoint": "desktop", "state": None}, "props": {}, "custom_css": {"raw": css64}}]}}, "elements": []}},
}
answers = {k: call("PATCH", E, {"edits": [e]}) for k, e in evil.items()}
check("Refused while scripts are off: " + ", ".join(evil), all(s == 422 and code(r) == "gam_unsafe_html" for s, r in answers.values()) and raw(pid) == now, answers)
atomic = lambda name, value: {"op": "set", "element": "aaaaa10", "settings": {"attributes": typed("attributes", [typed("key-value", {"key": typed("string", name), "value": typed("string", value)})])}}
SVG = "data:image/svg+xml;base64," + base64.b64encode(b'<svg xmlns="http://www.w3.org/2000/svg"><rect width="9" height="9"/></svg>').decode()
head = lambda **x: {"op": "set", "element": "aaaaaa2", "settings": x}
tricks = {
    "a heading's text as an attribute": (head(title="onclick"), atomic("onclick", "alert(1)")),
    "an existing attribute with another value": (head(title="steal()"), atomic("onfocus", "steal()")),
    "a harmless attribute's value under another name": (atomic("title", "alert(1)"), atomic("onclick", "alert(1)")),
    "a heading's text as packed CSS": (head(title=css64), evil["packed CSS with a script"]),
    "a picture as a link": (head(picture={"url": SVG}), {"op": "set", "element": "aaaaaa7", "settings": {"link": {"url": SVG}}}),
    "the script of an HTML widget in a text": (head(title="x"), {"op": "set", "element": "aaaaaa3", "settings": {"editor": "<script>var gam=1;</script>"}}),
}
for what, (first, then) in tricks.items():
    s, one = call("PATCH", E, {"edits": [first]})
    s2, r2 = call("PATCH", E, {"edits": [then]})
    check("Refuse " + what + ", although it is on the page", s == 200 and s2 == 422 and code(r2) == "gam_unsafe_html", [one, r2])
    undo(one, force=True)
s, r = call("PATCH", E, {"edits": [{"op": "copy", "element": "aaaaaa9"}, {"op": "copy", "element": "aaaaaa4"}, {"op": "move", "element": "aaaaaa4", "parent": "aaaaaa5", "index": 0}]})
check("Scripts and attributes of an administrator can be copied and moved", s == 200 and raw(pid).count("var gam=1") == 2 and raw(pid).count("onfocus") == 2, r)
undo(r, force=True)
wp(f'update_post_meta({pid}, "_edit_lock", time() . ":1");')
s, r = call("PATCH", E, {"edits": [{"op": "hide", "element": "aaaaaa1"}]})
check("Refused while someone has the page open in the editor", s == 409 and code(r) == "gam_being_edited", r)
wp(f'delete_post_meta({pid}, "_edit_lock");')

tid = elementor_page("Saved section", "elementor_library", BODY[:2], library="section")
s, r = call("GET", "/content?type=elementor_library")
check("Saved templates can be listed", s == 200 and tid in [i["id"] for i in r["items"]], r)
before = raw(tid)
s, r = call("PATCH", f"/content/{tid}/elementor", {"edits": [{"op": "set", "element": "aaaaaa6", "settings": {"title": "New offers"}}]})
s2, r2 = call("GET", f"/content/{tid}/elementor")
check("... read and edited", s == 200 and "New offers" in raw(tid) and r2["template_type"] == "section", [r, r2.get("template_type")])
undo(r)
check("... and undone", raw(tid) == before)
finish()
