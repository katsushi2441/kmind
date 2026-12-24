#!/usr/bin/env python3
"""本の「関連」にある Kurage App Store の商品について、商品ページに出ている名前と
「5時間以内の導入支援の対象か」を読み、mind/inc/kapp_apps.json に書く（2026-12-25）。

  /usr/bin/python3 kmind/scripts/build_kapp_apps.py          # 書き出す
  /usr/bin/python3 kmind/scripts/build_kapp_apps.py --check  # いまの JSON と違いがあれば知らせるだけ（終了コード 1）

  - 対象かどうかは、こちらで値段から計算しない。商品ページに「この商品は対象です。」が出ているかで決める
    （Kurage App Store の決まり＝税別10万円以上の購入に5時間以内の導入支援。値段が変われば商品ページの表示が変わる）。
  - 商品ページが開けない id があれば止める（本のページから切れたリンクを出さない）。
  - 関連を足した・商品の値段を変えたあとは、これを流してから deploy.py。
"""
import html, json, re, sys, urllib.request
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
OUT = REPO / "mind" / "inc" / "kapp_apps.json"
PAT = re.compile(r"https://kappstore\.exbridge\.jp/app\.php\?id=([0-9a-f]{16})")
MARK = "この商品は対象です。"

ids = set(PAT.findall((REPO / "mind" / "inc" / "lib.php").read_text(encoding="utf-8")))
for p in sorted((REPO / "mind" / "inc" / "books").glob("*.json")):
    for t, u in (json.loads(p.read_text(encoding="utf-8")).get("related") or []):
        m = PAT.fullmatch(u)
        if m:
            ids.add(m.group(1))

res, bad = {}, []
for i in sorted(ids):
    url = "https://kappstore.exbridge.jp/app.php?id=" + i
    try:
        with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": "kmind-build/1.0"}), timeout=60) as r:
            body = r.read().decode("utf-8", "replace")
    except Exception as e:
        bad.append(f"{i}: {e}")
        continue
    m = re.search(r"<h1[^>]*>(.*?)</h1>", body, re.S)
    name = html.unescape(re.sub(r"<[^>]+>", "", m.group(1))).strip() if m else ""
    if not name:
        bad.append(f"{i}: 商品名（h1）が読めない")
        continue
    res[i] = {"name": name, "support": MARK in body}
if bad:
    sys.exit("商品ページが読めない:\n" + "\n".join(bad))

new = json.dumps(res, ensure_ascii=False, indent=1, sort_keys=True) + "\n"
old = OUT.read_text(encoding="utf-8") if OUT.exists() else ""
n = sum(1 for v in res.values() if v["support"])
print(f"商品 {len(res)} 件・導入支援の対象 {n} 件")
if "--check" in sys.argv:
    if new != old:
        print("kapp_apps.json と違う（build_kapp_apps.py を流して commit・deploy）")
        sys.exit(1)
    print("kapp_apps.json は今の商品ページと同じ")
    sys.exit(0)
OUT.write_text(new, encoding="utf-8")
print("書いた:", OUT)
