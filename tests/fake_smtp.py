# SMTP の試験用の受け口: AUTH LOGIN を通し、やりとりと本文を outputs/smtp_test/log.txt に書く
import socket, sys
port, out = int(sys.argv[1]), sys.argv[2]
s = socket.socket(); s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1); s.bind(("127.0.0.1", port)); s.listen(1)
c, _ = s.accept(); f = c.makefile("rwb"); log = open(out, "w")
def w(x): f.write((x + "\r\n").encode()); f.flush()
w("220 fake")
data = False
for raw in f:
    line = raw.decode("utf-8", "replace").rstrip("\r\n"); log.write(line + "\n")
    if data:
        if line == ".": data = False; w("250 ok")
        continue
    u = line.upper()
    if u.startswith("EHLO"): w("250 fake")
    elif u.startswith("AUTH LOGIN"): w("334 VXNlcm5hbWU6")
    elif u.startswith("MAIL FROM") or u.startswith("RCPT TO"): w("250 ok")
    elif u == "DATA": w("354 go"); data = True
    elif u == "QUIT": w("221 bye"); break
    else: w("334 UGFzc3dvcmQ6" if not line.startswith("dGVzdHBhc3") else "235 ok")
log.close(); c.close()
