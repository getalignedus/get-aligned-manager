# Divi 4, WPBakery and Avada, with sample data and stand-ins (fixtures/). Run on a fresh site; see README.md.
from full_common import *

for name in ("gam-test-divi.php", "gam-test-builders.php"):
    shutil.copy(os.path.join(os.path.dirname(os.path.abspath(__file__)), "fixtures", name), os.path.join(CONTENT, "mu-plugins"))
wp('update_option("gam_test_divi4", 1);')
time.sleep(3)  # The test server caches PHP files for 2 seconds.
admin.save(enabled=1, allow_full=1)
b64 = lambda t: base64.b64encode(t.encode()).decode()
packed = lambda t: b64(urllib.parse.quote(t, safe="~()*!.'"))


SVG = "data:image/svg+xml;base64," + b64('<svg xmlns="http://www.w3.org/2000/svg"><rect width="9" height="9"/></svg>')


def raw(i):
    return base64.b64decode(wp(f'echo base64_encode(get_post({i})->post_content);')).decode()


def store(content, meta="", kind="page", title="Built"):
    return int(wp(f'kses_remove_filters(); $id = wp_insert_post(["post_type"=>"{kind}","post_status"=>"publish","post_title"=>"{title}","post_content"=>wp_slash(base64_decode("{b64(content)}"))]); {meta} echo $id;'))


def edit(i, *edits, **more):
    return call("PATCH", f"/content/{i}/layout", {"edits": list(edits), **more})


def use(name):
    wp(f'update_option("gam_test_builder", "{name}");')


# ---------------------------------------------------------------- Divi 4
section("Divi 4")
S = '[et_pb_section fb_built="1" _builder_version="4.27.4" custom_padding="10px||10px|"]'
original = (S + '[et_pb_row _builder_version="4.27.4"][et_pb_column type="4_4"]'
            '[et_pb_heading title="Say %22hi%22 %91now%93" _builder_version="4.27.4" /]'
            '[et_pb_text admin_label="Intro" module_id="intro"  _builder_version="4.27.4"]<p>Hello <strong>there</strong> \\ 日本 [gallery ids="1,2"]</p>\n<iframe src="https://maps.example/x"></iframe>[/et_pb_text]'
            '[et_pb_button button_text="Go" button_url="https://x.example/?a=1&b=2" _builder_version="4.27.4"][/et_pb_button]'
            '[dipi_card title="Third party"][/dipi_card]'
            '[et_pb_code]<!-- [et_pb_line_break_holder] --><script>var a = b[0];</script>[/et_pb_code]'
            '[/et_pb_column][/et_pb_row][/et_pb_section]\n'
            '[et_pb_section global_module="77" fullwidth="on"][et_pb_fullwidth_header title="Shared"][/et_pb_fullwidth_header][/et_pb_section]')
D4 = 'update_post_meta($id,"_et_pb_use_builder","on");'
pid = store(original, D4)
L = f"/content/{pid}/layout"
check("A blog key is refused on the layout routes", all(call(m, L, {} if m == "PATCH" else None, key=BLOG)[0] == 403 for m in ("GET", "PATCH")))
setting(allow_full=False)
check("... and a full key while full access is off", all(code(call(m, L, {} if m == "PATCH" else None)[1]) == "gam_full_off" for m in ("GET", "PATCH")))
setting(allow_full=True)
s, r = call("GET", "/status")
d = [x for x in r["page_builders"] if x["id"] == "divi"][0]
check("/status says how Divi 4 can be edited and how it was tested", d["editable"] and d["tested"] == "with sample data only" and d["route"] == "/content/{id}/layout", d)
s, r = call("GET", L)
col = r["outline"][0]["children"][0]["children"][0]["children"]
check("Read a layout", s == 200 and r["content"] == original and [c["type"] for c in col] == ["et_pb_heading", "et_pb_text", "et_pb_button", "dipi_card", "et_pb_code"] and col[0]["text"] == 'Say "hi" [now]' and col[1]["css_id"] == "intro" and r["outline"][1]["shared"] == "77", r)
s, r = call("GET", L + "?path=0.0.0.2")
check("Read one element", s == 200 and r["element"]["settings"]["button_url"] == "https://x.example/?a=1&b=2", r)
s, r = call("GET", L + "?text=hello%20%3Cstrong")
check("Find an element by its text", s == 200 and [m["path"] for m in r["matches"]] == ["0.0.0.1"], r)
s, r = call("PATCH", f"/content/{pid}", {"content": "<p>Gone</p>"})
check("A plain content edit is refused and names the right route", s == 409 and "/layout" in r["message"] and raw(pid) == original, r)
s, r = call("PATCH", f"/content/{pid}/divi", {"edits": [{"op": "remove", "path": "0"}]})
check("The Divi 5 route refuses a Divi 4 page", s == 409, r)
go = {"op": "set", "path": "0.0.0.2", "type": "et_pb_button", "settings": {"button_text": 'Book "now" [today]'}}
s, r = edit(pid, go, dry_run=True)
check("Dry run changes nothing", s == 200 and r["changed"] and raw(pid) == original, r)
s, r = edit(pid, go)
first = r
check("Change one setting, and nothing else, byte for byte", s == 200 and raw(pid) == original.replace('button_text="Go"', 'button_text="Book %22now%22 %91today%93"'), raw(pid))
check("... and Divi rebuilds its CSS", str(pid) in wp('echo json_encode(get_option("gam_test_divi_cleared"));'))
s, r = undo(first)
check("Undo puts it back exactly", s == 200 and raw(pid) == original, r)
s, r = edit(pid, {"op": "set", "path": "0.0.0.0", "type": "et_pb_text", "settings": {"title": "x"}})
check("An edit that names the wrong type is refused", s == 409 and code(r) == "gam_wrong_element", r)
s, r = edit(pid, {"op": "replace_text", "path": "0.0.0.1", "find": "there", "with": "you"}, {"op": "set", "path": "0.0.0.4", "settings": {"admin_label": "Tracking"}})
check("Replace text; existing scripts, maps and shortcodes stay", s == 200 and raw(pid) == original.replace("there</strong>", "you</strong>").replace("[et_pb_code]", '[et_pb_code admin_label="Tracking"]'), r)
undo(r)
s, r = edit(pid, {"op": "set", "path": "1.0", "settings": {"title": "x"}})
check("A shared (global) item is not edited on one page", s == 409 and code(r) == "gam_shared_item" and "/content/77/layout" in r["message"], r)
bad = {
    "a script": {"op": "set", "path": "0.0.0.1", "content": "<script>1</script>"},
    "a script in a setting": {"op": "set", "path": "0.0.0.0", "settings": {"title": "<img src=x onerror=1>"}},
    "an attribute that breaks out": {"op": "set", "path": "0.0.0.0", "settings": {"module_class": 'a" onmouseover="alert(1)'}},
    "a script link": {"op": "set", "path": "0.0.0.2", "settings": {"button_url": "javascript:alert(1)"}},
    "a script link in percent codes": {"op": "set", "path": "0.0.0.2", "settings": {"button_url": "javascript%3Aalert(1)"}},
    "a script in dynamic content": {"op": "set", "path": "0.0.0.0", "settings": {"title": "@ET-DC@" + b64(json.dumps({"dynamic": True, "content": "post_title", "settings": {"before": "<script>1</script>"}})) + "@"}},
    "an inserted script": {"op": "insert", "parent": "0.0.0", "data": "[et_pb_code]<script>1</script>[/et_pb_code]"},
}
for what, e in bad.items():
    s, r = edit(pid, e)
    check("Refuse " + what, s == 422 and code(r) == "gam_unsafe_html" and raw(pid) == original, r)
s, one = edit(pid, {"op": "set", "path": "0.0.0.0", "settings": {"title": "alert(1)", "background_image": SVG}})
was = raw(pid)
for what, e in {
    "a picture on the page as the link of a button": {"op": "set", "path": "0.0.0.2", "settings": {"button_url": SVG}},
    "text on the page as the value of onclick": {"op": "set", "path": "0.0.0.2", "settings": {"button_onclick": "alert(1)"}},
    "the script of a code module in a text module": {"op": "set", "path": "0.0.0.1", "content": "<script>var a = b[0];</script>"},
}.items():
    s, r = edit(pid, e)
    check("Refuse " + what, one.get("changed") and s == 422 and code(r) == "gam_unsafe_html" and raw(pid) == was, [one, r])
undo(one)
s, r = edit(pid, {"op": "copy", "path": "0.0.0.4"}, {"op": "move", "path": "0.0.0.1", "index": 0}, {"op": "copy", "path": "0.0.0.0"})
check("Existing scripts and maps can be copied and moved", s == 200 and raw(pid).count("var a = b[0];") == 2 and raw(pid).count("maps.example") == 2, r)
undo(r)
for what, e in {
    "a module directly in a section": {"op": "insert", "parent": "0", "data": '[et_pb_text]x[/et_pb_text]'},
    "loose text in a column": {"op": "insert", "parent": "0.0.0", "data": 'Loose words'},
    "a module without an end": {"op": "insert", "parent": "0.0.0", "data": '[et_pb_text]x'},
    "an end without a beginning": {"op": "set", "path": "0.0.0.1", "content": "x[/et_pb_column]"},
    "a row inside itself": {"op": "move", "path": "0.0", "parent": "0.0.0"},
}.items():
    s, r = edit(pid, e)
    check("Refuse " + what, s in (400, 422) and raw(pid) == original, r)
s, r = edit(pid, {"op": "copy", "path": "0.0.0.2"}, {"op": "set", "path": "0.0.0.3", "settings": {"button_text": "Second"}},
            {"op": "insert", "parent": "0.0.0", "index": 0, "data": "[et_pb_text]<p>New</p>[/et_pb_text]"}, {"op": "move", "path": "0.0.0.1", "index": 5}, {"op": "remove", "path": "0.0.0.4"})
kids = r["outline"][0]["children"][0]["children"][0]["children"] if s == 200 else r
check("Copy, insert, move and remove together", s == 200 and [k["type"] for k in kids] == ["et_pb_text", "et_pb_text", "et_pb_button", "et_pb_button", "et_pb_heading", "et_pb_code"] and kids[3]["text"] == "Second", r)
check("... and a new module gets Divi's version stamp", '[et_pb_text _builder_version="5.19.1"]<p>New</p>' in raw(pid), raw(pid)[:300])
wp(f'wp_update_post(["ID"=>{pid},"post_title"=>"Edited by hand"]);')
s, r = undo(r)
check("Undo is refused when someone edited the page since", s == 409, r)
s, r = call("POST", "/content", {"type": "page", "title": "New", "content": S + "[/et_pb_section]"})
check("A layout sent as normal content is refused", s == 409 and code(r) == "gam_builder_content", r)
s, r = call("POST", "/content", {"type": "page", "title": "New"})
new = r["id"]
s, r = call("PATCH", f"/content/{new}/layout", {"content": '[et_pb_section][et_pb_row][et_pb_column type="4_4"][et_pb_text]<p>Hi</p>[/et_pb_text][/et_pb_column][/et_pb_row][/et_pb_section]'})
check("Build a new Divi 4 page", s == 200 and wp(f'echo get_post_meta({new},"_et_pb_use_builder",true).get_post_meta({new},"_et_pb_use_divi_5",true);') == "on", r)
s, r = call("POST", f"/content/{pid}/copy", {"title": "City"})
check("Copy a Divi 4 page with its layout", s == 201 and raw(r["id"]) == raw(pid), r)
s, r = call("POST", "/divi/templates", {"title": "Site", "default": True, "header": {"content": '[et_pb_section][et_pb_row][et_pb_column type="4_4"][et_pb_menu][/et_pb_menu][/et_pb_column][/et_pb_row][/et_pb_section]'}})
check("Create a Theme Builder template in Divi 4", s == 201 and "[et_pb_menu _builder_version=" in raw(r["header"]["layout_id"]), r)
head = r["header"]["layout_id"]
s, r = edit(head, {"op": "set", "path": "0.0.0.0", "settings": {"menu_id": 5}})
check("... and edit its header", s == 200 and 'menu_id="5"' in raw(head), r)
s, r = call("PATCH", "/divi/design", {"colors": {}})
check("Divi 5's global design is refused on Divi 4", s == 409, r)
wp('update_option("gam_test_divi4", 0);')
s, r = edit(pid, {"op": "remove", "path": "0"})
check("With Divi 5 active, a page in the old format is left alone", s == 409 and "Divi 5" in r["message"], r)

# ---------------------------------------------------------------- WPBakery
section("WPBakery")
use("wpbakery")
html = packed('<div class="x">Kept</div><script>old()</script>')
wpb = ('[vc_row css=".vc_custom_1{padding-top: 10px !important;}"][vc_column width="1/2"][vc_custom_heading text="A ``quoted`` `{`x`}`" link="url:https%3A%2F%2Fx.example%2F|title:Go"]'
       '[vc_single_image image="12" img_size="full"][vc_column_text css=""]<p>Hello [contact-form-7 id="3"]</p>[/vc_column_text][vc_raw_html]' + html + '[/vc_raw_html][/vc_column]'
       '[vc_column width="1/2"][vc_tta_tabs][vc_tta_section title="One" tab_id="t1"][vc_column_text]In tab[/vc_column_text][/vc_tta_section][/vc_tta_tabs][vc_basic_grid post_type="post" grid_id="vc_gid:1"][/vc_column][/vc_row]')
pid = store(wpb, 'update_post_meta($id,"_wpb_vc_js_status","true"); update_post_meta($id,"_wpb_shortcodes_custom_css",".vc_custom_1{padding-top: 10px !important;}");')
s, r = call("GET", f"/content/{pid}/layout")
cols = r["outline"][0]["children"]
check("Read a layout, with elements that have no end tag", s == 200 and [c["type"] for c in cols[0]["children"]] == ["vc_custom_heading", "vc_single_image", "vc_column_text", "vc_raw_html"] and cols[0]["children"][0]["text"] == 'A "quoted" [x]' and cols[1]["children"][0]["children"][0]["children"][0]["text"] == "In tab", r)
s, r = call("GET", f"/content/{pid}/layout?path=0.0.3")
check("Packed HTML is shown as HTML", "Kept" in r["element"]["content"], r)
s, r = edit(pid, {"op": "set", "path": "0.0.0", "settings": {"text": 'Say "yes" [ok]'}})
check("Change one setting, byte for byte", s == 200 and raw(pid) == wpb.replace("A ``quoted`` `{`x`}`", "Say ``yes`` `{`ok`}`"), raw(pid))
undo(r)
s, r = edit(pid, {"op": "set", "path": "0.0", "settings": {"css": ".vc_custom_2{margin: 0;}"}})
check("Design options reach the page", s == 200 and ".vc_custom_1{padding-top: 10px !important;}.vc_custom_2{margin: 0;}" in page(SITE + f"/?page_id={pid}")[1], r)
s, r = undo(r)
check("... and undo takes them away again", s == 200 and raw(pid) == wpb and "vc_custom_2" not in page(SITE + f"/?page_id={pid}")[1], r)
s, r = edit(pid, {"op": "replace_text", "path": "0.0.3", "find": "Kept", "with": "Swapped"})
check("Existing script in packed HTML may stay while its text changes", s == 200 and "Swapped" in page(SITE + f"/?page_id={pid}")[1] and "old()" in page(SITE + f"/?page_id={pid}")[1], r)
undo(r)
s, one = edit(pid, {"op": "set", "path": "0.0.0", "settings": {"text": "alert(1)"}})
s2, r = edit(pid, {"op": "set", "path": "0.0.0", "settings": {"custom_onclick": "alert(1)"}})
s3, r3 = edit(pid, {"op": "set", "path": "0.0.2", "content": '<script>old()</script>'})
check("Text on the page doesn't become code in another setting or element", s == 200 and s2 == s3 == 422, [one, r, r3])
undo(one)
s, r = edit(pid, {"op": "copy", "path": "0.0.3"}, {"op": "move", "path": "0.0.3", "parent": "0.1", "index": 0})
check("Existing packed HTML can be copied and moved", s == 200 and raw(pid).count(html) == 2, r)
undo(r)
s, r = edit(pid, {"op": "insert", "parent": "0.0", "data": f"[vc_raw_html]{packed('<p>Fine</p>')}[/vc_raw_html]"})
check("Safe packed HTML is accepted", s == 200, r)
undo(r)
for what, e in {
    "a packed script": {"op": "insert", "parent": "0.0", "data": f"[vc_raw_js]{packed('<script>alert(1)</script>')}[/vc_raw_js]"},
    "a script sent plain to a raw element": {"op": "set", "path": "0.0.3", "content": "<script>new()</script>"},
    "a packed map with a script": {"op": "insert", "parent": "0.0", "data": f'[vc_gmaps link="#E-8_{packed("<iframe src=x onload=alert(1)></iframe>")}"]'},
    "a script link in a packed link": {"op": "set", "path": "0.0.0", "settings": {"link": "url:javascript%3Aalert(1)|title:x"}},
    "a script in a group of settings": {"op": "set", "path": "0.0.0", "settings": {"values": urllib.parse.quote(json.dumps([{"label": "<script>1</script>"}]))}},
    "click code": {"op": "set", "path": "0.0.0", "settings": {"custom_onclick_code": "alert(1)"}},
    "CSS that closes its element": {"op": "set", "path": "0.0", "settings": {"css": "a{}</style><b>"}},
}.items():
    s, r = edit(pid, e)
    check("Refuse " + what, s == 422 and raw(pid) == wpb, r)
s, r = edit(pid, {"op": "set", "path": "0.1.1", "settings": {"post_type": "page"}})
check("A grid is left to WPBakery", s == 409 and code(r) == "gam_shared_item", r)
s, r = call("POST", "/content", {"type": "post", "title": "x", "content": f"<p>Hi</p>[vc_raw_js]{packed('<script>alert(1)</script>')}[/vc_raw_js]"})
check("A packed script in normal content is refused too", s == 422, r)
admin.save(enabled=1, allow_full=1, allow_scripts=1)
s, r = edit(pid, {"op": "insert", "parent": "0.0", "data": f"[vc_raw_js]{packed('<script>alert(1)</script>')}[/vc_raw_js]"})
s1, r1 = edit(pid, {"op": "remove", "path": "0.0.4"})
time.sleep(1.1)  # A change in the same second as the switch counts as made before it.
admin.save(enabled=1, allow_full=1)
s2, r2 = undo(r1)
check("Allowed with the switch on; undo does not bring it back once the switch is off", s == 200 and s1 == 200 and s2 != 200 and "vc_raw_js" not in raw(pid), (r, r1, r2))

# ---------------------------------------------------------------- Avada
section("Avada")
use("avada")
av = ('[fusion_builder_container type="flex"][fusion_builder_row][fusion_builder_column type="1_1" layout="1_1"][fusion_title size="2"]Title[/fusion_title][fusion_text]<p>Hello</p>[/fusion_text]'
      '[fusion_code]' + b64("<b>Code</b>") + '[/fusion_code][fusion_button link="https://x.example" title="say &quot;x&quot;"]Go[/fusion_button][/fusion_builder_column][/fusion_builder_row][/fusion_builder_container]')
pid = store(av, 'update_post_meta($id,"fusion_builder_status","active");')
s, r = call("GET", f"/content/{pid}/layout?path=0.0.0.3")
check("Read an element", s == 200 and r["element"]["settings"]["title"] == 'say "x"' and r["element"]["content"] == "Go", r)
s, r = edit(pid, {"op": "set", "path": "0.0.0.3", "settings": {"title": 'a "b"'}, "content": "Book"}, {"op": "set", "path": "0.0.0.2", "content": "<b>New</b>"})
check("Change settings, text and packed code", s == 200 and raw(pid) == av.replace("say &quot;x&quot;", "a &quot;b&quot;").replace("]Go[", "]Book[").replace(b64("<b>Code</b>"), b64("<b>New</b>")) and "<b>New</b>" in page(SITE + f"/?page_id={pid}")[1], raw(pid))
check("... and Avada's caches are cleared", int(wp('echo (int) get_option("gam_test_avada_cleared");') or 0) >= 1)
s, r = undo(r)
check("... and undo puts it back", s == 200 and raw(pid) == av, r)
s, r = edit(pid, {"op": "set", "path": "0.0.0.2", "content": "<script>1</script>"})
check("Refuse a packed script", s == 422 and raw(pid) == av, r)
s, r = edit(pid, {"op": "set", "path": "0.0.0.3", "settings": {"title": "a [b]"}})
check("Refuse brackets, for which Avada's own spelling is not confirmed", s == 400 and raw(pid) == av, r)
use("")
s, r = edit(pid, {"op": "remove", "path": "0.0.0.0"})
check("Nothing is changed while the builder is switched off", s == 409 and code(r) == "gam_builder_inactive", r)

finish()
