#!/usr/bin/env python3
"""X-Direct Kurage Mind の通しの試験。本番には触れない・Stripe の本物の API は呼ばない。

  cd /home/kojima/work/kmind
  /usr/bin/python3 tests/e2e.py            # MIND_SHOTS=0 で画面の写真と印刷の PDF を省く

やること:
  1. outputs/testroot/ に本番と同じ形の写し（mind/・../kv_config.php（偽の鍵）・/img/brand/）を作る
  2. 偽の Stripe（tests/fake_stripe.py）と php -S を 18300 番台の空いているポートで起こす
     （php は sendmail_path で購入メールを outputs/test/mail.log に捕まえる）
  3. 確かめる（下の check の名前のとおり）
  4. 起こしたプロセスを PID で止める
"""
import base64, concurrent.futures, datetime, glob, hashlib, http.client, json, os, re, secrets, shutil, sqlite3, subprocess, sys, tempfile, time
import email, email.header, email.policy, struct
import urllib.parse
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
OUT = Path(os.environ.get("MIND_TEST_OUT") or REPO / "outputs")   # 並べて動かすときは置き場所とポートの始まりを分ける
TR = OUT / "testroot"
TD = OUT / "test"
SHOTS = OUT / "shots"
DATA = TR / "mind" / "data"
DB = DATA / "mind.sqlite"
MAIL = TD / "mail.log"
PY = "/usr/bin/python3"
SLUG, SLUG2 = "ai-kiban", "test-other"
TITLE = "AIシステム基盤の作り方"
PHRASE = "AIの活用には、4つの段階がある"   # 本文の h2 にしかない（紹介ページの目次は h1 だけ）
KV_KEY = "sk_test_mindfake_" + secrets.token_hex(8)   # 偽の ../kv_config.php に入れる鍵
API_TOKEN = secrets.token_hex(24)
ADMIN_PASS = "mind-test-" + secrets.token_hex(4)
CO, NM, EM = "試験商事株式会社", "試験 太郎", "taro@example.invalid"
fails = []
procs = []


def check(name, ok, extra=""):
    print(("OK  " if ok else "NG  ") + name + (f"  {extra}" if extra else ""), flush=True)
    if not ok:
        fails.append(name)


def free_ports(n):
    used = subprocess.run(["ss", "-ltn"], capture_output=True, text=True).stdout
    out = []
    for p in range(int(os.environ.get("MIND_TEST_PORT", "18300")), 18500):   # 試験の間だけ使う一時のポート（18300 番台が埋まっていたら 18400 番台）
        if f":{p} " not in used:
            out.append(p)
            if len(out) == n:
                return out
    sys.exit("18300〜18499 に空きが無い")


SP, PP = free_ports(2)   # 偽の Stripe・php -S
ORIGIN = f"http://127.0.0.1:{PP}"


def req(method, path, body=None, headers=None, port=None):
    c = http.client.HTTPConnection("127.0.0.1", port or PP, timeout=30)
    h = dict(headers or {})
    if isinstance(body, dict):
        body = urllib.parse.urlencode(body)
        h.setdefault("Content-Type", "application/x-www-form-urlencoded")
    c.putrequest(method, path, skip_accept_encoding=True)
    for k, v in h.items():
        c.putheader(k, v)
    if body is not None:
        b = body.encode("utf-8") if isinstance(body, str) else body
        c.putheader("Content-Length", str(len(b)))
        c.endheaders(b)
    else:
        c.endheaders()
    r = c.getresponse()
    data = r.read()
    hd = r.getheaders()
    c.close()
    return r.status, hd, data


def hget(hd, name):
    return [v for k, v in hd if k.lower() == name.lower()]


def get(path, cookie=None):
    st, hd, b = req("GET", path, headers={"Cookie": cookie} if cookie else None)
    return st, hd, b.decode("utf-8", "replace") if not b[:3] == b"\xff\xd8\xff" else b


def db():
    c = sqlite3.connect(DB)
    c.row_factory = sqlite3.Row
    return c


def q1(sql, *a):
    with db() as c:
        return c.execute(sql, a).fetchone()[0]


def tok_of(url):
    return re.search(r"[?&]k=([a-f0-9]+)", url).group(1)


def read_url(slug, tok=None):
    return f"/mind/read/{slug}" + (f"?k={tok}" if tok else "")


def mails():
    if not MAIL.exists():
        return []
    raw = MAIL.read_bytes()
    parts = [p for p in re.split(rb"(?m)^(?=To: )", raw) if p.strip()]
    return [email.message_from_bytes(p, policy=email.policy.default) for p in parts]


def run(cmd, **kw):
    return subprocess.run(cmd, capture_output=True, text=True, cwd=REPO, **kw)


# ---------------------------------------------------------------- 写しを作る
if TR.exists():
    shutil.rmtree(TR)
if TD.exists():
    shutil.rmtree(TD)
TD.mkdir(parents=True)
SHOTS.mkdir(parents=True, exist_ok=True)
shutil.copytree(REPO / "mind", TR / "mind", ignore=shutil.ignore_patterns("config.php", "data"))
(TR / "img" / "brand").mkdir(parents=True)
for fn in ("exbridge-logo.svg", "kurage-mascot.webp", "favicon.png"):
    shutil.copy("/home/kojima/work/kvcart/public/img/brand/" + fn, TR / "img" / "brand" / fn)
# 本番の kvcart の設定と同じ形（$KV_STRIPE['secret']）の偽物。mind は MIND_STRIPE_SECRET が空ならここを読む
(TR / "kv_config.php").write_text("<?php\ndeclare(strict_types=1);\ndefine('KV_BASE', '');\n$KV_SHOP = ['name' => 'X-Direct'];\n"
                                  f"$KV_STRIPE = ['publishable' => '', 'secret' => '{KV_KEY}', 'webhook' => ''];\n$KV_ADMIN = ['user' => 'admin', 'hash' => ''];\n")
ahash = run(["php", "-r", f"echo password_hash('{ADMIN_PASS}', PASSWORD_DEFAULT);"]).stdout.strip()
(TR / "mind" / "config.php").write_text("<?php\ndeclare(strict_types=1);\n"
                                        f"define('MIND_ADMIN_HASH', '{ahash}');\ndefine('MIND_API_TOKEN', '{API_TOKEN}');\n"
                                        f"define('MIND_SITE', '{ORIGIN}');\ndefine('MIND_STRIPE_API', 'http://127.0.0.1:{SP}/v1');\n")

# php -l
for f in sorted(glob.glob(str(REPO / "mind/**/*.php"), recursive=True)) + [str(REPO / "scripts/mind_cli.php"), str(REPO / "tests/router.php")]:
    r = run(["php", "-l", f])
    check(f"php -l {Path(f).relative_to(REPO)}", r.returncode == 0, r.stdout.strip()[:80])

# 本を置く（0.1・下書き）と、別の本（トークンが本をまたがないことを見る）
r = run([PY, "scripts/put_version.py", "--book", SLUG, "--version", "0.1", "--label", "下書き 0.1版", "--title", TITLE, "--price", "3000",
         "--data", str(DATA), "--site", ORIGIN])
print(r.stdout + r.stderr)
check("put_version.py で 0.1（下書き）を置いて登録", r.returncode == 0 and "登録 version: OK" in r.stdout)
r = run([PY, "scripts/put_version.py", "--book", SLUG2, "--version", "0.1", "--label", "下書き 0.1版", "--title", "試験の別の本", "--price", "1000",
         "--data", str(DATA), "--site", ORIGIN])
check("別の本も置ける", r.returncode == 0)
check("本の中身は data/books/<slug>/<version>/ に（画像も）", (DATA / "books" / SLUG / "0.1" / "index.html").is_file() and (DATA / "books" / SLUG / "0.1" / "images" / "cover.jpg").is_file())
r = run([PY, "scripts/put_version.py", "--book", SLUG, "--version", "0.1", "--label", "x", "--ftp"])
check("put_version.py --ftp は --go が無ければ置かない（本番に繋がない）", r.returncode == 0 and "--go が無いので置いていない" in r.stdout)
orig_img = (DATA / "books" / SLUG / "0.1" / "images" / "cover.jpg").read_bytes()

# ---------------------------------------------------------------- サーバーを起こす
procs.append(subprocess.Popen([PY, str(REPO / "tests/fake_stripe.py"), str(SP), KV_KEY], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True))
PHP_ARGS = ["php", "-d", f"sendmail_path=tee -a {MAIL} >/dev/null", "-d", "display_errors=0", "-d", "opcache.enable=0", "-d", f"error_log={TD / 'php_error.log'}"]
procs.append(subprocess.Popen(PHP_ARGS + ["-S", f"127.0.0.1:{PP}", "-t", str(TR), str(REPO / "tests/router.php")],
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True))
print(f"偽の Stripe :{SP}（PID {procs[0].pid}）・php -S :{PP}（PID {procs[1].pid}）")


def stop(p):
    import signal
    try:
        os.killpg(p.pid, signal.SIGTERM)
    except ProcessLookupError:
        return
    try:
        p.wait(5)
    except subprocess.TimeoutExpired:
        os.killpg(p.pid, signal.SIGKILL)


def php_server(workers=0):
    """php -S を起こす。workers>0 なら PHP_CLI_SERVER_WORKERS で本当に並べて動かす
    （Chrome は worker 版の php -S で画像の読み込みが止まるので、画面の試験はふつうの版で）。"""
    p = subprocess.Popen(PHP_ARGS + ["-S", f"127.0.0.1:{PP}", "-t", str(TR), str(REPO / "tests/router.php")], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                         env=dict(os.environ, **({"PHP_CLI_SERVER_WORKERS": str(workers)} if workers else {})), start_new_session=True)
    procs.append(p)
    for _ in range(50):
        try:
            req("GET", "/mind/")
            break
        except OSError:
            time.sleep(0.2)
    return p


for _ in range(50):
    try:
        req("GET", "/_ctl/log", port=SP); req("GET", "/mind/")
        break
    except OSError:
        time.sleep(0.2)


def stripe_log():
    return json.loads(req("GET", "/_ctl/log", port=SP)[2])


def stripe_paid(sid):
    return req("POST", f"/_ctl/paid/{sid}", body="", port=SP)[0] == 200


def shot(name, path, cookie_tok=None, admin=False, pdf=False):
    if os.environ.get("MIND_SHOTS") == "0":
        return
    from playwright.sync_api import sync_playwright
    with sync_playwright() as p:
        br = p.chromium.launch(headless=True)   # 新しいヘッドレス。既存の Chrome のプロファイルは開かない
        for w in (390, 1280):
            ctx = br.new_context(viewport={"width": w, "height": 900}, device_scale_factor=1)
            if cookie_tok:
                ctx.add_cookies([{"name": cookie_tok[0], "value": cookie_tok[1], "url": ORIGIN + "/mind/"}])
            pg = ctx.new_page()
            if admin:
                pg.goto(ORIGIN + "/mind/admin")
                pg.fill("input[name=password]", ADMIN_PASS)
                pg.click("button[type=submit]")
                pg.wait_for_load_state("load")
            pg.goto(ORIGIN + path, wait_until="load")
            pg.wait_for_timeout(200)
            over = pg.evaluate("document.documentElement.scrollWidth - window.innerWidth")
            check(f"画面 {name} {w}px 横にはみ出さない", over <= 0, f"はみ出し {over}px")
            if name.startswith("read"):
                pg.evaluate("window.scrollTo(0, document.body.scrollHeight * 0.3)")
                pg.wait_for_timeout(200)
                pg.screenshot(path=str(SHOTS / f"{name}-{w}-mid.png"))
                pg.evaluate("window.scrollTo(0, 0)")
            try:   # 長いページの写真は、ヘッドレスの Chrome が撮れずに落ちることがある。はみ出しの点検は済んでいるので、試験は続ける
                pg.screenshot(path=str(SHOTS / f"{name}-{w}.png"), full_page=not name.startswith("read"))
            except Exception as e:
                print(f"    （写真 {name}-{w}.png は撮れなかった: {str(e).splitlines()[0][:80]}）", flush=True)
            if pdf and w == 1280:
                pg.emulate_media(media="print")
                pdf1 = SHOTS / f"{name}-print.pdf"
                pg.pdf(path=str(pdf1), format="A4", print_background=False)   # 「背景のグラフィック」を切った印刷でも出るか
                pg.add_style_tag(content=".mdbk-wm{display:none!important}")
                pdf0 = TD / f"{name}-print-nowm.pdf"
                pg.pdf(path=str(pdf0), format="A4", print_background=False)
                from PIL import Image, ImageChops
                with tempfile.TemporaryDirectory(dir=TD) as td:
                    subprocess.run(["pdftoppm", "-gray", "-r", "30", str(pdf1), os.path.join(td, "a")], check=True)
                    subprocess.run(["pdftoppm", "-gray", "-r", "30", str(pdf0), os.path.join(td, "b")], check=True)
                    A = sorted(glob.glob(os.path.join(td, "a-*.pgm"))); B = sorted(glob.glob(os.path.join(td, "b-*.pgm")))
                    diff = [sum(1 for v in ImageChops.difference(Image.open(fa), Image.open(fb)).getdata() if v > 6) for fa, fb in zip(A, B)]
                with_wm = sum(1 for n in diff if n > 200)
                check(f"印刷（PDF）の全ページに透かし（{name}）", len(A) == len(B) and len(A) > 5 and with_wm == len(A),
                      f"{with_wm}/{len(A)} ページ（違う画素の最少 {min(diff) if diff else 0}）")
                txt = subprocess.run(["pdftotext", "-l", "1", str(pdf1), "-"], capture_output=True, text=True).stdout
                check(f"印刷の1ページ目の文字に透かし（会社名・版）（{name}）", CO in txt.replace(" ", "").replace("　", "") or CO in txt, "")
                subprocess.run(["pdftoppm", "-png", "-r", "60", "-f", "3", "-l", "3", str(pdf1), str(SHOTS / f"{name}-print-p")], check=False)
            ctx.close()
        br.close()


try:
    today = datetime.date.today().isoformat()
    # ---------------------------------------------------------------- 紹介ページ
    for path in ("/mind/", f"/mind/{SLUG}"):
        st, hd, h = get(path)
        if path == "/mind/":   # 一覧は電子書籍ストアの形（表紙・書名・価格・版。購入は本の紹介ページで）2026-12-15
            check("一覧 /mind/: 200・表紙・書名・版・価格（税込）・本へのリンク・ItemList", st == 200 and TITLE in h and "下書き 0.1版" in h and "3,000円" in h and "（税込）" in h
                  and f'href="/mind/{SLUG}"' in h and f'/mind/pub/{SLUG}/cover.jpg' in h and '"@type":"ItemList"' in h and 'class="mst"' in h, f"HTTP {st}")
            continue
        check(f"紹介 {path}: 200・書名・版・価格（税込）・購入ボタン", st == 200 and TITLE in h and "下書き 0.1版" in h and "3,000円" in h and "（税込）" in h
              and "応援して購入する" in h and f'href="/mind/buy/{SLUG}"' in h, f"HTTP {st}")
        if path != "/mind/":   # 本が2冊（試験の別の本）あるので /mind/ は一覧。1冊ならその本の紹介になる
            check(f"紹介 {path}: 目次（h1 の一覧）", "第1章　人をむしばむ働き方" in h and "付録D　失敗と決まり集" in h)
        if path != "/mind/":
            check(f"紹介 {path}: 商品ページの形（表紙・著者・登録情報・ずっと読める文・OGP）", f'src="{ORIGIN}/mind/pub/{SLUG}/cover.jpg?v=' in h and "登録情報" in h
                  and "いまの下書き 0.1版から、完全版（1.0版）が出たあとも、そのあとの改訂版も、追加の料金なしで、同じリンクからずっと読めます。" in h
                  and 'og:image" content="' in h and "summary_large_image" in h and "図</th><td>" in h)
            st2, hd2, im = req("GET", f"/mind/pub/{SLUG}/cover.jpg")
            check("表紙は誰でも見られる（JPEG）", st2 == 200 and im[:3] == b"\xff\xd8\xff", f"HTTP {st2}")
            cover_file = DATA / "books" / SLUG / "0.1" / "images" / "cover.jpg"
            old_mtime = cover_file.stat().st_mtime
            cover_file.touch()
            os.utime(cover_file, (old_mtime + 10, old_mtime + 10))
            _, _, updated = get(path)
            check("表紙を更新すると紹介ページの画像URLも変わる", f'/mind/pub/{SLUG}/cover.jpg?v={int(old_mtime) + 10}' in updated)
            st2, _, _ = req("GET", f"/mind/pub/{SLUG}/fig01.png")
            check("本文の図は公開の経路では出ない", st2 == 404, f"HTTP {st2}")
        check(f"紹介 {path}: 本文が出ない", PHRASE not in h and "mdbk-wm" not in h and "/read/" not in h and "<main" not in h)
        check(f"紹介 {path}: 検索に出してよい（noindex なし・canonical あり）", "noindex" not in h and not hget(hd, "X-Robots-Tag") and 'rel="canonical"' in h)
        check(f"紹介 {path}: ヘッダーにロゴと「X-Direct Kurage Mind」", '/img/brand/exbridge-logo.svg' in h and "X-Direct Kurage Mind" in h)
    st, _, h = get("/mind/no-such-book")
    check("知らない本の紹介は 404", st == 404)
    st, _, h = get(f"/mind/{SLUG2}")
    check("別の本の紹介も出る", st == 200 and "試験の別の本" in h)

    # ---------------------------------------------------------------- 招待を作る
    r = run([PY, "scripts/invite.py", "--book", SLUG, "--name", NM, "--company", CO, "--email", EM, "--data", str(DATA), "--site", ORIGIN])
    check("invite.py（引数）で招待を作って URL を出す", r.returncode == 0 and f"{ORIGIN}/mind/read/{SLUG}?k=" in r.stdout and "メールは送っていません" in r.stderr, r.stderr.strip())
    inv = tok_of(r.stdout)
    inv_id = q1("SELECT id FROM readers WHERE token=?", inv)
    check("トークンは推測できない長さ（40桁の16進・160ビット）", re.fullmatch(r"[a-f0-9]{40}", inv) is not None)
    csvf = TD / "invites.csv"
    csvf.write_text("name,company,email,note\n期限 花子,期限商事,hanako@example.invalid,期限の試験\n取消 次郎,取消工業,jiro@example.invalid,\n", encoding="utf-8")
    r = run([PY, "scripts/invite.py", "--book", SLUG, "--csv", str(csvf), "--days", "30", "--data", str(DATA), "--site", ORIGIN, "--out", str(TD / "invites_out.csv")])
    urls = re.findall(rf"{re.escape(ORIGIN)}/mind/read/{SLUG}\?k=[a-f0-9]+", r.stdout)
    check("invite.py（CSV・--days 30）で2人分の URL", r.returncode == 0 and len(urls) == 2 and (TD / "invites_out.csv").exists())
    exp_tok, rev_tok = tok_of(urls[0]), tok_of(urls[1])
    exp_at = q1("SELECT expires_at FROM readers WHERE token=?", exp_tok)
    check("--days 30 の期限が入る", exp_at is not None and exp_at[:10] == (datetime.date.today() + datetime.timedelta(days=30)).isoformat(), str(exp_at))
    env = dict(os.environ, MIND_API_TOKEN=API_TOKEN)
    r = run([PY, "scripts/invite.py", "--book", SLUG, "--name", "API 三郎", "--company", "API株式会社", "--api", ORIGIN + "/mind"], env=env)
    check("invite.py --api（管理の入口）でも作れる", r.returncode == 0 and f"/mind/read/{SLUG}?k=" in r.stdout, r.stderr.strip())
    r = run([PY, "scripts/invite.py", "--book", SLUG, "--name", "x", "--api", ORIGIN + "/mind"], env=dict(os.environ, MIND_API_TOKEN="wrong" * 6))
    check("合言葉が違うと管理の入口は 403（作られない）", r.returncode != 0 and q1("SELECT COUNT(*) FROM readers WHERE name='x'") == 0)
    st, _, _ = req("POST", "/mind/admin/api", body=json.dumps({"action": "invite", "book": SLUG, "name": "y"}), headers={"Content-Type": "application/json"})
    check("合言葉なしの管理の入口は 403", st == 403)
    inv2 = run([PY, "scripts/invite.py", "--book", SLUG2, "--name", "別本 四郎", "--data", str(DATA), "--site", ORIGIN])
    other_tok = tok_of(inv2.stdout)

    # ---------------------------------------------------------------- 招待で下書きを読む
    st, hd, h = get(read_url(SLUG, inv))
    no = f"No.{inv_id:05d}"
    check("招待で下書き（0.1）が読める", st == 200 and PHRASE in h, f"HTTP {st}")
    check("読むページは X-Robots-Tag noindex", any("noindex" in v for v in hget(hd, "X-Robots-Tag")))
    check("読むページは Cache-Control private, no-store", any("private" in v and "no-store" in v for v in hget(hd, "Cache-Control")))
    check("読むページは meta robots noindex", '<meta name="robots" content="noindex' in h)
    wm = re.search(r'<div class="mdbk-wm".*?</svg></div>', h, re.S)
    wmt = wm.group(0) if wm else ""
    check("透かしに会社名・お名前・版・番号・閲覧日", all(x in wmt for x in (CO, NM + "様", "下書き 0.1版", no, today)), no)
    bar = re.search(r'<div class="mdbk-bar">.*?</div>', h, re.S)
    hd_ = re.search(r'<header class="mh">.*?</nav>', h, re.S)
    check("上に共通のヘッダー（ロゴ・名前・サービスへのナビ）と、版の帯", bool(hd_) and "exbridge-logo.svg" in hd_.group(0) and "X-Direct Kurage Mind" in hd_.group(0)
          and "ai-it-komon.html#ref=mind-nav" in hd_.group(0) and bool(bar) and "下書き 0.1版" in bar.group(0))
    check("終わりにハブ（この本について・共有・もとになった記事・著者・応援）とフッター", 'class="mhub"' in h and "x.com/intent/post" in h and "この本のもとになった記事" in h
          and "著者について" in h and "読んでみて、よかったら応援してください" in h and 'class="mf2"' in h and "法人番号" in h)
    check("共有のリンクは紹介ページ（読むリンクを外へ出さない）", re.search(r"x\.com/intent/post[^\"]*k%3D", h) is None and urllib.parse.quote(f"{ORIGIN}/mind/{SLUG}", safe="") in h)
    marks = len(re.findall(r'<p class="mdbk-mark">' + re.escape(f"{CO} {NM}様（招待・{no}）の閲覧用です。下書き 0.1版。"), h))
    check("各章の見出し（h1）の下に1行（h1 の数だけ）", marks == len(re.findall(r"<h1\b", h)) and marks >= 10, f"{marks} 個")
    check("招待の読むページに「この本を応援して購入する」", "この本を応援して購入する" in h and f'href="/mind/buy/{SLUG}"' in h)
    check("画像は PHP 経由（images/ の直リンクが無い）", 'src="images/' not in h and f"/mind/read/{SLUG}/img/cover.jpg?k={inv}" in h)
    check("読むページ自体に script が無い", "<script" not in h)
    ck = [v for v in hget(hd, "Set-Cookie") if v.startswith("mind_k_ai_kiban=")]
    check("トークンをクッキーに覚える（HttpOnly・Path=/mind/）", bool(ck) and inv in ck[0] and "HttpOnly" in ck[0] and "path=/mind/" in ck[0].lower())
    cookie = f"mind_k_ai_kiban={inv}"
    st, _, h = get(read_url(SLUG), cookie)
    check("次からは k なしでも（クッキーで）読める", st == 200 and PHRASE in h)
    check("開くと記録される", q1("SELECT COUNT(*) FROM views WHERE reader_id=?", inv_id) == 2)
    shot("read-invite-draft", read_url(SLUG, inv), pdf=True)

    st, _, h = get(read_url(SLUG))
    check("トークンなしは読めない（403・購入へ案内）", st == 403 and PHRASE not in h and "この本を応援して購入する" in h, f"HTTP {st}")
    st, _, h = get(read_url(SLUG, secrets.token_hex(20)))
    check("トークン違い（知らないトークン）は読めない", st == 404 and PHRASE not in h, f"HTTP {st}")
    st, _, h = get(read_url(SLUG, inv[:-1] + ("0" if inv[-1] != "0" else "1")))
    check("トークンを1文字変えると読めない", st == 404 and PHRASE not in h)
    st, _, h = get(read_url(SLUG, inv + "0"))
    check("形の違うトークンは読めない", st == 404 and PHRASE not in h)
    st, _, h = get(read_url(SLUG, other_tok))
    check("別の本のトークンでは読めない", st == 404 and PHRASE not in h)
    st, _, h = get(read_url(SLUG, urllib.parse.quote("' OR 1=1 --")))
    check("おかしなトークンもはじく", st == 404 and PHRASE not in h)

    # 期限切れ・取り消し
    with db() as c:
        c.execute("UPDATE readers SET expires_at=? WHERE token=?", ((datetime.datetime.now() - datetime.timedelta(minutes=1)).strftime("%Y-%m-%d %H:%M:%S"), exp_tok))
    st, _, h = get(read_url(SLUG, exp_tok))
    check("期限切れは読めない（理由と購入の案内）", st == 403 and PHRASE not in h and "期限" in h and "mdbk-wm" not in h, f"HTTP {st}")
    st, _, b = get(f"/mind/read/{SLUG}/img/cover.jpg?k={exp_tok}")
    check("期限切れは画像も出ない", st == 403)

    # ---------------------------------------------------------------- 管理画面
    st, _, h = get("/mind/admin")
    check("管理画面は入る前はパスワードの画面だけ", st == 200 and 'name="password"' in h and CO not in h)
    st, hd, b = req("GET", "/mind/admin")
    sess = re.search(r"MINDADM=([^;]+)", " ".join(hget(hd, "Set-Cookie"))).group(1)
    csrf = re.search(r'name="csrf" value="([^"]+)"', b.decode()).group(1)
    acook = "MINDADM=" + sess
    st, _, b = req("POST", "/mind/admin", body={"csrf": csrf, "password": "wrong-pass"}, headers={"Cookie": acook})
    check("パスワードが違うと入れない", st == 403 and CO not in b.decode())
    st, hd, b = req("POST", "/mind/admin", body={"csrf": csrf, "password": ADMIN_PASS}, headers={"Cookie": acook})
    sess = re.search(r"MINDADM=([^;]+)", " ".join(hget(hd, "Set-Cookie"))).group(1)
    acook = "MINDADM=" + sess
    st, _, b = req("GET", "/mind/admin", headers={"Cookie": acook}); h = b.decode()
    check("正しいパスワードで入れる（password_verify）", st == 200 and "本と版" in h and "読む権利" in h and "購入" in h)
    csrf = re.search(r'name="csrf" value="([^"]+)"', h).group(1)
    rev_id = q1("SELECT id FROM readers WHERE token=?", rev_tok)
    st, _, b = req("POST", "/mind/admin", body={"csrf": csrf, "do": "revoke", "id": str(rev_id)}, headers={"Cookie": acook})
    check("管理画面で取り消せる", st == 200 and q1("SELECT revoked FROM readers WHERE id=?", rev_id) == 1)
    st, _, h = get(read_url(SLUG, rev_tok))
    check("取り消しは読めない", st == 403 and PHRASE not in h and "使えなくなりました" in h, f"HTTP {st}")
    st, _, b = get(f"/mind/read/{SLUG}/img/cover.jpg?k={rev_tok}")
    check("取り消しは画像も出ない", st == 403)
    st, _, b = req("POST", "/mind/admin", body={"csrf": "bad", "do": "unrevoke", "id": str(rev_id)}, headers={"Cookie": acook})
    check("CSRF の合言葉が違うと変えない", q1("SELECT revoked FROM readers WHERE id=?", rev_id) == 1)
    st, _, b = req("POST", "/mind/admin", body={"csrf": csrf, "do": "invite", "book": SLUG, "name": "画面 五郎", "company": "画面工業", "email": "goro@example.invalid", "days": "7"},
                   headers={"Cookie": acook}); h = b.decode()
    check("管理画面から招待を1件作れる（URL が出る・メールは送らない）", st == 200 and "招待を作りました" in h and f"/mind/read/{SLUG}?k=" in h and "メールは送っていません" in h)

    # ---------------------------------------------------------------- 画像
    st, hd, b = req("GET", f"/mind/read/{SLUG}/img/cover.jpg?k={inv}")
    check("画像は読める人に出る（JPEG）", st == 200 and b[:3] == b"\xff\xd8\xff" and hget(hd, "Content-Type") == ["image/jpeg"], f"HTTP {st}")
    check("画像に番号を焼き込んである（元と違う）", hashlib.md5(b).hexdigest() != hashlib.md5(orig_img).hexdigest())
    check("画像も Cache-Control no-store・noindex", any("no-store" in v for v in hget(hd, "Cache-Control")) and any("noindex" in v for v in hget(hd, "X-Robots-Tag")))
    (SHOTS / "img-stamped-cover.jpg").write_bytes(b)
    st, _, b = req("GET", f"/mind/read/{SLUG}/img/cover.jpg", headers={"Cookie": cookie})
    check("画像もクッキーで出る", st == 200 and b[:3] == b"\xff\xd8\xff")
    for name, path in [("トークンなし", f"/mind/read/{SLUG}/img/cover.jpg"), ("トークン違い", f"/mind/read/{SLUG}/img/cover.jpg?k={secrets.token_hex(20)}"),
                       ("別の本のトークン", f"/mind/read/{SLUG}/img/cover.jpg?k={other_tok}")]:
        st, _, b = req("GET", path)
        check(f"画像: {name}は出ない", st == 403 and b[:3] != b"\xff\xd8\xff", f"HTTP {st}")
    tq = "?k=" + inv
    for p in ["../index.html", "..%2Findex.html", "..%2F..%2F..%2Fmind.sqlite", "%2e%2e%2f%2e%2e%2f%2e%2e%2fmind.sqlite", "../../../mind.sqlite",
              ".htaccess", "index.html", ".", "..", "cover.jpg%00.png", "x%2Fcover.jpg", "..%5C..%5Cmind.sqlite", "%2E%2E", "cover.jpg/", "nope.jpg"]:
        st, _, b = req("GET", f"/mind/read/{SLUG}/img/{p}{tq}")
        check(f"パスを抜ける名前ははじく: {p}", st in (403, 404) and b[:6] != b"SQLite" and PHRASE.encode() not in b and not b.startswith(b"\xff\xd8"), f"HTTP {st}")
    for p in ["/mind/data/mind.sqlite", f"/mind/data/books/{SLUG}/0.1/index.html", f"/mind/data/books/{SLUG}/0.1/images/cover.jpg", "/mind/inc/lib.php",
              "/mind/config.php", "/mind/config.php.example", f"/mind/read/{SLUG}/../../data/mind.sqlite"]:
        st, _, b = req("GET", p)
        check(f"外から読めない: {p}", st in (403, 404) and b[:6] != b"SQLite" and PHRASE.encode() not in b and b"MIND_ADMIN_HASH" not in b, f"HTTP {st}")

    # ---------------------------------------------------------------- 購入
    st, _, h = get(f"/mind/buy/{SLUG}", cookie)
    check("購入の画面: 招待の人の情報が入っている", st == 200 and f'value="{NM}"' in h and f'value="{CO}"' in h and f'value="{EM}"' in h)
    check("購入の画面: 購入するとできること（ずっと読める・EPUB・MCP・証明書・評価）", all(w in h for w in ["購入（応援）すると、できること", "ずっと読める", "電子書籍のアプリで読める（EPUB）", "AI と一緒に読める（MCP）", "限定100冊・番号の付いた所有証明書", "星とレビューを書ける"]))
    check("購入の画面: 価格（税込）・返品の文・特商法のリンク", "3,000円" in h and "税込" in h and "デジタルの中身のため、購入後の返品はできません。" in h
          and 'href="https://www.exdirect.net/info"' in h)
    check("購入の画面は noindex", "noindex" in h)
    n_log = len(stripe_log())
    st, _, b = req("POST", f"/mind/buy/{SLUG}", body={"name": NM, "company": CO, "email": "not-an-email"}, headers={"Cookie": cookie})
    check("メールの形が違うと Stripe を呼ばない", st == 200 and "メールアドレスを正しく" in b.decode() and len(stripe_log()) == n_log)
    st, hd, b = req("POST", f"/mind/buy/{SLUG}", body={"name": NM, "company": CO, "email": EM}, headers={"Cookie": cookie})
    loc = (hget(hd, "Location") or [""])[0]
    check("購入ボタンで Stripe Checkout へ（303）", st == 303 and loc.startswith(f"http://127.0.0.1:{SP}/pay/cs_test_"), f"HTTP {st} {loc[:60]}")
    sid1 = loc.rsplit("/", 1)[1]
    lg = [x for x in stripe_log() if x["method"] == "POST"][-1]
    fm = lg["form"]
    check("鍵は ../kv_config.php の $KV_STRIPE['secret'] を使っている", lg["auth_ok"])
    check("Checkout: mode=payment・3000円・jpy・即時の売上（capture_method を付けない）", fm.get("mode") == "payment" and fm.get("line_items[0][price_data][unit_amount]") == "3000"
          and fm.get("line_items[0][price_data][currency]") == "jpy" and not any("capture_method" in k for k in fm))
    check("Checkout: success_url に {CHECKOUT_SESSION_ID}", fm.get("success_url") == f"{ORIGIN}/mind/buy/{SLUG}/done?session_id={{CHECKOUT_SESSION_ID}}")
    check("Checkout: 名前・会社・招待の番号を metadata に", fm.get("metadata[mind_name]") == NM and fm.get("metadata[mind_company]") == CO
          and fm.get("metadata[mind_from_reader]") == str(inv_id) and fm.get("customer_email") == EM)
    n_read = q1("SELECT COUNT(*) FROM readers WHERE kind='purchase'")
    st, _, h = get(f"/mind/buy/{SLUG}/done?session_id={sid1}")
    check("unpaid のときは購入が作られない", st == 402 and q1("SELECT COUNT(*) FROM readers WHERE kind='purchase'") == n_read
          and q1("SELECT COUNT(*) FROM purchases") == 0 and "まだ完了していません" in h, f"HTTP {st}")
    check("unpaid のときはメールを送らない", len(mails()) == 0)
    stripe_paid(sid1)
    st, hd, h = get(f"/mind/buy/{SLUG}/done?session_id={sid1}")
    m = re.search(rf"{re.escape(ORIGIN)}/mind/read/{SLUG}\?k=([a-f0-9]{{40}})", h)
    check("paid なら購入ができ、ずっと読める URL が出る", st == 200 and bool(m) and "完全版（1.0版）が出たあとも、そのあとの改訂版も、このリンクでずっと読めます" in h, f"HTTP {st}")
    pur = m.group(1) if m else ""
    prow = db().execute("SELECT * FROM readers WHERE token=?", (pur,)).fetchone()
    check("購入の読む権利（kind=purchase・名前・会社・メール・期限なし）", prow is not None and prow["kind"] == "purchase" and prow["name"] == NM
          and prow["company"] == CO and prow["email"] == EM and prow["expires_at"] is None)
    check("purchases に記録（session_id・金額・メール）", q1("SELECT COUNT(*) FROM purchases WHERE session_id=? AND amount=3000 AND email=?", sid1, EM) == 1)
    check("買ったあとはクッキーが購入のトークンに", any(v.startswith("mind_k_ai_kiban=" + pur) for v in hget(hd, "Set-Cookie")))
    shot("done", f"/mind/buy/{SLUG}/done?session_id={sid1}")
    st, _, h = get(f"/mind/buy/{SLUG}/done?session_id={sid1}")
    check("同じセッションをもう一度開いても二重に作らない（同じ URL）", st == 200 and pur in h and q1("SELECT COUNT(*) FROM purchases WHERE session_id=?", sid1) == 1
          and q1("SELECT COUNT(*) FROM readers WHERE kind='purchase'") == n_read + 1)
    ms = mails()
    check("購入メールは1通だけ", len(ms) == 1, f"{len(ms)} 通")
    if ms:
        mm = ms[0]
        subj = str(email.header.make_header(email.header.decode_header(mm["Subject"])))
        body = mm.get_payload(decode=True).decode("utf-8") if not mm.is_multipart() else ""
        (TD / "mail_body.txt").write_text(f"To: {mm['To']}\nFrom: {mm['From']}\nBcc: {mm['Bcc']}\nSubject: {subj}\n\n{body}", encoding="utf-8")
        print("---- 購入メール（試験で捕まえたもの）----\n" + (TD / "mail_body.txt").read_text(encoding="utf-8") + "----")
        check("購入メール: 宛先・差出人 info@exdirect.net・BCC info@exdirect.net", mm["To"] == EM and "info@exdirect.net" in str(mm["From"]) and mm["Bcc"] == "info@exdirect.net")
        check("購入メール: 本文に URL と「完全版（1.0版）が出たあとも…ずっと読めます」", f"{ORIGIN}/mind/read/{SLUG}?k={pur}" in body and "完全版（1.0版）が出たあとも、そのあとの改訂版も、追加の料金なしで、この URL でずっと読めます" in body)
        check("購入メール: 件名", TITLE in subj and "X-Direct Kurage Mind" in subj, subj)
    check("購入メールを送れた印", q1("SELECT mail_ok FROM purchases WHERE session_id=?", sid1) == 1)

    # 同時に開いても1つ
    st, hd, _ = req("POST", f"/mind/buy/{SLUG}", body={"name": "同時 六郎", "company": "", "email": "rokuro@example.invalid"})
    sid2 = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[1]
    stripe_paid(sid2)
    stop(procs[1]); wsrv = php_server(workers=4)   # 同じポートで worker 4つの版に入れ替える
    with concurrent.futures.ThreadPoolExecutor(8) as ex:
        res = list(ex.map(lambda _: (lambda r: (r[0], r[1], r[2].decode()))(req("GET", f"/mind/buy/{SLUG}/done?session_id={sid2}")), range(8)))
    stop(wsrv); procs[1] = php_server()
    toks = {re.search(r"\?k=([a-f0-9]{40})", r[2]).group(1) for r in res if r[0] == 200 and re.search(r"\?k=([a-f0-9]{40})", r[2])}
    check("同じセッションを8つ同時に開いても購入は1つ", q1("SELECT COUNT(*) FROM purchases WHERE session_id=?", sid2) == 1 and len(toks) == 1
          and all(r[0] == 200 for r in res), f"{[r[0] for r in res]}")
    check("同時に開いてもメールは1通", len(mails()) == 2)
    # 別の本のセッション・知らないセッション・形の違う session_id
    st, hd, _ = req("POST", f"/mind/buy/{SLUG2}", body={"name": "別本", "company": "", "email": "betsu@example.invalid"})
    sid3 = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[1]
    stripe_paid(sid3)
    st, _, h = get(f"/mind/buy/{SLUG}/done?session_id={sid3}")
    check("別の本のお支払いでは、この本の購入は作られない", st == 402 and q1("SELECT COUNT(*) FROM purchases WHERE session_id=?", sid3) == 0)
    st, _, h = get(f"/mind/buy/{SLUG}/done?session_id=cs_test_" + secrets.token_hex(24))
    check("Stripe に無いセッションでは作られない", st == 402)
    st, _, h = get(f"/mind/buy/{SLUG}/done?session_id=../../x")
    check("形の違う session_id では作られない", st == 402)
    check("ここまでの購入は2件だけ", q1("SELECT COUNT(*) FROM purchases") == 2)

    # ---------------------------------------------------------------- デジタル所有証明書・何口でも・何回でも
    c1 = db().execute("SELECT * FROM purchases WHERE session_id=?", (sid1,)).fetchone()
    check("購入の記録に口数・版・証明書の番号・証明書の名前", c1 is not None and c1["qty"] == 1 and c1["version"] == "0.1" and c1["version_label"] == "下書き 0.1版"
          and re.fullmatch(r"[a-f0-9]{32}", c1["cert_token"] or "") is not None and c1["cert_name"] == NM)
    ct1 = c1["cert_token"] if c1 else ""
    st, _, h = get(f"/mind/buy/{SLUG}/done?session_id={sid1}")
    check("購入のあとの画面にデジタル所有証明書（画像・番号 No.001）", f"/mind/cert/{ct1}.png" in h and "No.001（限定100冊）" in h)
    st, hd, png = req("GET", f"/mind/cert/{ct1}.png")
    wh = struct.unpack(">II", png[16:24]) if png[:8] == b"\x89PNG\r\n\x1a\n" else (0, 0)
    (TD / "cert1.png").write_bytes(png)
    check("証明書の画像は PNG 1200×630", st == 200 and (hget(hd, "Content-Type") or [""])[0].startswith("image/png") and wh == (1200, 630), f"HTTP {st} {wh}")
    check("証明書の画像は一度作ったら取っておく", (TR / "mind" / "data" / "certs" / f"{ct1}-own-1.png").exists())
    st, _, h = get(f"/mind/cert/{ct1}")
    check("証明書のページ: OGP の大きい画像・noindex・番号・名前・版", st == 200 and f'og:image" content="{ORIGIN}/mind/cert/{ct1}/1.png"' in h and "summary_large_image" in h
          and "noindex" in h and "No.001" in h and "限定100冊" in h and "株式や、お金を受け取る権利もありません" in h and "NFT" not in h and NM in h and "下書き 0.1版" in h, f"HTTP {st}")
    check("証明書のページに会社名・メールは出ない", CO not in h and EM not in h)
    check("証明書のページ: X で共有・コピー（【システム名】と URL）", "x.com/intent/post" in h and "【X-Direct Kurage Mind】" in h and "文とリンクをコピー" in h)
    st, _, _ = req("GET", "/mind/cert/" + "0" * 32)
    check("知らない証明書は 404", st == 404)
    check("購入メールに証明書の URL", f"{ORIGIN}/mind/cert/{ct1}" in (mails()[0].get_payload(decode=True).decode("utf-8") if mails() else ""))
    pcookie = f"mind_k_ai_kiban={pur}"
    st, _, h = get(f"/mind/buy/{SLUG}", pcookie)
    check("買った人の購入画面: これまでの応援と番号・もう一度応援する", st == 200 and "これまでの応援" in h and "所有者 No.001" in h and "もう一度、この本を応援する" in h and f"/mind/cert/{ct1}" in h)
    n_log = len(stripe_log())
    for bad in ("0", "101", "x"):
        st, _, b = req("POST", f"/mind/buy/{SLUG}", body={"name": NM, "company": CO, "email": EM, "qty": bad}, headers={"Cookie": pcookie})
    check("口数が 1〜100 でなければ Stripe を呼ばない", "口数は1から100" in b.decode() and len(stripe_log()) == n_log)
    st, hd, _ = req("POST", f"/mind/buy/{SLUG}", body={"name": NM, "company": CO, "email": EM, "qty": "3", "cert_name": "応援 ニックネーム"}, headers={"Cookie": pcookie})
    sid4 = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[1]
    fm = [x for x in stripe_log() if x["method"] == "POST"][-1]["form"]
    check("2回目: Stripe に 3口（quantity=3）・口数と版を metadata に", fm.get("line_items[0][quantity]") == "3" and fm.get("metadata[mind_qty]") == "3"
          and fm.get("metadata[mind_version]") == "0.1" and fm.get("metadata[mind_cert_name]") == "応援 ニックネーム")
    stripe_paid(sid4)
    n_mail = len(mails())
    st, _, h = get(f"/mind/buy/{SLUG}/done?session_id={sid4}")
    c4 = db().execute("SELECT * FROM purchases WHERE session_id=?", (sid4,)).fetchone()
    check("2回目: 読む権利は増えず同じリンク・9,000円・3口", st == 200 and pur in h and c4 is not None and c4["reader_id"] == prow["id"] and c4["amount"] == 9000 and c4["qty"] == 3
          and q1("SELECT COUNT(*) FROM readers WHERE kind='purchase' AND email=?", EM) == 1, f"HTTP {st}")
    check("2回目: 3口なので番号は No.003〜No.005・証明書は別の番号", "No.003〜No.005（限定100冊）" in h and c4 is not None and c4["cert_token"] != ct1 and f"/mind/cert/{c4['cert_token']}.png" in h)
    st, _, h = get(f"/mind/cert/{c4['cert_token']}")
    check("2回目の証明書: 1冊に1枚（3枚）・証明書の名前", all(f"/mind/cert/{c4['cert_token']}/{n}.png" in h for n in (3, 4, 5)) and "応援 ニックネーム" in h)
    st, _, h = get(f"/mind/cert/{ct1}")
    check("1回目の証明書は変わらない（No.001 だけ）", "No.001" in h and "No.003" not in h)
    check("証明書のページに完全版の価格は出さない（売り出すまで）", "完全版の価格" not in h and "99,000" not in h)
    st, _, h = get(f"/mind/buy/{SLUG}", pcookie)
    check("購入画面にも完全版の価格は出さない", "完全版の価格" not in h and "99,000" not in h)
    body4 = mails()[-1].get_payload(decode=True).decode("utf-8") if len(mails()) > n_mail else ""
    check("2回目のメール: 読むリンクは同じ・新しい証明書の URL", len(mails()) == n_mail + 1 and "読むリンクは、これまでと同じです" in body4 and c4["cert_token"] in body4)
    rk = db().execute("SELECT id FROM readers WHERE email='rokuro@example.invalid'").fetchone()
    check("2人目に応援した人は No.002", st == 200 and rk is not None and re.search(r"No\.002", get(f"/mind/cert/{q1('SELECT cert_token FROM purchases WHERE session_id=?', sid2)}")[2]) is not None)
    (TD / "cert4.png").write_bytes(req("GET", f"/mind/cert/{c4['cert_token']}.png")[2])
    shot("cert", f"/mind/cert/{ct1}")
    st, _, h = get(read_url(SLUG, pur))
    check("読むページの上に「所有者 No.001」と、もう一口", "所有者 No.001" in h and "もう一口応援する" in h)

    st, _, h = get(read_url(SLUG, pur))
    pur_id = prow["id"] if prow else 0
    check("購入は下書きも読める（透かしに「ご購入」と番号）", st == 200 and PHRASE in h and f"（ご購入・No.{pur_id:05d}）" in h and "この本を応援して購入する" not in h)

    # ---------------------------------------------------------------- 招待の申し込み（ブログの読者が自分で）
    st, _, h = get(f"/mind/{SLUG}")
    # 2026-12-17 ユーザー「招待を申し込むボタン、ちょっと非表示にして」: ai-kiban だけボタンを隠す（招待の申し込みページとリンクは生きている）
    check("ai-kiban の紹介ページには「招待を申し込む」ボタンを出さない（12/17 の指示）", f'href="/mind/invite/{SLUG}"' not in h and "招待のリンクやご購入のリンクをお持ちの方" in h)
    st2, _, h2 = get(f"/mind/{SLUG2}")
    check("ほかの下書きの本の紹介ページには「招待を申し込む」", f'href="/mind/invite/{SLUG2}"' in h2, f"HTTP {st2}")
    st, _, h = get(f"/mind/invite/{SLUG}?src=vibeblog-kabuand")
    check("申し込みページ 200・src を持つ・noindex なし", st == 200 and 'value="vibeblog-kabuand"' in h and "noindex" not in h and "無料" not in h, f"HTTP {st}")
    n0 = len(mails())
    st, _, b = req("POST", f"/mind/invite/{SLUG}", body={"name": "申込 一郎", "company": "", "email": "bad", "src": "vibeblog-kabuand"})
    check("申し込み: メールの形が違えば断る", "メールアドレスを正しく" in b.decode() and len(mails()) == n0)
    st, _, b = req("POST", f"/mind/invite/{SLUG}", body={"name": "機械", "company": "", "email": "bot@example.invalid", "website": "x"})
    check("申し込み: 隠し欄に書いた機械は、受け付けた画面だけで何も作らない", "受け付けました" in b.decode() and q1("SELECT COUNT(*) FROM readers WHERE email='bot@example.invalid'") == 0 and len(mails()) == n0)
    st, _, b = req("POST", f"/mind/invite/{SLUG}", body={"name": "申込 一郎", "company": "申込商事", "email": "moushikomi@example.invalid", "src": "vibeblog-kabuand"})
    h = b.decode()
    check("申し込み: 受け付けた画面に URL を出さない", st == 200 and "受け付けました" in h and "?k=" not in h, f"HTTP {st}")
    row = q1("SELECT token||'|'||kind||'|'||note FROM readers WHERE email='moushikomi@example.invalid'")
    check("申し込み: 招待の読者ができ、src と IP が記録される", bool(row) and "|invite|self src=vibeblog-kabuand ip=" in row, str(row))
    ms = mails()
    m = ms[-1] if len(ms) > n0 else None
    body = m.get_body(("plain",)).get_content() if m else ""
    check("申し込み: 本人へ読むリンクのメール（件名【ご招待】・BCC は本文の頭に出ない）", m is not None and len(ms) == n0 + 1 and "【ご招待】" in str(m["Subject"]) and "moushikomi@example.invalid" in str(m["To"]) and row and row.split("|")[0] in body, str(m and m["Subject"]))
    st, _, h = get(read_url(SLUG, row.split("|")[0]))
    check("申し込み: そのリンクで下書きが読め、透かしに名前", st == 200 and PHRASE in h and "申込 一郎" in h, f"HTTP {st}")
    req("POST", f"/mind/invite/{SLUG}", body={"name": "申込 一郎", "company": "", "email": "MOUSHIKOMI@example.invalid"})
    check("申し込み: 同じメールは1日に1回だけ送る（読者も増えない）", len(mails()) == n0 + 1 and q1("SELECT COUNT(*) FROM readers WHERE lower(email)='moushikomi@example.invalid'") == 1)
    for i in range(6):
        st, _, b = req("POST", f"/mind/invite/{SLUG}", body={"name": f"連続{i}", "company": "", "email": f"renzoku{i}@example.invalid"})
    check("申し込み: 同じ IP から1日に6件目は断る", "受け付けられません" in b.decode() and q1("SELECT COUNT(*) FROM readers WHERE email LIKE 'renzoku%'") == 4)
    # ---------------------------------------------------------------- 招待の人にも、管理で印を付ければ AI の入口（下書きのあいだ）
    itok = row.split("|")[0]
    st, _, h = get(read_url(SLUG, itok))
    check("MCP: 招待の人には、印が無ければ出ない", "/mind/mcp/" not in h)
    def api(payload):
        st, _, b = req("POST", "/mind/admin/api", body=json.dumps(payload), headers={"Content-Type": "application/json", "X-Mind-Token": API_TOKEN})
        return st, json.loads(b)
    st, j = api({"action": "mcp", "token": itok, "on": True})
    ikey = (j.get("mcp_url") or "").rsplit("/", 1)[-1]
    check("MCP: API で招待の人に許すと AI 用の URL が返る", st == 200 and j.get("ok") and re.fullmatch(r"[a-f0-9]{40}", ikey) is not None, str(j)[:160])
    st, _, h = get(read_url(SLUG, itok))
    check("MCP: 許した招待の人の読むページに URL・script なし", f"/mind/mcp/{ikey}" in h and "<script" not in h.lower())
    st, _, b = req("POST", f"/mind/mcp/{ikey}", body=json.dumps({"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "search", "arguments": {"query": PHRASE}}}),
                   headers={"Content-Type": "application/json"})
    tx = "".join(c.get("text", "") for c in ((json.loads(b).get("result") or {}).get("content") or [])) if st == 200 else ""
    check("MCP: 招待の人の入口が使え、頭に「招待」と名前", st == 200 and "（招待・" in tx[:200] and "申込 一郎" in tx[:200], f"HTTP {st} {tx[:100]}")
    st, j = api({"action": "mcp", "token": itok, "on": False})
    st, _, _ = req("POST", f"/mind/mcp/{ikey}", body=json.dumps({"jsonrpc": "2.0", "id": 1, "method": "ping"}), headers={"Content-Type": "application/json"})
    check("MCP: 止めたら 401", st == 401, f"HTTP {st}")
    api({"action": "mcp", "token": itok, "on": True})   # 1.0 のあとは下書きが読めないので使えないことを、あとで確かめる
    # 招待の人にも、管理で印を付ければ EPUB（下書きのあいだ）
    st, _, h = get(read_url(SLUG, itok))
    check("購入のメリット: 招待の人の読むページに「購入（応援）すると、できること」", 'id="merit"' in h and "電子書籍のアプリで読める（EPUB）" in h and "AI と一緒に読める（MCP）" in h and "限定100冊・番号の付いた所有証明書" in h)
    check("EPUB: 招待の人には、印が無ければボタンを出さない・403", "/mind/epub/" not in h and req("GET", f"/mind/epub/{SLUG}?k={itok}")[0] == 403)
    st, j = api({"action": "epub", "token": itok, "on": True})
    check("EPUB: API で招待の人に許す", st == 200 and j.get("ok") and j.get("epub_ok") is True and (j.get("epub_url") or "").endswith(f"/mind/epub/{SLUG}?k={itok}"), str(j)[:120])
    st, _, h = get(read_url(SLUG, itok))
    check("EPUB: 許した招待の人の読むページにボタン・script なし", f'/mind/epub/{SLUG}?k={itok}' in h and "<script" not in h.lower())
    st, hd, ep_i = req("GET", f"/mind/epub/{SLUG}?k={itok}")
    import zipfile as _zf, io as _io2
    txt_i = ""
    if st == 200:
        z = _zf.ZipFile(_io2.BytesIO(ep_i)); txt_i = z.read("OEBPS/text/colophon.xhtml").decode() + z.read("OEBPS/content.opf").decode()
    check("EPUB: 招待の人の EPUB は「招待・番号」と下書きの版", st == 200 and "申込 一郎様（招待・No." in txt_i and "下書き 0.1版" in txt_i and "ご購入" not in txt_i, f"HTTP {st}")
    api({"action": "epub", "token": itok, "on": False})
    check("EPUB: 止めたら 403", req("GET", f"/mind/epub/{SLUG}?k={itok}")[0] == 403)
    api({"action": "epub", "token": itok, "on": True})   # 1.0 のあとは渡さないことを、あとで確かめる

    # ---------------------------------------------------------------- 本ごとの売り（Claude Code に読ませて導入できる・2026-12-14）
    st, _, h = get(f"/mind/{SLUG}")
    check("売り: 紹介ページに帯（Claude Code・付録E・1行のコマンド）と書名の下の印", 'id="ai-feature"' in h and "Claude Code に読ませて、AI と一緒にシステムを導入できる本" in h
          and f"claude mcp add --transport http {SLUG}" in h and 'href="#ai-feature"' in h and "付録E" in h
          and "合計 税込2,035,000円" in h and "GitHub で公開している" in h and "99,000" not in h)
    st, _, h = get(f"/mind/{SLUG2}") if q1("SELECT COUNT(*) FROM books WHERE slug=? AND status='public'", SLUG2) else (0, None, "")
    check("売り: 設定の無い本には帯を出さない", 'id="ai-feature"' not in h)
    st, _, h = get(f"/mind/buy/{SLUG}")
    check("売り: 購入画面（はじめての人）に帯", 'id="ai-feature"' in h)
    st, _, h = get(read_url(SLUG, pur))
    check("売り: 購入した人の AI の入口に Claude Code の1行（その人の URL）", f"claude mcp add --transport http {SLUG} {ORIGIN}/mind/mcp/" in h and "<script" not in h.lower())

    # ---------------------------------------------------------------- 招待を受け付けない本（購入した人だけ・2026-12-15）
    bk0 = dict(db().execute("SELECT * FROM books WHERE slug=?", (SLUG,)).fetchone())
    def set_invite(on):
        return api({"action": "book", "slug": SLUG, "title": bk0["title"], "price_yen": bk0["price_yen"], "status": bk0["status"], "invite_open": on})
    st, j = set_invite(False)
    check("招待を閉じる: API で invite_open を 0 に", st == 200 and j.get("ok") and int(j["book"]["invite_open"]) == 0, str(j)[:160])
    st, _, h = get(f"/mind/{SLUG}")
    check("招待を閉じる: 紹介ページに招待の申し込みが出ない", st == 200 and f"/mind/invite/{SLUG}" not in h and "購入した方だけがお読みいただけます" in h and "招待（お試し）では" not in h)
    st, _, h = get(f"/mind/invite/{SLUG}")
    check("招待を閉じる: 申し込みページは 404・購入の入口", st == 404 and "招待を受け付けていません" in h and f"/mind/buy/{SLUG}" in h)
    st, _, b = req("POST", f"/mind/invite/{SLUG}", body={"name": "閉じた", "company": "", "email": "closed@example.invalid"})
    check("招待を閉じる: 申し込みを送っても作られない", st == 404 and q1("SELECT COUNT(*) FROM readers WHERE email='closed@example.invalid'") == 0)
    st, _, h = get(read_url(SLUG, itok))
    check("招待を閉じる: 招待のリンクでは読めない", st != 200 and "購入した方だけがお読みいただけます" in h, f"HTTP {st}")
    st, _, b = req("POST", f"/mind/mcp/{ikey}", body=json.dumps({"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "search", "arguments": {"query": PHRASE}}}),
                   headers={"Content-Type": "application/json"})
    tx = "".join(c.get("text", "") for c in ((json.loads(b).get("result") or {}).get("content") or [])) if st == 200 else ""
    check("招待を閉じる: 招待の人の AI の入口でも本文が出ない", PHRASE not in tx, f"HTTP {st} {tx[:100]}")
    check("招待を閉じる: 招待の人の EPUB も 403", req("GET", f"/mind/epub/{SLUG}?k={itok}")[0] == 403)
    st, _, h = get(read_url(SLUG, pur))
    check("招待を閉じる: 購入した人は読める", st == 200 and PHRASE in h, f"HTTP {st}")
    st, j = set_invite(True)
    st, _, h = get(read_url(SLUG, itok))
    check("招待を開き直すと、招待の人はまた読める", st == 200 and PHRASE in h and "招待のリンクやご購入のリンクをお持ちの方" in get(f"/mind/{SLUG}")[2], f"HTTP {st}")

    # ---------------------------------------------------------------- 先行応援価格（本ごとの本数の上限・2026-12-14）
    bk = dict(db().execute("SELECT * FROM books WHERE slug=?", (SLUG,)).fetchone())
    sold = q1("SELECT COALESCE(SUM(qty),0) FROM purchases WHERE book_slug=? AND amount = qty * ?", SLUG, bk["price_yen"])
    def set_limit(n):
        return api({"action": "book", "slug": SLUG, "title": bk["title"], "price_yen": bk["price_yen"], "status": bk["status"], "price_limit": n})
    st, _, h = get(f"/mind/{SLUG}")
    check("先行応援価格: 上限なし（0）のときは出さない", st == 200 and "先行応援価格・残り" not in h and "この価格での応援は終了" not in h)   # 「考え方」の欄（mind_vision_html）は先行応援価格のしくみの説明を常に出す
    st, j = set_limit(sold + 2)
    check("先行応援価格: API で本数を入れられる", st == 200 and j.get("ok") and j["book"]["price_limit"] == sold + 2, str(j)[:160])
    st, _, h = get(f"/mind/{SLUG}")
    check("先行応援価格: 紹介ページに「先行応援価格・残り2本」だけ", "先行応援価格・残り2本" in h and "InStock" in h)   # 2026-12-17 ユーザー「「先行応援価格・残り1本」だけ」: 説明の小さい文は出さない
    st, _, h = get(f"/mind/buy/{SLUG}", pcookie)
    check("先行応援価格: 購入画面の口数の上限は残りの本数", 'name="qty" min="1" max="2"' in h and "先行応援価格・残り2本" in h)
    n_log = len(stripe_log())
    st, _, b = req("POST", f"/mind/buy/{SLUG}", body={"name": NM, "company": CO, "email": EM, "qty": "3"}, headers={"Cookie": pcookie})
    check("先行応援価格: 残りより多い口数は Stripe を呼ばない", "残り2本です" in b.decode() and len(stripe_log()) == n_log)
    st, _, h = get(read_url(SLUG, itok))
    check("先行応援価格: 招待の人の読むページにも残りの本数", "先行応援価格・残り2本" in h)
    st, j = set_limit(sold)
    st, _, h = get(f"/mind/{SLUG}")
    check("先行応援価格: 売り切れたら紹介ページは終了・購入ボタンなし・SoldOut", "この価格での応援は終了しました" in h and f'href="/mind/buy/{SLUG}"' not in h and "SoldOut" in h)
    st, _, h = get(f"/mind/buy/{SLUG}", pcookie)
    check("先行応援価格: 売り切れたら購入画面にフォームを出さない", st == 200 and 'name="qty"' not in h and "次の価格での応援は準備中です" in h)
    st, _, b = req("POST", f"/mind/buy/{SLUG}", body={"name": NM, "company": CO, "email": EM, "qty": "1"}, headers={"Cookie": pcookie})
    check("先行応援価格: 売り切れたら POST でも Stripe を呼ばない", len(stripe_log()) == n_log)
    st, j = set_limit(0)
    st, _, h = get(f"/mind/{SLUG}")
    check("先行応援価格: 0 に戻すと上限なしに", j.get("ok") and "先行応援価格・残り" not in h and "この価格での応援は終了" not in h and f'href="/mind/buy/{SLUG}"' in h)

    # ---------------------------------------------------------------- 紹介（売れたら本を1冊・2026-12-22）
    def mail_body(m):
        return m.get_payload(decode=True).decode("utf-8")
    def mail_subj(m):
        return str(email.header.make_header(email.header.decode_header(m["Subject"] or "")))
    st, _, h = get(f"/mind/read/{SLUG}", pcookie)
    code = q1("SELECT code FROM ref_codes WHERE reader_id=?", prow["id"]) or ""
    check("紹介: 購入した人の読むページに専用の紹介リンクと #PR 入りの文", st == 200 and "この本を紹介する" in h and len(code) == 12
          and f"{ORIGIN}/mind/{SLUG}?by={code}" in h and "#PR 【X-Direct Kurage Mind】" in h, f"HTTP {st}")
    st, _, h = get(f"/mind/{SLUG}?by={code}")
    check("紹介: 紹介リンクの紹介ページは 200・クッキーを書く script・canonical は ?by なし",
          st == 200 and "mind_by=" in h and f'rel="canonical" href="{ORIGIN}/mind/{SLUG}"' in h, f"HTTP {st}")
    REF_EM = "hanako@example.invalid"
    st, hd, _ = req("POST", f"/mind/buy/{SLUG}", body={"name": "紹介 花子", "company": "", "email": REF_EM}, headers={"Cookie": f"mind_by={code}"})
    sidr = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[1]
    fm = [x for x in stripe_log() if x["method"] == "POST"][-1]["form"]
    check("紹介: Checkout の metadata に紹介番号", fm.get("metadata[mind_by]") == code)
    stripe_paid(sidr)
    n_mail = len(mails())
    st, _, h = get(f"/mind/buy/{SLUG}/done?session_id={sidr}")
    w = db().execute("SELECT * FROM referral_rewards WHERE session_id=?", (sidr,)).fetchone()
    check("紹介: 売れたら紹介した人にお礼の権利（上限は売れた本の1口の価格）", st == 200 and w is not None and w["email"] == EM.lower()
          and w["referrer_id"] == prow["id"] and w["max_price"] == 3000 and w["mail_ok"] == 1, f"HTTP {st}")
    gm = [m for m in mails()[n_mail:] if "紹介のお礼" in mail_subj(m)]
    check("紹介: 紹介した人へ本を選ぶページのメール", len(gm) == 1 and EM in (gm[0]["To"] or "") and w is not None and f"{ORIGIN}/mind/gift/{w['token']}" in mail_body(gm[0]))
    get(f"/mind/buy/{SLUG}/done?session_id={sidr}")
    check("紹介: 同じ購入を開き直してもお礼は1つ", q1("SELECT COUNT(*) FROM referral_rewards WHERE session_id=?", sidr) == 1)
    st, hd, _ = req("POST", f"/mind/buy/{SLUG}", body={"name": NM, "company": CO, "email": EM.upper()}, headers={"Cookie": f"{pcookie}; mind_by={code}"})
    sids = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[1]
    stripe_paid(sids)
    get(f"/mind/buy/{SLUG}/done?session_id={sids}")
    check("紹介: 自分で買った分は数えない（大文字小文字の違うメールでも）", q1("SELECT COUNT(*) FROM purchases WHERE session_id=?", sids) == 1
          and q1("SELECT COUNT(*) FROM referral_rewards WHERE session_id=?", sids) == 0)
    st, hd, _ = req("POST", f"/mind/buy/{SLUG}", body={"name": "番号違い", "company": "", "email": "chigau@example.invalid"}, headers={"Cookie": "mind_by=000000000000"})
    sidx = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[1]
    stripe_paid(sidx)
    get(f"/mind/buy/{SLUG}/done?session_id={sidx}")
    check("紹介: 知らない紹介番号では作らない", q1("SELECT COUNT(*) FROM referral_rewards WHERE session_id=?", sidx) == 0)
    gu = f"/mind/gift/{w['token']}"
    st, _, h = get(gu)
    p2 = q1("SELECT price_yen FROM books WHERE slug=?", SLUG2)
    check("紹介: 本を選ぶページは noindex・持っている本は出さない", st == 200 and "noindex" in h and f'value="{SLUG}"' not in h, f"HTTP {st}")
    check("紹介: 上限以下の本だけが出る", (f'value="{SLUG2}"' in h) == (p2 <= 3000), f"{SLUG2} {p2}円")
    st, _, b = req("POST", gu, body={"book": SLUG})
    check("紹介: 持っている本は選べない", st == 200 and "その本は選べません" in b.decode() and q1("SELECT claimed_slug FROM referral_rewards WHERE id=?", w["id"]) == "")
    if p2 <= 3000:
        n_mail = len(mails())
        st, _, b = req("POST", gu, body={"book": SLUG2})
        g = db().execute("SELECT * FROM referral_rewards WHERE id=?", (w["id"],)).fetchone()
        gr = db().execute("SELECT * FROM readers WHERE id=?", (g["claimed_reader_id"],)).fetchone() if g["claimed_reader_id"] else None
        check("紹介: 選ぶと、その本の読む権利（購入と同じ）ができる・売上には入らない", st == 200 and g["claimed_slug"] == SLUG2 and gr is not None
              and gr["kind"] == "purchase" and gr["book_slug"] == SLUG2 and gr["email"].lower() == EM.lower() and gr["token"] in b.decode()
              and q1("SELECT COUNT(*) FROM purchases WHERE reader_id=?", gr["id"]) == 0)
        check("紹介: 選んだ本の読むリンクをメールで", any(gr["token"] in mail_body(m) for m in mails()[n_mail:]) if gr else False)
        st, _, b = req("POST", gu, body={"book": SLUG2})
        check("紹介: 2回目に選んでも増えない", q1("SELECT COUNT(*) FROM readers WHERE book_slug=? AND lower(email)=lower(?) AND kind='purchase'", SLUG2, EM) == 1)
    st, _, _ = req("GET", "/mind/gift/" + "0" * 40)
    check("紹介: 知らない鍵は 404", st == 404)
    st, _, h = get(f"/mind/read/{SLUG}", pcookie)
    check("紹介: 読むページに紹介で売れた本の数", "紹介で売れた本（1冊）" in h)

    # ---- 紹介パートナー（審査制・現金は価格の5割・2026-12-27）
    check("紹介: パートナーでない人のお礼は本だけ（現金の額は 0）", w["cash_yen"] == 0 and "紹介パートナー" not in h and "本を1冊お贈りします" in h)
    st, j = api({"action": "ref_partner", "email": "inai@example.invalid"})
    check("パートナー: 購入していないメールは足せない", st == 400 and not j.get("ok"))
    st, j = api({"action": "ref_partner", "email": EM.upper(), "note": "試験"})
    check("パートナー: 購入した人を足せる（メールは小文字で持つ）", st == 200 and j.get("ok") and [x["email"] for x in j["partners"]] == [EM.lower()] and j["max"] == 10)
    st, _, h = get(f"/mind/read/{SLUG}", pcookie)
    check("パートナー: 読むページの紹介の欄が、価格の50%か本1冊に変わる", "紹介パートナー：売れたら、税別価格の50%か、本を1冊" in h and "銀行振込" in h)
    def ref_buy(em):
        st, hd, _ = req("POST", f"/mind/buy/{SLUG}", body={"name": "紹介 次郎", "company": "", "email": em}, headers={"Cookie": f"mind_by={code}"})
        sid = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[1]
        stripe_paid(sid); get(f"/mind/buy/{SLUG}/done?session_id={sid}")
        return db().execute("SELECT * FROM referral_rewards WHERE session_id=?", (sid,)).fetchone()
    n_mail = len(mails())
    wc = ref_buy("jiro@example.invalid")
    check("パートナー: 売れたら現金の額は1口の税別価格の5割", wc is not None and wc["cash_yen"] == ((wc["max_price"] * 100 + 55) // 110) // 2 and wc["cash_yen"] > 0 and wc["choice"] == "")
    gm = [m for m in mails()[n_mail:] if "紹介のお礼" in mail_subj(m)]
    check("パートナー: 知らせのメールに現金の額と払い方", len(gm) == 1 and f"現金 {wc['cash_yen']:,}円" in mail_body(gm[0]) and "銀行振込" in mail_body(gm[0]))
    gc = f"/mind/gift/{wc['token']}"
    st, _, h = get(gc)
    check("パートナー: 選ぶページに現金と本の両方", st == 200 and "現金で受け取る" in h and "本で受け取る" in h and f"{wc['cash_yen']:,}円" in h)
    st, _, b = req("POST", gc, body={"take": "cash"})
    g = db().execute("SELECT * FROM referral_rewards WHERE id=?", (wc["id"],)).fetchone()
    check("パートナー: 現金を選ぶと記録され、読む権利は増えない", st == 200 and g["choice"] == "cash" and g["claimed_slug"] == "" and g["paid_at"] is None and "でお受けしました" in b.decode())
    st, _, b = req("POST", gc, body={"book": SLUG2})
    g = db().execute("SELECT * FROM referral_rewards WHERE id=?", (wc["id"],)).fetchone()
    check("パートナー: 現金を選んだあとは本に変えられない", g["choice"] == "cash" and g["claimed_slug"] == "")
    st, _, b = req("POST", gu, body={"take": "cash"})
    check("パートナー: 現金の額が 0 のお礼（前からのもの）は現金にできない", q1("SELECT choice FROM referral_rewards WHERE id=?", w["id"]) != "cash")
    st, j = api({"action": "ref_paid", "email": EM})
    check("払い: go が無ければ数えるだけ", st == 200 and j.get("unpaid") == 1 and j.get("yen") == wc["cash_yen"] and j.get("paid") == 0 and q1("SELECT paid_at FROM referral_rewards WHERE id=?", wc["id"]) is None)
    st, j = api({"action": "ref_paid", "email": EM, "note": "試験の振込", "go": 1})
    check("払い: go で払い済みになる", st == 200 and j.get("paid") == 1 and q1("SELECT paid_at FROM referral_rewards WHERE id=?", wc["id"]) is not None)
    st, _, h = get(f"/mind/read/{SLUG}", pcookie)
    check("払い: 読むページに「お支払い済み」", "お支払い済み" in h)
    c = db(); c.executemany("INSERT INTO ref_partners (email,note,created_at) VALUES (?,?,?)", [(f"p{i}@example.invalid", "", "2026-12-27 00:00:00") for i in range(9)]); c.commit(); c.close()
    c = db(); c.execute("INSERT INTO readers (book_slug,kind,name,company,email,token,created_at) SELECT book_slug,kind,name,company,'juuichi@example.invalid',token||'x',created_at FROM readers WHERE id=?", (prow["id"],)); c.commit(); c.close()
    st, j = api({"action": "ref_partner", "email": "juuichi@example.invalid"})
    check("パートナー: 11人目は足せない", st == 400 and "10 人まで" in (j.get("error") or ""), str(j)[:120])
    st, j = api({"action": "ref_partner", "email": EM, "on": 0})
    wn = ref_buy("saburo@example.invalid")
    check("パートナー: 外したあとのお礼は本だけに戻る", len(j.get("partners", [])) == 9 and wn is not None and wn["cash_yen"] == 0)

    # ---------------------------------------------------------------- 版が上がったことのお知らせ（2026-12-15）
    NOTES = "1. 第13章に、守りの節を足しました。\n2. 付録Eに3つのシステムを足しました。"
    n_mail = len(mails())
    st, j = api({"action": "notify", "book": SLUG, "notes": NOTES})
    em_of = lambda rows: sorted(r["email"] for r in rows)
    def buyers():
        c = db(); rows = c.execute("SELECT DISTINCT lower(email) FROM readers WHERE book_slug=? AND kind='purchase' AND revoked=0 AND email<>''", (SLUG,)).fetchall(); c.close()
        return sorted(r[0] for r in rows)
    BUY = buyers()
    check("お知らせ: send なしは宛先と文面を返すだけ（購入した人だけ・送らない・URL は伏せる）",
          st == 200 and j.get("ok") and EM in BUY and em_of(j.get("targets", [])) == BUY and "下書き 0.1版になりました" in j.get("subject", "")
          and NOTES in j.get("body", "") and pur not in j.get("body", "") and "（その方のリンク）" in j.get("body", "") and len(mails()) == n_mail
          and q1("SELECT COUNT(*) FROM version_notices") == 0, str(j)[:200])
    st, j = api({"action": "notify", "book": SLUG, "notes": NOTES, "who": "all"})
    check("お知らせ: who=all なら下書きの版で招待の人も宛先に（同じアドレスは1人）", st == 200 and EM in em_of(j["targets"]) and len(j["targets"]) > 1
          and len(set(em_of(j["targets"]))) == len(j["targets"]), str(em_of(j.get("targets", []))))
    st, j = api({"action": "notify", "book": SLUG, "notes": ""})
    check("お知らせ: 変わったところが空なら断る", st == 400 and not j.get("ok"))
    st, j = api({"action": "notify", "book": SLUG, "version": "9.9", "notes": NOTES})
    check("お知らせ: 無い版は断る", st == 400 and not j.get("ok"))
    st, j = api({"action": "notify", "book": SLUG, "notes": NOTES, "send": True})
    ms2 = mails()[n_mail:]
    mine = [m for m in ms2 if m["To"] == EM]
    nb = mine[0].get_payload(decode=True).decode("utf-8") if mine else ""
    ns = str(email.header.make_header(email.header.decode_header(mine[0]["Subject"]))) if mine else ""
    check("お知らせ: send で購入した人に1通（件名・その人の URL・変わったところ・追加の料金なし）",
          st == 200 and em_of(j.get("sent", [])) == BUY and len(ms2) == len(BUY) and len(mine) == 1 and "【バージョンアップのお知らせ】" in ns and TITLE in ns
          and f"{ORIGIN}/mind/read/{SLUG}?k={pur}" in nb and NOTES in nb and "追加の料金はかかりません" in nb and f"{CO} {NM}様" in nb, f"{len(ms2)} 通 {ns}")
    (TD / "notice_body.txt").write_text(f"Subject: {ns}\n\n{nb}", encoding="utf-8")
    st, j = api({"action": "notify", "book": SLUG, "notes": NOTES, "send": True})
    check("お知らせ: 同じ版をもう一度送っても、同じ人には送らない", st == 200 and j.get("sent") == [] and em_of(j.get("already", [])) == BUY and len(mails()) == n_mail + len(BUY))
    st, j = api({"action": "notify", "book": SLUG, "notes": NOTES, "who": "all"})
    inv_em = em_of(j.get("targets", []))
    st, j = api({"action": "notify", "book": SLUG, "mark": inv_em[:1]})
    check("お知らせ: mark は記録だけ（送らない）", st == 200 and len(inv_em) > 0 and em_of(j.get("marked", [])) == inv_em[:1] and len(mails()) == n_mail + len(BUY)
          and q1("SELECT status FROM version_notices WHERE email=?", inv_em[0] if inv_em else "") == "marked", str(j)[:160])

    # ---------------------------------------------------------------- 1.0（完全版）を出す
    r = run([PY, "scripts/put_version.py", "--book", SLUG, "--version", "1.0", "--label", "1.0版", "--final", "--data", str(DATA), "--site", ORIGIN])
    check("put_version.py --final で 1.0 を置いて登録", r.returncode == 0 and "登録 version: OK" in r.stdout)
    st, j = api({"action": "notify", "book": SLUG, "version": "0.1", "notes": NOTES})
    check("お知らせ: いま出ていない版（0.1）は知らせられない", st == 400 and not j.get("ok"))
    st, j = api({"action": "notify", "book": SLUG, "notes": NOTES, "who": "all"})
    check("お知らせ: 完全版は who=all でも購入した人だけ（1.0 はまだ知らせていない）", st == 200 and sorted(r["email"] for r in j.get("targets", [])) == buyers() and "1.0版になりました" in j.get("subject", ""), str(j)[:160])
    # 管理画面から: 宛先と文面を見る → 同じ中身のときだけ送る
    apost = lambda body: req("POST", "/mind/admin", body={"csrf": csrf, **body}, headers={"Cookie": acook})
    n_mail = len(mails()); BUY1 = buyers()
    st, _, b = apost({"do": "notify_preview", "book": SLUG, "who": "purchase", "notes": NOTES}); h = b.decode()
    mchk = re.search(r'name="check" value="([a-f0-9]{64})"', h)
    pane = (re.search(r'id="notify-check".*?</form>', h, re.S) or re.search(r"$^", "")) 
    pane = pane.group(0) if pane else ""
    check("お知らせ（管理画面）: 宛先と文面を見る（まだ送らない・その人の URL は出さない）", st == 200 and "まだ送っていません" in h and f"これから送る人（{len(BUY1)}）" in h
          and EM in pane and "1.0版になりました" in pane and "第13章に、守りの節を足しました" in pane and bool(mchk) and pur not in pane and "（その方のリンク）" in pane and len(mails()) == n_mail)
    st, _, b = apost({"do": "notify_send", "book": SLUG, "who": "purchase", "notes": NOTES + "\n書き換え", "check": mchk.group(1) if mchk else ""}); h = b.decode()
    check("お知らせ（管理画面）: 確かめたあとで文面が変わっていたら送らない", "やり直してください" in h and len(mails()) == n_mail)
    st, _, b = apost({"do": "notify_send", "book": SLUG, "who": "purchase", "notes": NOTES, "check": mchk.group(1) if mchk else ""}); h = b.decode()
    check("お知らせ（管理画面）: この文面で送る → 購入した人の数だけ届く", st == 200 and f"{len(BUY1)} 通送りました" in h and len(mails()) == n_mail + len(BUY1)
          and q1("SELECT COUNT(*) FROM version_notices WHERE version='1.0' AND status='sent'") == len(BUY1), f"{len(mails()) - n_mail} 通")
    st, _, b = apost({"do": "notify_preview", "book": SLUG, "who": "purchase", "notes": NOTES}); h = b.decode()
    check("お知らせ（管理画面）: 送ったあとは、これから送る人が0・送るボタンなし", "これから送る人（0）" in h and f"もう知らせた人（{len(BUY1)}）" in h and 'value="notify_send"' not in h)
    st, _, h = get(read_url(SLUG, inv))
    check("招待で 1.0 は読めず、購入へ案内", st == 403 and PHRASE not in h and "完全版は購入した方が読めます" in h and f'href="/mind/buy/{SLUG}"' in h and "mdbk-wm" not in h, f"HTTP {st}")
    st, _, h = get(read_url(SLUG), cookie)
    check("招待のクッキーでも 1.0 は読めない", st == 403 and PHRASE not in h)
    st, _, b = req("GET", f"/mind/read/{SLUG}/img/cover.jpg?k={inv}")
    check("招待で 1.0 の画像も出ない", st == 403)
    st, _, h = get(read_url(SLUG, pur))
    wm = re.search(r'<div class="mdbk-wm".*?</svg></div>', h, re.S)
    check("購入は 1.0 も読める（ヘッダーと透かしに 1.0版）", st == 200 and PHRASE in h and bool(wm) and "1.0版" in wm.group(0) and CO in wm.group(0)
          and f"No.{pur_id:05d}" in wm.group(0) and '<span class="ver">1.0版</span>' in h, f"HTTP {st}")
    st, _, b = req("GET", f"/mind/read/{SLUG}/img/cover.jpg?k={pur}")
    check("購入は 1.0 の画像も出る", st == 200 and b[:3] == b"\xff\xd8\xff")
    st, _, h = get(f"/mind/{SLUG}")
    check("紹介ページの版も 1.0版 に", st == 200 and "1.0版" in h and PHRASE not in h)
    shot("read-purchase-1.0", read_url(SLUG, pur), pdf=True)

    # ---------------------------------------------------------------- 購入した人専用の MCP（AI と一緒に読む）
    def mcp(key, payload, method="POST", raw=None):
        st, hd, b = req(method, f"/mind/mcp/{key}", body=raw if raw is not None else (json.dumps(payload) if payload is not None else None),
                        headers={"Content-Type": "application/json", "Accept": "application/json, text/event-stream"})
        try:
            j = json.loads(b) if b else None
        except ValueError:
            j = None
        return st, j, hd
    def call(key, name, args=None, i=9):
        st, j, _ = mcp(key, {"jsonrpc": "2.0", "id": i, "method": "tools/call", "params": {"name": name, "arguments": args or {}}})
        r = (j or {}).get("result") or {}
        return st, r.get("isError"), "".join(c.get("text", "") for c in r.get("content", []))
    st, _, h = get(read_url(SLUG, pur))
    mk = re.search(rf"{re.escape(ORIGIN)}/mind/mcp/([a-f0-9]{{40}})", h)
    check("MCP: 購入した人の読むページに「AI と一緒に読む」と専用の URL", st == 200 and "AI と一緒に読む" in h and bool(mk))
    check("MCP: 読むページに script を置かないまま", "<script" not in h.lower())
    mkey = mk.group(1) if mk else "0" * 40
    st, _, h = get(f"/mind/buy/{SLUG}/done?session_id={sid1}")
    check("MCP: 購入のあとの画面にも同じ URL", f"/mind/mcp/{mkey}" in h)
    st, _, h = get(read_url(SLUG, row.split("|")[0]))
    check("MCP: 印の無い招待の人には鍵を作らない", q1("SELECT COUNT(*) FROM readers WHERE kind='invite' AND mcp_ok=0 AND mcp_key IS NOT NULL AND mcp_key<>''") == 0)
    st, _, _ = req("POST", f"/mind/mcp/{ikey}", body=json.dumps({"jsonrpc": "2.0", "id": 1, "method": "ping"}), headers={"Content-Type": "application/json"})
    check("MCP: 招待の人は、完全版になったら印があっても 401", st == 401, f"HTTP {st}")
    st, j, _ = mcp(mkey, None, method="GET")
    check("MCP: GET は 405", st == 405, f"HTTP {st}")
    st, j, _ = mcp("1" * 40, {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {}})
    check("MCP: 知らない鍵は 401", st == 401, f"HTTP {st}")
    st, j, _ = mcp(mkey, None, raw="{not json")
    check("MCP: JSON でなければ 400", st == 400, f"HTTP {st}")
    st, j, hd = mcp(mkey, {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "t", "version": "1"}}})
    res = (j or {}).get("result") or {}
    check("MCP: initialize（版・tools・instructions に書名）", st == 200 and res.get("protocolVersion") == "2025-06-18" and "tools" in res.get("capabilities", {})
          and TITLE in res.get("instructions", "") and "noindex" in ",".join(hget(hd, "X-Robots-Tag")), f"HTTP {st}")
    st, j, _ = mcp(mkey, {"jsonrpc": "2.0", "method": "notifications/initialized"})
    check("MCP: 通知は 202", st == 202, f"HTTP {st}")
    st, j, _ = mcp(mkey, {"jsonrpc": "2.0", "id": 2, "method": "tools/list"})
    names = [t["name"] for t in ((j or {}).get("result") or {}).get("tools", [])]
    check("MCP: tools/list に5つの道具", names == ["book_info", "table_of_contents", "read_section", "search", "version_changes"], str(names))
    st, err, tx = call(mkey, "book_info")
    check("MCP: book_info（書名・いまの版・読んでいる人）", st == 200 and not err and TITLE in tx and "1.0版" in tx and NM in tx, tx[:120])
    st, err, toc = call(mkey, "table_of_contents")
    ids = re.findall(r"^\s*(c[0-9a-z_-]+)\t", toc, re.M)
    check("MCP: 目次に章と節の id", st == 200 and not err and len(ids) >= 10, f"{len(ids)} 件")
    st, err, tx = call(mkey, "search", {"query": PHRASE})
    hid = re.search(r"^(c[0-9a-z_-]+)\t", tx, re.M)
    check("MCP: search で本文の言葉が当たる", st == 200 and not err and bool(hid), tx[:160])
    st, err, tx = call(mkey, "read_section", {"id": hid.group(1) if hid else "x"})
    check("MCP: read_section の頭にお名前（ご購入・番号）と版・本文", st == 200 and not err and tx.startswith("【X-Direct Kurage Mind】") and NM in tx[:120]
          and f"No.{pur_id:05d}" in tx[:160] and PHRASE in tx, tx[:160])
    chap = [i for i in ids if "-" not in i]
    st, err, tx = call(mkey, "read_section", {"id": chap[0] if chap else "x"})
    check("MCP: 章の id で章を読める", st == 200 and not err and len(tx) > 200)
    st, err, tx = call(mkey, "read_section", {"id": "nope"})
    check("MCP: 無い id は isError", err is True and "ありません" in tx)
    st, err, tx = call(mkey, "search", {"query": "zzzzこの言葉は無い"})
    check("MCP: 見つからないときは見つからないと返す", not err and "見つかりませんでした" in tx)
    st, err, tx = call(mkey, "version_changes")
    check("MCP: version_changes（0.1 と 1.0 の2つの版）", not err and "下書き 0.1版" in tx and "1.0版" in tx and "最初の版" in tx, tx[:200])
    st, j, _ = mcp(mkey, [{"jsonrpc": "2.0", "id": 21, "method": "ping"}, {"jsonrpc": "2.0", "id": 22, "method": "tools/list"}])
    check("MCP: 一括の呼び出し", st == 200 and isinstance(j, list) and [x.get("id") for x in j] == [21, 22])
    st, j, _ = mcp(mkey, {"jsonrpc": "2.0", "id": 3, "method": "nope/x"})
    check("MCP: 無い呼び出しは -32601", ((j or {}).get("error") or {}).get("code") == -32601)
    check("MCP: 呼び出しを記録（mcp_calls）", q1("SELECT COUNT(*) FROM mcp_calls WHERE reader_id=? AND method='tools/call'", pur_id) >= 8)
    with db() as c:
        c.execute("INSERT INTO mcp_calls (reader_id,book_slug,method,tool,arg,chars,ok,ip,ua,called_at) VALUES (?,?,?,?,?,?,?,?,?,datetime('now','localtime'))",
                  (pur_id, SLUG, "tools/call", "read_section", "{}", 400000, 1, "127.0.0.1", "test"))
    st, err, tx = call(mkey, "book_info")
    check("MCP: 24時間の上限を超えたら isError", err is True and "上限" in tx, tx[:80])
    with db() as c:
        c.execute("DELETE FROM mcp_calls WHERE chars=400000")
        c.execute("UPDATE readers SET revoked=1 WHERE id=?", (pur_id,))
    st, j, _ = mcp(mkey, {"jsonrpc": "2.0", "id": 1, "method": "tools/list"})
    check("MCP: 取り消したら 401", st == 401, f"HTTP {st}")
    with db() as c:
        c.execute("UPDATE readers SET revoked=0 WHERE id=?", (pur_id,))
    st, j, _ = mcp(mkey, {"jsonrpc": "2.0", "id": 1, "method": "ping"})
    check("MCP: 戻せばまた使える・鍵は同じ", st == 200 and q1("SELECT mcp_key FROM readers WHERE id=?", pur_id) == mkey)

    # ---------------------------------------------------------------- 購入した人の電子書籍のファイル（EPUB）
    import zipfile, io as _io
    from lxml import etree
    st, _, h = get(read_url(SLUG, pur))
    check("EPUB: 購入した人の読むページにダウンロードのボタン", f'href="/mind/epub/{SLUG}?k={pur}"' in h and "EPUB をダウンロード" in h)
    st, _, h = get(f"/mind/buy/{SLUG}/done?session_id={sid1}")
    check("EPUB: 購入のあとの画面にもボタン", f"/mind/epub/{SLUG}?k={pur}" in h)
    check("EPUB: 購入メールに案内", "電子書籍のファイル（EPUB）" in (mails()[0].get_body(("plain",)).get_content() if mails() else ""))
    st, _, _ = req("GET", f"/mind/epub/{SLUG}?k={itok}")
    check("EPUB: 招待の人は、完全版になったら印があっても渡さない（403）", st == 403, f"HTTP {st}")
    st, _, _ = req("GET", f"/mind/epub/{SLUG}?k=" + "0" * 40)
    check("EPUB: 知らないトークンは 403", st == 403, f"HTTP {st}")
    st, _, _ = req("GET", f"/mind/epub/{SLUG}")
    check("EPUB: トークンもクッキーも無ければ 403", st == 403, f"HTTP {st}")
    t0 = time.time()
    st, hd, ep = req("GET", f"/mind/epub/{SLUG}?k={pur}")
    took = time.time() - t0
    (TD / "book.epub").write_bytes(ep)
    cd = (hget(hd, "Content-Disposition") or [""])[0]
    check("EPUB: 200・application/epub+zip・ファイル名", st == 200 and (hget(hd, "Content-Type") or [""])[0] == "application/epub+zip"
          and f'filename="{SLUG}-1.0-No{pur_id:05d}.epub"' in cd and "filename*=UTF-8''" in cd, f"HTTP {st} {len(ep)} バイト {took:.1f}秒 {cd[:80]}")
    ok_zip = False; names = []
    try:
        zf = zipfile.ZipFile(_io.BytesIO(ep)); ok_zip = zf.testzip() is None; names = zf.namelist()
    except Exception as e:
        print("zip:", e)
    check("EPUB: zip として壊れていない（CRC）", ok_zip)
    check("EPUB: 先頭が無圧縮の mimetype（application/epub+zip）", ep[30:38] == b"mimetype" and ep[38:58] == b"application/epub+zip" and names[:1] == ["mimetype"]
          and zf.getinfo("mimetype").compress_type == 0)
    bad_xml = []
    docs = {}
    for n in names:
        if n.endswith((".xhtml", ".opf", ".ncx", ".xml")):
            try:
                docs[n] = etree.fromstring(zf.read(n))
            except Exception as e:
                bad_xml.append(f"{n}: {e}")
    check("EPUB: XHTML・opf・ncx はすべて XML として正しい", not bad_xml and len(docs) >= 30, "; ".join(bad_xml[:3]))
    NS = {"o": "http://www.idpf.org/2007/opf", "dc": "http://purl.org/dc/elements/1.1/", "x": "http://www.w3.org/1999/xhtml"}
    opf = docs.get("OEBPS/content.opf")
    man = {i.get("id"): i for i in opf.findall(".//o:manifest/o:item", NS)} if opf is not None else {}
    hrefs = {"OEBPS/" + i.get("href") for i in man.values()}
    files = {n for n in names if n not in ("mimetype", "META-INF/container.xml", "OEBPS/content.opf")}
    check("EPUB: manifest とファイルがぴったり合う", hrefs == files, f"足りない {sorted(files - hrefs)[:3]} 余分 {sorted(hrefs - files)[:3]}")
    spine = [i.get("idref") for i in opf.findall(".//o:spine/o:itemref", NS)] if opf is not None else []
    check("EPUB: spine は manifest にある・表紙→本文→奥付", spine and all(x in man for x in spine) and spine[0] == "cover" and spine[-1] == "colophon" and len(spine) >= 25, str(spine[:3]))
    check("EPUB: nav（properties=nav）・cover-image・dc:title・language・identifier・modified", any(i.get("properties") == "nav" for i in man.values())
          and any(i.get("properties") == "cover-image" for i in man.values()) and opf.findtext(".//dc:title", namespaces=NS) == TITLE
          and opf.findtext(".//dc:language", namespaces=NS) == "ja" and (opf.findtext(".//dc:identifier", namespaces=NS) or "").startswith("urn:uuid:")
          and opf.find(".//o:meta[@property='dcterms:modified']", NS) is not None)
    # リンクと画像の行き先がすべてある
    ids = {n: set(d.xpath("//@id")) for n, d in docs.items() if n.endswith(".xhtml")}
    import posixpath
    broken = []
    for n, d in docs.items():
        if not n.endswith(".xhtml"):
            continue
        base = posixpath.dirname(n)
        for a in d.xpath("//x:a/@href", namespaces=NS) + d.xpath("//x:img/@src", namespaces=NS) + d.xpath("//x:link/@href", namespaces=NS):
            if a.startswith(("http://", "https://")):
                continue
            path, _, frag = a.partition("#")
            tgt = posixpath.normpath(posixpath.join(base, path)) if path else n
            if tgt not in names or (frag and frag not in ids.get(tgt, set())):
                broken.append(f"{n} -> {a}")
    check("EPUB: 本の中のリンク・画像の行き先がすべてある", not broken, "; ".join(broken[:3]))
    nimg = len([n for n in names if n.startswith("OEBPS/images/")])
    check("EPUB: 図が入っている（60点以上）", nimg >= 60, f"{nimg} 点")
    allx = "".join(etree.tostring(d, encoding="unicode") for n, d in docs.items() if n.endswith(".xhtml"))
    check("EPUB: 本文が入っている", PHRASE in allx and len(allx) > 140000, f"{len(allx)} 字")
    colo = etree.tostring(docs.get("OEBPS/text/colophon.xhtml"), encoding="unicode") if "OEBPS/text/colophon.xhtml" in docs else ""
    wm = f"{NM}様（ご購入・No.{pur_id:05d}）の閲覧用・1.0版"
    check("EPUB: 奥付にお名前・番号・版、各章の終わりにも", NM in colo and f"No.{pur_id:05d}" in colo and "1.0版" in colo and allx.count(wm) >= 25
          and wm in (opf.findtext(".//dc:rights", namespaces=NS) or ""), f"章の印 {allx.count(wm)}")
    check("EPUB: 読むリンク（トークン）・メール・script を入れない", pur not in ep.decode("latin-1") and EM not in allx and "<script" not in allx and "loading=" not in allx and "totop" not in allx)
    nav = docs.get("OEBPS/nav.xhtml")
    navn = len(nav.xpath("//x:nav[@*[local-name()='type']='toc']//x:a", namespaces=NS)) if nav is not None else 0
    check("EPUB: 目次（nav）に章と節", navn >= 150, f"{navn} 項目")
    check("EPUB: 作るのが速い（10秒未満）", took < 10, f"{took:.1f}秒")
    check("EPUB: ダウンロードを記録", q1("SELECT COUNT(*) FROM epub_downloads WHERE reader_id=?", pur_id) == 1)
    st, _, ep2 = req("GET", f"/mind/epub/{SLUG}?k={pur}")
    check("EPUB: 2回目は取っておいた部品から作る（中身は同じ本文）", st == 200 and abs(len(ep2) - len(ep)) < 200
          and (TR / "mind" / "data" / "books" / SLUG / "1.0" / "epub_parts.json").exists())
    with db() as c:
        for _ in range(20):
            c.execute("INSERT INTO epub_downloads (reader_id,book_slug,version,bytes,downloaded_at) VALUES (?,?,?,?,datetime('now','localtime'))", (pur_id, SLUG, "1.0", 1))
    st, _, _ = req("GET", f"/mind/epub/{SLUG}?k={pur}")
    check("EPUB: 24時間に20回を超えたら 429", st == 429, f"HTTP {st}")
    with db() as c:
        c.execute("DELETE FROM epub_downloads WHERE bytes=1")

    # ---------------------------------------------------------------- ご利用案内（/mind/help・検索に出す）
    st, hd, h = get("/mind/help")
    check("ご利用案内: 200・noindex なし・canonical・FAQ の構造化データ", st == 200 and "noindex" not in h and f'rel="canonical" href="{ORIGIN}/mind/help"' in h
          and '"@type":"FAQPage"' in h and not any("noindex" in v for v in hget(hd, "X-Robots-Tag")), f"HTTP {st}")
    check("ご利用案内: 購入するとできること（EPUB・MCP・証明書）と証明書の節", 'id="merit"' in h and 'id="cert"' in h and 'id="epub"' in h and "No.001／100" in h and "限定100冊とは何ですか" in h)
    check("ご利用案内: 応援（購入）・デジタル所有証明書・AI と一緒に読む（MCP）・評価・ChatGPT/Claude", all(w in h for w in ["応援（購入）の流れ", "デジタル所有証明書", "AI と一緒に読む（MCP）", "星とレビューで評価する", "ChatGPT", "Claude"]))
    check("ご利用案内: 見出しの下に X 共有とコピー・ヘッダーのロゴ・フッター", "x.com/intent/post" in h and "紹介文とリンクをコピー" in h and 'class="logo"' in h and 'class="mf2"' in h)
    check("ご利用案内: 完全版の価格は出さない・「無料」を売りにしない", "99,000" not in h and "無料" not in h)
    st, _, h = get(f"/mind/{SLUG}")
    check("紹介ページに購入するとできること", 'id="merit"' in h and "電子書籍のアプリで読める（EPUB）" in h)
    check("紹介ページとフッターからご利用案内へ", h.count('href="/mind/help"') >= 2)

    # ---------------------------------------------------------------- 購入した人の評価（星とレビュー）
    st, _, h = get(read_url(SLUG, pur))
    check("評価: 購入した人の読むページに評価の欄・script なし", 'id="mreview"' in h and f'action="/mind/review/{SLUG}"' in h and "<script" not in h.lower())
    st, _, h = get(f"/mind/{SLUG}")
    check("評価: まだ無いうちは紹介ページに出さない・aggregateRating なし", "購入した方の評価" not in h and "aggregateRating" not in h)
    n_mail = len(mails())
    st, _, _ = req("POST", f"/mind/review/{SLUG}", body={"k": itok, "rating": "5", "body": "招待の人が書いてみるテストの本文です。"})
    check("評価: 招待の人は書けない（403）", st == 403 and q1("SELECT COUNT(*) FROM reviews") == 0, f"HTTP {st}")
    st, _, _ = req("POST", f"/mind/review/{SLUG}", body={"k": "0" * 40, "rating": "5", "body": "知らない鍵で書いてみるテストの本文です。"})
    check("評価: 知らないトークンは 403", st == 403, f"HTTP {st}")
    st, _, b = req("POST", f"/mind/review/{SLUG}", body={"k": pur, "rating": "6", "body": "星が6のテストの本文です。"})
    check("評価: 星が1〜5でなければ 400", st == 400 and "星を1〜5" in b.decode(), f"HTTP {st}")
    st, _, b = req("POST", f"/mind/review/{SLUG}", body={"k": pur, "rating": "4", "body": "短い"})
    check("評価: 本文が短すぎれば 400", st == 400, f"HTTP {st}")
    RV = "第6章の4つの段階の整理が、社内で説明するときにそのまま使えました。<b>太字</b>"
    st, hd, _ = req("POST", f"/mind/review/{SLUG}", body={"k": pur, "rating": "4", "title": "社内の説明に使えた", "body": RV, "nickname": "名古屋の読者"})
    check("評価: 送ると 303 で読むページへ戻る・確認待ちで入る", st == 303 and (hget(hd, "Location") or [""])[0].endswith("#mreview")
          and q1("SELECT status FROM reviews WHERE reader_id=?", pur_id) == "pending", f"HTTP {st}")
    ms = mails()
    check("評価: 管理する人へ【評価の確認待ち】のメール", len(ms) == n_mail + 1 and "評価の確認待ち" in str(ms[-1]["Subject"]) and "info@exdirect.net" in str(ms[-1]["To"]))
    st, _, h = get(read_url(SLUG, pur))
    check("評価: 読むページに「受け付けました」と書いた内容", "確認してから、本の紹介ページに載せます" in h and 'value="4" required checked' in h and "名古屋の読者" in h)
    st, _, h = get(f"/mind/{SLUG}")
    check("評価: 確認待ちのうちは紹介ページに出ない", "購入した方の評価" not in h and "aggregateRating" not in h and "社内の説明に使えた" not in h)
    st, _, b = req("GET", "/mind/admin", headers={"Cookie": acook}); ah = b.decode()
    acsrf = re.search(r'name="csrf" value="([^"]+)"', ah).group(1)
    rid = q1("SELECT id FROM reviews WHERE reader_id=?", pur_id)
    check("評価: 管理画面に確認待ちとして出る", 'id="reviews"' in ah and "確認待ち" in ah and "社内の説明に使えた" in ah)
    req("POST", "/mind/admin", body={"csrf": acsrf, "do": "rv_approve", "id": str(rid)}, headers={"Cookie": acook})
    st, _, h = get(f"/mind/{SLUG}")
    ld = [json.loads(x) for x in re.findall(r'<script type="application/ld\+json">(.*?)</script>', h, re.S)]
    ld = [y for x in ld for y in (x if isinstance(x, list) else [x])]   # 本と FAQPage を配列で出すことがある
    ld = [y for x in ld for y in (x.get("@graph", [x]) if isinstance(x, dict) else [x])]   # 2026-12-15 から @graph にまとめて出す
    book = next((x for x in ld if x.get("@type") == "Book"), {})
    ar = book.get("aggregateRating", {})
    check("評価: 公開すると紹介ページに星・題・表示名・版", "購入した方の評価" in h and "★★★★☆" in h and "社内の説明に使えた" in h and "名古屋の読者" in h and "1.0版を読んで" in h)
    check("評価: 本文は文字のまま（HTML にしない）・名前と会社は出さない", "&lt;b&gt;太字&lt;/b&gt;" in h and "<b>太字</b>" not in h and NM not in h.split("購入した方の評価")[1].split("著者について")[0] and CO not in h.split("購入した方の評価")[1].split("著者について")[0])
    check("評価: Book の aggregateRating（4.0・1件）と review", ar.get("ratingValue") == "4.0" and ar.get("reviewCount") == 1 and len(book.get("review", [])) == 1
          and book["review"][0]["author"]["name"] == "名古屋の読者", json.dumps(ar, ensure_ascii=False))
    st, _, _ = req("POST", f"/mind/review/{SLUG}", body={"k": pur, "rating": "5", "title": "書き直し", "body": "読み返して、第8章の手順書の話がいちばん役に立ちました。", "nickname": ""})
    st, _, h = get(f"/mind/{SLUG}")
    check("評価: 書き直すと確認待ちに戻り、紹介ページから消える（1人1件のまま）", q1("SELECT COUNT(*) FROM reviews WHERE reader_id=?", pur_id) == 1
          and q1("SELECT status FROM reviews WHERE reader_id=?", pur_id) == "pending" and "購入した方の評価" not in h)
    req("POST", "/mind/admin", body={"csrf": acsrf, "do": "rv_approve", "id": str(rid)}, headers={"Cookie": acook})
    st, _, h = get(f"/mind/{SLUG}")
    check("評価: 表示名が空なら「所有者 No.001」", "所有者 No.001" in h.split("購入した方の評価")[1] and "★★★★★" in h)
    req("POST", "/mind/admin", body={"csrf": acsrf, "do": "rv_hide", "id": str(rid)}, headers={"Cookie": acook})
    st, _, h = get(f"/mind/{SLUG}")
    check("評価: 載せないにすると消える", "購入した方の評価" not in h and "aggregateRating" not in h)
    req("POST", "/mind/admin", body={"csrf": acsrf, "do": "rv_approve", "id": str(rid)}, headers={"Cookie": acook})
    st, _, _ = req("GET", f"/mind/review/{SLUG}")
    check("評価: GET は 405", st == 405, f"HTTP {st}")
    shot("help", "/mind/help")
    shot("book-reviews", f"/mind/{SLUG}")

    # ---------------------------------------------------------------- ギフト券（2026-12-22）
    import calendar
    with db() as c:
        c.execute("UPDATE books SET status='public', price_limit=0, price_yen=1000 WHERE slug=?", (SLUG2,))
    def gc_exp(d):
        y, m = d.year, d.month + 6
        y, m = y + (m - 1) // 12, (m - 1) % 12 + 1
        return (datetime.date(y, m, min(d.day, calendar.monthrange(y, m)[1])) - datetime.timedelta(days=1)).isoformat() + " 23:59:59"
    def gc_row(code): return db().execute("SELECT * FROM giftcards WHERE code=?", (code,)).fetchone()
    def gc_left(code):
        return q1("SELECT g.amount - COALESCE((SELECT SUM(amount) FROM giftcard_uses u WHERE u.card_id=g.id AND u.state IN ('held','used')),0) FROM giftcards g WHERE g.code=?", code)
    def gc_make(amount, expires=None):
        code = "".join(secrets.choice("ABCDEFGHJKLMNPQRSTUVWXYZ23456789") for _ in range(16))
        with db() as c:
            c.execute("INSERT INTO giftcards (code,session_id,amount,from_name,from_email,created_at,expires_at) VALUES (?,?,?,?,?,datetime('now','localtime'),?)",
                      (code, "cs_test_made_" + secrets.token_hex(8), amount, "試験", "gc@example.invalid", expires or gc_exp(datetime.date.today())))
        return code
    def gc_buy(code, qty, email, slug=SLUG2):
        return req("POST", f"/mind/buy/{slug}", body={"name": "券 使子", "company": "", "email": email, "qty": str(qty), "giftcard": code})
    r = run(["php", "-r", f'define("MIND_BOOT",1); define("MIND_DATA","{DATA}"); require "{TR}/mind/inc/lib.php"; echo mind_gc_expiry("2026-12-22 10:00:00"), "|", mind_gc_expiry("2026-08-31 09:00:00"), "|", mind_gc_expiry("2027-08-30 09:00:00");'])
    check("ギフト券: 有効期限は発行の日から6か月以内（12/22→6/21・8/31→2/27・うるう年 8/30→2/28）", r.stdout.strip() == "2027-06-21 23:59:59|2027-02-27 23:59:59|2028-02-28 23:59:59", r.stdout + r.stderr[:200])
    st, hd, h = get("/mind/giftcard")
    check("ギフト券の案内: 200・名前・6か月・払い戻し不可・申し込みと残高の欄", st == 200 and "X-Direct Kurage Mind ギフト券" in h and "発行の日から6か月" in h and "払い戻しはできません" in h
          and 'name="amount" value="3300"' in h and 'name="check"' in h, f"HTTP {st}")
    check("ギフト券の案内: 検索に出してよい（noindex なし・canonical・FAQ）", "noindex" not in h and f'rel="canonical" href="{ORIGIN}/mind/giftcard"' in h and "FAQPage" in h)
    n_log = len(stripe_log())
    st, _, b = req("POST", "/mind/giftcard", body={"amount": "other", "amount_other": "500", "from_name": "贈 太郎", "from_email": "okuru@example.invalid"})
    check("ギフト券: 下限より小さい金額は受けない（Stripe を呼ばない）", st == 200 and "1,100円から110,000円まで" in b.decode() and len(stripe_log()) == n_log)
    st, _, b = req("POST", "/mind/giftcard", body={"amount": "9999", "from_name": "贈 太郎", "from_email": "okuru@example.invalid"})
    check("ギフト券: 選べない金額は受けない", st == 200 and "金額を選んでください" in b.decode() and len(stripe_log()) == n_log)
    n_mail = len(mails())
    st, hd, _ = req("POST", "/mind/giftcard", body={"amount": "3300", "from_name": "贈 太郎", "from_email": "okuru@example.invalid",
                                                    "to_name": "受 花子", "to_email": "ukeru@example.invalid", "message": "いつもありがとう。\n好きな本をどうぞ。"})
    loc = (hget(hd, "Location") or [""])[0]
    gsid = loc.rsplit("/", 1)[-1]
    fm = stripe_log()[-1].get("form", {})
    check("ギフト券: 購入ボタンで Stripe Checkout へ（3,300円・1件・戻り先）", st == 303 and gsid.startswith("cs_test_") and fm.get("line_items[0][price_data][unit_amount]") == "3300"
          and fm.get("line_items[0][quantity]") == "1" and fm.get("metadata[mind_gc]") == "buy" and "ギフト券" in fm.get("line_items[0][price_data][product_data][name]", "")
          and fm.get("success_url") == f"{ORIGIN}/mind/giftcard/done?session_id={{CHECKOUT_SESSION_ID}}", f"HTTP {st}")
    st, _, h = get(f"/mind/giftcard/done?session_id={gsid}")
    check("ギフト券: unpaid のときは発行されない", st == 402 and q1("SELECT COUNT(*) FROM giftcards") == 0, f"HTTP {st}")
    st, _, h = get(f"/mind/buy/{SLUG2}/done?session_id={gsid}")
    stripe_paid(gsid)
    st2, _, h2 = get(f"/mind/buy/{SLUG2}/done?session_id={gsid}")
    check("ギフト券のお支払いでは、本の購入は作られない", st == 402 and st2 == 402 and q1("SELECT COUNT(*) FROM purchases WHERE session_id=?", gsid) == 0)
    with concurrent.futures.ThreadPoolExecutor(8) as ex:
        res = list(ex.map(lambda _: req("GET", f"/mind/giftcard/done?session_id={gsid}"), range(8)))
    g1 = db().execute("SELECT * FROM giftcards WHERE session_id=?", (gsid,)).fetchone()
    check("ギフト券: paid なら発行・8つ同時に開いても1枚", all(x[0] == 200 for x in res) and q1("SELECT COUNT(*) FROM giftcards") == 1 and g1 is not None, str([x[0] for x in res]))
    code1 = g1["code"] if g1 else ""
    fmt1 = "-".join(code1[i:i + 4] for i in range(0, 16, 4))
    h = res[0][2].decode()
    check("ギフト券: コードは16字（見間違えやすい字なし）・画面に出る・noindex", re.fullmatch(r"[A-HJ-NP-Z2-9]{16}", code1) is not None and fmt1 in h and "noindex" in h)
    check("ギフト券: 金額・期限（今日から6か月以内）・相手とメッセージの記録", g1["amount"] == 3300 and g1["expires_at"] == gc_exp(datetime.date.today())
          and g1["to_email"] == "ukeru@example.invalid" and "好きな本をどうぞ" in g1["message"], g1["expires_at"])
    ms = mails()[n_mail:]
    def mbody(m): return m.get_content() if not m.is_multipart() else ""
    to_m = [m for m in ms if m["To"] == "ukeru@example.invalid"]
    from_m = [m for m in ms if m["To"] == "okuru@example.invalid"]
    check("ギフト券のメール: 相手と買った人に1通ずつ", len(ms) == 2 and len(to_m) == 1 and len(from_m) == 1, f"{len(ms)} 通")
    if to_m and from_m:
        tb, fb = mbody(to_m[0]), mbody(from_m[0])
        (TD / "giftcard_mail_to.txt").write_text(str(email.header.make_header(email.header.decode_header(to_m[0]["Subject"]))) + "\n\n" + tb, encoding="utf-8")
        (TD / "giftcard_mail_from.txt").write_text(str(email.header.make_header(email.header.decode_header(from_m[0]["Subject"]))) + "\n\n" + fb, encoding="utf-8")
        print("---- ギフト券のメール（相手あて）----\n" + (TD / "giftcard_mail_to.txt").read_text(encoding="utf-8") + "----")
        print("---- ギフト券のメール（買った人あて）----\n" + (TD / "giftcard_mail_from.txt").read_text(encoding="utf-8") + "----")
        check("ギフト券のメール（相手）: 贈り主・メッセージ・コード・期限・残高のページ", "贈 太郎 様から" in tb and "好きな本をどうぞ" in tb and fmt1 in tb and "有効期限" in tb and f"{ORIGIN}/mind/giftcard/{code1}" in tb)
        check("ギフト券のメール（買った人）: コード・相手にも送ったこと・払い戻し不可", fmt1 in fb and "ukeru@example.invalid" in fb and "払い戻し・換金はできません" in fb)
        check("ギフト券のメール: 件名に名前", "X-Direct Kurage Mind" in (TD / "giftcard_mail_to.txt").read_text(encoding="utf-8").split("\n")[0] and "ギフト券" in (TD / "giftcard_mail_from.txt").read_text(encoding="utf-8").split("\n")[0])
    check("ギフト券: メールを送れた印", q1("SELECT mail_ok FROM giftcards WHERE code=?", code1) == 1)
    st, hd, h = get(f"/mind/giftcard/{code1}")
    check("残高のページ: 200・残高 3,300円・期限・noindex・no-store・コードを覚える", st == 200 and "残高 3,300円" in h and "有効期限" in h and "noindex" in h
          and any("no-store" in v for v in hget(hd, "Cache-Control")) and any(v.startswith("mind_gc=" + code1) and "HttpOnly" in v for v in hget(hd, "Set-Cookie"))
          and hget(hd, "Referrer-Policy") == ["no-referrer"], f"HTTP {st}")
    st, _, h = get(f"/mind/giftcard/{fmt1.lower()}")
    check("残高のページ: 小文字・ハイフン入りでも開く", st == 200 and "残高 3,300円" in h)
    wrong = code1[:-1] + ("A" if code1[-1] != "A" else "B")
    check("残高のページ: 知らないコードは 404", get(f"/mind/giftcard/{wrong}")[0] == 404 and get("/mind/giftcard/AAAA")[0] == 404)
    st, hd, _ = req("POST", "/mind/giftcard", body={"check": " " + fmt1.lower() + " "})
    check("残高を確かめる欄: コードを入れると残高のページへ", st == 303 and (hget(hd, "Location") or [""])[0] == f"{ORIGIN}/mind/giftcard/{code1}")
    st, _, b = req("POST", "/mind/giftcard", body={"check": wrong})
    check("残高を確かめる欄: 知らないコードは案内だけ", st == 200 and "確かめられませんでした" in b.decode())
    st, _, h = get(f"/mind/buy/{SLUG2}", f"mind_gc={code1}")
    check("購入の画面: ギフト券のコードの欄・覚えたコードが入っている", st == 200 and 'name="giftcard"' in h and f'value="{fmt1}"' in h)
    check("購入の画面: 覚えていなければ欄は空", 'name="giftcard"' in get(f"/mind/buy/{SLUG2}")[2] and f'value="{fmt1}"' not in get(f"/mind/buy/{SLUG2}")[2])

    # 残高だけで買う（1,000円の本）
    n_log = len(stripe_log()); n_pur = q1("SELECT COUNT(*) FROM purchases"); n_mail = len(mails())
    st, hd, _ = gc_buy(fmt1.lower(), 1, "ukeru@example.invalid")
    loc = (hget(hd, "Location") or [""])[0]
    sidg = loc.split("session_id=")[-1]
    pg = db().execute("SELECT * FROM purchases WHERE session_id=?", (sidg,)).fetchone()
    check("ギフト券だけで購入: カードの画面を開かず、そのまま購入（本の価格で記録）", st == 303 and loc.startswith(f"{ORIGIN}/mind/buy/{SLUG2}/done?session_id=cs_gift_") and len(stripe_log()) == n_log
          and pg is not None and pg["amount"] == 1000 and pg["qty"] == 1 and pg["payment_intent"] == f"giftcard:{g1['id']}" and q1("SELECT COUNT(*) FROM purchases") == n_pur + 1, f"HTTP {st} {loc[:80]}")
    check("ギフト券だけで購入: 残高が減る（3,300→2,300）", gc_left(code1) == 2300)
    st, _, h = get(loc[len(ORIGIN):])
    check("ギフト券だけで購入: 完了の画面に読むリンクとデジタル所有証明書", st == 200 and f"/mind/read/{SLUG2}?k=" in h and "デジタル所有証明書" in h, f"HTTP {st}")
    check("ギフト券だけで購入: 購入メールが1通", len(mails()) == n_mail + 1 and mails()[-1]["To"] == "ukeru@example.invalid")
    st, _, h = get(f"/mind/giftcard/{code1}")
    check("残高のページ: 使った記録が出る", "残高 2,300円" in h and "試験の別の本" in h and "1,000円" in h)

    # カードと合わせて買う（3口 3,000円・残高 2,300円 → 差額 700円）
    st, hd, _ = gc_buy(code1, 3, "awase@example.invalid")
    loc = (hget(hd, "Location") or [""])[0]
    sidm = loc.rsplit("/", 1)[-1]
    fm = stripe_log()[-1].get("form", {})
    use = db().execute("SELECT * FROM giftcard_uses WHERE session_id=?", (sidm,)).fetchone()
    check("ギフト券＋カード: 差額だけを Checkout へ（700円・1件・押さえの番号・31分で切れる）", st == 303 and sidm.startswith("cs_test_") and fm.get("line_items[0][price_data][unit_amount]") == "700"
          and fm.get("line_items[0][quantity]") == "1" and use is not None and fm.get("metadata[mind_gc_use]") == str(use["id"]) and fm.get("metadata[mind_gc_amount]") == "2300"
          and fm.get("metadata[mind_qty]") == "3" and 1700 < int(fm.get("expires_at", "0")) - time.time() < 1900
          and "ギフト券 2,300円ご利用後の差額" in fm.get("line_items[0][price_data][product_data][name]", ""), f"HTTP {st}")
    check("ギフト券＋カード: 支払いを待つあいだ残高を押さえる（残り0・held）", use["state"] == "held" and use["amount"] == 2300 and gc_left(code1) == 0)
    st, _, b = gc_buy(code1, 1, "yokodori@example.invalid")
    check("押さえているあいだは、同じコードで別の購入はできない", st == 200 and "残高はありません" in b.decode())
    check("残高のページ: 手続き中と出る", "お支払いの手続き中" in get(f"/mind/giftcard/{code1}")[2])
    stripe_paid(sidm)
    st, _, h = get(f"/mind/buy/{SLUG2}/done?session_id={sidm}")
    pm = db().execute("SELECT * FROM purchases WHERE session_id=?", (sidm,)).fetchone()
    check("ギフト券＋カード: 払うと購入になり、本の価格（3,000円・3口）で記録・押さえは used", st == 200 and pm is not None and pm["amount"] == 3000 and pm["qty"] == 3
          and q1("SELECT state FROM giftcard_uses WHERE id=?", use["id"]) == "used" and gc_left(code1) == 0, f"HTTP {st}")
    get(f"/mind/buy/{SLUG2}/done?session_id={sidm}")
    check("ギフト券＋カード: 完了の画面を開き直しても二重に引かない", q1("SELECT COUNT(*) FROM giftcard_uses WHERE card_id=? AND state='used'", g1["id"]) == 2 and q1("SELECT COUNT(*) FROM purchases WHERE session_id=?", sidm) == 1)
    st, _, b = gc_buy(code1, 1, "kara@example.invalid")
    check("残高0のコードは使えない", st == 200 and "残高はありません" in b.decode())

    # やめたとき・払ってからやめようとしたとき
    code2 = gc_make(6600)
    st, hd, _ = gc_buy(code2, 7, "yameru@example.invalid")
    sidc = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[-1]
    fm = stripe_log()[-1].get("form", {})
    cancel = fm.get("cancel_url", "")
    check("ギフト券＋カード: やめる先は押さえを戻す URL（差額 400円）", st == 303 and re.fullmatch(re.escape(ORIGIN) + r"/mind/giftcard/cancel/[a-f0-9]{40}", cancel) is not None
          and fm.get("line_items[0][price_data][unit_amount]") == "400" and gc_left(code2) == 0, cancel)
    st, hd, _ = req("GET", cancel[len(ORIGIN):])
    check("カードの画面でやめると、Checkout を閉じて残高を戻す", st == 303 and (hget(hd, "Location") or [""])[0] == f"{ORIGIN}/mind/{SLUG2}?canceled=1" and gc_left(code2) == 6600
          and q1("SELECT state FROM giftcard_uses WHERE session_id=?", sidc) == "released" and any(x["path"].endswith(sidc + "/expire") for x in stripe_log()))
    stripe_paid(sidc)
    st, hd, _ = gc_buy(code2, 7, "yameru@example.invalid")
    sidd = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[-1]
    cancel2 = stripe_log()[-1].get("form", {}).get("cancel_url", "")
    stripe_paid(sidd)
    req("GET", cancel2[len(ORIGIN):])
    check("払い終えたあとに「やめる」を開いても、残高は戻らない", q1("SELECT state FROM giftcard_uses WHERE session_id=?", sidd) == "held" and gc_left(code2) == 0)
    st, _, h = get(f"/mind/buy/{SLUG2}/done?session_id={sidd}")
    check("そのあと完了の画面で購入になる（7,000円）", st == 200 and q1("SELECT amount FROM purchases WHERE session_id=?", sidd) == 7000 and gc_left(code2) == 0)

    # 戻ってこなかった支払い・切れた Checkout を、次に使う・見るときに片づける
    code3 = gc_make(5000)
    st, hd, _ = gc_buy(code3, 7, "modoranai@example.invalid")
    side = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[-1]
    stripe_paid(side)
    get(f"/mind/giftcard/{code3}")
    check("押さえて31分たつまでは Stripe に聞かない（held のまま）", q1("SELECT state FROM giftcard_uses WHERE session_id=?", side) == "held")
    with db() as c:
        c.execute("UPDATE giftcard_uses SET created_at=datetime('now','localtime','-40 minutes') WHERE session_id=?", (side,))
    n_mail = len(mails())
    st, _, h = get(f"/mind/giftcard/{code3}")
    check("払ったのに完了の画面へ戻らなかった購入は、あとで購入になる（読む権利・メール）", q1("SELECT state FROM giftcard_uses WHERE session_id=?", side) == "used"
          and q1("SELECT amount FROM purchases WHERE session_id=?", side) == 7000 and len(mails()) == n_mail + 1 and mails()[-1]["To"] == "modoranai@example.invalid" and "残高 0円" in h)
    code4 = gc_make(5000)
    st, hd, _ = gc_buy(code4, 7, "kireta@example.invalid")
    sidf = (hget(hd, "Location") or [""])[0].rsplit("/", 1)[-1]
    with db() as c:
        c.execute("UPDATE giftcard_uses SET created_at=datetime('now','localtime','-40 minutes') WHERE session_id=?", (sidf,))
    get(f"/mind/giftcard/{code4}")
    check("時間がたっても Checkout が開いているあいだは押さえたまま", q1("SELECT state FROM giftcard_uses WHERE session_id=?", sidf) == "held" and gc_left(code4) == 0)
    req("POST", f"/_ctl/expire/{sidf}", body="", port=SP)
    st, hd, _ = gc_buy(code4, 5, "kireta@example.invalid")
    check("切れた Checkout の押さえは戻り、そのコードでまた買える（5,000円ちょうど）", q1("SELECT state FROM giftcard_uses WHERE session_id=?", sidf) == "released"
          and st == 303 and "session_id=cs_gift_" in (hget(hd, "Location") or [""])[0] and gc_left(code4) == 0)

    # カードで払える最低額（50円）・期限切れ・止めたコード
    code5 = gc_make(980)
    st, hd, _ = gc_buy(code5, 1, "saitei@example.invalid")
    fm = stripe_log()[-1].get("form", {})
    check("差額が50円より小さくなるときは、カードの分を50円にする（980円の残高で1,000円 → 950円＋50円）", st == 303 and fm.get("line_items[0][price_data][unit_amount]") == "50" and fm.get("metadata[mind_gc_amount]") == "950" and gc_left(code5) == 30)
    code6 = gc_make(3300, (datetime.date.today() - datetime.timedelta(days=1)).isoformat() + " 23:59:59")
    n_pur = q1("SELECT COUNT(*) FROM purchases")
    st, _, b = gc_buy(code6, 1, "kigen@example.invalid")
    check("期限切れのコードは使えない", st == 200 and "有効期限" in b.decode() and "過ぎています" in b.decode() and q1("SELECT COUNT(*) FROM purchases") == n_pur)
    st, hd, h = get(f"/mind/giftcard/{code6}")
    check("残高のページ: 期限切れと出る・覚えさせない", st == 200 and "過ぎたため、使えません" in h and not hget(hd, "Set-Cookie"))
    st, _, b = gc_buy("ZZZZ-ZZZZ-ZZZZ-ZZZZ", 1, "nai@example.invalid")
    check("知らないコードは使えない（購入も決済も作らない）", st == 200 and "確かめられませんでした" in b.decode() and q1("SELECT COUNT(*) FROM purchases") == n_pur)
    code7 = gc_make(3300)
    id7 = gc_row(code7)["id"]
    st, _, b = req("GET", "/mind/admin", headers={"Cookie": acook}); h = b.decode()
    csrf_gc = re.search(r'name="csrf" value="([a-f0-9]+)"', h).group(1)
    check("管理画面: ギフト券の一覧（コード・発行の合計・未使用の残高の合計・6か月の注意）", fmt1 in h and "ギフト券" in h and "発行した金額の合計" in h and "いま使える未使用の残高の合計" in h and "6か月を超えないこと" in h)
    live = sum(gc_left(r["code"]) for r in db().execute("SELECT code FROM giftcards WHERE revoked=0 AND expires_at >= datetime('now','localtime')").fetchall())
    check("管理画面: 未使用の残高の合計が合う", f"いま使える未使用の残高の合計 <b>{live:,}円</b>" in h, f"{live:,}円")
    st, _, b = req("POST", "/mind/admin", body={"csrf": csrf_gc, "do": "gc_revoke", "id": str(id7)}, headers={"Cookie": acook})
    check("管理画面: ギフト券を止められる", st == 200 and gc_row(code7)["revoked"] == 1 and "止めました" in b.decode())
    st, _, b = gc_buy(code7, 1, "tometa@example.invalid")
    check("止めたコードは使えない", st == 200 and "このギフト券は使えません" in b.decode() and q1("SELECT COUNT(*) FROM purchases") == n_pur)
    st, _, b = req("POST", "/mind/admin", body={"csrf": "x", "do": "gc_restore", "id": str(id7)}, headers={"Cookie": acook})
    check("管理画面: CSRF の合言葉が違うと変えない", gc_row(code7)["revoked"] == 1)
    st, _, h = get("/mind/help")
    check("ご利用案内: ギフト券の節と入口", "X-Direct Kurage Mind ギフト券で贈る" in h and 'href="/mind/giftcard"' in h)
    check("トップとフッター: ギフト券への入口", get("/mind/")[2].count('href="/mind/giftcard"') >= 2)
    shot("giftcard", "/mind/giftcard")
    shot("giftcard-balance", f"/mind/giftcard/{code1}")
    shot("giftcard-done", f"/mind/giftcard/done?session_id={gsid}")
    shot("buy-giftcard", f"/mind/buy/{SLUG2}", cookie_tok=("mind_gc", code1))


    # ---------------------------------------------------------------- 限定100冊（inc/edition.php・2026-12-29）
    def copies(slug):
        return [x["no"] for x in db().execute("SELECT no FROM copies WHERE book_slug=? ORDER BY no", (slug,)).fetchall()]
    def sold(slug):
        return q1("SELECT COALESCE(SUM(qty),0) FROM purchases WHERE book_slug=?", slug)
    def buy(qty, email, slug=SLUG2):
        st, hd, b = req("POST", f"/mind/buy/{slug}", body={"name": "限定 買子", "company": "", "email": email, "qty": str(qty)})
        loc = (hget(hd, "Location") or [""])[0]
        return (loc.rsplit("/", 1)[-1] if "/pay/" in loc else ""), b.decode()
    def done(sid, slug=SLUG2):
        return get(f"/mind/buy/{slug}/done?session_id={sid}")
    def late(sid):   # 押さえの時間が過ぎたことにする
        with db() as c:
            c.execute("UPDATE edition_holds SET expires_at=1 WHERE session_id=?", (sid,))
    check("限定: ここまでの購入に、本ごとに 1 からの続き番号（重なり・抜けなし）", all(copies(s) == list(range(1, sold(s) + 1)) for s in (SLUG, SLUG2)) and sold(SLUG2) > 0, f"{sold(SLUG)}冊・{sold(SLUG2)}冊")
    st, _, h = get(f"/mind/{SLUG2}")
    check("限定: 紹介ページと一覧に、売れた分を引いた残りの冊数", f'class="mlimit ed">限定100冊・残り{100 - sold(SLUG2)}冊</span>' in h
          and f"限定100冊・残り{100 - sold(SLUG)}冊" in get("/mind/")[2] and f"限定100冊・残り{100 - sold(SLUG2)}冊" in get("/mind/")[2])
    with db() as c:   # 1冊も売れていないことにする
        c.execute("UPDATE purchases SET book_slug='_shiken' WHERE book_slug=?", (SLUG2,))
    st, _, h = get(f"/mind/{SLUG2}")
    with db() as c:
        c.execute("UPDATE purchases SET book_slug=? WHERE book_slug='_shiken'", (SLUG2,))
    check("限定: 1冊も売れていない本は「限定100冊」だけ（残りを出さない）", 'class="mlimit ed">限定100冊</span>' in h and "限定100冊・残り" not in h and "残り100冊" not in h)

    # 同時に払っても番号が重ならない
    sids = [buy(1, f"douji{i}@example.invalid")[0] for i in range(6)]
    check("限定: 決済の画面は30分ほどで閉じる・押さえが残る", all(sids) and q1("SELECT COUNT(*) FROM edition_holds WHERE session_id IN (%s)" % ",".join("?" * 6), *sids) == 6
          and 1800 <= int(stripe_log()[-1]["form"]["expires_at"]) - time.time() <= 1870)
    for x in sids:
        stripe_paid(x)
    stop(procs[1]); wsrv = php_server(workers=4)
    with concurrent.futures.ThreadPoolExecutor(8) as ex:
        rs = list(ex.map(done, sids + sids))
    stop(wsrv); procs[1] = php_server()
    check("限定: 6人が同時に払っても（完了の画面を2回ずつ開いても）番号は続き・重ならない・押さえは外れる", all(x[0] == 200 for x in rs) and copies(SLUG2) == list(range(1, sold(SLUG2) + 1))
          and q1("SELECT COUNT(*) FROM edition_holds WHERE session_id IN (%s)" % ",".join("?" * 6), *sids) == 0, f"{sold(SLUG2)}冊")

    # 前からあった購入に、買った順の番号を付け直しても同じになる
    was = [tuple(x) for x in db().execute("SELECT book_slug,no,purchase_id,reader_id FROM copies ORDER BY book_slug,no").fetchall()]
    with db() as c:
        c.execute("DELETE FROM copies")
    get("/mind/")
    check("限定: この機能より前の購入にも、買った順に番号が付く", [tuple(x) for x in db().execute("SELECT book_slug,no,purchase_id,reader_id FROM copies ORDER BY book_slug,no").fetchall()] == was and len(was) > 10)

    # 残り2冊まで売る
    with db() as c:
        c.execute("DELETE FROM edition_holds")   # ここまでの試験で開いたままの決済の押さえ
    n = 98 - sold(SLUG2)
    s98, _ = buy(n, "matome@example.invalid"); stripe_paid(s98); st, _, h = done(s98)
    check("限定: まとめて買った人に冊数分の番号", st == 200 and f"No.{98 - n + 1:03d}〜No.098（限定100冊）" in h and copies(SLUG2) == list(range(1, 99)), f"HTTP {st}")
    tk = q1("SELECT cert_token FROM purchases WHERE session_id=?", s98)
    st, _, h = get(f"/mind/cert/{tk}/98")
    check("限定: 1冊だけの証明書のページ", st == 200 and f"/mind/cert/{tk}/98.png" in h and f"/mind/cert/{tk}/97.png" not in h and "No.098" in h)
    png = req("GET", f"/mind/cert/{tk}/98.png")[2]
    check("限定: 1冊だけの証明書の画像", png[:8] == b"\x89PNG\r\n\x1a\n" and struct.unpack(">II", png[16:24]) == (1200, 630) and png != req("GET", f"/mind/cert/{tk}/97.png")[2])
    check("限定: 自分の購入に無い番号の証明書は 404", req("GET", f"/mind/cert/{tk}/1")[0] == 404 and req("GET", f"/mind/cert/{tk}/1.png")[0] == 404)
    st, _, h = get(f"/mind/{SLUG2}")
    check("限定: 売れると残りの冊数が減る", "限定100冊・残り2冊" in h)
    n_log = len(stripe_log())
    sx, b = buy(3, "oosugi@example.invalid")
    check("限定: 残りより多い口数は Stripe を呼ばない", sx == "" and "残りは2冊です" in b and len(stripe_log()) == n_log)

    # 決済中の人の分を押さえる
    sa, _ = buy(2, "a-san@example.invalid")
    n_log = len([x for x in stripe_log() if x["method"] == "POST" and x["path"] == "/v1/checkout/sessions"])
    sb, b = buy(1, "b-san@example.invalid")
    check("限定: 残りを全部押さえている人がいる間は、ほかの人の決済の画面を開かない", sa != "" and sb == "" and "お支払いの手続き中" in b
          and len([x for x in stripe_log() if x["method"] == "POST" and x["path"] == "/v1/checkout/sessions"]) == n_log)
    code_l = gc_make(5000)
    st, _, b = gc_buy(code_l, 1, "b-san@example.invalid")
    check("限定: ギフト券でも同じ・残高は減らない", st == 200 and "お支払いの手続き中" in b.decode() and gc_left(code_l) == 5000, f"HTTP {st}")
    sa2, _ = buy(1, "a-san@example.invalid")
    check("限定: 同じ人がやり直すと、前の画面を閉じて新しく開ける", sa2 not in ("", sa) and q1("SELECT COUNT(*) FROM edition_holds WHERE session_id=?", sa) == 0
          and json.loads(req("GET", f"/v1/checkout/sessions/{sa}", headers={"Authorization": f"Bearer {KV_KEY}"}, port=SP)[2])["status"] == "expired")
    sb, _ = buy(1, "b-san@example.invalid")
    stripe_paid(sb); late(sb)   # b さんは払ったが、完了の画面に戻ってこなかった
    sc, b = buy(1, "c-san@example.invalid")
    check("限定: 払って戻ってこなかった人の分は、購入として記録してから数える", sb != "" and sc == "" and q1("SELECT COUNT(*) FROM purchases WHERE session_id=?", sb) == 1 and copies(SLUG2) == list(range(1, 100)))
    late(sa2); req("POST", f"/_ctl/expire/{sa2}", body="", port=SP)
    sc, _ = buy(1, "c-san@example.invalid")
    check("限定: 払わずに閉じた人の分は、ほかの人が買える", sc != "")

    # AI の口（JPYC）: 送金の前に止まる・送れる
    with open(TR / "mind" / "config.php", "a", encoding="utf-8") as fp:
        fp.write(f"define('MIND_X402_FACILITATOR', 'http://127.0.0.1:{SP}/fac');\ndefine('MIND_X402_TOKEN', 'fac-test-0123456789-0123456789');\ndefine('MIND_X402_PAY_TO', '0x{'ab' * 20}');\n")
    def x402(email, nonce, yen=1000):
        a = {"from": "0x" + "cd" * 20, "to": "0x" + "ab" * 20, "value": str(yen) + "0" * 18, "nonce": "0x" + nonce * 32, "validAfter": "0", "validBefore": "9999999999"}
        pay = base64.b64encode(json.dumps({"x402Version": 2, "payload": {"authorization": a, "signature": "0x00"}}).encode()).decode()
        st, _, b = req("POST", f"/mind/x402/{SLUG2}", body=json.dumps({"name": "機械 買男", "email": email, "qty": 1}), headers={"Content-Type": "application/json", "PAYMENT-SIGNATURE": pay})
        return st, json.loads(b)
    fac = lambda: len([x for x in stripe_log() if x["path"] == "/fac/settle"])
    st, j = x402("ai@example.invalid", "11")
    check("限定: JPYC の口も、残りが押さえられている間は送金しない", st == 409 and "お支払いの手続き中" in j["error"] and fac() == 0, f"HTTP {st} {str(j)[:120]}")
    late(sc); req("POST", f"/_ctl/expire/{sc}", body="", port=SP)
    st, j = x402("ai@example.invalid", "22")
    check("限定: JPYC で最後の1冊（No.100）", st == 200 and j.get("ok") is True and fac() == 1 and copies(SLUG2) == list(range(1, 101)) and q1("SELECT COUNT(*) FROM edition_holds WHERE book_slug=?", SLUG2) == 0, f"HTTP {st} {str(j)[:160]}")
    st, _, h = get(j["certificate_url"][len(ORIGIN):]) if j.get("certificate_url") else (0, "", "")
    check("限定: JPYC の購入にも番号の付いた証明書", st == 200 and "No.100" in h)

    # 完売
    price = q1("SELECT price_yen FROM books WHERE slug=?", SLUG2)
    st, _, h = get(f"/mind/{SLUG2}")
    check("限定: 完売したら紹介ページは完売・購入ボタンなし・SoldOut", st == 200 and "限定100冊・完売" in h and f'href="/mind/buy/{SLUG2}"' not in h and "schema.org/SoldOut" in h and "応援して購入していただくことが" not in h)
    st, _, h = get(f"/mind/buy/{SLUG2}")
    check("限定: 完売したら購入の画面にフォームを出さない", st == 200 and 'name="qty"' not in h and "すべて売り切れました" in h)
    n_log = len(stripe_log())
    sx, b = buy(1, "osoi@example.invalid")
    st, j = x402("osoi@example.invalid", "33")
    check("限定: 完売したらカードも JPYC も受けない（価格も上がらない）", sx == "" and st == 400 and len(stripe_log()) == n_log and q1("SELECT price_yen FROM books WHERE slug=?", SLUG2) == price, f"HTTP {st}")
    check("限定: 完売した本の JPYC の条件は 410", req("GET", f"/mind/x402/{SLUG2}")[0] == 410)
    rt = db().execute("SELECT r.token FROM readers r JOIN purchases p ON p.reader_id=r.id WHERE p.session_id=?", (sb,)).fetchone()[0]
    st, _, h = get(read_url(SLUG2, rt))
    check("限定: 完売しても、買った人は読める", st == 200 and "所有者 No.099" in h, f"HTTP {st}")
    shot("own-cert", f"/mind/cert/{ct1}")
    shot("own-soldout", f"/mind/{SLUG2}")
    shot("own-book", f"/mind/{SLUG}")
    shot("own-help", "/mind/help")

    # 上限なしの店（MIND_EDITION=0）は、前の応援証明書のまま
    cf = TR / "mind" / "config.php"; keep = cf.read_text(encoding="utf-8")
    cf.write_text(keep + "define('MIND_EDITION', 0);\n", encoding="utf-8")
    st, _, h = get(f"/mind/cert/{ct1}"); h2 = get(f"/mind/{SLUG2}")[2]; h3 = get("/mind/help")[2]
    check("上限なしの店: 応援証明書・限定の表示なし・買える", st == 200 and "<h1>応援証明書</h1>" in h and "応援者 No.0001" in h and "限定100冊" not in h2 + h3 and f'href="/mind/buy/{SLUG2}"' in h2 and "所有証明書" not in h2 + h3)
    cf.write_text(keep, encoding="utf-8")

    # ---------------------------------------------------------------- 管理画面の一覧と IP の印
    with db() as c:
        for i in range(5):
            c.execute("INSERT INTO views (reader_id,book_slug,version,ip,ua,viewed_at) VALUES (?,?,?,?,?,datetime('now','localtime','-1 day'))",
                      (pur_id, SLUG, "1.0", f"203.0.113.{10 + i}", "test"))
    st, _, b = req("GET", "/mind/admin", headers={"Cookie": acook}); h = b.decode()
    check("管理画面: 本と版（0.1 下書き・1.0 完全版・価格）", "下書き 0.1版" in h and "1.0版" in h and "完全版" in h and "3,000円" in h)
    row = re.search(r"<tr[^>]*><td style=\"white-space:nowrap\">" + f"No.{pur_id:05d}" + r"(?:(?!</tr>).)*</tr>", h, re.S)
    check("管理画面: 購入の行（種類・名前・会社・閲覧数・最後に読んだ日）と IP が多い印", bool(row) and "購入" in row.group(0) and NM in row.group(0) and CO in row.group(0) and "IPが多い" in row.group(0))
    row = re.search(r"<tr[^>]*><td style=\"white-space:nowrap\">" + no + r"(?:(?!</tr>).)*</tr>", h, re.S)
    check("管理画面: 招待の行は「完全版は読めない」・IP の印なし", bool(row) and "招待" in row.group(0) and "完全版は読めない" in row.group(0) and "IPが多い" not in row.group(0))
    check("管理画面: 取り消し・期限切れが見える", "取り消し" in h and "期限切れ" in h)
    check("管理画面: 購入の一覧（session_id・金額・メール送信）", sid1 in h and sid2 in h and "送った" in h)
    shot("admin", "/mind/admin", admin=True)
    shot("intro", "/mind/")
    shot("buy", f"/mind/buy/{SLUG}", cookie_tok=("mind_k_ai_kiban", inv))
    shot("read-deny-invite-1.0", read_url(SLUG, inv))
finally:
    # 起こしたプロセスを PID で止める（php -S の子の worker も一緒に止めるため、PID＝プロセスグループで送る）
    import signal
    for p in procs:
        try:
            os.killpg(p.pid, signal.SIGTERM)
        except ProcessLookupError:
            pass
    for p in procs:
        try:
            p.wait(5)
        except subprocess.TimeoutExpired:
            os.killpg(p.pid, signal.SIGKILL)
    time.sleep(0.5)
    left = subprocess.run(["ps", "-o", "pid=", "-g", ",".join(str(p.pid) for p in procs)], capture_output=True, text=True).stdout.split()
    print("止めた: " + ", ".join(str(p.pid) for p in procs) + (f"（残り {left}）" if left else "（残りなし）"))
    if (TD / "php_error.log").exists() and (TD / "php_error.log").read_text().strip():
        print("PHP のエラーログ:\n" + (TD / "php_error.log").read_text()[-3000:])

print("NG: " + ", ".join(fails) if fails else "すべて OK")
sys.exit(1 if fails else 0)
