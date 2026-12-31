# Bricks, Breakdance and both Oxygens, with sample data and stand-ins (fixtures/). Run on a fresh site; see README.md.
from full_common import *

here = os.path.join(os.path.dirname(os.path.abspath(__file__)), "fixtures")
shutil.copy(os.path.join(here, "gam-test-trees.php"), os.path.join(CONTENT, "mu-plugins"))
shutil.copytree(os.path.join(here, "gam-test-trees"), os.path.join(CONTENT, "mu-plugins", "gam-test-trees"))
time.sleep(3)  # The test server caches PHP files for 2 seconds.
admin.save(enabled=1, allow_full=1)
b64 = lambda t: base64.b64encode(t.encode()).decode()


def use(name):
    wp(f'update_option("gam_test_tree", "{name}"); delete_option("gam_test_trees_log");')


def notes():
    return json.loads(wp('echo json_encode(get_option("gam_test_trees_log", []));') or "[]")


def make(meta, kind="page", title="Built"):
    """meta: name => PHP code for the (unslashed) value"""
    php = "".join(f'update_post_meta($id, "{k}", wp_slash({v}));' for k, v in meta.items())
    return int(wp(f'$id = wp_insert_post(["post_type"=>"{kind}","post_status"=>"publish","post_title"=>"{title}"]); {php} echo $id;'))


def raw(i, key):
    return wp(f'$v = get_post_meta({i}, "{key}", true); echo is_string($v) ? $v : serialize($v);')


def edit(i, *edits, **more):
    return call("PATCH", f"/content/{i}/layout", {"edits": list(edits), **more})


def status(name):
    return ([b for b in call("GET", "/status")[1]["page_builders"] if b["id"] == name] or [{}])[0]


SVG = "data:image/svg+xml;base64," + b64('<svg xmlns="http://www.w3.org/2000/svg"><rect width="9" height="9"/></svg>')


def tricky(i, key, label, cases):
    """The first edit is harmless; the second would turn the same text into code."""
    for what, (first, then) in cases.items():
        s, one = edit(i, first)
        was = raw(i, key)
        s2, r2 = edit(i, then)
        check(f"{label}: refuse {what}", s == 200 and s2 == 422 and code(r2) in ("gam_unsafe_html", "gam_code_setting") and raw(i, key) == was, (one, r2))
        undo(one)


def refusals(i, key, label, cases):
    was = raw(i, key)
    for what, (e, want) in cases.items():
        s, r = edit(i, e)
        check(f"{label}: refuse {what}", s in (409, 422) and code(r) == want and raw(i, key) == was, (s, r))


# ---------------------------------------------------------------- Bricks
section("Bricks")
KEY = "_bricks_page_content_2"
elements = [
    {"id": "aaaaaa", "name": "section", "parent": 0, "children": ["bbbbbb"], "settings": []},
    {"id": "bbbbbb", "name": "container", "parent": "aaaaaa", "children": ["cccccc", "dddddd", "eeeeee"], "settings": {"_padding": {"top": "10"}, "_cssCustom": "#brxe-bbbbbb{color:red}"}},
    {"id": "eeeeee", "name": "code", "parent": "bbbbbb", "children": [], "settings": {"code": "<?php echo 1;", "executeCode": True, "signature": "abc"}},
    {"id": "cccccc", "name": "heading", "parent": "bbbbbb", "children": [], "settings": {"text": "Hello \\ \"you\" 日本", "tag": "h2", "_cssId": "top", "size": 1.0}, "label": "Main"},
    {"id": "dddddd", "name": "text-basic", "parent": "bbbbbb", "children": [], "settings": {"text": "By {echo:my_name}"}},
    {"id": "ffffff", "name": "section", "parent": 0, "children": [], "settings": [], "cid": "zzzzzz"},
]
DATA = f'json_decode(base64_decode("{b64(json.dumps(elements))}"), true)'
use("bricks")
pid = make({KEY: DATA, "_bricks_editor_mode": '"bricks"'})
original = raw(pid, KEY)
b = status("bricks")
check("/status names it and says it was tested with sample data only", b.get("editable") and b["tested"] == "with sample data only" and b["route"] == "/content/{id}/layout", b)
s, r = call("GET", f"/content/{pid}/layout")
kids = r["outline"][0]["children"][0]["children"]
check("Read a layout in the order visitors see", s == 200 and [k["type"] for k in kids] == ["heading", "text-basic", "code"] and kids[0]["css_id"] == "top" and kids[0]["label"] == "Main" and r["outline"][1]["shared"] == "zzzzzz", r["outline"])
whole = r["content"]
s, r = call("PATCH", f"/content/{pid}/layout", {"content": whole, "dry_run": True})
check("Sending the whole layout back changes nothing", s == 200 and r["changed"] is False, r)
s, r = call("PATCH", f"/content/{pid}", {"content": "x"})
check("A plain content edit is refused", s == 409 and "/layout" in r["message"], r)
s, r = edit(pid, {"op": "set", "path": "0.0.0", "type": "heading", "settings": {"text": "New", "_padding": {"top": "5"}}})
want = json.loads(json.dumps(elements))
want[3]["settings"].update({"text": "New", "_padding": {"top": "5"}})
same = lambda i, data: wp(f'echo get_post_meta({i}, "{KEY}", true) === json_decode(base64_decode("{b64(json.dumps(data))}"), true) ? 1 : 0;') == "1"
first = r
check("Change one element, and nothing else", s == 200 and same(pid, want), (r, raw(pid, KEY)))
check("... through Bricks' own way of saving, with its elements loaded first", notes()[:2] == ["load", "save content"], notes())
s, r = undo(first)
check("Undo puts it back exactly", s == 200 and raw(pid, KEY) == original, (r, raw(pid, KEY)))
s, r = edit(pid, {"op": "copy", "path": "0.0"}, {"op": "move", "path": "0.0.1", "parent": "0.1", "index": 0}, {"op": "insert", "parent": "0", "index": 0, "data": {"type": "button", "settings": {"text": "Go"}}})
o = r.get("outline", [{}])[0].get("children", [])
stored = json.loads(wp(f'echo json_encode(get_post_meta({pid}, "{KEY}", true));'))
ids = [e["id"] for e in stored]
check("Copy, move and insert", s == 200 and [x["type"] for x in o] == ["button", "container", "container"] and [x["type"] for x in o[2]["children"]] == ["text-basic", "heading", "text-basic", "code"], r)
check("... with new ids, matching parents and children, and CSS that follows", len(set(ids)) == len(ids) == 11 and all(e["parent"] == 0 or e["id"] in [x for x in stored if x["id"] == e["parent"]][0]["children"] for e in stored) and "#brxe-" + o[2]["id"] in json.dumps(stored), stored)
s, r = undo(r)
check("... and undo", s == 200 and raw(pid, KEY) == original, r)
refusals(pid, KEY, "Bricks", {
    "code": ({"op": "set", "path": "0.0.2", "settings": {"code": "<?php evil();"}}, "gam_code_setting"),
    "a query in PHP": ({"op": "set", "path": "0.0", "settings": {"query": {"useQueryEditor": True, "queryEditor": "return [];"}}}, "gam_code_setting"),
    "an inserted code element": ({"op": "insert", "parent": "0.0", "data": {"type": "code", "settings": {"code": "x", "executeCode": True}}}, "gam_code_setting"),
    "text that runs a function": ({"op": "set", "path": "0.0.0", "settings": {"text": "{echo:phpinfo}"}}, "gam_code_setting"),
    "a script": ({"op": "set", "path": "0.0.0", "settings": {"text": "<script>1</script>"}}, "gam_unsafe_html"),
    "a script as HTML tag": ({"op": "set", "path": "0.0.0", "settings": {"tag": "custom", "customTag": "script"}}, "gam_unsafe_html"),
    "an onclick attribute": ({"op": "set", "path": "0.0.0", "settings": {"_attributes": [{"name": "onclick", "value": "x()"}]}}, "gam_unsafe_html"),
    "a javascript: link": ({"op": "set", "path": "0.0.0", "settings": {"link": {"type": "external", "url": "javascript:alert(1)"}}}, "gam_unsafe_html"),
    "CSS that closes its tag": ({"op": "set", "path": "0.0.0", "settings": {"_cssCustom": "a{}</style><b>"}}, "gam_unsafe_css"),
    "an unknown element": ({"op": "insert", "parent": "0.0", "data": {"type": "nope"}}, "gam_unknown_element"),
    "a change to a shared component": ({"op": "set", "path": "1", "settings": {"text": "x"}}, "gam_shared_item"),
    "what Bricks refuses": ({"op": "set", "path": "0.0.0", "settings": {"text": "Refuse me"}}, "gam_builder_refused"),
    "a save that loses an element, and put it back": ({"op": "set", "path": "0.0.0", "settings": {"text": "Break me"}}, "gam_save_failed"),
})
h = lambda **x: {"op": "set", "path": "0.0.0", "settings": x}
tricky(pid, KEY, "Bricks", {
    "a picture on the page as a link": (h(image={"url": SVG}), h(link={"type": "external", "url": SVG})),
    "a heading's text as an attribute": (h(text="onclick"), h(_attributes=[{"name": "onclick", "value": "x()"}])),
    "a harmless attribute's value under another name": (h(_attributes=[{"name": "title", "value": "x()"}]), h(_attributes=[{"name": "onclick", "value": "x()"}])),
})
s, r = edit(pid, h(text="By {echo:my_name}"))
check("Bricks: a function on the page is not accepted in another element", s == 422 and code(r) == "gam_code_setting" and raw(pid, KEY) == original, r)
own = make({KEY: f'json_decode(base64_decode("{b64(json.dumps(elements).replace(chr(34) + "tag" + chr(34) + ": " + chr(34) + "h2" + chr(34), json.dumps({"_attributes": [{"name": "onclick", "value": "track()"}]})[1:-1]))}"), true)', "_bricks_editor_mode": '"bricks"'})
s, r = edit(own, {"op": "copy", "path": "0.0.0"}, {"op": "move", "path": "0.0.0", "parent": "0.0", "index": 2}, {"op": "set", "path": "0.0.0", "settings": {"text": "Copy"}})
check("Bricks: attributes of an administrator survive edits, copies and moves", s == 200 and raw(own, KEY).count("track()") == 2, r)
s, r = edit(pid, {"op": "replace_text", "path": "0.0.1", "find": "By", "with": "Written by"})
check("Text that holds a function has to be changed in Bricks, because Bricks signs it", s == 422 and code(r) == "gam_code_setting", r)
s, r = call("POST", f"/content/{pid}/copy", {"title": "Bricks copy"})
check("Copy a page", s in (200, 201) and raw(r["id"], KEY) == original and raw(r["id"], "_bricks_editor_mode") == "bricks", r)
tid = make({"_bricks_page_header_2": DATA, "_bricks_template_type": '"header"'}, "bricks_template", "Site header")
s, r = call("GET", "/layouts")
check("Templates are listed", s == 200 and [(i["id"], i["kind"], i["editable"]) for i in r["items"]] == [(tid, "header", True)], r)
s, r = edit(tid, {"op": "set", "path": "0.0.0", "settings": {"text": "Header text"}})
check("... and can be changed, in their own area", s == 200 and "Header text" in raw(tid, "_bricks_page_header_2") and raw(tid, KEY) == "", r)
use("")
s, r = edit(pid, {"op": "set", "path": "0.0.0", "settings": {"text": "x"}})
s2, r2 = call("GET", f"/content/{pid}/layout")
check("Without Bricks, its pages can be read but not changed", s == 409 and code(r) == "gam_builder_inactive" and s2 == 200 and r2["editable"] is False, r)

# ---------------------------------------------------------------- Breakdance and Oxygen 6
E = "EssentialElements\\"
tree = {"root": {"id": 1, "data": {"type": "root", "properties": []}, "children": [
    {"id": 10, "data": {"type": E + "Section", "properties": {"design": {"x": {}}}}, "children": [
        {"id": 11, "data": {"type": E + "Heading", "properties": {"content": {"content": {"text": "Hello \\ \"you\" 日本", "tags": "h1"}}}}, "children": [], "_parentId": 10},
        {"id": 14, "data": {"type": E + "PhpCodeBlock", "properties": {"content": {"content": {"php_code": "<?php echo 1;"}}}}, "children": [], "_parentId": 10}], "_parentId": 1}]},
    "_nextNodeId": 20, "status": "exported"}
for name, builder, KEY in (("breakdance", "breakdance", "_breakdance_data"), ("oxygen6", "oxygen", "_oxygen_data")):
    label = "Breakdance" if name == "breakdance" else "Oxygen 6"
    section(label)
    use(name)
    text = json.dumps(tree)
    pid = make({KEY: f'wp_json_encode(["tree_json_string" => base64_decode("{b64(text)}")])'})
    original = raw(pid, KEY)
    inner = lambda: json.loads(json.loads(raw(pid, KEY))["tree_json_string"])
    b = status(builder)
    check("/status", b.get("editable") and b["tested"] == "with sample data only" and b["version"], b)
    s, r = call("GET", f"/content/{pid}/layout")
    check("Read a layout", s == 200 and r["builder"] == builder and r["outline"][0]["children"][0]["text"].startswith("Hello"), r)
    s, r = call("PATCH", f"/content/{pid}/layout", {"content": r["content"], "dry_run": True})
    s2, r2 = edit(pid, {"op": "set", "path": "0.0", "settings": {"content": {"content": {"text": "New"}}}})
    want = json.loads(text)
    want["root"]["children"][0]["children"][0]["data"]["properties"]["content"]["content"]["text"] = "New"
    check("Change one element, and nothing else", s2 == 200 and inner() == want and '"x":{}' in raw(pid, KEY).replace("\\", ""), (r2, raw(pid, KEY)))
    check("... and its CSS is made again", f"css {pid}" in notes(), notes())
    s, r = undo(r2)
    check("Undo puts it back exactly", s == 200 and raw(pid, KEY) == original, r)
    s, r = edit(pid, {"op": "copy", "path": "0.0"}, {"op": "insert", "data": {"type": E + "Section", "children": [{"type": E + "Heading", "settings": {"content": {"content": {"text": "Two"}}}}]}}, {"op": "move", "path": "0.0", "parent": "1"})
    t = inner()
    flat = lambda n: [n] + [x for c in n["children"] for x in flat(c)]
    nodes = flat(t["root"])
    check("Copy, insert and move, with new ids and the right parents", s == 200 and len({n["id"] for n in nodes}) == len(nodes) == 7 and t["_nextNodeId"] > max(n["id"] for n in nodes) and all(c["_parentId"] == n["id"] for n in nodes for c in n["children"]) and [c["data"]["type"] for c in t["root"]["children"][1]["children"]] == [E + "Heading"] * 2, t)
    s, r = undo(r)
    check("... and undo", s == 200 and raw(pid, KEY) == original, r)
    refusals(pid, KEY, label, {
        "PHP code": ({"op": "set", "path": "0.1", "settings": {"content": {"content": {"php_code": "evil();"}}}}, "gam_code_setting"),
        "a dynamic field that runs PHP": ({"op": "set", "path": "0.0", "settings": {"content": {"content": {"text": "[breakdance_dynamic field='php' code='evil()']"}}}}, "gam_code_setting"),
        "a script": ({"op": "set", "path": "0.0", "settings": {"content": {"content": {"text": "<script>1</script>"}}}}, "gam_unsafe_html"),
        "a script as HTML tag": ({"op": "set", "path": "0.0", "settings": {"content": {"content": {"tags": "script"}}}}, "gam_unsafe_html"),
        "an element inside a heading": ({"op": "insert", "parent": "0.0", "data": {"type": E + "Heading"}}, "gam_bad_layout"),
        "an onclick attribute": ({"op": "set", "path": "0.0", "settings": {"settings": {"advanced": {"attributes": [{"name": "onclick", "value": "x()"}]}}}}, "gam_unsafe_html"),
        "a javascript: link": ({"op": "set", "path": "0.0", "settings": {"content": {"content": {"link": {"url": "javascript:alert(1)"}}}}}, "gam_unsafe_html"),
        "an unknown element": ({"op": "insert", "data": {"type": E + "Nope"}}, "gam_unknown_element"),
        "another PHP class as element": ({"op": "insert", "data": {"type": "WP_Query"}}, "gam_unknown_element"),
    })
    h = lambda x, **y: {"op": "set", "path": "0.0", "settings": {"content": {"content": x}, **y}}
    attrs = lambda n: {"settings": {"advanced": {"attributes": [{"name": n, "value": "x()"}]}}}
    tricky(pid, KEY, label, {
        "a picture on the page as a link": (h({"image": {"url": SVG}}), h({"link": {"url": SVG}})),
        "a heading's text as an attribute": (h({"text": "onclick"}), h({}, **attrs("onclick"))),
        "a harmless attribute's value under another name": (h({"text": "a"}, **attrs("title")), h({"text": "b"}, **attrs("onclick"))),
    })
    s, r = call("POST", "/content", {"title": "Fresh " + name, "status": "publish"})
    pid = r["id"]
    s, r = call("PATCH", f"/content/{pid}/layout", {"builder": builder, "content": [{"type": E + "Section", "children": [{"type": E + "Heading", "settings": {"content": {"content": {"text": "First"}}}}]}]})
    check("Build a new page from nothing", s == 200 and inner()["root"]["children"][0]["children"][0]["data"]["properties"]["content"]["content"]["text"] == "First" and inner()["status"] == "exported", r)
wp(f'update_post_meta({pid}, "{KEY}", "not json");')
s, r = call("GET", f"/content/{pid}/layout")
s2, r2 = edit(pid, {"op": "remove", "path": "0"})
check("A layout that cannot be read is left alone", s2 in (404, 409) and raw(pid, KEY) == "not json", (r, r2))

# ---------------------------------------------------------------- Oxygen before 6
section("Oxygen before version 6")
use("oxygen")
KEY = "_ct_builder_json"
classic = {"id": 0, "name": "root", "depth": 0, "children": [
    {"id": 1, "name": "ct_section", "options": {"ct_id": 1, "ct_parent": 0, "selector": "section-1-5", "original": {"width": "50"}, "nicename": "Section (#1)"}, "depth": 1, "children": [
        {"id": 2, "name": "ct_div_block", "options": {"ct_id": 2, "ct_parent": 1, "selector": "div_block-2-5", "original": {}}, "depth": 1, "children": [
            {"id": 3, "name": "ct_headline", "options": {"ct_id": 3, "ct_parent": 2, "selector": "headline-3-5", "ct_content": "Hello \\ \"you\" 日本", "original": {"tag": "h1"}}, "depth": 1}]},
        {"id": 4, "name": "ct_code_block", "options": {"ct_id": 4, "ct_parent": 1, "selector": "code_block-4-5", "original": {"code-php": "<?php echo 1;"}}, "depth": 1}]}]}
pid = make({KEY: f'base64_decode("{b64(json.dumps(classic, ensure_ascii=False, separators=(",", ":")))}")', "_ct_builder_shortcodes": '"[ct_section][/ct_section]"'})
original, codes = raw(pid, KEY), raw(pid, "_ct_builder_shortcodes")
s, r = call("GET", f"/content/{pid}/layout")
check("Read a layout", s == 200 and r["builder"] == "oxygen" and r["outline"][0]["children"][0]["children"][0]["text"].startswith("Hello") and status("oxygen").get("tested") == "with sample data only", r)
s, r = edit(pid, {"op": "set", "path": "0.0.0", "settings": {"ct_content": "New"}})
want = json.loads(original)
want["children"][0]["children"][0]["children"][0]["options"]["ct_content"] = "New"
check("Change one element, and nothing else", s == 200 and json.loads(raw(pid, KEY)) == want, (r, raw(pid, KEY)))
check("... in both places where Oxygen keeps the page, with its CSS", ">New[/ct_headline]".replace(">", "]") in raw(pid, "_ct_builder_shortcodes") and f"css {pid}" in notes(), raw(pid, "_ct_builder_shortcodes"))
s, r = undo(r)
check("Undo puts both back exactly", s == 200 and raw(pid, KEY) == original and raw(pid, "_ct_builder_shortcodes") == codes, r)
s, r = edit(pid, {"op": "copy", "path": "0.0", "parent": "0.0"})
t = json.loads(raw(pid, KEY))
c = t["children"][0]["children"][0]["children"][1]
check("Copy a block into itself: new ids, names, parents and depth", s == 200 and c["id"] == 5 and c["options"]["ct_id"] == 5 and c["options"]["ct_parent"] == 2 and c["depth"] == 2 and c["options"]["selector"] == f"div_block-5-{pid}" and c["children"][0]["options"]["ct_parent"] == 5 and "[ct_div_block_2 " in raw(pid, "_ct_builder_shortcodes"), (r, t))
undo(r)
refusals(pid, KEY, "Oxygen", {
    "PHP code": ({"op": "set", "path": "0.1", "settings": {"original": {"code-php": "evil();"}}}, "gam_code_setting"),
    "a text that runs PHP": ({"op": "set", "path": "0.0.0", "settings": {"ct_content": "[oxygen data=\"phpfunction\" function=\"evil\"]"}}, "gam_code_setting"),
    "a script": ({"op": "set", "path": "0.0.0", "settings": {"ct_content": "<script>1</script>"}}, "gam_unsafe_html"),
    "an Oxygen shortcode in a text": ({"op": "set", "path": "0.0.0", "settings": {"ct_content": "[ct_code_block ct_options='{}'][/ct_code_block]"}}, "gam_code_setting"),
    "another plugin's shortcode as element": ({"op": "insert", "parent": "0.0", "data": {"type": "gallery"}}, "gam_unknown_element"),
    "a javascript: link": ({"op": "set", "path": "0.0.0", "settings": {"original": {"url": "javascript:alert(1)"}}}, "gam_unsafe_html"),
    "JavaScript in a setting": ({"op": "set", "path": "0.0.0", "settings": {"original": {"custom-js": "alert(1)"}}}, "gam_code_setting"),
    "a script as HTML tag": ({"op": "set", "path": "0.0.0", "settings": {"original": {"tag": "script"}}}, "gam_unsafe_html"),
})
h = lambda **x: {"op": "set", "path": "0.0.0", "settings": x}
tricky(pid, KEY, "Oxygen", {
    "a picture on the page as a link": (h(original={"src": SVG}), h(original={"url": SVG})),
    "a heading's text as an attribute": (h(ct_content="onclick"), h(original={"custom-attributes": [{"name": "onclick", "value": "x()"}]})),
})
check("A blog key is refused", call("GET", "/layouts", key=BLOG)[0] == 403 and call("PATCH", f"/content/{pid}/layout", {}, key=BLOG)[0] == 403)

# ---------------------------------------------------------------- GeneratePress Premium
section("Elements of GeneratePress Premium (sample data)")
use("")
open(os.path.join(CONTENT, "mu-plugins", "gam-test-gp.php"), "w").write('<?php add_action("init", function () { register_post_type("gp_elements", ["public" => false, "supports" => ["title", "editor", "revisions"]]); });')
time.sleep(3)
block = int(wp('kses_remove_filters(); $id = wp_insert_post(["post_type"=>"gp_elements","post_status"=>"publish","post_title"=>"Footer","post_content"=>"<!-- wp:paragraph -->\\n<p>Old footer</p>\\n<!-- /wp:paragraph -->"]); update_post_meta($id,"_generate_element_type","block"); echo $id;'))
hook = make({"_generate_element_type": '"hook"', "_generate_element_content": '"<?php x();"'}, "gp_elements", "Hook")
s, r = call("GET", "/content?type=gp_elements")
check("They are listed", s == 200 and {i["id"] for i in r["items"]} == {block, hook}, r)
s, r = call("PATCH", f"/content/{block}", {"replace": [{"find": "Old", "with": "New"}]})
check("A block Element can be edited", s == 200 and "New footer" in wp(f"echo get_post({block})->post_content;"), r)
s, r = undo(r)
check("... and undone", s == 200 and "Old footer" in wp(f"echo get_post({block})->post_content;"), r)
s, r = call("PATCH", f"/content/{hook}", {"content": "<p>x</p>"})
check("Other kinds, which can hold PHP, are not", s == 409, r)
s, r = call("POST", "/content", {"type": "gp_elements", "title": "x"})
check("New ones are made in wp-admin", s == 409, r)

finish()
