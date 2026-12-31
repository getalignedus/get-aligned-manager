# A real minor WordPress update. Usage, on a site running for example 7.1.4:
#   python3 tests/test_core.py FOLDER_WITH_7.1.5
# The folder is a WordPress git checkout; make-site.sh keeps them as WORK_DIR/src/wp-VERSION.
import zipfile

from full_common import *

setting(allow_full=True)
src = sys.argv[1]
version = lambda text: re.search(r"\$wp_version = '([^']+)'", text).group(1)
new_version = version(open(src + "/wp-includes/version.php").read())
old_version = wp('echo get_bloginfo("version");')
wp('switch_theme("classic-child");')


def package(v, broken=False):
    with zipfile.ZipFile(f"{PATH}/wp-content/core-{v}.zip", "w", zipfile.ZIP_STORED) as z:
        for d, dirs, files in os.walk(src):
            dirs[:] = [x for x in dirs if x != ".git"]
            for f in files:
                full = os.path.join(d, f)
                rel = os.path.relpath(full, src)
                if rel == "wp-includes/version.php":
                    z.writestr("wordpress/" + rel, open(full).read().replace(new_version, v))
                elif broken and rel == "wp-includes/link-template.php":
                    z.writestr("wordpress/" + rel, "<?php gam_missing_function();")
                else:
                    z.write(full, "wordpress/" + rel)
    open(PATH + "/wp-content/mu-plugins/core.php", "w").write("<?php add_filter('gam_test_core_reply', function ($r, $url, $args) { $v = '" + v + """';
if (false !== strpos($url, '/core/version-check/')) return ['headers'=>[],'body'=>json_encode(['offers'=>[['response'=>'autoupdate','download'=>"https://downloads.wordpress.org/release/wordpress-$v.zip",'locale'=>'en_US','packages'=>['full'=>"https://downloads.wordpress.org/release/wordpress-$v.zip",'no_content'=>false,'new_bundled'=>false,'partial'=>false,'rollback'=>false],'current'=>$v,'version'=>$v,'php_version'=>'7.2.24','mysql_version'=>'5.0','new_bundled'=>'6.7','partial_version'=>false]],'translations'=>[]]),'response'=>['code'=>200,'message'=>''],'cookies'=>[],'filename'=>null];
if (false !== strpos($url, "wordpress-$v.zip")) { copy(WP_CONTENT_DIR . "/core-$v.zip", $args['filename']); return ['headers'=>[],'body'=>'','response'=>['code'=>200,'message'=>''],'cookies'=>[],'filename'=>$args['filename']]; }
return $r; }, 10, 3);""")
    time.sleep(3)  # PHP caches files for two seconds.


package(new_version)
s, r = call("GET", "/core?refresh=1")
check("The minor update is offered", s == 200 and r["version"] == old_version and r["minor_update"] == new_version, r)
s, r = call("POST", "/core/update", {})
check("WordPress is updated and the site checked", s == 200 and r["old_version"] == old_version and r["health"]["status"] == "ok", r)
check("The new version is running", wp('echo get_bloginfo("version");') == new_version and page(SITE + "/")[0] == 200)
s, u = undo(r)
check("It is plainly not undoable, with the old version named", s == 409 and old_version in u["message"], u)
broken = ".".join(new_version.split(".")[:2]) + ".98"
package(broken, True)
call("GET", "/core?refresh=1")
s, r = call("POST", "/core/update", {})
check("A WordPress update that breaks the site is reported clearly", s >= 500 and old_version != broken and new_version in json.dumps(r) and r.get("code") == "gam_site_broken", (s, r))
passed = sum(1 for _, ok in results if ok)
print(f"\n{passed}/{len(results)} passed")
sys.exit(0 if passed == len(results) else 1)
