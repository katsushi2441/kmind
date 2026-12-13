#!/usr/bin/env python3
"""証明書の画像に使う日本語フォントを作る（Noto Sans CJK JP・SIL OFL 1.1）。
JIS 第1・第2水準（cp932 で表せる字）と ASCII だけに切り出して mind/inc/fonts/ に置く。
  /usr/bin/python3 scripts/make_cert_fonts.py
"""
from pathlib import Path
from fontTools.ttLib import TTCollection
from fontTools import subset

OUT = Path(__file__).resolve().parent.parent / "mind" / "inc" / "fonts"
OUT.mkdir(parents=True, exist_ok=True)
chars = set()
for cp in range(0x20, 0x10000):
    ch = chr(cp)
    try:
        ch.encode("cp932")
        chars.add(cp)
    except UnicodeEncodeError:
        pass
for weight in ("Regular", "Bold"):
    col = TTCollection(f"/usr/share/fonts/opentype/noto/NotoSansCJK-{weight}.ttc")
    font = next(f for f in col.fonts if "JP" in f["name"].getDebugName(1))
    opt = subset.Options(); opt.layout_features = ["*"]; opt.name_IDs = ["*"]; opt.notdef_outline = True
    s = subset.Subsetter(opt); s.populate(unicodes=chars); s.subset(font)
    dst = OUT / f"NotoSansJP-{weight}.otf"
    font.save(dst)
    print(dst, dst.stat().st_size)
(OUT / "OFL.txt").write_text("Noto Sans CJK JP — Copyright 2014-2021 Adobe (http://www.adobe.com/), with Reserved Font Name 'Source'.\n"
                             "This Font Software is licensed under the SIL Open Font License, Version 1.1. https://openfontlicense.org\n"
                             "ここにあるのは、JIS 第1・第2水準と ASCII だけに切り出したもの（証明書の画像用）。\n", encoding="utf-8")
