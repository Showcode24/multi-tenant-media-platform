# Phase 2D — One-Connection Streaming Gate: Implementation and Validation Report

**Date:** 14 December 2026
**Scope:** scratch copy of the application only (`xtream-local`), tested against a local fake provider.

**What was not touched:**
- the main project (only this report file was added to its root);
- production and Hostinger;
- the scratch `.env` (last modified 02:22, before Phase 2D started);
- provider credentials;
- the real provider (no contact and no playback);
- Stream Sources;
- redirect mode (still disabled);
- HLS (not in scope);
- packages (none installed).

**Status:** implementation accepted at review, subject to two closure checks. **Both closure checks PASS (§14).** Waiting for final review. Nothing deployed.

The report labels each statement as **observed** (measured in a run, with the evidence file named) or **assumed / not verified**.

---

## 1. Summary

The approved design is implemented as specified, with no change of architecture:
- an account-level OS file lock (`flock`) that is held for the whole life of the upstream connection;
- a separate intent registry for same-player handover;
- a trusted-metadata cache that allows early headers, local 416 answers and local HEAD answers.

| Area | Result |
|---|---|
| Automated tests T1–T12 (fake provider, timestamped evidence) | **PASS** — all 17 groups in the final consolidated run, including the T4c/T4d/T12F sub-groups |
| Extra checks: host aliases (ALIAS), regression (REG) | **PASS** |
| PHPUnit | **PASS** — 81/81 (58 existing + 23 new), 367 assertions |
| VLC 3.0.16 via the 8105 forwarder — MP4 and AVI (full seek plan and stop-during-download) | **PASS** |
| VLC — MKV safety checks | **PASS** |
| VLC — MKV playback after seeks | **PASS** with a valid, newly generated MKV (closure check 2, §14.2). The first MKV file was malformed, and its results stay recorded as INCONCLUSIVE (§9). |
| Deferred lock release (cURL handle still referenced at release time) | **PASS** (closure check 1, §14.1) |
| Maximum simultaneous upstream stream connections, in every run (provider-side TCP records) | **1** |

**Verdict:** PASS for the local Windows / `php -S` environment, with the stated limitations. P2 (Hostinger/LiteSpeed staging) and P3 (provider counting rules) remain open deployment gates (§12–13).

---

## 2. Files

All changes are in `scratchpad/xtream-local`.

**Backups taken before any change:**

| Backup (`scratchpad/p2d/`) | SHA-256 prefix |
|---|---|
| `XtreamCodeController.before_2d.php` | `3e0d3a69` |
| `services.before_2d.php` | `4004cad0` |

**New application files (`app/Services/Streaming/`):**

| File | Lines | Purpose |
|---|---|---|
| `UpstreamConnectionGate.php` | 134 | The account lock: fixed key `account`; `tryAcquire`, idempotent `release`, `withMeta` |
| `StreamIntentRegistry.php` | 127 | Holder record, latest intent per player, supersede markers, pruning |
| `StreamAdmission.php` | 134 | `enter` / `poll` / `leave` protocol (design review §2.2) |
| `StreamMetadataCache.php` | 144 | Trusted size and type only; TTL; cool-off after a mismatch |
| `RangeResolver.php` | 110 | Single-range parsing and resolution; exact verification of the upstream answer |
| `StreamTransfer.php` | 52 | Per-request state; a `WeakReference` to the cURL handle |
| `GateTrace.php` | 53 | Optional JSONL trace (only if `XTREAM_GATE_TRACE` is set); test-fault switch (only if `XTREAM_GATE_FAULTS=1`) |

**Modified files:**
- **`app/Http/Controllers/XtreamCodeController.php`** (1,865 → 2,369 lines; SHA-256 prefix `61b1e90e`, after the closure-check test hook in §14.1):
  - `proxyStream`, `relayUpstream`, `sendStreamError` and `emitStreamHeaders` were rewritten;
  - new helpers: `runGatedStream`, `relayAfterEarlyHeaders`, `relayNormal`, `finishGate`, `streamOwnerKey`, `clientFingerprint`, `emitPlannedHeaders`, `sendGateRefusal`, `injectWriteFault`;
  - the live, movie, series and timeshift route calls now pass the subscriber and the route kind.
- **`config/services.php`** (SHA-256 prefix `76051f35`): new `xtream.gate` block:

  | Setting | Default |
  |---|---|
  | `dir` | `storage/stream-gate` |
  | `wait_seconds` | 10 |
  | `poll_ms` | 25 |
  | `nodata_seconds` | 30 |
  | `supersede_check_ms` | 250 |
  | `metadata_ttl` | 21,600 s |
  | `metadata_cooloff` | 3,600 s |

  Every setting has an env override; none was set in `.env`.

**New tests:** `tests/Unit/Streaming/RangeResolverTest.php`, `StreamMetadataCacheTest.php`, `StreamAdmissionTest.php`.

**Test tools (in `scratchpad/p2d/`, not part of the application):**

| Tool | Purpose |
|---|---|
| `fake_provider.py` | Fake provider on port 18190: local media, fault modes, per-TCP-connection event log |
| `start_fake_worker.sh` | Starts a worker with the outbound guard and dummy credentials through the process environment |
| `run_tests.py` | T1–T12, ALIAS, REG |
| `vlc_validate.py` | VLC driver and analysis |
| `gate_cli.php` | Cross-process lock holder, hammer and state check |
| `check_isolation*.php` | Configuration and isolation checks; print booleans only |
| fixture scripts | Add, re-hash and remove the test subscribers |

**Evidence:**
- `p2d/results_final/` — final consolidated run: `results.json` plus one `*_events.jsonl` per test;
- `p2d/results_final_console.txt`;
- `p2d/results/` — earlier runs, VLC runs and `phpunit_testdox.txt`.

All lint checks pass.

---

## 3. Architecture and lock lifecycle

### 3.1 Lock key and file location

- **One fixed key, `account`** (`UpstreamConnectionGate::KEY`). It does not depend on the provider host, the URL, the stream id or the subscriber. Host aliases therefore cannot create a second lock. This was checked both statically and in a live test (§10, ALIAS).
- **Gate files** are in `storage/stream-gate/` (configurable with `XTREAM_GATE_DIR`), outside `public/`:

  | File | Role |
  |---|---|
  | `account.gate.lock` | The one-connection lock, held for the life of the upstream connection |
  | `account.meta.lock` | Short exclusive lock around each admission decision |
  | `account.holder.json` | Holder record: token, owner, player, pid, kind, start time |
  | `account.intent.{sha256(player)[:24]}` | Newest request token of each player |
  | `account.sup.{token}` | Empty "you have been superseded" markers |
  | `meta/{sha256(kind + "\n" + url)}.json` | Trusted metadata; contains no URL or credential |

- On Windows, `flock` maps to `LockFileEx`, which is a mandatory lock, so records are kept in files separate from the locks. Record files are written to a temporary file and then renamed into place (atomic).
- The source of truth is the OS lock on `account.gate.lock`. No in-memory PHP variable decides admission.

### 3.2 Acquire

1. `enter()` takes the meta lock, then tries `flock(LOCK_EX | LOCK_NB)` on `account.gate.lock`:
   - **Free** → write the holder record and the player's intent → **ACQUIRED**.
   - **Held by the same owner and the same player** → set this request as the player's newest intent, mark the holder superseded → **WAIT**.
   - **Otherwise** (another subscriber, another device, an unknown holder, or a HEAD request that may not wait) → **REFUSED**: HTTP 503 with `Retry-After: 5`. No upstream connection is opened.
2. A waiting request runs `poll()` every 25 ms, for at most 10 s:

   | `poll()` result | Condition |
   |---|---|
   | SUPERSEDED | A newer intent of the same player exists |
   | ACQUIRED | The gate became free |
   | REFUSED | Someone else took the slot |
   | WAITING | Otherwise |

3. The upstream cURL connection is opened **only after ACQUIRED**, with `FORBID_REUSE` and `FRESH_CONNECT`.

### 3.3 Hold

- The lock stays held through the whole relay, including retries and the extension fallback (one hold, sequential attempts).
- The write callback and the progress callback check every 250 ms for:
  - the supersede marker;
  - a client abort;
  - 30 s without data.

  Any of these stops the transfer.

### 3.4 Release (`finishGate`, idempotent)

1. The transfer ends and the `curl_close`/unset destroys the handle. A `WeakReference` confirms the handle is gone.
2. **If the handle is still alive, release is deferred** (trace event `release_deferred_handle_alive`). The lock is then freed when the process frees the handle or the request ends.
3. `leave()` takes the meta lock, clears this request's holder record, intent and supersede marker, and then runs `flock(LOCK_UN)` and `fclose`.
4. If the records cannot be updated, the code falls back to `releaseGateOnly()`. Stale records are harmless (§3.6).
5. `finishGate` runs from the `finally` block before the existing DB slot cleanup. It is also registered with `register_shutdown_function` for fatal errors. Both calls are safe because a flag stops the second one.

**Observed:**
- Upstream closed → lock released: 22–175 ms across the T tests; ≤ 236 ms in the VLC runs.
- The lock was never released before the provider saw the connection close.
- The deferred path (`release_deferred_handle_alive`) never occurred in a normal run. It was **exercised on purpose in closure check 1 (§14.1) and PASSED.**

### 3.5 Crash behaviour

When a process dies, the OS frees its lock.

**Observed (T9):**
- A CLI holder was killed with `taskkill /F`; the next request got 206 (870 ms, including Laravel boot).
- A worker was killed mid-stream:
  - the provider saw the connection reset 329 ms later;
  - another subscriber then played (206).

### 3.6 Stale records

A killed process cannot clean up its own intent record.

**Observed:** the worker killed in T9 left `account.intent.<hash>`. I identified it from its token in the trace and removed it during cleanup.

Stale records are harmless:
- A stale holder record is overwritten by the next real holder.
- A stale intent is overwritten by that player's next request.
- Both are pruned after 6 h.
- Admission never trusts a record over the OS lock: a free lock is always acquirable.

### 3.7 Mapping to the 12-step handover

| # | Step | Implementation | Observed (T2) |
|---|---|---|---|
| 1–2 | Request arrives; validate | Authentication, route, Range parse | `request_accepted` |
| 3 | Detect supersede | `enter` → WAIT; holder marked | — |
| 4 | Admission | — | `lock_attempt` |
| 5 | Early headers | Only with trusted metadata | Client had the headers **355 ms before** the new upstream opened |
| 6–7 | VLC closes the old request; detect it | Old relay sees `client_aborted` or `superseded` | — |
| 8 | Close the old upstream | Handle destroyed | — |
| 9 | Release the lock | — | Old upstream closed → old lock released: 28 ms |
| 10 | Acquire the lock | — | Old release → new acquire: 14 ms |
| 11 | Open the new upstream | — | New acquire → new upstream: 312 ms (existing DB slot registry, §11) |
| 12 | Relay | — | Exact bytes |

---

## 4. Player identity

- **Owner:** `s_{subscriber id}`, or `r_{reseller id}` for a reseller login. These keep reseller ids separate from subscriber ids.
- **Player:** owner + `sha256(client IP + "\n" + User-Agent)[:32]`.
- **IP:** Laravel `$request->ip()`. No trusted proxies are configured, so this is `REMOTE_ADDR`.
- **Policy (as approved):**
  - A different subscriber gets 503.
  - The same subscriber on a different fingerprint gets 503 with `Retry-After`.
  - Only the same subscriber **and** the same fingerprint may supersede.
  - No request can supersede another subscriber's stream: `enter` compares owner and player before it marks anything.

**This is not a device identifier.** Its limits:
- **Shared NAT:** two identical players (same IP, same User-Agent) count as one player. The second device's seek-like request supersedes the first. The other subscribers and the 1-connection limit are unaffected; the effect stays inside that one subscriber.
- **Changing User-Agent or IP** (a client that varies its User-Agent, or a mobile IP change mid-stream): the new request looks like a new device and gets 503 until the old stream ends.
- **Behind a reverse proxy or CDN:** if LiteSpeed or a CDN on Hostinger puts its own address in `REMOTE_ADDR`, every client shares one IP and only the User-Agent separates them. This must be checked in P2.
- **Shared credentials:** the same credentials used on two devices are deliberately not treated as one player.

In every one of these cases the safety property still holds: there is never more than one upstream connection. Only availability (who gets refused) changes.

---

## 5. Metadata (early headers, local 416 and HEAD)

**Sources:** only a validated provider answer that this application received:
- a **206** with `Content-Range: bytes a-b/S` (where 0 ≤ a ≤ b < S); or
- a **200** with a numeric `Content-Length` and no content encoding (or `identity`).

The `Content-Type` must be present. Nothing is learned from client input or catalogue data, and size and MIME type are never invented.

**Scope:** movie and series routes only. Live and timeshift never get early headers.

**TTL and conflicts:**
- Entries expire after 6 h.
- A conflicting answer (different size or type) invalidates the entry and blocks re-learning for a 1 h cool-off.
- An upstream answer that does not match the early headers invalidates the entry too (T12d).

**Uses:**

| Situation | Answer |
|---|---|
| Seek with trusted metadata | Early 200/206 headers |
| Unsatisfiable range with trusted metadata | Local 416 with `Content-Range: bytes */S` |
| HEAD with trusted metadata | Local answer, no upstream connection |
| HEAD without metadata | Passes through the gate (2-byte probe); cannot supersede |
| No metadata, ineligible Range, or `If-Range` | Normal path; the provider decides |

**After early headers:** the upstream answer is verified exactly — the same `Content-Range` triple, or a 200 with the full length — and then limited to the promised byte count.
- If the answer is 503-class **before any body byte**, the request is retried up to 3 times in sequence.
- Any other mismatch ends the response, never pads or alters it, and invalidates the metadata.

**Observed:**
- **T10:** every form was correct — local 416 (×2), HEAD 200 and HEAD 206, all with no provider connection; HEAD and 416 without metadata.
- **T12a–d:** correct behaviour.
- **First T12 re-run:** the metadata was still in the cool-off from the previous run, so no early headers were sent. Every failure then came back as a plain status (500 / 503 / 502) with no partial body. This shows the cool-off works; for the next run the harness clears metadata at the start of T12 (fixture reset, recorded in the evidence).

---

## 6. Relay integrity

- Headers and body are separate: the header callback never writes body bytes, and no error page is ever written after the headers have been sent.
- If an exception happens after the headers were sent, it is reported and the response simply ends.

**Byte comparisons (observed):**

| Test | What was compared | Result |
|---|---|---|
| T1 | Full 180,701,639-byte MP4 (SHA-256) | Identical |
| T10 | Full GET of MP4, MKV, AVI and MKV-labelled-AVI | Identical |
| T10 | Eight range forms, including edge cases (`0-0`, last byte, end beyond file size, suffix larger than the file) | Identical |
| T10 | Five early-header forms | Identical, including the exact end of the response |
| T2–T4, T7b/d, T11, T12 | Every delivered body | Exact at its offset |
| T11 | 100 concurrent requests | Every delivered body exact |

No dropped, duplicated or altered bytes were found in any run.

---

## 7. Automated tests (final consolidated run)

**Environment:**
- Scratch application; workers started with `php -S`, `zend.exception_ignore_args=On`, `display_errors=Off`.
- `XTREAM_HOST` set to the fake provider on 127.0.0.1:18190, with dummy credentials, set through the **process environment**; `.env` was not changed. Laravel's dotenv never overwrites variables that are already set.
- Redirect disabled.
- Outbound guard: all HTTP(S) except 127.0.0.1/localhost goes through a dead proxy (127.0.0.1:9).

**Isolation checks before the tests (observed):**
- the effective host was the fake one and the credentials were the dummies;
- `allow_redirect` was false and the configuration was not cached;
- the gate directory was inside `storage`;
- a non-local request failed with "Failed to connect … over proxy 127.0.0.1".

**Clocks:** Python `perf_counter_ns` (driver and fake provider) and PHP `hrtime` use the same QueryPerformanceCounter timebase. I verified that PHP timestamps fall inside the Python window.

**Common checks in every test:**
- maximum simultaneous upstream **stream** connections ≤ 1, from the provider's TCP accept and close records;
- every connection closed before the next one opened;
- dummy credentials on every upstream request.

All three held in every test.

| Test | Result | Key observed facts |
|---|---|---|
| **T1** initial playback | PASS | Full file exact; 1 upstream connection; trace order correct; handle gone before release; acquire → upstream 50 ms; upstream closed → release 175 ms |
| **T2** forward seek (worker → worker) | PASS | Early headers 355 ms before the new upstream; closed → released 28 ms → acquired 14 ms → opened 312 ms; path = handover; exact bytes |
| **T3** backward seek | PASS | Early headers; gap 77 ms; exact |
| **T4** repeated and rapid seeks | PASS | 6 consecutive seeks over 5 workers, all 206 and exact (headers 0.9–1.1 s: Laravel boot). Rapid seeks: all 3 got headers; the newest was exact; 1 stale upstream opened, **0 after a newer request** arrived; the superseded waiter gave up |
| **T4c** supersede without the client closing | PASS | Old relay stopped (`superseded`); old response ended by the server 394 ms after the new headers |
| **T4d** old client blocked (not reading) | PASS | New request acquired only **after** the old upstream closed. `php -S` aborted the blocked write after about 7.2 s, giving `client_aborted`. Safety came before availability |
| **T5** different subscriber or device | PASS | Subscriber B: 503 + `Retry-After: 5` (same title and other title); A on another User-Agent: 503; B HEAD answered locally; no upstream for any refusal; A kept playing |
| **T6** client disconnect | PASS | Client close → upstream closed 22 ms → lock released 35 ms. Blocked-writer variant: 0.8 ms / 37 ms. Subscriber B then played |
| **T7** provider failures (a–g) | PASS | a) 503: 3 sequential attempts, client got 503. b) 503 once then success: exact. c) 404: 404. d) cut after 1 MiB: exact 1 MiB, then EOF. e) reset: 502. f) stall: stopped at about 31 s. g) no answer: 502 at about 31 s. 7 locks acquired and 7 released; gate clean |
| **T8** cross-process contention | PASS | 6 CLI processes for 8 s: **511 lock holds, 0 overlaps**, every process got the lock. A lock held by 18201 was respected by 18202, 18203, 8101 and 8102 (all 503) |
| **T9** process termination | PASS | CLI holder → 503; killed → free at once (206). Worker killed mid-stream → provider reset after 329 ms → B 206. Killed processes leave only harmless records (§3.6) |
| **T10** range integrity and metadata | PASS | See §5 and §6 |
| **T11** concurrent stress | PASS | 100 requests (5 rounds × 20; 5 workers; 2 subscribers; 2 devices): 206 × 68, 409 × 10, 503 × 22; 62 upstream connections, all sequential; maximum overlap 1; every delivered body exact; gate clean |
| **T12** handover failures | PASS | a) exception after early headers: 206, then 0 bytes, no error page; the next request was normal. b) waiter that disconnected: handled. c) 503 × 3 after early headers: 3 sequential attempts, then the response ended. d) reset after early headers: metadata invalidated, next request served from the provider's own answer and exact. 8 locks acquired and 8 released |
| **T12F** exception or fatal error in the callback | PASS | e) exception: caught, `callback_exception`, handle destroyed; provider connection closed 48 ms **before** the release. f) fatal error (memory exhausted): upstream closed (reset), lock released 147 ms later by the shutdown path; the next subscriber played (206) |

**PHPUnit: 81/81, 367 assertions** (log: `p2d/results/phpunit_testdox.txt`). The 23 new unit tests cover:
- range parsing and resolution, including ineligible forms and exact upstream verification;
- the metadata trust rules: never invents type or size, rejects encoded 200s, conflict → block, TTL and cool-off, corrupt files;
- admission with two independent lock handles:
  - other subscriber refused;
  - other device refused;
  - same player supersedes, then acquires;
  - a stale waiter is superseded and never acquires;
  - a waiter is refused if another subscriber takes the slot;
  - HEAD never supersedes;
  - idempotent `leave`;
  - an unknown holder is refused;
  - the key does not depend on the host.

---

## 8. Upstream concurrency evidence

**How it was measured:** the fake provider logs every TCP accept, request, response and close (`perf_counter_ns`), per connection id, and classifies API and stream connections. The analysis rebuilds the intervals and computes the maximum overlap. It pairs each connection with the application's `lock_acquired` and `lock_released` events.

**Observed:**
- Maximum overlap was **1** in every T test, ALIAS, REG, and every gated VLC run.
- Every consecutive pair satisfied `old closed ≤ new opened`.
- Every upstream connection opened after its request acquired the lock, and closed before that lock was released (VLC runs, checked connection by connection).
- The **no-gate VLC control run** (VLC directly against the fake provider) reached an overlap of **2**. This confirms the measurement can detect a violation.

---

## 9. VLC validation

**Path:** VLC 3.0.16 → **8105 forwarder** (left untouched; PID 4296) → workers 8101/8102. Both workers were restarted against the fake provider with dummy credentials and the outbound guard, and never connected to the real provider.

**Media:** local test files: MP4, MJPEG AVI with a clock overlay, and MKV.

**Seek plan:**
- forward 50 %, backward 10 %, forward 80 %, backward 30 %;
- then 3 rapid seeks (60 %, 15 %, 70 %);
- pause and resume; 12 s continuation; stop.

**Results:**

| Run | Playback | Upstream connections | Maximum overlap | Old closed ≤ new opened (gaps) | Lock order per connection | After stop |
|---|---|---|---|---|---|---|
| MP4 (full plan) | **PASS**: start; pause holds and resume advances; all 5 seek rounds resumed near target (59→63, 11→18, 95→102, 35→41, 83→89 s); continuation | 8 | **1** | all (85–1,482 ms) | all OK | gate clean, 8/8 locks |
| AVI (full plan) | **PASS**: all rounds resumed (60→66, 12→18, 96→103, 36→42, 84→91 s); continuation | 9 | **1** | all (85–3,308 ms) | all OK | gate clean, 9/9 locks |
| MP4 (stop while downloading) | **PASS** | 2 | **1** | — | all OK | active upstream closed **25 ms** after `stop`; gate clean |
| AVI (stop while downloading) | **PASS** | 3 | **1** | — | all OK | active upstream closed **13 ms** after `stop`; gate clean |
| MKV (full plan, gated) | **INCONCLUSIVE** | 16 | **1** | all (59–17,801 ms) | all OK | gate clean, 16/16 locks |
| MKV control (no app, no gate) | Same failures as the gated run, plus position 0 after later seeks | 12 | **2** | — | — | — |

**Supporting evidence:**
- **Snapshots** (AVI clock overlay) match the targets: the backward seek to 12 s shows **00:14** (frame 372) and the forward seek to 96 s shows **01:38** (frame 2472). These are real decoded frames.
- **8105 forwarder trace:** every VLC request passed through 8105 to 8101/8102. One MP4 request was a VLC end-of-file probe answered locally with 416 and no upstream connection.

**MKV analysis (observed):**
- The file declares a duration of 06:59:13 (25,153 s), but its timestamps start at about 25,034 s.
- A local file-playback control showed the same timeline, so this is a property of the media.
- The first two MKV attempts are kept as evidence:
  - **Attempt 1:** seek targets were fractions of the declared length, so they fell outside the content.
  - **Attempt 2:** the timeline origin was measured as 0.

  The driver was then made origin-aware.
- In the gated run, VLC resumed slowly (16–24 s) and drifted around the targets.
- The **no-gate control** with the same driver showed the same or worse behaviour, so the gate is not the cause.
- No well-formed MKV could be produced without installing ffmpeg or mkvmerge, which is not allowed.
- **Conclusion:** MKV safety PASS; MKV playback quality INCONCLUSIVE (media-limited). MKV byte integrity was proven separately in T10.

**Stop runs:**
- In the full-plan runs, VLC had already downloaded the whole file before `stop`, because the fake provider's 3 MB/s exceeds the playback rate. Those runs therefore did not exercise "stop closes the upstream".
- I added a stop-during-download run for MP4 and AVI (results above).
- The first stop attempt is kept as evidence: the driver recorded the stop time **after** the RC command's 0.5 s wait. The trace showed the upstream closing 17 ms after the real stop. The timestamp was corrected and the run repeated.

---

## 10. Regression

| Check | Result |
|---|---|
| MP4, MKV, AVI, and MKV labelled AVI; full and ranged | PASS (T1, T10) |
| Range and seek | PASS (T2–T4, T10) |
| Timeouts and provider errors | PASS (T7, T12) |
| Wrong password → 403, provider not contacted | PASS (REG) |
| Unknown username → 403, provider not contacted | PASS (REG) |
| `?redirect=1` → 403 "redirect is disabled", no `Location` header | PASS (REG) |
| `player_api` login and `get_vod_info`: no provider host, credentials or `direct_source` URL in the body or headers | PASS (REG) |
| M3U playlist: no provider host or credentials | PASS (REG) |
| Unknown `player_api` action refused, provider not contacted | PASS (REG). The Laravel route returns **400**. The legacy `public/player_api.php` wrapper returns the same refusal body with HTTP **200**, because it forces 200 on every answer. This predates Phase 2D and also exists in the main project; not changed |
| Live stream: relays and occupies the slot (other subscriber 503); released on close | PASS (REG) |
| Series and timeshift routes through the gate | PASS (REG) |
| Credential sanitising and catalogue (ProviderExposureTest, XtreamUpstreamConfigTest, XtreamCodeTest, StreamingFixesTest) | PASS (PHPUnit) |
| Host aliases: holder via `127.0.0.1`, contenders via a worker configured as `localhost` — B gets 503, other device 503, same player hands over on the shared lock; 2 connections, never 2 at once | PASS (ALIAS) |
| Evidence scan: no real provider host, username or password in any of 123 Phase 2D evidence files | PASS |

**Fixture issue found and fixed.** The first REG run returned **500** for a wrong password. Cause:
- My temporary test accounts had a non-bcrypt value in the `password` column, so Laravel's `Hash::check` threw instead of returning false.
- The real subscriber's `password` column is bcrypt, and this code path was not changed in Phase 2D.
- I re-hashed only the two test rows, and the check then returned 403.

**Pre-existing robustness defect (not fixed, out of scope):** any subscriber row whose `password` column holds a non-bcrypt value gets a 500 on a wrong password.

---

## 11. Limitations (known, accepted or open)

1. **HLS (`proxyHls`) is not gated.** It is out of scope as agreed. HLS playback can open provider connections outside the one-connection limit.
2. **Catalogue and API calls are not gated.** These include `player_api` passthrough, `get_vod_info` during extension fallback, and EPG. Whether the provider counts them as connections is P3.
3. **Tested only on Windows with `php -S`.** `flock` on Linux (advisory, per open-file-description) has different semantics from Windows `LockFileEx`. The design relies only on the common subset (exclusive non-blocking lock; freed by the OS on process exit), but this is **not verified on Linux** → P2.
4. **`php -S` aborted a blocked write after about 7–11 s** (T4d). That freed the slot for the new request. PHP-FPM/LiteSpeed may keep a non-reading client's write blocked longer; until then that client keeps the slot (safety before availability). The 30 s no-data timeout covers the provider side only → P2.
5. **The existing DB slot registry adds about 310–360 ms** between acquiring the lock and opening the upstream connection. It was left unchanged.
6. **Laravel boot without OPcache takes 0.7–2 s per request** locally. Production with OPcache is expected to be faster (assumption).
7. **Fatal-error and deferred releases rely on PHP request teardown** to close the lock file. Observed in the safe order in T12F-f and in both closure-check-1 variants (§14.1). The provider connection is already closed when `curl_exec` returns (`FORBID_REUSE`), whether or not the handle object is still alive. The order in which PHP frees the handle object and closes the lock file at teardown is not controlled by the application and was not timed separately.
8. **Crashed processes leave stale intent or holder records.** They are harmless (§3.6) and pruned after 6 h.
9. **Multi-range requests and `If-Range`** are never answered early or locally; the provider decides. The pre-existing multipart defect (design review §3.5) was not fixed.
10. **Single host only.** The lock is local to one machine's filesystem; several web servers would need a shared lock (not designed).
11. **Player identity limits:** see §4.
12. **Metadata cool-off:** after a mismatch, early headers are off for that title for 1 h. Seeks still work but are slower.
13. **The legacy `public/player_api.php` wrapper forces HTTP 200** on every answer (pre-existing; §10).

---

## 12. Outstanding deployment gates

**P2 — Hostinger/LiteSpeed staging (not started).** Verify:
- `flock` behaviour on the host filesystem: local disk, not NFS; the gate directory is outside the web root and persistent;
- PHP worker model and limits (LSAPI children; `max_execution_time` for long streams);
- output buffering off and early flush working (`X-LiteSpeed-Buffer: no` is sent);
- how a blocked write to a non-reading client is ended (limitation 4);
- `REMOTE_ADDR` behind LiteSpeed or a CDN (player identity, §4);
- shutdown-function behaviour on fatal errors under LSAPI;
- the same VLC seek, stop and concurrency checks on staging, with the real worker model.

**P3 — provider counting rules (not started).**
- Does the provider count API calls or HLS segment requests as connections?
- How long after a TCP close does the provider free its own slot? Locally, the next connection opened 13–3,300 ms after the previous one closed. If the provider frees its slot later than that, it could refuse a seek even though the application is correct.
- Must be measured on the real account, with separate approval.

---

## 13. Verdict

**Final acceptance criteria:**

| Criterion | Status | Evidence |
|---|---|---|
| Lock works across processes | **PASS** | T8 (511 holds, 0 overlaps, 6 processes); T9; StreamAdmissionTest |
| Never more than 1 upstream connection | **PASS** | Maximum overlap 1 in all T tests, ALIAS, REG and every gated VLC run (provider TCP records); the no-gate control reached 2 |
| Old upstream closes before the new one opens on seek | **PASS** | Every consecutive pair in every run; per-connection lock order in VLC |
| VLC resumes after forward and backward seeks | **PASS for MP4, AVI and MKV**. MKV used a valid generated file (closure check 2); the malformed original file stays INCONCLUSIVE | §9, §14.2 |
| Byte-exact content | **PASS** | T1, T10, T11 and all handover tests |
| Different subscribers cannot bypass the limit | **PASS** | T5, T8, T11, ALIAS, REG (live), unit tests |
| Disconnects release the upstream and the lock | **PASS** | T6, T12b, T12F, T9, VLC stop runs (13–25 ms), deferred-release path (§14.1) |
| No stale locks or connections | **PASS** | Gate free after every test. The only leftovers were records from deliberately killed processes: harmless, identified and removed (§3.6) |
| Regressions pass | **PASS** | §10; PHPUnit 81/81 |

**Overall: PASS, scoped to local Windows `php -S` against a fake provider.** No critical criterion failed. Nothing was weakened and no other architecture was introduced. Every test-harness correction during the work is recorded above:
- T4/T4c harness fixes;
- T4d check reworked to the safety property (an old FAIL entry remains in `p2d/results/results.json`);
- T10 holder setup;
- the T12 metadata fixture reset;
- the T12c trace event;
- the REG password fixture;
- the MKV driver origin fix;
- the stop timestamp fix.

Deployment is **not** ready until P2 and P3 have passed.

### Cleanup state

- Temporary test subscribers (ids 2 and 3) deleted; 1 subscriber remains.
- Test workers (18201–18204, 8101, 8102) and the fake provider stopped.
- 8101 and 8102 were never connected back to the real provider.
- The 8105 forwarder was left running and untouched.
- Gate directory clean: lock files only, no records, no metadata.
- Backups and all evidence are kept in `scratchpad/p2d/`.

### Recommendations (carried over)

- Delete the account-1 environment backup `xtream-local.env.account1-20261214-022240`.
- Rotate the provider credentials that appeared in earlier scripts.

---

## 14. Closure checks (after review)

The review accepted Phase 2D subject to two focused checks. Both were run in the same isolated setup:
- scratch application only, fake provider on 127.0.0.1:18190, dummy credentials, outbound guard;
- temporary test subscribers A and B, re-created for the checks and deleted afterwards.

The full T1–T12 suite was **not** repeated, because neither check found a regression. PHPUnit was re-run because a test-only hook was added to the controller: **81/81 PASS**.

Evidence: `scratchpad/p2d/results_closure/`.

### 14.1 Check 1 — deferred lock release (handle still referenced): **PASS**

**Method:**
- New test-only fault `leak_handle_reference`. It is active only when `XTREAM_GATE_FAULTS=1` **and** the request carries `X-Gate-Fault`; otherwise it does nothing.
- The fault stores an extra reference to the cURL handle in a static array, so the handle outlives `relayUpstream`. This simulates a leaked reference.
- A separate CLI process (`gate_watchfree.php`) probes the OS lock every 1 ms and timestamps (`hrtime`) the first moment it is free.
- Subscriber B then requests the same title through another worker.

Script: `check_deferred.py`.

**Two variants:**

| Variant | Description |
|---|---|
| (a) completed | Bounded range `bytes=1000000-2999999`, read to the end |
| (b) client disconnect | `bytes=20000000-`, client resets after 1 MiB |

**Observed:**

| Measurement | (a) completed | (b) client disconnect |
|---|---|---|
| Request A bytes exact | 206, 2,000,000 B | 206, 1,048,576 B |
| Handle still alive after the relay dropped its own reference | yes | yes |
| Release deferred (`release_deferred_handle_alive`) | in `finally` **and** in `shutdown` | in `finally` **and** in `shutdown` |
| Provider saw A's connection close | when `curl_exec` returned (EOF) | 0.3 ms after `curl_exec` returned (reset) |
| A's upstream closed → OS lock observed free (at request teardown) | **+47.8 ms** | **+29.9 ms** |
| Next request (subscriber B, other worker) | 206, exact bytes, acquired after the lock became free | 206, exact bytes, acquired after the lock became free |
| Upstream connections / maximum overlap | 2 / **1** | 2 / **1** |
| A closed → B opened | +1,271 ms | +1,432 ms |

**Conclusions:**
- While any reference to the handle exists, the application never releases the lock itself.
- The lock is freed only when the request ends.
- The provider connection was already closed by then, because `FORBID_REUSE` makes libcurl close the connection when the transfer ends, whatever the handle's reference count.
- The next request acquires normally, and connections never overlapped.

**Side effect (observed):** the deferred request never ran `leave()`, so its intent record stayed behind (`account.intent.<hash of subscriber A's player>`).
- It is harmless (§3.6): the next holder overwrote the holder record, and the stale intent would be overwritten by that player's next request or pruned after 6 h.
- It was removed during cleanup.

**Not timed separately (assumption):** the order in which PHP frees the handle object and closes the lock file during teardown. It does not affect safety, because the TCP connection is closed before teardown starts.

### 14.2 Check 2 — VLC with a valid MKV through 8105: **PASS**

**The test file:**
- No MKV tool is installed, and none was installed.
- I wrote a small Matroska writer, `p2d/make_mkv.py`, that uses no external tools. It takes the 3,000 MJPEG frames of the AVI test pattern (640×360, 25 fps, clock overlay) and writes `diag/media/7770500.mkv`:
  - 83,547,532 bytes; SHA-256 prefix `e020679c`;
  - codec `V_MJPEG`; timestamps start at 0; Duration 120,000 ms;
  - 120 one-second clusters, every frame a keyframe;
  - a SeekHead pointing to Info, Tracks and Cues; 120 cue points at the end of the file.
- The fake provider serves it as stream id 7770500 (`video/x-matroska`).
- The implementation was **not** changed for MKV.

**File validity (local VLC playback, no network):**
- position 4 s after 5 s of playback; length 120 s;
- cues loaded, with no MKV warnings in the log;
- seeks to 60, 15 and 100 s landed at 61, 16 and 101 s and kept advancing.

**VLC 3.0.16 → 8105 → 8101/8102 → fake provider (full plan):**

| Check | Result |
|---|---|
| Initial playback | PASS |
| Pause holds position; resume advances | PASS |
| Forward 50 % (target 60 s) | Resumed; 66 s five seconds later |
| Backward 10 % (12 s) | Resumed; 18 s |
| Forward 80 % (96 s) | Resumed; 102 s |
| Backward 30 % (36 s) | Resumed; 42 s |
| Rapid 72 → 18 → 84 s | Resumed; 90 s |
| Continuation after the last seek | PASS |
| Upstream connections / maximum overlap | 10 / **1** |
| Old closed ≤ new opened (every pair) | PASS (71–3,039 ms) |
| Lock acquired before each connection opened, released after it closed | PASS, 10/10 (release at most 102 ms after close) |
| After stop | No upstream open; 10 locks acquired and 10 released; gate free, no records |
| Path | All 10 requests went through 8105 to 8101/8102 |

**Snapshots:** the backward seek to 12 s shows **00:15** (frame 395), and the forward seek to 96 s shows **01:39** (frame 2489). Both are decoded frames at the right positions.

**Conclusion:** the earlier MKV result was caused by the malformed test file. With a valid MKV, VLC plays, seeks forward and backward, and resumes through the gate.

### 14.3 Known exclusions (by agreement; not defects of Phase 2D)

1. HLS (`proxyHls`) is not gated.
2. Catalogue and API calls (`player_api` passthrough, `get_vod_info`, EPG) are not gated; whether the provider counts them is P3.
3. Deployment and Hostinger/LiteSpeed behaviour (P2): Linux `flock`, LSAPI worker model, blocked-write timeout, `REMOTE_ADDR` behind a proxy, early flush.
4. Provider counting rules and slot-release timing (P3).
5. Redirect mode (stays disabled).
6. Other players than VLC 3.0.16, and HTTP/2.
7. Multi-server deployment (the lock covers one host only).
8. Multi-range and `If-Range` requests are never answered locally; the provider decides.

### 14.4 Outstanding unrelated defects (pre-existing; not fixed in Phase 2D)

1. A wrong password returns **HTTP 500** instead of 403 for any subscriber row whose `password` column is not bcrypt: `Hash::check` throws. The real subscriber row is bcrypt, so it is not affected today.
2. The legacy `public/player_api.php` wrapper forces **HTTP 200** on every answer, including the refusal of unknown actions; the Laravel route correctly returns 400. The body and security behaviour are correct.
3. The multipart / multi-range defect noted in design review §3.5.
4. The existing DB slot registry adds about 310–360 ms between acquiring the lock and opening the upstream connection (performance only).
5. Hardcoded provider defaults and an HLS host in the controller, and credentials in the seeders and in scripts (noted in earlier phases; credential rotation recommended).

### 14.5 Final cleanup state (after the closure checks)

- Temporary test subscribers (ids 2 and 3) deleted; 1 subscriber remains; no test accounts left.
- Processes started by me are stopped: fake provider, workers 18201/18202, 8101/8102.
- Only the 8105 forwarder is still listening, untouched.
- Gate directory: `account.gate.lock` and `account.meta.lock` only. No holder, intent or supersede records; metadata cache empty.
- **Kept as test assets:**
  - the generated MKV `diag/media/7770500.mkv`;
  - the scripts and evidence in `scratchpad/p2d/`;
  - the test-only `leak_handle_reference` hook. It does nothing unless `XTREAM_GATE_FAULTS=1`; like the other fault hooks, it must stay disabled (the default) in any deployment.
- The main project, production, the scratch `.env` and the real provider were not touched. Nothing was deployed.

### 14.6 Closure verdict

| Closure check | Result |
|---|---|
| 1. Deferred lock release: next request acquires, no overlap | **PASS** |
| 2. Valid MKV through 8105: playback, forward seek, backward seek, resume | **PASS** |

**Phase 2D local streaming fix: PASS. Ready to close**, with P2 and P3 still open as deployment gates.
