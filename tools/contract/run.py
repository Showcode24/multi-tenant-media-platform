"""Subscriber-facing contract test (Xtream player_api, M3U, XMLTV, one ranged movie request).

Starts two local fake providers (tools/streaming-test-harness/fake_provider.py) with the fixture catalogues in
tools/contract/catalog, boots this Laravel app against a throwaway SQLite database and storage folder (checked by
guard.php before anything runs), syncs the shared catalogue, requests every endpoint an IPTV app uses, normalises the
values that change per run (ports, clock times) and compares each response with tools/contract/fixtures/<name>.json.

The fixtures are the contract the rebuilt backend must keep (design §14, phase 4): point --base at the new backend
and the same comparisons apply.

Nothing leaves 127.0.0.1: all other outbound traffic goes to a dead proxy. Only dummy credentials are used.

Usage: python -I tools/contract/run.py [--php PATH] [--update] [--base URL]
  --update   rewrite the fixtures from this run (review the diff before committing)
  --base     test an already running backend instead of starting this app (the fixtures' seed must match)
"""
import argparse, hashlib, http.client, json, os, re, shutil, socket, subprocess, sys, tempfile, time
from urllib.parse import urlsplit

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(os.path.dirname(HERE))
FAKE = os.path.join(REPO, "tools", "streaming-test-harness", "fake_provider.py")
FIXTURES = os.path.join(HERE, "fixtures")
USER, PASS = "viewer", "viewerpw"          # seeded by seed.php
LINES = [("contractone", "contractonepw"), ("contracttwo", "contracttwopw")]
DEAD_PROXY = "http://127.0.0.1:9"

# name -> request path (and optional Range). Order matters only for readability of the report.
REQUESTS = [
    ("auth_info", "/player_api.php?username={u}&password={p}"),
    ("auth_wrong_password", "/player_api.php?username={u}&password=wrong"),
    ("live_categories", "/player_api.php?username={u}&password={p}&action=get_live_categories"),
    ("live_streams", "/player_api.php?username={u}&password={p}&action=get_live_streams"),
    ("live_streams_category_3", "/player_api.php?username={u}&password={p}&action=get_live_streams&category_id=3"),
    ("vod_categories", "/player_api.php?username={u}&password={p}&action=get_vod_categories"),
    ("vod_streams", "/player_api.php?username={u}&password={p}&action=get_vod_streams"),
    ("vod_info_7770100", "/player_api.php?username={u}&password={p}&action=get_vod_info&vod_id=7770100"),
    ("series_categories", "/player_api.php?username={u}&password={p}&action=get_series_categories"),
    ("series", "/player_api.php?username={u}&password={p}&action=get_series"),
    ("series_info_501", "/player_api.php?username={u}&password={p}&action=get_series_info&series_id=501"),
    ("short_epg_8880001", "/player_api.php?username={u}&password={p}&action=get_short_epg&stream_id=8880001"),
    ("simple_data_table_8880001", "/player_api.php?username={u}&password={p}&action=get_simple_data_table&stream_id=8880001"),
    ("m3u_plus", "/get.php?username={u}&password={p}&type=m3u_plus&output=ts"),
    ("xmltv", "/xmltv.php?username={u}&password={p}"),
    ("movie_range_7770100", "/movie/{u}/{p}/7770100.mp4", "bytes=100-1123"),
]
# Keys whose values are clock readings or derived from the clock.
CLOCK_KEYS = {"timestamp_now", "time_now", "created_at", "start", "end", "start_timestamp", "stop_timestamp", "now_playing",
              "has_archive"}
NUMERIC_CLOCK = re.compile(r"^\d{10}$")


def free_port():
    s = socket.socket(); s.bind(("127.0.0.1", 0)); p = s.getsockname()[1]; s.close(); return p


def wait_port(port, seconds=20):
    end = time.time() + seconds
    while time.time() < end:
        try:
            socket.create_connection(("127.0.0.1", port), timeout=0.3).close(); return True
        except OSError:
            time.sleep(0.1)
    return False


def fetch(base, path, rng=None):
    u = urlsplit(base)
    c = http.client.HTTPConnection(u.hostname, u.port, timeout=60)
    headers = {"User-Agent": "VLC/3.0.18 LibVLC/3.0.18"}
    if rng:
        headers["Range"] = rng
    c.request("GET", path, headers=headers)
    r = c.getresponse()
    body = r.read()
    c.close()
    return r.status, {k.lower(): v for k, v in r.getheaders()}, body


def normalise_text(text, ports):
    for name, port in ports.items():
        text = text.replace(f"127.0.0.1:{port}", "{" + name + "}").replace(f"localhost:{port}", "{" + name + "}")
    return text


def normalise_json(value, key=None, ports=None):
    if isinstance(value, dict):
        return {k: normalise_json(v, k, ports) for k, v in value.items()}
    if isinstance(value, list):
        return [normalise_json(v, None, ports) for v in value]
    for name, port in (ports or {}).items():
        if key == "port" and str(value) == str(port):
            return "{" + name + "_port}"
    if key in CLOCK_KEYS and value not in (None, "", 0, "0"):
        return "{clock}"
    if isinstance(value, str) and key in ("start", "end", "stop") and re.match(r"^\d{4}-\d\d-\d\d", value):
        return "{clock}"
    return value


def record(name, status, headers, body, ports):
    ctype = headers.get("content-type", "").split(";")[0].strip()
    rec = {"status": status, "content_type": ctype}
    for h in ("content-range", "accept-ranges"):
        if h in headers:
            rec[h] = headers[h]
    if name.startswith("movie_"):
        rec["body_length"] = len(body)
        rec["body_sha256"] = hashlib.sha256(body).hexdigest()
        return rec
    text = normalise_text(body.decode("utf-8", "replace"), ports)
    try:
        data = json.loads(text)
        if isinstance(data, dict) and isinstance(data.get("epg_listings"), list):
            # EPG listings are generated from the clock: keep their structure, not their values.
            data["epg_listings"] = [{k: (v if k in ("channel_id", "lang") else "{generated}") for k, v in l.items()}
                                    if isinstance(l, dict) else l for l in data["epg_listings"]]
        rec["json"] = normalise_json(data, None, ports)
    except ValueError:
        # XMLTV / M3U: clock times in EPG attributes become {clock}.
        text = re.sub(r'(start|stop)="\d{14} [+-]\d{4}"', r'\1="{clock}"', text)
        text = re.sub(r"\d{1,2}:\d\d [AP]M - \d{1,2}:\d\d [AP]M", "{slot}", text)
        rec["text"] = text.splitlines()
    return rec


def media(dirpath):
    """Deterministic stand-in media (the fake serves bytes; their content is irrelevant to the contract)."""
    os.makedirs(dirpath, exist_ok=True)
    for name, seed in (("7770100.mp4", b"mp4"), ("7770200.mkv", b"mkv"), ("7770300.avi", b"avi")):
        with open(os.path.join(dirpath, name), "wb") as f:
            f.write(hashlib.sha256(seed).digest() * 32768)   # 1 MiB


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--php", default="php")
    ap.add_argument("--update", action="store_true")
    ap.add_argument("--base")
    args = ap.parse_args()

    work = tempfile.mkdtemp(prefix="contract-")
    procs = []
    ports = {}
    try:
        env = dict(os.environ, http_proxy=DEAD_PROXY, https_proxy=DEAD_PROXY, HTTP_PROXY=DEAD_PROXY, HTTPS_PROXY=DEAD_PROXY,
                   ALL_PROXY=DEAD_PROXY, no_proxy="127.0.0.1,localhost", NO_PROXY="127.0.0.1,localhost")
        mdir = os.path.join(work, "media"); media(mdir)
        for i, (u, p) in enumerate(LINES, 1):
            port = free_port(); ports[f"provider{i}"] = port
            procs.append(subprocess.Popen([sys.executable, "-I", FAKE, str(port), mdir, os.path.join(work, f"p{i}.jsonl"), u, p,
                                           "50000000", "-", os.path.join(HERE, "catalog", f"line{i}")],
                                          stdout=subprocess.DEVNULL, stderr=subprocess.STDOUT, env=env))
            if not wait_port(port):
                sys.exit(f"fake provider {i} did not start")

        if args.base:
            base = args.base.rstrip("/")
        else:
            db = os.path.join(work, "contract.sqlite"); open(db, "w").close()
            storage = os.path.join(work, "storage")
            for sub in ("app/public", "framework/cache/data", "framework/sessions", "framework/views", "logs"):
                os.makedirs(os.path.join(storage, sub), exist_ok=True)
            app_port = free_port(); ports["app"] = app_port
            env.update({
                "APP_ENV": "contract", "APP_DEBUG": "false", "APP_URL": f"http://127.0.0.1:{app_port}",
                "APP_KEY": "base64:" + __import__("base64").b64encode(os.urandom(32)).decode(),
                "DB_CONNECTION": "sqlite", "DB_DATABASE": db, "DB_URL": "",
                "CACHE_STORE": "file", "SESSION_DRIVER": "array", "QUEUE_CONNECTION": "sync", "MAIL_MAILER": "array",
                "LOG_CHANNEL": "single", "BROADCAST_CONNECTION": "null", "LARAVEL_STORAGE_PATH": storage,
                "XTREAM_HOST": "", "XTREAM_USERNAME": "", "XTREAM_PASSWORD": "", "XTREAM_DEFAULT_HOST": "",
                "XTREAM_DEFAULT_USERNAME": "", "XTREAM_DEFAULT_PASSWORD": "", "XTREAM_HLS_HOST": "", "XTREAM_ALLOW_REDIRECT": "false",
            })

            def php(*cmd, check=True):
                out = subprocess.run([args.php, *cmd], cwd=REPO, env=env, capture_output=True, text=True, timeout=600)
                if check and out.returncode != 0:
                    sys.exit(f"failed: {cmd[0]} {cmd[1] if len(cmd) > 1 else ''}\n{(out.stdout + out.stderr)[-1500:]}")
                return out.stdout.strip()

            print("guard:", php(os.path.join(HERE, "guard.php"), REPO, db, storage))
            php("artisan", "migrate", "--force")
            print("seed:", php(os.path.join(HERE, "seed.php"), REPO, str(ports["provider1"]), str(ports["provider2"])))
            php("artisan", "providers:sync-catalogue")
            router = os.path.join(REPO, "vendor", "laravel", "framework", "src", "Illuminate", "Foundation", "resources", "server.php")
            procs.append(subprocess.Popen([args.php, "-S", f"127.0.0.1:{app_port}", "-t", os.path.join(REPO, "public"), router],
                                          cwd=os.path.join(REPO, "public"), env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL))
            if not wait_port(app_port):
                sys.exit("app did not start")
            base = f"http://127.0.0.1:{app_port}"

        os.makedirs(FIXTURES, exist_ok=True)
        failures = 0
        for name, path, *rng in REQUESTS:
            status, headers, body = fetch(base, path.format(u=USER, p=PASS), rng[0] if rng else None)
            got = record(name, status, headers, body, ports)
            fpath = os.path.join(FIXTURES, name + ".json")
            if args.update:
                if status >= 500 or re.search(rb"Fatal error|Stack trace:|Whoops|<b>Warning</b>", body):
                    sys.exit(f"refusing to record {name}: the backend answered with an error page (status {status})")
                with open(fpath, "w", encoding="utf-8", newline="\n") as f:
                    json.dump(got, f, indent=1, ensure_ascii=False, sort_keys=True); f.write("\n")
                print("WROTE", name, status)
                continue
            want = json.load(open(fpath, encoding="utf-8")) if os.path.exists(fpath) else None
            if got == want:
                print("PASS", name)
            else:
                failures += 1
                print("FAIL", name, "(no fixture)" if want is None else "")
                if want is not None:
                    for k in sorted(set(got) | set(want)):
                        if got.get(k) != want.get(k):
                            print(f"   {k}: expected {json.dumps(want.get(k))[:300]}\n   {' ' * len(k)}  got      {json.dumps(got.get(k))[:300]}")
        if not args.update:
            print(f"{len(REQUESTS) - failures}/{len(REQUESTS)} contract checks passed")
        return 1 if failures else 0
    finally:
        for p in procs:
            p.terminate()
            try:
                p.wait(5)
            except subprocess.TimeoutExpired:
                p.kill()
        shutil.rmtree(work, ignore_errors=True)


if __name__ == "__main__":
    sys.exit(main())
