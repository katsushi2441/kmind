"""press.html（Kurage 出版の紹介ページの OGP）を 1200x630 の ../mind/img/press/ogp.png に書き出す。
  /usr/bin/python3 ogp/render_press.py
丸の中のキャラは press_mascot.png（12/24 貝と本を持つクラゲ・scripts/make_mind_mascot.py の book で作った本を合成）。"""
from pathlib import Path
from playwright.sync_api import sync_playwright
d = Path(__file__).resolve().parent
out = d.parent / "mind" / "img" / "press" / "ogp.png"
with sync_playwright() as p:
    b = p.chromium.launch()
    pg = b.new_page(viewport={"width": 1200, "height": 630})
    pg.goto((d / "press.html").as_uri())
    pg.wait_for_timeout(1500)
    pg.screenshot(path=str(out))
    b.close()
print(out)
