# Phase 2C – Design Review and Required Revisions

**Date:** 2026-12-14
**Reviews:** `PHASE_2C_CONNECTION_SAFETY_DESIGN.md` (left unchanged).
**Type:** design revision only. No application code, tests, configuration, environment files or credentials were changed. Nothing was installed. The real provider was not contacted and no playback was started.

**Evidence used:**
- Phase 2B measurements;
- a fresh read-only review of the main-project controller (line numbers below refer to it);
- a read of VLC 3.0.x's HTTP access source (`modules/access/http/file.c`, `resource.c`, `h1conn.c` on the `3.0.x` branch, fetched read-only). The installed VLC is 3.0.16 and uses this module: its log says `using access module "access"`.

Classification labels used throughout:
- **RESOLVED** – resolved by the revised design;
- **PROOF** – requires experimental proof;
- **BUSINESS** – requires a business decision;
- **LIMITATION** – remains an architectural limitation.

---

## 0. Summary of classifications

| # | Issue | Classification |
|---|---|---|
| 1 | Early-header handover (VLC closes the old request after the new headers only) | **PROOF** – strongly supported by VLC source, not yet tested |
| 2 | Admission-control sequence (503 vs early headers vs normal flow) without races | **RESOLVED** (meta-lock protocol, §2); the same-device definition is **BUSINESS** |
| 3 | HTTP Range handling for early headers | **RESOLVED** (§3); multi-range is **LIMITATION** (never answered early) |
| 4 | Every upstream connection accounted for | **RESOLVED** for stream paths (§4). API/catalogue counting is **PROOF**/**BUSINESS**. Redirect mode, other installations and the reseller's own devices are **LIMITATION** unless disabled by policy. `proxyHls` ownership is **PROOF**. |
| 5 | Failure handling (handle destroyed before lock release, exceptions, crashes, stalls, disconnects) | Normal path **RESOLVED**; exception and fatal-shutdown paths **PROOF**; process-exit ordering (microseconds) **LIMITATION** |
| 6 | Production environment (Hostinger PHP/LiteSpeed) | **PROOF** – nothing about it is verified yet |
| 7 | Test plan | **RESOLVED** – T1–T13 preserved, T14–T27 added, exact event-based fake provider and VLC handover harness defined |

**Recommendation in one line:** not ready for full scratch implementation yet. Three short proofs come first (§8); the most important is the VLC headers-only handover experiment.

---

## 1. Early-header handover – **PROOF**

### 1.1 What Phase 2B actually observed
- VLC sent the seek request while keeping the old request open, then closed the old one **0.02 s after the new response's first bytes** arrived.
- In the current relay, **headers and the first body chunk are sent together** (headers are emitted inside the first write callback, [XtreamCodeController.php:1145-1146](app/Http/Controllers/XtreamCodeController.php#L1145-L1146) region of `relayUpstream`). Phase 2B therefore **cannot tell** whether VLC reacted to the headers or to the body.
- The proposed architecture (early headers, gate, supersede) **has not been tested at all**. Nothing in Phase 2B is evidence that it works.

### 1.2 What VLC's source says (read, not tested)
From VLC 3.0.x `modules/access/http/`:
1. **Order in `vlc_http_file_seek()`:** the new request is opened and validated first (`vlc_http_res_open`). Only if it is accepted is the old response destroyed (`vlc_http_msg_destroy(res->response)`). So VLC keeps the old request open until the new answer is accepted – this matches Phase 2B.
2. **Headers only:** `vlc_http_res_open()` checks status, cookies and the validation callback. It reads no body. For HTTP/1.x, `vlc_h1_stream_wait()` reads only the header block. So the new request is accepted **as soon as its headers arrive**.
3. **Accepted statuses on a seek:** `206`, `416`, or a `2xx` when the offset is 0. Anything else is rejected and the old response is kept.
4. **206 validation:** `Content-Range` must be present and parse as `bytes start-end`, **`start` must equal the requested offset**, and `start ≤ end`. A missing `Content-Range` is treated as multipart and rejected.
5. **Old connection teardown:** `vlc_h1_stream_close()` shuts the TCP connection down when the server said `Connection: close`, **or when a known `Content-Length` body was not fully read**. For a chunked body neither condition fires by itself.
6. **Requests VLC sends:** always `Range: bytes=<offset>-` (open-ended), plus `If-Match` (from the old response's ETag) or `If-Unmodified-Since` (from Last-Modified).

**Not verified in source:** the link from `vlc_http_msg_destroy()` to `vlc_h1_stream_close()` is in `message.c`, which was not read. The behaviour of other players is unknown.

**Design consequences, now part of the revised design:**
- **Content-Length:** the old (and every) movie response must carry a `Content-Length`, or `Connection: close`. Otherwise VLC may not close the old connection when it drops it.
- **Early 206 shape:** must be `206` with `Content-Range: bytes N-last/S` where `N` is exactly the requested offset.
- **Validators:** if the cached metadata holds an ETag or Last-Modified that conflicts with the request's `If-Match` / `If-Unmodified-Since`, early headers are not allowed (§3.4).

### 1.3 Exact test that proves `close(A) ≤ accept(B)` (to be run only after approval)
**H1 – VLC behaviour in isolation.** It proves headers-only handover, using local media only and no app.
- A single-process test HTTP server (Python `selectors`, one monotonic clock: `time.monotonic_ns()`) serves a local test file and logs, per TCP connection:
  - `accept`;
  - `request_headers_received` (with the Range);
  - `response_headers_sent`;
  - `first_body_byte_sent`;
  - `peer_closed` (EOF or RST seen by `recv`);
  - `server_closed`.
- For a request whose Range offset is greater than 0 (a seek), the server sends the full `206` headers **and then withholds the body for 5 s**.
- VLC (3.0.16, and the latest 3.0.x) plays the file; a remote-control driver issues 10 seeks (forward and backward).
- **Pass criteria, per seek:** connection A (old) logs `peer_closed` **after** B's `response_headers_sent` and **before** B's `first_body_byte_sent` (which is 5 s later). Expected delay: ≤ 0.5 s.
- **Fail:** A stays open until B's body arrives → the headers-only hypothesis is false, and the design must change (§8).

**H2 – the proposed architecture end to end**, after a scratch implementation:
```
VLC → event-logging front (single process) → 2 app workers → event-logging fake provider (single process)
```
- **Provider side:** for every seek, provider `close(A_up) ≤ accept(B_up)`. Both events are logged by the same process on the same monotonic clock, so the order is exact, not polled.
- **Player side:** the front shows that B's early headers were sent before VLC closed A.
- **Global:** the fake provider's event-sweep maximum concurrency = 1 for the whole session.

---

## 2. Admission-control sequence – **RESOLVED** (definition of "same player": **BUSINESS**)

### 2.1 Required outcomes
| Case | Response |
|---|---|
| Gate **free** | Normal flow: acquire the gate, connect, emit headers **from the provider's answer** (as today). No early headers. |
| Gate held by **another subscriber** (or another device, per policy) | **Genuine `503` + `Retry-After` before any streaming header is sent.** No provider contact. |
| Gate held by the **same player** (seek, probe, item change) | Early headers if eligible (§3); otherwise a bounded wait with no headers, then normal flow or a genuine `503`. |
| Answerable **locally** with trusted metadata (HEAD, unsatisfiable range) | Answered without touching the gate or the provider. |

### 2.2 Race-free protocol
Two OS file locks per provider account, both released automatically by the OS if the process dies:
- **`gate`** – held for the whole life of the upstream connection. This is the guarantee.
- **`meta`** – held only for a few milliseconds while making a decision or changing the holder record. It is never held while waiting or streaming.

The holder record (`{token, owner = subscriber key, fingerprint, stream, kind, pid, started}`) and the supersede marker are small files next to the locks. They are **written only while holding `meta`**. Database cache is not used for this, so the decision and the record are consistent.

```
ADMIT(request):
  if trusted metadata answers it locally (HEAD / 416): answer, return        # no gate, no provider
  lock(meta)
  if try_lock_nb(gate):                                  # gate free
      write holder(me); unlock(meta); NORMAL_FLOW; return
  h = read holder                                        # describes the live gate owner (written under meta)
  if h.owner != me.owner or (policy: h.fingerprint != me.fingerprint):
      unlock(meta); send 503 (no headers sent yet); return
  # same player
  write latest_intent(me.player) = me.token; write supersede(h.token); unlock(meta)
  early = eligible_for_early_headers(request)            # §3
  if early: send early headers + flush
  loop until deadline (e.g. 10 s), every 50 ms:
      lock(meta)
      if latest_intent(me.player) != me.token:          # a newer request from this player
          unlock(meta); close connection (or 503 if no headers sent); return
      if try_lock_nb(gate):
          write holder(me); unlock(meta); RELAY(early); return
      unlock(meta)
  # timeout
  if early: close connection else: send 503
```

```
RELEASE (always, in this order):
  1. destroy the cURL handle (the provider socket closes)
  2. lock(meta); if holder.token == me.token: clear holder and supersede marker
  3. unlock(gate)
  4. unlock(meta)
```

**Why there is no race:**
- **Atomic decision:** a requester decides `503` vs handover only while holding `meta`, and only after `try_lock_nb(gate)` failed. The holder record it reads was written under `meta` by the process that currently owns `gate`. Ownership and record change only under `meta`, so the record always matches the real owner.
- **Crash:** a dead holder leaves a stale record, but its `gate` is released by the OS. The next requester's `try_lock_nb` succeeds and overwrites the record, so a stale record is never consulted.
- **Two different subscribers arriving together while the gate is free:** `meta` orders them. The first takes the gate; the second sees a foreign holder and gets a genuine `503` with no headers.
- **Several requests from one player at once** (rapid seeks): only the newest intent may take the gate. Older waiters give up. Because they were superseded by their own player, closing their already-headed connections is harmless.
- **The gate is the only authority for "may connect".** `meta` only orders decisions; a bug in policy cannot create a second connection.

### 2.3 Definition of "same player" – **BUSINESS**
- **Owner key** = authenticated subscriber (existing `s_`/`r_` prefix for subscribers vs reseller stand-ins). It cannot be spoofed.
- **Fingerprint** = hash(client IP + User-Agent). VLC seeks keep both.
- Two identical devices behind one NAT, on one login, look like one player and would take turns ("newest wins"). Whether a subscriber may move playback between devices by starting on another device is a **policy choice**. Options: fingerprint on (other device → 503) or off (newest device wins).

---

## 3. HTTP Range handling – **RESOLVED** (multi-range: **LIMITATION**)

### 3.1 Parsing rules (RFC 9110 §14)
- **Eligible for early headers:** only **no Range**, or **exactly one well-formed byte range**. Rules:
  - the unit `bytes` is matched case-insensitively;
  - decimal digits only, at most 18 digits (no overflow), no signs or spaces inside numbers.
- **Not eligible** (normal flow after acquiring the gate; the provider decides):
  - several ranges;
  - another unit;
  - malformed syntax;
  - `first > last`;
  - an `If-Range` header;
  - size unknown or untrusted.

### 3.2 Calculations (S = total size from trusted metadata, S > 0)
| Request | Condition | Status | Content-Range | Content-Length |
|---|---|---|---|---|
| (none) | – | 200 | – | S |
| `bytes=N-` | N < S | 206 | `bytes N-(S-1)/S` | S − N |
| `bytes=N-` | N ≥ S | **416** | `bytes */S` | 0 |
| `bytes=N-M` | N ≤ M, N < S | 206 | `bytes N-min(M,S-1)/S` | min(M,S−1) − N + 1 |
| `bytes=N-M` | N ≤ M, N ≥ S | **416** | `bytes */S` | 0 |
| `bytes=-K` | 0 < K < S | 206 | `bytes (S-K)-(S-1)/S` | K |
| `bytes=-K` | K ≥ S | 206 | `bytes 0-(S-1)/S` | S |
| `bytes=-0` | – | **416** | `bytes */S` | 0 |
| `bytes=N-M` with N > M, multi-range, other unit, garbage | – | not eligible → normal flow | – | – |

Worked examples with S = 1,414,132,303 (the Phase 2B title):
- `bytes=144763148-` → `206`, `bytes 144763148-1414132302/1414132303`, length 1,269,369,155. This matches the provider's real answer in Phase 2B.
- `bytes=1414131495-` → `206`, `…-1414132302/1414132303`, length 808 (also matches).
- `bytes=1414132303-` → `416`, `bytes */1414132303`.

**HEAD:** the same status and headers with no body; answered locally when metadata is trusted.

### 3.3 Upstream request and verification after early headers
- Ask the provider for the **resolved absolute range**:
  - `bytes=first-` when last = S−1;
  - otherwise `bytes=first-last`;
  - a suffix range is converted to absolute.
- **Accept only:**
  - `206` with `Content-Range: bytes first-last/S`, exactly as promised;
  - or `200` with `Content-Length: S` when first = 0 and last = S−1 (identical bytes).
- **Anything else** (another size or offset, `200` for a non-zero offset, `416`, `404`, a refusal) → abort, invalidate the metadata, close the client connection. No error status is possible after headers; the player sees a short read.
- **Byte budget:** relay exactly the promised `Content-Length` and no more.
- **Content-Length is always sent** on movie/series responses (needed for VLC's old-connection teardown, §1.2).

### 3.4 When metadata is "trustworthy" (otherwise: no early headers)
- **Source:** learned **only from a provider response received by this app**, for the same key: provider-account hash + kind + stream id + resolved upstream extension. Never from client input or catalogue data.
  - Size from a `206` with `Content-Range: bytes a-b/S` (S an integer > 0, not `*`), or from a `200` with `Content-Length: S` and no `Content-Encoding`.
  - Content-Type, ETag and Last-Modified from the same response.
- **Age** ≤ a configured TTL (e.g. 6 h).
- **Mismatch:** any later provider response that disagrees deletes the metadata and blocks early headers for that stream for a cool-off period (e.g. 1 h).
- **Validators:** if the request carries `If-Match` / `If-Unmodified-Since` and the metadata has a conflicting ETag or Last-Modified → not eligible.
- **First request of a movie:** no metadata → normal flow. This is fine because no earlier connection exists from that player. For VLC's start-up probes, the first `bytes=0-` answer provides the metadata before the tail probe is sent.

### 3.5 Pre-existing defect noted (no change made)
`emitStreamHeaders()` sends `200` when the client sent a Range and the provider answered `206` **without** `Content-Range` (a multipart answer to a multi-range request), but still forwards the multipart body. This is incorrect HTTP. It is rare (VLC never sends multi-range), but should be fixed with the implementation.

---

## 4. Inventory of every upstream connection – **RESOLVED** for stream paths; see column for the rest

A full search of `app/`, `routes/`, `config/`, `database/` found outbound network calls **only in `XtreamCodeController`**: three cURL call sites and five redirect responses. There are no jobs, commands or other HTTP clients.

| # | Source | Where | Provider account | Can open several connections? | Gated in revised design |
|---|---|---|---|---|---|
| 1 | Stream relay `relayUpstream()` via `proxyStream()` | [1039](app/Http/Controllers/XtreamCodeController.php#L1039), cURL at [1056](app/Http/Controllers/XtreamCodeController.php#L1056) | Same account when the URL is built from `getUpstreamConfig()` | Redirect hops (`FOLLOWLOCATION`); retries (up to 3 attempts, [976-982](app/Http/Controllers/XtreamCodeController.php#L976-L982)); extension fallback (up to 2 more, [986-1008](app/Http/Controllers/XtreamCodeController.php#L986-L1008)); all sequential | **Yes** – the whole call, including all hops, retries and fallbacks, runs inside one gate hold; `FORBID_REUSE` makes hops close before the next opens |
| 1a | `streamMovie` | [1497](app/Http/Controllers/XtreamCodeController.php#L1497) | same | as 1 | Yes |
| 1b | `streamSeries` | [1531](app/Http/Controllers/XtreamCodeController.php#L1531) | same | as 1 | Yes |
| 1c | `streamLive` | [1467](app/Http/Controllers/XtreamCodeController.php#L1467) | same | as 1 | Yes |
| 1d | `streamTimeshift` (passes **no subscriber**, kind "movie") | [1564](app/Http/Controllers/XtreamCodeController.php#L1564) | same | as 1 | Yes – must pass the subscriber |
| 1e | `streamTimeshiftPhp` (passes no subscriber or stream id) | [1591](app/Http/Controllers/XtreamCodeController.php#L1591) | same | as 1 | Yes – must pass both |
| 1f | HEAD probe (`Range: bytes=0-1` GET; **today unregistered**) | [1053](app/Http/Controllers/XtreamCodeController.php#L1053) | same | 1 | Yes – or answered locally from metadata |
| 1g | `proxyHls` – **no authentication**, client path passed through to a fixed upstream address, no subscriber | [1455](app/Http/Controllers/XtreamCodeController.php#L1455) | **Unknown** (**PROOF**) | as 1 | Must be gated if it uses the account; otherwise authenticate or disable. Security finding, independent of this design. |
| 1h | Content items with their own `stream_url` (movie, live, series) | [1477](app/Http/Controllers/XtreamCodeController.php#L1477), [1507](app/Http/Controllers/XtreamCodeController.php#L1507), [1541](app/Http/Controllers/XtreamCodeController.php#L1541) | **Unknown** – any host | as 1 | Gate keyed by the target host and credentials (separate gate per foreign account), or by host only if credentials are unknown |
| 2 | `fetchUpstream()` – `player_api` JSON, cached | [198](app/Http/Controllers/XtreamCodeController.php#L198), cURL [212](app/Http/Controllers/XtreamCodeController.php#L212) | same | One per cache miss; **concurrent misses run in parallel** (no lock around `Cache::remember`); redirects followed | **PROOF / BUSINESS** (Q1): if the provider counts API calls, gating them would block catalogue browsing during playback. Called from `playerApi` (lines 421–654, including the generic `get_*` pass-through at 654), `getM3u` [731](app/Http/Controllers/XtreamCodeController.php#L731), and **`getVodExtension` inside a stream request** [825](app/Http/Controllers/XtreamCodeController.php#L825) |
| 3 | `fetchUpstreamRaw()` – `get_vod_streams`, `get_series`, file cache | [236](app/Http/Controllers/XtreamCodeController.php#L236), cURL [256](app/Http/Controllers/XtreamCodeController.php#L256) | same | as 2 | as 2 |
| 4 | **Redirect mode** `?redirect=1` – the player connects to the provider **directly** with the account | [1486](app/Http/Controllers/XtreamCodeController.php#L1486), [1517](app/Http/Controllers/XtreamCodeController.php#L1517), [1550](app/Http/Controllers/XtreamCodeController.php#L1550), [1577](app/Http/Controllers/XtreamCodeController.php#L1577), [1615](app/Http/Controllers/XtreamCodeController.php#L1615) | same | unbounded | **Cannot be gated** – it must stay disabled. In the **main project it is still enabled for anyone**; the opt-in switch (default off) exists only in the scratch copy. |
| 5 | Other installations using the same provider account (production, scratch, staging) and any device using the credentials directly | – | same | unbounded | **LIMITATION** – each installation has its own lock directory. Operational rule: one provider account per installation, credentials never given out. |

The same controller methods are registered in both `routes/web.php` and `routes/api.php`, so both route files are covered by gating inside the methods.

**Making bypass impossible:**
- Route every upstream stream call through **one function** (`UpstreamTransfer::run()`) that refuses to run without a gate token for the target account.
- Add a static test (T26) that fails if `curl_init` appears anywhere else in `app/` except the gated transfer and the API client.

---

## 5. Failure handling – normal path **RESOLVED**; exception/fatal paths **PROOF**; process exit **LIMITATION**

### 5.1 Is the cURL handle destroyed before the lock is released?
**Normal path – yes:**
- On PHP 8, `curl_close()` does nothing; the handle is freed when its last reference goes ([1174-1175](app/Http/Controllers/XtreamCodeController.php#L1174-L1175): `curl_close` + `unset`).
- The header and write callbacks receive `$ch` as a **call argument** and do not capture it, so after `curl_exec()` returns, the local `$ch` is the only reference.
- `unset($ch)` frees the handle; libcurl closes its socket synchronously.
- The gate is released later, in `proxyStream`'s `finally` ([1027-1028](app/Http/Controllers/XtreamCodeController.php#L1027-L1028)). Order: socket closed → lock released.

The revised design makes this explicit:
- the handle lives only in a `TransferContext` object;
- release step 1 destroys it and asserts that the context no longer holds it;
- only then does release step 3 unlock the gate.

### 5.2 Exceptions inside callbacks – **PROOF**
- If a user callback throws, ext/curl makes libcurl abort the transfer, and the exception is re-thrown where `curl_exec()` was called.
- The exception's **stack trace holds the callback frame's arguments, including `$ch`**, unless `zend.exception_ignore_args=On`.
- So `unset($ch)` does not free the handle, and the gate could be released **while the handle, and possibly its socket, still exist**. Laravel's exception reporting keeps the exception alive further. libcurl probably closes an aborted connection itself, but that is not proven.

Revised design:
1. Every callback body is wrapped in `try { … } catch (\Throwable $e) { $ctx->error = $e->getMessage(); return 0; }`, so nothing escapes a callback.
2. Production runs with `zend.exception_ignore_args=On` (the scratch servers already do).
3. Test T17 (event-based fake provider): `provider_close ≤ gate_release` for a callback that throws.

### 5.3 Fatal errors and shutdown – **PROOF**
- A fatal error (for example `max_execution_time` where `set_time_limit` is disabled, or memory exhaustion) skips `finally`.
- PHP then frees request resources in an order this design should not rely on: the lock file might be released before the cURL object is destroyed.

Revised design:
- `register_shutdown_function` (runs before object destruction) destroys the `TransferContext` handle first, then releases the gate.
- Shutdown functions do not run when the process is killed; that case falls under 5.4.
- Test T18 forces a fatal error mid-transfer.

### 5.4 Worker crash or kill – **LIMITATION** (microseconds, accepted)
- The OS closes all of the process's descriptors: the provider socket closes and the `flock` is released.
- Linux closes them in ascending descriptor order, so the lock (opened first, lower number) may be freed **microseconds** before the socket.
- A new holder still needs DNS + TCP handshake + HTTP (≥ one round trip, ~100 ms in Phase 2B) before the provider sees a new session. A real overlap at the provider is not practically possible, but the guarantee is not literally zero at the OS level.

### 5.5 Provider stall – **RESOLVED**
- A progress callback (`CURLOPT_NOPROGRESS=false`, `XFERINFOFUNCTION`) runs repeatedly even without data. It checks the supersede marker (a file `stat`/read at most every 0.5 s) and a **no-data timeout** (proposed 30 s, in addition to the existing 300 s low-speed limit).
- A superseded or stalled relay aborts. The socket is closed by handle destruction before the gate is released.

### 5.6 Player disconnect – **RESOLVED** locally; production **PROOF**
- **PHP blocked writing to a player that stopped reading:** the player's close (RST) makes the write fail at once → abort.
- **Not blocked:** detected at the next write, or via the supersede marker.
- **Provider silent and player gone:** not detectable without a write. The no-data timeout (30 s) or a supersede by the same player ends it.
- **Behind LiteSpeed the worker writes to the web server**, not to the player; see §6.

### 5.7 Situations where the gate could be released while a provider socket is still open
| # | Situation | Status |
|---|---|---|
| a | Exception trace keeps `$ch` alive | Mitigated (5.2); **PROOF** (T17) |
| b | Fatal-error shutdown order | Mitigated (5.3); **PROOF** (T18) |
| c | Process exit closes the lock descriptor first | **LIMITATION**, microseconds (5.4) |
| d | Lock file deleted or replaced while held (cleanup scripts, `storage` swapped by a deployment) – a new file gets a new lock | Rule: fixed lock directory **outside** `storage/framework/cache`; never deleted; deployments must not swap it during playback. T21 checks fail-closed behaviour. **LIMITATION** (operational) |
| e | Two installations with different lock directories sharing one account | **LIMITATION** (§4 row 5) |
| f | Redirect mode | Must stay disabled (§4 row 4) |
| g | Persistent or shared cURL handles (e.g. PHP 8.5 persistent shares) keeping connections across requests | Rule: never use them for streams; T26 static check |
| h | Child processes inheriting the lock descriptor | Over-holds (safe direction); rule: never spawn processes while holding the gate |

---

## 6. Production environment (Hostinger PHP/LiteSpeed) – **PROOF**

None of the following is known yet. Everything so far ran on Windows with `php -S` and a Python forwarder.

| # | Must verify before relying on the design | Why it matters |
|---|---|---|
| E1 | Hosting type (shared / cloud / VPS), PHP SAPI (LiteSpeed LSAPI vs PHP-FPM), PHP version, OPcache | Process model and request lifetime differ from `php -S` |
| E2 | **`flock` between two concurrent requests** on the real storage path (CageFS / local disk vs network storage); all requests served by **one host** | The whole guarantee depends on it |
| E3 | `set_time_limit(0)` and `ignore_user_abort(true)` allowed (not in `disable_functions`); `max_execution_time`; LiteSpeed/LSAPI maximum request or process time | A 2-hour movie must not be killed mid-stream (it would also trigger the fatal-shutdown path, §5.3) |
| E4 | CloudLinux LVE limits: entry processes, process count, memory, I/O | Every viewer **and every waiting request** holds a PHP process for its whole duration; the handover needs ≥ 2 concurrent PHP processes |
| E5 | **Disconnect propagation:** when a player disconnects, how fast does PHP see `connection_aborted()`? Does LiteSpeed buffer PHP output (whether `X-LiteSpeed-Buffer: no` / `X-Accel-Buffering: no` have any effect)? Does a worker writing to LiteSpeed ever block? | Decides whether the old relay notices VLC's close quickly; the supersede marker covers only the not-blocked case |
| E6 | Whether a CDN or proxy (e.g. Cloudflare, Hostinger CDN) sits in front of `/movie/…` – buffering, Range rewriting, timeouts, caching | Can break Range semantics and early headers; video routes probably need to bypass it |
| E7 | Compression off for video responses (server gzip/brotli) | `Content-Length` must stay correct (§1.2) |
| E8 | Outbound connections to the provider's port allowed | Basic reachability |
| E9 | `posix_*` functions availability | Only relevant if approach F (kill a holder) is ever considered |

**How to verify without touching production or the real provider:**
- a **staging** site on the same hosting plan;
- a temporary diagnostic endpoint;
- a **fake provider** reachable from it (e.g. on a VPS);
- tests T14–T27 run there.

This must be approved separately.

---

## 7. Revised test plan – **RESOLVED**

### 7.1 Fake provider (exact events, no polling)
- **Process model:** a single process with one monotonic clock (`time.monotonic_ns()` or PHP `hrtime(true)`), serving generated files with exact Range/206/416 semantics, ETag and Last-Modified.
- **Per-connection events (JSONL):**
  - `accept`;
  - `request_headers` (method, Range; never credentials – the fake account uses placeholder values);
  - `response_headers_sent`;
  - `first_body_byte`;
  - `bytes_sent`;
  - `peer_closed` (EOF or RST detected by non-blocking `recv`, even while sending);
  - `server_closed`.
- **Concurrency:** maintained exactly at each accept and close; `max_concurrency` and every overlap interval are reported.
- **Modes:** normal, redirect (to a second port of the same process), stall after N bytes, stall before headers, refuse (458, 503), 404, 416, wrong size, ignore Range (200), slow start.
- **Gate log:** the app's gate writes `acquire`/`release` events (token and timestamps only) so they can be correlated.

### 7.2 Tests T1–T13 (preserved, assertions sharpened)
| # | Test | Assertion |
|---|---|---|
| T1 | Two simultaneous requests, same subscriber, different devices | `max_concurrency = 1`; the second gets a genuine `503` with **no** streaming headers (fingerprint policy on) or supersedes (policy off) |
| T2 | Seek while the previous request is open and not being read (VLC pattern) | B's early headers before any new provider `accept`; provider `close(A) ≤ accept(B)`; B's body is correct from the offset |
| T3 | Client disconnects during transfer | provider `peer_closed` within ≤ 1 s; gate acquirable immediately |
| T4 | Upstream stall or timeout | ends at the no-data timeout; gate released after provider close; superseding request ends it within ~1–2 s |
| T5 | Worker killed mid-transfer | provider sees the close; next request acquires the gate without any TTL wait |
| T6 | Two concurrent range requests from one player | `max_concurrency = 1`; bounded completion; no deadlock; the older one is cut |
| T7 | Normal completion | gate free, holder record cleared |
| T8 | Errors: 404, 416, 458/503, refused, redirect loop | gate free after each; attempts sequential (`close(n) ≤ accept(n+1)`) |
| T9 | Start-up probe sequence `0-`, tail, `107-`, tail, `121-` | `max_concurrency = 1`; each probe after the first gets early headers |
| T10 | HEAD and unsatisfiable Range with trusted metadata | answered locally; **zero** provider accepts |
| T11 | Early-header mismatch (size differs, Range ignored, offset differs) | connection closed, metadata invalidated, no wrong bytes delivered |
| T12 | Security | gate logs, lock and holder files, metadata contain no host, username, password or provider URL |
| T13 | Existing suite | updated `StreamingFixesTest`; all existing tests pass |

### 7.3 Added tests
| # | Test | Assertion |
|---|---|---|
| T14 | Range matrix unit tests (every row of §3.2, plus malformed, overflow, case, whitespace, `If-Range`, validators) | exact status, `Content-Range` and `Content-Length`; ineligible cases go to the normal flow |
| T15 | **Admission race stress**: 500 iterations of two different subscribers plus same-player seeks arriving at the moment of release | never 2 provider connections; a different subscriber **never** receives streaming headers; every refusal is a real `503` |
| T16 | Gate free → normal flow | no early headers; headers come from the provider response |
| T17 | Exception thrown inside the write, header and progress callbacks | provider `close ≤ gate release`; gate released; error logged without URL |
| T18 | Fatal error mid-transfer (forced) | provider `close ≤ gate release` (shutdown function path) |
| T19 | Redirect hop with `FORBID_REUSE` | hop 1 `close ≤` hop 2 `accept` |
| T20 | Every stream path gated (movie, series, live, timeshift, timeshift.php, HEAD, retries, fallbacks; HLS if in scope) mixed concurrently | `max_concurrency = 1` |
| T21 | Lock directory missing, unwritable or deleted while held | **fail closed** (503), never fail open |
| T22 | Metadata trust: absent, expired, mismatched, conflicting validators | no early headers in each case |
| T23 | Rapid seek chain (5 seeks within 1 s) | only the newest intent connects; the others close; `max_concurrency = 1` |
| T24 | Paused holder (client stops reading) plus another subscriber; then a same-player seek | other subscriber `503`; seek works via handover |
| T25 | Redirect mode | disabled by default; enabling it is reported as a gate bypass in logs |
| T26 | Static check: no `curl_init` / stream contexts outside the gated transfer and the API client; no persistent cURL shares | test fails on violation |
| T27 | Missing `Content-Length` from the provider | the app supplies it from trusted metadata, or adds `Connection: close` |

### 7.4 VLC handover tests
**H1** (VLC alone, §1.3) and **H2** (full architecture, §1.3). Both use the single-process event logs above; no `netstat` polling.

Later, the real-provider confirmation uses packet capture on the provider port:
- SYN/FIN/RST timestamps rebuild exact connection intervals;
- pass criterion: overlap = 0;
- only with explicit approval.

---

## 8. Recommendation

**The design is not yet ready for full scratch implementation.** It is ready for **three bounded proofs**, which decide whether the early-header handover can be built as specified.

| Proof | What | Risk if skipped | Needs |
|---|---|---|---|
| **P1 – VLC headers-only handover (H1)** | Local test server + local media + VLC; 10 seeks; does VLC close A after B's headers but before B's body? | The central mechanism could be wrong; a scratch implementation could be wasted | Approval to start VLC with **local media only** (no provider); about 1 hour |
| **P2 – Hosting environment (E1–E8)** | Staging on the same Hostinger plan + diagnostic endpoint + fake provider | `flock`, disconnect detection and process limits could behave differently in production | Approval and access to a staging site; no production changes |
| **P3 – Provider counting rules (Q1)** | Do `player_api` calls and redirect hops count toward `max_connections`, and how fast does a closed connection stop counting? | API gating and cooldown decisions | Provider documentation or support answer, or a later approved one-request test |

**Path forward:**
1. **If P1 passes:** scratch implementation of the gate core can start:
   - the meta and gate protocol;
   - the transfer wrapper;
   - range parsing;
   - early headers;
   - T1–T27 against the fake provider.
2. **In parallel:** P2 and P3.
3. **Before any production deployment:** P2 must pass.

**Business decisions needed:**
- the cross-subscriber policy (`503`) and the "same player" definition (§2.3);
- whether API calls must be gated (after P3);
- what to do about platform capacity: one provider connection = one viewer for the whole platform;
- keeping redirect mode disabled in the main project.

**Unrelated findings from the code review (action recommended separately):**
- `proxyHls` has **no authentication** and passes the client's path through to the upstream address;
- redirect mode is still open to anyone in the **main project**;
- multi-range responses are labelled `200` (§3.5).

**If P1 fails** (VLC keeps A until B's body arrives), the handover cannot be done with headers alone. The fallback is to send a small part of B's body before A is closed, which is impossible without a second connection. Then strict enforcement and seamless VLC seeking are **incompatible with the per-request PHP architecture**, and only the dedicated relay process (approach G in the design document) remains. That would be an architectural decision.
