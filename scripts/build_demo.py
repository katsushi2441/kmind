#!/usr/bin/env python3
"""Kurage Mind-Store の見本（デモ）一式を outputs/demo/kmind/ に組む。置くのは scripts/deploy_demo.sh。

  /usr/bin/python3 scripts/build_demo.py [--site https://proto.exbridge.jp]

  - mind/ の写し（config.php・data/ を除く）＋ demo/config.php（管理画面のパスワード demo のハッシュを入れる）
  - .htaccess は RewriteBase /kmind/・PHP はファイルの持ち主で動く application/x-httpd-php（DB を書くため）
  - 見本の本（demo/sample-book の 0.1・0.2。scripts/make_demo_book.py で作る）を data/ に置き、DB を data/seed.sqlite にする
  - ロゴ・マスコット・ファビコンは assets/ に
"""
import argparse, shutil, subprocess, sys
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
ap = argparse.ArgumentParser()
ap.add_argument("--site", default="https://proto.exbridge.jp")
ap.add_argument("--out", default=str(REPO / "outputs" / "demo" / "kmind"))
a = ap.parse_args()
OUT = Path(a.out)
PY = "/usr/bin/python3"
SLUG = "sample"

if OUT.exists():
    shutil.rmtree(OUT)
shutil.copytree(REPO / "mind", OUT, ignore=shutil.ignore_patterns("config.php", "config.php.example", "data"))
h = subprocess.run(["php", "-r", "echo password_hash('demo', PASSWORD_DEFAULT);"], capture_output=True, text=True, check=True).stdout.strip()
(OUT / "config.php").write_text((REPO / "demo" / "config.php").read_text(encoding="utf-8").replace("__DEMO_HASH__", h), encoding="utf-8")
ht = (REPO / "mind" / ".htaccess").read_text(encoding="utf-8")
ht = ht.replace("RewriteBase /mind/", "RewriteBase /kmind/").replace("AddHandler php-script .php", "AddHandler application/x-httpd-php .php")
ht = ht.replace("# X-Direct Kurage Mind（https://www.exdirect.net/mind/）", "# Kurage Mind-Store の見本（https://proto.exbridge.jp/kmind/）")
assert "RewriteBase /kmind/" in ht and "application/x-httpd-php" in ht
(OUT / ".htaccess").write_text(ht, encoding="utf-8")
(OUT / "assets").mkdir()
for fn in ("exbridge-logo.svg", "kurage-mascot.webp", "favicon.png"):
    shutil.copy("/home/kojima/work/kvcart/public/img/brand/" + fn, OUT / "assets" / fn)

data = OUT / "data"
for ver, label, when, extra in [("0.1", "下書き 0.1版", "2026-12-01 10:00:00", ["--title", "Kurage Mind-Store の使い方（見本の本）", "--price", "3000"]),
                                ("0.2", "下書き 0.2版", "", [])]:
    r = subprocess.run([PY, str(REPO / "scripts/put_version.py"), "--book", SLUG, "--version", ver, "--label", label, "--src", str(REPO / "demo/sample-book" / ver),
                        "--data", str(data), "--site", a.site] + (["--published-at", when] if when else []) + extra, capture_output=True, text=True)
    print(r.stdout[-400:] + r.stderr[-400:])
    if r.returncode != 0 or "登録 version: OK" not in r.stdout:
        sys.exit(f"{ver} を置けない")
import json
r = subprocess.run(["php", str(REPO / "scripts/mind_cli.php"), str(data), a.site, json.dumps({
    "action": "book", "slug": SLUG, "title": "Kurage Mind-Store の使い方（見本の本）", "price_yen": 3000, "status": "public",
    "subtitle": "電子書籍の制作を、ファンと一緒に進める",
    "author": "株式会社エクスブリッジ",
    "description": "Kurage Mind-Store の見本の本です。書いている途中の電子書籍を下書きの版から公開し、読者に応援（購入）してもらう流れを、この本そのもので試せます。"
                   "購入は見本の決済画面で、お金は動きません。購入すると、EPUB のダウンロード、AI と一緒に読む入口（MCP）、デジタル所有証明書、評価を書く欄まで、本番と同じように使えます。",
}, ensure_ascii=False)], capture_output=True, text=True)
print(r.stdout.strip())
if r.returncode != 0:
    sys.exit("本の情報を入れられない")
(data / "mind.sqlite").rename(data / "seed.sqlite")
for p in data.glob("mind.sqlite-*"):
    p.unlink()
(data / ".htaccess").write_text("# 本の中身・DB は外から読ませない\nRequire all denied\n")
n = sum(1 for p in OUT.rglob("*") if p.is_file())
print(f"組んだ: {OUT}（{n} ファイル）")
