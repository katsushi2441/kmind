#!/usr/bin/env python3
"""Mind（www.exdirect.net/mind/）の Google 検索の成績を Search Console から引く（2026-12-22）。
Search Console は2日ほど遅れるので、終わりの日は今日の2日前。

  /usr/bin/python3 scripts/mind_gsc.py [日数=28]
"""
import datetime, json, sys, urllib.parse, urllib.request
sys.path.insert(0, '/home/kojima/work/googleads')
from gsc_oauth import access_token

SITE = 'https://www.exdirect.net/'
days = int(sys.argv[1]) if len(sys.argv) > 1 else 28
end = datetime.date.today() - datetime.timedelta(days=2)
start = end - datetime.timedelta(days=days - 1)
tok = access_token()


def q(dims, limit=25):
    body = {"startDate": str(start), "endDate": str(end), "dimensions": dims, "rowLimit": limit,
            "dimensionFilterGroups": [{"filters": [{"dimension": "page", "operator": "contains", "expression": "/mind/"}]}]}
    req = urllib.request.Request("https://www.googleapis.com/webmasters/v3/sites/" + urllib.parse.quote(SITE, safe='') + "/searchAnalytics/query",
                                 data=json.dumps(body).encode(), headers={"Authorization": "Bearer " + tok, "Content-Type": "application/json"})
    return json.load(urllib.request.urlopen(req)).get("rows", [])


print(f"Mind の Google 検索 {start}〜{end}（表示・クリック・平均順位）")
print("\n■ 週ごと")
wk = {}
for r in q(["date"], 100):
    d = datetime.date.fromisoformat(r['keys'][0]); k = d - datetime.timedelta(days=d.weekday())
    w = wk.setdefault(k, [0, 0, 0.0]); w[0] += r['impressions']; w[1] += r['clicks']; w[2] += r['position'] * r['impressions']
for k, (i, c, p) in sorted(wk.items()):
    print(f"  {k}〜  表示{i:6.0f}  クリック{c:4.0f}  順位{p / i if i else 0:5.1f}")
for title, dims in (("ページ", ["page"]), ("検索の言葉", ["query"])):
    print(f"\n■ {title}（表示の多い順）")
    for r in q(dims):
        print(f"  表示{r['impressions']:5.0f} クリック{r['clicks']:3.0f} 順位{r['position']:5.1f}  {r['keys'][0].replace('https://www.exdirect.net', '')}")
