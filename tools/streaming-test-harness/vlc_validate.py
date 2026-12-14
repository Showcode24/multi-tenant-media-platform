"""Phase 2D VLC validation. VLC 3.0.16 -> 8105 forwarder (unchanged) -> scratch workers 8101/8102 -> FAKE provider 18190.
Local test media only. Driver events use time.perf_counter_ns() (same QPC timebase as the fake provider and PHP hrtime()).
Usage: vlc_validate.py <out_dir> <stream_id> <ext>
"""
import json, os, socket, subprocess, sys, time

sys.argv = [sys.argv[0], sys.argv[1]] + sys.argv[2:]
OUT_ROOT, SID, EXT = sys.argv[1], sys.argv[2], sys.argv[3]
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
_argv = sys.argv; sys.argv = [_argv[0], OUT_ROOT]
import run_tests as rt  # noqa: E402  (helpers only: window, stream_conns, max_overlap, ordering, gate_state)
sys.argv = _argv

VLC_EXE = r"C:\Program Files\VideoLAN\VLC\vlc.exe"
RC_PORT = 4213
FRONT = 8105
FRONT_TRACE = rt.S + "/diag/front_trace.jsonl"
MODE = os.environ.get("P2D_VLC_MODE", "full")           # full | stop (stop while the upstream download is active)
CONTROL_URL = os.environ.get("P2D_VLC_CONTROL_URL")   # control/baseline only: bypasses app + gate (fake provider directly)
OUT = os.path.join(OUT_ROOT, f"vlc_{SID}_{EXT}" + ("_CONTROL_no_gate" if CONTROL_URL else "") + ("_STOP_RUN" if MODE == "stop" else ""))
os.makedirs(os.path.join(OUT, "snaps"), exist_ok=True)
EVF = open(os.path.join(OUT, "driver_events.jsonl"), "w", buffering=1)
DRV = []


def ev(kind, **kw):
    e = dict(t_ns=time.perf_counter_ns(), ev=kind, src="driver", **kw); DRV.append(e); EVF.write(json.dumps(e) + "\n")


class RC:
    def __init__(self):
        for _ in range(100):
            try:
                self.s = socket.create_connection(("127.0.0.1", RC_PORT), timeout=3); break
            except OSError:
                time.sleep(0.2)
        self.s.settimeout(0.6); time.sleep(0.5); self._drain()

    def _drain(self):
        buf = b""
        try:
            while True:
                d = self.s.recv(65536)
                if not d:
                    break
                buf += d
                if len(d) < 65536:
                    break
        except socket.timeout:
            pass
        return buf.decode(errors="replace").replace("\r", "")

    def cmd(self, c, wait=0.15):
        self.s.sendall((c + "\n").encode()); time.sleep(wait); return self._drain()

    def num(self, c):
        vals = [x.strip("> ").strip() for x in self.cmd(c).splitlines() if x.strip("> ").strip().isdigit()]
        return int(vals[-1]) if vals else None


def snapshot(rc, label):
    d = os.path.join(OUT, "snaps"); before = set(os.listdir(d))
    rc.cmd("snapshot", 0.3)
    for _ in range(20):
        new = set(os.listdir(d)) - before
        if new:
            f = sorted(new)[0]; ev("vlc_snapshot", label=label, file=f, size=os.path.getsize(os.path.join(d, f)), pos=rc.num("get_time")); return f
        time.sleep(0.25)
    ev("vlc_snapshot", label=label, file=None, pos=rc.num("get_time")); return None


def wait_resumed(rc, target, label, limit=30):
    t1 = time.monotonic(); first = None
    while time.monotonic() - t1 < limit:
        p = rc.num("get_time")
        if p is not None and abs(p - target) <= 3:
            if first is None:
                first = p
            elif p > first:
                ev("vlc_playing_again", label=label, pos=p, after_s=round(time.monotonic() - t1, 2)); return True
        time.sleep(0.25)
    ev("vlc_not_resumed", label=label, pos=rc.num("get_time")); return False


def drive():
    url = CONTROL_URL or f"http://127.0.0.1:{FRONT}/movie/{rt.A[0]}/{rt.A[1]}/{SID}.{EXT}"
    vlc = subprocess.Popen([VLC_EXE, "--no-one-instance", "--extraintf=rc", f"--rc-host=127.0.0.1:{RC_PORT}", "--rc-quiet",
                            "--file-logging", f"--logfile={os.path.join(OUT, 'vlc.log')}", "--logmode=text", "--log-verbose=2",
                            f"--snapshot-path={os.path.join(OUT, 'snaps')}", "--snapshot-format=png", "--snapshot-prefix=snap-",
                            "--no-qt-privacy-ask", "--no-video-title-show"])
    ev("vlc_started", pid=vlc.pid)
    rc = RC(); res = {}
    try:
        rc.cmd("add " + url, 0.3); ev("vlc_play_requested", path=f"/movie/<test_a>/{SID}.{EXT}")
        # Timeline origin: some files (e.g. 7770200.mkv) start at a large timestamp. The origin is the first
        # position VLC reports; "started" = played >= 8 s beyond it; seek targets lie inside [origin, length].
        t = time.monotonic(); started = False; origin = None
        while time.monotonic() - t < 60:
            p = rc.num("get_time")
            if p is not None and p > 0 and origin is None and rc.num("is_playing") == 1:
                origin = p
            if p is not None and origin is not None and p >= origin + 8:
                started = True; break
            time.sleep(0.25)
        origin = origin or 0
        L = rc.num("get_length") or 120
        ev("vlc_stable", pos=rc.num("get_time"), length=L, origin=origin, started=started); res["initial_playback"] = started
        res["timeline_origin_s"] = origin; res["length_s"] = L
        snapshot(rc, "start")
        if MODE == "stop":
            time.sleep(3); ev("vlc_pos_before_stop", pos=rc.num("get_time"))
            ev("vlc_stop_sent"); rc.cmd("stop", 0.5); time.sleep(6)
            ev("vlc_after_stop"); rc.cmd("quit", 0.5)
            return res
        # pause / resume
        rc.cmd("pause", 0.2); time.sleep(0.5); p1 = rc.num("get_time"); time.sleep(4); p2 = rc.num("get_time")
        ev("vlc_paused", pos_a=p1, pos_b=p2)
        rc.cmd("pause", 0.2); time.sleep(4); p3 = rc.num("get_time")
        ev("vlc_resumed", pos=p3)
        res["pause_resume"] = p1 is not None and p1 == p2 and p3 is not None and p3 > p2
        plan = [("S1_forward", [0.50]), ("S2_backward", [0.10]), ("S3_forward", [0.80]), ("S4_backward", [0.30]),
                ("S5_rapid", [0.60, 0.15, 0.70])]
        res["seeks"] = {}
        for label, fracs in plan:
            targets = [origin + int((L - origin) * f) for f in fracs]
            for i, tg in enumerate(targets):
                ev("vlc_seek_cmd", label=label, n=i + 1, target_s=tg, from_pos=rc.num("get_time"))
                rc.cmd(f"seek {tg}", 0.05)
                if i < len(targets) - 1:
                    time.sleep(0.3)
            ok = wait_resumed(rc, targets[-1], label, limit=30)
            ev("seek_round_done", label=label, resumed=ok)
            time.sleep(2); snapshot(rc, f"{label}_after_resume"); time.sleep(3)
            pos = rc.num("get_time"); playing = rc.num("is_playing")
            ev("vlc_position_check", label=label, pos=pos, is_playing=playing)
            res["seeks"][label] = {"targets": targets, "resumed": ok, "pos_5s_later": pos, "is_playing": playing}
        # continuation: keep playing 12 s after the last seek
        c1 = rc.num("get_time"); time.sleep(12); c2 = rc.num("get_time")
        ev("vlc_continuation", pos_a=c1, pos_b=c2); res["continuation"] = c1 is not None and c2 is not None and c2 - c1 >= 9
        ev("vlc_stop_sent"); rc.cmd("stop", 0.5); time.sleep(4)
        ev("vlc_after_stop"); rc.cmd("quit", 0.5)
    finally:
        try:
            vlc.wait(10)
        except subprocess.TimeoutExpired:
            vlc.terminate(); ev("vlc_terminated")
        ev("vlc_exited", code=vlc.returncode)
    return res


def front_records(wall0, wall1):
    out = []
    try:
        for line in open(FRONT_TRACE):
            try:
                r = json.loads(line)
            except ValueError:
                continue
            if wall0 - 1 <= r.get("accept_wall", 0) <= wall1 + 1:
                out.append({k: r.get(k) for k in ("id", "worker", "method", "range", "status", "content-range", "bytes", "t_close", "closer")})
    except FileNotFoundError:
        pass
    return out


def main():
    rt.control({})
    st0 = rt.gate_state()
    wall0 = time.time(); t0 = time.perf_counter_ns()
    res = drive()
    time.sleep(2)
    t1 = time.perf_counter_ns(); wall1 = time.time()
    evs = rt.window(t0, t1)
    conns = rt.stream_conns(evs); mo = rt.max_overlap(conns); order = rt.ordering(conns)
    apps = [e for e in evs if e["src"] == "app"]
    acq = [e for e in apps if e["ev"] == "lock_acquired"]; rel = [e for e in apps if e["ev"] == "lock_released"]
    # every provider connection: lock_acquired before accept, lock_released after the provider saw it closed
    per_conn = []
    for c in conns:
        a = max([e for e in acq if e["t_ns"] <= c["accept"]], key=lambda e: e["t_ns"], default=None)
        r = next((e for e in rel if a and e.get("token") == a.get("token")), None)
        per_conn.append({"cid": c["cid"], "range": c.get("range"), "status": c.get("status"),
                         "acquired_before_accept_ms": rt.ms(a and a["t_ns"], c["accept"]),
                         "closed_before_release_ms": rt.ms(c.get("closed"), r and r["t_ns"]),
                         "ok": a is not None and r is not None and c.get("closed") is not None and c["closed"] <= r["t_ns"]})
    stop_t = next((e["t_ns"] for e in DRV if e["ev"] == "vlc_stop_sent"), None)
    open_after_stop = [c["cid"] for c in conns if c.get("closed") is None or (stop_t and c["closed"] > stop_t + 3_000_000_000)]
    last_close = max((c.get("closed") or 0 for c in conns), default=None)
    st1 = rt.gate_state()
    seek_cmds = [e for e in DRV if e["ev"] == "vlc_seek_cmd"]
    for s in seek_cmds:
        s["t_ms"] = rt.ms(t0, s["t_ns"])
    fr = front_records(wall0, wall1)
    if MODE == "stop":
        open_at_stop = [c for c in conns if stop_t and c["accept"] < stop_t and (c.get("closed") is None or c["closed"] > stop_t)]
        checks = [
            rt.chk("initial playback reached >= 8 s", res.get("initial_playback")),
            rt.chk("an upstream download was still active when VLC was stopped", len(open_at_stop) >= 1, [c["cid"] for c in open_at_stop]),
            rt.chk("after stop: every upstream connection closed (within 5 s)", all(c.get("closed") and c["closed"] - stop_t < 5_000_000_000 for c in open_at_stop),
                   [rt.ms(stop_t, c.get("closed")) for c in open_at_stop]),
            rt.chk("each upstream connection: lock acquired before it opened, lock released after it closed", all(p["ok"] for p in per_conn),
                   [(p["acquired_before_accept_ms"], p["closed_before_release_ms"]) for p in per_conn]),
            rt.chk("max simultaneous upstream stream connections = 1", mo == 1, mo),
            rt.chk("locks acquired == locks released", len(acq) == len(rel), (len(acq), len(rel))),
            rt.chk("gate free and no leftover records after stop", st1["gate_free"] and not st1["leftover_records"], st1),
            rt.chk("requests went through the 8105 forwarder to 8101/8102", len(fr) > 0 and all(r["worker"] in (8101, 8102) for r in fr), len(fr)),
        ]
    else:
      checks = [
        rt.chk("initial playback reached >= 8 s", res.get("initial_playback")),
        rt.chk("pause holds position; resume advances", res.get("pause_resume")),
        rt.chk("every seek round resumed playing near its target (forward, backward, rapid)", all(v["resumed"] for v in res.get("seeks", {}).values()),
               {k: (v["targets"], v["resumed"], v["pos_5s_later"]) for k, v in res.get("seeks", {}).items()}),
        rt.chk("playback continued after the last seek (>= 9 s in 12 s)", res.get("continuation")),
        rt.chk("max simultaneous upstream stream connections = 1 (fake-provider TCP records)", mo == 1, mo),
        rt.chk("old upstream closed <= new upstream opened, for every consecutive pair", all(o["ok"] for o in order),
               [o["gap_ms"] for o in order]),
        rt.chk("each upstream connection: lock acquired before it opened, lock released after it closed", all(p["ok"] for p in per_conn), len(per_conn)),
        rt.chk("all upstream requests used the dummy fake credentials", all(c.get("creds_ok") for c in conns), len(conns)),
        rt.chk("after stop: no upstream connection left open", not open_after_stop, open_after_stop),
        rt.chk("locks acquired == locks released", len(acq) == len(rel), (len(acq), len(rel))),
        rt.chk("gate free and no leftover records after stop", st1["gate_free"] and not st1["leftover_records"], st1),
        rt.chk("requests went through the 8105 forwarder to 8101/8102", len(fr) > 0 and all(r["worker"] in (8101, 8102) for r in fr),
               {"front_requests": len(fr), "workers": sorted({r["worker"] for r in fr})}),
    ]
    ok = all(c["ok"] for c in checks)
    summary = {"stream": f"{SID}.{EXT}", "pass": ok, "checks": checks, "gate_before": st0, "upstream_connections": len(conns),
               "max_overlap": mo, "ordering": order, "per_connection": per_conn, "seek_commands": seek_cmds,
               "front_requests": fr, "last_upstream_close_after_stop_ms": rt.ms(stop_t, last_close), "driver": res}
    json.dump(summary, open(os.path.join(OUT, "summary.json"), "w"), indent=1, default=str)
    with open(os.path.join(OUT, "timeline.jsonl"), "w") as f:
        for e in sorted(evs + DRV, key=lambda e: e["t_ns"]):
            f.write(json.dumps(dict(e, t_ms=round((e["t_ns"] - t0) / 1e6, 3))) + "\n")
    print(f"== VLC {SID}.{EXT}: {'PASS' if ok else 'FAIL'}  (upstream connections {len(conns)}, max overlap {mo})")
    for c in checks:
        print(f"   [{'ok' if c['ok'] else 'XX'}] {c['what']}" + (f" -> {c.get('detail')}" if c.get("detail") is not None else ""))


if __name__ == "__main__":
    main()
