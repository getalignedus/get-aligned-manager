# The real Beaver Builder (free version), GeneratePress and GenerateBlocks. Needs a fresh site with those copied
# into wp-content (plugins/beaver-builder-lite-version, plugins/generateblocks, themes/generatepress); see README.md.
from full_common import *

admin.save(enabled=1, allow_full=1)
print(wp('activate_plugin("beaver-builder-lite-version/fl-builder.php"); activate_plugin("generateblocks/plugin.php"); switch_theme("generatepress"); echo "ready";'))
time.sleep(3)

# ---------------------------------------------------------------- Beaver Builder
section("Beaver Builder")
MAKE = r'''kses_remove_filters(); wp_set_current_user(1);
$id = wp_insert_post(["post_type"=>"page","post_status"=>"publish","post_title"=>"Beaver"]);
FLBuilderModel::set_post_id($id); FLBuilderModel::enable(); add_filter("fl_builder_model_is_builder_active","__return_true");
$_GET["fl_builder"]=1; $m="FLBuilderModel";
$put=function($data,$id){ foreach(["draft","published"] as $s){ FLBuilderModel::update_layout_data(unserialize(serialize($data)),$s,$id);} };
$n=function($id,$type,$parent,$pos,$settings){ return (object)["node"=>$id,"type"=>$type,"parent"=>$parent,"position"=>$pos,"settings"=>$settings]; };
$mod=function($type,$with){ $d=FLBuilderModel::get_module_defaults($type); foreach($with as $k=>$v){$d->$k=$v;} return $d; };
$col=function($size){ $d=FLBuilderModel::get_col_defaults(); $d->size=$size; return $d; };
$data=[
 "row1"=>$n("row1","row",null,0,FLBuilderModel::get_row_defaults()),
 "grp1"=>$n("grp1","column-group","row1",0,""),
 "col1"=>$n("col1","column","grp1",0,$col("50")), "col2"=>$n("col2","column","grp1",1,$col("50")),
 "head1"=>$n("head1","module","col1",0,$mod("heading",["heading"=>"Hello \\ \"you\" 日本","tag"=>"h2"])),
 "text1"=>$n("text1","module","col1",1,$mod("rich-text",["text"=>"<p>First <strong>words</strong></p>"])),
 "html1"=>$n("html1","module","col2",0,$mod("html",["html"=>"<script>var a = \"1\";</script><iframe src=\"https://maps.example/\"></iframe>"])),
 "btn1"=>$n("btn1","module","col2",1,$mod("button",["text"=>"Go","link"=>"https://x.example/"])),
];
$put($data,$id); FLBuilderModel::update_layout_settings((object)["css"=>".a{color:red}","js"=>""],"published",$id); echo $id;'''
pid = int(re.findall(r"\d+$", wp(MAKE))[0])
L = f"/content/{pid}/layout"


def stored(key="_fl_builder_data"):
    return wp(f'echo md5(serialize(get_post_meta({pid},"{key}",true)));')


def edit(*edits, **more):
    return call("PATCH", L, {"edits": list(edits), **more})


front = lambda: page(f"{SITE}/?page_id={pid}")
s, r = call("GET", "/status")
b = [x for x in r["page_builders"] if x["id"] == "beaver"]
check("/status names Beaver Builder and how it was tested", b and b[0]["editable"] and b[0]["tested"] == "with the real builder" and b[0]["route"] == "/content/{id}/layout", r["page_builders"])
original = stored()
s, r = call("GET", L)
col = r["outline"][0]["children"][0]["children"][0]["children"] if s == 200 else []
check("Read the layout", s == 200 and [c["type"] for c in col] == ["heading", "rich-text"] and col[0]["text"].startswith("Hello"), r)
whole = r.get("content")
s, r = call("PATCH", f"/content/{pid}", {"content": "x"})
check("A plain content edit is refused", s == 409 and "/layout" in r["message"], r)
s, r = call("PATCH", L, {"content": whole, "dry_run": True})
check("Sending the whole layout back changes nothing", s == 200 and r["changed"] is False, r)
heading = {"op": "set", "path": "0.0.0.0", "type": "heading", "settings": {"heading": "New \\ \"title\" 日本", "font_size": 30}}
s, r = edit(heading, dry_run=True)
check("Dry run changes nothing", s == 200 and r["changed"] and stored() == original, r)
front()  # Makes the CSS file.
s, r = edit(heading)
first = r
s2, html = front()
check("Change a heading; the page shows it", s == 200 and s2 == 200 and "New \\ &quot;title&quot; 日本" in html.replace('"title"', "&quot;title&quot;"), (r, re.findall(r"fl-heading.{200}", html)[:2]))
check("... and everything else stays", "<script>var a = \"1\";</script>" in html and wp(f'echo json_encode(FLBuilderModel::get_layout_settings("published",{pid})->css);') == '".a{color:red}"', html[:300])
check("... published and draft are the same, so the builder opens this version", stored() == stored("_fl_builder_draft"))
check("... the plain copy for search is new too", "First <strong>words" in wp(f'echo get_post({pid})->post_content;') and "title" in wp(f'echo get_post({pid})->post_content;'))
s, r = undo(first)
check("Undo puts it back exactly", s == 200 and stored() == original, (r, stored(), original))
SVG = "data:image/svg+xml;base64," + base64.b64encode(b'<svg xmlns="http://www.w3.org/2000/svg"><rect width="9" height="9"/></svg>').decode()
s, r = edit({"op": "insert", "parent": "0.0.1", "data": {"type": "photo", "settings": {"photo_source": "url", "photo_url": SVG}}})
s2, r2 = edit({"op": "set", "path": "0.0.1.1", "settings": {"link": SVG}})
s3, r3 = edit({"op": "set", "path": "0.0.0.1", "settings": {"text": "<script>var a = \"1\";</script>"}})
check("A picture on the page is not accepted as a link, nor its script in another module", s == 200 and s2 == s3 == 422, (r, r2, r3))
undo(r)
s, r = edit({"op": "copy", "path": "0.0.1.0"}, {"op": "move", "path": "0.0.1.0", "parent": "0.0.0", "index": 0})
check("An existing script can be copied and moved", s == 200 and front()[1].count("var a = \"1\"") == 2, r)
undo(r)
s, r = edit({"op": "insert", "parent": "0.0.1", "index": 0, "data": {"type": "heading", "settings": {"heading": "Inserted"}}},
            {"op": "copy", "path": "0.0.0.1"}, {"op": "move", "path": "0.0.1.2", "parent": "0.0.0", "index": 0}, {"op": "remove", "path": "0.0.1.1"})
s2, html = front()
o = r["outline"][0]["children"][0]["children"] if s == 200 else []
check("Insert, copy, move and remove", s == 200 and [c["type"] for c in o[0]["children"]] == ["button", "heading", "rich-text", "rich-text"] and [c["type"] for c in o[1]["children"]] == ["heading"] and "Inserted" in html and "maps.example" not in html, r)
ids = [c["id"] for c in o[0]["children"]] if o else []
check("... every element has its own id", len(set(ids)) == 4, ids)
s, r = undo(r)
check("... and undo", s == 200 and stored() == original, r)
s, r = edit({"op": "insert", "data": {"type": "row", "children": [{"type": "column-group", "children": [{"type": "column", "children": [{"type": "rich-text", "settings": {"text": "<p>Left side</p>"}}]}, {"type": "column", "children": [{"type": "button", "settings": {"text": "Call", "link": "tel:123"}}]}]}]}})
s2, html = front()
check("Insert a whole row with two columns", s == 200 and "Left side" in html and "tel:123" in html and wp(f'foreach(get_post_meta({pid},"_fl_builder_data",true) as $n) if($n->type=="column") echo $n->settings->size," ";') == "50 50 50 50", (r, html.count("Left side")))
undo(r)
for what, e in {
    "a script": {"op": "set", "path": "0.0.0.1", "settings": {"text": "<script>1</script>"}},
    "a script link": {"op": "set", "path": "0.0.1.1", "settings": {"link": "javascript:alert(1)"}},
    "JavaScript in an element's code box": {"op": "set", "path": "0.0.0.0", "settings": {"bb_js_code": "alert(1)"}},
    "a script tag as heading tag": {"op": "set", "path": "0.0.0.0", "settings": {"tag": "script"}},
    "an inserted script": {"op": "insert", "parent": "0.0.0", "data": {"type": "html", "settings": {"html": "<script>2</script>"}}},
}.items():
    s, r = edit(e)
    check("Refuse " + what, s == 422 and code(r) == "gam_unsafe_html" and stored() == original, r)
for what, e in {
    "a module directly in a row": {"op": "insert", "parent": "0", "data": {"type": "heading"}},
    "an unknown module": {"op": "insert", "parent": "0.0.0", "data": {"type": "no-such-module"}},
    "a column on the page": {"op": "insert", "data": {"type": "column"}},
}.items():
    s, r = edit(e)
    check("Refuse " + what, s == 422 and stored() == original, r)
wp(f'$d=get_post_meta({pid},"_fl_builder_draft",true); $d["head1"]->settings->heading="Unsaved"; update_post_meta({pid},"_fl_builder_draft",$d);')
s, r = edit(heading)
check("Unpublished changes in the builder are not overwritten", s == 409 and code(r) == "gam_unpublished_changes" and stored() == original, r)
s, r = edit(heading, discard_draft=True)
check("... unless asked to", s == 200, r)
undo(r)
wp(f'update_post_meta({pid},"_fl_builder_draft",wp_slash(get_post_meta({pid},"_fl_builder_data",true)));')
wp(f'$d=get_post_meta({pid},"_fl_builder_data",true); foreach(["_fl_builder_data","_fl_builder_draft"] as $k){{ $d=get_post_meta({pid},$k,true); $d["btn1"]->template_id="abc"; $d["btn1"]->template_node_id="def"; update_post_meta({pid},$k,map_deep($d,function($v){{return is_string($v)?wp_slash($v):$v;}})); }}')
s, r = edit({"op": "set", "path": "0.0.1.1", "settings": {"text": "x"}})
check("A shared (global) element is not edited on one page", s == 409 and code(r) == "gam_shared_item", r)
s, r = call("POST", f"/content/{pid}/copy", {"title": "Beaver copy"})
cid = r.get("id", 0)
s2, html = page(f"{SITE}/?page_id={cid}&preview=true")
check("Copy a page", s in (200, 201) and wp(f'echo md5(serialize(get_post_meta({cid},"_fl_builder_data",true)))==md5(serialize(get_post_meta({pid},"_fl_builder_data",true)))?1:0, get_post_meta({cid},"_fl_builder_data_settings",true)->css;') == "1.a{color:red}", r)
s, r = call("POST", "/content", {"title": "Fresh", "status": "publish"})
new = r["id"]
s, r = call("PATCH", f"/content/{new}/layout", {"builder": "beaver", "content": [{"type": "row", "children": [{"type": "column-group", "children": [{"type": "column", "children": [{"type": "heading", "settings": {"heading": "From nothing"}}]}]}]}]})
check("Build a new page from nothing", s == 200 and "From nothing" in page(f"{SITE}/?page_id={new}")[1], r)
s, r = undo(r)
check("... and undo", s == 200 and wp(f'echo json_encode(get_post_meta({new},"_fl_builder_enabled",true));') == '""', r)
check("The builder itself reads the edited page", wp(f'wp_set_current_user(1); echo count(FLBuilderModel::get_layout_data("published",{pid}));') == "8")

# ---------------------------------------------------------------- GenerateBlocks
section("GeneratePress and GenerateBlocks")
gb = '''<!-- wp:generateblocks/element {"uniqueId":"a1b2c3d4","tagName":"section","styles":{"paddingTop":"40px"},"css":".gb-element-a1b2c3d4{padding-top:40px}"} -->
<section class="gb-element-a1b2c3d4"><!-- wp:generateblocks/text {"uniqueId":"b1b2c3d4","tagName":"h2","styles":{"color":"#ff0000"},"css":".gb-text-b1b2c3d4{color:#ff0000}"} -->
<h2 class="gb-text gb-text-b1b2c3d4">Our \\u0026 work {{post_title}}</h2>
<!-- /wp:generateblocks/text --></section>
<!-- /wp:generateblocks/element -->'''
s, r = call("POST", "/content", {"title": "Blocks page", "status": "publish", "content": gb})
check("GenerateBlocks refuses new dynamic text from an access key, as it does for anyone but administrators", s == 403 and "dynamic data" in r["message"], r)
s, r = call("POST", "/content", {"title": "Plain blocks", "status": "publish", "content": gb.replace(" {{post_title}}", "")})
check("... and takes everything else", s in (200, 201), r)
plain = r.get("id", 0)
s, r = call("PATCH", f"/content/{plain}", {"replace": [{"find": "work<", "with": "work &#123;{post_title}}<"}]})
check("... also when it is written in a hidden way", s == 403 or "Plain blocks</h2>" not in page(f"{SITE}/?page_id={plain}")[1], r)
s, r = call("PATCH", f"/content/{plain}", {"replace": [{"find": '"tagName":"h2"', "with": '"tagName":"h2","x":"\\u007b\\u007bpost_title}}"'}]})
check("... or in a setting", s == 403 or wp(f'echo get_post_meta({plain},"_generateblocks_untrusted_dynamic_content",true)?1:0;') == "1", r)
gid = int(wp('kses_remove_filters(); wp_set_current_user(1); echo wp_insert_post(["post_type"=>"page","post_status"=>"publish","post_title"=>"Blocks page","post_content"=>wp_slash(base64_decode("' + base64.b64encode(gb.encode()).decode() + '"))]);'))
raw = lambda i: base64.b64decode(wp(f'echo base64_encode(get_post({i})->post_content);')).decode()
check("A page made by an administrator", raw(gid) == gb, (r, raw(gid) if gid else ""))
s2, html = page(f"{SITE}/?page_id={gid}")
check("... shows with its CSS and its dynamic text", "gb-text-b1b2c3d4{color:#ff0000}" in html and "work Blocks page</h2>" in html, re.findall(r"<section class=.gb.{0,300}", html, re.S))
s, r = call("PATCH", f"/content/{gid}", {"replace": [{"find": "work {{", "with": "projects {{"}, {"find": '"#ff0000"}', "with": '"#00ff00"}'}, {"find": "{color:#ff0000}", "with": "{color:#00ff00}"}]})
s2, html = page(f"{SITE}/?page_id={gid}")
check("Change a text and a color", s == 200 and "color:#00ff00" in html and "projects Blocks page</h2>" in html, r)
s, r = undo(r)
check("... and undo", s == 200 and raw(gid) == gb, r)
s, r = call("POST", "/content", {"type": "wp_block", "title": "Shared call to action", "status": "publish", "content": "<!-- wp:paragraph -->\n<p>Call us</p>\n<!-- /wp:paragraph -->"})
bid = r.get("id", 0)
s, r = call("POST", "/content", {"title": "Uses it", "status": "publish", "content": f'<!-- wp:block {{"ref":{bid}}} /-->'})
use = r.get("id", 0)
call("PATCH", f"/content/{bid}", {"replace": [{"find": "Call us", "with": "Call us today"}]})
check("A synced pattern can be made and changed, and shows on the page", "Call us today" in page(f"{SITE}/?page_id={use}")[1])

finish()
