#!/usr/bin/env python3
"""分類（mind/inc/categories.json）の点検。inc/books/ にある本で、どの分類にも新規事業シリーズ（series.json）にも無いもの・
つづりの違う slug・見出し画像の無い分類があれば、並べて 1 で終わる（deploy.py が呼ぶ）。
  /usr/bin/python3 scripts/category_check.py
新しい本を出すときは、合う分類の groups の items に slug を足す（2つ以上に入れてよい）。"""
import json, sys
from pathlib import Path
M = Path(__file__).resolve().parent.parent / "mind"
c = json.loads((M / "inc/categories.json").read_text())
s = {x["slug"] for g in json.loads((M / "inc/series.json").read_text())["groups"] for x in g["items"]}
books = {p.stem for p in (M / "inc/books").glob("*.json")}
used, ng = set(), []
for k in c["categories"]:
    it = [x for g in k["groups"] for x in g["items"]]
    used |= set(it)
    ng += [f"{k['slug']}: {x} が2回ある" for x in sorted({x for x in it if it.count(x) > 1})]
    if not (M / f"img/category/{k['slug']}.png").is_file(): ng.append(f"{k['slug']}: 見出し画像が無い（ogp/render_category.py）")
ng += [f"{x}: どの分類にも入っていない" for x in sorted(books - used - s)]
ng += [f"{x}: 本が見つからない（つづり）" for x in sorted(used - books - {"ai-kiban", "sculta"})]
print("\n".join(ng) if ng else f"分類: {len(c['categories'])}個・本の入れ忘れなし")
sys.exit(1 if ng else 0)
