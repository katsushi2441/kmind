#!/usr/bin/env python3
"""招待（無料・下書きの版だけ読める）を作って、一人ずつの URL を出す。**メールは送らない**（送るのは人が確かめてから別にやる）。

  cd /home/kojima/work/kmind
  # 1人
  /usr/bin/python3 scripts/invite.py --book ai-kiban --name "山田 太郎" --company "山田商事株式会社" --email yamada@example.com [--days 30]
  # CSV（列: name,company,email[,note]。1行目は見出し）
  /usr/bin/python3 scripts/invite.py --book ai-kiban --csv invites.csv [--days 30] [--out outputs/invites.csv]

  どこに作るか（どれか1つ。既定は --local）
    --local          手元の mind/data/
    --data <場所>    その data/（試験の写しなど）
    --api <URL>      本番 https://www.exdirect.net/mind の管理の入口へ（環境変数 MIND_API_TOKEN が要る）

出すもの: 番号・お名前・会社名・メール・期限・URL（標準出力に CSV。--out でファイルにも）。
"""
import argparse, csv, io, sys
from pathlib import Path
from _common import LOCAL_DATA, SITE, local_call, api_call

ap = argparse.ArgumentParser()
ap.add_argument("--book", required=True)
ap.add_argument("--name"); ap.add_argument("--company", default=""); ap.add_argument("--email", default=""); ap.add_argument("--note", default="")
ap.add_argument("--csv", help="name,company,email[,note] の CSV（UTF-8）")
ap.add_argument("--days", type=int, help="期限（日数）。無ければ期限なし")
g = ap.add_mutually_exclusive_group()
g.add_argument("--local", action="store_true")
g.add_argument("--data")
g.add_argument("--api")
ap.add_argument("--site", default=SITE, help="手元で作るときの URL の頭（既定 https://www.exdirect.net）")
ap.add_argument("--out", help="結果の CSV を書く場所")
a = ap.parse_args()

people = []
if a.csv:
    with open(a.csv, encoding="utf-8-sig", newline="") as f:
        for row in csv.DictReader(f):
            row = {k.strip().lower(): (v or "").strip() for k, v in row.items() if k}
            if row.get("name"):
                people.append({"name": row["name"], "company": row.get("company", ""), "email": row.get("email", ""), "note": row.get("note", "")})
elif a.name:
    people.append({"name": a.name, "company": a.company, "email": a.email, "note": a.note})
if not people:
    sys.exit("--name か --csv で、招待する人を渡してください")

buf = io.StringIO()
w = csv.writer(buf)
w.writerow(["no", "name", "company", "email", "expires_at", "url"])
bad = 0
for p in people:
    payload = {"action": "invite", "book": a.book, "days": a.days, **p}
    res = api_call(a.api, payload) if a.api else local_call(Path(a.data) if a.data else LOCAL_DATA, a.site, payload)
    if not res.get("ok"):
        bad += 1
        print(f"作れなかった: {p['name']}（{res.get('error')}）", file=sys.stderr)
        continue
    w.writerow([res["no"], p["name"], p["company"], p["email"], res.get("expires_at") or "", res["url"]])
sys.stdout.write(buf.getvalue())
if a.out:
    Path(a.out).parent.mkdir(parents=True, exist_ok=True)
    Path(a.out).write_text(buf.getvalue(), encoding="utf-8")
print(f"招待 {len(people) - bad} 件を作りました（メールは送っていません）", file=sys.stderr)
sys.exit(1 if bad else 0)
