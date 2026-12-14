"""Phase 2D closure check 1: the deferred-release path (cURL handle still referenced when the gate is released).
Worker 18201 runs with test faults; X-Gate-Fault: leak_handle_reference keeps an extra reference to the handle.
Usage: check_deferred.py <out_dir>
"""
import json, os, subprocess, sys, time

OUT = sys.argv[1]
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import run_tests as rt  # noqa: E402  (OUT = argv[1])

WATCH_LOG = os.path.join(rt.S, "p2d", "run", "gate_watchfree.jsonl")


def watcher():
    return subprocess.Popen([rt.PHP, os.path.join(HERE, "gate_watchfree.php"), rt.GATE_DIR, "60", WATCH_LOG],
                            stdout=subprocess.PIPE, text=True)


def os_free_events(t0, t1):
    return rt.load(WATCH_LOG, t0, t1)


def variant(label, sid, rng, read_n, close_early):
    rt.control({})
    t0 = rt.now(); checks = []
    w = watcher(); time.sleep(0.8)
    a = rt.Req(18201, rt.movie(rt.A, sid), rng=rng, extra={"X-Gate-Fault": "leak_handle_reference"})
    sa = a.head(); da = a.read(read_n)
    if close_early:
        a.close()                                   # client disconnects mid-stream
    else:
        a.drain_to_eof(timeout=30); a.close(rst=False)
    wout = w.communicate(timeout=70)[0].strip()
    rt.settle(0.3)
    b = rt.Req(18202, rt.movie(rt.B, sid), rng="bytes=5000000-"); sb = b.head(); db = b.read(1 << 20); b.close()
    rt.settle(1.5)
    t1 = rt.now()
    evs, conns, order, mo = rt.common_checks(t0, t1, checks)
    tok_a = (rt.tokens_by(evs, range=rng) or [None])[0]
    tok_b = (rt.tokens_by(evs, range="bytes=5000000-") or [None])[0]
    destroyed = rt.first(evs, "upstream_handle_destroyed", tok_a)
    deferred = [e for e in evs if e["ev"] == "release_deferred_handle_alive" and e.get("token") == tok_a]
    rel_a = rt.first(evs, "lock_released", tok_a)
    free = (os_free_events(t0, t1) or [None])[0]
    acq_b = rt.first(evs, "lock_acquired", tok_b)
    conn_a = next((c for c in conns if c.get("range") == rng), None)
    a_closed = conn_a and (conn_a.get("closed") or conn_a.get("gone"))
    ev = {
        "status_a": sa, "status_b": sb, "watcher": wout,
        "handle_alive_after_unset": destroyed and destroyed.get("handle_alive"), "relay_stopped": destroyed and destroyed.get("stopped"),
        "deferred_at": [d.get("where") for d in deferred], "app_lock_released_event_for_a": rel_a is not None,
        "a_upstream_closed->os_lock_free_ms": rt.ms(a_closed, free and free["t_ns"]),
        "os_lock_free->b_lock_acquired_ms": rt.ms(free and free["t_ns"], acq_b and acq_b["t_ns"]),
        "a_upstream_closed->b_upstream_opened_ms": [o["gap_ms"] for o in order],
    }
    checks += [
        rt.chk(f"{label}: request A delivered exact bytes", sa == 206 and da == rt.fslice(sid, int(rng.split('=')[1].split('-')[0]), len(da)) and len(da) > 0, (sa, len(da))),
        rt.chk(f"{label}: the handle was still alive after the relay dropped its own reference (leak active)", destroyed and destroyed.get("handle_alive") is True, ev["handle_alive_after_unset"]),
        rt.chk(f"{label}: release was deferred in 'finally' (and 'shutdown') while the handle was alive", "finally" in ev["deferred_at"], ev["deferred_at"]),
        rt.chk(f"{label}: the OS lock stayed held until after the provider saw A's upstream connection close",
               free is not None and a_closed is not None and a_closed <= free["t_ns"], ev["a_upstream_closed->os_lock_free_ms"]),
        rt.chk(f"{label}: next request (subscriber B, other worker) acquires after the lock became free: 206, exact bytes",
               sb == 206 and db == rt.fslice(sid, 5_000_000, 1 << 20) and acq_b is not None and free is not None and free["t_ns"] <= acq_b["t_ns"], (sb, ev["os_lock_free->b_lock_acquired_ms"])),
        rt.chk(f"{label}: exactly 2 upstream connections, never overlapping", len(conns) == 2 and mo == 1, (len(conns), mo)),
    ]
    st = rt.gate_state()
    ev["gate_state_after"] = st
    checks.append(rt.chk(f"{label}: gate free afterwards (OS lock)", st["gate_free"], st))
    rt.record(f"CLOSE1_deferred_release_{label}", checks, ev, t0, t1)


if __name__ == "__main__":
    variant("completed", "7770100", "bytes=1000000-2999999", 2_000_000, close_early=False)
    variant("client_disconnect", "7770100", "bytes=20000000-", 1 << 20, close_early=True)
    rp = os.path.join(OUT, "results.json")
    prev = json.load(open(rp)) if os.path.exists(rp) else {}
    prev.update(rt.RESULTS); json.dump(prev, open(rp, "w"), indent=1, default=str)
