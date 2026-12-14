# Streaming test harness (Phase 2D)

Test tools used to validate the one-connection streaming gate. See
`PHASE_2D_IMPLEMENTATION_REPORT.md` in the project root for the results.

They were run from a scratch copy of the app. Every script has that scratch path hardcoded (`S = ...`); change it before reuse.
**Never point them at the real provider.** The workers get fake config through environment variables, plus an
outbound guard (a dead proxy on 127.0.0.1:9) that blocks every non-local request.

| File | Purpose |
|---|---|
| `fake_provider.py` | Fake Xtream provider: local media, throttling, fault modes, logs every TCP connection (`perf_counter_ns`) |
| `start_fake_worker.sh` | Starts a `php -S` worker against the fake provider (dummy credentials, outbound guard, optional test faults) |
| `run_tests.py` | Automated tests T1–T12, ALIAS and REG; writes per-test event logs and `results.json` |
| `vlc_validate.py` | Drives VLC 3.0.16 through the RC interface: seek plan, snapshots, concurrency analysis |
| `check_deferred.py`, `gate_watchfree.php` | Closure check 1: lock release deferred while the cURL handle is still referenced |
| `gate_cli.php` | Holds, hammers and inspects the account lock from separate processes |
| `make_testvideo.py` | Generates the 2-minute MJPEG AVI test pattern (needs Pillow and numpy) |
| `make_mkv.py` | Builds a valid Matroska (V_MJPEG) file from that AVI; no external tools |
| `check_isolation*.php` | Print booleans: effective provider configuration and isolation |
| `add_test_sub_a.php`, `fix_test_sub_hash.php`, `remove_test_subs.php`, `sub_pwformat.php` | Temporary test-subscriber fixtures (dummy passwords only) |

Media files, results and logs are not committed. Regenerate the media with `make_testvideo.py` and `make_mkv.py`.
