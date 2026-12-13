"""scripts/ の道具の共通部分（手元の CLI・本番の /mind/admin/api を呼ぶ）。"""
import json, os, subprocess, sys, urllib.request, urllib.error
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
LOCAL_DATA = REPO / "mind" / "data"
SITE = "https://www.exdirect.net"


def local_call(data_dir, site, payload):
    """手元の data/ に対して mind_api_dispatch を動かす（php scripts/mind_cli.php）。"""
    r = subprocess.run(["php", str(REPO / "scripts" / "mind_cli.php"), str(data_dir), site, json.dumps(payload, ensure_ascii=False)],
                       capture_output=True, text=True)
    try:
        return json.loads(r.stdout.strip().splitlines()[-1])
    except Exception:
        sys.exit(f"mind_cli.php が答えない: {r.stdout}{r.stderr}")


def api_call(base, payload):
    """本番（または試験のサーバー）の /mind/admin/api を呼ぶ。合言葉は環境変数 MIND_API_TOKEN。"""
    tok = os.environ.get("MIND_API_TOKEN", "")
    if not tok:
        sys.exit("環境変数 MIND_API_TOKEN がない（config.php の MIND_API_TOKEN と同じ値）")
    req = urllib.request.Request(base.rstrip("/") + "/admin/api", data=json.dumps(payload, ensure_ascii=False).encode("utf-8"),
                                 headers={"Content-Type": "application/json", "X-Mind-Token": tok, "User-Agent": "kmind-tools"}, method="POST")
    try:
        with urllib.request.urlopen(req, timeout=30) as res:
            return json.loads(res.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", "replace")
        try:
            return json.loads(body)
        except Exception:
            return {"ok": False, "error": f"HTTP {e.code}: {body[:200]}"}
