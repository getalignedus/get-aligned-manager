"""Shared by the test_full_*.py files: helpers, two child themes to work on, and a full access key.
Settings come from the environment: GAM_URL, GAM_KEY_FILE, WP_CLI and WP_PATH, as printed by make-site.sh."""
import base64, http.cookiejar, json, os, re, shutil, subprocess, sys, time, urllib.error, urllib.parse, urllib.request

SITE = os.environ.get("GAM_URL", "http://localhost:8089")
BASE = SITE + "/wp-json/get-aligned-manager/v1"
PATH = os.environ.get("WP_PATH", "wp")
BLOG = open(os.environ.get("GAM_KEY_FILE", "key.txt")).read().strip()
WP = [os.environ.get("PHP", "php"), os.environ.get("WP_CLI", "wp-cli.phar"), "--allow-root", "--path=" + PATH]
CONTENT = os.path.join(PATH, "wp-content")
results = []


def call(method, path, body=None, key="full"):
    key = FULL if key == "full" else key
    url = path if path.startswith("http") else BASE + path
    req = urllib.request.Request(url, data=json.dumps(body).encode() if body is not None else None, method=method)
    req.add_header("Content-Type", "application/json")
    if key:
        req.add_header("X-GAM-Key", key)
    try:
        with urllib.request.urlopen(req, timeout=180) as r:
            raw, status = r.read(), r.status
    except urllib.error.HTTPError as e:
        raw, status = e.read(), e.code
    try:
        return status, json.loads(raw or b"null")
    except ValueError:
        return status, {"code": "not_json", "raw": raw.decode(errors="replace")[:500]}


def wp(code):
    r = subprocess.run(WP + ["eval", code], capture_output=True, text=True)
    return (r.stdout + ("" if r.returncode == 0 else r.stderr[:500])).strip()


def check(name, cond, detail=""):
    results.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + ("" if cond else "  -> " + str(detail)[:600]), flush=True)


def section(name):
    print("\n# " + name)


def code(r):
    return r.get("code") if isinstance(r, dict) else None


def page(url):
    try:
        with urllib.request.urlopen(url, timeout=60) as r:
            return r.status, r.read().decode(errors="replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode(errors="replace")


def undo(r, **more):
    return call("POST", f"/undo/{r['change_id']}", more or {})


def setting(**kw):
    php = ", ".join(f'"{k}"=>{json.dumps(v)}' for k, v in kw.items())
    wp(f'update_option("gam_settings", array_merge(get_option("gam_settings"), [{php}]));')


class Admin:
    """A browser session in wp-admin."""

    def __init__(self, user, password):
        self.open_ = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.get("/wp-login.php")
        self.post("/wp-login.php", {"log": user, "pwd": password, "testcookie": "1", "redirect_to": SITE + "/wp-admin/"})

    def _go(self, req):
        try:
            with self.open_.open(req, timeout=180) as r:
                return r.status, r.read().decode(errors="replace")
        except urllib.error.HTTPError as e:
            return e.code, e.read().decode(errors="replace")

    def get(self, path):
        return self._go(urllib.request.Request(SITE + path))

    def post(self, path, data):
        return self._go(urllib.request.Request(SITE + path, data=urllib.parse.urlencode(data).encode()))

    def settings(self):
        return self.get("/wp-admin/options-general.php?page=get-aligned-manager")[1]

    def nonce(self, action, extra=""):
        for form in re.findall(r"<form.*?</form>", self.settings(), re.S):
            if f'name="action" value="{action}"' in form and extra in form:
                return re.search(r'name="_wpnonce" value="([^"]+)"', form).group(1)
        return ""

    def save(self, **switches):
        html = self.settings()
        nonce = re.search(r"name=.option_page. value=.gam_settings_group.*?name=\"_wpnonce\" value=\"([^\"]+)\"", html, re.S).group(1)
        data = {"option_page": "gam_settings_group", "action": "update", "_wpnonce": nonce, "gam_settings[publish_mode]": "publish",
                "gam_settings[daily_post_limit]": "20", "gam_settings[max_image_mb]": "10", "gam_settings[allow_own_edits]": "1"}
        data.update({f"gam_settings[{k}]": "1" for k, v in switches.items() if v})
        return self.post("/wp-admin/options.php", data)

    def create_key(self, label, **fields):
        data = {"action": "gam_create_key", "_wpnonce": self.nonce("gam_create_key"), "label": label}
        data.update(fields)
        _, html = self.post("/wp-admin/admin-post.php", data)
        m = re.search(r'value="(gam_[a-f0-9]{12}\.[A-Za-z0-9]{40})"', html)
        return (m.group(1) if m else None), html


# ---------------------------------------------------------------- child themes to work on
themes = os.path.join(CONTENT, "themes")
for name, parent in (("classic-child", "twentytwentyone"), ("block-child", "twentytwentytwo")):
    d = os.path.join(themes, name)
    shutil.rmtree(d, ignore_errors=True)
    os.makedirs(os.path.join(d, "inc"))
    open(os.path.join(d, "style.css"), "w").write(f"/*\nTheme Name: {name}\nTemplate: {parent}\nVersion: 1.0\n*/\nbody {{ margin: 0; }}\n")
    open(os.path.join(d, "functions.php"), "w").write("<?php\n// Child theme.\n")
    open(os.path.join(d, "inc", "extra.txt"), "w").write("extra")
os.symlink("/etc", os.path.join(themes, "classic-child", "outside"))
os.symlink(os.path.join(PATH, "wp-config.php"), os.path.join(themes, "classic-child", "config.txt"))
open(os.path.join(themes, "classic-child", ".htaccess"), "w").write("# x\n")
wp('switch_theme("classic-child");')
wp('add_filter("wp_mail","__return_false"); wp_insert_user(["user_login"=>"shop","user_pass"=>"shop-pass","user_email"=>"shop@example.com","role"=>"editor"]); $u=get_user_by("login","shop"); $u->add_cap("manage_options");')


admin = Admin("admin", "admin-pass")
FULL, html = admin.create_key("Full key", level="full", confirm_full="1")
if not FULL:
    sys.exit("No full key was made; is this a fresh site?")


def finish():
    log = os.path.join(CONTENT, "debug.log")
    lines = open(log, errors="replace").read().splitlines() if os.path.exists(log) else []
    # The broken test packages cause errors on purpose.
    lines = [l for l in lines if "get-aligned-manager" in l and "missing_function" not in l]
    check("No PHP errors from the plugin", not lines, lines[:3])
    passed = sum(1 for _, ok in results if ok)
    print(f"\n{passed}/{len(results)} passed")
    sys.exit(0 if passed == len(results) else 1)
