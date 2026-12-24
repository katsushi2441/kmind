#!/usr/bin/env python3
"""Mind（www.exdirect.net/mind/）に来た人を、その日のアクセスログ（simpletrack）から数える（2026-12-22）。

  /usr/bin/python3 scripts/mind_access.py [YYYY-MM-DD ...]   # 省くと今日（JST）

- ログは X-Direct と同じ heteml の web/exbridge_jp/exdirect/access-YYYY-MM.log を FTP で取り、outputs/ に置く。
- 形式: 日時 | 訪問者ハッシュ | URL | リファラ | UA |
- ボットは kurage_web/scripts/mesh_24h.py と同じ判定で外す。人は訪問者ハッシュで数える。
- 検索の言葉は Google がリファラに載せないので、ここでは出ない。言葉は Search Console（googleads/gsc_query.py・2日遅れ）で見る。
"""
import collections
import datetime
import os
import re
import subprocess
import sys
import urllib.parse

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, "/home/kojima/work/kurage_web/scripts")
NH = re.compile(r'bot|crawl|spider|GoogleOther|Slurp|facebookexternal|AIxEC|OGP Preview|python-requests|curl/|Wget|Go-http|okhttp|'
                r'libwww|Java/|HeadlessChrome|PhantomJS|Playwright|Puppeteer|exbridge-site-check', re.I)
OWN = ('exdirect.net', 'www.exdirect.net')


def env():
    e = {}
    for ln in open('/home/kojima/work/aixec/.env', encoding='utf-8'):
        m = re.match(r'([A-Z0-9_]+)=(.*)', ln.strip())
        if m:
            e[m.group(1)] = m.group(2).strip('"\'')
    return e


def fetch(month):
    os.makedirs(os.path.join(ROOT, 'outputs'), exist_ok=True)
    dst = os.path.join(ROOT, 'outputs', f'exdirect-access-{month}.log')
    e = env()
    # 認証は標準入力の curl 設定で渡す（引数に入れると、失敗したときのエラーに鍵が出る）
    cfg = f'user = "{e["FTP_USER"]}:{e["FTP_PASS"]}"\n'
    url = f"ftp://{e['FTP_HOST']}/web/exbridge_jp/exdirect/access-{month}.log"
    # ログは追記だけなので、手元の続きから取る（丸ごと取ると、取得中に書き足されて curl 18 になる・2026-12-25）。
    # それでも失敗したら続きをもう2回取り、だめなら最初から取り直す。
    for resume in (True, True, True, False):
        cmd = ['curl', '-sS', '-K', '-', url, '-o', dst] + (['-C', '-'] if resume and os.path.exists(dst) else [])
        r = subprocess.run(cmd, input=cfg, text=True)
        if r.returncode == 0:
            break
    else:
        sys.exit(f'アクセスログ access-{month}.log を取れませんでした（curl {r.returncode}）')
    return dst


def src(ref, url):
    h = urllib.parse.urlparse(ref).netloc.lower()
    q = urllib.parse.urlparse(url)
    hr = re.search(r'#ref=([^&]+)', url) or re.search(r'[?&]ref=([^&#]+)', url)
    if h in ('chatgpt.com', 'chat.openai.com', 'perplexity.ai', 'www.perplexity.ai', 'gemini.google.com', 'copilot.microsoft.com', 'claude.ai') or 'utm_source=chatgpt' in url:
        return 'AI検索'
    if h in ('t.co', 'x.com', 'twitter.com', 'mobile.twitter.com'):
        return 'X'
    if re.search(r'(^|\.)google\.', h):
        return 'Google'
    if 'yahoo' in h:
        return 'Yahoo'
    if 'bing.com' in h:
        return 'Bing'
    if h and h.endswith(OWN):
        return None   # サイト内の移動
    if h:
        return 'その他:' + h
    if hr:
        return 'ref=' + urllib.parse.unquote(hr.group(1))[:40]
    return '直接・不明'


def main():
    days = sys.argv[1:] or [datetime.date.today().isoformat()]
    if not all(re.fullmatch(r'\d{4}-\d{2}-\d{2}', d) for d in days):
        sys.exit('使い方: mind_access.py [YYYY-MM-DD ...]（省略すると今日）')
    paths = {m: fetch(m) for m in sorted({d[:7] for d in days})}
    for i, day in enumerate(days):
        if i:
            print('\n' + '=' * 40)
        report(day, paths[day[:7]])


def report(day, path):
    people, pv = set(), 0
    first = {}   # 人ごとの、その日最初の /mind/ の着地（日時, URL, 参照元）
    pages = collections.Counter()
    srcs = collections.defaultdict(set)
    for ln in open(path, encoding='utf-8', errors='ignore'):
        f = [x.strip() for x in ln.split('|')]
        if len(f) < 5 or not f[0].startswith(day):
            continue
        t, vid, url, ref, ua = f[:5]
        if '/mind' not in urllib.parse.urlparse(url).path or NH.search(ua):
            continue
        pv += 1
        people.add(vid)
        p = urllib.parse.unquote(urllib.parse.urlparse(url).path)
        pages[p] += 1
        s = src(ref, url)
        if s:
            srcs[s].add(vid)
        if vid not in first:
            first[vid] = (t, p, s or 'サイト内（X-Direct から）')
    print(f'{day} Mind（/mind/）に来た人 {len(people)}人・見たページ {pv}回（ボット除外）')
    print('\n■ どこから来たか（人数）')
    for s, v in sorted(srcs.items(), key=lambda x: -len(x[1])):
        print(f'  {len(v):3d}人  {s}')
    print('\n■ 最初に着いたページ（人数）')
    for (p, n) in collections.Counter(v[1] for v in first.values()).most_common(25):
        print(f'  {n:3d}人  {p}')
    print('\n■ よく見られたページ（回数）')
    for p, n in pages.most_common(15):
        print(f'  {n:3d}回  {p}')


if __name__ == '__main__':
    main()
