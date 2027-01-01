#!/usr/bin/env python3
"""X-Direct Kurage Mind を本番（heteml /web/exbridge_jp/exdirect/mind/ ＝ https://www.exdirect.net/mind/）へ置く。

  cd /home/kojima/work && set -a; . aixec/.env; set +a
  /usr/bin/python3 kmind/scripts/deploy.py           # 置くものを並べるだけ（本番に繋がない）
  /usr/bin/python3 kmind/scripts/deploy.py --go      # 本当に置く

  - 置くのは mind/ のプログラムだけ（.htaccess・index.php・inc/）。**config.php と data/ の中身は上書きしない**
    （data/ が無ければ作り、data/.htaccess が無いときだけ置く）。config.php は人が置く（config.php.example を見本に）。
  - 置くファイルは git の HEAD と同じでなければ止める（commit してから置く）。
  - 本番に同じ名前のファイルがあれば、控えを mind/data/bak/<名前>.bak-<日時> に取ってから置く（data/ は外から読めない）。
  - 置いたら読み戻して md5 を確かめ、https://www.exdirect.net/mind/ が開くこと・data/ と inc/ が外から読めないことを確かめる。
  - data/ の権限は kvcart の kv_data/ に合わせる（kvcart と同じく PHP が SQLite を書くため）。
"""
import argparse, datetime, ftplib, hashlib, io, os, re, subprocess, sys, urllib.request, urllib.error
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
ROOT = "/web/exbridge_jp/exdirect"
MIND = ROOT + "/mind"
URL = "https://www.exdirect.net/mind/"
FILES = [".htaccess", "index.php", "ogp.png", "inc/.htaccess", "inc/edition.php", "inc/lib.php", "inc/admin.php", "inc/mcp.php", "inc/agent.php", "inc/review.php", "inc/help.php", "inc/epub.php", "inc/demo.php", "inc/referral.php", "inc/giftcard.php", "inc/ondemand.php", "inc/press.php", "inc/press.json", "inc/series.php", "inc/series.json", "inc/category.php", "inc/categories.json", "img/series/shinjigyou.png", "inc/kapp_apps.json", "inc/fonts/NotoSansJP-Regular.otf", "inc/fonts/NotoSansJP-Bold.otf", "inc/fonts/OFL.txt", "img/kurage-mind.webp"]
# 本ごとの売り・よくある質問・関連記事（inc/books/<slug>.json・2026-12-15）。git に入っているものだけ置く
# Kurage 出版の紹介ページの挿絵（img/press/*.jpg・2026-12-24）
FILES += sorted("img/press/" + p.name for p in (REPO / "mind" / "img" / "press").iterdir() if p.suffix in (".jpg", ".png"))
# Kurage Mind On Demand の挿絵（img/ondemand/*.jpg・2026-12-30）
FILES += sorted("img/ondemand/" + p.name for p in (REPO / "mind" / "img" / "ondemand").glob("*.jpg"))
# 分類のページの見出し画像（img/category/<slug>.png・ogp/render_category.py・2027-01-02）
FILES += sorted("img/category/" + p.name for p in (REPO / "mind" / "img" / "category").glob("*.png"))
FILES += sorted("inc/books/" + p.name for p in (REPO / "mind" / "inc" / "books").glob("*.json"))
DATA_HTACCESS = b"# \xe6\x9c\xac\xe3\x81\xae\xe4\xb8\xad\xe8\xba\xab\xe3\x83\xbbDB \xe3\x81\xaf\xe5\xa4\x96\xe3\x81\x8b\xe3\x82\x89\xe8\xaa\xad\xe3\x81\xbe\xe3\x81\x9b\xe3\x81\xaa\xe3\x81\x84\nRequire all denied\n"

ap = argparse.ArgumentParser()
ap.add_argument("--go", action="store_true", help="本当に置く")
a = ap.parse_args()
md5 = lambda b: hashlib.md5(b).hexdigest()

local = {}
for fn in FILES:
    b = (REPO / "mind" / fn).read_bytes()
    head = subprocess.run(["git", "-C", str(REPO), "show", "HEAD:mind/" + fn], capture_output=True)
    if head.returncode != 0 or head.stdout != b:
        sys.exit(f"{fn}: git の HEAD と違う（commit してから置く）")
    local[fn] = b
    print(f"置くもの: mind/{fn} {len(b):,} バイト md5 {md5(b)[:10]}")
import json as _json
_order = {}
for fn in FILES:
    if fn.startswith("inc/books/"):
        try: _j = _json.loads(local[fn].decode("utf-8"))
        except Exception as e: sys.exit(f"{fn}: JSON が壊れている（{e}）")
        if _j.get("order") is not None:
            _order.setdefault(_j["order"], []).append(fn[10:-5])
# 一覧の順番（order）は1冊に1つ。2〜4 は固定（2026-12-29 ユーザー指示）
for _n, _s in sorted(_order.items()):
    if len(_s) > 1: sys.exit(f"一覧の順番 order {_n} が重なっている: {', '.join(_s)}")
for _n, _s in {2: "mind-vision", 3: "seisan-kanri", 4: "qr-system"}.items():
    if _order.get(_n) != [_s]: sys.exit(f"一覧の {_n} 番目は {_s} に固定（今は {_order.get(_n)}）")
for fn in ("index.php", "inc/lib.php", "inc/admin.php", "inc/edition.php", "inc/mcp.php", "inc/agent.php", "inc/review.php", "inc/help.php", "inc/epub.php", "inc/demo.php", "inc/referral.php", "inc/giftcard.php", "inc/ondemand.php", "inc/press.php", "inc/series.php", "inc/category.php"):
    r = subprocess.run(["php", "-l", str(REPO / "mind" / fn)], capture_output=True, text=True)
    if r.returncode != 0:
        sys.exit(f"php -l で止める: {fn}\n{r.stdout}{r.stderr}")
# どの分類にも入っていない本・画像の無い分類があれば止める（2027-01-02）
r = subprocess.run([sys.executable, str(REPO / "scripts" / "category_check.py")], capture_output=True, text=True)
print(r.stdout.strip())
if r.returncode != 0:
    sys.exit("mind/inc/categories.json に本の分類を足してから置く")
# 本の枠に出す Kurage App Store の商品（名前・5時間以内の導入支援の対象か）が、今の商品ページと同じか（2026-12-25）
r = subprocess.run([sys.executable, str(REPO / "scripts" / "build_kapp_apps.py"), "--check"], capture_output=True, text=True)
print(r.stdout.strip())
if r.returncode != 0:
    sys.exit("inc/kapp_apps.json が古い（scripts/build_kapp_apps.py を流して commit してから置く）\n" + r.stderr)
print("上書きしないもの: mind/config.php・mind/data/ の中身")
if not a.go:
    print("--go が無いので置いていない")
    sys.exit(0)

stamp = datetime.datetime.now().strftime("%Y%m%d-%H%M%S")
f = ftplib.FTP(); f.encoding = "utf-8"
f.connect(os.environ["FTP_HOST"], 21, timeout=60); f.login(os.environ["FTP_USER"], os.environ["FTP_PASS"])
f.voidcmd("TYPE I")


def exists(path):
    try:
        f.size(path); return True
    except ftplib.error_perm:
        return False


def get(path):
    b = bytearray(); f.retrbinary("RETR " + path, b.extend); return bytes(b)


def mkd(path):
    try:
        f.mkd(path)
    except ftplib.error_perm:
        pass


def mode_of(parent, name):
    lines = []
    f.retrlines("LIST " + parent, lines.append)
    for ln in lines:
        if ln.split()[-1] == name:
            perm = ln.split()[0]
            bits = perm[1:10]
            val = 0
            for i, ch in enumerate(bits):
                if ch != "-":
                    val |= 1 << (8 - i)
            return perm, val
    return None, None


for d in (MIND, MIND + "/inc", MIND + "/inc/fonts", MIND + "/inc/books", MIND + "/img", MIND + "/img/series", MIND + "/img/category", MIND + "/img/ondemand", MIND + "/data", MIND + "/data/bak"):
    mkd(d)
kvp, kvmode = mode_of(ROOT, "kv_data")
mdp, mdmode = mode_of(MIND, "data")
print(f"kv_data の権限 {kvp}・mind/data の権限 {mdp}")
if kvmode is not None and mdmode != kvmode:
    for d in ("data", "data/bak"):
        try:
            f.sendcmd(f"SITE CHMOD {kvmode:o} {MIND}/{d}")
        except ftplib.error_perm as e:
            print(f"権限を合わせられなかった {d}: {e}")
    print(f"mind/data の権限を kv_data と同じ {kvmode:o} にした")
if not exists(MIND + "/data/.htaccess"):
    f.storbinary(f"STOR {MIND}/data/.htaccess", io.BytesIO(DATA_HTACCESS))
    print("置いた data/.htaccess（外から読ませない）")

for fn, b in local.items():
    p = f"{MIND}/{fn}"
    if exists(p):
        old = get(p)
        if old == b:
            print(f"同じなので置かない: {fn}")
            continue
        bk = f"{MIND}/data/bak/{fn.replace('/', '_')}.bak-{stamp}"
        f.storbinary("STOR " + bk, io.BytesIO(old))
        print(f"控え data/bak/{fn.replace('/', '_')}.bak-{stamp}")
    f.storbinary("STOR " + p, io.BytesIO(b))
    print(f"置いた {fn}: md5 {'一致' if md5(get(p)) == md5(b) else '不一致'}")
print("config.php: " + ("ある（触っていない）" if exists(MIND + "/config.php") else "まだ無い。人が config.php.example を見本に作って置く"))
f.quit()


def fetch(u):
    try:
        with urllib.request.urlopen(urllib.request.Request(u, headers={"User-Agent": "kmind-deploy"}), timeout=30) as res:
            return res.status, res.read()
    except urllib.error.HTTPError as e:
        return e.code, e.read()


st, b = fetch(URL)
print(f"{URL}: HTTP {st}・{'X-Direct Kurage Mind が出ている' if 'X-Direct Kurage Mind'.encode() in b else '本文を確かめて（' + b[:120].decode('utf-8', 'replace') + '）'}")
for p in ("data/mind.sqlite", "data/.htaccess", "inc/lib.php", "config.php"):
    st, b = fetch(URL + p)
    print(f"{URL}{p}: HTTP {st}（403 か 404 なら外から読めない）")
