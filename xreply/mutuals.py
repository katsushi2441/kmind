#!/usr/bin/env python3
"""X 返信候補（Mind の書籍ページへのリンク）の監視先を作る（2026-12-16 ユーザー指示「フォロワー５万人以上で相互フォローの人の監視からやってみたい」）。

  /usr/bin/python3 kmind/xreply/mutuals.py following   # ログイン済みの共有 Chrome でフォロー一覧を読み、相互フォローを data/following.json に
  /usr/bin/python3 kmind/xreply/mutuals.py counts      # 相互フォローの人のフォロワー数を fxtwitter（ログイン不要）で引き、data/watch.json に5万人以上だけ

- Chrome は CDP 19222 に新しいタブを1枚開いて読むだけ（投稿・フォロー・いいねはしない）。終わったらそのタブを閉じる。
- 「フォローされています」が付いている人を相互フォローとみなす。
"""
import json, os, sys, time, urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
DATA = os.path.join(HERE, "data")
ME = "xb_bittensor"
MIN_FOLLOWERS = 50000
os.makedirs(DATA, exist_ok=True)


def following():
    sys.path.insert(0, "/home/kojima/work/browser_agent")
    from note_post_cdp import CDP
    c = CDP(19222)
    seen = {}
    try:
        c.send("Page.enable")
        c.send("Page.navigate", {"url": f"https://x.com/{ME}/following"})
        time.sleep(5)
        still = 0
        for i in range(2000):
            got = json.loads(c.ev("""JSON.stringify([...document.querySelectorAll('[data-testid=UserCell]')].map(e=>{
              const h=[...e.querySelectorAll('a[href^="/"]')].map(a=>a.getAttribute('href')).filter(x=>/^\\/[A-Za-z0-9_]+$/.test(x))[0]||'';
              const t=e.innerText; return {h:h.slice(1), name:t.split('\\n')[0], fy:/フォローされています|Follows you/.test(t)};}))""") or "[]")
            before = len(seen)
            for g in got:
                if g["h"] and g["h"] not in seen:
                    seen[g["h"]] = g
            still = still + 1 if len(seen) == before else 0
            if still >= 12:
                break
            c.ev("window.scrollBy(0, window.innerHeight*0.9)")
            time.sleep(1.2)
            if i % 25 == 0:
                print(f"  {len(seen)}人", flush=True)
    finally:
        urllib.request.urlopen(f"http://127.0.0.1:19222/json/close/{c.tab_id}", timeout=10)
    rows = list(seen.values())
    json.dump(rows, open(os.path.join(DATA, "following.json"), "w"), ensure_ascii=False, indent=1)
    print("フォロー", len(rows), "うち相互", sum(1 for r in rows if r["fy"]))


def counts():
    from concurrent.futures import ThreadPoolExecutor
    rows = json.load(open(os.path.join(DATA, "following.json")))
    cache_f = os.path.join(DATA, "followers_cache.json")
    cache = json.load(open(cache_f)) if os.path.exists(cache_f) and os.path.getsize(cache_f) > 2 else {}
    todo = [r for r in rows if r["fy"] and r["h"] not in cache]

    def one(r):
        h = r["h"]
        for k in range(3):
            try:
                u = json.load(urllib.request.urlopen(urllib.request.Request(f"https://api.fxtwitter.com/{h}", headers={"User-Agent": "kmind-xreply"}), timeout=20)).get("user") or {}
                return h, {"followers": u.get("followers") or 0, "name": u.get("name") or r["name"], "desc": (u.get("description") or "")[:200]}
            except Exception:
                time.sleep(3 + k * 3)
        return h, None

    done = 0
    with ThreadPoolExecutor(4) as ex:   # fxtwitter に4本まで（1本だと3,000人で70分かかった）
        for h, v in ex.map(one, todo):
            if v:
                cache[h] = v
            done += 1
            if done % 100 == 0:
                json.dump(cache, open(cache_f, "w"), ensure_ascii=False)
                print(f"  {done}/{len(todo)}人", flush=True)
    json.dump(cache, open(cache_f, "w"), ensure_ascii=False)
    watch = sorted(({"handle": h, **v} for h, v in cache.items() if v["followers"] >= MIN_FOLLOWERS), key=lambda x: -x["followers"])
    json.dump(watch, open(os.path.join(DATA, "watch.json"), "w"), ensure_ascii=False, indent=1)
    print("相互フォロー", sum(1 for r in rows if r["fy"]), "フォロワー数を引けた", len(cache), "5万人以上", len(watch))


if __name__ == "__main__":
    {"following": following, "counts": counts}[sys.argv[1]]()
