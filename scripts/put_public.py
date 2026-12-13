#!/usr/bin/env python3
"""本の「誰でも見てよい画像」（表紙・OGP）を本番の data/books/<slug>/public/ に置く。/mind/pub/<slug>/<名前> で出る。
  set -a; . /home/kojima/work/aixec/.env; set +a
  /usr/bin/python3 scripts/put_public.py --book ai-kiban /home/kojima/work/kbook-ai-kiban/cover/ogp_mind.png:ogp.png [--go]
本文の図はここに置かない（本文の図は読む権利のある人だけ /mind/read/<slug>/img/ で見る）。
"""
import argparse, ftplib, hashlib, io, os, re, sys, urllib.request
from pathlib import Path

ROOT = "/web/exbridge_jp/exdirect/mind"
ap = argparse.ArgumentParser()
ap.add_argument("--book", required=True)
ap.add_argument("files", nargs="+", help="<手元のファイル>:<置く名前>")
ap.add_argument("--go", action="store_true")
a = ap.parse_args()
if not re.fullmatch(r"[a-z0-9][a-z0-9-]{0,59}", a.book):
    sys.exit("--book が正しくない")
pairs = []
for x in a.files:
    src, _, name = x.rpartition(":")
    if not re.fullmatch(r"[a-z0-9][a-z0-9._-]{0,80}\.(jpg|jpeg|png|webp)", name) or not Path(src).is_file():
        sys.exit(f"形が違う・ファイルが無い: {x}")
    pairs.append((Path(src).read_bytes(), name))
    print(f"置くもの: {name} {len(pairs[-1][0]):,} バイト（{src}）")
if not a.go:
    sys.exit("--go が無いので置いていない")
md5 = lambda b: hashlib.md5(b).hexdigest()
f = ftplib.FTP(); f.encoding = "utf-8"
f.connect(os.environ["FTP_HOST"], 21, timeout=60); f.login(os.environ["FTP_USER"], os.environ["FTP_PASS"]); f.voidcmd("TYPE I")
d = f"{ROOT}/data/books/{a.book}/public"
for p in (f"{ROOT}/data/books/{a.book}", d):
    try:
        f.mkd(p)
    except ftplib.error_perm:
        pass
for b, name in pairs:
    f.storbinary(f"STOR {d}/{name}", io.BytesIO(b))
    got = bytearray(); f.retrbinary(f"RETR {d}/{name}", got.extend)
    print(f"置いた {name}: md5 {'一致' if md5(bytes(got)) == md5(b) else '不一致'}")
f.quit()
for _, name in pairs:
    u = f"https://www.exdirect.net/mind/pub/{a.book}/{name}"
    try:
        with urllib.request.urlopen(urllib.request.Request(u, headers={"User-Agent": "kmind-tools"}), timeout=30) as r:
            print(f"{u}: HTTP {r.status} {r.headers.get('Content-Type')}")
    except Exception as e:
        print(f"{u}: {e}")
