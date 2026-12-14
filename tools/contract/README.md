# Subscriber-facing contract test

Records what IPTV apps receive from the backend and checks that it stays the same. This is the compatibility
contract for the backend rebuild (`BACKEND_REBUILD_DESIGN.md` §14, phase 4).

```
python -I tools/contract/run.py [--php PATH]   # compare with fixtures/ (exit 1 on any difference)
python -I tools/contract/run.py --update       # rewrite fixtures/ from this run; review the diff before committing
python -I tools/contract/run.py --base URL     # check another backend that is already running
```

What one run does:

1. Starts two local fake providers (`tools/streaming-test-harness/fake_provider.py`) serving `catalog/line1` and `catalog/line2`.
2. Boots this app with environment overrides: a throwaway SQLite file, a throwaway storage folder, a random `APP_KEY`, and no
   `.env` provider. `guard.php` checks these settings and stops the run if any of them is wrong. The real `.env` database is never touched.
3. Migrates, seeds (`seed.php`: two provider lines, one subscriber, one local channel; dummy credentials only) and syncs
   the shared catalogue.
4. Requests 16 endpoints (`player_api` actions, M3U, XMLTV, one ranged movie request), normalises per-run values
   (ports, clock times, EPG generated from the clock) and compares each with `fixtures/<name>.json`.

Nothing leaves 127.0.0.1: every other outbound request goes to a dead proxy.

Behaviours of the current backend that the fixtures record:

- Secondary-only titles get IDs from 1,500,000,000 in synthetic category 990001.
- The M3U and XMLTV list only local channels.
- Local channels are missing from `get_live_streams` while the shared catalogue is active.

Some of these may be bugs rather than requirements. Decide each one before phase 4, then update the fixture deliberately.
