"""分類のページ（/mind/category/<slug>）の見出し画像 1200x630 を mind/img/category/ に書き出す。
  /usr/bin/python3 ogp/render_category.py [slug …]   （なしなら全部と index）
文と表紙は mind/inc/categories.json の ogp。表紙は outputs/category_covers/（本番の /mind/pub/<slug>/cover.jpg の写し・無ければ取ってくる）。"""
import io, json, sys, urllib.request
from pathlib import Path
from PIL import Image
from playwright.sync_api import sync_playwright
d = Path(__file__).resolve().parent
R = d.parent
C = json.loads((R / "mind/inc/categories.json").read_text())
cov = R / "outputs/category_covers"; cov.mkdir(parents=True, exist_ok=True)
out = R / "mind/img/category"; out.mkdir(parents=True, exist_ok=True)
CSS = """*{box-sizing:border-box;margin:0}body{width:1200px;height:630px;overflow:hidden;background:#eef7f6;font-family:"Noto Sans JP","Noto Sans CJK JP",sans-serif;color:#12202f;position:relative}
.k{position:absolute;left:56px;top:40px;font-size:29px;font-weight:700;color:#0a726b}.x{position:absolute;left:54px;top:88px;width:850px;height:236px;display:flex;align-items:center}
h1{font-size:92px;line-height:1.2;font-weight:900;letter-spacing:-.02em;white-space:nowrap}h1 b{color:#0a726b}
.g{position:absolute;left:56px;top:334px;font-size:28px;font-weight:700;color:#2d4152;white-space:nowrap}
.c{position:absolute;left:56px;top:402px;display:flex;gap:16px}.c img{width:142px;height:auto;border-radius:6px;box-shadow:0 8px 22px rgba(10,50,60,.28)}.c.f{gap:22px}.c.f img{width:190px}
.m{position:absolute;right:48px;top:112px;width:200px}.l{position:absolute;right:48px;top:40px;height:40px}"""
JS = "()=>{const h=document.querySelector('h1');let s=h.innerHTML.includes('<br>')?92:150;h.style.fontSize=s+'px';while((h.scrollWidth>850||h.offsetHeight>236)&&s>40){s-=2;h.style.fontSize=s+'px'}return s}"
jobs = [(k["slug"], k["ogp"]) for k in C["categories"]] + [("index", C["index"]["ogp"])]
with sync_playwright() as p:
    b = p.chromium.launch(); pg = b.new_page(viewport={"width": 1200, "height": 630})
    for slug, o in jobs:
        if len(sys.argv) > 1 and slug not in sys.argv[1:]: continue
        im = ""
        for s in o["covers"].split():
            f = cov / f"{s}.jpg"
            if not f.is_file(): f.write_bytes(urllib.request.urlopen(urllib.request.Request(f"https://www.exdirect.net/mind/pub/{s}/cover.jpg", headers={"User-Agent": "kmind-ogp"}), timeout=30).read())
            im += f'<img src="{f.as_uri()}">'
        t = d / "_category_tmp.html"
        t.write_text(f'<!doctype html><html lang="ja"><meta charset="utf-8"><style>{CSS}</style><img class="l" src="logo.svg"><p class="k">{o["k"]}</p><div class="x"><h1>{o["t"]}</h1></div><p class="g">{o["s"]}</p><img class="m" src="mascot.webp"><div class="c{" f" if len(o["covers"].split()) < 6 else ""}">{im}</div></html>')
        pg.goto(t.as_uri()); pg.wait_for_function("[...document.images].every(i=>i.complete&&i.naturalWidth)")
        size = pg.evaluate(JS); png = pg.screenshot(); t.unlink()
        Image.open(io.BytesIO(png)).convert("RGB").quantize(256).save(out / f"{slug}.png", optimize=True)
        print(slug, f"見出し{size}px", (out / f"{slug}.png").stat().st_size // 1024, "KB")
    b.close()
