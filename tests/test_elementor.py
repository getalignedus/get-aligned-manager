# Real Elementor. Usage: like the other full access suites, on a site where Elementor is installed and active.
from full_common import *

setting(allow_full=True)
plain_wp = wp


def wp(code):
    return plain_wp(code).split("PHP: ")[0].strip()  # Elementor prints notices on the command line.


s, r = call("GET", "/status")
check("/status reports the real Elementor", [b["id"] for b in r["page_builders"]] == ["elementor"] and r["page_builders"][0]["editable"], r)
version = r["page_builders"][0]["version"]

# A page saved by Elementor's own code, as its editor does.
made = wp('''wp_set_current_user(1); $d = \\Elementor\\Plugin::$instance->documents->create("wp-page", ["post_title"=>"Made in Elementor","post_status"=>"publish"]);
$d->save(["elements"=>[["id"=>"aaaaaa1","elType"=>"container","isInner"=>false,"settings"=>["flex_direction"=>"column","background_background"=>"classic","background_color"=>"#112233"],"elements"=>[
["id"=>"aaaaaa2","elType"=>"widget","widgetType"=>"heading","settings"=>["title"=>"Original \\"heading\\" & more","title_color"=>"#445566"],"elements"=>[]],
["id"=>"aaaaaa3","elType"=>"widget","widgetType"=>"button","settings"=>["text"=>"Go","link"=>["url"=>"https://x.example/?a=1&b=2","is_external"=>"on","nofollow"=>"","custom_attributes"=>""]],"elements"=>[]],
["id"=>"aaaaaa4","elType"=>"widget","widgetType"=>"html","settings"=>["html"=>"<iframe src=\\"https://maps.example/x\\"></iframe><script>var gam=1;</script>"],"elements"=>[]]]]],"settings"=>["hide_title"=>"yes"]]);
echo $d->get_main_id();''')
check("Elementor made a page", made.isdigit(), made)
url = SITE + f"/?page_id={made}"
raw = f'echo md5(get_post_meta({made}, "_elementor_data", true));'
before = wp(raw)
_, html = page(url)
check("It shows on the site", "Original" in html and f"elementor-{made}" in html)
s, r = call("GET", f"/content/{made}/elementor")
check("Read it", s == 200 and len(r["data"][0]["elements"]) == 3 and r["page_settings"].get("hide_title") == "yes", r)
data = r["data"]
s, r = call("PATCH", f"/content/{made}/elementor", {"data": data})
check("Writing back the same data changes nothing", s == 200 and wp(raw) == before, r)
data[0]["elements"][0]["settings"]["title"] = "Changed by the API"
data[0]["elements"][0]["settings"]["title_color"] = "#ab12cd"
s, r = call("PATCH", f"/content/{made}/elementor", {"data": data})
changed = r
_, html = page(url)
css = html + "".join(page(u.replace("&#038;", "&"))[1] for u in re.findall(r"href='([^']+/elementor/css/post-[^']+)'", html))
check("An edit shows on the site, with fresh CSS; map and script are still there", s == 200 and "Changed by the API" in html and "#ab12cd" in css.lower() and "maps.example" in html and "var gam=1" in html, (r, html.count("elementor"), "#ab12cd" in css.lower()))
seen = wp(f'wp_set_current_user(1); $d = \\Elementor\\Plugin::$instance->documents->get({made}); $e = $d->get_elements_data(); echo $d->is_built_with_elementor() ? $e[0]["elements"][0]["settings"]["title"] : "NO";')
check("Elementor itself reads the edited page", seen == "Changed by the API", seen)
s, r = undo(changed)
check("Undo gives back exactly what Elementor saved", s == 200 and wp(raw) == before and "Original" in page(url)[1], r)

s, new = call("POST", "/content", {"title": "Made by the API", "status": "publish"})
s, r = call("PATCH", f"/content/{new['id']}/elementor", {"data": [{"id": "bbbbbb1", "elType": "container", "settings": {}, "elements": [{"id": "bbbbbb2", "elType": "widget", "widgetType": "heading", "settings": {"title": "Brand new"}, "elements": []}]}]})
_, html = page(SITE + f"/?page_id={new['id']}")
check("A new Elementor page made by the API shows on the site", s == 200 and "Brand new" in html and "elementor-widget-heading" in html, r)
ok = wp(f'wp_set_current_user(1); $d = \\Elementor\\Plugin::$instance->documents->get({new["id"]}); echo json_encode([$d->is_built_with_elementor(), $d->is_editable_by_current_user(), $d->save(["elements"=>$d->get_elements_data()])]);')
check("Elementor can open and save that page", ok == "[true,true,true]", ok)
print("Elementor " + version)
finish()
