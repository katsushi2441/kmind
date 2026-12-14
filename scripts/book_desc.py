#!/usr/bin/env python3
"""本の紹介文（紹介ページの説明・1文目は共有の文）を本番の /mind/admin/api で直す。書名・価格・公開の状態は今のまま渡す。

  cd /home/kojima/work && set -a; . aixec/.env; set +a
  /usr/bin/python3 kmind/scripts/book_desc.py --book ai-kiban --title "AIシステム基盤の作り方" --price 3000 \
      --file kbook-ai-kiban/mind_description.txt [--go]
--go が無ければ、送る文を出すだけ。
"""
import argparse, sys
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parent))
from _common import SITE, api_call  # noqa: E402

ap = argparse.ArgumentParser()
ap.add_argument("--book", required=True); ap.add_argument("--title", required=True); ap.add_argument("--price", type=int, required=True)
ap.add_argument("--file", required=True); ap.add_argument("--go", action="store_true")
a = ap.parse_args()
desc = Path(a.file).read_text(encoding="utf-8").strip()
print(desc); print(f"\n（{len(desc)}字）")
if not a.go:
    sys.exit(0)
r = api_call(SITE + "/mind", {"action": "book", "slug": a.book, "title": a.title, "price_yen": a.price, "status": "public", "description": desc})
if not r.get("ok"):
    sys.exit(f"失敗: {r.get('error')}")
print("直した:", r["book"]["slug"], len(r["book"]["description"]), "字")
