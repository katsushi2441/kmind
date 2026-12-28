#!/usr/bin/env python3
"""試験用の偽の Stripe API（本物の API は呼ばない）。Checkout Session の作成と取得だけを真似る。

  /usr/bin/python3 tests/fake_stripe.py <port> <期待する秘密鍵>

  POST /v1/checkout/sessions          作る（payment_status=unpaid・status=open）
  GET  /v1/checkout/sessions/<id>     取る
  POST /_ctl/paid/<id>                試験から「支払い済み」にする
  GET  /_ctl/log                      受けた API の記録（JSON）
  GET  /pay/<id>                      決済の画面の代わり（何もしない）
Authorization が期待する鍵でなければ 401（mind が ../kv_config.php の鍵を読めているかを確かめる）。
"""
import json, secrets, sys, threading, urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORT = int(sys.argv[1])
KEY = sys.argv[2]
SESS, LOG = {}, []
LOCK = threading.Lock()


class H(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def send(self, code, obj, ctype="application/json"):
        b = (json.dumps(obj, ensure_ascii=False) if ctype == "application/json" else obj).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", ctype + "; charset=utf-8")
        self.send_header("Content-Length", str(len(b)))
        self.end_headers()
        self.wfile.write(b)

    def auth(self):
        ok = self.headers.get("Authorization", "") == "Bearer " + KEY
        return ok

    def do_GET(self):
        p = urllib.parse.urlparse(self.path).path
        if p == "/_ctl/log":
            with LOCK:
                return self.send(200, LOG)
        if p.startswith("/pay/"):
            return self.send(200, "<!doctype html><title>fake checkout</title><p>fake checkout " + p[5:] + "</p>", "text/html")
        if p.startswith("/v1/checkout/sessions/"):
            sid = urllib.parse.unquote(p.rsplit("/", 1)[1])
            ok = self.auth()
            with LOCK:
                LOG.append({"method": "GET", "path": p, "auth_ok": ok})
                s = SESS.get(sid)
            if not ok:
                return self.send(401, {"error": {"message": "Invalid API Key provided"}})
            if not s:
                return self.send(404, {"error": {"message": "No such checkout.session: " + sid}})
            return self.send(200, s)
        self.send(404, {"error": {"message": "not found"}})

    def do_POST(self):
        p = urllib.parse.urlparse(self.path).path
        n = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(n).decode("utf-8") if n else ""
        if p.startswith("/_ctl/paid/"):
            sid = p.rsplit("/", 1)[1]
            with LOCK:
                if sid not in SESS:
                    return self.send(404, {"ok": False})
                SESS[sid].update({"payment_status": "paid", "status": "complete", "payment_intent": "pi_test_" + secrets.token_hex(8)})
            return self.send(200, {"ok": True})
        if p.startswith("/v1/checkout/sessions/") and p.endswith("/expire"):
            sid = p.split("/")[-2]
            with LOCK:
                LOG.append({"method": "POST", "path": p, "auth_ok": self.auth()})
                s = SESS.get(sid)
                if not s or s["status"] != "open":
                    return self.send(400, {"error": {"message": "Only Checkout Sessions with a status in [\"open\"] can be expired"}})
                s["status"] = "expired"
            return self.send(200, s)
        if p.startswith("/_ctl/expire/"):
            sid = p.rsplit("/", 1)[1]
            with LOCK:
                if sid in SESS and SESS[sid]["status"] == "open":
                    SESS[sid]["status"] = "expired"
            return self.send(200, {"ok": True})
        if p == "/fac/settle":   # JPYC の facilitator の偽物（いつも送れたことにする）
            with LOCK:
                LOG.append({"method": "POST", "path": p})
            return self.send(200, {"success": True, "transaction": "0x" + secrets.token_hex(32)})
        if p == "/v1/checkout/sessions":
            ok = self.auth()
            form = dict(urllib.parse.parse_qsl(body, keep_blank_values=True))
            with LOCK:
                LOG.append({"method": "POST", "path": p, "auth_ok": ok, "form": form, "idem": self.headers.get("Idempotency-Key", "")})
            if not ok:
                return self.send(401, {"error": {"message": "Invalid API Key provided"}})
            sid = "cs_test_" + secrets.token_hex(24)
            md = {k[len("metadata["):-1]: v for k, v in form.items() if k.startswith("metadata[")}
            amt = int(form.get("line_items[0][price_data][unit_amount]", "0")) * int(form.get("line_items[0][quantity]", "1"))
            s = {"id": sid, "object": "checkout.session", "mode": form.get("mode"), "currency": form.get("line_items[0][price_data][currency]"),
                 "amount_total": amt, "metadata": md, "payment_status": "unpaid", "status": "open",
                 "customer_email": form.get("customer_email"), "customer_details": {"email": form.get("customer_email"), "name": None},
                 "payment_intent": None, "expires_at": form.get("expires_at"), "success_url": form.get("success_url"), "cancel_url": form.get("cancel_url"),
                 "url": f"http://127.0.0.1:{PORT}/pay/{sid}"}
            with LOCK:
                SESS[sid] = s
            return self.send(200, s)
        self.send(404, {"error": {"message": "not found"}})


ThreadingHTTPServer(("127.0.0.1", PORT), H).serve_forever()
