"""site.html（X-Direct Kurage Mind のサイト全体の OGP）を 1200x630 の ../mind/ogp.png に書き出す。
  /usr/bin/python3 ogp/render.py
表紙は https://www.exdirect.net/mind/pub/<slug>/cover.jpg を covers/ に落としたもの。"""
from pathlib import Path
from playwright.sync_api import sync_playwright
d = Path(__file__).resolve().parent
out = d.parent / "mind" / "ogp.png"
with sync_playwright() as p:
    b = p.chromium.launch()
    pg = b.new_page(viewport={"width": 1200, "height": 630})
    pg.goto((d / "site.html").as_uri())
    pg.wait_for_timeout(900)
    pg.screenshot(path=str(out))
    b.close()
print(out)
