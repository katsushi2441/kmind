#!/usr/bin/env python3
"""Mind 用のクラゲ（2026-12-17 ユーザー指示「kurageキャラの画像に、Mind 思想を象徴する絵を入れたキャラ画像にしたい」）。

考え方: 脳を持たないクラゲの、本来なら脳がある頭の中に、光るハート（Mind＝思い）が透けて見える。
マスコット本体（kurage_web/images/kurage-mascot-cutout.png・797×900）は変形させず、上に重ねるだけ。
ハートの素材は ERNIE（0.11:8010・384×384・4 steps）で作り、白地を抜いて使う。

  /usr/bin/python3 kmind/scripts/make_mind_mascot.py gen     # ハートの素材を outputs/mascot/heart_<seed>.png に作る
  /usr/bin/python3 kmind/scripts/make_mind_mascot.py compose --heart outputs/mascot/heart_7.png   # 重ねて候補を作る
"""
import argparse, base64, json, sys, urllib.request
from pathlib import Path
from PIL import Image, ImageFilter, ImageChops

ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / "outputs" / "mascot"
SRC = ROOT.parent / "kurage_web" / "images" / "kurage-mascot-cutout.png"
ERNIE = "http://192.168.0.11:8010/image/generate"
PROMPT = ("a single cute glossy 3D heart, soft pastel pink with warm inner glow, smooth rounded toy-like plastic, "
          "gentle highlight, centered, plain pure white background, minimal, kawaii 3D render, soft studio lighting")
PROMPTS = {
    "heart": PROMPT,
    # 12/17 ユーザー「思想、志に見える、貝を持っててもいい」: 開いた貝の中で光る真珠（内に秘めた志）
    "shell": ("a cute glossy 3D open scallop seashell with a single glowing pearl inside, pastel pink and cream shell, "
              "the pearl shines with soft warm light, smooth toy-like render, centered, plain pure white background, "
              "minimal, kawaii 3D render, soft studio lighting"),
    # 12/24 ユーザー「Kurage 出版の OGP に、貝を持ってる kurage キャラに出版を象徴する本を持たせて」
    "book": ("a cute glossy 3D closed hardcover book standing slightly tilted, navy blue cover with a small gold emblem, "
             "cream pages visible on the side, a red ribbon bookmark hanging out, smooth toy-like render, centered, "
             "plain pure white background, minimal, kawaii 3D render, soft studio lighting"),
}
NEG = "text, watermark, multiple hearts, face, character, dark, shadow on background, frame, border, low quality, blurry"


def gen(seeds, kind="heart"):
    OUT.mkdir(parents=True, exist_ok=True)
    for s in seeds:
        p = OUT / f"{kind}_{s}.png"
        if p.exists():
            print("あり", p); continue
        body = {"prompt": PROMPTS[kind], "negative_prompt": NEG, "width": 384, "height": 384, "num_inference_steps": 4,
                "guidance_scale": 1.0, "use_pe": False, "output_format": "png", "seed": s}
        req = urllib.request.Request(ERNIE, json.dumps(body).encode(), {"Content-Type": "application/json"})
        with urllib.request.urlopen(req, timeout=900) as f:
            d = json.loads(f.read())
        p.write_bytes(base64.b64decode(d["image_base64"]))
        print("作った", p, flush=True)


def cutout(path, tol=60):
    im = Image.open(path).convert("RGB")
    mp = Path(str(path).replace(".png", "_mask.png"))
    if mp.exists():   # u2net_mask.py で作ったマスクがあればそれを使う（明るい縁も残る）
        m = Image.open(mp).convert("L").point(lambda v: 0 if v < 70 else (255 if v > 190 else int((v - 70) * 255 / 120)))
        out = im.convert("RGBA"); out.putalpha(m.filter(ImageFilter.GaussianBlur(0.8)))
        return out.crop(out.getbbox())
    cs = [im.getpixel(p) for p in ((2, 2), (im.width - 3, 2), (2, im.height - 3), (im.width - 3, im.height - 3))]
    bg = tuple(sum(c[i] for c in cs) // 4 for i in range(3))   # 四隅の色＝地の色
    # 白地を抜く: 白からの距離でアルファを作り、外周とつながった白だけを消す
    w, h = im.size
    px = im.load()
    alpha = Image.new("L", (w, h), 255)
    a = alpha.load()
    from collections import deque
    seen = set(); q = deque([(x, y) for x in range(w) for y in (0, h - 1)] + [(x, y) for y in range(h) for x in (0, w - 1)])
    while q:
        x, y = q.popleft()
        if (x, y) in seen or not (0 <= x < w and 0 <= y < h):
            continue
        seen.add((x, y))
        r, g, b = px[x, y]
        if abs(r - bg[0]) + abs(g - bg[1]) + abs(b - bg[2]) > tol:
            continue
        a[x, y] = 0
        q.extend([(x + 1, y), (x - 1, y), (x, y + 1), (x, y - 1)])
    alpha = alpha.filter(ImageFilter.MinFilter(3)).filter(ImageFilter.GaussianBlur(1.2))
    out = im.convert("RGBA"); out.putalpha(alpha)
    return out.crop(out.getbbox())


def compose(heart_path, name, cx=0.5, cy=0.215, size=0.25, opacity=0.82):
    base = Image.open(SRC).convert("RGBA")
    W, H = base.size
    heart = cutout(heart_path)
    hw = int(W * size); hh = int(heart.height * hw / heart.width)   # 縦横比はそのまま
    heart = heart.resize((hw, hh), Image.LANCZOS)
    x0, y0 = int(W * cx - hw / 2), int(H * cy - hh / 2)
    # 透けて見えるように: やわらかい光（ハートの形をぼかした桃色）→ ハート本体を少し透かして重ねる
    # 光: 桃色一色の板に、ぼかしたハートの形をアルファとして与える（透明の黒を混ぜてぼかすと濁るため）
    pad = int(hw * 0.45)
    mask = Image.new("L", base.size, 0)
    mask.paste(heart.getchannel("A"), (x0, y0))
    mask = mask.filter(ImageFilter.MaxFilter(9)).filter(ImageFilter.GaussianBlur(hw * 0.14)).point(lambda v: min(255, int(v * 1.1)))
    glow = Image.new("RGBA", base.size, (255, 196, 214, 0)); glow.putalpha(mask)
    h2 = heart.copy(); h2.putalpha(heart.getchannel("A").point(lambda v: int(v * opacity)))
    layer = Image.new("RGBA", base.size, (0, 0, 0, 0)); layer.paste(h2, (x0, y0), h2)
    # 体の外にははみ出さない（マスコットのアルファで切る）
    m = base.getchannel("A")
    for L in (glow, layer):
        L.putalpha(ImageChops.multiply(L.getchannel("A"), m))
    out = Image.alpha_composite(Image.alpha_composite(base, glow), layer)
    out.save(OUT / f"{name}.png")
    small = out.resize((265, 300), Image.LANCZOS)   # 元と同じ 797:900 の比
    small.save(OUT / f"{name}-300.webp", quality=90, method=6)
    print("候補", OUT / f"{name}.png", out.size, small.size)


def hold(item_path, name, cx=0.5, cy=0.80, size=0.36, base_path=None):
    """触手で前に持たせる（貝など）。体で切らず、不透明で重ねる。影は体の上だけ"""
    base = Image.open(base_path or SRC).convert("RGBA")
    W, H = base.size
    it = cutout(item_path)
    iw = int(W * size); ih = int(it.height * iw / it.width)
    it = it.resize((iw, ih), Image.LANCZOS)
    x0, y0 = int(W * cx - iw / 2), int(H * cy - ih / 2)
    sh = Image.new("RGBA", base.size, (40, 70, 110, 0))
    m = Image.new("L", base.size, 0); m.paste(it.getchannel("A"), (x0 + 6, y0 + 10))
    sh.putalpha(ImageChops.multiply(m.filter(ImageFilter.GaussianBlur(10)).point(lambda v: int(v * 0.25)), base.getchannel("A")))
    layer = Image.new("RGBA", base.size, (0, 0, 0, 0)); layer.paste(it, (x0, y0), it)
    out = Image.alpha_composite(Image.alpha_composite(base, sh), layer)
    out.save(OUT / f"{name}.png")
    out.resize((265, 300), Image.LANCZOS).save(OUT / f"{name}-300.webp", quality=90, method=6)
    print("候補", OUT / f"{name}.png")


if __name__ == "__main__":
    ap = argparse.ArgumentParser(); ap.add_argument("cmd"); ap.add_argument("--seeds", default="7,21,42"); ap.add_argument("--heart"); ap.add_argument("--kind", default="heart"); ap.add_argument("--base")
    ap.add_argument("--name", default="kurage-mind"); ap.add_argument("--cy", type=float, default=0.215); ap.add_argument("--size", type=float, default=0.25)
    a = ap.parse_args()
    if a.cmd == "gen":
        gen([int(s) for s in a.seeds.split(",")], a.kind)
    elif a.cmd == "hold":
        hold(a.heart, a.name, cy=a.cy, size=a.size, base_path=a.base)
    else:
        compose(a.heart, a.name, cy=a.cy, size=a.size)
