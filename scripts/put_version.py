#!/usr/bin/env python3
"""本の版を置く。kbook-ai-kiban の outputs/index.html から本文と使っている画像だけを取り出し、
data/books/<slug>/<version>/（index.html・images/）に置いて、版を登録する。

  cd /home/kojima/work/kmind
  # 手元（mind/data/）へ置いて登録。本が無ければ --title・--price で作る
  /usr/bin/python3 scripts/put_version.py --book ai-kiban --version 0.1 --label "下書き 0.1版" \
      --title "AIシステム基盤の作り方" --price 3000 --local
  # 完全版（招待の人は読めなくなる）は --final
  /usr/bin/python3 scripts/put_version.py --book ai-kiban --version 1.0 --label "1.0版" --final --local
  # 試験の写し（その data/ へ）
  /usr/bin/python3 scripts/put_version.py ... --data outputs/testroot/mind/data
  # 本番（heteml /web/exbridge_jp/exdirect/mind/data/books/<slug>/<version>/）へ。--go が無ければ置くものを並べるだけ。
  # --register を付けると、置いたあとで本番の /mind/admin/api に版（と --title があれば本）を登録する（環境変数 MIND_API_TOKEN）
  cd /home/kojima/work && set -a; . aixec/.env; set +a
  MIND_API_TOKEN=… /usr/bin/python3 kmind/scripts/put_version.py --book ai-kiban --version 0.1 --label "下書き 0.1版" --ftp --register [--go]

取り出し方は kvcart の scripts/ebook_put.py（commit 529f28f）と同じ。
  - 本文は <main>…</main> だけを取り、<head> の <style> を先頭に付ける。<main> の外（exbridge.jp のロゴのリンク・
    「原稿（確認用）」のフッター）と <head> の og:url（ログイン無しで読める下書きのページ）は入れない。
  - 画像は本文が使っている images/<名前> だけを写す（読むページが /mind/read/<slug>/img/<名前>?k=… に書き換えて出す）。
  - 本文に残ってはいけないもの（script・iframe・form・on〜= の属性・javascript:・下書きの公開ページの名前）があれば止める。
data/ は Git に入れない（本の中身は有料）。

本番（--ftp）の決まり: 新しい本は必ず 0.5版から。買われるまでは、中身を直しても 0.5版のまま置き直す
（0.5版以外は止まる。OSS 日本語キットの本と --final は別）。版を上げるのは、買った人がいる本だけ。
"""
import argparse, ftplib, hashlib, html, io, json, os, re, shutil, sys
from pathlib import Path
from _common import LOCAL_DATA, SITE, local_call, api_call

FTP_DATA = "/web/exbridge_jp/exdirect/mind/data"
FILE_RE = re.compile(r"^[A-Za-z0-9_-][A-Za-z0-9._-]{0,99}$")
SLUG_RE = re.compile(r"^[a-z0-9][a-z0-9-]{0,59}$")
VER_RE = re.compile(r"^[0-9]{1,3}(\.[0-9]{1,3}){0,3}$")

ap = argparse.ArgumentParser()
ap.add_argument("--book", required=True)
ap.add_argument("--version", required=True)
ap.add_argument("--label", required=True, help="ヘッダーと透かしに出す版の表示（例: 下書き 0.1版）")
ap.add_argument("--final", action="store_true", help="完全版（下書きでない）。招待の人は読めなくなる")
ap.add_argument("--published-at", default="", help="公開日時（空なら今）")
ap.add_argument("--title", help="本が無いときに作る・直す書名")
ap.add_argument("--price", type=int, help="本の価格（円・税込）。--title と一緒に")
ap.add_argument("--src", default="/home/kojima/work/kbook-ai-kiban/outputs", help="index.html と images/ がある場所")
g = ap.add_mutually_exclusive_group(required=True)
g.add_argument("--local", action="store_true", help="手元の mind/data/ へ")
g.add_argument("--data", help="この data/ へ（試験の写しなど）")
g.add_argument("--ftp", action="store_true", help="本番へ（--go が無ければ並べるだけ）")
ap.add_argument("--go", action="store_true", help="--ftp で本当に置く")
ap.add_argument("--register", action="store_true", help="--ftp --go のあと本番の /mind/admin/api に登録する")
ap.add_argument("--api", default=SITE + "/mind", help="--register の行き先")
ap.add_argument("--site", default=SITE, help="手元で登録するときの URL の頭")
ap.add_argument("--user-approved", action="store_true", help="買われる前でも、この本のこの版の番号で出すと利用者がはっきり決めたときだけ付ける")
ap.add_argument("--leak", action="append", default=[], help="本文に残ってはいけない文字列。kbook の .publish_dir は自動で入る")
a = ap.parse_args()

if not SLUG_RE.match(a.book):
    sys.exit("slug は英小文字・数字・ハイフンで（先頭は英数字・60字まで）")
if not VER_RE.match(a.version):
    sys.exit("版は 0.1・1.0 のような数字で")
if (a.price is None) != (a.title is None):
    sys.exit("--title と --price は一緒に（本を作る・直すとき）")
src = Path(a.src)
page = (src / "index.html").read_text(encoding="utf-8")

leaks = list(a.leak)
pd = src.parent / ".publish_dir"
if pd.exists() and pd.read_text().strip():
    leaks.append(pd.read_text().strip())

m_style = re.search(r"<style>(.*?)</style>", page, re.S)
m_main = re.search(r"<main\b[^>]*>.*?</main>", page, re.S)
if not m_main:
    sys.exit("index.html に <main> が見つからない")
main = m_main.group(0)
css = m_style.group(1) if m_style else ""

errors, notes = [], []
for pat, what in [(r"<script\b", "script"), (r"<iframe\b", "iframe"), (r"<form\b", "form"), (r"<object\b|<embed\b", "object/embed"),
                  (r"<link\b", "link 要素"), (r"<meta\b", "meta 要素"), (r"\son[a-z]+\s*=", "on〜= の属性"), (r"javascript:", "javascript:")]:
    n = len(re.findall(pat, main, re.I))
    if n:
        errors.append(f"本文に {what} が {n} 個ある")
if re.search(r"</style", css, re.I):
    errors.append("CSS に </style がある")
for lk in leaks:
    if lk in main or lk in css:
        errors.append("本文に下書きの公開ページの名前が残っている")
if re.search(r"url\(\s*['\"]?(https?:)?//", css):
    notes.append("CSS に外のサーバーの url() がある（読み込みは外へ出る）")

imgs = []
for s in re.findall(r"<img\b[^>]*?\bsrc=\"([^\"]*)\"", main, re.I):
    mm = re.fullmatch(r"images/([^/\"]+)", s)
    if not mm or not FILE_RE.match(mm.group(1)) or ".." in mm.group(1):
        errors.append(f"本文の画像のパスが images/<名前> の形でない: {s}")
        continue
    if not (src / "images" / mm.group(1)).is_file():
        errors.append(f"画像が無い: images/{mm.group(1)}")
        continue
    if mm.group(1) not in imgs:
        imgs.append(mm.group(1))
other_src = re.findall(r"\b(?:srcset|poster|data)=\"([^\"]*)\"", main, re.I)
if other_src:
    errors.append(f"img の src 以外の読み込み（srcset など）がある: {other_src[:3]}")

hrefs = re.findall(r"\bhref=\"([^\"]*)\"", main, re.I)
ids = set(re.findall(r"\bid=\"([^\"]+)\"", main))
broken = sorted({h[1:] for h in hrefs if h.startswith("#") and h[1:] not in ids})
if broken:
    notes.append(f"本の中のリンク先が見つからないもの {len(broken)} 個: {broken[:5]}")
for h in sorted({h for h in hrefs if not h.startswith("#")}):
    notes.append(f"外へのリンクがある（残す）: {h}")
for u in sorted(set(re.findall(r"https?://[A-Za-z0-9./_#?=&%-]+", html.unescape(re.sub(r"<[^>]+>", " ", main))))):
    notes.append(f"本文の文字の中の URL: {u}")

unused = sorted(p.name for p in (src / "images").glob("*") if p.is_file() and p.name not in imgs)
out_html = "<style>" + css + "</style>\n" + main + "\n"
print(f"元: {src / 'index.html'}（{len(page.encode('utf-8')):,} バイト）")
n_h1 = len(re.findall(r"<h1\b", main))
print(f"本文: {len(out_html.encode('utf-8')):,} バイト・見出し(h1) {n_h1} 個・画像 {len(imgs)} 枚")
print("入れないもの: <main> の外（<header> のロゴのリンク・<footer> の「原稿（確認用）」）と <head> 全体（og:url など）")
if unused:
    print(f"本文が使っていない画像（写さない）: {', '.join(unused)}")
for n in notes:
    print("気になる点: " + n)
if errors:
    for e in errors:
        print("止める: " + e)
    sys.exit(2)

files = {"index.html": out_html.encode("utf-8")}
for name in imgs:
    files["images/" + name] = (src / "images" / name).read_bytes()
book_payload = {"action": "book", "slug": a.book, "title": a.title, "price_yen": a.price} if a.title else None
ver_payload = {"action": "version", "book": a.book, "version": a.version, "label": a.label, "is_draft": not a.final, "published_at": a.published_at}

START_VERSION = "0.5"   # 本番の新しい本は必ずここから。買われるまで版を上げない（2026-12-24 ユーザー指示）
if a.ftp and a.go and not a.final:
    meta = Path(__file__).resolve().parent.parent / "mind/inc/books" / f"{a.book}.json"
    oss = meta.is_file() and json.loads(meta.read_text(encoding="utf-8")).get("group") == "low"   # OSS 日本語キットの本は 0.9版
    if not oss and not a.user_approved and (a.version != START_VERSION or a.label != f"下書き {START_VERSION}版"):
        res = api_call(a.api, {"action": "sold", "book": a.book})
        if not res.get("ok"):
            sys.exit(f"止める: 売れた件数を確かめられない（{res.get('error')}）")
        if res["sold"] == 0:
            sys.exit(f"止める: {a.book} はまだ買われていない。買われるまでは --version {START_VERSION} --label \"下書き {START_VERSION}版\" のまま、中身だけを置き直す")

if a.ftp:
    dest = f"{FTP_DATA}/books/{a.book}/{a.version}"
    print(f"本番の置き場所: {dest}/（{len(files)} ファイル・{sum(len(b) for b in files.values()):,} バイト）"
          f"・登録: {'する（' + a.api + '/admin/api）' if a.register else 'しない（管理画面の「版を足す」で登録）'}")
    if not a.go:
        for k, b in files.items():
            print(f"  {k} {len(b):,}")
        print("--go が無いので置いていない")
        sys.exit(0)
    md5 = lambda b: hashlib.md5(b).hexdigest()
    f = ftplib.FTP(); f.encoding = "utf-8"
    f.connect(os.environ["FTP_HOST"], 21, timeout=60); f.login(os.environ["FTP_USER"], os.environ["FTP_PASS"])
    f.voidcmd("TYPE I")
    f.cwd(FTP_DATA)   # deploy.py が作る。外から読めない場所（.htaccess で Require all denied）
    for d in ("books", f"books/{a.book}", f"books/{a.book}/{a.version}", f"books/{a.book}/{a.version}/images"):
        try:
            f.mkd(d)
        except ftplib.error_perm:
            pass
    f.cwd(dest)
    for k, b in files.items():
        f.storbinary("STOR " + k, io.BytesIO(b))
        back = bytearray(); f.retrbinary("RETR " + k, back.extend)
        print(f"置いた {k}: md5 {'一致' if md5(bytes(back)) == md5(b) else '不一致'}")
    f.quit()
    if a.register:
        for p in ([book_payload] if book_payload else []) + [ver_payload]:
            res = api_call(a.api, p)
            print(f"登録 {p['action']}: {'OK' if res.get('ok') else 'できなかった ' + str(res.get('error'))}")
            if not res.get("ok"):
                sys.exit(1)
        print(f"読んでいる人に知らせるとき: scripts/notify_version.py --book {a.book} --notes-file <変わったところ> --api {a.api}（まず文面を見て、よければ --go）")
    sys.exit(0)

data = LOCAL_DATA if a.local else Path(a.data).resolve()
dst = data / "books" / a.book / a.version
if dst.exists():
    shutil.rmtree(dst)
(dst / "images").mkdir(parents=True)
for k, b in files.items():
    (dst / k).write_bytes(b)
for d in (data, data / "books"):
    os.chmod(d, 0o700)
print(f"置いた: {dst}（{len(files)} ファイル）")
for p in ([book_payload] if book_payload else []) + [ver_payload]:
    res = local_call(data, a.site, p)
    print(f"登録 {p['action']}: {'OK' if res.get('ok') else 'できなかった ' + str(res.get('error'))}")
    if not res.get("ok"):
        sys.exit(1)
