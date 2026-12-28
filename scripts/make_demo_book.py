#!/usr/bin/env python3
"""デモ（https://proto.exbridge.jp/kmind/）に置く「見本の本」を作る。2つの版（下書き 0.1版・下書き 0.2版）。

  /usr/bin/python3 scripts/make_demo_book.py   → demo/sample-book/0.1/・0.2/（index.html と images/）

有料の本（ai-kiban）の中身はデモに使わない。見本の本は、この道具で書いた文だけ。
版を2つにして、AI の「版ごとの変化（制作ノート）」で、足した章・直した節が見えるようにする。
"""
from pathlib import Path
from PIL import Image, ImageDraw, ImageFont

REPO = Path(__file__).resolve().parent.parent
OUT = REPO / "demo" / "sample-book"
BOLD = "/usr/share/fonts/opentype/noto/NotoSansCJK-Bold.ttc"
REG = "/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc"
MASCOT = Path("/home/kojima/work/kvcart/public/img/brand/kurage-mascot.webp")
TITLE = "Kurage Mind-Store の使い方"
SUB = "電子書籍の制作を、ファンと一緒に進める"

CSS = """body{margin:0;color:#1f2933;font-family:"Hiragino Sans","Noto Sans JP","Yu Gothic",sans-serif;line-height:1.95;font-size:17px}
main{max-width:760px;margin:0 auto;padding:24px 20px 80px}
.cover{text-align:center;padding:24px 0 36px;border-bottom:1px solid #e4e7eb;margin-bottom:28px}
.cover img{width:100%;max-width:420px;height:auto;border-radius:6px;box-shadow:0 8px 28px rgba(11,60,120,.18)}
.cover h1{font-size:2em;margin:18px 0 6px}.cover .sub{color:#52606d;margin:0}
section.chapter{margin:0 0 48px}section.chapter h1{font-size:1.6em;border-bottom:3px solid #0b6bcb;padding-bottom:6px}
h2{font-size:1.25em;margin:1.8em 0 .6em}figure{margin:1.4em 0;text-align:center}figure img{width:100%;height:auto;border:1px solid #e4e7eb;border-radius:8px}
figcaption{font-size:.85em;color:#52606d}table{border-collapse:collapse;width:100%}th,td{border:1px solid #d9e2ec;padding:6px 10px;text-align:left}th{background:#f5f8fc}
.note{background:#f5f8fc;border-left:4px solid #0b6bcb;padding:10px 14px;margin:1em 0}"""


def font(p, s):
    return ImageFont.truetype(p, s, index=0)


def cover(path: Path, label: str):
    W, H = 960, 1536
    im = Image.new("RGB", (W, H), "#0f2a3a")
    d = ImageDraw.Draw(im)
    for y in range(H):   # 上から下へ、紺から青緑へ
        t = y / H
        d.line([(0, y), (W, y)], fill=(int(15 + 10 * t), int(42 + 100 * t), int(58 + 90 * t)))
    d.text((80, 150), "見本の本", font=font(BOLD, 40), fill="#ffd77a")
    y = 230
    for line in ["Kurage Mind-Store", "の使い方"]:
        d.text((80, y), line, font=font(BOLD, 86), fill="white"); y += 120
    d.text((80, y + 30), SUB, font=font(REG, 38), fill="#d8eef0")
    if MASCOT.exists():
        m = Image.open(MASCOT).convert("RGBA")
        m.thumbnail((520, 600))
        im.paste(m, ((W - m.width) // 2, 760), m)
    d.text((80, H - 190), label, font=font(BOLD, 40), fill="#ffd77a")
    d.text((80, H - 120), "株式会社エクスブリッジ", font=font(REG, 34), fill="white")
    path.parent.mkdir(parents=True, exist_ok=True)
    im.save(path, quality=88)


def flow(path: Path):
    W, H = 1200, 520
    im = Image.new("RGB", (W, H), "white")
    d = ImageDraw.Draw(im)
    boxes = [("下書き 0.1版", "読者を招待して読んでもらう"), ("下書き 0.2版", "感想を受けて書き足す"), ("完全版 1.0版", "応援した人はずっと読める")]
    x = 40
    for i, (t, s) in enumerate(boxes):
        d.rounded_rectangle([x, 120, x + 330, 330], 22, fill="#eaf7f5" if i < 2 else "#fff1e0", outline="#0a9a8f" if i < 2 else "#e07a00", width=4)
        d.text((x + 30, 150), t, font=font(BOLD, 40), fill="#12202f")
        d.text((x + 30, 232), s, font=font(REG, 23), fill="#3c4a55")
        if i < 2:
            d.polygon([(x + 350, 205), (x + 395, 225), (x + 350, 245)], fill="#0a9a8f")
        x += 400
    d.text((40, 40), "版を重ねて、同じ場所で完全版へ", font=font(BOLD, 40), fill="#0f2a3a")
    d.text((40, 380), "応援（購入）のお金が、次の版を書く力になる。", font=font(REG, 28), fill="#3c4a55")
    d.text((40, 430), "版ごとの変化は、AI に聞ける制作ノートとして残る。", font=font(REG, 28), fill="#3c4a55")
    path.parent.mkdir(parents=True, exist_ok=True)
    im.save(path, quality=88)


def sec(cid, title, body):
    return f'<section class="chapter"><h1 id="{cid}">{title}</h1>{body}</section>'


def h2(cid, title, body):
    return f'<h2 id="{cid}">{title}</h2>{body}'


def book(ver: str, label: str, chapters: list[str]) -> str:
    toc = "".join(f'<li><a href="#{c.split(chr(34))[3]}">{c.split(">")[2].split("<")[0]}</a></li>' for c in chapters)
    return (f"<!doctype html><html lang=\"ja\"><head><meta charset=\"utf-8\"><title>{TITLE}</title><style>{CSS}</style></head><body><main>"
            f'<div class="cover"><img class="coverimg" src="images/cover.jpg" alt="{TITLE} 表紙"><h1>{TITLE}</h1><p class="sub">{SUB}（{label}）</p></div>'
            f'<nav class="toc" id="toc"><h2>目次</h2><ol>{toc}</ol></nav>'
            + "".join(chapters) + "</main></body></html>\n")


hajime_01 = sec("c00", "はじめに",
    "<p>この本は、Kurage Mind-Store の見本の本です。書いている途中の電子書籍を、どうやって読者に届け、応援してもらうのかを、この本そのものを使って見せます。</p>"
    "<p>いまは下書きの版です。これから版を重ねて、完全版にしていきます。</p>")
hajime_02 = sec("c00", "はじめに",
    "<p>この本は、Kurage Mind-Store の見本の本です。書いている途中の電子書籍を、どうやって読者に届け、応援してもらうのかを、この本そのものを使って見せます。</p>"
    "<p>0.1版を読んだ方の感想を受けて、0.2版では「AI と一緒に読む」と「完全版へ」の章を書き足しました。何が変わったかは、AI に「版ごとに何が変わった？」と聞くと分かります。</p>")
ch1 = sec("c01", "第1章　下書きを版にして出す",
    h2("c01-1", "書き上がる前に、読んでもらう",
       "<p>本を書き上げてから売るのではなく、書いている途中の原稿を「下書き 0.1版」として出します。読者は、作品が育っていく過程に立ち会えます。</p>")
    + h2("c01-2", "版は同じ場所で上がっていく",
       '<p>新しい版を置くと、読者は同じリンクで新しい版を読めます。古い版の内容は、AI の制作ノートで比べられます。</p>'
       '<figure><img src="images/flow.jpg" alt="下書き 0.1版から完全版 1.0版まで、同じ場所で版を重ねる流れ"><figcaption>版を重ねて、同じ場所で完全版へ</figcaption></figure>'))
ch2 = sec("c02", "第2章　読者に応援してもらう",
    h2("c02-1", "招待と購入",
       "<table><thead><tr><th>読み方</th><th>できること</th></tr></thead><tbody>"
       "<tr><td>招待（お試し）</td><td>下書きの版をサイトで読める。完全版が出ると読めなくなる</td></tr>"
       "<tr><td>購入（応援）</td><td>完全版も改訂版もずっと読める。EPUB・AI と一緒に読む・デジタル所有証明書・評価</td></tr></tbody></table>")
    + h2("c02-2", "何口でも、何回でも",
       "<p>応援は1口から、何口でも、何回でもできます。応援のたびに、いつ・どの版で・何口応援したかを記した、番号の付いた「デジタル所有証明書」が出ます。電子書籍は1冊の本につき限定100冊です。</p>"
       '<div class="note">この見本では、決済は「見本の決済画面」で、お金は動きません。</div>'))
ch3 = sec("c03", "第3章　AI と一緒に読む",
    h2("c03-1", "専用の URL を AI に足す",
       "<p>購入した方には、その方だけの AI 用の URL が出ます。ChatGPT や Claude にコネクタとして足すと、AI がこの本を探して読み、要約や解説をしてくれます。</p>")
    + h2("c03-2", "聞いてみること",
       "<ul><li>この本の全体を3行で教えて</li><li>第2章の招待と購入の違いを説明して</li><li>0.1版から 0.2版で、何が書き足された？</li></ul>"))
ch4 = sec("c04", "第4章　完全版へ",
    h2("c04-1", "応援した人のステータス",
       "<p>完全版が出たあとも、早くから応援した方のデジタル所有証明書には、どの版のときに応援したかが残ります。制作のプロセスに立ち会った証しです。</p>")
    + h2("c04-2", "電子書籍のアプリでも",
       "<p>購入した方は EPUB をダウンロードして、Kindle や iPhone の「ブック」などで読めます。奥付と各章の終わりに、お名前が入ります。</p>"))

for ver, label, chs in [("0.1", "下書き 0.1版", [hajime_01, ch1, ch2]), ("0.2", "下書き 0.2版", [hajime_02, ch1, ch2, ch3, ch4])]:
    d = OUT / ver
    (d / "images").mkdir(parents=True, exist_ok=True)
    (d / "index.html").write_text(book(ver, label, chs), encoding="utf-8")
    cover(d / "images" / "cover.jpg", label)
    flow(d / "images" / "flow.jpg")
    print("作った:", d)
