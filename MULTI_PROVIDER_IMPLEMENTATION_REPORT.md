# XTREME CABLE: Multi-Provider Implementation Report

Date: 2026-12-14
Branch: `feature/provider-lines`. Not pushed, not merged.
Base: `fix/provider-security-routing` (`20b62a1`), which is based on `streaming-gate-phase-2d` (`d1102ae`).

| Commit | Content |
|---|---|
| `20b62a1` (on `fix/provider-security-routing`) | Stage 1: the seven fixes from audit section 10A |
| `67f3da5` | Stage 2: provider lines, per-line gates, selection, failover, shared catalogue, statistics, commands, admin API and UI, tests |
| `15c5a04` | Test harness: the fake provider can serve catalogue files and an account-info answer |
| (this commit) | This report, and a configuration comment |

The main `.env` was **not changed**. No production system, DNS entry or production database was touched. No real IPTV provider was contacted. All playback tests used local fake providers on 127.0.0.1, and every other outbound connection went to a dead proxy.

## Status

| Area | Implemented | Tested successfully | Not tested | Needs production configuration | Needs external infrastructure |
|---|---|---|---|---|---|
| HLS hardening (fix A) | Yes | Feature tests | Real HLS from a provider | — | — |
| MySQL stream-source fix (B) | Yes | SQLite and MySQL 9.7.4 | — | — | — |
| Reseller exposure (C) | Yes | Feature tests | — | — | — |
| Provider-scoped caches (D) | Yes | Feature tests | — | — | — |
| Content ID collision (E) | Yes | Feature tests | Old M3U files on real devices | — | — |
| Provider Lines replace Servers (F) | Yes | API tests; UI builds | UI not exercised in a browser | — | — |
| Provider configuration process (G) | Yes (commands, API, UI) | Tests | — | Choosing and entering the production lines | — |
| Per-line gate with N slots | Yes | Unit tests and 2-provider end-to-end run | Multi-server deployment | — | Redis or another shared lock for more than one server |
| Selection and failover | Yes | Unit, feature and end-to-end tests | — | — | — |
| Shared catalogue | Yes | Feature tests and end-to-end sync | Real provider catalogues (size, naming) | First sync after enabling lines | — |
| Health checks | Yes | Unit, feature and end-to-end tests | Against real providers | — | Cron for the scheduler |
| Session statistics | Yes | End-to-end test | — | — | — |

## 1. Architecture implemented

```
player ──> XtreamCodeController (route: live / movie / series / timeshift / hls)
              │
              ├─ CatalogueService::candidates(kind, public id)
              │     -> one candidate per enabled line that carries the title, with that line's own stream ID
              ├─ ProviderSelector::order(candidates, sticky line)
              │
              └─ proxyStream(candidates)
                    for each candidate (at most failover.max_candidates):
                      StreamAdmission::make("line-<id>", max_connections)  ── per-account OS-lock gate
                      relay through cURL ── on failure BEFORE the first byte: release, cool-down, next line
                                         ── after the first byte: never switch
                      StreamSessionRecorder: one row per attempt
```

- **Provider line:** one provider account (address, username, password, connection limit, priority, weight, enabled). Credentials are encrypted at rest.
- **Precedence:**
  - While at least one line is enabled, lines serve all streaming and catalogues; the `.env` provider is ignored.
  - While none is enabled, the `.env` provider (`XTREAM_*`, else `XTREAM_DEFAULT_*`) works as before, with gate key `account` and limit `XTREAM_MAX_CONNECTIONS` (default 1). Current installations therefore behave as before until a line is enabled.
- **Gate:** the Phase 2D design (OS `flock` locks, intent registry, same-player supersede and handover, lock released only after the cURL handle is gone), now keyed per provider account with N slots.
  - Keys: `line-<id>` (provider line), `account` (`.env` provider), `direct` (a local content URL of no known account).
  - Admission runs under one meta lock for the whole installation.
  - A player that starts a new stream on another line supersedes its stream on the old line.
- **Primary line:** the enabled line that is not unhealthy, ordered by lowest priority number, then highest weight, then lowest ID. Its catalogue IDs are the public IDs apps see, so existing favourites stay valid.

## 2. Database changes and migrations

All three migrations have a working `down()`.

**`2026_12_15_000001_create_provider_lines_table`**
- Table `provider_lines`:
  - `name`, `base_url`
  - `username` and `password` (text, Laravel `encrypted` cast)
  - `account_fingerprint`: unique; HMAC with APP_KEY of the lowercase username and the password
  - `max_connections`, `enabled`, `priority`, `weight`
  - health: `health_status`, `health_latency_ms`, `health_message`, `consecutive_failures`, `last_checked_at`, `last_success_at`, `last_failure_at`
  - what the provider reports: `provider_max_connections`, `provider_active_connections`, `provider_expires_at`
  - `imported_source_url` (encrypted), `notes`
- Adds `stream_sources.provider_line_id`.
- **Data migration:** every Stream Source whose URL carries credentials becomes a **disabled** provider line, and its URL is masked. `down()` restores the original URL exactly, then drops the column and the table.

**`2026_12_15_000002_create_catalog_tables`**
- `catalog_items`: kind, public ID, name, match key, category, container extension, payload, active. Unique on (kind, public ID).
- `catalog_item_sources`: item, line, kind, provider stream ID, extension, last seen. Unique on (line, kind, provider stream ID). Cascades on delete.

**`2026_12_15_000003_create_stream_sessions_table`**
- One row per stream attempt: line, gate key, subscriber, owner type, kind, public and provider stream IDs, attempt number, start, time to first byte, end, bytes, outcome, failure reason, upstream status.

Verified on MySQL 9.7.4 (throwaway database):
1. migrate
2. roll back 3 steps
3. seed one credential source and one clean source
4. migrate again: one disabled line is created and the credential URL is masked; the clean source is unchanged
5. roll back: the original URL is restored exactly and the tables are gone
6. migrate again: same result as step 4

## 3. Security fixes completed

Stage 1 (`20b62a1`), from audit section 10A:

- **A. HLS:**
  - `/hls/*` requires a grant created by an authenticated live request (15-minute sliding window, bound to the client's IP and User-Agent).
  - It re-checks the subscriber or reseller, validates the path (no `..` and no `//`), and runs under the subscriber's identity, so it counts against that account's line.
  - Anonymous callers can no longer hold the stream slot.
  - The grant now also records the line and the playlist's real origin, learned from the provider's final URL. If that line is disabled, segments are refused.
- **B. Stream Sources on MySQL:** the query on a nonexistent `username` column is gone. Stream Sources are no longer used as a provider.
  - The UI and the API refuse source URLs that carry credentials (422).
  - URLs that already carry credentials are shown masked.
  - Existing credential sources are imported as disabled lines (see §2).
- **C. Resellers:**
  - Bootstrap returns no servers, no sources, and no `stream_url`, `streamUrl` or `source` fields on content.
  - Infrastructure activity entries and infrastructure counts are hidden from resellers.
  - All infrastructure APIs, including `provider-lines`, are master-only.
- **D. Caches:**
  - Catalogue caches and files are scoped by a hash of provider host and username.
  - VOD extension caches are scoped the same way.
  - Shared-catalogue listings are versioned.
- **E. ID collision:**
  - Local content items are published as 1,900,000,000 + ID.
  - Secondary-only catalogue titles use 1,500,000,000 and up.
  - Provider IDs never resolve to local items. All IDs stay below 2^31.

Stage 2 additions:

- The `player_api` guard redacts the credentials of **every** known account: all lines and the `.env` provider.
- Credentials are never returned by the API. Responses carry only `username_hint` (for example `se•••r`).
- Health-check and catalogue-sync URLs are never logged. Failure messages are short codes.
- The end-to-end run (S12) scanned the application log and the gate traces for the line passwords and found none.

## 4. Provider management functionality

**Admin console:**
- The *Infrastructure → Provider Lines* page replaces *Servers*.
- Actions: add, edit, enable or disable, check now, delete.
- Each line card shows:
  - health (with cool-down state)
  - latency and last check
  - active/max connections and utilisation
  - priority and weight
  - sessions and failures in the last 24 hours
  - catalogue size
  - the provider's own reported limit and expiry
  - the 20 most recent stream failures
- The *Stream Sources* menu entry was removed; its API stays for compatibility.

**API** (master admin only; resellers get 403):
- `GET/POST /api/provider-lines`
- `GET/PUT/PATCH/DELETE /api/provider-lines/{id}`
- `POST /api/provider-lines/{id}/check`

**Validation:**
- The address must be scheme, host and port only (no path and no user-info).
- A blank username or password on edit keeps the stored value.
- The same account under another host name is rejected (account fingerprint), because it would double the connection limit.
- Health cannot be set by the admin. It changes only from real checks.
- Activity log entries contain no credentials.

**Commands:**

| Command | Purpose |
|---|---|
| `providers:list` | Lines with masked usernames and active connections |
| `providers:health-check [--line=] [--all]` | Account-info request; uses no stream slot |
| `providers:sync-catalogue [--line=] [--kind=]` | Downloads and maps the movie and live catalogues |
| `providers:import-env [--name=] [--max=] [--enable]` | Copies the `.env` provider into a line; **disabled unless `--enable`**; prints no credentials; does not change `.env` |
| `providers:prune-sessions [--days=]` | Deletes old session statistics |

**Schedule** (`routes/console.php`):
- health check every 5 minutes
- catalogue sync every 6 hours (when `XTREAM_CATALOGUE_AUTO_SYNC` is on)
- session pruning daily

## 5. Connection gate implementation

- **Slot files:** `{key}.gate.lock` and `{key}.gate.N.lock` in `XTREAM_GATE_DIR` (default `storage/stream-gate`).
  - `tryAcquire` refuses when the number of locked slot files is already at the limit.
  - Lowering a limit while streams run therefore takes effect without cutting them.
- **Holder records:** one per slot (`{key}.holder.{slot}.json`). Intents and supersede markers are global, so a player's newest request wins across lines.
- **Admission:**
  - A free slot is acquired.
  - When the line is full but this player holds one of its slots, the request waits for the handover (Phase 2D behaviour).
  - Otherwise the request is refused. With another candidate left, the next line is tried instead.
- **Release:** a slot is released only after the cURL handle is destroyed, through `finally` and a shutdown function (idempotent). Tested: locks were free after every end-to-end scenario, including refusals, failover and provider cuts.
- **Health checks** are API requests and never take a stream slot (end-to-end check S7).
- **Scope:** locks are local OS file locks. They work for any number of PHP workers on **one server**. Multi-server locking is **not** implemented (see §11).

## 6. Provider selection and failover behaviour

**Ordering** (`ProviderSelector`), first criterion first:
1. the line this player already uses for this title (sticky, 6 hours)
2. health: healthy or unknown, then cooling down, then unhealthy
3. lines with a free slot before full lines
4. fewer active connections
5. lower priority number
6. higher weight
7. lower line ID

**Continuation requests** (HEAD, or a range starting after byte 0) of a bound title use only the bound line. A seek therefore never reads another provider's file. Tested in S5.

**Failover:**
- Allowed only while **no header or byte has been sent to the player**, and the upstream result is one of:
  - a cURL error
  - HTTP status 0
  - HTTP 400 or higher, except 416
  - a stall before any data
- A full line also moves on to the next candidate, without a cool-down.
- A provider failure puts the line into a 60-second cool-down: deprioritised, not excluded.
- At most `XTREAM_FAILOVER_MAX_CANDIDATES` (3) lines are tried per request. There is no retry loop.
- After the first byte the provider is never switched. The player sees a short read. Tested in S8.

**Other behaviour:**
- With several candidates, early headers from cached metadata are disabled, because file sizes differ between providers. They still apply when one candidate is left.
- The VOD extension fallback (mp4 ↔ mkv) uses each line's own configuration and stream ID.

## 7. Catalogue mapping

- **Primary line:** its titles keep their provider IDs as public IDs.
- **Secondary lines:** their titles are matched to existing titles by normalised name plus year (`CatalogItem::matchKey`). Unmatched titles get a new ID from 1,500,000,001.
- **Listings** (`get_vod_streams`, `get_live_streams`, the M3U live list):
  - built from the shared catalogue once lines are in use and titles of that kind exist; before that, the primary's own catalogue is passed through unchanged
  - only titles carried by an enabled line are listed
  - titles outside the primary's categories go to the synthetic categories 990001 (movies) and 990002 (live)
- `get_vod_info` and the EPG actions are asked from the line that serves the title, using that line's ID. The public ID is kept in the response.
- **Series:** episodes are served by the primary line only. Episode IDs are not mapped across providers.
- **Sync safety:** sync streams large catalogues without decoding them whole. An empty or error answer from a provider never deletes that line's existing mappings: the sync fails instead (tested).

## 8. Admin interface changes

- *Servers* became *Provider Lines* (see §4). The bundle was rebuilt with `npm run build`; both `public/build` and `build` were updated.
- *Stream Sources* was removed from the menu.
- The dashboard's "server health" now comes from provider-line health checks while any line is enabled. Before that, the old Server rows are used. Resellers see zero infrastructure counts.
- Resellers have no Infrastructure menu group, and the API refuses them.

## 9. Tests executed and their results

| Run | Result |
|---|---|
| Baseline, `streaming-gate-phase-2d` (SQLite) | 82/82 |
| Stage 1, SQLite and MySQL 9.7.4 | 93/93 on each |
| **Stage 3, full suite after Stage 2, SQLite** | **123/123** (560 assertions) |
| **Stage 3, full suite after Stage 2, MySQL 9.7.4** | **123/123** (560 assertions) |
| End-to-end, 2 local fake providers + 4 PHP workers of a clean export | **27/27 checks** |
| Migration up/down/up with data, MySQL 9.7.4 | Passed (§2) |

New test files:
- `tests/Unit/Streaming/MultiSlotGateTest.php` (7)
- `tests/Unit/Providers/JsonArrayStreamTest.php` (2)
- `tests/Feature/ProviderLinesTest.php` (21): API, masking, blank-password edit, alias rejection, health not settable, reseller 403, migration import, catalogue mapping and stable IDs, empty-sync safety, merged listing and synthetic category, disabled line, routing for movie/series/live/timeshift, `.env` precedence, guard over all accounts, VOD info translation, selector order, health derivation, unreachable check without leaking the URL, dashboard health

Existing tests changed only where internal shapes changed:
- the holder file is now per slot
- the capture seam records candidate lists
- the two redirect tests now configure a made-up provider, because without one the route answers 404 instead of redirecting to a host-less URL

End-to-end scenarios (the account limit is 1 per line):

| ID | Scenario | Result |
|---|---|---|
| S0 | Health check marks both lines healthy from a real account-info answer and uses no slot. Catalogue sync downloads both providers: shared titles are merged, a provider-two-only title gets 1,500,000,001, `player_api` lists the merged set. | Pass |
| S1 | Two subscribers stream from two providers at the same time, one connection each | Pass |
| S2 | A third viewer gets 503 and no provider connection is opened | Pass |
| S3 | Locks and provider sockets are released when viewers leave | Pass |
| S4 | First viewer of a shared title goes to the primary, the second to the other line (with that line's own ID), the third gets 503 | Pass |
| S5 | A seek continues on the bound line (206, no request to the other provider) | Pass |
| S6 | The same account under a host alias is rejected by the database | Pass |
| S7 | A health check during a full line keeps the line at 1/1 | Pass |
| S8 | Provider cuts after 1 MiB: the player gets a short body and there is no switch | Pass |
| S9 | Provider answers 503 before the first byte: served by the other line; failed line in cool-down; no lock leaked | Pass |
| S10 | Two live viewers of one channel are spread over both lines; locks released | Pass |
| S11 | Every attempt is recorded and finished; the failover attempt is recorded as `failover`/`http_503`; refusals are not recorded as sessions | Pass |
| S12 | No provider password in the application log or gate traces | Pass |

## 10. Tests not executed and why

- **Real providers and real playback (VLC, IPTV apps):** forbidden by the brief. Behaviour against real provider catalogues (size, naming, rate limits) is untested.
- **HLS playlists end to end:** the fake provider serves no HLS. The grant, path validation and line binding are covered by feature tests only.
- **The admin UI in a browser:** the bundle builds, but the page was not clicked through. Visual check recommended.
- **Multi-server locking:** not implemented, so not tested.
- **Load tests:** none were run; the brief named no requirement.
- **Old M3U files and favourites on real devices** after the local-ID change: not tested.

## 11. Known limitations

- **Single host only.** The connection gate uses local OS file locks. Two servers would each allow the full limit. Multi-server deployment needs a shared lock (for example Redis), which is not implemented.
- **Name-based matching** (normalised name plus year) can join different language or cut variants of a title, or miss a title named differently. A wrongly merged title can play another variant on failover.
- **Series episodes and HLS segments are not failed over.** Episodes use the primary line; segments use the line that served the playlist.
- **Direct content URLs** with no provider credentials use the shared `direct` gate (limit `XTREAM_DIRECT_MAX_CONNECTIONS`, default 1).
- **Old M3U files** containing raw local item IDs (from before Stage 1) must be downloaded again.
- **Imported lines start disabled.** An admin must review them, set the real connection limit and enable them.
- **The scheduler needs cron** (`* * * * * php artisan schedule:run`). Without it, there are no automatic health checks or catalogue syncs.
- **Enabling lines on a live system:** streams already running under the `account` gate are not counted against the new line's gate. For a short time the account can carry one stream more than its limit if the `.env` account and the line are the same account. Enable lines during a quiet period.
- **Changing the primary line** (priority, or a disabled or unhealthy primary) changes which provider's category IDs apps see. Public IDs of already-mapped titles stay the same.

## 12. Required environment configuration

No new variable is required: the defaults keep today's behaviour. Optional variables:

| Variable | Default | Meaning |
|---|---|---|
| `XTREAM_MAX_CONNECTIONS` | 1 | Limit of the `.env` provider (only while no line is enabled) |
| `XTREAM_DIRECT_MAX_CONNECTIONS` | 1 | Limit for direct content URLs |
| `XTREAM_FAILOVER_MAX_CANDIDATES` | 3 | Lines tried per request |
| `XTREAM_FAILOVER_COOLDOWN_SECONDS` | 60 | Deprioritisation after a provider failure |
| `XTREAM_STICKY_SECONDS` | 21600 | How long a player and title stay on one line |
| `XTREAM_HEALTH_UNHEALTHY_AFTER` | 2 | Consecutive transient failures before a line is unhealthy |
| `XTREAM_HEALTH_CONNECT_TIMEOUT` / `XTREAM_HEALTH_TIMEOUT` | 8 / 15 | Health-check timeouts (seconds) |
| `XTREAM_CATALOGUE_AUTO_SYNC` | true | Scheduled catalogue sync |
| `XTREAM_CATALOGUE_DOWNLOAD_TIMEOUT` | 600 | Catalogue download timeout (seconds) |
| `XTREAM_SESSIONS_ENABLED` / `XTREAM_SESSIONS_KEEP_DAYS` | true / 30 | Session statistics |
| `XTREAM_GATE_DIR` | `storage/stream-gate` | Lock directory: local disk, outside the web root, never deleted while streams run |

**APP_KEY:** line credentials are encrypted with APP_KEY. If it changes, the lines cannot be decrypted: they are skipped and must be re-entered. Back up APP_KEY with the database.

## 13. Deployment instructions

Not deployed. Steps for when it is approved:

1. Back up the database and `.env`, including APP_KEY.
2. Deploy the branch code, including `build/` and `public/build/`.
3. Run `php artisan migrate --force`. Credential Stream Sources become disabled lines.
4. Make sure cron runs `php artisan schedule:run` every minute.
5. In *Provider Lines*:
   - add each provider account, or run `providers:import-env` to copy the current `.env` provider (it stays disabled);
   - set each account's **real** connection limit (for example 1 for Account 2);
   - set priorities.
6. Run `providers:health-check`, then `providers:sync-catalogue`, and check `providers:list`.
7. Enable the lines during a quiet period (see §11).
8. Watch sessions and failures on the Provider Lines page.

## 14. Rollback instructions

- **Turning lines off:** disable all lines in the UI. Streaming and catalogues go back to the `.env` provider immediately; no deploy is needed.
- **Full rollback:**
  1. `php artisan migrate:rollback --step=3`: removes the session, catalogue and provider-line tables, and restores the original Stream Source URLs.
  2. Deploy the previous code.
  3. Delete leftover lock files for `line-*` keys in the gate directory, only while no stream is running.
- **Data lost by a rollback:** lines added through the UI (not imported from a source), session statistics and catalogue mappings. Back them up first if they matter.

## 15. Remaining production decisions

1. **Which provider accounts become lines**, and with what connection limit and priority. This was deliberately not decided here: production credentials were left unchanged, and Account 2 was **not** made the default.
2. **What to do with the main `.env` provider:** keep it as the fallback, or import it as a line with `providers:import-env`. The audit noted that the main `.env` points to a different account than Account 2. That needs your confirmation before any change.
3. **Whether more than one server will ever run the app.** If so, a shared lock (Redis) must be built first.
4. **Whether name-based matching is acceptable** for your catalogues, or whether some titles need manual mapping (not built).
5. **Merging:** `feature/provider-lines` contains `fix/provider-security-routing`. Merge order and timing into `main` are your decision. Nothing has been pushed.
