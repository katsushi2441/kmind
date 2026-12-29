#!/usr/bin/env python3
"""On Demand の一番上の挿絵を、絵の中心が画像の中心に来るように切り出す。

元の絵（ogp/ondemand_src/hero.png・1536x1024）は左に余白があり、輪の中心が右に寄っている。
  hero.jpg: 左の余白を落として 960x800
  OGP（ogp.jpg）は、この hero.jpg を使って ogp/render_ondemand.py が作る
使い方: /usr/bin/python3 scripts/ondemand_hero_crop.py
"""
from pathlib import Path
from PIL import Image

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

    print("hero", hero.size)


if __name__ == "__main__":
    main()
