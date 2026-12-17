#!/usr/bin/env python3
"""版が上がったことを、読んでいる人にメールで知らせる。

  cd /home/kojima/work && set -a; . aixec/.env; set +a
  # 1) 宛先と文面を見る（何も送らない）
  /usr/bin/python3 kmind/scripts/notify_version.py --book ai-kiban --notes-file notes.txt --api https://www.exdirect.net/mind
  # 2) 人が文面を読んで「送って」と言ったら、同じ引数に --go
  /usr/bin/python3 kmind/scripts/notify_version.py --book ai-kiban --notes-file notes.txt --api https://www.exdirect.net/mind --go
  # 別の手段でもう送った人を、送ったことにだけする（二重に送らないため）
  /usr/bin/python3 kmind/scripts/notify_version.py --book ai-kiban --mark someone@example.co.jp --api https://www.exdirect.net/mind

  --version   知らせる版（無ければ、いま読む人に出ている版。いま出ている版だけ知らせられる）
  --who       purchase（既定・購入した人）／all（下書きの版なら、招待の人にも）
  --notes-file / --notes   「変わったところ」。そのままメールに入る（箇条書きの文で）
  どこに対して動かすか: --local（手元の mind/data/・既定）／--data <場所>／--api <URL>（環境変数 MIND_API_TOKEN）

同じ本・同じ版・同じアドレスには1回だけ送る。失敗した分は、もう一度実行すると送り直す。1回の呼び出しは20通までで、残りがあれば続けて呼ぶ。
"""
import argparse, sys, time
from pathlib import Path
from _common import LOCAL_DATA, SITE, local_call, api_call

ap = argparse.ArgumentParser()
ap.add_argument("--book", required=True)
ap.add_argument("--version", default="")
ap.add_argument("--who", default="purchase", choices=["purchase", "all"])
ap.add_argument("--notes"); ap.add_argument("--notes-file")
ap.add_argument("--mark", action="append", default=[], help="別の手段で送った人のメールアドレス（記録だけ）")
ap.add_argument("--go", action="store_true", help="本当に送る")
ap.add_argument("--notes-only", action="store_true", help="メールは送らず、改訂の履歴（/mind/<book>/history）に変わったところだけ残す（--version が要る）")
g = ap.add_mutually_exclusive_group()
g.add_argument("--local", action="store_true"); g.add_argument("--data"); g.add_argument("--api")
ap.add_argument("--site", default=SITE)
a = ap.parse_args()

notes = Path(a.notes_file).read_text(encoding="utf-8") if a.notes_file else (a.notes or "")
call = (lambda p: api_call(a.api, p)) if a.api else (lambda p: local_call(Path(a.data) if a.data else LOCAL_DATA, a.site, p))
base = {"action": "notify", "book": a.book, "version": a.version, "who": a.who, "notes": notes}
line = lambda r: f"  {r['no']} {r['kind']} {r['who']} <{r['email']}>"

if a.notes_only:
    if not a.version:
        sys.exit("--notes-only には --version が要ります")
    res = call({"action": "notes", "book": a.book, "version": a.version, "notes": notes})
    if not res.get("ok"):
        sys.exit(f"できなかった: {res.get('error')}")
    print("残した: " + res["history"]); sys.exit(0)

if a.mark:
    res = call({**base, "mark": a.mark})
    if not res.get("ok"):
        sys.exit(f"できなかった: {res.get('error')}")
    print(f"{res['label']}: 送ったことにした {len(res['marked'])} 件"); [print(line(r)) for r in res["marked"]]
    sys.exit(0 if len(res["marked"]) == len(a.mark) else 1)

res = call(base)
if not res.get("ok"):
    sys.exit(f"できなかった: {res.get('error')}")
print(f"本: {res['book']}／知らせる版: {res['label']}／宛先: {'購入した人' if a.who == 'purchase' else '購入した人と招待の人'}")
print(f"もう知らせた人: {len(res['already'])} 件"); [print(line(r)) for r in res["already"]]
print(f"これから送る人: {len(res['targets'])} 件"); [print(line(r)) for r in res["targets"]]
if not res["targets"]:
    sys.exit(0)
print("-----\nSubject: " + res["subject"] + "\n\n" + res["body"] + "-----")
if not a.go:
    print("（まだ送っていません。この文面でよければ --go を付ける）")
    sys.exit(0)
bad = 0
while True:
    res = call({**base, "send": True})
    if not res.get("ok"):
        sys.exit(f"できなかった: {res.get('error')}")
    for r in res["sent"]: print("送った" + line(r))
    for r in res["failed"]: print("送れなかった" + line(r))
    bad += len(res["failed"])
    if not res["sent"] or res.get("remaining", 0) <= len(res["failed"]):
        break
    time.sleep(1)
sys.exit(1 if bad else 0)
