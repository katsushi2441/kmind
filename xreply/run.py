#!/usr/bin/env python3
"""Mind の書籍ページへのリンクを付けた X 返信候補（2026-12-16 ユーザー指示）。

  /usr/bin/python3 kmind/xreply/run.py [--within 30] [--no-deploy] [--no-mail] [--dry]

1. 見張る人 = data/watch.json（mutuals.py で作る。相互フォロー・フォロワー5万人以上）
1b. 本の話題の言葉 = keywords.json（2026-12-18 ユーザー指示「書籍に関連するニュースやインフルエンサーの投稿にも返信案を」）。
   言葉で Yahoo!リアルタイム検索を引き、見張りの一覧に無い人でもフォロワー min_followers 人以上（fxtwitter で引いて data/followers_cache.json に覚える）なら拾う
2. その人たちの投稿を Yahoo!リアルタイム検索（ID:<handle>・ログイン不要）で読み、投稿から within 分以内のものだけ残す
   （X 返信候補 giin-x-reply-candidates と同じ「直近30分・公開の時点で30分を過ぎたものは出さない」）。返信（inReplyTo あり）は除く
3. Mind の本の一覧（/mind/llms.txt）と照らし、合う本がある投稿だけを、claude -p の1回の呼び出しで判定し、返信文2案を作る
4. 文の検査（X の数え方で URL 込み280以内・「無料」や売り込みの言葉なし・URL を書かない）。URL はこちらで最後に付ける
   https://www.exdirect.net/mind/<slug>#ref=x-<handle>-<月日>（計測は #ref=）
5. proto.exbridge.jp/xreply-<token>/mind.html に置き（X 返信候補と同じ token・noindex）、候補があればメールで知らせる。投稿は人がする
   知らせる先は aixec/.env の KMIND_XREPLY_MAIL_TO（Gmail のアプリパスワード GMAIL_APP_PASSWORD と同じアカウント）。無ければ送らない
"""
import argparse, datetime, html, io, json, os, re, subprocess, sys, time, urllib.parse, urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
DATA = os.path.join(HERE, "data")
OUT = os.path.join(HERE, "outputs")
ENV = "/home/kojima/work/aixec/.env"
TOKEN_F = "/home/kojima/work/xb4g/giin/outputs/x_reply_pick/.token"
UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0 Safari/537.36"
JST = datetime.timezone(datetime.timedelta(hours=9))
# 本の話題に関わりそうな語（本の題名の英字の語＝OSS・製品の名前、に足す）。ここに当たらない投稿は判定しない
TOPIC = (r"AI|ＡＩ|人工知能|生成|LLM|GPT|Claude|Gemini|エージェント|MCP|自動化|業務|システム|DX|デジタル|OSS|オープンソース|"
         r"メール|受注|発注|注文|FAX|通販|EC|ネットショップ|マーケティング|広告|集客|SEO|ステーブルコイン|決済|JPYC|暗号資産|"
         r"電子書籍|本を書|出版|執筆|経費|会計|請求書|在庫|CRM|顧客管理|問い合わせ|ヘルプデスク|ノーコード|ローコード|プログラミング|エンジニア|"
         # 2026-12-17 新しい本（保守2冊・QRコード・分析台帳・OSS入門書）の話題も拾う
         r"保守|ベンダー|ロックイン|丸投げ|基幹|QR|ＱＲ|点検|現場|分析|ナレッジ|社内文書|就業規則|規程|パスワード|リモート|ホワイトボード|"
         r"メルマガ|メール配信|申請|承認|ワークフロー|DICOM|医療画像|デザイン|共同編集|Word|Excel|オンプレ|自社サーバー|経営者|"
         # 2026-12-22 サカナクション 山口一郎さんの見張り（本 sakanaction-ai・kpop-ai）
         r"音楽|作曲|楽曲|ミュージシャン|アーティスト|配信|サカナクション")
# 本の当事者の X アカウント → その本と紹介ブログ（2026-12-26 利用者「本人のポストへのリプはブログのURLにして」）
SUBJECTS = {k.lower(): v for k, v in json.load(open(os.path.join(HERE, "book_subjects.json"), encoding="utf-8")).items() if not k.startswith("_")}



def consented():
    """ご本人の了承をいただいた本（kmind/mind/inc/books/<slug>.json の subject.consent=true）の、本人のアカウント → 本の slug。
    本人の投稿は、話題の言葉（TOPIC）に当たらなくても判定に回す（2026-12-26 ユーザー指示。浜田さんの投稿は28件中23件が入口の言葉で落ちていた）"""
    out = {}
    for h, v in SUBJECTS.items():
        try:
            m = json.load(open(os.path.join(HERE, "..", "mind", "inc", "books", v["slug"] + ".json"), encoding="utf-8"))
        except Exception:  # noqa: BLE001
            continue
        if (m.get("subject") or {}).get("consent") is True:
            out[h] = v["slug"]
    return out


def subject_books(handle):
    """その人の本の一覧 [{slug, blog}]。1冊目が既定。2冊目からは "more" に書く（2027-01-01 浜田さんの本が4冊になった）"""
    s = SUBJECTS.get(handle.lower())
    if not s:
        return []
    return [{"slug": s["slug"], "blog": s["blog"]}] + [x for x in s.get("more", []) if x.get("slug") and x.get("blog")]


def reply_url(slug, handle, now):
    """返信に貼る URL。本人のポストへの返信で、その人の本なら紹介ブログ、ほかは本のページ（計測は #ref=）"""
    ref = f"#ref=x-{handle}-{now.strftime('%m%d')}"
    for s in subject_books(handle):
        if s["slug"] == slug:
            return s["blog"] + ref
    return f"https://www.exdirect.net/mind/{slug}" + ref


NG = r"無料|タダ|今すぐ|お得|限定|ぜひ購入|買って|http|www\.|フォロー|なのですね|受け止め|よく分かります|注目して"


def envget(key):
    for ln in open(ENV, encoding="utf-8"):
        if ln.startswith(key + "="):
            return ln.split("=", 1)[1].strip().strip("\"'")
    return ""


def xlen(t):
    return sum(1 if ord(c) < 0x1100 else 2 for c in t)


def yahoo(handle=None, query=None):
    u = "https://search.yahoo.co.jp/realtime/search?" + urllib.parse.urlencode({"p": query or ("ID:" + handle), "ei": "UTF-8"})
    h = urllib.request.urlopen(urllib.request.Request(u, headers={"User-Agent": UA}), timeout=40).read().decode("utf-8", "replace")
    m = re.search(r'<script[^>]*id="__NEXT_DATA__"[^>]*>(.*?)</script>', h, re.S)
    if not m:
        return []
    d = json.loads(m.group(1))
    return ((((d.get("props") or {}).get("pageProps") or {}).get("pageData") or {}).get("timeline") or {}).get("entry") or []


def books():
    t = urllib.request.urlopen(urllib.request.Request("https://www.exdirect.net/mind/llms.txt", headers={"User-Agent": UA}), timeout=30).read().decode()
    out = []
    for ln in t.splitlines():
        m = re.match(r"- \[(.+?)\]\(https://www\.exdirect\.net/mind/([a-z0-9-]+)\)(.*)$", ln)
        if m and m.group(2) != "help":
            rest = re.sub(r"（税込[^）]*）", "", m.group(3)).strip("：: ")
            out.append({"slug": m.group(2), "title": m.group(1), "about": rest[:500]})
    return out


def collect(watch, within):
    now = time.time()
    shown_f = os.path.join(DATA, "shown.json")
    shown = set(json.load(open(shown_f))) if os.path.exists(shown_f) else set()
    posts = []
    for w in watch:
        try:
            es = yahoo(w["handle"])
        except Exception as e:  # noqa: BLE001
            print("読めない", w["handle"], type(e).__name__, flush=True)
            es = []
        for e in es:
            if (e.get("screenName") or "").lower() != w["handle"].lower():
                continue
            age = (now - (e.get("createdAt") or 0)) / 60
            if age > within or e.get("inReplyTo") or e["id"] in shown:
                continue
            posts.append({"id": e["id"], "handle": e["screenName"], "name": e.get("name") or w.get("name"), "followers": w.get("followers", 0),
                          "text": e.get("displayText") or "", "created": e.get("createdAt"), "likes": e.get("likesCount", 0),
                          "url": f"https://x.com/{e['screenName']}/status/{e['id']}"})
        time.sleep(0.8)
    return posts


def load_keywords():
    f = os.path.join(HERE, "keywords.json")
    return json.load(open(f)) if os.path.exists(f) else {"min_followers": 10000, "books": {}}


KW_AUTO = os.path.join(HERE, "keywords_auto.json")


def claude_json(prompt):
    for _ in range(2):
        try:
            r = subprocess.run(["claude", "-p", "--model", "sonnet", "--tools", "", "--no-session-persistence", "--output-format", "text"],
                               input=prompt, capture_output=True, text=True, timeout=600, cwd="/tmp")
        except subprocess.TimeoutExpired:
            continue
        t = r.stdout.strip()
        try:
            return json.loads(t[t.index("{"):t.rindex("}") + 1])
        except Exception:  # noqa: BLE001
            print("JSON にならない", t[:200], r.stderr[-200:], flush=True)
    return {}


def ensure_keywords(kw, cat):
    """全部の本に話題の言葉を持たせる（2026-12-21 ユーザー指示「私的訓練ばっかり」。言葉が手で足した7冊にしか無かった）。
    keywords.json（手で書いた言葉）に無い本は、題名と紹介から claude -p で言葉を作り keywords_auto.json に覚える。
    本が増えたら次の回に自動で足されるので、手で足す作業は要らない。手で直したいときは keywords.json に書けばそちらが勝つ"""
    auto = json.load(open(KW_AUTO)) if os.path.exists(KW_AUTO) else {}
    hand = kw.get("books") or {}
    miss = [b for b in cat if b["slug"] not in hand and b["slug"] not in auto]
    for i in range(0, len(miss), 25):
        part = miss[i:i + 25]
        d = claude_json(
            "下は当社の電子書籍の一覧です。本ごとに、その本の話題を X（旧Twitter）で投稿する人が実際に書く検索語を3つ作ってください。\n"
            "- ニュース・インフルエンサー・経営者の投稿が引っかかる語。固有名詞（人名・事件名・制度名・法律名・製品名・OSS名・会社名）を優先する\n"
            "- 固有名詞が無い本は、2語を半角の空白でつないだ語（例: 「電子カルテ 開業医」「受注 FAX」）にする。空白でつなぐと両方を含む投稿だけが出る\n"
            "- 「AI」「DX」「業務」「システム」「マーケティング」のような広すぎる1語だけの語は作らない\n"
            "- 当社の製品名（Kurage ◯◯・X-Direct）と本の題名そのままは入れない（誰も投稿しない）\n"
            "出力は JSON だけ: {\"books\":{\"slug\":[\"語1\",\"語2\",\"語3\"]}}\n\n" +
            "\n".join(f"- {b['slug']}: 『{b['title']}』{b['about']}" for b in part)).get("books") or {}
        for b in part:
            ws = [w.strip() for w in (d.get(b["slug"]) or []) if isinstance(w, str) and 2 <= len(w.strip()) <= 24][:3]
            if ws:
                auto[b["slug"]] = ws
        json.dump(auto, open(KW_AUTO, "w"), ensure_ascii=False, indent=1)
    live = {b["slug"] for b in cat}
    kw["books"] = {s: (hand.get(s) or auto.get(s) or []) for s in sorted(live | set(hand)) if (hand.get(s) or auto.get(s))}
    return kw


def followers(handles, max_new=30):
    """フォロワー数（data/followers_cache.json に覚える。mutuals.py と同じ fxtwitter・ログイン不要）。1回に新しく引くのは max_new 人まで"""
    cache_f = os.path.join(DATA, "followers_cache.json")
    cache = json.load(open(cache_f)) if os.path.exists(cache_f) and os.path.getsize(cache_f) > 2 else {}
    new = 0
    for h in handles:
        if h in cache or new >= max_new:
            continue
        new += 1
        try:
            u = json.load(urllib.request.urlopen(urllib.request.Request(f"https://api.fxtwitter.com/{h}", headers={"User-Agent": "kmind-xreply"}), timeout=20)).get("user") or {}
            cache[h] = {"followers": u.get("followers") or 0, "name": u.get("name") or h, "desc": (u.get("description") or "")[:200]}
        except Exception:  # noqa: BLE001  （404 のこともある。次の回にまた引く）
            pass
        time.sleep(0.5)
    if new:
        json.dump(cache, open(cache_f, "w"), ensure_ascii=False)
    return cache


def collect_keywords(kw, within, have):
    """本の話題の言葉で探す（見張りの一覧に無いニュース・インフルエンサーの投稿）。have=もう拾った投稿の id"""
    now = time.time()
    shown_f = os.path.join(DATA, "shown.json")
    shown = set(json.load(open(shown_f))) if os.path.exists(shown_f) else set()
    hits = {}
    for slug, words in (kw.get("books") or {}).items():
        for w in words:
            try:
                es = yahoo(query=w)
            except Exception as e:  # noqa: BLE001
                print("読めない", w, type(e).__name__, flush=True)
                es = []
            for e in es:
                age = (now - (e.get("createdAt") or 0)) / 60
                if age > within or e.get("inReplyTo") or e["id"] in shown or e["id"] in have or not e.get("screenName"):
                    continue
                if (e.get("displayText") or "").lstrip().startswith("@"):   # 返信（inReplyTo が無いこともある）
                    continue
                if not all(x.lower() in (e.get("displayText") or "").lower() for x in w.split()):   # 名前や ID にだけ当たったものは外す
                    continue
                hits.setdefault(e["id"], (e, slug, w))
            time.sleep(0.4)
    # いいねの多い投稿の人から先にフォロワー数を引く（言葉が全部の本に広がり、初めて見る人が増えたため）
    order = sorted(hits.values(), key=lambda v: -(v[0].get("likesCount") or 0))
    fc = followers(list(dict.fromkeys(e["screenName"] for e, _, _ in order)), max_new=60)
    posts = []
    for e, slug, w in hits.values():
        u = fc.get(e["screenName"]) or {}
        if (u.get("followers") or 0) < kw.get("min_followers", 10000) and (e.get("likesCount") or 0) < kw.get("min_likes", 30):
            continue   # フォロワーが少なくても、いいねが集まっている投稿（話題になっている）は拾う
        posts.append({"id": e["id"], "handle": e["screenName"], "name": e.get("name") or u.get("name"), "followers": u.get("followers") or 0,
                      "text": (e.get("displayText") or "").replace("\tSTART\t", "").replace("\tEND\t", ""), "created": e.get("createdAt"),
                      "likes": e.get("likesCount", 0), "url": f"https://x.com/{e['screenName']}/status/{e['id']}", "src": f"言葉「{w}」", "hint": slug})
    return posts


VISION = "mind-vision"
AI_USE_DEFAULT = "買った本を Claude などの AI に読ませると、内容を聞いたり、出どころを一緒に確かめたりできます。"


def mind_block(ai_use, slug, handle, now):
    """どの返信にも必ず付ける Mind の説明とビジョンの本のリンク（2026-12-22 利用者「必ず、今回のmindの説明、リンクをつけたい」）。
    文は 2026-12-22 の山下健一さんあての返信案で利用者と決めたもの。消さずに足す"""
    ai_use = (ai_use or "").strip()
    if not ai_use.startswith("買った本を") or re.search(NG, ai_use) or len(ai_use) > 120:
        ai_use = AI_USE_DEFAULT
    L = ["この本は、私が経営者として書き、X-Direct Kurage Mind で出しています。",
         "Mind は、知識ならAIに聞けば済む時代に、経営者が自分の考えや判断、思いを本にして、下書きの段階からファンに応援してもらう場所です。",
         "Mind の本は MCP に対応していて、AI が読めます。" + ai_use]
    if slug != VISION:
        L += ["どこを目指しているかは『X-Direct Kurage Mindのビジョン』に書きました。",
              f"https://www.exdirect.net/mind/{VISION}#ref=x-{handle}-{now.strftime('%m%d')}-vision"]
    return "\n".join(L)


def judge_and_draft(posts, cat, chosen=False):
    """chosen=True: 利用者が「この投稿に返信したい」と選んだ投稿（--url）。none にせず、いちばん合う本を必ず選ぶ"""
    pick = ("各投稿は、利用者が返信したいと選んだものです。slug を none にせず、一覧からいちばん合う本を必ず1冊選び、返信文を2案書いてください。"
            "投稿者本人を取り上げた本・投稿者の国会質疑をまとめた本があれば、話題が少しずれてもそれを選び、投稿の話題から本へつなぐ1文を入れてください。"
            "投稿に「利用者が指定した本」があれば、必ずその本にしてください。"
            "投稿に「利用者の考え」があれば、それを小嶋自身の考えとして、相手の投稿を受け止める最初の文のすぐ後に自分の言葉で必ず書いてください（2026-12-25 利用者「私もそうだと」）。\n") if chosen else (
        "各投稿について、投稿の話題に**直接**関わる本が一覧にあるときだけ、その本を選び、返信文を2案書いてください。"
        "話題がずれる・こじつけになる・雑談や私生活・お祝い・政党や人を攻撃し合う投稿は、本を選ばず slug を \"none\" にしてください。迷ったら none。\n"
        "投稿に「投稿者本人の本」があれば、投稿者はその本で取り上げたご本人です。政策・国会・仕事・専門の考えを述べた投稿なら、その本を選び、"
        "投稿の話題から本へつなぐ1文を入れてください（話題がほかの本にもっと合えば、そちらでよい）。"
        "食事・運動・旅行などの日常、番組や集会の告知だけの投稿、ほかの政党や人を攻撃する投稿は、本人の本があっても none。\n")
    prompt = (
        "あなたは株式会社エクスブリッジの小嶋篤として、X の投稿に返信する文を考えます。\n"
        "下の「本の一覧」は、当社が X-Direct Kurage Mind で出している電子書籍です（AI が読める本・下書きの版から応援して購入できる）。\n"
        + pick +
        "時事・制度の本（カブアンド・年収の壁・内密出産・陸自の事件・障害者グループホーム・国会など）は、その話題のニュースや解説の投稿にも合います。"
        "そのときは賛否や評価を言わず、相手・政党・企業を批判せず、目論見書・会議録・制度など原文で確かめられることを添えてください。\n"
        "返信文の決まり:\n"
        "- まず相手の投稿の中身を受け止める（具体的に）。次に、その本がどんな疑問を持つ人に向けた本か、本に何が書いてあるかを、本の一覧の説明にあることだけで2〜4文で書く（2026-12-22 利用者「このくらいのボリュームで」。短く削らない）\n"
        "- 名乗らない（「エクスブリッジの小嶋です」等は書かない）。宣伝口調にしない。「無料」「お得」「ぜひ」「買って」は書かない\n"
        "- 本は全部、私（小嶋）が経営者として書いた本。自分の本として「〜をまとめた本です」「〜を書きました」と書き、「〜と書かれています」「〜の本があります」のように他人の本のように書かない\n"
        "- 本の名前は『』で1回だけ出してよい。URL は書かない（こちらで最後に付ける）\n"
        "- 1文ごとに改行する。字数の上限は無い（長い投稿で出す）。ただし言い換えの繰り返しで水増ししない\n"
        "- Mind の説明（経営者が考えを本にする・下書きから応援・MCP で AI が読める）とビジョンの本の案内は、こちらで最後に必ず付けるので、案には書かない\n"
        "- 決まり文句で受けない（「〜なのですね」「受け止めました」「よく分かります」「注目しています」「参考になります」は書かない）。人が口で言う言い方で\n"
        + ("- がっかりしている・怒っている投稿には、相手を気づかう一言から入り、売り込む言い方をしない\n" if chosen else
           "- がっかりしている・怒っている投稿に、本の案内で返さない（そのときは none）\n") +
        "- 数字・事実は、投稿と本の一覧に書いてあることだけ使う\n"
        "出力は JSON だけ: {\"items\":[{\"id\":\"投稿id\",\"slug\":\"本のslug か none\",\"why\":\"選んだ理由1文\",\"drafts\":[\"案1\",\"案2\"],\"ai_use\":\"この本を買って AI に読ませると何ができるかを1文。本の一覧に導入・手順・入れる・構築とあれば『本の手順を読みながら、◯◯を AI と一緒に組み上げていけます』の形、無ければ『内容を聞いたり、出どころを一緒に確かめたりできます』の形。主語は『買った本を Claude などの AI に読ませると、』で始める\"}]}\n\n"
        "## 本の一覧\n" + "\n".join(f"- {b['slug']}: 『{b['title']}』{b['about']}" for b in cat) +
        "\n\n## 投稿\n" + "\n".join(json.dumps({"id": p["id"], "name": p["name"], "text": p["text"], **({"言葉で見つけた本": p["hint"]} if p.get("hint") else {}),
                                                **({"投稿者本人の本": p["own"]} if p.get("own") else {}),
                                                **({"利用者が指定した本": p["want"]} if p.get("want") else {}),
                                                **({"利用者の考え": p["say"]} if p.get("say") else {})}, ensure_ascii=False) for p in posts))
    return claude_json(prompt).get("items") or []


def build(cands, day, stamp, within):
    css = ("body{font-family:system-ui,'Hiragino Sans','Noto Sans JP',sans-serif;max-width:760px;margin:0 auto;padding:14px;background:#f6f9fa;color:#17242b}"
           "article{background:#fff;border:1px solid #dfe8ec;border-radius:12px;padding:14px;margin:12px 0}"
           ".m{font-size:13px;color:#5f7078}.t{white-space:pre-wrap;background:#f6f9fa;border-radius:8px;padding:10px;margin:8px 0}"
           ".d{white-space:pre-wrap;border:1px solid #cfe3e1;border-radius:8px;padding:10px;margin:8px 0}"
           "a.b{display:inline-block;background:#0a8f85;color:#fff;border-radius:999px;padding:8px 14px;text-decoration:none;font-weight:700;font-size:14px;margin:4px 6px 0 0}")
    h = [f"<!doctype html><html lang=ja><head><meta charset=utf-8><meta name=viewport content='width=device-width,initial-scale=1'>"
         f"<meta name=robots content='noindex,nofollow'><title>Mind の本で X 返信候補 {day} {stamp}</title><style>{css}</style></head><body>",
         f"<h1 style='font-size:20px'>Mind の本で X 返信候補 {day} {stamp[:2]}:{stamp[2:]}</h1>",
         f"<p class=m>相互フォロー・フォロワー5万人以上の人と、本の話題の言葉で見つけたフォロワー1万人以上の人（ニュース・インフルエンサー）の、投稿から{within}分以内の投稿だけ。投稿は人が確かめてから行ってください。</p>"]
    if not cands:
        h.append("<p>今回は候補がありませんでした。</p>")
    for c in cands:
        p = c["p"]
        h.append(f"<article><div class=m>{html.escape(p['name'] or p['handle'])}（@{p['handle']}・フォロワー{p['followers']:,}）{c['ago']}分前・いいね{p['likes']}・{html.escape(p.get('src') or '見張り')}</div>"
                 f"<div class=t>{html.escape(p['text'])}</div><div class=m>本: <a href='{c['book_url']}'>『{html.escape(c['title'])}』</a>　{html.escape(c['why'])}</div>"
                 f"<div class=m><a href='{p['url']}'>元の投稿を開く</a></div>")
        for i, (d, it) in enumerate(zip(c["drafts"], c["intents"]), 1):
            h.append(f"<div class=d>{html.escape(d)}</div><a class=b href='{html.escape(it)}'>案{i}で返信画面を開く</a>")
        h.append("</article>")
    h.append("</body></html>")
    return "\n".join(h)


def deploy(page, day, stamp):
    import ftplib
    token = open(TOKEN_F).read().strip()
    d = f"/web/proto_exbridge_jp/xreply-{token}"
    f = ftplib.FTP_TLS(envget("FTP_HOST"), timeout=60); f.login(envget("FTP_USER"), envget("FTP_PASS")); f.prot_p()
    b = page.encode()
    f.storbinary(f"STOR {d}/mind.html", io.BytesIO(b))
    f.storbinary(f"STOR {d}/mind-{day}-{stamp}.html", io.BytesIO(b))
    f.quit()
    return f"https://proto.exbridge.jp/xreply-{token}/mind.html"


def mail(subject, body):
    import smtplib
    from email.mime.text import MIMEText
    from email.header import Header
    to, pw = envget("KMIND_XREPLY_MAIL_TO"), envget("GMAIL_APP_PASSWORD").replace(" ", "")
    if not to or not pw:
        return "skip（aixec/.env に KMIND_XREPLY_MAIL_TO が無い）"
    msg = MIMEText(body, "plain", "utf-8"); msg["Subject"] = Header(subject, "utf-8"); msg["From"] = to; msg["To"] = to
    with smtplib.SMTP_SSL("smtp.gmail.com", 465, timeout=30) as sm:
        sm.login(to, pw); sm.sendmail(to, [to], msg.as_string())
    return "sent"


def one(url, want="", say=""):
    """1件のポストに、Mind の本で返信案を作って出す（2026-12-22 利用者「AI に頼むで X返信案を作ると手順書に従わない」）。
    見張りと同じ型（本文・本の URL・Mind の説明とビジョンの本のリンク）で作る。見張りの記録（judged・shown）・配置・メールには触らない。
    want: 利用者が本を指定したとき（slug か題名・人名の一部）
    say: 利用者の考え・言いたいこと（例「私も同じベーシックインカムか減税派」）。案の中で小嶋の考えとして書かせる"""
    m = re.search(r"(?:x|twitter)\.com/([A-Za-z0-9_]+)/status/(\d+)", url)
    if not m:
        sys.exit("X のポストの URL ではありません: " + url)
    t = json.load(urllib.request.urlopen(urllib.request.Request(f"https://api.fxtwitter.com/{m.group(1)}/status/{m.group(2)}", headers={"User-Agent": UA}), timeout=30))["tweet"]
    au, q = t["author"], t.get("quote") or {}
    text = t.get("text") or ""
    if q.get("text"):
        text += f"\n\n［引用しているポスト（@{(q.get('author') or {}).get('screen_name', '')}）］\n" + q["text"]
    handle = au["screen_name"]
    cat = books()
    kw = ensure_keywords(load_keywords(), cat)
    hay = (text + " " + au.get("name", "") + " " + handle).lower()
    hint = [s for s, ws in kw["books"].items() if any(all(x.lower() in hay for x in w.split()) for w in ws)]
    wanted = ""
    if not want and handle.lower() in SUBJECTS:   # 本人のポストには、その人の本を選ぶ（話題の言葉に当たる本があればそれ、無ければ1冊目）
        mine = [x["slug"] for x in subject_books(handle)]
        want = next((x for x in hint if x in mine), mine[0])
    if want:
        hit = [b for b in cat if want == b["slug"] or want in b["title"] or want in b["about"]]
        if not hit:
            sys.exit(f"指定の本が見つかりません: {want}（https://www.exdirect.net/mind/llms.txt の slug か題名の一部）")
        wanted = hit[0]["slug"]
    p = {"id": t["id"], "name": au.get("name", ""), "handle": handle, "text": text, "hint": ", ".join(hint), "want": wanted, "say": say}
    now = datetime.datetime.now(JST)
    items = judge_and_draft([p], cat, chosen=True)
    slugs = {b["slug"]: b for b in cat}
    it = next((i for i in items if str(i.get("id")) == str(t["id"])), items[0] if items else {})
    b = slugs.get(wanted) or slugs.get(it.get("slug"))
    if not b:
        sys.exit("本を選べませんでした（AI の答え: " + json.dumps(it, ensure_ascii=False)[:300] + "）")
    burl = reply_url(b["slug"], handle, now)
    ok = []
    for d in (it.get("drafts") or [])[:2]:
        d = d.strip()
        if d and not re.search(NG, d):
            ok.append(d + "\n" + burl + "\n\n" + mind_block(it.get("ai_use"), b["slug"], handle, now))
    if not ok:
        sys.exit("文案が検査を通りませんでした: " + json.dumps(it.get("drafts"), ensure_ascii=False)[:400])
    # 本とビジョンの本のページが開けるか（#ref の前で確かめる）
    st = {}
    for s in {b["slug"], VISION}:
        try:
            st[s] = urllib.request.urlopen(urllib.request.Request(f"https://www.exdirect.net/mind/{s}", headers={"User-Agent": UA}), timeout=30).status
        except Exception as e:  # noqa: BLE001
            st[s] = getattr(e, "code", str(e))
    print(f"ポスト: {au.get('name')}（@{handle}・フォロワー{au.get('followers', 0):,}） {t.get('url')}")
    print("内容: " + text.replace("\n", " ")[:300])
    print(f"本: 『{b['title']}』 {it.get('why', '')}")
    print("ページ: " + "・".join(f"{s} {c}" for s, c in st.items()))
    for j, d in enumerate(ok, 1):
        print(f"\n［案{j}］（{xlen(d)}字・X の数え方）\n```\n{d}\n```")
        print("[返信画面を文入りで開く](https://x.com/intent/post?" + urllib.parse.urlencode({"in_reply_to": t["id"], "text": d}) + ")")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--url", help="この1件のポストに返信案を作って出すだけ（見張りはしない）")
    ap.add_argument("--book", default="", help="--url のとき本を指定する（slug か題名の一部）")
    ap.add_argument("--say", default="", help="--url のとき、返信に入れる利用者の考え・言いたいこと")
    ap.add_argument("--within", type=int, default=30)
    ap.add_argument("--no-deploy", action="store_true")
    ap.add_argument("--no-mail", action="store_true")
    ap.add_argument("--dry", action="store_true", help="判定と文案だけ作り、shown に入れず・置かず・送らない")
    ap.add_argument("--watch", default=os.path.join(DATA, "watch.json"), help="見張る人の一覧（試しに別の一覧を渡すとき）")
    a = ap.parse_args()
    if a.url:
        return one(a.url, a.book, a.say)
    os.makedirs(OUT, exist_ok=True)
    watch = json.load(open(a.watch))
    # 手で足す人（相互フォローでなくても見張る・mutuals.py counts で watch.json を作り直しても消えない）。2026-12-22 サカナクション 山口一郎さん
    man_f = os.path.join(DATA, "watch_manual.json")
    if os.path.exists(man_f) and a.watch == os.path.join(DATA, "watch.json"):
        have = {w["handle"].lower() for w in watch}
        watch += [w for w in json.load(open(man_f)) if w["handle"].lower() not in have]
    own = consented()   # 了承をいただいた本の本人は、相互フォローの一覧に無くても見張る
    have = {w["handle"].lower() for w in watch}
    watch += [{"handle": h, "followers": 0, "name": h} for h in own if h not in have]
    now = datetime.datetime.now(JST); day, stamp = now.date().isoformat(), now.strftime("%H%M")
    posts = collect(watch, a.within)
    print(f"見張り {len(watch)}人・{a.within}分以内の投稿 {len(posts)}件", flush=True)
    cat = books()
    kw = ensure_keywords(load_keywords(), cat)
    print(f"言葉のある本 {len(kw['books'])}冊／公開の本 {len(cat)}冊", flush=True)
    kposts = collect_keywords(kw, a.within, {p["id"] for p in posts})
    print(f"本の話題の言葉 {sum(len(v) for v in kw['books'].values())}語・フォロワー{kw.get('min_followers', 10000):,}人以上の投稿 {len(kposts)}件", flush=True)
    posts += kposts
    cands = []
    judged_f = os.path.join(DATA, "judged.json")
    judged = set(json.load(open(judged_f))) if os.path.exists(judged_f) else set()
    # 判定（claude -p）に回すのは、まだ判定していない・本に関わりそうな語がある投稿だけ（10分おきに回すので、同じ投稿を何度も判定しない）
    words = {w.lower() for b in cat for w in re.findall(r"[A-Za-z][A-Za-z0-9.+-]{2,}", b["title"] + " " + b["slug"].replace("-", " "))} - {"the", "and", "kurage", "kit"}
    words |= {w for ws in kw["books"].values() for w in ws}   # 時事の本の言葉（カブアンド・年収の壁など）も判定に回す
    rx = re.compile(TOPIC + "|" + "|".join(re.escape(w) for w in sorted(words)), re.I) if cat else None
    for p in posts:
        if own.get(p["handle"].lower()) in {b["slug"] for b in cat}:
            p["own"] = own[p["handle"].lower()]
    posts = [p for p in posts if p["id"] not in judged and rx and (p.get("hint") or p.get("own") or rx.search(p["text"]))]
    print(f"判定に回す {len(posts)}件", flush=True)
    if posts:
        slugs = {b["slug"]: b for b in cat}
        byid = {p["id"]: p for p in posts}
        for it in judge_and_draft(posts, cat):
            p, b = byid.get(str(it.get("id"))), slugs.get(it.get("slug"))
            if not p or not b:
                continue
            url = reply_url(b["slug"], p["handle"], now)
            ok = []
            for d in (it.get("drafts") or [])[:2]:
                d = d.strip()
                if re.search(NG, d):
                    print("検査で外す", p["handle"], xlen(d), d[:40], flush=True); continue
                ok.append(d + "\n" + url + "\n\n" + mind_block(it.get("ai_use"), b["slug"], p["handle"], now))
            if not ok:
                continue
            ago = int((time.time() - p["created"]) / 60)
            if ago > a.within:   # 判定と文案のあいだに30分を過ぎたら出さない
                continue
            cands.append({"p": p, "slug": b["slug"], "title": b["title"], "book_url": url, "why": it.get("why", ""), "ago": ago, "drafts": ok,
                          "intents": ["https://x.com/intent/post?" + urllib.parse.urlencode({"in_reply_to": p["id"], "text": d}) for d in ok]})
    json.dump({"day": day, "stamp": stamp, "posts": posts, "cands": cands}, open(os.path.join(OUT, f"{day}-{stamp}.json"), "w"), ensure_ascii=False, indent=1)
    print(f"候補 {len(cands)}件", flush=True)
    if a.dry:
        for c in cands:
            print("■", c["p"]["handle"], c["slug"], c["p"]["text"][:50].replace("\n", " "))
            for d in c["drafts"]:
                print("  ", d.replace("\n", " / "))
        return
    judged |= {p["id"] for p in posts}
    json.dump(sorted(judged)[-5000:], open(judged_f, "w"))
    shown_f = os.path.join(DATA, "shown.json")
    shown = set(json.load(open(shown_f))) if os.path.exists(shown_f) else set()
    shown |= {c["p"]["id"] for c in cands}
    json.dump(sorted(shown)[-3000:], open(shown_f, "w"))
    url = deploy(build(cands, day, stamp, a.within), day, stamp) if not a.no_deploy and cands else ""
    if cands and not a.no_mail:
        L = [f"Mind の本で X 返信候補 {day} {stamp[:2]}:{stamp[2:]} ／ {len(cands)}件", "", f"一覧ページ: {url}", ""]
        for i, c in enumerate(cands, 1):
            L += [f"■{i}. {c['p']['name']}（@{c['p']['handle']}・フォロワー{c['p']['followers']:,}・{c['p'].get('src') or '見張り'}）{c['ago']}分前・返信の目安まであと{max(0, 60 - c['ago'])}分",
                  f"元の投稿: {c['p']['url']}", f"内容: {c['p']['text']}", f"本: 『{c['title']}』 {c['why']}", ""]
            for j, (d, it) in enumerate(zip(c["drafts"], c["intents"]), 1):
                L += [f"［案{j}］", d, f"→ 文入りで返信画面を開く: {it}", ""]
        L.append("投稿は人が確かめてから行ってください。このメールは kmind/xreply/run.py から自動で送っています。")
        print("メール", mail(f"Mind の本で X 返信候補 {stamp[:2]}:{stamp[2:]} {len(cands)}件", "\n".join(L)), flush=True)


if __name__ == "__main__":
    main()
