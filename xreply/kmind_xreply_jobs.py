"""kdeck から呼ぶ入口（rqdb4ai の kurage-light ワーカーが読み込む）。Mind の本で X 返信候補（run.py）を1回まわす（2026-12-16）。

kdeck の goal: kmind-x-reply-candidates（10分おき）。X 返信候補（giin-x-reply-candidates）と同じく、投稿から30分以内のものだけ。
候補が1件以上できて proto.exbridge.jp に置けたときだけ items=1。
"""
import os
import re
import subprocess

HERE = os.path.dirname(os.path.abspath(__file__))


def run_kmind_xreply_job(within: int = 30, **_) -> dict:
    if not os.path.exists(os.path.join(HERE, "data", "watch.json")):
        return {"ok": False, "items": 0, "error": "data/watch.json が無い（mutuals.py following → counts で作る）"}
    r = subprocess.run(["/usr/bin/python3", os.path.join(HERE, "run.py"), "--within", str(within)],
                       cwd=HERE, capture_output=True, text=True, timeout=1500)
    out = (r.stdout or "").strip().splitlines()
    m = re.search(r"候補 (\d+)件", "\n".join(out))
    n = int(m.group(1)) if m else 0
    return {"ok": r.returncode == 0, "items": 1 if (r.returncode == 0 and n > 0) else 0, "cands": n,
            "tail": out[-4:], "stderr": (r.stderr or "")[-600:]}
