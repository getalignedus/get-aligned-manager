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

# ---------------------------------------------------------------- markup as real Divi 5.19 writes it
section("Markup in the form real Divi writes")
svg64 = lambda t: "data:image/svg+xml;base64," + base64.b64encode(t.encode()).decode()
SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="1080" height="540" viewBox="0 0 1080 540">\n    <g fill="none" fill-rule="evenodd">\n        <path fill="#EBEBEB" d="M0 0h1080v540H0z"/>\n        <circle fill-opacity=".05" cx="331" cy="148" r="70"/>\n    </g>\n</svg>\n'
HOLE = svg64(SVG)
blurb = lambda src, title="Fast": b("blurb", {"title": {"innerContent": v({"text": title})}, "imageIcon": {"innerContent": v({"useIcon": "on", "src": src, "icon": {"unicode": "&#xe03a;", "type": "divi", "weight": "400"}})}, "css": v({"mainElement": "margin: 0"}), **V})
third = lambda name, attrs: b("text", attrs).replace("wp:divi/text", "wp:" + name)
MENU = b("global-slot", {"module": {"meta": {"adminLabel": v("Menu")}}, "builderVersion": "5.18.2", "slotId": "00000000-0000-4000-8000-000000000000"}, "\n" + b("menu", {"module": {"decoration": {"attributes": {"attributes": [{"id": "a1", "name": "alt", "value": "Logo", "adminLabel": "Image Alt", "targetElement": "logo"}], **v({"attributes": [{"id": "a2", "name": "class", "value": "main-menu", "adminLabel": "CSS Class", "targetElement": "main"}]})}}}, "builderVersion": "5.18.2"}) + "\n")
mods = [
    blurb(HOLE),
    b("heading", {"title": {"innerContent": v("Heading text"), "decoration": {"font": {"font": v({"headingLevel": "h2", "weight": "700"})}}}, "builderVersion": "5.18.2", "modulePreset": ["abcde12345"]}),
    b("button", {"button": {"innerContent": v({"text": "Read more", "linkUrl": '$variable({"type":"content","value":{"name":"post_link_url_page","settings":{"post_id":"1"}}})$'})}, **V}),
    third("dipi/hover-box", {"module": {"advanced": {"text": {"text": v({"orientation": "center"})}}}, "content_title": {"innerContent": v("Hover title"), "decoration": {"font": {"font": v({"headingLevel": "h3"})}}}, "body_text": {"innerContent": v("<p>Hover body</p>")}, **V}),
    third("dipi/carousel", {"autoplay": {"advanced": v("on")}, "speed": {"advanced": v("500")}, "loop": {"advanced": v("on")}, **V}),
    b("global-layout", {"globalModule": "77", "localAttrs": {"module": {"meta": {"adminLabel": v("Shared banner")}}}}),
    MENU,
]
real = "\n".join(["<!-- wp:divi/placeholder -->", b("section", {"module": {"meta": {"adminLabel": v("Reviews")}}, "builderVersion": "5.18.2"}, "\n" + b("row", V, "\n" + b("column", {"css": v({"mainElement": "margin: 0"}), **V}, "\n" + "\n\n".join(mods) + "\n") + "\n") + "\n"), "<!-- /wp:divi/placeholder -->"])

s, r = call("POST", "/content", {"title": "Real Divi, dry", "dry_run": True})
s2, new = call("POST", "/content", {"title": "Real Divi"})
check("A draft has no slug yet, and dry run says so too", r["slug"] == new["slug"] == "" and r["suggested_slug"] == "real-divi-dry" and new["suggested_slug"] == "real-divi", [r, new])
check("A new item comes with links to edit and preview it", f"post.php?post={new['id']}&action=edit" in new["edit_link"] and "preview=true" in new["preview_link"], new)
R = f"/content/{new['id']}/divi"
s, r = call("PATCH", R, {"content": real})
check("A whole layout with Divi's own picture placeholder is saved exactly, on a new page", s == 200 and raw(new["id"]) == real and not r["notes"], r)
edit = lambda *e: call("PATCH", R, {"edits": list(e)})
s, r = edit({"op": "set", "path": "0.0.0.1", "attrs": {"title": {"innerContent": v("Other")}}})
check("Edit another block next to a placeholder", s == 200 and HOLE in raw(new["id"]), r)
undo(r)
s, r = edit({"op": "set", "path": "0.0.0.0", "attrs": {"title": {"innerContent": v({"text": "Faster"})}}})
check("Edit another setting of the block that holds it", s == 200 and HOLE in raw(new["id"]) and "Faster" in raw(new["id"]), r)
undo(r)

fine = {
    "a percent-encoded drawing": "data:image/svg+xml;charset=utf-8," + urllib.parse.quote(SVG),
    "a drawing with a gradient, a title and an XML line": svg64('<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" aria-label="Description"><title>Logo</title><defs><linearGradient id="a"><stop offset="0" stop-color="#fff"/></linearGradient></defs><rect fill="url(#a)" width="9" height="9"/><use xlink:href="#a"/></svg>'),
    "a PNG": "data:image/png;base64,iVBORw0KGgo=",
}
wrong = {
    "javascript:": "javascript:alert(1)",
    "data:text/html": "data:text/html;base64," + base64.b64encode(b"<script>1</script>").decode(),
    "a script in the SVG": svg64("<svg xmlns=\"http://www.w3.org/2000/svg\"><script>1</script></svg>"),
    "a script behind a prefix": svg64('<svg xmlns:s="http://www.w3.org/2000/svg"><s:script>1</s:script></svg>'),
    "onload": svg64('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'),
    "onload after a slash": svg64('<svg/onload=alert(1)></svg>'),
    "foreign HTML": svg64('<svg><foreignObject><body>x</body></foreignObject></svg>'),
    "an animation": svg64('<svg><rect><set attributeName="href" to="javascript:alert(1)"/></rect></svg>'),
    "a link": svg64('<svg><a href="https://x.example"><rect/></a></svg>'),
    "an outside reference": svg64('<svg><use href="https://x.example/a.svg#b"/></svg>'),
    "an outside fill": svg64('<svg><rect fill="url(https://x.example/#b)"/></svg>'),
    "a style element": svg64('<svg><style>@import "https://x.example"</style></svg>'),
    "an entity": svg64('<!DOCTYPE svg [<!ENTITY x "y">]><svg>&x;</svg>'),
    "an encoded entity": svg64('<svg><use href="&#106;avascript:alert(1)"/></svg>'),
    "HTML called SVG": svg64("<html><svg></svg></html>"),
    "something that is not base64": "data:image/svg+xml;base64,PHN2Zy<b>",
    "a percent-encoded script": "data:image/svg+xml," + urllib.parse.quote("<svg><script>1</script></svg>"),
    "a space in front of a bad SVG": " data:image/ svg+xml;base64," + base64.b64encode(b"<svg><script>1</script></svg>").decode(),
}
src = lambda x: {"op": "set", "path": "0.0.0.0", "attrs": {"imageIcon": {"innerContent": v({"src": x})}}}
answers = {k: call("PATCH", R, {"edits": [src(x)], "dry_run": True}) for k, x in fine.items()}
check("Accepted as a picture: " + ", ".join(fine), all(s == 200 and r["changed"] for s, r in answers.values()), answers)
answers = {k: edit(src(x)) for k, x in wrong.items()}
check("Refused as a picture: " + ", ".join(wrong), all(s == 422 and code(r) == "gam_unsafe_html" for s, r in answers.values()) and raw(new["id"]) == real, {k: a for k, a in answers.items() if a[0] != 422})
s, r = edit({"op": "set", "path": "0.0.0.2", "attrs": {"button": {"innerContent": v({"linkUrl": svg64(SVG.replace("70", "71"))})}}})
check("Even a harmless SVG is refused as the address of a link", s == 422, r)

s, r = call("GET", R + "?outline_only=1")
col = r["outline"][0]["children"][0]["children"][0]["children"]
check("The outline shows text of other plugins' modules, and labels of shared items", col[3].get("text") == "Hover title" and col[5].get("label") == "Shared banner" and "text" not in col[4] and col[6]["label"] == "Menu" and col[6]["children"][0]["name"] == "divi/menu", col)
s, r = call("GET", "/divi/modules")
attrs = {i["name"]: i["attrs"] for i in r["items"]}
check("The module list has settings that are used here but not registered", {"module", "css", "imageIcon"} <= set(attrs["divi/blurb"]) and "css" in attrs["divi/column"] and {"autoplay", "speed", "loop"} <= set(attrs["dipi/carousel"]), attrs)

# Text may stay where it is, but that is no reason to accept it somewhere else.
def tricky(what, first, then):
    """The first edit is harmless; the second would turn the same text into code."""
    s, one = edit(first)
    was = raw(new["id"])
    s2, r2 = edit(then)
    check(what, s == 200 and s2 == 422 and code(r2) == "gam_unsafe_html" and raw(new["id"]) == was, [one, r2])
    undo(one)


extra = lambda name, value: {"module": {"decoration": {"attributes": v({"attributes": [{"id": "b1", "name": name, "value": value, "targetElement": "main"}]})}}}
s, r = edit({"op": "set", "path": "0.0.0.2", "attrs": {"button": {"innerContent": v({"linkUrl": HOLE})}}})
check("A picture on the page is not accepted as the link of a button", s == 422 and code(r) == "gam_unsafe_html" and raw(new["id"]) == real, r)
title = lambda t: {"op": "set", "path": "0.0.0.1", "attrs": {"title": {"innerContent": v(t)}}}
tricky("Saving \"onclick\" as a heading first doesn't allow it as an attribute", title("onclick"), {"op": "set", "path": "0.0.0.1", "attrs": extra("onclick", "alert(1)")})
tricky("... nor as another attribute's value", {"op": "set", "path": "0.0.0.1", "attrs": extra("title", "alert(1)")}, {"op": "set", "path": "0.0.0.1", "attrs": extra("onclick", "alert(1)")})
own = store(layout(b("text", {**extra("onclick", "track()"), "content": {"innerContent": v('<p>Map</p><iframe src="https://maps.example/x"></iframe>')}, **V}), b("code", {"content": {"innerContent": v("<script>track()</script>")}, **V}), b("heading", V)), "By an administrator")
O = f"/content/{own}/divi"
was = raw(own)
s, r = call("PATCH", O, {"edits": [{"op": "copy", "path": "0.0.0.0"}, {"op": "move", "path": "0.0.0.2", "parent": "0.0.0", "index": 0}, {"op": "copy", "path": "0"},
                                   {"op": "set", "path": "0.0.0.1", "attrs": {"content": {"innerContent": v('<p>Our map</p><iframe src="https://maps.example/x"></iframe>')}}}]})
check("Scripts, embeds and attributes of an administrator survive edits, copies and moves", s == 200 and raw(own).count("onclick") == 4 and raw(own).count("maps.example") == 4 and raw(own).count("\\u003cscript") == 2, r)
undo(r)
s, r = call("PATCH", O, {"content": was.replace("Map", "Plan")})
check("... and the whole layout sent back", s == 200 and "Plan" in raw(own), r)
undo(r)
moved = {
    "an attribute with another value": {"op": "set", "path": "0.0.0.0", "attrs": extra("onclick", "steal()")},
    "the attribute on another kind of block": {"op": "set", "path": "0.0.0.2", "attrs": extra("onclick", "track()")},
    "the script in another kind of block": {"op": "set", "path": "0.0.0.0", "attrs": {"content": {"innerContent": v("<script>track()</script>")}}},
}
answers = {k: call("PATCH", O, {"edits": [e]}) for k, e in moved.items()}
check("Refused, although it is on the page elsewhere: " + ", ".join(moved), all(s == 422 for s, _ in answers.values()) and raw(own) == was, answers)

between = lambda: raw(new["id"]).count("-->\n\n<!--")
COL = "0.0.0"
s, r = edit({"op": "insert", "parent": COL, "index": 0, "content": text("a")}, {"op": "insert", "parent": COL, "content": "\n" + text("z") + "\n"}, {"op": "copy", "path": COL + ".2"})
now = raw(new["id"])
check("Insert and copy keep the page's line breaks between neighbours", s == 200 and between() == len(mods) + 2 and "--><!--" not in now and "\n\n\n" not in now, now)
undo(r)
s, r = edit({"op": "move", "path": COL + ".0", "parent": COL, "index": 3}, {"op": "move", "path": COL + ".6", "parent": COL, "index": 0})
now = raw(new["id"])
check("Move leaves no extra blank lines", s == 200 and between() == len(mods) - 1 and "--><!--" not in now and "\n\n\n" not in now and len(now) == len(real), now)
undo(r)
s, r = edit({"op": "move", "path": COL + ".1", "parent": COL, "index": 4}, {"op": "move", "path": COL + ".4", "parent": COL, "index": 1})
s2, r2 = edit({"op": "copy", "path": "0"}, {"op": "remove", "path": "0"})
check("Moving a block there and back, or copying one and removing the first, gives the same page", s == s2 == 200 and not r["changed"] and raw(new["id"]) == real, [r, r2])
s, r = call("PATCH", D, {"edits": [{"op": "copy", "path": "0.0.0.0"}]})
check("A page without line breaks doesn't get any", s == 200 and raw(pid).count("\n") == original.count("\n"), raw(pid))
undo(r)
s, r = edit({"op": "set", "path": COL + ".4", "attrs": {"speed": {"advanced": {"desktop": {"value": None}}}}})
check("Removing the last setting of a group removes the group", s == 200 and '"speed"' not in raw(new["id"]) and '"loop":{"advanced"' in raw(new["id"]), r)
undo(r)
s, r = call("PATCH", D, {"edits": [{"op": "set", "path": "0.0.0.0", "attrs": {"customField": {"list": None}}}]})
check("... but not empty ones that were there before", s == 200 and '"customField":{"empty":{}}' in raw(pid), raw(pid))
undo(r)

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
check("Writing is refused when Divi 5 is not active", all(code(call(m, p, x)[1]) == "gam_no_divi" for m, p, x in [("PATCH", D, {"content": original}), ("PATCH", "/divi/design", change)]) and raw(pid) == original)
s, r = call("GET", D)
check("... reading still works", s == 200 and r["divi"] is False, r)
finish()
