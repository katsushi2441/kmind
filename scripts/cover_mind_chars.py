#!/usr/bin/env python3
"""電子書籍の表紙のクラゲを Mind のクラゲ（志の真珠の貝を持つ）に替え、bittensorman（@xb_bittensor）を小さく入れる（2026-12-17 ユーザー指示）。

考え方: bittensorman は両手に脳（Brain）を持つ絵。Mind のクラゲと並べて「Brain は AI に、Mind は人に」。
表紙の作り（<本>/cover/cover.html → render.py → cover.png）はそのままで、次の3つだけ変える。
  1. cover/kurage.png を Mind のクラゲ（797×900・元と同じ比）に置き換える
  2. cover/bittensorman.png を置く
  3. cover.html の </body> の前に、bittensorman の丸い絵と「𝕏 @xb_bittensor」を足す（印 MIND-CHARS で1回だけ）

  /usr/bin/python3 kmind/scripts/cover_mind_chars.py kbook-hoshu-ticket [--left 1130 --bottom 360 --size 250]
  あとは <本>/cover で /usr/bin/python3 render.py
"""
import argparse, re, shutil, sys
from pathlib import Path

WORK = Path(__file__).resolve().parents[2]
KURAGE = WORK / "kmind" / "outputs" / "mascot" / "kurage-mind-shell.png"
BTM = WORK / "kurage_web" / "images" / "bittensorman.png"
MARK = "<!-- MIND-CHARS -->"


def snippet(left, bottom, size):
    return f"""{MARK}
<style>
.mc-btm{{position:absolute;left:{left}px;bottom:{bottom}px;width:{size}px;text-align:center;z-index:5}}
.mc-btm .ring{{width:{size}px;height:{size}px;border-radius:50%;overflow:hidden;border:7px solid #fff;box-shadow:0 10px 26px rgba(20,50,90,.25);background:#0b1a2e}}
.mc-btm .ring img{{width:100%;height:100%;object-fit:cover;display:block}}
.mc-btm .x{{display:inline-block;margin-top:12px;padding:6px 18px;border-radius:999px;background:#0f2a44;color:#fff;font-size:{max(22, size // 9)}px;font-weight:800;white-space:nowrap}}
</style>
<div class="mc-btm"><div class="ring"><img src="bittensorman.png" alt=""></div><div class="x">𝕏 @xb_bittensor</div></div>
<!-- /MIND-CHARS -->
"""


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("book"); ap.add_argument("--left", type=int, default=1130); ap.add_argument("--bottom", type=int, default=380)
    ap.add_argument("--size", type=int, default=250); ap.add_argument("--no-btm", action="store_true")
    a = ap.parse_args()
    d = WORK / a.book / "cover"
    html = d / "cover.html"
    if not html.exists():
        sys.exit(f"{html} がありません")
    if (d / "kurage.png").exists():
        shutil.copyfile(KURAGE, d / "kurage.png")
    s = html.read_text(encoding="utf-8")
    s = re.sub(r"<!-- MIND-CHARS -->.*?<!-- /MIND-CHARS -->\n?", "", s, flags=re.S)
    if not a.no_btm:
        shutil.copyfile(BTM, d / "bittensorman.png")
        s = s.replace("</body>", snippet(a.left, a.bottom, a.size) + "</body>", 1)
    html.write_text(s, encoding="utf-8")
    print("済み", d)


if __name__ == "__main__":
    main()
