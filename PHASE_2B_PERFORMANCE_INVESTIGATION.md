# Phase 2B – AVI Backward-Seek Verification and Streaming Performance Investigation

**Date:** 2026-12-14
**Environment:** scratch copy `xtream-local` only, entry point `http://127.0.0.1:8105`, provider account 2 (max 1 connection)
**Application code / `.env` / credentials:** not modified. Production: not touched.

---

## 0. Summary

| Question | Answer |
|---|---|
| Does AVI backward seeking work? | **Yes – visually confirmed.** Playback resumed 4.9 s after the seek; two snapshots taken 2 s and 6.7 s after resumption show a moving scene. |
| Why ~3+ s of buffering after every seek? | Three stacked delays, all measured: **(a)** ~2.4–3.3 s until the first byte reaches VLC (local app start-up ≈0.7–1.2 s + provider ≈1.2–2.6 s, which includes **two provider connections per request**); **(b)** the slow first second of every new download (0.15–0.22 MB in the first second, then 8–10 MB/s); **(c)** VLC must download and decode from the **previous keyframe** – 7.0 s before the target on the forward seek, 2.5 s on the backward seek – plus its 1 s network cache. |
| Why did the "AVI" start slower? | The "AVI" title **is not an AVI file**: it is a Matroska (MKV) file written by mkvmerge, published by the provider with a `.avi` name. Its index (Cues) and Tags are stored at the **end** of the file, so VLC made **5 sequential requests** (start → end → start → end → start) before playing. Each request costs 2.0–3.7 s before its first byte, even for 808 bytes. Request latency, not bandwidth, is the bottleneck. |
| Important safety finding | The app briefly held **2 simultaneous connections to the provider** (≈0.4–1.3 s at a time) during start-up and during each seek. This is caused by VLC opening the new request before closing the old one. The provider accepted every request (no refusals), but it does briefly exceed the account's 1-connection limit. **This also corrects the Phase 2A report**, whose coarse sampling stated "never more than 1". |

---

## 1. What was run

### 1.1 Provider traffic in Phase 2B
- **1** account-info request (approved one-request check) before the test: Active, max 1, **0 active**.
- **1** AVI playback session in **one** VLC instance through 8105. VLC made 7 HTTP requests to the app; each one produced a relayed provider request.
- No catalogue requests, no retries, no other playback.

### 1.2 Test-harness instrumentation (no application code or configuration changed)
| Item | Purpose |
|---|---|
| `diag/two_worker_front_trace.py` | Replaced my test-only forwarder on port 8105 (same 2-worker least-busy behaviour). Per request it records Range, status, Content-Range/Type/Length, time to first response byte, bytes over time and which side closed. Only the stream id is logged, not the URL. |
| `diag/conn_poller.py` | Polled app → provider TCP connections every ~0.3 s. Records counts and local ports only, never the provider address. |
| VLC relaunched with `--file-logging --log-verbose=2` | Gives demuxer, seek-preroll and buffering messages. Still a single VLC session. |
| `diag/bench_local.php`, local `curl` timings | Measured local request cost without contacting the provider. |
| `diag/vlc_avi_seek_verify.py` | Test driver. Polls the position every ~0.3 s with wall-clock event times, and verifies that each snapshot file exists. |

All new logs were scanned for the provider host, username and password, in plain and URL-encoded form: **0 occurrences** in each file. The application log had **0 new lines** during the test.

---

## 2. Part 1 – AVI backward-seek verification

**Movie:** "Tom Of Your Life [MULTI-SUB]", stream 40423, catalogue extension `.avi`, 92:07, 720×325.

Sequence: start → play to 00:10 → **positioning seek** to 50 % (46:03) → **backward seek** to 10 % (09:12) → wait for resumption → two snapshots → stop. The positioning seek reproduces the Phase 2A conditions (46:06 → 09:12).

| Time (s from start) | Event |
|---:|---|
| 0.20 | Play requested |
| 18.08 | Position starts advancing (00:01) – start-up 17.9 s, consistent with 17.8 s in Phase 2A |
| 28.46 | Forward seek sent (00:11 → 46:03) |
| 28.71 | VLC *displays* 46:03 (VLC updates the shown position immediately – see note) |
| 35.21 | **Playing again** at 46:04 – 6.75 s after the seek |
| 38.64 | **Backward seek sent** (46:07 → 09:12) |
| 38.90 | VLC displays 09:12 |
| **43.68** | **Playing again** at 09:13 – **4.93 s after the seek** |
| 46.29 | Snapshot 1 saved, position 09:15 |
| 50.90 | Snapshot 2 saved, position 09:20 – `is_playing=1`, position advancing |
| 51.52 | Stop sent |
| 52.60 | App → provider connections **0** (1.1 s after stop); still 0 three seconds later |

### 2.1 Evidence of playback after the seek
- `diag/snaps/snap-2026-12-14-02h44m27s589.png` (09:15) and `snap-2026-12-14-02h44m32s255.png` (09:20): the same in-car scene, 4.7 s apart, with visible changes (passenger position, a jar entering the frame, the road ahead). These are real decoded frames from a moving picture.
- VLC log: `seek: preroll{ req: 552000001, start-pts: 549466001 … }`, `end of video preroll`, `Stream buffering done (3587 ms in 118 ms)`.
- The forwarder trace shows request #17 (`Range: bytes=144763148-`) answered **206** and delivering 24.3 MB before stop.

### 2.2 Why the Phase 2A snapshot was missing (likely, not proven)
The Phase 2A driver took the snapshot about 4.8 s after the backward seek, and at that moment VLC was not yet playing. This test shows resumption takes about 4.9–6.7 s. After a seek VLC flushes its picture, and until the first new frame is decoded there is no picture to capture. In this test, snapshots taken after resumption was confirmed were saved every time.

> **Measurement note.** Phase 2A reported "reached target after ~4.8 s". That figure was mostly the driver's own fixed waits (1 s + poll + 3 s + poll). VLC shows the target position within ~0.2 s, but playback actually resumes later (4.9–6.7 s here).

---

## 3. Part 2 – Seek-buffering investigation

### 3.1 Measured timeline of the two seeks
| | Forward seek | Backward seek |
|---|---:|---:|
| Seek sent → VLC request reaches 8105 | 0.00 s | 0.00 s |
| Range requested | `bytes=719275203-` | `bytes=144763148-` |
| Request → first byte to VLC (TTFB) | **3.34 s** | **2.42 s** |
| First byte → playback resumes | **3.41 s** | **2.61 s** |
| **Total seek → playing** | **6.75 s** | **5.04 s** |
| Old connection closed by VLC | 0.02 s after new first byte | same pattern |

### 3.2 Where the time goes
**A. Time spent processing the request locally ≈ 0.7–1.2 s per request (measured).**
- Requests that never reach the provider, sent via 8105:
  - `/up`: 0.73–1.21 s;
  - a movie URL with a wrong local login (rejected with 403 before any provider contact): 0.68–1.20 s.
- The app's own movie-path steps add only ≈ 70 ms (medians):
  - subscriber authentication: 1.3 ms;
  - content lookup: 2.5 ms;
  - cached extension lookup: 2.2 ms (catalogue scan, if the cache is cold: 12 ms);
  - stream-slot register + release (SQLite cache lock): 48.5 ms.
- The rest is Laravel starting up on every request under `php -S` **with no OPcache loaded** in the scratch PHP. This is a property of the test environment; production (PHP-FPM/LiteSpeed, possibly with OPcache) must be measured separately.
- The forwarder added ≤ 3 ms, and every request found a free PHP worker (`busy_at_accept` always showed one idle worker). No queueing occurred.

**B. Time spent waiting for the provider ≈ 1.2–2.6 s per request (TTFB minus A; an estimate, see §5).**
- The relay sends response headers only when the provider's first body byte arrives ([XtreamCodeController.php:1302-1304](app/Http/Controllers/XtreamCodeController.php#L1302-L1304)), so TTFB covers the whole provider round trip.
- **Each client request opened two provider connections in sequence:** a short-lived one (~0.4–0.8 s), then the one that carried the video. This pattern repeated for every request, startup and seeks alike.
  - The most likely reason is a provider redirect: cURL follows it with `FOLLOWLOCATION`, and because the app sends `Connection: close` ([XtreamCodeController.php:1201](app/Http/Controllers/XtreamCodeController.php#L1201), [1214](app/Http/Controllers/XtreamCodeController.php#L1214)) the redirect target needs a new connection.
  - This is **inferred, not verified**: confirming it would need extra provider requests or the instrumentation proposed in §7.

**C. Time spent waiting for VLC to receive enough data ≈ 2.6–3.4 s after the first byte (measured).**
1. **Keyframe preroll (dominant).** VLC seeks accurately: it starts from the previous keyframe and decodes forward to the target.
   - Forward: target 2763.0 s, keyframe 2756.0 s → **7.0 s preroll**; VLC buffered **8.09 s** of media (`Stream buffering done (8092 ms …)`).
   - Backward: target 552.0 s, keyframe 549.5 s → **2.5 s preroll**; buffered **3.59 s**.
   - Both equal the preroll plus VLC's default 1 s network cache. This also explains why the forward seek waited longer.
2. **Slow first second of each new download.** Bytes delivered after the first byte:

   | | 0.5 s | 1 s | 2 s | 3 s |
   |---|---:|---:|---:|---:|
   | Startup | 0.04 MB | 0.20 MB | 3.40 MB | 11.71 MB |
   | Forward seek | 0.03 MB | 0.15 MB | 1.00 MB | 10.44 MB |
   | Backward seek | 0.04 MB | 0.22 MB | 4.23 MB | 9.03 MB |

   This ramp-up is typical of TCP slow start on a fresh long-distance connection; peak throughput (≈8–10 MB/s) is about 40× the movie's bitrate (≈0.23 MB/s). Because every seek opens new provider connections, the ramp is paid again on every seek.
3. VLC's own decoder start: 0–0.9 s (`Decoder wait done in 88 ms` / `0 ms`; 910 ms at the very start).

### 3.3 Items reviewed that are **not** causing the delay
| Item | Finding |
|---|---|
| HTTP Range handling | Every request was answered **206** with a correct `Content-Range` and `Content-Length`; total size consistent (1,414,132,303 bytes) across all 7 requests. |
| File size / Content-Range | Correct for open-ended (`n-`) and tail ranges (808 B and 23,467 B answers matched exactly). |
| Proxy buffering | None observed: the first body bytes reach VLC at the same moment as the headers; `X-Accel-Buffering: no` is sent; throughput reached 8–10 MB/s through the relay. |
| PHP workers | No queueing; the slot-registry lock took ≈ 50 ms. |
| VLC request pattern | VLC issues the seek request immediately (0.00 s). It **keeps the old connection open until the new response arrives**, then closes it (0.02 s later). |

### 3.4 Connection closure and re-opening – 1-connection limit
The poller recorded **2 simultaneous app → provider connections**:
- 4 times during startup (≈0.4–0.8 s each);
- twice per seek (≈0.4–1.3 s).

Sequence on the backward seek:
1. VLC opens the new request at 38.64 s; the old stream is still running.
2. The app opens new provider connections at 40.21 s and 41.15 s.
3. The old provider connection closes at ≈41.5 s, after VLC dropped the old request.

**Consequences**
- The provider accepted every request (no 4xx/5xx, no retries, application log empty).
- This is a brief breach of max_connections = 1 at the TCP level. A stricter provider could refuse the new request; the app would then retry (0.5 s, 1 s) and could return 503 after 3 attempts. That is the original root cause #2.
- The same pattern almost certainly occurred in the Phase 2A MP4/MKV/AVI sessions; their 1-sample-per-step checks could not see it.

---

## 4. Part 3 – "AVI" startup investigation

### 4.1 The file is Matroska, not AVI
- VLC log: `looking for demux module matching "avi"`, then `using demux module "mkv"`.
- File header: `Muxing Application=libebml v1.3.9 + libmatroska v1.5.2`, `Writing Application=mkvmerge v35.0.0`, `Date=Tue Sep 01 2020`.
- The provider serves it as `.avi` with `Content-Type: video/x-msvideo`.

VLC identifies the real format from the content, so the AVI-index theory does not apply to this title. This also means **real AVI was not tested**: no genuine AVI was available among the 3 "AVI" titles found.

### 4.2 Startup requests (all sequential, one at a time)
| # | Range requested | Purpose (from VLC log) | Answer | TTFB | Bytes |
|---|---|---|---|---:|---:|
| 11 | `bytes=0-` | header: SeekHead, Info, Tracks | 206 | 2.53 s | 2.8 MB (read-ahead, then dropped) |
| 12 | `bytes=1414108836-` | **Cues (seek index) at end of file** | 206 | **3.69 s** | 23,467 |
| 13 | `bytes=107-` | back to the start | 206 | 2.04 s | 2.8 MB (dropped) |
| 14 | `bytes=1414131495-` | **Tags at end of file** | 206 | **3.03 s** | 808 |
| 15 | `bytes=121-` | back to the start – playback | 206 | 2.81 s | 25.0 MB |

- Sum of TTFBs: **14.1 s** of the 17.9 s startup. The remaining ≈3.4 s is the slow first second plus the initial buffer and decode (§3.2 C).
- Requests for 808 bytes and 23 KB took as long as full-stream requests, so the cost is **per-request latency** (local start-up + provider round trips), not data volume.

### 4.3 Comparison with the MKV title (Phase 2A)
- The Phase 2A forwarder log (durations only, no Range trace) shows the MKV title used **3 requests** before steady playback, against 5 here.
- Two extra requests × ≈2.5–3.5 s ≈ **5–6 s**, which matches the difference (17.8 s vs 12.1 s).
- Which ranges the MKV title requested was not traced, so this attribution is strongly indicated but not proven.

### 4.4 Does the provider support efficient range access?
**Yes, functionally:** exact 206 answers for open-ended and tail ranges, with correct sizes. What is expensive is **opening a request**: ≈1.2–2.9 s of provider-side time each, apparently involving two connections.

### 4.5 Does the proxy add delay?
- **Yes, ≈0.7–1.2 s per request in this scratch environment** (framework start-up without OPcache), i.e. ≈3.5–6 s of the 5-request startup.
- The relay itself (forwarder, cURL pass-through, flushing) adds no measurable delay once data flows.

---

## 5. Causes established vs. inconclusive

### Established (measured)
1. Seek delay = request latency (local + provider) + slow first second + keyframe preroll + 1 s VLC cache. Preroll is the largest single factor and depends on where the target falls relative to keyframes.
2. The "AVI" startup is slow because this title is an MKV with Cues and Tags at the end → 5 sequential requests, each costing 2–3.7 s before the first byte.
3. In this scratch setup, each request spends ≈0.7–1.2 s in Laravel start-up (no OPcache, `php -S`).
4. VLC overlaps old and new connections on every seek and during startup, so the app briefly holds 2 provider connections.
5. Range, Content-Range, Content-Length and Content-Type handling is correct, and the relay does not buffer.

### Inconclusive
1. **Exact local vs. provider split within each TTFB.** Local cost was measured on separate requests; the app does not record cURL timings. The provider share is therefore an estimate.
2. **Why each request opens two provider connections.** A redirect is the most likely explanation but was not verified.
3. **Cause of the slow first second.** It is consistent with TCP slow start, but the round-trip time to the provider was not measured, and provider-side pacing cannot be excluded.
4. **Production behaviour.** PHP-FPM/LiteSpeed/OPcache in production may make the local cost much smaller; this was not measured.
5. **Whether the provider counts the brief overlaps** against max_connections. It accepted them in 4 sessions; this cannot be generalised.
6. **Real AVI behaviour** (idx1 index at the end) was not tested; no genuine AVI was found.
7. **Phase 2A missing snapshot:** most likely taken before resumption (§2.2), not proven.
8. **Audio was not verified:** VLC could not open an audio output device in this session (`failed to create audio output`). This is a local environment issue, unrelated to streaming.

---

## 6. Recommended improvements (not implemented)

| # | Recommendation | Expected effect | Effort / risk |
|---|---|---|---|
| R1 | **Measure production first:** time `/up` and a rejected movie request on the production host; confirm OPcache is enabled (plus `config:cache` / `route:cache`). | Shows whether the 0.7–1.2 s local cost exists in production. | Low, read-only |
| R2 | Add **opt-in timing diagnostics** to the relay (see C1). | Turns the inconclusive items 1–2 into facts with no extra provider requests. | Low |
| R3 | **Shorten the 2-connection overlap:** when a new movie request arrives for the same subscriber and stream, signal the previous relay to stop before contacting the provider (see C2). | Reduces the risk of refusals on 1-connection lines. | Medium – needs tests; players that legitimately fetch two ranges at once must not be broken |
| R4 | If R2 confirms redirects, evaluate **remembering the redirect target** briefly per stream to save one provider round trip per seek. | ≈0.4–0.8 s less per request. | Medium/high – provider tokens may expire; only after R2 |
| R5 | Player-side, where the app controls the player: enable **fast (keyframe) seeking**, e.g. VLC `--input-fast-seek`. | Removes up to ~7 s of preroll; the landing point is the nearest keyframe instead of the exact second. | Client setting – no server change |
| R6 | Default content type for `.avi` when the provider omits one: `video/x-msvideo` instead of `video/mp4` (see C3). | Correctness for MIME-sensitive players; no effect on VLC. | Very low |
| R7 | Keep the Phase 2A/2B finding in the provider evaluation: these titles are latency-bound (≈2–3.7 s per request), and catalogue extensions do not always match the real container. | Realistic expectations; better player choice | – |

---

## 7. Proposed code changes (for review only – NOT implemented)

**C1 – Opt-in relay timing log**
- Where: `relayUpstream()` / `logStreamOutcome()` ([XtreamCodeController.php:1196](app/Http/Controllers/XtreamCodeController.php#L1196), [1450](app/Http/Controllers/XtreamCodeController.php#L1450)).
- What: behind a config flag (off by default), read cURL timings after each transfer and log them with the existing context fields:
  - `CURLINFO_CONNECT_TIME`;
  - `CURLINFO_STARTTRANSFER_TIME`;
  - `CURLINFO_REDIRECT_COUNT`;
  - `CURLINFO_REDIRECT_TIME`;
  - `CURLINFO_TOTAL_TIME`;
  - `CURLINFO_SPEED_DOWNLOAD`;
  - the request's own elapsed time.
- Constraint: no URLs and no effective URL, preserving the current "no URLs, hosts or credentials" rule.

**C2 – Supersede the previous movie relay for the same subscriber and stream**
- Where: `registerStreamSlot()` and the write callback ([XtreamCodeController.php:1272-1295](app/Http/Controllers/XtreamCodeController.php#L1272-L1295), [1511-1543](app/Http/Controllers/XtreamCodeController.php#L1511-L1543)).
- What: store `stream_id` in the slot. When a new movie request registers for the same subscriber and stream, mark older movie slots for that stream as superseded. Extend the existing ~0.8 s live-stream check so a superseded **movie** relay also stops.
- Needs tests for:
  - VLC seeks;
  - startup probes;
  - players that open two ranges at once.

**C3 – AVI default content type**
- Where: `streamMovie()` ([XtreamCodeController.php:1686](app/Http/Controllers/XtreamCodeController.php#L1686)).
- What: map `avi` → `video/x-msvideo`. Used only when the provider sends no Content-Type.

**C4 (environment, not code) – OPcache**
Enable OPcache wherever the app runs (production to be checked under R1). A scratch-only re-test with OPcache would show how much of the 0.7–1.2 s it removes, without any provider traffic.

---

## 8. Data files
All under `…\scratchpad\diag\`:

| File | Contents |
|---|---|
| `avi_events.json` | Driver events with wall-clock times |
| `avi_trace.jsonl` | Per-request trace for this session |
| `front_trace.jsonl` | Full forwarder trace, including the local-only benchmark requests |
| `conn_poll.log` | App → provider connection counts and local ports |
| `vlc_avi.log`, `vlc_avi.log.stamped` | VLC debug log (stamped copy; VLC writes in bursts, so use it for order, not precise timing) |
| `snaps/` | Phase 2B snapshots |
| `snaps_mp4/`, `snaps_mkv/`, `snaps_avi/` | Phase 2A snapshots |
| `bench_local.php` | Local step timings (no provider contact) |
