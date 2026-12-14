# Phase 2C – P1: Final VLC Handover Proof

**Date:** 2026-12-14
**Scope:** a local experiment only. It used VLC, a local test file and local servers on `127.0.0.1`.
- No provider was contacted, and no provider credentials or URLs were used.
- Production was not touched.
- Nothing changed in the main application, the existing scratch application, any `.env` file or the credentials.
- No connection gate was implemented and no dependencies were installed.

## 0. Decision

**PASS.** VLC consistently closes the old request after receiving the new response headers and before receiving the new body. The handover assumption is supported.

**What supports this:**
- **Test A / B:** 6 of 6 withheld seek handovers satisfied `new_headers_sent < old_connection_closed (by VLC) < new_body_first_byte`.
  - VLC closed the old connection 0.31–0.60 ms after the new headers.
  - That was about 5,000 ms before the new body. The server held the body back on purpose.
- **Test C, the simulated gate (attempt 2):**
  - 9 of 9 upstream handovers satisfied `old_upstream_closed <= new_upstream_opened`.
  - Maximum simulated upstream concurrency was **1**.
  - Playback continued after every seek.
- **Test C attempt 1** was invalidated by a bug in my test harness. It is reported in §6 with the evidence, and nothing from it is hidden. Its upstream-ordering data also met both gate criteria.

**This result does not validate the full gate architecture.** See §8: PHP, Hostinger, reverse proxies, HTTP/2, TLS, other players and the provider's counting rules are all untested.

Per the instructions, I am stopping here and submitting this report for review. No scratch implementation has been started.

---

## 1. Environment

| Item | Value |
|---|---|
| OS | Windows 10 Pro 10.0.19045 (x64) |
| Player | VLC **3.0.16 Vetinari** (win64), `C:\Program Files\VideoLAN\VLC\vlc.exe`. The log shows HTTP access module `access` (VLC 3 HTTP/1.1 client), demux `avi`, stream filter `prefetch`. |
| Server implementation | `p1_experiment.py`: one Python 3.13.1 process using `asyncio` servers on `127.0.0.1`. No third-party packages. |
| Clock | One monotonic clock, `time.monotonic_ns()`, shared by every component: front server, fake upstream (its own thread and event loop) and the VLC driver. Times are given as `t_ms` from experiment start. |
| Ports | Front 18080, fake upstream 18090, VLC remote-control interface 4213. All loopback. Separate from all earlier scratch services, which were left untouched. |
| Test folder | `C:\Users\user\AppData\Local\Temp\claude\s\895620537638\scratchpad\p1_handover\` |

## 2. Media

| Item | Value |
|---|---|
| File | `p1_handover/media/test_pattern.avi`, a copy of the locally generated test clip. It is synthetic and contains no provider content. |
| Size / SHA-256 | 83,572,720 bytes / `f1f1ec4ff0768307094159d500d980dd6b0b8c58fb0643b4c6794a9dcd04e806` |
| Format | AVI (RIFF), one MJPEG video stream, 640×360, 25 fps, 120 s, 3000 frames. `idx1` index at the end of the file (offset 83,524,712, size 48,000). Large on-screen clock (`MM:SS`) plus frame number, so a screenshot shows the position. |
| Served as | `Content-Type: video/x-msvideo`, `Accept-Ranges: bytes`, `206` + `Content-Range` + `Content-Length`. The server **never sends `Connection: close`** (HTTP/1.1 keep-alive semantics, with the body length given by Content-Length). |

## 3. Procedure

### 3.1 Common driver (Tests A and C)

1. Start VLC with these options:

   ```
   --no-one-instance --extraintf=rc --rc-host=127.0.0.1:4213 --rc-quiet --file-logging --logfile=<run>\vlc.log --logmode=text --log-verbose=2 --snapshot-path=<run>\snaps --snapshot-format=png --snapshot-prefix=snap- --no-qt-privacy-ask --no-video-title-show
   ```

2. Play `http://127.0.0.1:18080/test_pattern.avi`.
3. Wait until the position is at least 8 s, then take a snapshot.
4. Seek rounds, run in this order, each by sending `seek <s>` over the remote-control interface:

   | Round | Seek(s) |
   |---|---|
   | B1 forward | → 60 s |
   | B2 backward | → 12 s |
   | B3 forward | → 96 s |
   | B4 backward | → 36 s |
   | B5 rapid | 72 s → 18 s → 84 s, with commands about 0.5 s apart |

5. After each round:
   - poll until VLC reports playing again;
   - take a snapshot 2 s after it resumes;
   - check the position and `is_playing` 3 s later.
6. Stop VLC and quit it.
7. Responses are throttled to 1.5 MB/s, so the playing request is still open (mid-body) when each seek happens.

### 3.2 Test A – headers-only handover (Test B is the 5 rounds inside the Test A run)

- Just before each seek command, the driver **arms** the server. The next request with a start offset greater than 0 is treated as the seek request.
- For an armed request, the server:
  1. sends the correct `206` headers immediately;
  2. **withholds the body for 5 s**;
  3. then sends the body.
- The server **never closes the original connection**. A watcher task on every connection logs `peer_closed`, with the time and the way it was closed (EOF or TCP reset), when *VLC* closes it.
- Connections the server closes itself are logged separately as `server_closed`. That happens only after a full body or a 416, and never for an old connection.
- **Pass criterion, checked for every older connection that was still open with its body flowing when the armed request arrived:** `headers_sent(new) < peer_closed(old, by VLC) < body_first_byte(new)`.

### 3.3 Test C – simulated gate

- **Fake upstream (port 18090):**
  - runs on its own thread and event loop and serves the same file with Range support;
  - **records its own accept and close events and a live concurrency counter**, independently of the front;
  - tags each request with the front connection id that caused it.
- **Front (port 18080) with a one-slot gate:**
  - **Gate free:** take the gate, open the upstream, and build the response headers from the upstream answer (`source=upstream`).
  - **Gate held (a handover):**
    1. Send early `206` headers from metadata learned earlier (the file size from a previous upstream `Content-Range`; `source=early_metadata`).
    2. Wait. The front does **not** close the old connection.
    3. When VLC closes the old front connection, the old relay closes its upstream socket, waits for that close to complete, and releases the gate.
    4. The waiting request takes the gate (`path=handover`) and only then opens the new upstream.
    5. It checks that the upstream `Content-Range` equals the early headers exactly, then relays the body.
  - Older waiters are superseded. There is a 10 s gate timeout.
- **Pass criteria:**
  - for each consecutive pair of upstream connections, `old_upstream_closed <= new_upstream_opened`, both measured at the **fake upstream**;
  - maximum upstream concurrency is exactly 1;
  - playback continues after every seek.

## 4. Test A results (run `p1_handover/runA`)

### 4.1 Handover checks (all times in ms on the shared monotonic clock)

| Seek | New cid | Range sent by VLC | Old cid | New headers sent | Old closed (by VLC) | How | New body first byte | Headers → old closed | Old closed → new body |
|---|---|---|---|---:|---:|---|---:|---:|---:|
| B1 forward → 60 s | 4 | `bytes=41927776-` | 3 | 11586.718 | 11587.319 | TCP reset | 16598.864 | **0.601** | 5011.5 |
| B2 backward → 12 s | 5 | `bytes=8345356-` | 4 | 24166.004 | 24166.314 | TCP reset | 29178.061 | **0.310** | 5011.7 |
| B3 forward → 96 s | 6 | `bytes=66819578-` | 5 | 36697.835 | 36698.235 | TCP reset | 41707.210 | **0.400** | 5009.0 |
| B4 backward → 36 s | 7 | `bytes=25077368-` | 6 | 49270.135 | 49270.491 | TCP reset | 54274.796 | **0.356** | 5004.3 |
| B5 rapid, seek 1 → 72 s | 8 | `bytes=50214326-` | 7 | 61840.676 | 61841.149 | TCP reset | 66848.005 | **0.473** | 5006.9 |
| B5 rapid, seek 3 → 84 s | 9 | `bytes=58465744-` | 8 | 67551.701 | 67552.045 | TCP reset | 72556.496 | **0.344** | 5004.5 |

**Analyser output (`runA/analysis.json`):** `all_pass: true`, 6 checks, 6 passing. Every old connection was closed by VLC (`closed_by: VLC`). No `server_closed` event exists for any old connection.

### 4.2 Raw event excerpt (B1, verbatim from `runA/events.jsonl`)

```
{"t_ms": 11578.236, "ev": "vlc_seek_cmd", "label": "B1_forward", "n": 1, "target_s": 60, "from_pos": 9}
{"t_ms": 11586.024, "ev": "accept", "cid": 4}
{"t_ms": 11586.274, "ev": "request", "cid": 4, "method": "GET", "range": "bytes=41927776-"}
{"t_ms": 11586.718, "ev": "headers_sent", "cid": 4, "status": 206, "first": 41927776, "last": 83572719, "withheld": true}
{"t_ms": 11586.744, "ev": "withhold_start", "cid": 4, "seconds": 5.0}
{"t_ms": 11587.319, "ev": "peer_closed", "cid": 3, "how": "ConnectionResetError"}
{"t_ms": 16598.458, "ev": "withhold_end", "cid": 4, "new_request_closed_during_withhold": false}
{"t_ms": 16598.864, "ev": "body_first_byte", "cid": 4}
{"t_ms": 18224.820, "ev": "vlc_playing_again", "label": "B1_forward", "pos": 62, "after_s": 6.6}
```

The original connection (cid 3) was accepted at about 1780.452 ms (`bytes=212-`). Its headers were sent at 1781.0 and its body started at 1781.708. It was then streaming continuously until VLC reset it at 11587.319.

### 4.3 Test B – all 5 attempts (inside the Test A run)

| Attempt | Seek command(s) (ms) | HTTP seek request(s) | Handover order held? | Playing again after the command | Snapshot shows | Position check 3 s later |
|---|---|---|---|---|---|---|
| B1 forward | 60 s @ 11578 | cid 4 | yes | 6.60 s (includes the 5 s withhold) | **01:03**, frame 1575 (viewed) | pos 67, playing |
| B2 backward | 12 s @ 24138 | cid 5 | yes | 6.59 s | **00:14**, frame 373 (viewed) | pos 18, playing |
| B3 forward | 96 s @ 36690 | cid 6 | yes | 6.59 s | **01:38**, frame 2474 (viewed) | pos 102, playing |
| B4 backward | 36 s @ 49257 | cid 7 | yes | 6.59 s | pos 39 per VLC (`snap-…03h27m26s341.png`) | pos 42, playing |
| B5 rapid | 72 s @ 61815, 18 s @ 62318, 84 s @ 62825 | cid 8 (72 s), cid 9 (84 s); **no request for 18 s** | yes, both | 11.30 s | **01:26**, frame 2173 (viewed) | pos 90, playing |

**B5 note (observed).** VLC issued only 2 HTTP requests for 3 seek commands. The 18 s seek produced no request: VLC was still blocked waiting for cid 8's withheld body and folded the next commands together. Both requests that did occur satisfied the handover order.

**Startup (observed, not part of the test; nothing withheld).** VLC made three requests:
1. `bytes=0-` (cid 1);
2. the `idx1` tail `bytes=83524712-` (cid 2);
3. `bytes=212-` (cid 3).

Here cid 1 was reset by VLC at 1776.895. That was **after** cid 2's headers (1771.262) **and after** cid 2's body had started (1773.403). Because that body was not withheld, this pair does not test the headers-only question.

## 5. Test C results (run `p1_handover/runC`, attempt 2)

### 5.1 Gate handovers (all times in ms; "upstream" times are recorded by the fake upstream itself)

| New cid | Range from VLC | Holder (old cid) | New early headers | Old front conn closed (by VLC) | Old **upstream closed** | New **upstream opened** | New body first byte | Headers → old closed | Old up closed → new up opened |
|---|---|---|---:|---:|---:|---:|---:|---:|---:|
| 2 | `bytes=83524712-` (startup idx1) | 1 | 2493.582 | 2494.030 (reset) | 2498.104 | 2555.744 | 2582.745 | 0.448 | **57.640** |
| 3 | `bytes=212-` (startup) | 2 | 2588.844 | 2589.080 (EOF) | 2589.567 | 2620.421 | 2625.478 | 0.236 | **30.854** |
| 4 | `bytes=41927776-` (B1 → 60 s) | 3 | 12830.049 | 12830.697 (reset) | 12831.090 | 12848.205 | 12855.079 | 0.648 | **17.115** |
| 5 | `bytes=8345356-` (B2 → 12 s) | 4 | 21085.761 | 21086.098 (reset) | 21086.481 | 21109.153 | 21113.310 | 0.337 | **22.672** |
| 6 | `bytes=66819578-` (B3 → 96 s) | 5 | 28862.825 | 28863.417 (reset) | 28863.978 | 28890.523 | 28896.018 | 0.592 | **26.545** |
| 7 | `bytes=25077368-` (B4 → 36 s) | 6 | 36738.143 | 36738.494 (reset) | 36739.003 | 36769.174 | 36771.535 | 0.351 | **30.171** |
| 8 | `bytes=50214326-` (B5 → 72 s) | 7 | 44899.356 | 44899.695 (reset) | 44900.216 | 44927.785 | 44943.253 | 0.339 | **27.569** |
| 9 | `bytes=12486024-` (B5 → 18 s) | 8 | 45649.157 | 45649.715 (reset) | 45650.161 | 45667.293 | 45674.856 | 0.558 | **17.132** |
| 10 | `bytes=58465744-` (B5 → 84 s) | 9 | 46434.031 | 46434.449 (reset) | 46434.940 | 46463.531 | 46465.638 | 0.418 | **28.591** |

**Analyser output (`runC/analysis.json`):**
- `upstream_max_concurrency: 1`;
- 9 pairwise checks, all `pass: true`;
- `all_pass: true`.

**Event counts:**
- every `up_accept` logged `concurrency: 1`, and every `up_connection_gone` logged `concurrency: 0`;
- every handover went through `headers_sent source=early_metadata` → `gate_acquired path=handover`;
- there were no `gate_timeout`, `waiter_superseded`, `front_early_header_mismatch` or `refused_no_metadata` events.

### 5.2 Raw event excerpt (B1, verbatim from `runC/events.jsonl`)

```
{"t_ms": 12696.940, "ev": "vlc_seek_cmd", "label": "B1_forward", "n": 1, "target_s": 60, "from_pos": 9}
{"t_ms": 12828.999, "ev": "accept", "cid": 4}
{"t_ms": 12829.385, "ev": "request", "cid": 4, "method": "GET", "range": "bytes=41927776-"}
{"t_ms": 12830.049, "ev": "headers_sent", "cid": 4, "status": 206, "first": 41927776, "last": 83572719, "source": "early_metadata", "holder": 3}
{"t_ms": 12830.697, "ev": "peer_closed", "cid": 3, "how": "ConnectionResetError"}
{"t_ms": 12831.090, "ev": "up_peer_closed", "cid": 3, "how": "EOF"}          <- fake upstream sees uid 3 closed
{"t_ms": 12831.134, "ev": "up_connection_gone", "uid": 3, "concurrency": 0}
{"t_ms": 12831.224, "ev": "front_up_socket_closed", "cid": 3}
{"t_ms": 12831.236, "ev": "gate_released", "cid": 3}
{"t_ms": 12845.624, "ev": "gate_acquired", "cid": 4, "path": "handover"}
{"t_ms": 12848.205, "ev": "up_accept", "uid": 4, "concurrency": 1}            <- new upstream opened
{"t_ms": 12848.479, "ev": "up_request", "uid": 4, "front_cid": "4", "range": "bytes=41927776-83572719"}
{"t_ms": 12855.079, "ev": "body_first_byte", "cid": 4}
{"t_ms": 15095.663, "ev": "vlc_playing_again", "label": "B1_forward", "pos": 62, "after_s": 2.26}
```

The upstream close event logs the upstream id under the key `cid`. That is a naming quirk of the shared connection watcher; it refers to the same id as `uid`.

### 5.3 Playback continuity (Test C attempt 2)

| Round | HTTP seek requests | Playing again after the command | Snapshot | Position check 3 s later |
|---|---|---|---|---|
| B1 → 60 s | cid 4 | 2.26 s | pos 64 per VLC | pos 67, playing |
| B2 → 12 s | cid 5 | 1.81 s | pos 15 per VLC | pos 19, playing |
| B3 → 96 s | cid 6 | 1.84 s | **01:39**, frame 2480 (viewed) | pos 103, playing |
| B4 → 36 s | cid 7 | 1.78 s | pos 40 per VLC | pos 43, playing |
| B5 rapid 72 → 18 → 84 s | cid 8, 9, 10 (all three seeks issued requests) | 1.91 s | **01:27**, frame 2180 (viewed) | pos 91, playing |

The VLC log for attempt 2 shows:
- `idx1 size:48000 pos:83524712`, `stream[0] created 3000 index entries`, `length:120 (based on index)` — the index was read correctly;
- no HTTP errors and no 416.

It also shows decoder and clock noise that is not HTTP related:
- 2× `Timestamp conversion failed` / `Could not convert timestamp … for FFmpeg`;
- several `picture is too late to be displayed`, including one at `missing 11992 ms` during the rapid round;
- `direct3d11` adapter-registry warnings.

The same timestamp messages also appear in Test A.

## 6. Failed attempt: Test C attempt 1 (kept in `p1_handover/runC_attempt1_harness_bug`)

**What happened (observed):**
- At startup, VLC requested `bytes=1764404336-`, which is past the end of the 83,572,720-byte file. The server answered 416.
- The B1 seek request arrived about 22 s late (pos 54 when the round timed out), after VLC had re-read the tail.
- B3 produced **no** HTTP request, and playback simply continued (pos 52 when the round timed out).
- The VLC log showed `avi warning: chunk      does not fit into parent 83572720` with `size:1680879616 pos:83524712`, where Test A showed `idx1 size:48000`. So VLC had received the wrong bytes at that offset and was running without a valid index.

**Cause (confirmed):** a bug in my relay code, not VLC behaviour.
- `read_head()` reads in 4096-byte blocks and discarded any bytes after the header terminator.
- That is harmless for VLC's requests, which have no body. On the relay's upstream response, though, it dropped the first body bytes whenever the upstream headers and body arrived in the same read.

**Evidence:**
1. **Offline calculation.** The fake upstream's header for the tail range is 157 bytes, so `4096 − 157 = 3939` body bytes are lost. Reading the media at `83524712 + 3939` gives FourCC `\x00\x0cn\x00` and size **1680879616**, exactly the values in VLC's log.
2. **Forced-race self-test.** I delayed the relay's first upstream read by 50 ms, which makes the header and body arrive together.
   - The **old code** delivered **44,069 of 48,008** bytes for the tail (3939 lost), and the free path also mismatched.
   - The **fixed code** was byte-exact on both paths.
   - An earlier un-forced self-test (20 repeats) did not reproduce the race. That is why the harness self-test before the run missed it.

**The fix** touches only data integrity. Bytes received after the upstream header are kept and sent as the first body bytes. The analyser's key lookup was also corrected: its crash on attempt 1 came from the `cid`/`uid` naming quirk.
- `diff` of the old copy (`p1_experiment.attempt1.py`, SHA-256 `af5b9a1f…2255`) against the fixed `p1_experiment.py` (SHA-256 `2889219c…b7e1`): `read_head` gained a `with_rest` option; `relay_from_upstream` writes the pending bytes first; `analyse()` reads `uid` or `cid`.
- **Not changed:** the gate logic, the timings, the pass criteria and the seek plan.
- **Test A is unaffected.** Its server sends file bytes directly and never parses an upstream response. Test A ran on the attempt-1 script; it was not re-run.

**Gate data from attempt 1 (observed, re-analysed offline with the corrected key):**
- 9 early-header handovers;
- maximum upstream concurrency at accept: **1**;
- 10 of 10 consecutive upstream pairs had `old_upstream_closed <= new_upstream_opened` (minimum gap 4.9 ms).

So the gate ordering held even while the relayed data was corrupt. Its playback criterion failed **because of the harness bug**, so attempt 1 is reported as invalid, not as a VLC result.

## 7. Observed vs inferred vs unproven

### Observed (directly measured in these runs)
- **VLC 3.0.16 on Windows closed the old, still-streaming HTTP connection itself, in every handover:**
  - 6 of 6 in Test A with a 5 s withheld body;
  - 9 of 9 in Test C attempt 2;
  - 9 of 9 in Test C attempt 1.
- It did so 0.24–0.65 ms after the new request's response headers were sent, and before any byte of the new body.
- In Test A the server held the body back for about 5 s, so the close was **not** triggered by body data.
- The close was usually a TCP reset (RST) and occasionally a clean EOF. The server never closed an old connection.
- VLC sends `Range: bytes=N-` (open-ended) for seeks.
- It accepted early `206` headers whose `Content-Range` started exactly at the requested offset and whose `Content-Length` matched, and it then waited for the body:
  - up to 5 s in Test A, and 15–60 ms in Test C, without error;
  - after the 5 s wait, playback resumed in every round.
- In the simulated gate, the fake upstream never had more than one open connection. Every new upstream opened 17–58 ms after the previous one had closed, measured by the upstream itself.
- When the body was withheld, VLC folded a rapid series of seek commands into fewer HTTP requests (3 commands → 2 requests). When the body was not withheld (Test C), all 3 produced requests. All of them still satisfied the order.
- Startup without withholding (Test A): VLC closed cid 1 after cid 2's headers and after cid 2's body had started. With early headers and no body (Test C), it closed cid 1 0.45 ms after the headers. Both are consistent with "close the old request once the new response headers have been accepted".

### Inferred (consistent with the data and the VLC 3.0.x source read earlier, but not directly observed)
- The mechanism is VLC's `vlc_http_file_seek`. It opens the new request, receives and validates its headers, then destroys the old response. That closes an HTTP/1.1 connection with unread Content-Length body by aborting it, which explains the RST.
  - The link between destroying the response and closing the stream in `message.c` has not been read in the source.
- Because the close is triggered by header validation, it should not depend on file format. That has been shown only for AVI in this experiment.
- With a server-side gate that keys on "old client connection closed", a VLC 3 seek would not need two concurrent upstream connections. That holds only if the server sees the client close promptly, which is what Test C simulated.

### Unproven (not tested here; needed before relying on the design)
- **Real PHP / Hostinger stack (P2).**
  - Whether PHP (php-fpm or LiteSpeed lsphp behind Hostinger's web server) detects the client close promptly during a seek. That covers `connection_aborted()`, the cURL progress callback and output-buffer behaviour.
  - Whether reverse proxies, buffering or CDN layers pass on the RST/EOF or hide it.
- **HTTPS and HTTP/2.** VLC 3 can negotiate HTTP/2 over TLS. There the "old request" is a stream ended by `RST_STREAM` on a shared connection, not a TCP close. Only plain HTTP/1.1 over loopback was tested.
- **Responses that send `Connection: close`.** That variant was not tested. The server never sent it.
- **Other VLC versions** (3.0.x other than 3.0.16, 4.x, Android, iOS, macOS, Linux) and **other players** (TiviMate, IPTV Smarters, Kodi/ffmpeg, ExoPlayer, MX Player, browsers, smart-TV players). ffmpeg-based clients are known to behave differently and were not tested.
- **Other formats and conditions.** MKV, MP4 and real provider files were not tested, nor were slow or lossy networks with non-loopback RTT.
- **Provider counting rules (P3).** Whether the provider counts a connection at TCP accept, at request or at first byte, how fast it frees the slot after close, and whether a 17–58 ms gap is enough.
- **The full gate architecture** in `PHASE_2C_CONNECTION_SAFETY_DESIGN.md` and `PHASE_2C_DESIGN_REVIEW.md` is **not** validated:
  - the `flock` gate, meta lock, holder/supersede files and trusted-metadata rules;
  - cross-subscriber 503s, live streams, HLS and timeshift;
  - failure and timeout handling.

## 8. Limitations

1. **One VLC build:** 3.0.16 on one Windows 10 machine. VLC 3.0.16 was already installed; nothing was installed for this test.
2. **Loopback only.** RTT is about zero, so close detection is near-instant. On a real network the gaps (headers → old close, old upstream close → new upstream open) will be larger.
3. **Synthetic media.** One MJPEG AVI with an `idx1` index; every frame is a keyframe. The seek offsets therefore land exactly on chunk boundaries, unlike long-GOP H.264/HEVC.
4. **The simulated gate is single-process and in memory.** A single asyncio front was used, and the fake upstream is local. This does not model PHP workers, file locks, the provider or its counting.
5. **Test B counts are small:** 5 rounds and 6 measured handovers in Test A, plus 9 in Test C. These are consistent results but not a statistical sample. Each test ran once (Test C valid on attempt 2).
6. **The server never sent `Connection: close`.** The production relay currently sends `Connection: close` to the *provider*. What the app sends to the player is decided in the implementation phase.
7. **Not every snapshot was viewed.** Of 18 snapshots, 6 were visually inspected (Test A B1, B2, B3, B5; Test C B3, B5). The rest rely on the position VLC reported. All positions were consistent with the seek target plus preroll and playback time.

## 9. Evidence files

All are under `C:\Users\user\AppData\Local\Temp\claude\s\895620537638\scratchpad\p1_handover\`.

| Path | Content |
|---|---|
| `p1_experiment.py` | Harness as used for Test C attempt 2 (fixed). |
| `p1_experiment.attempt1.py` | Harness as used for Test A and Test C attempt 1. |
| `runA/events.jsonl` (91 events), `runA/analysis.json`, `runA/vlc.log`, `runA/snaps/*.png` (6) | Test A / B. |
| `runC/events.jsonl` (184 events), `runC/analysis.json`, `runC/vlc.log`, `runC/snaps/*.png` (6) | Test C attempt 2. |
| `runC_attempt1_harness_bug/events.jsonl` (203 events), `vlc.log`, `snaps/*.png` (6) | Test C attempt 1 (invalid, harness bug). Its `analysis.json` was not written because of the analyser crash. |
| `..\p1_selftest_tools\relay_integrity.py`, `relay_integrity_loop.py`, `relay_forced_race.py` | Relay byte-integrity self-tests used in §6. |

**Snapshot files by run:**
- **Test A:** `snap-2026-12-14-03h26m39s414` (start, pos 9); `…03h26m48s687` (B1, 01:03); `…03h27m01s221` (B2, 00:14); `…03h27m13s806` (B3, 01:38); `…03h27m26s341` (B4, pos 39); `…03h27m44s613` (B5, 01:26).
- **Test C attempt 2:** `…03h35m13s305` (start, 9); `…03h35m18s478` (B1, 64); `…03h35m26s281` (B2, 15); `…03h35m34s208` (B3, 01:39); `…03h35m42s010` (B4, 40); `…03h35m51s892` (B5, 01:27).

**Processes:** VLC exited normally (code 0) at the end of every run. All P1 servers ran as threads inside the experiment process and ended with it. Ports 18080, 18090 and 4213 are free. No earlier scratch service was touched.

## 10. Next step

I am stopping for review. **I will not start a scratch implementation of the gate without separate approval.** If approved, the remaining proofs from the design review are still open:
- **P2:** client-close detection on the real PHP / Hostinger stack, including the HTTPS / HTTP/2 question in §7.
- **P3:** provider connection-counting rules.
