"""ondemand.html（Kurage Mind On Demand の OGP）を 1200x630 の ../mind/img/ondemand/ogp.jpg に書き出す。
  /usr/bin/python3 ogp/render_ondemand.py
右の挿絵は mind/img/ondemand/hero.jpg（scripts/ondemand_hero_crop.py で切り出したもの）。"""
from pathlib import Path
from PIL import Image
from playwright.sync_api import sync_playwright
d = Path(__file__).resolve().parent
out = d.parent / "mind" / "img" / "ondemand" / "ogp.jpg"
tmp = d.parent / "outputs" / "ondemand" / "ogp.png"
with sync_playwright() as p:
    b = p.chromium.launch()
    pg = b.new_page(viewport={"width": 1200, "height": 630})
    pg.goto((d / "ondemand.html").as_uri())
    pg.wait_for_timeout(1500)
    pg.screenshot(path=str(tmp))
    b.close()
Image.open(tmp).convert("RGB").save(out, quality=90, optimize=True, progressive=True)
print(out)
