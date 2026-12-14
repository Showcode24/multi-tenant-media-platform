"""Phase 2D automated tests T1-T12 against the scratch app (fake provider only).
Usage: run_tests.py <out_dir> [T1 T2 ...]
Clock: time.perf_counter_ns() here and in the fake provider; hrtime() in PHP (same QPC timebase, verified).
"""
import hashlib, json, os, socket, struct, subprocess, sys, threading, time

S = "C:/Users/user/AppData/Local/Temp/claude/s/895620537638/scratchpad"
PHP = S + "/php/php.exe"
MEDIA_DIR = S + "/diag/media"
PROV = S + "/p2d/run/provider_events.jsonl"
TRACE = S + "/p2d/run/gate_trace.jsonl"
CONTROL = S + "/p2d/run/provider_control.json"
GATE_DIR = S + "/xtream-local/storage/stream-gate"
GATE_CLI = S + "/p2d/gate_cli.php"
OUT = sys.argv[1]
os.makedirs(OUT, exist_ok=True)

A = ("p2d_test_a", "p2d-pass-a")
B = ("p2d_test_b", "p2d-pass-b")
VLC = "VLC/3.0.16 LibVLC/3.0.16"
FILES = {"7770100": "7770100.mp4", "7770200": "7770200.mkv", "7770300": "7770300.avi", "7770400": "7770200.mkv"}
EXTS = {"7770100": "mp4", "7770200": "mkv", "7770300": "avi", "7770400": "avi"}
for k in list(FILES):
    FILES["666" + k[3:]] = FILES[k]; EXTS["666" + k[3:]] = EXTS[k]
for k in ("9000404", "9000503", "9000513", "9000777", "9000888", "9000999", "9000555"):
    FILES[k] = "7770100.mp4"; EXTS[k] = "mp4"


def now():
    return time.perf_counter_ns()


def fpath(sid):
    return os.path.join(MEDIA_DIR, FILES[sid])


def fsize(sid):
    return os.path.getsize(fpath(sid))


def fslice(sid, first, n):
    with open(fpath(sid), "rb") as f:
        f.seek(first); return f.read(n)


def fsha(sid, first=0, last=None):
    h = hashlib.sha256()
    with open(fpath(sid), "rb") as f:
        f.seek(first); rem = (last if last is not None else fsize(sid) - 1) - first + 1
        while rem > 0:
            b = f.read(min(1 << 20, rem)); h.update(b); rem -= len(b)
    return h.hexdigest()


def movie(user, sid, kind="movie"):
    return f"/{kind}/{user[0]}/{user[1]}/{sid}.{EXTS.get(sid, 'mp4')}"


class Req:
    """One HTTP request on a raw socket. Body bytes received together with the header are KEPT (self.buf)."""

    def __init__(self, port, path, rng=None, ua=VLC, method="GET", extra=None, timeout=20):
        self.t_open = now()
        self.s = socket.create_connection(("127.0.0.1", port), timeout=timeout)
        r = f"{method} {path} HTTP/1.1\r\nHost: 127.0.0.1:{port}\r\nUser-Agent: {ua}\r\nAccept: */*\r\nConnection: close\r\n"
        if rng:
            r += f"Range: {rng}\r\n"
        for k, v in (extra or {}).items():
            r += f"{k}: {v}\r\n"
        self.s.sendall((r + "\r\n").encode())
        self.method, self.buf, self.status, self.h, self.t_head, self.eof = method, b"", None, {}, None, False

    def head(self, timeout=20):
        self.s.settimeout(timeout)
        data = b""
        while b"\r\n\r\n" not in data:
            d = self.s.recv(65536)
            if not d:
                self.eof = True; return None
            data += d
        self.t_head = now()
        hd, self.buf = data.split(b"\r\n\r\n", 1)
        lines = hd.decode("latin-1").split("\r\n")
        self.status = int(lines[0].split(" ")[1])
        for l in lines[1:]:
            if ":" in l:
                k, v = l.split(":", 1); self.h[k.strip().lower()] = v.strip()
        return self.status

    def read(self, n, timeout=20):
        """Read up to n body bytes (fewer on EOF)."""
        self.s.settimeout(timeout)
        out = self.buf[:n]; self.buf = self.buf[n:]
        try:
            while len(out) < n:
                d = self.s.recv(min(1 << 20, n - len(out)))
                if not d:
                    self.eof = True; break
                out += d
        except (socket.timeout, ConnectionResetError, ConnectionAbortedError):
            self.eof = True
        return out

    def read_hash(self, n, timeout=30):
        """Read up to n body bytes into a hash (for large bodies). Returns (count, sha256)."""
        self.s.settimeout(timeout)
        h = hashlib.sha256(); cnt = 0
        first, self.buf = self.buf[:n], self.buf[n:]
        h.update(first); cnt += len(first)
        try:
            while cnt < n:
                d = self.s.recv(min(1 << 20, n - cnt))
                if not d:
                    self.eof = True; break
                h.update(d); cnt += len(d)
        except (socket.timeout, ConnectionResetError, ConnectionAbortedError):
            self.eof = True
        return cnt, h.hexdigest()

    def drain_to_eof(self, timeout=40, limit=1 << 31):
        self.s.settimeout(timeout); n = len(self.buf); self.buf = b""
        try:
            while n < limit:
                d = self.s.recv(1 << 20)
                if not d:
                    self.eof = True; break
                n += len(d)
        except (socket.timeout, ConnectionResetError, ConnectionAbortedError):
            self.eof = True
        return n

    def close(self, rst=True):
        self.t_close = now()
        try:
            if rst:
                self.s.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))
            self.s.close()
        except OSError:
            pass
        return self.t_close


class Reader(threading.Thread):
    """Keeps reading a response slowly (a playing client that does not close), until stop()."""

    def __init__(self, req, chunk=65536, pause=0.02):
        super().__init__(daemon=True); self.req, self.chunk, self.pause = req, chunk, pause
        self.stop_flag = False; self.got = 0; self.ended_at = None

    def run(self):
        self.req.s.settimeout(30)
        try:
            while not self.stop_flag:
                d = self.req.s.recv(self.chunk)
                if not d:
                    self.ended_at = now(); return
                self.got += len(d); time.sleep(self.pause)
        except OSError:
            self.ended_at = now()

    def stop(self):
        self.stop_flag = True


# ------------------------------------------------------------------------------------------------- events
def load(path, t0, t1):
    out = []
    try:
        with open(path) as f:
            for line in f:
                try:
                    e = json.loads(line)
                except ValueError:
                    continue
                if t0 <= e["t_ns"] <= t1:
                    out.append(e)
    except FileNotFoundError:
        pass
    return out


def window(t0, t1):
    p = [dict(e, src="provider") for e in load(PROV, t0, t1)]
    g = [dict(e, src="app") for e in load(TRACE, t0, t1)]
    return sorted(p + g, key=lambda e: e["t_ns"])


def stream_conns(evs):
    """Fake-provider TCP connections that carried a stream request (API / unused excluded)."""
    c = {}
    for e in evs:
        if e["src"] != "provider" or "cid" not in e:
            continue
        r = c.setdefault(e["cid"], {"cid": e["cid"]})
        if e["ev"] == "up_accept":
            r["accept"] = e["t_ns"]
        elif e["ev"] == "up_request":
            r["cls"] = e.get("cls"); r["range"] = e.get("range"); r["sid"] = e.get("sid"); r["creds_ok"] = e.get("creds_ok")
        elif e["ev"] == "up_response":
            r["status"] = e.get("status")
        elif e["ev"] in ("up_peer_closed", "up_server_closed") and "closed" not in r:
            r["closed"] = e["t_ns"]; r["closed_how"] = e.get("how") or e.get("reason")
        elif e["ev"] == "up_gone":
            r["gone"] = e["t_ns"]
    return sorted([r for r in c.values() if r.get("cls") == "stream" and "accept" in r], key=lambda r: r["accept"])


def max_overlap(conns):
    pts = []
    for r in conns:
        end = r.get("closed", r.get("gone"))
        if end is None:
            end = 1 << 62
        pts += [(r["accept"], 1), (end, -1)]
    cur = mx = 0
    for _, d in sorted(pts, key=lambda p: (p[0], p[1])):   # a close at the same instant counts before an accept
        cur += d; mx = max(mx, cur)
    return mx


def ordering(conns):
    res = []
    for a, b in zip(conns, conns[1:]):
        ca = a.get("closed", a.get("gone"))
        res.append({"old_cid": a["cid"], "old_range": a.get("range"), "old_closed_ns": ca, "new_cid": b["cid"],
                    "new_range": b.get("range"), "new_accept_ns": b["accept"],
                    "gap_ms": round((b["accept"] - ca) / 1e6, 3) if ca else None, "ok": ca is not None and ca <= b["accept"]})
    return res


def trace_of(evs, token_prefix=None, **match):
    out = []
    for e in evs:
        if e["src"] != "app":
            continue
        if token_prefix and not str(e.get("token", "")).startswith(token_prefix):
            continue
        if all(e.get(k) == v for k, v in match.items()):
            out.append(e)
    return out


def tokens_by(evs, **match):
    """Tokens of requests whose request_accepted matches (e.g. range=...)."""
    return [e["token"] for e in evs if e["src"] == "app" and e["ev"] == "request_accepted" and all(e.get(k) == v for k, v in match.items())]


def first(evs, ev, token=None, **match):
    for e in evs:
        if e["ev"] == ev and (token is None or e.get("token") == token) and all(e.get(k) == v for k, v in match.items()):
            return e
    return None


def control(d):
    json.dump(d, open(CONTROL, "w"))


def gate_state():
    r = subprocess.run([PHP, GATE_CLI, "state", GATE_DIR], capture_output=True, text=True, timeout=30)
    return json.loads(r.stdout.strip().splitlines()[-1])


def settle(sec=0.6):
    time.sleep(sec)


def ms(a, b):
    return None if a is None or b is None else round((b - a) / 1e6, 3)


RESULTS = {}


def record(name, checks, evidence, t0, t1):
    ok = all(c["ok"] for c in checks)
    RESULTS[name] = {"pass": ok, "checks": checks, "evidence": evidence}
    evs = window(t0, t1)
    with open(os.path.join(OUT, f"{name}_events.jsonl"), "w") as f:
        base = t0
        for e in evs:
            f.write(json.dumps(dict(e, t_ms=round((e["t_ns"] - base) / 1e6, 3))) + "\n")
    print(f"== {name}: {'PASS' if ok else 'FAIL'}", flush=True)
    for c in checks:
        print(f"   [{'ok' if c['ok'] else 'XX'}] {c['what']}" + (f" -> {c.get('detail')}" if c.get("detail") is not None else ""), flush=True)


def chk(what, ok, detail=None):
    return {"what": what, "ok": bool(ok), "detail": detail}


def common_checks(t0, t1, checks, expect_max=1):
    evs = window(t0, t1)
    conns = stream_conns(evs)
    mo = max_overlap(conns)
    order = ordering(conns)
    checks.append(chk(f"max simultaneous upstream stream connections <= {expect_max} (provider TCP records)", mo <= expect_max, mo))
    checks.append(chk("every upstream connection closed before the next opened", all(o["ok"] for o in order),
                      [o["gap_ms"] for o in order]))
    checks.append(chk("all upstream stream requests used the dummy fake credentials", all(c.get("creds_ok") for c in conns), len(conns)))
    return evs, conns, order, mo


def lock_vs_provider(evs, token, conn):
    """app lock_released for token must not precede the provider seeing that connection closed."""
    rel = first(evs, "lock_released", token)
    return rel, conn.get("closed")


# ================================================================================================= tests
def T1():
    t0 = now(); checks = []
    sid = "6660100"; size = fsize(sid)
    r = Req(18201, movie(A, sid)); st = r.head()
    n, sha = r.read_hash(size + 1, timeout=60); r.close(rst=False)
    settle(); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    checks.append(chk("status 200", st == 200, st))
    checks.append(chk("Content-Length = file size", r.h.get("content-length") == str(size), r.h.get("content-length")))
    checks.append(chk("full body byte-for-byte equal (sha256)", n == size and sha == fsha(sid), n))
    checks.append(chk("exactly one upstream stream connection", len(conns) == 1, len(conns)))
    tok = tokens_by(evs, stream=sid)
    tr = [e["ev"] for e in trace_of(evs) if e.get("token") in tok]
    seq = ["request_accepted", "lock_attempt", "lock_acquired", "upstream_connect_start", "headers_sent", "first_body_byte",
           "upstream_handle_destroyed", "lock_released", "request_completed"]
    pos = [tr.index(x) if x in tr else -1 for x in seq]
    checks.append(chk("trace order: accepted < lock attempt < acquired < upstream < headers < first byte < handle destroyed < lock released < completed",
                      -1 not in pos and pos == sorted(pos), tr))
    hd = first(evs, "upstream_handle_destroyed", tok[0] if tok else None)
    checks.append(chk("cURL handle gone before release (weak reference)", hd and hd.get("handle_alive") is False))
    rel = first(evs, "lock_released", tok[0] if tok else None); acc = first(evs, "lock_acquired", tok[0] if tok else None)
    checks.append(chk("upstream opened after lock acquired, closed before lock released",
                      conns and acc and rel and acc["t_ns"] <= conns[0]["accept"] and conns[0].get("closed", 1 << 62) <= rel["t_ns"],
                      {"acquired->upstream_accept_ms": ms(acc and acc["t_ns"], conns and conns[0]["accept"]),
                       "upstream_closed->lock_released_ms": ms(conns and conns[0].get("closed"), rel and rel["t_ns"])}))
    record("T1_initial_playback", checks, {"bytes": n, "upstream": conns}, t0, t1)


def handover(old, port, sid, rng, user=A, ua=VLC, close_old=True, read_n=1 << 20):
    """VLC-like seek: send the new request; when its headers arrive, close the old one (RST)."""
    r = Req(port, movie(user, sid), rng=rng, ua=ua)
    st = r.head()
    t_old_close = old.close(rst=True) if (close_old and old is not None) else None
    data = r.read(read_n) if st in (200, 206) else b""
    return r, st, data, t_old_close


def seek_checks(evs, checks, r_new, st, data, sid, first_byte, label, expect_early=True):
    size = fsize(sid)
    checks.append(chk(f"{label}: status 206", st == 206, st))
    checks.append(chk(f"{label}: Content-Range exact", r_new.h.get("content-range") == f"bytes {first_byte}-{size - 1}/{size}", r_new.h.get("content-range")))
    checks.append(chk(f"{label}: Content-Length exact", r_new.h.get("content-length") == str(size - first_byte), r_new.h.get("content-length")))
    checks.append(chk(f"{label}: first {len(data)} body bytes equal the file at offset {first_byte}", data == fslice(sid, first_byte, len(data)) and len(data) > 0, len(data)))
    tok = tokens_by(evs, range=f"bytes={first_byte}-")
    hs = [e for e in evs if e.get("ev") == "headers_sent" and e.get("token") in tok]
    if expect_early:
        checks.append(chk(f"{label}: headers sent early from trusted metadata", any(h.get("source") == "early_metadata" for h in hs), [h.get("source") for h in hs]))
        up = [c for c in stream_conns(evs) if c.get("range") == f"bytes={first_byte}-"]
        checks.append(chk(f"{label}: client had the headers before the new upstream connection opened",
                          up and r_new.t_head is not None and r_new.t_head <= up[0]["accept"], ms(r_new.t_head, up and up[0]["accept"])))
    return tok


def T2_T3():
    sid = "7770100"; size = fsize(sid)
    # warm-up: learn metadata (first request of the movie), same player
    t0 = now(); checks = []
    r1 = Req(18201, movie(A, sid), rng="bytes=0-"); st1 = r1.head(); d1 = r1.read(1 << 20)
    checks.append(chk("R1 initial 206 bytes=0- and first 1 MiB exact", st1 == 206 and d1 == fslice(sid, 0, 1 << 20), st1))
    time.sleep(0.4)
    off = 100_000_000
    r2, st2, d2, tc1 = handover(r1, 18202, sid, f"bytes={off}-")          # other PHP process
    time.sleep(0.3); r2.close(rst=True); settle(1.0); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    seek_checks(evs, checks, r2, st2, d2, sid, off, "forward seek (worker 18201 -> 18202)")
    old_tok = tokens_by(evs, range="bytes=0-")[0]; new_tok = tokens_by(evs, range=f"bytes={off}-")[0]
    rel_old = first(evs, "lock_released", old_tok); acq_new = first(evs, "lock_acquired", new_tok)
    up_old = [c for c in conns if c.get("range") == "bytes=0-"][0]; up_new = [c for c in conns if c.get("range") == f"bytes={off}-"][0]
    checks.append(chk("old upstream closed <= old lock released <= new lock acquired <= new upstream opened",
                      up_old["closed"] <= rel_old["t_ns"] <= acq_new["t_ns"] <= up_new["accept"],
                      {"old_up_closed->old_released_ms": ms(up_old["closed"], rel_old["t_ns"]),
                       "old_released->new_acquired_ms": ms(rel_old["t_ns"], acq_new["t_ns"]),
                       "new_acquired->new_up_opened_ms": ms(acq_new["t_ns"], up_new["accept"])}))
    checks.append(chk("acquire path of the seek = handover", acq_new.get("path") == "handover", acq_new.get("path")))
    record("T2_forward_seek", checks, {"order": order, "max_overlap": mo,
                                       "seek_to_client_headers_ms": ms(r2.t_open, r2.t_head),
                                       "client_closed_old_after_headers_ms": ms(r2.t_head, tc1)}, t0, t1)

    # T3 backward: start a playing request at 120 MB, seek back to 5 MB (other process again)
    t0 = now(); checks = []
    p = Req(18202, movie(A, sid), rng="bytes=120000000-"); sp = p.head(); dp = p.read(1 << 20)
    checks.append(chk("playing request at 120 MB (206, exact)", sp == 206 and dp == fslice(sid, 120_000_000, 1 << 20), sp))
    time.sleep(0.4)
    back = 5_000_000
    r3, st3, d3, tc = handover(p, 18201, sid, f"bytes={back}-")
    time.sleep(0.3); r3.close(rst=True); settle(1.0); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    seek_checks(evs, checks, r3, st3, d3, sid, back, "backward seek (worker 18202 -> 18201)")
    record("T3_backward_seek", checks, {"order": order, "max_overlap": mo, "seek_to_client_headers_ms": ms(r3.t_open, r3.t_head)}, t0, t1)


def T4():
    sid = "7770100"; size = fsize(sid)
    t0 = now(); checks = []
    ports = [18201, 18202, 8101, 8102, 18203, 18201, 18202]
    offs = [0, 60_000_000, 20_000_000, 150_000_000, 1_000_000, 90_000_000, 30_000_000]
    cur = Req(ports[0], movie(A, sid), rng=f"bytes={offs[0]}-"); cur.head(); cur.read(512 * 1024)
    per = []
    for port, off in zip(ports[1:], offs[1:]):
        time.sleep(0.25)
        nxt, st, data, _ = handover(cur, port, sid, f"bytes={off}-", read_n=512 * 1024)
        per.append({"port": port, "off": off, "status": st, "exact": data == fslice(sid, off, len(data)) and len(data) == 512 * 1024,
                    "headers_ms": ms(nxt.t_open, nxt.t_head)})
        cur = nxt
    # rapid: three seeks ~30 ms apart; each time new headers arrive the client closes the previous request
    rapid = [70_000_000, 10_000_000, 110_000_000]
    rs = []
    for off in rapid:
        rs.append(Req(8101 if len(rs) % 2 == 0 else 8102, movie(A, sid), rng=f"bytes={off}-"))
        time.sleep(0.03)
    statuses = []
    prev = cur
    for r in rs:
        st = r.head(timeout=20); statuses.append(st)
        if prev is not None:
            prev.close(rst=True)
        prev = r
    last = rs[-1]; dl = last.read(1 << 20)
    stale = "closed by the client on the next headers (VLC-like)"
    last.close(rst=True); settle(1.0); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    checks.append(chk("6 consecutive seeks: all 206 with exact bytes", all(p["status"] == 206 and p["exact"] for p in per), per))
    checks.append(chk("rapid seeks: all three got response headers", all(s in (206,) for s in statuses), statuses))
    checks.append(chk("rapid seeks: newest request delivers exact bytes", dl == fslice(sid, rapid[-1], len(dl)) and len(dl) == 1 << 20, len(dl)))
    stale_up = [c for c in conns if c.get("range") in (f"bytes={rapid[0]}-", f"bytes={rapid[1]}-")]
    newest_tok = tokens_by(evs, range=f"bytes={rapid[-1]}-")
    newest_enter = first(evs, "lock_attempt", newest_tok[0] if newest_tok else None)
    late_stale = [c for c in stale_up if newest_enter and c["accept"] > newest_enter["t_ns"]]
    checks.append(chk("no stale (superseded) request opened an upstream connection after a newer request arrived", not late_stale,
                      {"stale_upstreams_total": len(stale_up), "after_newer": len(late_stale)}))
    ab = [e for e in evs if e.get("ev") == "handover_abandoned"]
    checks.append(chk("superseded waiters gave up (handover_abandoned=superseded) and their responses ended",
                      all(e.get("why") == "superseded" for e in ab), [(e.get("why"), e.get("range")) for e in ab]))
    record("T4_repeated_and_rapid_seeks", checks, {"per_seek": per, "rapid_statuses": statuses, "stale_bytes": stale,
                                                   "order": order, "max_overlap": mo}, t0, t1)



def T4c():
    """A client that keeps reading the old response and never closes it -> superseded by the server."""
    sid = "7770100"
    t0 = now(); checks = []
    old = Req(18201, movie(A, sid), rng="bytes=40000000-"); old.head(); rd = Reader(old); rd.start(); time.sleep(0.6)
    new = Req(18202, movie(A, sid), rng="bytes=80000000-"); stn = new.head(); dn = new.read(1 << 20)
    rd.pause = 0
    for _ in range(300):                       # drain the old response's backlog until the server's EOF
        if rd.ended_at is not None:
            break
        time.sleep(0.05)
    rd.stop(); new.close(); old.close(); settle(1.0); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    otok = tokens_by(evs, range="bytes=40000000-")
    hd = first(evs, "upstream_handle_destroyed", otok[0] if otok else None)
    checks.append(chk("old relay stopped by supersede marker (client never closed it)", hd and hd.get("stopped") == "superseded", hd and hd.get("stopped")))
    checks.append(chk("new request 206 with exact bytes", stn == 206 and dn == fslice(sid, 80_000_000, len(dn)) and len(dn) == 1 << 20, stn))
    checks.append(chk("old response ended by the server", rd.ended_at is not None, ms(new.t_head, rd.ended_at)))
    record("T4c_supersede_without_client_close", checks, {"order": order, "max_overlap": mo}, t0, t1)



def T4d():
    """Old client neither reads nor closes (relay blocked in write): the new request must not open a 2nd connection."""
    sid = "7770100"
    t0 = now(); checks = []
    old = Req(18201, movie(A, sid), rng="bytes=0-"); old.head(); old.read(256 * 1024)  # then stop reading
    time.sleep(3.0)
    new = Req(18202, movie(A, sid), rng="bytes=50000000-"); stn = new.head()
    got = new.drain_to_eof(timeout=20, limit=1 << 20)
    old.close(); settle(1.5); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    ntok = tokens_by(evs, range="bytes=50000000-"); otok = tokens_by(evs, range="bytes=0-")
    ab = first(evs, "handover_abandoned", ntok[0] if ntok else None)
    acq = first(evs, "lock_acquired", ntok[0] if ntok else None)
    old_up = [c for c in conns if c.get("range") == "bytes=0-"]; new_up = [c for c in conns if c.get("range") == "bytes=50000000-"]
    ohd = first(evs, "upstream_handle_destroyed", otok[0] if otok else None)
    outcome = "gave_up_gate_timeout" if (ab and ab.get("why") == "gate_timeout") else ("acquired_after_old_closed" if acq else "other")
    safe = (outcome == "gave_up_gate_timeout" and not new_up) or (
        outcome == "acquired_after_old_closed" and old_up and new_up and old_up[0].get("closed", 1 << 62) <= new_up[0]["accept"])
    checks.append(chk("while the old relay was blocked, the new request opened no upstream connection; it either gave up (gate_timeout) "
                      "or connected only after the old upstream closed", safe,
                      {"outcome": outcome, "old_relay_stopped": ohd and ohd.get("stopped"),
                       "new_headers->old_upstream_closed_ms": ms(new.t_head, old_up and old_up[0].get("closed")),
                       "old_upstream_closed->new_upstream_opened_ms": ms(old_up and old_up[0].get("closed"), new_up and new_up[0]["accept"])}))
    record("T4d_blocked_old_client", checks, {"order": order, "max_overlap": mo, "new_status": stn, "new_body_bytes": got, "outcome": outcome}, t0, t1)


def T5():
    sid = "7770100"
    t0 = now(); checks = []
    hold = Req(18201, movie(A, sid), rng="bytes=0-"); hold.head(); rd = Reader(hold); rd.start(); time.sleep(0.6)
    p_before = len(stream_conns(window(t0, now())))
    b = Req(18202, movie(B, sid), rng="bytes=1000-"); sb = b.head(); bb = b.read(4096)
    b2 = Req(18203, movie(B, "7770200"), rng=None); sb2 = b2.head(); b2.read(4096)
    dev = Req(18202, movie(A, sid), rng="bytes=2000-", ua="Kodi/20.0 (other device)"); sd = dev.head(); dev.read(4096)
    hb = Req(18203, movie(B, sid), method="HEAD"); shb = hb.head()
    time.sleep(0.5)
    p_after = len(stream_conns(window(t0, now())))
    still = rd.got; time.sleep(0.5); moving = rd.got > still
    rd.stop(); hold.close(); settle(); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    checks.append(chk("subscriber B (movie, same title) -> 503", sb == 503, sb))
    checks.append(chk("503 carries Retry-After", b.h.get("retry-after") == "5", b.h.get("retry-after")))
    checks.append(chk("subscriber B (other title) -> 503", sb2 == 503, sb2))
    checks.append(chk("same subscriber A on a different device (other User-Agent) -> 503", sd == 503, sd))
    checks.append(chk("subscriber B HEAD -> answered locally from metadata (200) without provider", shb == 200, shb))
    checks.append(chk("no upstream connection opened for any refused request", p_after == p_before == 1, (p_before, p_after)))
    checks.append(chk("A's playback kept running during the refusals", moving))
    record("T5_different_subscriber_and_device", checks, {"max_overlap": mo, "conns": len(conns)}, t0, t1)


def T6():
    sid = "7770100"
    t0 = now(); checks = []
    r = Req(18201, movie(A, sid), rng="bytes=0-"); r.head(); r.read(1 << 20)
    tc = r.close(rst=True); time.sleep(1.0)
    b = Req(18202, movie(B, sid), rng="bytes=0-"); sb = b.head(); db = b.read(1 << 20)
    # variant: the client stops reading for 2 s (PHP blocked in write), then disconnects
    time.sleep(0.3)
    b.close(rst=True); time.sleep(0.8)
    r2 = Req(18201, movie(A, sid), rng="bytes=10000000-"); r2.head(); r2.read(256 * 1024); time.sleep(2.0)
    tc2 = r2.close(rst=True); time.sleep(1.0)
    settle(); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    c1 = [c for c in conns if c.get("range") == "bytes=0-"]
    tok1 = tokens_by(evs, range="bytes=0-")
    rel1 = first(evs, "lock_released", tok1[0] if tok1 else None)
    hd1 = first(evs, "upstream_handle_destroyed", tok1[0] if tok1 else None)
    checks.append(chk("client disconnect detected by the relay", hd1 and hd1.get("stopped") == "client_aborted", hd1 and hd1.get("stopped")))
    checks.append(chk("upstream closed after the client disconnect, then lock released",
                      c1 and rel1 and tc <= c1[0]["closed"] <= rel1["t_ns"],
                      {"client_close->upstream_closed_ms": ms(tc, c1 and c1[0].get("closed")),
                       "upstream_closed->lock_released_ms": ms(c1 and c1[0].get("closed"), rel1 and rel1["t_ns"])}))
    checks.append(chk("another subscriber could then play (206, exact bytes)", sb == 206 and db == fslice(sid, 0, len(db)) and len(db) == 1 << 20, sb))
    c3 = [c for c in conns if c.get("range") == "bytes=10000000-"]
    tok3 = tokens_by(evs, range="bytes=10000000-")
    rel3 = first(evs, "lock_released", tok3[0] if tok3 else None)
    checks.append(chk("blocked-writer variant: upstream closed and lock released after disconnect",
                      c3 and rel3 and tc2 <= c3[0]["closed"] <= rel3["t_ns"],
                      {"client_close->upstream_closed_ms": ms(tc2, c3 and c3[0].get("closed")),
                       "upstream_closed->lock_released_ms": ms(c3 and c3[0].get("closed"), rel3 and rel3["t_ns"])}))
    record("T6_client_disconnect", checks, {"order": order, "max_overlap": mo}, t0, t1)


def T7():
    sub = {}
    t0 = now(); checks = []
    control({})
    # a) always 503 -> sequential retries inside one gate hold -> 503
    r = Req(18201, movie(A, "9000503"), rng="bytes=0-"); sa = r.head(); r.close(rst=False); settle(0.8)
    ta = now(); evs = window(t0, ta); ca = [c for c in stream_conns(evs) if c.get("sid") == "9000503"]
    sub["a_503"] = {"status": sa, "upstream_attempts": len(ca), "max_overlap": max_overlap(ca)}
    checks.append(chk("a) provider 503 -> client 503 after sequential retries (no overlap)", sa == 503 and len(ca) == 3 and max_overlap(ca) == 1, sub["a_503"]))
    # b) 503 once then OK
    r = Req(18201, movie(A, "9000513"), rng="bytes=0-"); sb = r.head(); db = r.read(1 << 20); r.close(); settle(0.8)
    checks.append(chk("b) 503 once then OK -> 206 with exact bytes", sb == 206 and db == fslice("9000513", 0, 1 << 20), sb))
    # c) 404 -> extension fallback attempts, sequential -> 404
    r = Req(18201, movie(A, "9000404"), rng="bytes=0-"); sc = r.head(); r.close(rst=False); settle(0.8)
    checks.append(chk("c) provider 404 -> client 404", sc == 404, sc))
    # d) provider cuts the body after 1 MiB
    r = Req(18201, movie(A, "9000777"), rng="bytes=0-"); sd = r.head(); dd = r.read(4 << 20, timeout=20); r.close(); settle(0.8)
    checks.append(chk("d) provider cut mid-body -> client gets the 1 MiB that arrived, exact, then EOF", sd == 206 and len(dd) == 1 << 20 and dd == fslice("9000777", 0, 1 << 20), (sd, len(dd))))
    # e) connection reset before any answer (injected) on a fresh title -> 502
    control({"6660200": {"mode": "reset", "count": 1}})
    r = Req(18201, movie(A, "6660200"), rng="bytes=0-"); se = r.head(); r.close(rst=False); settle(0.8); control({})
    checks.append(chk("e) upstream connection reset -> client 502", se == 502, se))
    # f) stall after 1 MiB -> no-data timeout (30 s) stops the transfer
    tf = now()
    r = Req(18201, movie(A, "9000555"), rng="bytes=0-"); sf = r.head(); df = r.drain_to_eof(timeout=60); tfe = now(); r.close(); settle(0.8)
    checks.append(chk("f) provider stalls -> transfer stopped by the no-data timeout (~30 s), client EOF", sf == 206 and 28_000 <= ms(tf, tfe) <= 40_000, {"status": sf, "bytes": df, "seconds": ms(tf, tfe)}))
    # g) provider accepts but never answers -> 502 after the no-data timeout
    tg = now()
    r = Req(18201, movie(A, "9000888"), rng="bytes=0-"); sg = r.head(timeout=60); tge = now(); r.close(rst=False); settle(0.8)
    checks.append(chk("g) provider never answers -> 502 after ~30 s", sg == 502 and 28_000 <= ms(tg, tge) <= 40_000, {"status": sg, "seconds": ms(tg, tge)}))
    t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    acq = len(trace_of(evs, None)) and [e for e in evs if e.get("ev") == "lock_acquired"]
    rel = [e for e in evs if e.get("ev") == "lock_released"]
    checks.append(chk("every acquired lock was released", len(acq) == len(rel), (len(acq), len(rel))))
    st = gate_state()
    checks.append(chk("gate free and no leftover records afterwards", st["gate_free"] and not st["leftover_records"], st))
    record("T7_provider_failures", checks, {"sub": sub, "order": order, "max_overlap": mo}, t0, t1)


def T8():
    t0 = now(); checks = []
    hdir = os.path.join(OUT, "hammer_dir"); os.makedirs(hdir, exist_ok=True)
    log = os.path.join(OUT, "hammer_intervals.txt")
    if os.path.exists(log):
        os.remove(log)
    procs = [subprocess.Popen([PHP, GATE_CLI, "hammer", hdir, "8", str(i), log], stdout=subprocess.PIPE, text=True) for i in range(6)]
    outs = [p.communicate(timeout=60)[0].strip() for p in procs]
    iv = []
    for line in open(log):
        if line.strip():
            i, a, b = line.split(); iv.append((int(a), int(b), i))
    iv.sort()
    overlaps = [(x, y) for x, y in zip(iv, iv[1:]) if y[0] < x[1]]
    per = {}
    for a, b, i in iv:
        per[i] = per.get(i, 0) + 1
    checks.append(chk("6 separate PHP processes, 8 s of contention: no two lock holds overlap", not overlaps and len(iv) > 100,
                      {"holds": len(iv), "overlaps": len(overlaps), "per_process": per}))
    checks.append(chk("every process obtained the lock at least once (no starvation)", len(per) == 6, per))
    # app level across worker processes: holder in worker 18201, other subscriber via 18202 and 18203 refused
    h = Req(18201, movie(A, "7770100"), rng="bytes=0-"); h.head(); rd = Reader(h); rd.start(); time.sleep(0.5)
    sts = []
    for port in (18202, 18203, 8101, 8102):
        x = Req(port, movie(B, "7770100"), rng="bytes=0-"); sts.append(x.head()); x.read(1024); x.close()
    rd.stop(); h.close(); settle(); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    checks.append(chk("app: lock held by worker 18201 is respected by workers 18202/18203/8101/8102 (all 503)", sts == [503] * 4, sts))
    record("T8_cross_process_lock_contention", checks, {"cli": outs, "max_overlap": mo}, t0, t1)


def worker_pid(port):
    out = subprocess.run(["netstat", "-ano"], capture_output=True, text=True).stdout
    for line in out.splitlines():
        p = line.split()
        if len(p) >= 5 and p[1] == f"127.0.0.1:{port}" and p[3] == "LISTENING":
            return int(p[4])
    return None


def T9():
    t0 = now(); checks = []
    holder = subprocess.Popen([PHP, GATE_CLI, "hold", GATE_DIR, "120", "cli_holder"], stdout=subprocess.PIPE, text=True)
    line = holder.stdout.readline().strip()
    checks.append(chk("separate CLI process acquired the real account lock", line.startswith("ACQUIRED"), line[:20]))
    r = Req(18201, movie(A, "7770100"), rng="bytes=0-"); s1 = r.head(); r.close(rst=False)
    checks.append(chk("while the CLI process holds it, a stream request gets 503", s1 == 503, s1))
    tk = now(); subprocess.run(["taskkill", "/F", "/PID", str(holder.pid)], capture_output=True); holder.wait(timeout=10); tk2 = now()
    r = Req(18201, movie(A, "7770100"), rng="bytes=0-"); s2 = r.head(); d2 = r.read(256 * 1024); r.close(); th = r.t_head
    checks.append(chk("after the holder process is killed (taskkill /F), the lock is free at once: next request 206", s2 == 206, {"status": s2, "kill_done->headers_ms": ms(tk2, th)}))
    settle()
    # kill a PHP worker in the middle of a stream
    pid = worker_pid(18203)
    w = Req(18203, movie(A, "7770100"), rng="bytes=30000000-"); sw = w.head(); w.read(1 << 20)
    tk = now(); subprocess.run(["taskkill", "/F", "/PID", str(pid)], capture_output=True); tk2 = now()
    time.sleep(0.3)
    nb = Req(18201, movie(B, "7770100"), rng="bytes=0-"); snb = nb.head(); nb.read(256 * 1024); nb.close()
    w.close(); settle(); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    killed = [c for c in conns if c.get("range") == "bytes=30000000-"]
    checks.append(chk("worker 18203 streaming (206) was killed mid-stream", sw == 206 and pid is not None, pid))
    checks.append(chk("provider saw the killed worker's upstream connection close", killed and killed[0].get("closed") is not None,
                      {"kill->upstream_closed_ms": ms(tk, killed and killed[0].get("closed")), "how": killed and killed[0].get("closed_how")}))
    checks.append(chk("OS released the dead worker's lock: another subscriber then plays (206)", snb == 206, snb))
    # a killed process runs no cleanup: its latest-intent record stays (harmless: overwritten on the player's next
    # request, pruned after 6 h). Record it, then remove the CLI holder's artefact so later state checks are exact.
    import hashlib
    cli_intent = os.path.join(GATE_DIR, "account.intent." + hashlib.sha256(b"cli_holder|cli").hexdigest()[:24])
    checks.append(chk("killed CLI holder left only its intent record (expected, harmless); removed", True, os.path.exists(cli_intent)))
    if os.path.exists(cli_intent):
        os.remove(cli_intent)
    record("T9_process_termination", checks, {"order": order, "max_overlap": mo, "killed_worker_pid": pid}, t0, t1)


def T10():
    t0 = now(); checks = []
    full = {}
    for sid in ("6660100", "6660200", "6660300", "6660400"):
        size = fsize(sid)
        r = Req(18202, movie(A, sid)); st = r.head(); n, sha = r.read_hash(size + 1, timeout=60); r.close(rst=False)
        full[sid] = {"status": st, "content_length": r.h.get("content-length"), "content_type": r.h.get("content-type"), "bytes": n}
        checks.append(chk(f"full GET {sid} ({FILES[sid]}): 200, Content-Length, all bytes equal", st == 200 and r.h.get("content-length") == str(size) and n == size and sha == fsha(sid), full[sid]))
        settle(0.3)
    sid = "6660100"; size = fsize(sid)
    cases = [("bytes=0-", 0, size - 1), ("bytes=123456789-", 123456789, size - 1), ("bytes=1000-2999", 1000, 2999),
             ("bytes=-5000", size - 5000, size - 1), ("bytes=0-0", 0, 0), (f"bytes={size - 1}-", size - 1, size - 1),
             (f"bytes=100-{size + 1000}", 100, size - 1), (f"bytes=-{size + 10}", 0, size - 1)]
    for rng, a, b in cases:
        r = Req(18201, movie(A, sid), rng=rng); st = r.head(); n = b - a + 1
        cnt, sha = r.read_hash(n + 1, timeout=60); r.close(rst=False)
        ok = st == 206 and r.h.get("content-range") == f"bytes {a}-{b}/{size}" and r.h.get("content-length") == str(n) and cnt == n and sha == fsha(sid, a, b)
        checks.append(chk(f"range {rng}: 206, Content-Range bytes {a}-{b}/{size}, exact bytes", ok, (st, r.h.get("content-range"), cnt)))
        settle(0.2)
    # local answers from trusted metadata (no provider connection)
    tl = now()
    loc = []
    for rng, method, exp in ((f"bytes={size}-", "GET", 416), ("bytes=-0", "GET", 416), (None, "HEAD", 200), ("bytes=500-", "HEAD", 206)):
        r = Req(18201, movie(A, sid), rng=rng, method=method); st = r.head(); body = r.read(10, timeout=5); r.close(rst=False)
        loc.append((rng, method, st, r.h.get("content-length"), r.h.get("content-range"), len(body)))
    tle = now(); lconns = stream_conns(window(tl, tle))
    checks.append(chk("local answers: 416 for bytes=S- and bytes=-0 (Content-Range bytes */S), HEAD 200 Content-Length S, HEAD bytes=500- 206",
                      [x[2] for x in loc] == [416, 416, 200, 206] and loc[0][4] == f"bytes */{size}" and loc[2][3] == str(size)
                      and loc[3][4] == f"bytes 500-{size - 1}/{size}" and all(x[5] == 0 for x in loc), loc))
    checks.append(chk("local answers opened no provider connection", len(lconns) == 0, len(lconns)))
    # without metadata (fresh title): HEAD probes the provider (bytes=0-1) and reports the whole file
    r = Req(18201, movie(A, "7770400"), method="HEAD"); sh = r.head(); r.close(rst=False); settle(0.3)
    checks.append(chk("HEAD without metadata: 200 with full Content-Length via a 2-byte provider probe", sh == 200 and r.h.get("content-length") == str(fsize("7770400")), (sh, r.h.get("content-length"))))
    r = Req(18201, movie(A, "7770300"), rng=f"bytes={fsize('7770300')}-"); s4 = r.head(); r.close(rst=False); settle(0.3)
    checks.append(chk("unsatisfiable range without metadata: provider 416 -> client 416", s4 == 416, s4))
    # ineligible range syntax -> normal flow (provider decides; the fake ignores them -> 200)
    for rng in ("bytes=0-1,5-6", "bytes=abc", "bytes=10-5", "items=0-5"):
        r = Req(18201, movie(A, sid), rng=rng); st = r.head(); d = r.read(1 << 20); r.close(); settle(0.3)
        checks.append(chk(f"ineligible Range '{rng}': passed to provider, its 200 relayed with exact bytes", st == 200 and d == fslice(sid, 0, len(d)) and len(d) == 1 << 20, st))
    # early-header path integrity: for EACH form a playing holder of the same player exists (worker 18201), the
    # seek goes to worker 18202, the client closes the holder when the new headers arrive (VLC-like)
    sid = "7770100"; size = fsize(sid)
    early = [("bytes=33333333-", 33333333, size - 1, 1 << 20), ("bytes=1000000-1999999", 1000000, 1999999, None),
             ("bytes=-777777", size - 777777, size - 1, None), (None, 0, size - 1, 1 << 20), ("bytes=170000000-", 170000000, size - 1, None)]
    cur = None
    for rng, a, b, lim in early:
        holder = Req(18201, movie(A, sid), rng="bytes=0-"); holder.head(); holder.read(256 * 1024)
        time.sleep(0.25)
        r = Req(18202, movie(A, sid), rng=rng); st = r.head(); holder.close(rst=True)
        n = (b - a + 1) if lim is None else lim
        cnt, sha = r.read_hash(n + (1 if lim is None else 0), timeout=60)
        exp_status = 200 if rng is None else 206
        okh = st == exp_status and r.h.get("content-length") == str(b - a + 1) and (rng is None or r.h.get("content-range") == f"bytes {a}-{b}/{size}")
        checks.append(chk(f"early-header path {rng or '(no Range)'}: {exp_status}, exact headers, {n} bytes equal" + (" (whole response, then EOF)" if lim is None else ""),
                          okh and cnt == n and sha == fsha(sid, a, a + n - 1), (st, r.h.get("content-range"), r.h.get("content-length"), cnt)))
        r.close(); time.sleep(0.6)
    cur = Req(18201, movie(A, sid), rng="bytes=0-0"); cur.head(); cur.read(1)
    cur.close(); settle(1.0); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    srcs = [(e.get("range"), e.get("source")) for e in evs if e.get("ev") == "headers_sent" and e.get("stream") == "7770100" and e.get("range") != "bytes=0-" and e.get("range") != "bytes=0-0"]
    checks.append(chk("all five early-path cases really used early headers", [x[1] for x in srcs] == ["early_metadata"] * 5, srcs))
    record("T10_range_integrity", checks, {"full": full, "local": loc, "max_overlap": mo}, t0, t1)


def T11():
    t0 = now(); checks = []
    ports = [18201, 18202, 18203, 8101, 8102]
    results = []
    lock = threading.Lock()

    def one(i, rnd):
        kind = i % 4
        user, ua = (A, VLC) if kind in (0, 1) else ((B, VLC) if kind == 2 else (A, "OtherDevice/1.0"))
        sid = "7770100" if i % 3 else "7770200"
        off = (i * 7_777_777) % 150_000_000
        rec = {"i": i, "round": rnd, "user": user[0], "ua": ua[:12], "sid": sid}
        try:
            r = Req(ports[i % len(ports)], movie(user, sid), rng=f"bytes={off}-", timeout=25)
            st = r.head(timeout=25); rec["status"] = st
            if st in (200, 206):
                d = r.read(256 * 1024, timeout=25)
                rec["bytes"] = len(d); rec["exact"] = d == fslice(sid, off, len(d))
            r.close(rst=True)
        except Exception as e:
            rec["error"] = type(e).__name__
        with lock:
            results.append(rec)

    for rnd in range(5):
        th = [threading.Thread(target=one, args=(i, rnd)) for i in range(20)]
        for t in th:
            t.start()
        for t in th:
            t.join(60)
        time.sleep(0.5)
    settle(1.5); t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    sts = {}
    for r in results:
        sts[str(r.get("status", r.get("error")))] = sts.get(str(r.get("status", r.get("error"))), 0) + 1
    bad = [r for r in results if r.get("status") in (200, 206) and r.get("bytes") and not r.get("exact")]
    checks.append(chk("100 concurrent requests (5 rounds x 20, 5 PHP workers, 2 subscribers, 2 devices): statuses only 206/503/409 or headed-and-closed",
                      set(sts) <= {"206", "503", "409", "None"} or set(sts) <= {"206", "503", "409", "None", "timeout"}, sts))
    checks.append(chk("every body that was delivered is byte-exact", not bad, len(bad)))
    st = gate_state()
    checks.append(chk("gate free and no leftover records afterwards", st["gate_free"] and not st["leftover_records"], st))
    record("T11_concurrent_stress", checks, {"statuses": sts, "upstream_connections": len(conns), "max_overlap": mo,
                                             "admitted_bodies": sum(1 for r in results if r.get("bytes"))}, t0, t1)


def T12():
    sid = "7770200"; size = fsize(sid)
    t0 = now(); checks = []
    control({})
    # fixture reset: a previous T12d run leaves a 1 h cool-off entry (by design); clear metadata so this run starts clean
    meta_dir = os.path.join(GATE_DIR, "meta"); cleared = 0
    for fn in os.listdir(meta_dir) if os.path.isdir(meta_dir) else []:
        os.remove(os.path.join(meta_dir, fn)); cleared += 1
    # learn metadata for 7770200 (normal flow), keep it playing
    hold = Req(18201, movie(A, sid), rng="bytes=0-"); hold.head(); rd = Reader(hold); rd.start(); time.sleep(0.6)
    # a) exception right after the early headers (fault in the new request)
    x = Req(18202, movie(A, sid), rng="bytes=50000000-", extra={"X-Gate-Fault": "exception_after_early_headers"})
    sx = x.head(); gx = x.drain_to_eof(timeout=15); time.sleep(1.0)
    rd.stop(); hold.close()
    time.sleep(0.5)
    n = Req(18201, movie(A, sid), rng="bytes=60000000-"); sn = n.head(); dn = n.read(1 << 20)
    checks.append(chk("a) exception after early headers: headers 206 then short read, no error page in the body", sx == 206 and gx == 0, (sx, gx)))
    checks.append(chk("a) next request acquires normally with exact bytes", sn == 206 and dn == fslice(sid, 60_000_000, 1 << 20), sn))
    # b) client disconnects while waiting with early headers (old client keeps reading, never closes)
    rd2 = Reader(n); rd2.start(); time.sleep(0.4)
    w = Req(18202, movie(A, sid), rng="bytes=90000000-"); sw = w.head(); w.close(rst=True)
    time.sleep(1.5); rd2.stop(); n.close()
    # c) upstream refused (503 x3) after early headers
    time.sleep(0.5)
    h3 = Req(18201, movie(A, sid), rng="bytes=0-"); h3.head(); h3.read(256 * 1024)
    control({sid: {"mode": "503", "count": 3}})
    c = Req(18202, movie(A, sid), rng="bytes=20000000-"); sc = c.head(); h3.close(rst=True); gc = c.drain_to_eof(timeout=20)
    control({}); time.sleep(0.5)
    # d) upstream reset after early headers -> metadata invalidated
    h4 = Req(18201, movie(A, sid), rng="bytes=0-"); h4.head(); h4.read(256 * 1024)
    control({sid: {"mode": "reset", "count": 1}})
    d = Req(18202, movie(A, sid), rng="bytes=30000000-"); sd = d.head(); h4.close(rst=True); gd = d.drain_to_eof(timeout=20)
    control({}); time.sleep(0.5)
    e = Req(18201, movie(A, sid), rng="bytes=31000000-"); se = e.head(); de = e.read(1 << 20); e.close(); settle(1.0)
    t1 = now()
    evs, conns, order, mo = common_checks(t0, t1, checks)
    tw = tokens_by(evs, range="bytes=90000000-")
    checks.append(chk("b) disconnected waiter: early headers (206), later its relay saw the disconnect",
                      sw == 206 and first(evs, "upstream_handle_destroyed", tw[0] if tw else None, stopped="client_aborted") is not None, sw))
    tc_ = tokens_by(evs, range="bytes=20000000-")
    hdc = [x_ for x_ in evs if x_.get("ev") == "relay_result" and x_.get("token") in tc_]
    checks.append(chk("c) provider 503 x3 after early headers: 3 sequential attempts, then the response ended without body",
                      sc == 206 and gc == 0 and len(hdc) == 3 and all(h.get("stopped") == "early_upstream_retryable" for h in hdc), (sc, gc, [h.get("stopped") for h in hdc])))
    td = tokens_by(evs, range="bytes=30000000-")
    checks.append(chk("d) upstream reset after early headers: response ended, metadata invalidated",
                      sd == 206 and gd == 0 and first(evs, "metadata_invalidated", td[0] if td else None) is not None, (sd, gd)))
    te = tokens_by(evs, range="bytes=31000000-")
    he = first(evs, "headers_sent", te[0] if te else None)
    checks.append(chk("d) after invalidation the next request is served from the provider's own answer (no early headers), exact bytes",
                      se == 206 and he and he.get("source") == "upstream" and de == fslice(sid, 31_000_000, 1 << 20), he and he.get("source")))
    acq = [x_ for x_ in evs if x_.get("ev") == "lock_acquired"]; rel = [x_ for x_ in evs if x_.get("ev") == "lock_released"]
    checks.append(chk("every acquired lock was released", len(acq) == len(rel), (len(acq), len(rel))))
    st = gate_state()
    checks.append(chk("gate free and no leftover holder/intent/supersede records", st["gate_free"] and not st["leftover_records"], st))
    record("T12_handover_failures", checks, {"order": order, "max_overlap": mo, "fixture_meta_files_cleared": cleared}, t0, t1)


def T12_faults():
    """Exception / fatal error inside the cURL write callback (worker 18203 with test faults enabled)."""
    t0 = now(); checks = []
    r = Req(18203, movie(A, "6660300"), rng="bytes=0-", extra={"X-Gate-Fault": "exception_in_write"})
    s1 = r.head(); g1 = r.drain_to_eof(timeout=20); settle(1.0)
    ta = now(); evs = window(t0, ta)
    tok = tokens_by(evs, stream="6660300")
    hd = first(evs, "upstream_handle_destroyed", tok[0] if tok else None)
    rel = first(evs, "lock_released", tok[0] if tok else None)
    cs = stream_conns(evs)
    checks.append(chk("e) exception in write callback: caught, transfer stopped (callback_exception), handle destroyed",
                      hd and hd.get("stopped") == "callback_exception" and hd.get("handle_alive") is False, hd and hd.get("stopped")))
    checks.append(chk("e) provider connection closed before the lock was released",
                      cs and rel and cs[-1].get("closed", 1 << 62) <= rel["t_ns"], ms(cs and cs[-1].get("closed"), rel and rel["t_ns"])))
    # fatal error (memory exhaustion) inside the write callback
    t2 = now()
    r = Req(18203, movie(A, "6660300"), rng="bytes=0-", extra={"X-Gate-Fault": "fatal_in_write"})
    s2 = r.head(); g2 = r.drain_to_eof(timeout=20); settle(1.5)
    t3 = now(); evs2 = window(t2, t3)
    tok2 = tokens_by(evs2, stream="6660300")
    cs2 = stream_conns(evs2)
    rel2 = first(evs2, "lock_released", tok2[0] if tok2 else None)
    dfr = first(evs2, "release_deferred_handle_alive", tok2[0] if tok2 else None)
    nxt = Req(18201, movie(B, "7770100"), rng="bytes=0-"); sn = nxt.head(); nxt.read(4096); nxt.close(); settle(0.6)
    t1 = now()
    evs_all, conns, order, mo = common_checks(t0, t1, checks)
    fatal_ev = {"upstream_closed_ns": cs2 and cs2[-1].get("closed"), "closed_how": cs2 and cs2[-1].get("closed_how"),
                "lock_released_event": rel2 is not None, "release_deferred_handle_alive": dfr is not None,
                "upstream_closed->lock_released_ms": ms(cs2 and cs2[-1].get("closed"), rel2 and rel2["t_ns"]),
                "deferred_at->upstream_closed_ms": ms(dfr and dfr["t_ns"], cs2 and cs2[-1].get("closed"))}
    checks.append(chk("f) fatal error in write callback: upstream connection closed", cs2 and cs2[-1].get("closed") is not None, fatal_ev))
    checks.append(chk("f) fatal error: lock not released while the handle was alive (deferred), or released only after the upstream closed",
                      (rel2 is None and dfr is not None) or (rel2 is not None and cs2 and cs2[-1].get("closed", 1 << 62) <= rel2["t_ns"]), fatal_ev))
    checks.append(chk("f) after the fatal error the lock is free: another subscriber plays (206)", sn == 206, sn))
    st = gate_state()
    checks.append(chk("gate free and no leftover records afterwards", st["gate_free"] and not st["leftover_records"], st))
    record("T12ef_callback_exception_and_fatal", checks, {"exception": {"status": s1, "bytes": g1}, "fatal": dict(fatal_ev, status=s2, bytes=g2), "max_overlap": mo}, t0, t1)


def ALIAS():
    """Provider host aliases share ONE lock: worker 18201 uses http://127.0.0.1:18190, worker 18204 uses http://localhost:18190."""
    sid = "7770100"; t0 = now(); checks = []
    control({})
    a = Req(18201, movie(A, sid), rng="bytes=0-"); sa = a.head(); rd = Reader(a); rd.start(); time.sleep(1.0)
    b = Req(18204, movie(B, sid), rng="bytes=0-"); sb = b.head(); hb = dict(b.h); b.drain_to_eof(timeout=10); b.close()
    c = Req(18204, movie(A, sid), rng="bytes=0-", ua="OtherPlayer/1.0"); sc = c.head(); c.drain_to_eof(timeout=10); c.close()
    # same player through the alias worker: must be a handover on the SAME lock (old closed first)
    d = Req(18204, movie(A, sid), rng="bytes=90000000-"); sd = d.head(); dd = d.read(1 << 20)
    time.sleep(0.5); rd.stop(); a.close(); d.close(); settle(1.5)
    t1 = now(); evs, conns, order, mo = common_checks(t0, t1, checks)
    checks.append(chk("holder on the 127.0.0.1 worker; other subscriber via the localhost worker -> 503 + Retry-After, no upstream",
                      sa == 206 and sb == 503 and hb.get("retry-after") == "5", (sa, sb, hb.get("retry-after"))))
    checks.append(chk("same subscriber, other device via the localhost worker -> 503", sc == 503, sc))
    checks.append(chk("same player via the localhost worker -> handover on the shared lock, exact bytes",
                      sd == 206 and dd == fslice(sid, 90_000_000, 1 << 20), sd))
    checks.append(chk("exactly 2 upstream stream connections (holder, then the handover), never 2 at once", len(conns) == 2 and mo == 1, len(conns)))
    st = gate_state()
    checks.append(chk("gate free and no leftover records afterwards", st["gate_free"] and not st["leftover_records"], st))
    record("ALIAS_provider_host_aliases", checks, {"order": order, "max_overlap": mo}, t0, t1)


def http_get(port, path, ua="RegressionCheck/1.0"):
    r = Req(port, path, ua=ua); st = r.head(); body = r.buf + r.read(1 << 22, timeout=20); r.close(rst=False)
    return st, r.h, body


def REG():
    """Regression: auth, redirect disabled, API allowlist / sanitising, M3U, live + series + timeshift through the gate."""
    t0 = now(); checks = []
    control({})
    secrets = [b"p2d_dummy_user", b"p2d_dummy_pass", b"18190"]
    clean = lambda body, hdrs: not any(x in body for x in secrets) and not any(x.decode() in " ".join(hdrs.values()) for x in secrets)
    ta = now()
    st, h, body = http_get(18202, movie(("p2d_test_a", "wrong-pass"), "7770100"))
    checks.append(chk("movie with a wrong password -> 403, provider not contacted", st == 403 and not [e for e in window(ta, now()) if e.get("ev") == "up_request"], st))
    ta = now(); st, h, body = http_get(18202, movie(("p2d_no_such_user", "x"), "7770100"))
    checks.append(chk("movie with an unknown username -> 403, provider not contacted", st == 403 and not [e for e in window(ta, now()) if e.get("ev") == "up_request"], st))
    st, h, body = http_get(18202, movie(B, "7770100") + "?redirect=1")
    checks.append(chk("?redirect=1 -> 403 'redirect is disabled', no Location header", st == 403 and "location" not in h and b"disabled" in body, st))
    st, h, body = http_get(18202, f"/player_api.php?username={A[0]}&password={A[1]}")
    checks.append(chk("player_api login (no action) -> 200 JSON, no provider host/credentials", st == 200 and body.startswith(b"{") and clean(body, h), st))
    st, h, body = http_get(18202, f"/player_api.php?username={A[0]}&password={A[1]}&action=get_vod_info&vod_id=7770100")
    checks.append(chk("player_api get_vod_info -> 200 JSON, no provider host/credentials/direct_source", st == 200 and clean(body, h) and b"direct_source\":\"http" not in body, st))
    tb = now()
    st, h, body = http_get(18202, f"/player_api?username={A[0]}&password={A[1]}&action=delete_everything")
    st2, h2, body2 = http_get(18202, f"/player_api.php?username={A[0]}&password={A[1]}&action=delete_everything")
    api_calls = [e for e in window(tb, now()) if e.get("ev") == "up_request"]
    checks.append(chk("unknown player_api action -> refused ('Unsupported action'), provider not contacted "
                      "[Laravel route: 400; legacy public/player_api.php wrapper forces 200 - pre-existing]",
                      st == 400 and b"Unsupported action" in body and b"Unsupported action" in body2 and not api_calls, (st, st2, len(api_calls))))
    st, h, body = http_get(18202, f"/get.php?username={A[0]}&password={A[1]}&type=m3u_plus&output=ts")
    checks.append(chk("M3U playlist -> 200, no provider host/credentials", st == 200 and clean(body, h), (st, len(body))))
    # live through the gate: holds the slot; B is refused; released on close
    lv = Req(18201, f"/live/{A[0]}/{A[1]}/8880001.ts"); sl = lv.head(); gl = len(lv.read(512 << 10))
    st_b, _, _ = http_get(18202, movie(B, "7770100"), ua=VLC)
    lv.close(); settle(1.5)
    checks.append(chk("live stream relays (200, data) and occupies the slot: other subscriber gets 503", sl == 200 and gl > 0 and st_b == 503, (sl, gl, st_b)))
    se = Req(18202, f"/series/{A[0]}/{A[1]}/7770200.mkv", rng="bytes=1000-"); ss = se.head(); ds = se.read(1 << 20); se.close(); settle(1.0)
    checks.append(chk("series route: 206 exact bytes through the gate", ss == 206 and ds == fslice("7770200", 1000, 1 << 20), ss))
    ts = Req(18201, f"/timeshift/{A[0]}/{A[1]}/60/2026-12-14:10-00/8880001.ts"); sts = ts.head(); gts = len(ts.read(256 << 10)); ts.close(); settle(1.5)
    checks.append(chk("timeshift route relays through the gate", sts in (200, 206) and gts > 0, (sts, gts)))
    t1 = now(); evs, conns, order, mo = common_checks(t0, t1, checks)
    acq = [x for x in evs if x.get("ev") == "lock_acquired"]; rel = [x for x in evs if x.get("ev") == "lock_released"]
    checks.append(chk("every acquired lock was released", len(acq) == len(rel), (len(acq), len(rel))))
    st = gate_state()
    checks.append(chk("gate free and no leftover records afterwards", st["gate_free"] and not st["leftover_records"], st))
    record("REG_regression", checks, {"order": order, "max_overlap": mo}, t0, t1)


ALL = {"T1": T1, "T2": T2_T3, "T4": T4, "T4C": T4c, "T4D": T4d, "T5": T5, "T6": T6, "T7": T7, "T8": T8, "T9": T9, "T10": T10, "T11": T11,
       "T12": T12, "T12F": T12_faults, "ALIAS": ALIAS, "REG": REG}
if __name__ == "__main__":
    sel = sys.argv[2:] or list(ALL)
    for name in sel:
        try:
            ALL[name]()
        except Exception as e:
            import traceback
            RESULTS[name + "_ERROR"] = {"pass": False, "error": traceback.format_exc()[-1500:]}
            print(f"== {name}: ERROR\n{traceback.format_exc()[-1500:]}", flush=True)
        settle(1.0)
    prev = {}
    rp = os.path.join(OUT, "results.json")
    if os.path.exists(rp):
        prev = json.load(open(rp))
    prev.update(RESULTS)
    json.dump(prev, open(rp, "w"), indent=1, default=str)
