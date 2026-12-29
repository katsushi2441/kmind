#!/usr/bin/env python3
"""見本（scripts/build_demo.py で組んだ outputs/demo/kmind）を手元で /kmind/ として動かし、見本の購入〜EPUB・MCP まで通す。
  /usr/bin/python3 tests/demo_test.py
組んだ一式は写しで動かす（訪問者の DB を作るので）。"""
import json, os, re, shutil, signal, socket, subprocess, sys, time, urllib.request, urllib.error, urllib.parse, zipfile, io
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
SRC = REPO / "outputs" / "demo" / "kmind"
TR = REPO / "outputs" / "demo_test"
NG = []


def check(name, ok, info=""):
    print(("OK  " if ok else "NG  ") + name + (f"  ({info})" if info and not ok else ""))
    if not ok:
        NG.append(name)


def free_port():
    for p in range(18300, 18500):
        with socket.socket() as s:
            if s.connect_ex(("127.0.0.1", p)) != 0:
                return p
    sys.exit("空きポートが無い")


REMOTE = os.environ.get("DEMO_REMOTE", "")   # 置いたあとに https://proto.exbridge.jp で試すとき
if not REMOTE:
  if TR.exists():
    shutil.rmtree(TR)
  shutil.copytree(SRC, TR / "kmind")
  PP = free_port()
  proc = subprocess.Popen(["php", "-d", "display_errors=0", "-d", f"error_log={TR / 'php_error.log'}", "-S", f"127.0.0.1:{PP}", "-t", str(TR), str(REPO / "tests/demo_router.php")],
                        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
  time.sleep(0.8)
BASE = REMOTE or f"http://127.0.0.1:{PP}"
UA = "Mozilla/5.0 (X11; Linux x86_64) Chrome/130 kmind-demo-test"


class NoRedir(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


OP = urllib.request.build_opener(NoRedir)


def req(method, path, body=None, cookie="", headers=None, ua=UA):
    h = {"User-Agent": ua, **(headers or {})}
    if cookie:
        h["Cookie"] = cookie
    data = None
    if body is not None:
        if isinstance(body, dict):
            data = urllib.parse.urlencode(body).encode()
            h["Content-Type"] = "application/x-www-form-urlencoded"
        else:
            data = body
    r = urllib.request.Request(BASE + path, data=data, headers=h, method=method)
    try:
        with OP.open(r, timeout=60) as res:
            return res.status, dict(res.headers), res.read()
    except urllib.error.HTTPError as e:
        return e.code, dict(e.headers), e.read()


def local(u):   # 見本は https://proto.exbridge.jp/kmind/… を返すので、手元のパスにする
    return re.sub(r"^https://proto\.exbridge\.jp", "", u)


try:
    st, hd, b = req("GET", "/kmind/")
    h = b.decode()
    check("トップ 200", st == 200, st)
    check("見本の帯（お金は動きません）", "お金は動きません" in h)
    check("noindex が無い", "noindex" not in h)
    check("見本の本が並ぶ", "Kurage Mind-Store の使い方" in h)
    sc = hd.get("Set-Cookie", "")
    m = re.search(r"kmind_demo=([a-f0-9]{16})", sc)
    check("訪問者の Cookie が付く", bool(m), sc)
    ck = f"kmind_demo={m.group(1)}" if m else ""
    st, hd, b = req("GET", "/kmind/", ua="Googlebot/2.1")
    check("検索のロボットには Cookie を付けない", "kmind_demo" not in hd.get("Set-Cookie", ""))
    st, _, b = req("GET", "/kmind/sample", cookie=ck)
    h = b.decode()
    check("本のページ 200・購入のメリット", st == 200 and "購入した方だけ" in h, st)
    st, _, b = req("GET", "/kmind/data/seed.sqlite")
    check("data/ は外から読めない", st == 403, st)
    st, _, b = req("GET", "/kmind/config.php")
    check("config.php は外から読めない", st == 403, st)
    # 見本の購入
    st, hd, b = req("POST", "/kmind/buy/sample", body={"name": "見本 太郎", "company": "", "email": "demo@example.com", "cert_name": "見本 太郎", "qty": "2"}, cookie=ck)
    loc = hd.get("Location", "")
    check("購入 → 見本の決済画面へ", st == 303 and "/kmind/demo-pay/cs_demo_" in loc, f"{st} {loc}")
    st, _, b = req("GET", local(loc), cookie=ck)
    h = b.decode()
    check("見本の決済画面 200・「支払ったことにする」", st == 200 and "支払ったことにする" in h, st)
    st, hd, b = req("POST", local(loc), body={}, cookie=ck)
    done = hd.get("Location", "")
    check("支払ったことにする → 完了画面へ", st == 303 and "/kmind/buy/sample/done?session_id=cs_demo_" in done, f"{st} {done}")
    st, _, b = req("GET", local(done), cookie=ck)
    h = b.decode()
    check("完了画面 200・メールは送っていない旨", st == 200 and "メールは送っていません" in h, st)
    rm = re.search(r'(/kmind/read/sample\?k=[a-f0-9]{40})', h)
    check("完了画面に読む URL", bool(rm))
    if rm:
        rd = rm.group(1)
        st, _, b = req("GET", rd, cookie=ck)
        h = b.decode()
        check("購入者の読むページ 200", st == 200, st)
        check("読むページに <script> が無い", "<script" not in h)
        em = re.search(r'href="(/kmind/epub/sample\?k=[a-f0-9]{40})"', h)
        check("EPUB の入口", bool(em))
        if em:
            st, hd, b = req("GET", em.group(1).replace("&amp;", "&"), cookie=ck)
            ok = st == 200
            if ok:
                z = zipfile.ZipFile(io.BytesIO(b))
                ok = z.namelist()[0] == "mimetype" and z.testzip() is None
            check("EPUB が落とせる・zip が正しい", ok, st)
        mm = re.search(r'(https://proto\.exbridge\.jp/kmind/mcp/[a-f0-9]{40})', h)
        check("MCP の URL", bool(mm))
        if mm:
            mp = local(mm.group(1))
            def rpc(method, params=None, i=1):
                st, _, b = req("POST", mp, body=json.dumps({"jsonrpc": "2.0", "id": i, "method": method, "params": params or {}}).encode(),
                               headers={"Content-Type": "application/json", "Accept": "application/json, text/event-stream"}, ua="python-mcp")
                return st, json.loads(b or b"{}")
            st, j = rpc("initialize", {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "t", "version": "1"}})
            check("MCP initialize", st == 200 and "result" in j, st)
            st, j = rpc("tools/call", {"name": "version_changes", "arguments": {}}, 2)
            t = json.dumps(j, ensure_ascii=False)
            check("MCP version_changes（0.1→0.2 の違い）", st == 200 and "0.2" in t, t[:200])
            st, j = rpc("tools/call", {"name": "search", "arguments": {"query": "MCP"}}, 3)
            check("MCP search", st == 200 and "result" in j, st)
    # 見本のギフト券（買う → コード → 本の購入に使う）
    st, _, b = req("GET", "/kmind/giftcard", cookie=ck)
    check("ギフト券の案内 200・6か月", st == 200 and "ギフト券" in b.decode() and "6か月" in b.decode(), st)
    st, hd, b = req("POST", "/kmind/giftcard", body={"amount": "3300", "from_name": "見本 太郎", "from_email": "demo@example.com"}, cookie=ck)
    loc = hd.get("Location", "")
    check("ギフト券の購入 → 見本の決済画面へ", st == 303 and "/kmind/demo-pay/cs_demo_" in loc, f"{st} {loc}")
    st, hd, b = req("POST", local(loc), body={}, cookie=ck)
    done = hd.get("Location", "")
    st, _, b = req("GET", local(done), cookie=ck)
    cm = re.search(r">((?:[A-HJ-NP-Z2-9]{4}-){3}[A-HJ-NP-Z2-9]{4})<", b.decode())
    check("ギフト券の完了画面 200・コードが出る", st == 200 and "/kmind/giftcard/done?session_id=cs_demo_" in done and bool(cm), f"{st} {done}")
    if cm:
        st, _, b = req("GET", "/kmind/giftcard/" + cm.group(1).replace("-", ""), cookie=ck)
        check("残高のページ 200・残高 3,300円", st == 200 and "残高 3,300円" in b.decode(), st)
        st, hd, b = req("POST", "/kmind/buy/sample", body={"name": "見本 花子", "company": "", "email": "gift@example.com", "cert_name": "", "qty": "1", "giftcard": cm.group(1)}, cookie=ck)
        loc = hd.get("Location", "")
        check("ギフト券で購入 → 完了画面か、差額の見本の決済画面へ", st == 303 and ("session_id=cs_gift_" in loc or "/kmind/demo-pay/cs_demo_" in loc), f"{st} {loc}")
        if "/kmind/demo-pay/" in loc:
            st, hd, b = req("POST", local(loc), body={}, cookie=ck)
            loc = hd.get("Location", "")
        st, _, b = req("GET", local(loc), cookie=ck)
        check("ギフト券で購入した完了画面 200・読む URL", st == 200 and "/kmind/read/sample?k=" in b.decode(), st)
        st, _, b = req("GET", "/kmind/giftcard/" + cm.group(1).replace("-", ""), cookie=ck)
        check("残高のページに使った記録", st == 200 and "まだ使っていません" not in b.decode(), st)
    # On Demand（作って欲しい本の依頼）
    st, _, b = req("GET", "/kmind/ondemand", cookie=ck)
    h = b.decode()
    check("On Demand のページ 200・依頼のフォーム", st == 200 and 'name="title"' in h and "noindex" not in h, st)
    st, _, b = req("POST", "/kmind/ondemand", body={"title": "見本の依頼の本", "detail": "", "name": "見本 花子", "email": "od-demo@example.com", "agree": "1", "website": ""}, cookie=ck)
    h = b.decode()
    om = re.search(r'(/kmind/ondemand/me/[a-f0-9]{40})', h)
    check("依頼 → 見本ではページのリンクを画面に出す", st == 200 and bool(om), st)
    if om:
        st, _, b = req("GET", om.group(1), cookie=ck)
        check("依頼した人のページ 200・依頼が載る", st == 200 and "見本の依頼の本" in b.decode(), st)
    st, _, b = req("GET", "/kmind/ondemand/me/" + "0" * 40, cookie=ck)
    check("でたらめの鍵の依頼した人のページは 404", st == 404, st)
    # 招待（管理画面）
    st, hd, b = req("GET", "/kmind/admin", cookie=ck)
    check("管理画面 200", st == 200, st)
    # 別の訪問者には購入が見えない
    st, hd, b = req("GET", "/kmind/")
    m2 = re.search(r"kmind_demo=([a-f0-9]{16})", hd.get("Set-Cookie", ""))
    if not REMOTE:
        dbs = sorted(p.name for p in (TR / "kmind/data/visitors").glob("*.sqlite"))
        check("訪問者ごとに DB が分かれる", m and m2 and f"{m.group(1)}.sqlite" in dbs and m2.group(1) != m.group(1), dbs)
        log = (TR / "php_error.log").read_text() if (TR / "php_error.log").exists() else ""
        check("PHP のエラーが無い", "Fatal" not in log and "Warning" not in log, log[-400:])
    else:
        st, _, b = req("GET", f"/kmind/read/sample?k={'0'*40}")
        check("でたらめの読む鍵は読めない", st in (403, 404), st)
finally:
    if not REMOTE:
        os.killpg(proc.pid, signal.SIGTERM)
print("すべて OK" if not NG else f"NG {len(NG)} 件: {NG}")
sys.exit(1 if NG else 0)
