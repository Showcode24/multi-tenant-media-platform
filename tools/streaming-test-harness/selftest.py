"""Self-test for the fake Xtream provider (fake_provider.py). Python standard library only; runs in CI.

Starts the fake on a free 127.0.0.1 port with generated media and a small catalogue, then checks the behaviours the
rebuild's Edge tests depend on: account info, catalogue files, byte-exact ranges, 416, fault ids, credential checks
and the per-connection event log. Exit code 0 when every check passes.

Usage: python selftest.py
"""
import hashlib, http.client, json, os, socket, subprocess, sys, tempfile, time

HERE = os.path.dirname(os.path.abspath(__file__))
USER, PASS = "selftest", "selftestpw"   # dummy credentials; the fake accepts only these
results = []


def check(name, ok, **detail):
    results.append(ok)
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  " + json.dumps(detail)), flush=True)


def free_port():
    s = socket.socket(); s.bind(("127.0.0.1", 0)); p = s.getsockname()[1]; s.close(); return p


def get(port, path, headers=None, limit=None):
    c = http.client.HTTPConnection("127.0.0.1", port, timeout=10)
    c.request("GET", path, headers=headers or {})
    r = c.getresponse()
    body = r.read(limit) if limit else r.read()
    c.close()
    return r.status, dict((k.lower(), v) for k, v in r.getheaders()), body


def main():
    work = tempfile.mkdtemp(prefix="fakeprov-")
    media, cat = os.path.join(work, "media"), os.path.join(work, "catalog")
    os.makedirs(media); os.makedirs(cat)
    data = hashlib.sha256(b"seed").digest() * (3 * 1024 * 1024 // 32)   # 3 MiB, deterministic
    with open(os.path.join(media, "7770100.mp4"), "wb") as f:
        f.write(data)
    json.dump([{"category_id": "1", "category_name": "News", "parent_id": 0}], open(os.path.join(cat, "get_live_categories.json"), "w"))
    json.dump({"info": {"name": "Per-id"}, "movie_data": {"stream_id": 7770100}}, open(os.path.join(cat, "get_vod_info__7770100.json"), "w"))
    json.dump([{"stream_id": 1, "category_id": "5"}], open(os.path.join(cat, "get_live_streams__cat5.json"), "w"))
    events = os.path.join(work, "events.jsonl")
    port = free_port()
    proc = subprocess.Popen([sys.executable, "-I", os.path.join(HERE, "fake_provider.py"), str(port), media, events,
                             USER, PASS, "50000000", "-", cat], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    try:
        for _ in range(100):
            try:
                socket.create_connection(("127.0.0.1", port), timeout=0.2).close(); break
            except OSError:
                time.sleep(0.05)
        api = f"/player_api.php?username={USER}&password={PASS}"

        st, _, body = get(port, api)
        info = json.loads(body).get("user_info", {})
        check("account info: active, limit 1", st == 200 and info.get("auth") == 1 and info.get("max_connections") == "1", info=info)
        st, _, body = get(port, "/player_api.php?username=x&password=y")
        check("account info: wrong credentials give auth 0", json.loads(body).get("user_info", {}).get("auth") == 0)

        st, _, body = get(port, api + "&action=get_live_categories")
        check("catalogue file served", json.loads(body)[0]["category_name"] == "News")
        st, _, body = get(port, api + "&action=get_vod_info&vod_id=7770100")
        check("per-id catalogue file served", json.loads(body)["info"].get("name") == "Per-id")
        st, _, body = get(port, api + "&action=get_live_streams&category_id=5")
        check("per-category catalogue file served", json.loads(body) == [{"stream_id": 1, "category_id": "5"}])
        st, _, body = get(port, api + "&action=get_series_categories")
        check("unknown action answers []", body == b"[]")

        base = f"/movie/{USER}/{PASS}"
        st, h, body = get(port, f"{base}/7770100.mp4", {"Range": "bytes=1000-1999"})
        check("range: 206 with exact bytes", st == 206 and body == data[1000:2000]
              and h.get("content-range") == f"bytes 1000-1999/{len(data)}", status=st, cr=h.get("content-range"))
        st, h, body = get(port, f"{base}/7770100.mp4", {"Range": f"bytes={len(data) - 500}-"})
        check("open-ended range to end of file", st == 206 and body == data[-500:], status=st)
        st, h, body = get(port, f"{base}/7770100.mp4")
        check("no range: 200 full file", st == 200 and hashlib.sha256(body).digest() == hashlib.sha256(data).digest()
              and h.get("content-length") == str(len(data)), status=st)
        st, h, _ = get(port, f"{base}/7770100.mp4", {"Range": f"bytes={len(data) + 10}-"})
        check("range past the end: 416", st == 416 and h.get("content-range") == f"bytes */{len(data)}", status=st)
        st, _, _ = get(port, f"{base}/9000999.mp4", {"Range": "bytes=10-20"}, limit=1)
        check("9000999 ignores Range (200)", st == 200, status=st)

        st, _, _ = get(port, f"/movie/{USER}/wrong/7770100.mp4")
        check("stream with wrong credentials: 401", st == 401, status=st)
        st, _, _ = get(port, f"{base}/9000404.mp4")
        check("9000404: 404", st == 404, status=st)
        st, _, _ = get(port, f"{base}/9000503.mp4")
        check("9000503: 503", st == 503, status=st)
        first = get(port, f"{base}/9000513.mp4", limit=1)[0]
        second = get(port, f"{base}/9000513.mp4", limit=1)[0]
        check("9000513: 503 once, then 200", (first, second) == (503, 200), got=[first, second])
        st, h, body = get(port, f"/live/{USER}/{PASS}/8880001.ts", limit=188 * 10)
        check("live: endless MPEG-TS packets", st == 200 and body[:1] == b"\x47", status=st)

        time.sleep(0.3)
        evs = [json.loads(l) for l in open(events)]
        kinds = {e["ev"] for e in evs}
        check("event log records accept, request, response and close",
              {"up_accept", "up_request", "up_response", "up_gone"} <= kinds, kinds=sorted(kinds))
        leaked = [e for e in evs if USER in json.dumps(e) or PASS in json.dumps(e)]
        check("event log never contains the credentials", not leaked, count=len(leaked))
    finally:
        proc.terminate()
        try:
            proc.wait(5)
        except subprocess.TimeoutExpired:
            proc.kill()

    print(f"{sum(results)}/{len(results)} checks passed")
    return 0 if all(results) else 1


if __name__ == "__main__":
    sys.exit(main())
