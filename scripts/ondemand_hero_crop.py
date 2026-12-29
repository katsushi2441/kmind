#!/usr/bin/env python3
"""On Demand の一番上の挿絵と OGP を、絵の中心が画像の中心に来るように切り出す。

元の絵（ogp/ondemand_src/hero.png・1536x1024）は左に余白があり、輪の中心が右に寄っている。
  hero.jpg: 左の余白を落として 960x800
  ogp.jpg : 1200x630 の地に、同じ切り出しを中央へ置き、左右の端を地の色へぼかす
使い方: /usr/bin/python3 scripts/ondemand_hero_crop.py
"""
from pathlib import Path
from PIL import Image, ImageDraw

ROOT = Path(__file__).resolve().parent.parent
SRC = ROOT / "ogp/ondemand_src/hero.png"
OUT = ROOT / "mind/img/ondemand"
LEFT = 307  # 元の絵で落とす左の余白（px）。輪の中心が画像の中心に来る位置


def main() -> None:
    src = Image.open(SRC).convert("RGB")
    w, h = src.size
    cut = src.crop((LEFT, 0, w, h))
    hero = cut.resize((960, 800), Image.LANCZOS)
    hero.save(OUT / "hero.jpg", quality=88, optimize=True, progressive=True)

    W, H = 1200, 630
    bg = src.getpixel((20, h // 2))
    canvas = Image.new("RGB", (W, H), bg)
    art = cut.resize((round(cut.width * H / cut.height), H), Image.LANCZOS)
    fade = 90
    mask = Image.new("L", art.size, 255)
    d = ImageDraw.Draw(mask)
    for x in range(fade):
        a = round(255 * x / fade)
        d.line([(x, 0), (x, H)], fill=a)
        d.line([(art.width - 1 - x, 0), (art.width - 1 - x, H)], fill=a)
    canvas.paste(art, ((W - art.width) // 2, 0), mask)
    canvas.save(OUT / "ogp.jpg", quality=88, optimize=True, progressive=True)
    print("hero", hero.size, "ogp", canvas.size)


if __name__ == "__main__":
    main()
