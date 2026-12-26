"""series.html（業種から探す一覧 /mind/shinjigyou の OGP）を 1200x630 の ../mind/img/series/shinjigyou.png に書き出す。
  /usr/bin/python3 ogp/render_series.py
表紙は outputs/series_covers/（本番の /mind/pub/<slug>/cover.jpg の写し）。"""
from pathlib import Path
from playwright.sync_api import sync_playwright
d = Path(__file__).resolve().parent
out = d.parent / "mind" / "img" / "series" / "shinjigyou.png"
with sync_playwright() as p:
    b = p.chromium.launch()
    pg = b.new_page(viewport={"width": 1200, "height": 630})
    pg.goto((d / "series.html").as_uri())
    pg.wait_for_timeout(1500)
    pg.screenshot(path=str(out))
    b.close()
print(out)
