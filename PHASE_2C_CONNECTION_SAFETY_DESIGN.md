# Phase 2C – One-Connection Safety Design

**Date:** 2026-12-14
**Type:** design and investigation only. No code, configuration, credentials or services were changed; the provider was not contacted; no playback was started.
**Inputs reviewed:**
- `PHASE_2B_PERFORMANCE_INVESTIGATION.md`;
- the Phase 2A results (they were reported in chat; there is **no Phase 2A report file** in the repository);
- `app/Http/Controllers/XtreamCodeController.php`, main project; the line numbers below refer to it (the scratch copy contains the unported security changes, so its line numbers are about 160 higher);
- `tests/Feature/StreamingFixesTest.php`, `XtreamCodeTest.php`, `XtreamUpstreamConfigTest.php`, and the scratch-only `ProviderExposureTest.php`.

---

## 0. Answer in brief

- **Today the app cannot guarantee one upstream connection.** It has no admission control on provider connections: every stream request opens its provider connection immediately. The stream-slot registry tracks *application requests per local subscriber*. It is not a gate, it never refuses a movie, and it is not keyed on the provider account.
- **The overlap is structural.** VLC sends the new request first and closes the old one only *after the new response arrives*. Meanwhile the app already opened the new provider connection, so both are open at once.
- **A plain lock ("wait until the old connection closes") would deadlock VLC.** The old connection closes only when VLC drops it, and VLC drops it only after the new request answers. Seeks would hang until the lock times out and then fail.
- **Recommended design** – an **account-level upstream gate** with **early response headers**:
  1. A process-held OS file lock (`flock`) per provider account guarantees no two upstream connections. A crashed worker releases it automatically.
  2. A new seek request immediately answers VLC with the correct `206` headers, using file size and type cached from the earlier response of the same movie. VLC then drops the old connection by itself.
  3. The old relay sees the disconnect or a "superseded" flag, closes its provider connection, and releases the lock.
  4. Only then does the new relay connect to the provider.
- **Conclusion:** this design can strictly enforce the limit without breaking VLC seeking or startup probes. Two limits remain: players that open several ranges at the same time will be interrupted, and with one provider connection the **whole platform can serve only one viewer at a time**. Details in §7 and §9.

---

## 1. Existing connection lifecycle (movie request)

| # | Step | Where | What happens | Provider connection state |
|---|---|---|---|---|
| 1 | Authentication | `streamMovie()` → `authenticateSubscriber()` ([1497](app/Http/Controllers/XtreamCodeController.php#L1497), [24](app/Http/Controllers/XtreamCodeController.php#L24)) | Matches a local subscriber, or a reseller stand-in object. Rejects bad, paused or expired logins with 403. | none |
| 1a | Extension lookup | `getVodExtension()` ([787](app/Http/Controllers/XtreamCodeController.php#L787)) | Cache, then the catalogue file; if both miss, **`fetchUpstream('get_vod_info')` – an API call to the provider made before any slot exists**. | short API connection, possible |
| 2 | Slot registration | `proxyStream()` → `registerStreamSlot()` ([966](app/Http/Controllers/XtreamCodeController.php#L966), [1354](app/Http/Controllers/XtreamCodeController.php#L1354)) | Adds `{token, type, started, seen}` under `stream_slots_{s\|r}_{subscriberId}` (database cache, guarded by `Cache::lock(…)->block(3)` at [1443](app/Http/Controllers/XtreamCodeController.php#L1443)). If over the **subscriber's own** limit, only **live** slots are removed ([1368](app/Http/Controllers/XtreamCodeController.php#L1368)); **movies are never refused or cut**. **HEAD requests are not registered** ([966](app/Http/Controllers/XtreamCodeController.php#L966)). | none yet |
| 3 | Upstream connection | `relayUpstream()` → `curl_exec()` ([1039](app/Http/Controllers/XtreamCodeController.php#L1039), [1171](app/Http/Controllers/XtreamCodeController.php#L1171)) | New cURL handle with `Connection: close` ([1044](app/Http/Controllers/XtreamCodeController.php#L1044)) and `FOLLOWLOCATION`. A HEAD on a movie becomes a `Range: bytes=0-1` **GET** ([1053](app/Http/Controllers/XtreamCodeController.php#L1053)). | **opens** |
| 4 | Provider response and redirects | header callback | Redirects are followed. Phase 2B saw **two sequential provider connections per request** (likely redirect → new host, not verified). | 1, sometimes briefly 2 in sequence |
| 5 | Data transfer | write callback ([1115](app/Http/Controllers/XtreamCodeController.php#L1115)) | Headers are sent with the first body chunk, then `echo` + `flush` for every chunk. Live only: every 0.8 s it checks whether its slot was evicted ([1128](app/Http/Controllers/XtreamCodeController.php#L1128)). Heartbeat every 15 s ([1136](app/Http/Controllers/XtreamCodeController.php#L1136)). | open |
| 6 | Client disconnect | write callback ([1117](app/Http/Controllers/XtreamCodeController.php#L1117), [1161](app/Http/Controllers/XtreamCodeController.php#L1161)) | Detected **only when PHP tries to write** and fails (`ignore_user_abort(true)`). If the provider sends no data, or the write is blocked because the player stopped reading, nothing is detected. | still open |
| 7 | cURL termination | callback returns 0 → `curl_exec` returns → `curl_close()` + `unset($ch)` ([1174-1175](app/Http/Controllers/XtreamCodeController.php#L1174-L1175)) | On PHP 8 `curl_close()` does nothing; the socket closes when the last reference to the handle is gone (the `unset`). The **retry loop** ([979](app/Http/Controllers/XtreamCodeController.php#L979)) and **extension fallback** ([992](app/Http/Controllers/XtreamCodeController.php#L992)) may then open further connections, one after another. | closed (per attempt) |
| 8 | Slot release | `finally` → `releaseStreamSlot()` ([1028](app/Http/Controllers/XtreamCodeController.php#L1028)) | Removes the slot after all attempts have finished and been logged. | closed |

### 1.1 When is a connection "active" in the app's view vs. actually open?
- **Registered:** from step 2 (before the TCP connect) until step 8 (after the last handle is destroyed). For one request the slot's lifetime **contains** the real connection's lifetime – a useful property.
- **But the registry is not a reliable picture of real connections:**
  1. **It counts app requests per *local subscriber***. All subscribers share **one provider account** ([`getUpstreamConfig()` 121](app/Http/Controllers/XtreamCodeController.php#L121)), so nothing limits connections per provider account.
  2. **It admits everything:** `registerStreamSlot()` never refuses, and movies are never cut.
  3. **Eviction is only a signal.** The evicted live relay stops at its next chunk after the 0.8 s check, but the new relay has already connected to the provider – exactly the "superseded ≠ closed" problem.
  4. **Unregistered upstream connections:**
     - HEAD probes;
     - `streamTimeshift` (no subscriber passed, [1585](app/Http/Controllers/XtreamCodeController.php#L1585));
     - `streamTimeshiftPhp` ([1621](app/Http/Controllers/XtreamCodeController.php#L1621));
     - `proxyHls` ([1461](app/Http/Controllers/XtreamCodeController.php#L1461));
     - `get_vod_info` / `player_api` calls.
  5. **Under-counting while paused:** the heartbeat runs only inside the write callback. A paused player stops reading, so PHP blocks in `echo` and the heartbeat stops. After 120 s the slot is pruned as stale ([1433](app/Http/Controllers/XtreamCodeController.php#L1433)) **while its provider connection is still open**.

---

## 2. Root cause of the overlap

Phase 2B measured the following on the backward seek:

| Time (s) | Event |
|---:|---|
| 38.64 | VLC sends the seek request; the old request stays open, and VLC stops reading it. |
| 38.64 → | The app starts at once: Laravel boot, then a new cURL connection. The old relay is still connected to the provider. |
| 40.21 / 41.15 | New provider connections open (2 sequential). **2 simultaneous connections.** |
| 41.06 | New response reaches VLC. |
| 41.08 | VLC closes the old request (0.02 s later). |
| ≈41.5 | Old relay notices on its next write, stops cURL, and the old provider connection closes. |

**Root cause:** the app opens the new provider connection as soon as the new request arrives. The old connection closes only after VLC drops the old request, and VLC does that only once the new response has arrived. So the two connections must overlap, by the whole time it takes to set up the new provider response.

The same happened during startup (VLC keeps `bytes=0-` open while it fetches the index at the end of the file).

Contributing factors:
- no account-level admission control;
- abort detection that depends on writes;
- redirect hops;
- paths that are not registered at all.

---

## 3. Evaluation of possible solutions

Legend: ✅ yes · ⚠️ partial or conditional · ❌ no.

| Approach | How it works | Guarantees no overlap? | VLC seek | Startup probes | Concurrent-range players | Stall / crash | Playback impact |
|---|---|---|---|---|---|---|---|
| **A. Per-subscriber lock, wait** (cache lock held during the transfer) | New request waits until the previous holder releases. | ❌ Wrong key: the limit belongs to the *provider account*, shared by every subscriber. A cache lock with a TTL can expire while the holder is blocked and cannot renew it → overlap. Without a TTL it is never freed after a crash. | ❌ **Deadlock**: the holder waits for VLC to drop it, VLC waits for the new response, the new request waits for the lock → seek fails at the wait timeout. | ❌ same deadlock | ❌ second request waits or fails | Stale lock until TTL; TTL expiry breaks the guarantee. | Seeks fail |
| **B. Serialize until the previous connection has actually closed** (account-level) | Same as A, but keyed on the provider account and released only after the handle is destroyed. | ✅ if the lock is reliable | ❌ same deadlock | ❌ | ❌ | Depends on the lock type (see E) | Seeks fail |
| **C. Supersede the older relay, then connect at once** (today's live behaviour extended to movies) | Mark the old slot superseded; start the new upstream immediately. | ❌ The new connection opens before the old one closes. If the old relay is blocked in a write, it cannot even see the flag. | ✅ (no waiting) | ✅ | ⚠️ the older one is cut | Stalled holder keeps its connection: overlap. | none – but **does not solve the problem** |
| **D. Supersede + wait for the actual close** | Mark superseded, then wait for the account lock. | ✅ | ⚠️ Works only if the old relay is *not* blocked in a write. Once VLC stops reading the old request (it does, during a seek), the socket buffers fill within a fraction of a second at 8–10 MB/s and PHP blocks in `echo` → back to the deadlock. | ⚠️ same | ⚠️ the older one is cut | A stalled provider is caught only if a timer-driven check exists (progress callback). | Seeks fail whenever the old relay is blocked |
| **E. D + early response headers** *(recommended)* | The new request answers VLC immediately with the correct `206`/`200` headers (size and type cached from the earlier response of the same movie). VLC drops the old request; the old relay's write fails or it sees the flag; it closes its connection and releases the lock; then the new relay connects. | ✅ guaranteed by an OS file lock that is held while the connection exists | ✅ VLC does not wait for the old relay | ✅ size is known after the first `bytes=0-` answer | ⚠️ the older range is cut (inherent with one connection) | A crash releases the lock automatically (OS). A stalled provider: the progress callback aborts within about 1 s of being superseded. | Adds only the old relay's teardown time (ms when it is writing) before the new provider request |
| **F. Kill the holder process** (`posix_kill` by stored PID) | The waiter terminates a stuck holder. | ✅ | ✅ | ✅ | ⚠️ | Strong | Platform-specific (no `posix` on Windows, uncertain under LiteSpeed/LSAPI); risk of PID reuse; kills a worker in the middle of a request. **Last-resort fallback only, not recommended for the first implementation.** |
| **G. Dedicated relay process per provider account** (long-running service owning the single upstream connection, with a read-ahead buffer) | PHP hands requests to one daemon that serialises, cancels instantly and can serve probes from its buffer. | ✅ (single owner) | ✅ (instant cancel, can reuse the connection) | ✅ (can serve the head/tail from memory) | ⚠️ can be multiplexed from the buffer | Must be supervised | Best performance, but a new component; persistent processes may not be allowed on the current hosting. **Long-term option.** |
| **H. Rely on the provider and retries** | Do nothing; retry refusals. | ❌ | ⚠️ | ⚠️ | ⚠️ | – | Retries open **more** connections |

### 3.1 Lock mechanism comparison (for B/D/E)
| Mechanism | Released when a worker crashes? | Can expire while the holder is alive but blocked? | Works across several servers? |
|---|---|---|---|
| `Cache::lock` (database or Redis) with a TTL | after the TTL only | **yes – breaks the guarantee** | yes |
| `Cache::lock` without a TTL | **never** (permanent lock) | no | yes |
| **`flock()` on a local file** | **immediately (the OS closes the file)** | **no** (held while the process keeps the file open) | **no – one host only** |

`flock` is the only option here with no stale locks and no expiry while held. It assumes all PHP workers run on **one host** with the lock directory on **local disk** (not NFS) – true for the current single-server setup. On Windows, `flock` maps to `LockFileEx` and also works between processes, so the local `php -S` workers are covered too.

---

## 4. Recommended architecture

### 4.1 Components
1. **`UpstreamConnectionGate`** (new service)
   - *Capacity:* N lock files per provider account (`storage/framework/stream-locks/{hash(host|username)}-{i}.lock`). N is the provider's `max_connections` (new `XTREAM_MAX_CONNECTIONS` setting, default **1**).
   - *Acquire:* `flock(LOCK_EX|LOCK_NB)` polled every ~50 ms up to a bounded wait (e.g. 10 s).
   - *Release:* `fclose()` – only **after** the cURL handle is destroyed.
   - The account key is a hash; no credential appears in file names or logs.
2. **Stream intent registry** (extends today's `stream_slots_*`; the database cache is fine because it is advisory)
   - Per provider account: the current holder `{token, subscriber key, client fingerprint (hash of IP + User-Agent), stream id, kind, started, heartbeat}` and the *latest intent* per `(subscriber, fingerprint, stream)`.
   - It is used **only for signalling and policy**; the `flock` is the source of truth.
3. **`StreamMetadataCache`** (new, small)
   - Stores `{total size, content-type}` per `(kind, stream id)`, learned **only from provider responses** (Content-Range total, or Content-Length of a 200).
   - TTL of a few hours; overwritten whenever a response disagrees.

### 4.2 Request flow (movie, series, live, timeshift – every path that opens a provider stream)
1. **Authenticate** – unchanged, including the existing security protections (redirect opt-in, sanitising, action allowlist, once those are ported).
2. **Resolve the target** – unchanged. *Open question:* whether `get_vod_info` / `player_api` calls must also go through the gate (§8, Q2).
3. **Register intent** – becomes the latest intent for `(subscriber, fingerprint, stream)`; older pending intents with the same key give up.
4. **Admission policy if the gate is busy:**
   - *Same subscriber, same fingerprint* (a seek, probe or channel change from the same player): **newest wins** – set `superseded` on the holder.
   - *Different subscriber or device:* **refuse** with `503` + `Retry-After` (one customer never kicks another). Make this configurable.
5. **Early headers** (movie/series only, when metadata is known and the request is a single satisfiable range or a plain GET):
   - send `206` + `Content-Range: bytes N-(size-1)/size` + `Content-Length` + `Content-Type` + `Accept-Ranges` (or `200` + `Content-Length`), then flush;
   - a range starting at or beyond the size → answer `416` **locally**, with no provider connection;
   - **HEAD** with known metadata → answer locally, with no provider connection.
   Live: send `200` + the stream content type early.
6. **Acquire the gate** – wait for the `flock`. While waiting, give up if this request's intent was superseded. On timeout:
   - headers not yet sent → `503`;
   - headers already sent → close the connection.
   **No internal retry loop.**
7. **Relay**
   - Set `CURLOPT_FORBID_REUSE` so the redirect hop closes before the next connection opens.
   - Write callback: stop on client abort, or on `superseded` (cache check at most every 0.5 s).
   - New progress callback (`CURLOPT_NOPROGRESS=false` + `XFERINFOFUNCTION`): runs about once per second even with no data, so a superseded relay on a stalled provider stops within about 1 s.
   - When early headers were sent, the upstream answer must match: expected status, same start offset and total size. Otherwise abort, update the metadata and close.
8. **Teardown, always in `finally`, in this order:**
   1. destroy the cURL handle (drop every reference);
   2. `fclose` the lock file (releases the gate);
   3. clear the registry entry.
   A `register_shutdown_function` repeats steps 2–3 if needed. A fatal error or killed worker is covered by the OS closing both sockets and the lock file.
9. **Retries and extension fallbacks** run **inside the same gate hold**, strictly one after another. Proposal: at most **one** delayed retry on a "line busy" refusal (provider accounting lag), configurable down to 0.

### 4.3 Why this does not deadlock VLC
VLC closes the old request as soon as the new response **headers** arrive (Phase 2B: 0.02 s later). With early headers these arrive within the local processing time, before any provider contact. Then:
- **If the old relay is blocked writing:** its socket fails at once when VLC closes it.
- **If it is not blocked:** it sees `superseded` at its next chunk or progress tick.
Either way it destroys its handle and releases the gate, and the new relay acquires it. The provider never sees two connections.

The early-headers step depends on cached metadata. That metadata is always present for a seek or a probe, because those follow the first `bytes=0-` response of the same movie. The very first request needs no early headers, because no earlier connection exists from that player.

### 4.4 Expected impact on playback
| Situation | Effect |
|---|---|
| Normal playback | No change: one request, one connection. |
| Seek | The new provider request starts after the old connection has closed. Today the old relay closed 0.02 s after the new response anyway, so the added delay is the old relay's teardown time – milliseconds when writing, up to about 1 s if it was waiting on a stalled provider. |
| Startup probes | Same as seeks. |
| HEAD and out-of-range probes | Answered locally: fewer provider connections and faster probes (Phase 2B: 2–3.7 s per probe). |
| A second viewer while one is playing (1-connection account) | Gets `503` instead of silently breaking the first viewer or the provider limit. |

---

## 5. Concurrency and failure handling

| Scenario | Behaviour in the recommended design |
|---|---|
| Two simultaneous requests, same subscriber and device | Newest intent wins; the older relay is superseded and torn down; the newer one connects only after the older has released the `flock`. |
| Two simultaneous requests, different subscribers | The first holds the gate; the second gets `503 Retry-After` with no provider contact. |
| Seek while the previous request is active (VLC) | Early headers → VLC drops the old request → old relay closes → new relay connects (§4.3). |
| Client disconnects during a transfer | The write fails → callback returns 0 → handle destroyed → gate released. If the provider is silent, the progress callback cannot detect a client abort; the connection stays open until data arrives, the stall timeout fires, or a newer intent supersedes it. **Proposal:** a cheap stall timeout (e.g. 30 s without bytes) in addition to today's 300 s low-speed limit. |
| Upstream timeout or stall | Connect timeout 10 s; stall → progress callback / low-speed limit ends the transfer; `finally` releases the gate. |
| Worker crashes or is killed | The OS closes the provider socket and the lock file at once → the gate is free immediately; the registry entry expires harmlessly. |
| Worker alive but stuck (e.g. blocked writing to a player that is paused and never closes) | The gate stays held: **safety is kept over availability**. Same-device seeks still work, because early headers make VLC close the stuck request. Other subscribers get `503` until the paused player closes. Optional later: an admin view of the holder and a configurable maximum hold time without progress (approach F, explicitly opted in). |
| Exception thrown inside a callback | The handle can stay alive while the exception's stack trace references it. **Mitigation:** catch inside the callbacks, return 0 and record the error; run production with `zend.exception_ignore_args=On`. Tests must assert the release. |
| Redirect hop | `CURLOPT_FORBID_REUSE` + `Connection: close` → hops are sequential inside one gate hold. |
| Provider still counts a closed connection for a moment | Unknown (Q1). At most one delayed retry inside the gate; optional short cooldown after release. |
| Several app servers | `flock` no longer protects; a distributed lock (Redis with fencing) would bring back the expiry-while-blocked problem. **The design assumes a single host.** |

---

## 6. Test plan

### 6.1 Automated tests (PHPUnit, no real provider)
**Test infrastructure**
- a small **fake provider** (a local socket server started with `proc_open`, like the local socket already used in the scratch `ProviderExposureTest`);
- **two app workers** (`php -S`), driven by a client script.

The fake provider records every TCP **accept** and **close** with a monotonic timestamp and keeps an exact running concurrency counter, so the measurement is event-based, not polled. It serves a generated file with correct Range/206/416 support, and can:
- redirect;
- stall;
- refuse with 458/503;
- answer 404.

| # | Test | Assertion |
|---|---|---|
| T1 | Two simultaneous requests from the same subscriber (two devices) | provider max concurrency = 1; second request `503` (or superseded, per policy); no third connection |
| T2 | New seek while the previous request is still open and **not being read** (VLC pattern: open B, read nothing from A, close A after B's headers) | B's headers arrive before any new provider accept; provider `close(A) ≤ accept(B)`; B's body is correct from the requested offset |
| T3 | Client disconnects during an upstream transfer | provider sees the close within ≤ 1 s; the gate can be acquired immediately afterwards |
| T4 | Upstream timeout or stall (provider accepts, then goes silent) | the transfer ends at the configured stall time; gate released; client gets `504` or a closed connection; a superseding request ends the stalled relay within ~1–2 s |
| T5 | Worker killed mid-transfer (`proc_terminate` / `taskkill /F`) | the provider connection is closed by the OS; the next request acquires the gate without waiting for any TTL |
| T6 | Two independent concurrent range requests from one player | provider max concurrency = 1 throughout; both finish or fail within a bounded time; no deadlock (the older one is cut – documented expectation) |
| T7 | Normal completion (small file streamed to the end) | gate free and registry empty afterwards |
| T8 | Errors: provider 404, 416, 458/503, connection refused, redirect loop, exception in a callback | gate free after each; at most the configured retries, all sequential (`close(n) ≤ accept(n+1)`) |
| T9 | Startup probe sequence `0-`, tail, `107-`, tail, `121-` (from Phase 2B) | max concurrency 1; each probe after the first gets early headers |
| T10 | HEAD and out-of-range Range with known metadata | answered locally; **zero** provider accepts |
| T11 | Early-header mismatch (provider reports a different size or ignores the Range) | connection closed, metadata updated, no corrupt body |
| T12 | Security regression | gate logs, lock file names and registry contain no host, username, password or provider URL (reuse the `ProviderExposureTest` approach) |
| T13 | Existing tests | `StreamingFixesTest` slot tests updated to the new semantics; the existing 58 scratch tests still pass |

Gate unit tests:
- acquire/release;
- `LOCK_NB` conflict with a child process;
- release when the child is killed;
- account-key hashing.

### 6.2 End-to-end test (exact simultaneous connections, no polling)
1. **Local E2E with a real VLC against the fake provider:**
   - startup;
   - 20 seeks (forward, backward, rapid repeats);
   - pause → seek → resume;
   - stop.
   Pass if the fake provider's **event-based** maximum concurrency stays at 1, and seek-to-playback times are no worse than the Phase 2B baseline plus about 0.5 s.
2. **Real-provider E2E (only after approval):** capture **packets** on the provider's port instead of polling `netstat`:
   - `tcpdump` filtered on SYN/FIN/RST, or `pktmon`/Wireshark on Windows;
   - rebuild each connection's open–close interval from packet timestamps;
   - compute the exact overlap;
   - cross-check with the gate's acquire/release log (timestamps and tokens only, no URLs).
   Pass: overlap = 0 across startup, seeks, pause/seek and stop, and no `503` for a single viewer.

---

## 7. Risks and unresolved questions

| # | Item |
|---|---|
| Q1 | **What exactly does the provider count?** The redirect hop, `player_api` calls, and how quickly a closed connection stops counting. This decides whether API calls must take the gate and whether a post-release cooldown is needed. |
| Q2 | **Platform capacity:** all subscribers share one provider account. With `max_connections = 1` the platform can serve **one viewer at a time**. Strict enforcement turns silent provider refusals into visible `503`s for everyone else. This is a business decision (more provider connections, or several provider accounts with one gate each). |
| Q3 | **Abort propagation in production:** under LiteSpeed/FastCGI the worker writes to the web server, not to the player. How fast a player disconnect reaches PHP depends on server buffering. The supersede flag covers the case where PHP is not blocked; it needs a production-like test. |
| Q4 | **Early headers with other players:** VLC was observed. ExoPlayer, AVPlayer, Kodi and browsers must be checked. If the provider fails after early headers, the player sees a truncated response, not an HTTP error. |
| Q5 | **Players that open concurrent ranges** (e.g. AVPlayer, some browsers) are fundamentally incompatible with one connection; they will be cut and may retry in a loop. The provider would refuse them too. |
| Q6 | **A paused or stuck holder** blocks other subscribers until it closes (safety over availability). Optional opt-in maximum hold time or worker kill (approach F). |
| Q7 | **Single-host assumption** for `flock`; the lock directory must be on local disk. |
| Q8 | **PHP 8 handle lifetime:** the socket closes when the last reference is dropped; stack traces of exceptions can hold it (mitigations in §5). |
| Q9 | **`proxyHls`** uses a fixed upstream address and passes the client path through. Whether it uses the same provider account is unknown; it is listed for gating, pending clarification. |
| Q10 | **The scratch security changes are not yet in the main project.** The implementation should be built on top of them, or ported together, to avoid diverging copies. |
| Q11 | **Where `max_connections` comes from:** a configured value vs. the provider's `user_info` (cached). A configured value avoids extra provider requests; a mismatch would weaken the guarantee. |

---

## 8. Files to modify in a later implementation phase

| File | Change |
|---|---|
| `app/Http/Controllers/XtreamCodeController.php` | `proxyStream`, `relayUpstream`, `emitStreamHeaders`, `sendStreamError`; slot functions (`registerStreamSlot`, `isStreamSlotActive`, `touchStreamSlot`, `releaseStreamSlot`, `mutateStreamSlots`); HEAD handling; every caller of `proxyStream` (`streamLive`, `streamMovie`, `streamSeries`, `streamTimeshift`, `streamTimeshiftPhp`, `proxyHls`) to pass subscriber, stream id and kind so nothing is ungated. |
| `app/Services/Streaming/UpstreamConnectionGate.php` *(new)* | `flock`-based account gate |
| `app/Services/Streaming/StreamIntentRegistry.php` *(new)* | Holder, intent, supersede signalling (database cache) |
| `app/Services/Streaming/StreamMetadataCache.php` *(new)* | Size and type per stream for early headers, local HEAD and local 416 |
| `config/services.php` | `xtream.max_connections`, gate wait seconds, cross-subscriber policy, stall timeout, retry count |
| `.env.example` | Document the new variables (**not** `.env`) |
| `storage/framework/stream-locks/.gitignore` *(new)* | Lock directory |
| `tests/Feature/StreamingFixesTest.php` | Update the slot tests to the new semantics |
| `tests/Feature/UpstreamConnectionGateTest.php` *(new)* | Gate unit tests |
| `tests/Feature/StreamConcurrencyTest.php` *(new)* | T1–T12 (integration group) |
| `tests/Support/fake_provider.php` (or similar) *(new)* | Event-logging fake provider with Range/redirect/stall/refusal modes |
| `phpunit.xml` | Optional `integration` group for the multi-process tests |
| `tests/Feature/ProviderExposureTest.php` | Port from scratch together with the security changes; extend it to gate logs |

**No database migration is needed:** the lock is file-based and the cache table already exists.

---

## 9. Recommendation

**Yes, with stated conditions.** The recommended design (approach E – an account-level `flock` gate with supersede signalling, a progress-driven abort check, and early response headers from cached metadata):
- **guarantees** at most one open provider connection per provider account. A new upstream connection starts only after the previous one's cURL handle has been destroyed and its OS lock released;
- leaves **no permanent locks**, because a crashed worker's lock is released by the OS;
- **keeps VLC forward/backward seeking and startup probes working.** VLC is answered immediately and drops the old request itself, so there is no deadlock. The extra seek delay is expected to be in the millisecond range;
- **adds no retries** that create parallel connections;
- **keeps authentication** and the existing protections.

**What it cannot do with the current architecture, and must be accepted explicitly:**
1. Players that need two ranges at once will have one of them cut.
2. A paused or stuck holder blocks other subscribers until it closes.
3. With a single 1-connection provider account the entire platform serves one viewer at a time.
4. It assumes a single app host.

A plain lock, or supersede-only, should **not** be implemented: the first deadlocks VLC seeks, the second does not guarantee the limit.

Next step, if approved: implement in the **scratch copy** together with the pending security port, run T1–T13 and the local VLC E2E against the fake provider, and only then run a packet-capture-verified real-provider test.
