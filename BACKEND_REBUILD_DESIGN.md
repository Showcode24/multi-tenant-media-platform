# XTREME CABLE: Backend Rebuild Design

| | |
|---|---|
| Status | Draft for review. Nothing in this document is built yet. |
| Date | 2026-12-14 |
| Readers | The project owner and the engineers who build the new backend |
| Based on | The current Laravel backend, the reports from Phase 2B to 2E, the server infrastructure audit, and the multi-provider implementation (`feature/provider-lines`, `MULTI_PROVIDER_IMPLEMENTATION_REPORT.md`) |
| Decisions needed | §15. Open: D1 (technology), D2 (hosting), D4 (provider accounts), D5 (catalogue matching). Decided: D3 MySQL, D6 keep this repository. |

The current system is not going live. This document describes what replaces it. It keeps everything that was proven to work: the connection gate, per-provider limits, failover only before the first byte, encrypted provider accounts and the shared catalogue. It fixes what cannot be fixed inside the current structure.

---

## 1. Why rebuild

Findings from the audits and the work so far. References are in §16.

| # | Problem in the current backend | Consequence |
|---|---|---|
| P1 | Every viewer holds one PHP worker for as long as they watch, often hours. | Concurrent viewers are capped by the PHP worker limit of the host, not by bandwidth. The worker limit on Hostinger shared hosting was never verified (Phase 2D gate P2 is still open). |
| P2 | The connection gate uses OS file locks on one machine. | A second server would double every provider limit. The app cannot scale out safely. |
| P3 | One 2,800-line controller (`XtreamCodeController`) holds authentication, the Xtream API, catalogue, M3U, EPG, streaming, HLS and caching. | Hard to change safely. Most audit findings came from interactions inside this file. |
| P4 | Subscriber **and reseller** passwords are stored in plain text (`raw_password`) next to the hash. The dashboard sends subscriber passwords to the browser. | A database leak or an exposed admin page reveals every login. |
| P5 | Credentials sit in URL paths (`/movie/user/pass/id`), as the Xtream protocol requires. | Web-server access logs, proxies and error reports collect them unless every layer scrubs them. |
| P6 | Infrastructure data is cosmetic: the `servers` table is typed by hand, and the old Stream Sources query failed silently on MySQL. | The dashboard showed health that did not exist. Fixed on the branch; must not come back. |
| P7 | Catalogue and caching are tied to one provider: unscoped cache keys, and local IDs that collided with provider IDs. | Fixed on the branch; the new design keeps the fixes as rules (§6, §8). |
| P8 | The admin panel has no player (Phase 2E §1). Playback testing needs VLC or an IPTV app. | Manual testing is slow; real-provider tests need an approval each time. |
| P9 | Provider traffic is plain HTTP, and provider passwords travel unencrypted to the provider. | Cannot be fixed on our side (the provider decides). It must be documented and contained (§10). |

What works and is carried over as requirements: §3.

## 2. Goals and non-goals

**Goals**

1. Same subscriber experience: IPTV apps (Smarters, TiviMate, XCIPTV, VLC) keep working with the same server URL, usernames, passwords, stream IDs and favourites (§13).
2. Provider limits are never exceeded, on one server or many.
3. Concurrent viewers are limited by bandwidth, not by worker processes.
4. No credential (subscriber, reseller, provider) in logs, API responses, the browser or URLs beyond what the Xtream protocol forces.
5. Several provider accounts with failover, health checks and a shared catalogue, as on `feature/provider-lines`.
6. The master admin and resellers keep all current features (§3.3).
7. Every streaming rule (§3.2) has an automated test against a fake provider before any real-provider test.

**Non-goals for the first release**

- Transcoding, recording, or a CDN of our own. The backend relays provider streams; it does not store media.
- A web or TV player in the admin panel. It can be added later (§14, phase 6).
- Payment-provider changes. Billing keeps today's integrations.
- Changing provider contracts or accounts. That is an operations decision (§15).

## 3. Requirements carried over

### 3.1 Subscriber-facing protocol (must stay compatible)

| Endpoint | Purpose |
|---|---|
| `/player_api.php` (and `/player_api`) | Login and user info; live/VOD/series categories and lists; VOD and series info; short EPG; simple data table. Only allowlisted actions; anything else gets 400 without contacting a provider. |
| `/get.php` | M3U playlist (`type`, `output`) |
| `/xmltv.php` | XMLTV EPG |
| `/live/{u}/{p}/{id}.{ext}` | Live stream (ts or m3u8) |
| `/movie/{u}/{p}/{id}.{ext}`, `/vod/...` | Movie |
| `/series/{u}/{p}/{id}.{ext}` | Series episode |
| `/timeshift/{u}/{p}/{duration}/{start}/{id}.{ext}`, `/timeshift.php`, `/streaming/timeshift.php` | Catch-up |
| `/hls/...` | HLS segments of live playlists |
| The same routes under `/public/...` | Kept for clients configured with that prefix |

Redirects to the provider (`?redirect=1`) stay **off**: they hand the provider's credentials to the player.

### 3.2 Streaming rules (proven in Phase 2D, Phase 2E and the multi-provider run)

| ID | Rule | Proven by |
|---|---|---|
| R1 | A provider account never has more upstream stream connections than its limit, across all servers. | Phase 2D T-tests (one host); multi-provider S1–S4 (one host) |
| R2 | A connection slot is released only after the upstream socket is closed. A release can never let a new connection overlap the old one. | Phase 2D §3.4, multi-provider S3 |
| R3 | A newer request from the same player (a seek or a new title) supersedes its older stream. The old upstream closes **before** the new one opens. | Phase 2D handover tests; Phase 2E real provider with VLC |
| R4 | Another subscriber never supersedes a running stream. When the account is full they are refused (503), or sent to another line. | Phase 2D, multi-provider S2/S4 |
| R5 | Failover to another provider happens only before any header or byte reaches the player. It is bounded (3 lines) with no retry loop. | Multi-provider S8/S9 |
| R6 | A seek (a range not starting at 0, or HEAD) of a title stays on the provider the player started on. | Multi-provider S5 |
| R7 | Range requests are forwarded exactly: 206 and `Content-Range` match the provider. A 416 or a HEAD can be answered from trusted metadata learnt from an earlier real provider answer, without opening a connection. | Phase 2D §5 and §6 (byte-exact comparisons) |
| R8 | A provider that sends nothing for `nodata_seconds` (30) is dropped, and its slot freed. | Phase 2D |
| R9 | A viewer who disconnects closes the upstream immediately. | Phase 2D, multi-provider S3 |
| R10 | Health checks use the account-info API, never a stream slot. Health is set only by real checks. | Multi-provider S0/S7 |
| R11 | Each subscriber's own `max_connections` is enforced separately from the provider limit. | Current backend |
| R12 | HLS segments are served only to the subscriber who opened the playlist, and count against the same provider account. | Stage 1 fix A |

### 3.3 Admin and reseller features (keep)

- **Master console:**
  - subscribers (create, edit, renew, pause, expiry, packages, groups, max connections, line info and M3U links)
  - resellers (accounts, capacity, credits, commissions)
  - credit ledger (issue, transfer, use)
  - packages, user groups (category access)
  - content items (local channels and VOD), categories, EPG schedules
  - provider lines (from `feature/provider-lines`)
  - activity and stream logs, monitoring, analytics
  - integrations (Stripe, PayPal, JazzCash, Easypaisa, SMTP, Telegram, webhooks), billing invoices, support requests, settings
- **Reseller console:**
  - their own subscribers, packages and groups (read), content (read, without source URLs), credits
  - never: provider lines, servers, sources, infrastructure activity, or other resellers' data

## 4. Architecture

```
                          IPTV apps / VLC                         Admin & reseller browsers
                                │                                            │
                     HTTPS :443 │                                            │ HTTPS
              ┌─────────────────┴──────────────────┐              ┌──────────┴──────────┐
              │  Edge (stream relay), N instances   │              │  Admin UI (React)   │
              │  /live /movie /series /timeshift    │              └──────────┬──────────┘
              │  /hls                               │                         │ JSON API
              └──────┬───────────────┬──────────────┘              ┌──────────┴──────────┐
                     │ auth + route  │ leases                      │  Control API         │
                     │ (cached)      │                             │  /player_api /get    │
                     ▼               ▼                             │  /xmltv  /api/*      │
              ┌──────────────┐  ┌──────────┐                       └───┬────────┬────────┘
              │  Control API │  │  Redis   │◄──────────────────────────┘        │
              │  internal    │  │  slots,  │                                    │
              │  /resolve    │  │  intents,│                            ┌───────┴───────┐
              └──────┬───────┘  │  bindings│                            │    MySQL      │
                     │          └──────────┘                            │               │
                     └──────────────────────────────────────────────────┤               │
                                                                        └───────┬───────┘
              ┌──────────────────────────────────────────┐                      │
              │  Workers: health checks, catalogue sync,  │──────────────────────┘
              │  EPG import, session pruning, alerts      │
              └──────────────────────────────────────────┘
                     │ account-info / catalogue API only
                     ▼
              Provider accounts (provider lines)  ◄── stream connections only from the Edge
```

| Component | Responsibility | Why separate |
|---|---|---|
| **Edge** | Authenticates a playback request, picks a line, takes a slot, relays bytes, releases the slot. It holds no business logic beyond streaming. | Long-lived connections need an event-driven runtime where an idle stream costs kilobytes, not a process (P1). It scales out on its own. |
| **Control API** | Xtream `player_api`, M3U and XMLTV; the admin and reseller JSON API; an internal `/resolve` endpoint for the Edge. | Short requests. Business rules live in one place. |
| **Workers** | Health checks, catalogue sync, EPG import, statistics pruning, alerts. | Long jobs off the request path. |
| **Redis** | Connection leases, intents (newest request per player), line bindings, cool-downs, the resolve cache. | Shared state across Edge instances (P2). |
| **Database** | All durable data (§5). | |
| **Admin UI** | The existing React console, adapted to the new API. | Reuse. |

**Request flow for a movie:**

1. The app requests `GET /movie/{u}/{p}/{public_id}.mkv` with `Range: bytes=X-`.
2. The Edge hashes (u, p) and looks up the subscriber in its resolve cache. On a cache miss it calls the Control API `/resolve`, which returns: subscriber status, expiry, max connections, and the candidate lines with each line's provider stream ID and extension. Credentials never travel in this response; the Edge has its own access to the encrypted provider credentials (§10).
3. The Edge checks the subscriber's own connection limit (R11).
4. It orders the candidates: binding, health, cool-down, free slots, least connections, priority, weight (§6.3).
5. For each candidate, it acquires a lease on that line (§6.1). If the line is full it tries the next one. If the player already holds a lease on that line, the handover path applies (§6.2).
6. It connects upstream and streams.
   - On failure before the first byte: release the lease, start a cool-down, try the next candidate (R5).
   - After the first byte: never switch.
7. When the viewer leaves or the stream ends, it closes the upstream socket, then releases the lease (R2). It records a session row asynchronously.

## 5. Data model

MySQL (decided, D3; the same engine as today). Main entities, with changes from today:

| Entity | Key fields | Change from the current backend |
|---|---|---|
| `admins` | email, password hash, 2FA secret (encrypted), role | 2FA added. One `master` role for now. |
| `resellers` | name, email, password hash, capacity, credits, commission, status | **No plain-text password** (P4). Reset by email or by the master. |
| `subscribers` | reseller, username, `line_password` (encrypted, reversible), `password_hash` (for authentication), package, group, status, expires_at, max_connections | Xtream needs the password in URLs and the line-info screen must show it, so it stays reversible, but **encrypted**, and is shown only on explicit "reveal" with an audit entry. `raw_password` is gone. |
| `packages`, `user_groups`, `content_categories`, `epg_schedules` | as today | |
| `content_items` | local channels and VOD; `source_url` (encrypted when it carries credentials) | Published IDs stay at 1,900,000,000 + id. |
| `provider_lines` | as on `feature/provider-lines`: encrypted credentials, account fingerprint, max connections, priority, weight, enabled, health fields, provider-reported limit and expiry | Same design. Credentials use envelope encryption with a rotatable key (§10). |
| `catalog_items`, `catalog_item_sources` | as on `feature/provider-lines` | Adds `manual_override` (an admin can pin or split a mapping, D5) and optional external IDs (TMDB) for matching. |
| `stream_sessions` | as on `feature/provider-lines` | Written asynchronously by the Edge (batched). Kept small by the daily prune; MySQL range partitioning by month can be added if the table grows. |
| `credit_transactions`, `billing_invoices`, `support_requests`, `console_integrations` (secrets encrypted), `console_settings` | as today | Integration secrets encrypted at rest. |
| `audit_log` | actor, action, entity, before/after (credentials replaced by `[changed]`), ip, time | Replaces `activity_logs` for security events. Append-only. |

**Public ID ranges (unchanged, so apps keep working):**
- provider IDs of the primary line: below 1,500,000,000
- secondary-only catalogue titles: 1,500,000,000 and up
- local items: 1,900,000,000 + id
- all below 2^31

**Not stored:** media, or provider responses beyond catalogue metadata.

## 6. Streaming design

### 6.1 Connection leases (replaces file locks; rules R1 and R2)

Each provider line has a Redis sorted set `lease:{line}`. Each member is a lease token, and its score is the lease's expiry time.

- **Acquire** (one Lua script, atomic):
  1. Remove entries whose expiry has passed.
  2. If the count is below `max_connections`, add the token with expiry now + 15 s and succeed.
  3. Otherwise fail.

  The script also reads `max_connections` from `line:{id}:max`, so a lowered limit applies to new admissions at once.
- **Heartbeat:** every 5 s while streaming, the Edge extends its lease to now + 15 s, but only if its token is still present.
- **Fencing:** if the heartbeat fails, because the lease is gone or Redis cannot be reached for more than 10 s, the Edge **stops the stream** and closes the upstream. A stream is never kept without a lease; otherwise a Redis outage could let new viewers in while old streams still run.
- **Release:** after the upstream socket is closed (R2), remove the token.
- **Crash:** if an Edge process dies, the OS closes its sockets and the provider sees the disconnect. The lease stays for at most 15 s, which can only block admissions, never over-admit. This is the safe direction.
- **Redis down:** no new streams are admitted (fail closed). The Edge returns 503 and an alert fires.

The current design keeps a slot until the cURL handle is gone, proven by a weak reference. The new Edge has the same rule as a code-level invariant: the release function takes the closed connection object as an argument, so it cannot be called while the connection is open. Test: §12, E-R2.

### 6.2 Same-player handover (rules R3 and R4)

- **Player identity:** owner (subscriber or reseller ID) plus a hash of client IP and User-Agent, as in Phase 2D §4. It is not a device identifier; its known limits are kept and documented.
- **Intent:** `intent:{player}` holds the newest request token, written on every new request. An older stream checks it every 250 ms and stops when it is no longer the newest.
- **New request while this player holds a lease on the chosen line:**
  1. Mark the old lease superseded.
  2. Wait up to 10 s, polling every 25 ms, until a slot is free.
  3. Acquire it.
- **Early headers:** with trusted metadata and a single candidate, send the 206 headers at once, so the player closes its previous request. This is the Phase 2D mechanism; it is required for VLC seeks on single-connection accounts (Phase 2E).
- **Another subscriber** never supersedes (R4).
- **Switching lines:** a new request from a player on any line supersedes that player's streams on all lines.

### 6.3 Selection, binding and failover (rules R5 and R6)

The ordering is the same as on `feature/provider-lines`:
1. bound line
2. health (healthy or unknown, then cool-down, then unhealthy)
3. free slots first
4. fewest leases
5. priority
6. weight
7. line ID

- **Binding:** `bind:{player}:{kind}:{public_id}` maps to a line ID, kept for 6 hours. Continuation requests use only the bound line.
- **Failover:** only while nothing has been sent to the player, and only on a connection error, HTTP 0, HTTP 400 or higher except 416, or a stall before data. At most 3 lines.
- **Cool-down:** a provider failure puts the line in a 60 s cool-down. A full line is skipped without a cool-down.
- **Metadata:** early headers and local 416/HEAD answers only when one candidate remains. Metadata is stored per line and title, because sizes differ between providers.

### 6.4 HLS (rule R12)

Instead of today's grant keyed by IP and User-Agent:

1. The Edge rewrites live `.m3u8` playlists.
2. Every segment URL becomes `/hls/{signed token}/{segment path}`. The token is an HMAC over (subscriber, line, origin, expiry of 10 minutes, path prefix).
3. A segment request is valid only with a valid token. It runs under the same lease rules as the playlist's line.

This removes the IP and User-Agent coupling, works behind carrier NAT, and never exposes the provider origin to the player.

### 6.5 Live and timeshift

- Live and timeshift use the live mapping of the catalogue.
- They never get early headers.
- They fail over like movies, before the first byte only.

### 6.6 Series

- **First release:** episodes are served by the primary line only. The provider exposes episodes per series, and they are not mapped across providers (same as today).
- **Later (phase 6):** map episodes by series match plus season and episode number.

## 7. Provider management, health and catalogue

The behaviour of `feature/provider-lines` is the starting point. It is implemented and tested: 123 unit and feature tests, 27 end-to-end checks.

- **Provider lines:**
  - master-only CRUD
  - write-only credentials (masked hint only); a blank field on edit keeps the stored value
  - fingerprint uniqueness, so host aliases are rejected
  - health is not settable by hand
- **Health check:**
  - every 5 minutes, using the account-info API
  - definitive failures (authentication, inactive, expired) mark the line unhealthy at once; transient failures after 2 in a row
  - records the provider-reported limit and expiry
  - alert when the provider-reported `max_connections` is below the configured limit, or the expiry is within 7 days
- **Catalogue sync:**
  - every 6 hours, streaming parse
  - an empty or error answer never deletes mappings
  - primary IDs stay the public IDs; secondary-only titles get their own range
- **Improvements over the branch:**
  - matching by external ID (TMDB/IMDb) when the provider supplies one, before name plus year (D5)
  - admin tools to view, pin, split or merge mappings
  - a category map per line, so a secondary line's categories can be mapped onto the primary's instead of one "More titles" bucket

## 8. Control API

**Xtream endpoints:**
- served from the shared catalogue
- allowlisted actions only
- a final guard blanks any string containing any known provider credential (as today)
- `user_info.password` echoes the password the client sent, never a stored value

**Admin and reseller API:**
- versioned (`/api/v1`), JSON, session cookie with CSRF protection for the browser
- role checks in one place (policy layer), not per controller
- resellers are scoped by `reseller_id` in every query (a query-scope rule), with tests that call every endpoint as a reseller

**Internal `/resolve`:**
- for the Edge only
- authenticated by a shared secret or mTLS
- the response is cached in the Edge for 30 s, and invalidated through Redis pub/sub when a subscriber is paused or deleted, or a line changes

**Rate limits:**
- failed logins per IP and per username on `player_api` and the playback routes
- lock out after repeated failures, with an alert

## 9. Observability

**Metrics:**
- per line: leases in use / limit, admissions refused, failovers by reason, cool-downs, time to first byte, upstream errors by status, bytes out
- per Edge: open streams, heartbeat failures, Redis latency
- per worker: health results, sync counts and duration

**Logs:**
- structured JSON
- request paths **scrubbed** before writing: `/movie/{u}/{p}/` becomes `/movie/{u}/***/`, and query `password=` is removed
- the same scrub is applied to the web server or load balancer access logs, which is a deployment check (§11)

**Alerts:**
- a line unhealthy
- all lines full for more than 5 minutes
- failover rate above a threshold
- Redis unreachable
- a heartbeat-fencing event
- a provider-reported limit below the configured one
- an expiry within 7 days

**Admin UI:** the Provider Lines page (already built) reads these metrics instead of computing them per request.

## 10. Security

| Area | Design |
|---|---|
| Provider credentials | Envelope encryption: a data key per record, encrypted by a master key held outside the database (environment secret or a cloud KMS). Rotating the key re-wraps the data keys; the data is never re-entered. Only the Edge and Workers can decrypt. The Control API never returns credentials. |
| Subscriber passwords | Hash for authentication plus an encrypted copy for display (Xtream protocol requirement). "Reveal" is audited. Never in list responses or logs. |
| Admin and reseller passwords | Hash only (fixes P4). 2FA for admins; optional for resellers. |
| Transport | HTTPS for players and the admin. Provider traffic stays HTTP if the provider offers nothing else (P9): documented, and HTTPS used when the provider supports it (a line setting). |
| URLs with credentials | Unavoidable for Xtream clients. Scrubbed in every log layer (§9). No redirects to providers. The HLS origin is hidden behind signed tokens (§6.4). |
| Isolation | Resellers see only their own data. Infrastructure endpoints are master-only. Automated tests call every endpoint as a reseller and as an anonymous user. |
| Secrets in the repository | This repository is kept (D6). Local, git-ignored deploy and debug scripts held hosting, FTP, VPS and database credentials and seed passwords in plain text; one tracked file (`test_login.php`) held a test admin login. All of them now read from an unused, git-ignored env file (`.env.legacy-credentials`), and secret scanning runs in CI. A check of the full git history (2026-12-14) found none of those values in any commit, so no history rewrite is needed. **Before any launch**, rotate them anyway (they sat in plain text on developer machines and may have been uploaded with the scripts), also delete the Account 1 `.env` backup, and rotate the provider credentials (open item from Phase 2D). |
| Dependencies | Pinned. Vulnerability scan in CI. |

## 11. Deployment and capacity

- **Hosting (D2):**
  - The Edge must run on a VPS or cloud VM, not shared hosting: it holds many long connections and needs control of the web server and its logs.
  - The Control API and Workers can share that machine at first.
  - Redis and the database: managed services, or on the same VM for the first release.
- **First topology:** 1 VM running Edge, Control API, Workers and Redis, plus a managed database. The design is multi-Edge from day one, so a second Edge needs no code change: put both behind a load balancer, which must not buffer responses.
- **Bandwidth:** every byte a viewer watches passes through the Edge twice, once in from the provider and once out to the viewer. Egress per month ≈ concurrent viewers × average bitrate × viewing hours. For example, 100 concurrent viewers at 5 Mbit/s is 500 Mbit/s sustained. Hosting must be sized and priced on egress; this is the main running cost.
- **Provider limits:** total concurrent viewers can never exceed the sum of the line limits. Adding viewers means adding provider accounts, not servers.
- **Deployment checks:**
  - the access-log scrub is active (test request, then grep the log)
  - response buffering is off at every proxy (time to first byte under 1 s against the fake provider)
  - idle timeouts are at least 30 s
  - the Redis fencing test passes (§12)

## 12. Testing strategy

**1. Unit tests:** selection order, lease script behaviour (with a real Redis in CI), range resolution, metadata trust, matching, the JSON stream parser, log scrubbing.

**2. Contract tests:** recorded Xtream responses (made-up values) for every `player_api` action, M3U and XMLTV. Responses are compared with the current backend's output for the same data. This is the compatibility guarantee for §3.1.

**3. End-to-end with fake providers.** `tools/streaming-test-harness/fake_provider.py` (already in this repository) runs in CI. Required scenarios:

| ID | Scenario |
|---|---|
| E-S0 to E-S12 | The 27 checks from the multi-provider run |
| Phase 2D | The handover and crash tests |

New scenarios:

| ID | Scenario |
|---|---|
| E-R1 | Two Edge instances, one line with limit 1: never 2 upstream connections, under 200 interleaved requests |
| E-R2 | Kill an Edge process mid-stream: provider socket closed, lease gone within 15 s, nothing over-admitted |
| E-R3 | Redis stopped mid-stream: streams stop within the fencing window; new requests get 503; recovery after Redis returns |
| E-R4 | Lower a line's limit while streams run: no new admission above the new limit |
| E-R5 | HLS token expired, tampered, or replayed by another subscriber: refused |
| E-R6 | No credential in any log after the full suite (automated grep for the test passwords) |
| E-R7 | 500 concurrent slow viewers on one Edge: memory and CPU recorded (sizing input, not a load test of providers) |

**4. Real-provider gates.** Each needs explicit approval; they are never part of CI.

| Gate | Check |
|---|---|
| P3 | How the provider counts connections. Repeat Phase 2E on the new Edge with VLC: cold play, forward seek, backward seek. |
| P2 | Staging on the chosen host: buffering, timeouts and log scrubbing. |

**5. Migration rehearsal:** import a copy of production data into staging, then check that every subscriber can log in with an unchanged app configuration (§13).

## 13. Migration from the current system

**Goal:** subscribers change nothing in their apps.

1. **Freeze the schema mapping.** Map every current table to the new model (§5).
2. **Export and transform, in a script that runs again cleanly:**
   - subscribers: username kept; the password taken from `raw_password` into the encrypted `line_password` plus a fresh hash; then `raw_password` is discarded
   - resellers: re-hash from the existing hash; reseller plain-text passwords are **not** carried over
   - credits, packages, groups, content (keep IDs so published local IDs stay the same), categories, EPG, invoices, support
   - provider lines and the catalogue: from the branch tables, if the branch was deployed; otherwise entered fresh
3. **Keep public stream IDs.** The primary line's catalogue IDs and the local-ID range stay the same, so favourites and M3U files keep working. M3U files with raw local IDs from before the Stage 1 fix must be downloaded again (same as today).
4. **Cutover:**
   1. Lower the DNS TTL 48 hours ahead.
   2. Put the old system in read-only mode for admins.
   3. Run the final export and import.
   4. Switch DNS.
   5. Keep the old system running, without provider access, for rollback.
5. **Rollback:** switch DNS back. Data changed after the cutover (new subscribers, renewals) is exported back by the same script in reverse; this is rehearsed in staging.
6. **Avoid a double provider use during cutover.** The old and new systems must never stream at the same time with the same provider accounts. Disable streaming on the old system before DNS points to the new one.

## 14. Delivery phases

| Phase | Content | Exit criteria |
|---|---|---|
| 0 | Remaining decisions (D1, D2, D4, D5). CI in this repository with secret scanning, the fake-provider harness and contract-test fixtures. Rotate the credentials that appeared in the repository history. | Decisions recorded; harness runs in CI |
| 1 | Data model and migrations; Control API for auth, subscribers, resellers, credits, packages, groups and categories; the admin UI connected to it | Admin and reseller features at parity (§3.3), with isolation tests passing |
| 2 | Edge, single line: leases, handover, ranges, metadata, live, timeshift, scrubbing | Phase 2D scenarios plus E-R2, E-R3 and E-R6 pass |
| 3 | Provider lines, selection, failover, binding, health, catalogue sync, signed HLS | Multi-provider scenarios E-S0 to E-S12 plus E-R1, E-R4 and E-R5 pass |
| 4 | `player_api`, M3U and XMLTV from the shared catalogue; contract tests against the current backend | Contract tests pass |
| 5 | Staging on the chosen host; real-provider gates P2 and P3 (with approval); migration rehearsal | Gates pass; rehearsal passes |
| 6 | Cutover. Later: series mapping, a player in the admin panel, manual mapping tools, more alerts | — |

## 15. Decisions needed

| # | Decision | Options | Recommendation |
|---|---|---|---|
| D1 | Technology | (a) Laravel for the Control API and Workers + **Go** for the Edge; (b) everything in Go; (c) everything in Node.js | **(a).** Laravel keeps the current team knowledge and much of the admin logic, in this repository. Go handles thousands of long streams per instance with little memory, and has mature Redis and HTTP clients. Under (b) or (c) the admin logic is rewritten too. |
| D2 | Hosting | Shared hosting (Hostinger) / VPS / cloud VM with a managed database and Redis | A **VPS or cloud VM** for the Edge (required, §11). Choose by egress price. |
| D3 | Database | — | **Decided: MySQL** (2026-12-14). All migrations are tested on MySQL; the current suite already runs on MySQL 9.7.4. |
| D4 | Which provider accounts, and their limits | — | Operations decision; not decided in code. Account 2 is not assumed to be the default. |
| D5 | Catalogue matching | Name and year only / external IDs when available / manual mapping tools | External IDs first, then name and year, plus manual override |
| D6 | Repository | — | **Decided: keep this repository** (2026-12-14). Credentials in scripts move to an untracked, unused env file. The git history check found none of them in any commit; rotation is still required because they were stored in plain text. |

## 16. References (current repository)

| Document | Where |
|---|---|
| `PHASE_2B_PERFORMANCE_INVESTIGATION.md` | repo root |
| `PHASE_2C_CONNECTION_SAFETY_DESIGN.md` | repo root |
| `PHASE_2C_DESIGN_REVIEW.md` | repo root |
| `PHASE_2C_P1_VLC_HANDOVER_PROOF.md` | repo root |
| `PHASE_2D_IMPLEMENTATION_REPORT.md` | repo root |
| `PHASE_2E_REAL_PROVIDER_VERIFICATION_REPORT.md` | branch `docs/phase-zero-audit` |
| `SERVER_INFRASTRUCTURE_AND_PROVIDER_ROUTING_AUDIT.md` | branch `docs/phase-zero-audit` |
| `MULTI_PROVIDER_IMPLEMENTATION_REPORT.md` | branch `feature/provider-lines` |
| Code | `app/Services/Streaming/`, `app/Services/Providers/`, `tools/streaming-test-harness/` on `feature/provider-lines` |
