# Video Playback Diagnostic Report: XTREME CABLE

| | |
|---|---|
| **Date** | 2026-12-13 |
| **Scope** | `app/Http/Controllers/XtreamCodeController.php` and the routes, configuration, deploy scripts and frontend involved in playback |
| **Method** | Line-by-line code tracing, plus **controlled experiments on an isolated local copy** (see "How the experiments were run") |
| **Safety** | No project file was changed. Nothing was deployed. No production server, production database or the external IPTV provider was contacted. Credentials are not reproduced |

**Evidence labels:**
- **CONFIRMED (experiment)**: reproduced locally against the real controller code.
- **CONFIRMED (code)**: certain from reading the code.
- **HYPOTHESIS**: plausible, needs confirmation on production or from the provider.
- **UNKNOWN**: cannot be determined from what is available.

### How the experiments were run
- The app ran from a scratch copy of the project (`%TEMP%\…\scratchpad\xtream-local`) on PHP 8.3.
- A local **mock upstream** on `127.0.0.1:8010` stood in for the provider. It supports HTTP Range, logs every connection it receives, and can simulate a provider line limited to one concurrent connection (rejecting extra connections with HTTP 458).
- Test movies in the scratch database pointed at the mock. Their `stream_url` field makes the controller use them instead of the provider (`XtreamCodeController.php:1110-1114`).
- **All outbound internet traffic from PHP was forced through a dead proxy** (`http(s)_proxy=127.0.0.1:9`, verified beforehand), so no request could reach the real provider even if a code path tried.
- PHP's built-in single-process server stood in for one PHP worker. Two instances (ports 8001 and 8002) simulated two workers.

**Limits of the local experiments:** they show what the controller code does. They do **not** reproduce the provider's real limits, the production web server (LiteSpeed or Nginx), production bandwidth, or real player apps.

---

## 1. Executive Summary

The platform's **own code contains several confirmed defects** that, on their own, can make some movies fail every time, make playback start slowly or not at all, and hide the real cause of every failure from the player. Two further factors **could not be confirmed**: the provider's connection limit, and the old host's resource limits. Those two are the most likely amplifiers.

**Confirmed by experiment:**
1. **Wrong file extension, cached for 7 days.** The movie-extension lookup (`getVodExtension`, lines 770-792) matches movie IDs by substring. For example, a request for movie `218308` picks up the extension of movie `2183088`. Every wrong answer is **cached for 7 days**. The lookup also **ignores the extension the player already asked for**. The fallback only swaps between mp4 and mkv, so titles that are really `.avi`, `.ts`, `.m4v` and so on stay broken. **This is the strongest code-level explanation for "some movies play, others never do".**
2. **Upstream failures reach the player as "200 OK, 0 bytes"** (`proxyStream`, lines 1016-1051). Players then report a generic "can't play" or "format not supported" instead of a real error, and every failure is first retried 3 times against the provider.
3. **Every viewer holds one PHP worker for the entire playback.** While a stream ran, a trivial request to the same worker waited 17 seconds.
4. **A second connection on a one-connection line is rejected, and the player gets an empty 200.** Simulated: a seek during playback hit the line limit, was retried 3 times and failed. This is exactly what MP4 playback needs, so it explains why MP4 suffers more than MKV *if* the provider line is limited.
5. **The upstream connection is not released when a viewer stops or quits.** It stayed open for more than 110 seconds after the viewer disconnected, while the PHP worker was already serving other requests. Reproduced twice. On a connection-limited line, that blocks the next playback.
6. **A `HEAD` probe returns `206 Partial Content` with `Content-Length: 2`.** A player that probes before playing is told the file is 2 bytes long.
7. **Starting a second live stream kills the first one for the same subscriber,** whatever `max_connections` says. Multi-device lines cannot watch two live channels at once.

**Confirmed working:** normal, suffix and open-ended Range requests are forwarded correctly. Seeking works and the `206`, `Content-Range` and `Content-Length` headers are correct. MP4 and MKV go through identical code apart from the `Content-Type`.

**Not confirmed:**
- Whether the provider line has a low connection limit. The code comments say so, but it needs the provider to confirm.
- Whether the old host's limits (LiteSpeed process and time limits, bandwidth) cut streams.

**Verdict:** the failures are **at least partly caused by the Laravel application** (confirmed defects). Provider connection limits and hosting limits are **probable aggravating factors that still need confirmation.** The problems can be fixed **without rebuilding the backend** (section 10).

---

## 2. Complete Playback Architecture

### 2.1 There is no web player
**CONFIRMED (code).** The React console (`resources/js/main.jsx`) contains no `<video>` element and no player library (no hls.js, video.js, Shaka or dash.js). It only hands out credentials and playlist links:
- the Xtream info modal builds `…/get.php?…&type=m3u_plus&output=ts` and `…/xmltv.php?…` (`main.jsx:1772-1775`);
- copy-credentials hardcodes the server URL (`main.jsx:1362`).

**All playback happens in third-party IPTV apps** (IPTV Smarters, TiviMate, XCIPTV, VLC and similar) that speak the Xtream Codes protocol to this server. The flow below therefore starts at the app, not at React.

### 2.2 Flow when a subscriber presses Play on a movie

```
IPTV app
 │ 1. GET /player_api.php?username=U&password=P                         (login)
 │ 2. GET /player_api.php?…&action=get_vod_categories / get_vod_streams  (catalog)
 │ 3. GET /player_api.php?…&action=get_vod_info&vod_id=ID                (details; optional)
 │ 4. App builds:  {server}/movie/U/P/{stream_id}.{container_extension}
 │    (server comes from step 1; stream_id and container_extension come from step 2,
 │     which is the provider's own JSON, passed through unchanged)
 │ 5. GET or HEAD that URL, often with "Range: bytes=…"; more Range requests on seek
 ▼
Laravel routes      routes/web.php and routes/api.php: /movie/{username}/{password}/{stream_id}.{ext}
                    (also /vod/…, /public/movie/…; CSRF-exempt, bootstrap/app.php:17)
 ▼
XtreamCodeController::streamMovie()                                  lines 1102-1131
 ├─ authenticateSubscriber(U,P)                                      lines 24-116  (DB lookup on every request, incl. every Range request)
 ├─ ContentItem::find(stream_id): a LOCAL item with an http(s) URL wins   1110-1114
 ├─ else ext = getVodExtension(stream_id, requested_ext)             1117 → 747-808
 │     local item → Cache 'vod_ext_ID' → regex scan of cached catalog JSON → upstream get_vod_info → requested_ext (last resort)
 ├─ target = {providerHost}/movie/{providerUser}/{providerPass}/{id}.{ext}   1118
 ├─ if ?redirect=1 → 302 straight to the provider URL (exposes provider credentials)   1121-1126
 └─ proxyStream(target, 'video/mp4' or 'video/x-matroska', …, 'movie', subscriber)     1128-1130
 ▼
proxyStream()                                                        lines 813-1055
 ├─ set_time_limit(0), disable gzip, clear output buffers            822-831
 ├─ write "active stream" token to cache (used to cut live streams)  836-844
 ├─ cURL to the provider: forwards the client's Range; HEAD becomes GET with Range 0-1;
 │  "Connection: close"; no overall timeout; TLS verification OFF    848-869
 ├─ header callback: keeps only content-type / length / range / disposition   878-914
 ├─ write callback: echo + flush each chunk to the client            916-990
 ├─ on upstream ≥400 before any byte was sent: retry up to 3×, 0.5 s apart     997-1002
 ├─ then for .mp4 ↔ .mkv: retry with the other extension             1004-1014
 ├─ otherwise send headers anyway (status 200 even for errors)       1016-1052
 └─ exit                                                             1054
 ▼
Provider (single shared account; host and credentials hardcoded at lines 123-125,
          overridable by a "stream source" row, see §4.1)
```

### 2.3 Answers to the Phase 1 questions

| Question | Finding | Evidence |
|---|---|---|
| Provider authentication | One provider username and password for **all** subscribers, embedded in every upstream URL | `getUpstreamConfig` 121-176; URL 1118 |
| Movie ID resolution | The **same numeric ID** is used locally and upstream. A local `content_items` row with the same id overrides the provider (possible collision) | 1110-1114 |
| Format selection | The server **re-derives** the extension and only falls back to the one the app asked for (`$ext`) at the very end | 1117, 747-808 (807) |
| Direct or proxied | **Proxied through PHP by default.** Direct only when `?redirect=1` is added | 1121-1130 |
| Redirects | Upstream redirects are followed (`FOLLOWLOCATION`, max 5) and their headers discarded correctly | 862-863, 887-889 |
| HTTP response handling | Copies status and selected headers from upstream; **errors are turned into 200** | 942, 1017 |
| Series / catch-up | Same relay. Series uses the client's extension directly (no lookup), 1150. Catch-up has no subscriber context, 1190, 1226 | 1136-1227 |
| Live TV | Same relay with `video/mp2t`, plus the "yield" logic that cuts other live streams | 1072-1097, 922-932 |

---

## 3. Confirmed Code Defects

| ID | Defect | Lines | Evidence |
|---|---|---|---|
| **D1** | **Extension lookup matches IDs by substring and caches wrong answers for 7 days** | 775-789 (cache: 779, 786) | Experiment, §6.2 |
| **D2** | **The extension the client requested is ignored** in favour of D1's guess | 1117, 807 | Code |
| **D3** | **Upstream errors and connection failures become `200 OK` with an empty body**. The `502` branch can never run for ≥400 because `sendCode` maps ≥400 to 200 | 1017-1019, 1047-1051 | Experiment T8, T9, T11 |
| **D4** | **Every upstream error is retried 3×**, including permanent ones (404, 401), adding provider load and delay. On mp4/mkv a second retry chain follows | 997-1002, 1004-1014 | Experiment T8: 3 upstream hits for one 404 |
| **D5** | **`HEAD` returns `206` with `Content-Length: 2`** and `Content-Range: bytes 0-1/<size>` | 846, 857-858, 942-955, 977-979 | Experiment T5 |
| **D6** | **Upstream connection not released when the viewer disconnects** (held more than 110 s; worker already free) | 822, 916-920, 982-988 | Experiment T12 ×2 (see the note below) |
| **D7** | **One PHP worker is occupied for the whole duration of each stream** | 813-1055 (design) | Experiment T10: other request waited 17 s |
| **D8** | **A new live stream cuts the subscriber's previous live stream**, and starting a movie also cuts live. `max_connections` is ignored | 836-844, 922-932 | Experiment: device 1 cut 0.9 s after device 2 started |
| **D9** | `max_connections` is advertised to apps (386) but **never enforced** | 386 | Code |
| **D10** | **TLS certificate verification is disabled** to the provider | 867-868 | Code |
| **D11** | **`?redirect=1` gives any subscriber the provider's credentials** (in the redirect URL) | 1090-1092, 1121-1126, 1154-1158 | Code |
| **D12** | **Catalog JSON is passed through unchanged** (`get_vod_streams`, `get_series`, `get_vod_info`), so `direct_source` or other provider fields reach the apps as-is | 507-510, 539-541, 569-572 | Code. Whether the provider fills `direct_source` is UNKNOWN |

**Note on D6:** the mechanism is most likely PHP's `ignore_user_abort(false)` (line 822). It ends the script inside the cURL write callback when `flush()` hits the closed client socket, and the active cURL handle and its socket are not released. This was observed on Windows with PHP's built-in server. **It must be re-checked on the Linux host** (see §8, step 5) before being treated as a production fact. The experiment itself is unambiguous: the mock provider still had the connection open (ESTABLISHED, owned by the PHP server process) long after the client had gone.

### Experiment log (abridged; local mock, no provider contact)

| Test | Request through the app | Response to player | Upstream connections seen |
|---|---|---|---|
| T1 | GET full mp4 | 200, `video/mp4`, correct `Content-Length`, `Accept-Ranges: bytes` | 1 |
| T2 | Range `1000-1999` | **206**, `Content-Range: bytes 1000-1999/25165824`, length 1000 | 1 |
| T3 | Range `-65536` (tail) | **206**, correct tail range | 1 |
| T4 | Range `20000000-` (seek) | **206**, correct | 1 |
| T5 | **HEAD** | **206, `Content-Length: 2`, `Content-Range: bytes 0-1/…`** | 1 (a GET, not a HEAD) |
| T6 | MKV Range `0-1023` | 206, `video/x-matroska` | 1 |
| T7 | Wrong subscriber password | 403 | 0 |
| T8 | Upstream returns 404 | **200, 0 bytes, `video/mp4`** | **3** |
| T9 | Upstream refuses the connection | **200, 0 bytes** | — |
| T10 | Slow 20 s stream on worker A, then `/up` on worker A | `/up` answered only after **17.3 s** | — |
| T11 | One-connection line: A playing (worker 1), B seeks (worker 2) | **B: 200, 0 bytes**; A unaffected | A: 1; B: **3 × HTTP 458** |
| T12 | Client quits after 3 s (repeated on both workers) | — | Upstream connection **still ESTABLISHED after 45-110 s** |
| Live | Device 1 watching live, device 2 (same subscriber) starts another live | **Device 1 cut after 4.9 s** (0.9 s after device 2 started) | Device 1's upstream released |

---

## 4. Possible Provider-Related Problems

### 4.1 Shared account
**CONFIRMED (code):** every subscriber's stream uses the same provider account (lines 123-125, 1118). Concurrent viewers across the whole platform therefore all count against **one** provider line.

How the account is chosen (`getUpstreamConfig`, 121-176):
- The newest active "stream source" whose URL contains `username=` overrides the hardcoded default.
- **Correction to the earlier audit:**
  - **On SQLite** this override works, as verified locally. SQLite treats the non-existent `username` column in `orWhereNotNull('username')` as a text literal.
  - **On MySQL** the same query fails with "unknown column". The failure is swallowed (167-169) and the **hardcoded account is always used**.
  - Which database production uses is UNKNOWN; the deploy scripts point at both.

### 4.2 Connection limit
**HYPOTHESIS (strong).** The developers' own comments refer to "upstream 1-connection lines" and to rejections "458/513/429/401" during channel switching (lines 836-837, 997). The live "yield" mechanism exists precisely to free the single line. **The actual limit must be confirmed by the provider**, or read from the provider's login response (see §8, step 1).

### 4.3 How many provider connections one playback uses

| Situation | Upstream connections | Evidence |
|---|---|---|
| Plain play from start | 1 per HTTP request from the player | T1 |
| Player probes with HEAD, then plays | 2 (HEAD is sent as a GET) | T5 |
| MP4 with the index (`moov`) at the end | Usually 2 **at the same time** (start of file plus tail), then 1 more per seek | T3, T4; typical player behaviour, HYPOTHESIS for the specific apps |
| Upstream error | Up to 3 retries, then up to 3 more with the other extension (mp4/mkv) | T8, lines 997-1014 |
| Viewer stops or closes the app | **The connection may linger** | T12, D6 |
| Live channel switch | Old connection cut (live only) | Live test |

**If the line allows only one or two connections,** each row marked "at the same time", "retries" or "lingers" produces exactly the reported symptoms: some titles start, others don't; seeking fails; things work again "later". The player sees an empty 200 (D3), so the provider's real reason (458, 403, 509, …) never surfaces.

### 4.4 Needs confirmation from the provider
- Maximum concurrent connections on the account, and what happens when it is exceeded (status code, temporary ban).
- Whether parallel Range requests from one IP count as separate connections.
- Any per-IP, user-agent or rate rules. Every request uses the user agent `VLC/3.0.18` (lines 200, 244, 849).
- Whether the account is shared with other resellers or platforms.
- Whether some titles are stored as `.avi`, `.ts` or `.m4v` (relevant to D1/D2).

The application must **not** try to bypass provider limits (for example by rotating accounts or user agents). The fix is a correctly sized line plus correct connection handling.

---

## 5. Possible Hosting-Related Problems

### 5.1 What the evidence says about the environments
- **Hostinger shared hosting** (the latest deploy target, `scratch/deploy_to_hostinger_now.py`) runs **LiteSpeed with `lsphp`**. The previous developers' process check grepped for `lsphp` (`scratch/check_ps.py`). The code adds LiteSpeed-specific headers (`X-LiteSpeed-Buffer`, `X-LiteSpeed-Abort-On-Done`, lines 972-973).
- **VPS option** (`deploy_vps2.sh`): Nginx + PHP-FPM 8.3 with **no tuning at all**: no `fastcgi_read_timeout`, no `fastcgi_buffering`, no PHP-FPM pool settings. Defaults would apply: Nginx reads time out after 60 s without data, and **Ubuntu's default pool is `pm.max_children = 5`**, meaning at most 5 simultaneous requests of any kind, streams included (INFERRED from defaults).
- No `.user.ini`, `php.ini`, LiteSpeed or PHP-FPM configuration exists in the repository. **The real production limits are UNKNOWN.**

### 5.2 Why the architecture stresses hosting (CONFIRMED by design and experiment)
- **D7:** one PHP process per viewer for the whole film. 20 viewers means 20 long-lived PHP processes, plus every catalog or API request competing for the same pool.
- Bandwidth is paid **twice**: in from the provider and out to the viewer. A 4K stream at roughly 15-25 Mbit/s uses about 30-50 Mbit/s of host bandwidth per viewer.
- Memory per stream is small and constant (streamed in chunks, lines 916-990). **Memory is not the problem; process count, process lifetime and bandwidth are.**
- Every Range request re-authenticates against the database (line 1104) and rebuilds the whole Laravel stack before the first byte.

### 5.3 Shared hosting vs VPS
**Shared hosting (LiteSpeed) is unsuitable for this design.** Typical shared plans cap concurrent PHP processes ("entry processes"), CPU seconds and run time, and they throttle sustained bandwidth. `set_time_limit(0)` does not override LiteSpeed's own process limits. **That these limits are actually hit is a HYPOTHESIS:** it needs the host's resource-usage graphs or error logs (§8, step 6).

A **VPS is required** as long as PHP relays video. Better still, keep PHP for authentication and let the web server move the bytes (§10).

---

## 6. MP4 / MKV Compatibility Findings

### 6.1 Handling differences in the code
| Aspect | MP4 | MKV | Evidence |
|---|---|---|---|
| Relay code path | identical | identical | 1102-1131, 813-1055 |
| Default `Content-Type` (used only if upstream sends none) | `video/mp4` | `video/x-matroska` | 1128 |
| Range / 206 / seek | works | works | T2-T4, T6 |
| Fallback | after failure, retry as `.mkv` | after failure, retry as `.mp4` | 1004-1014 |
| Other containers (`avi`, `ts`, `m4v`, …) | — | — | **No fallback**; also labelled `video/mp4` (1128) |

**Conclusion:** the server does **not** treat MP4 worse than MKV in its header or Range handling. The difference users see has to come from:
- **(a) how players read the two formats.** An MP4 with its `moov` index at the end needs an early second, parallel Range request to the tail. An MKV usually plays from the start of the file with one sequential connection. On a connection-limited line, the MP4's second request is the one rejected (T11), and the player gets an empty 200 (D3). **HYPOTHESIS**, testable with `ffprobe` (§8, step 4).
- **(b) D1/D2:** a wrong guessed extension costs 3 failed upstream attempts before the mp4 ↔ mkv swap, on **every** request including every seek, for 7 days.

### 6.2 The substring-matching bug (lines 775-789): CONFIRMED by experiment

The real method was called against a synthetic catalog. Results:

| Case | Requested ID | Actual | Resolved | Cached 7 days |
|---|---|---|---|---|
| Shorter ID is a prefix of a longer one listed earlier | 218308 | mp4 | **mkv** ❌ | mkv |
| Same, provider sends IDs as strings | 555012 | mkv | **avi** ❌ | avi (no fallback possible) |
| Movie has no `container_extension` | 700001 | mp4 | **mkv** (taken from the next movie) ❌ | mkv |
| Last movie has none (reverse pattern) | 800003 | mp4 | **avi** (taken from the first movie) ❌ | avi |
| Control, no collision | 900001 / 900002 | mkv / mp4 | mkv / mp4 ✅ | — |

**Why:**
- `str_contains($content, '"stream_id":'.$id)` (775) and the regex `"stream_id"\s*:\s*"?ID"?` (776) have **no end boundary**, so `218308` matches inside `2183088`.
- `.*?` then runs on to the **next** `container_extension`, even one belonging to another movie.
- The reverse pattern (783) starts from the **first** extension in the file.

**Yes, a request for one movie can pick up another movie's extension.** Provider VOD IDs are typically 6-7 digits (the previous developers' tests used IDs such as `2183088`), so prefix collisions are realistic in a large catalog. The outcome depends on the order of items in whichever cached category files exist, which explains why behaviour can change "randomly" over time.

---

## 7. Most Likely Root Causes, Ranked

The ranking weighs four things: the evidence, how well each cause matches the reported symptoms, how severe it is, and how easy it is to verify.

| Rank | Cause | Type | Symptoms explained | Verify by | Fix (summary) |
|---|---|---|---|---|---|
| **1** | **D1 + D2: wrong extension, cached 7 days, ignoring the client's extension** | Confirmed defect | Specific movies never or rarely play; slow starts; non-mp4/mkv titles permanently broken; "random" changes over time | §8, steps 2-3: compare the requested URL extension with the one sent upstream, for a failing title | Use the client's `{ext}`; else parse the catalog JSON and look up the **exact** id; never cache guesses |
| **2** | **Shared provider line with a low connection limit** (amplified by D4, D6, parallel MP4 requests) | Hypothesis (strong) | Failures under load; MP4 and 4K worse than MKV; "works later"; stops after a seek | §8, step 1 (provider `max_connections`/`active_cons`), step 5 | Size the line correctly with the provider; release connections; stop retry storms |
| **3** | **D3: every upstream failure becomes an empty 200** | Confirmed defect | Player shows a generic error or hangs; the real cause is invisible in apps and logs | §8, step 2 (status/size in A vs B) | Return the upstream status (or 502/503) and log it |
| **4** | **D6: upstream connection lingers after the viewer stops** | Confirmed locally; Linux check pending | Next playback blocked for minutes after someone stops or switches; "worked, then stopped working" | §8, step 5 | `ignore_user_abort(true)`, abort from the callback, close the handle explicitly |
| **5** | **D7 + hosting limits: one PHP process per viewer on shared hosting** | D7 confirmed; host limits hypothesis | New plays fail or hang at peak times; console slow during viewing; mid-stream cuts | §8, step 6 (resource graphs, 503/508 errors, process kills) | Move to a VPS; better, hand bytes to Nginx (§10) |
| **6** | **D8: live yield cuts other devices** | Confirmed defect | Live streams on multi-device lines stop intermittently; live stops when a movie starts | Two devices, one line | Track streams per device and enforce `max_connections` properly |
| **7** | **D5: HEAD reports a 2-byte file** | Confirmed defect | Players that probe with HEAD may refuse or mis-seek | `curl -I` against a movie | Answer HEAD with the real length, or forward it as HEAD |
| **8** | Bandwidth: 4K relayed twice | Hypothesis | 4K buffering and stopping | Host bandwidth graphs at peak | Don't relay bytes through PHP or the host (§10) |
| **9** | MySQL-only source override failure | Conditional | Panel "Stream Sources" changes ignored | Check the production DB engine | Fix the query |

---

## 8. Controlled Testing Procedure (for an authorised person, not run automatically)

**Rules:**
- Use **one** authorised test subscriber, **one** test movie at a time, and **no load testing**.
- Run tests outside peak hours and keep the number of requests small.
- **Never paste full stream URLs or credentials into tickets or chat.** Write them as `/movie/<USER>/<PASS>/<ID>.<ext>`.
- Method B (`?redirect=1`) reveals the provider's credentials to the testing device, so use it only on a trusted machine and clear its history afterwards.

**Choose the titles:** one MP4 that fails, one MKV that works, and, if available, one 4K title and one `.avi`/`.ts` title. Record their `stream_id` and the `container_extension` shown in the catalog.

### Step 1: provider line facts (1 request, read-only)
The provider's own Xtream login response (`player_api.php` with the provider account, **no `action`**) returns `user_info.max_connections`, `user_info.active_cons` and `user_info.status`. Record **max** and **active** while no one is watching, then again while one test stream plays. If `max_connections` is 1-2 and the platform has more than one simultaneous viewer, cause #2 is effectively confirmed.

### Step 2: three-way comparison (same title, same device, same network)

| | Method | How |
|---|---|---|
| **A** | Through the platform | VLC → *Open Network Stream* → `https://<domain>/movie/<TESTUSER>/<TESTPASS>/<ID>.<ext>` |
| **B** | Platform redirect | Same URL plus `?redirect=1` (PHP only authenticates, then the player connects to the provider) |
| **C** | Direct to provider | The provider's own URL with the authorised account (from the provider panel) |

For each method, record:
- does playback start? (yes/no)
- time to first frame (stopwatch)
- seek to 50% and to 90%: does it work?
- does it stop within 10 minutes?
- HTTP codes, from `curl -s -o /dev/null -D - -r 0-1023 '<url>'` (status, `Content-Type`, `Content-Length`, `Content-Range`)
- any VLC error (*Tools → Messages*, verbosity 2)

**How to read the results:**
- A fails, B and C work → the platform's relay or the host is at fault (causes 1, 3, 4, 5, 7).
- All three fail → provider or file problem.
- A, B and C all fail only while others are watching → connection limit (cause 2).

### Step 3: extension check for a failing title
Run `curl -s -o /dev/null -D - -r 0-1 'https://<domain>/movie/<TESTUSER>/<TESTPASS>/<ID>.<ext>'`:
- **`200` with `Content-Length: 0`** = an upstream error masked as success (D3).

Then compare the catalog's `container_extension` for that ID with the provider's `get_vod_info`. If they differ, or the server log (step 5) shows a different extension being requested upstream, D1/D2 is confirmed for that title.

### Step 4: MP4 structure (no provider load beyond one read)
Run `ffprobe -v trace '<url B or C>' 2>&1 | grep -m3 -E "type:'(moov|mdat)'"`. If `mdat` appears before `moov`, the file needs a tail request before it can start, which supports the MP4 explanation in §6.1.

### Step 5: server-side observation (on the production or new host, with access)
- While one test stream plays, run `ss -tnp | grep <provider-ip>` (Linux) and count the connections.
- Stop the player, then re-check after 10, 60 and 180 s. Connections still open after the player stops confirm D6 on Linux.
- Watch the PHP or LiteSpeed process count (`ps aux | grep -cE "lsphp|php-fpm"`) during the test.
- Temporarily log the upstream URL **path without credentials**, the status and the byte count in `proxyStream`. **This needs a code change, so it belongs in the fix phase, not this audit.**

### Step 6: host limits
From the hosting control panel, capture resource usage (CPU, entry processes or concurrent processes, I/O, bandwidth) during the test and at peak. Look for HTTP 503/508 errors and "Resource limit reached" or process-kill entries in the error logs.

---

## 9. Recommended Fixes (in order; none requires a backend rebuild)

1. **Format resolution (D1, D2).** Use the `{ext}` the app requested; it came from the provider's catalog. Only if it is missing, look the ID up by **parsing** the cached JSON into an `id → extension` map (exact match). Never cache a guess. Clear the existing `vod_ext_*` cache entries after deploying.
2. **Truthful errors (D3, D4).**
   - Pass upstream 4xx/5xx through (or map them to 502/503 with a short text body).
   - Do not retry 401/403/404.
   - Retry a connection-limit response at most once, with back-off.
   - Log status, time and bytes (no credentials).
3. **Connection hygiene (D6).**
   - Set `ignore_user_abort(true)`.
   - In the write callback, return 0 when `connection_aborted()`; after `curl_exec`, explicitly `curl_close`/`unset` the handle.
   - Re-test step 5 on the target Linux host.
4. **HEAD (D5).** Answer HEAD using the upstream's full length: strip `Content-Range`, set `Content-Length` to the total and return `200`. Or forward it as a real HEAD (`CURLOPT_NOBODY`).
5. **Live and multi-device (D8, D9).** Key the active-stream token by subscriber **and** connection slot, and enforce `max_connections` instead of always cutting earlier streams.
6. **Provider line.**
   - Agree a line whose connection limit covers peak concurrent viewers **plus** extra connections for MP4 tail and seek requests.
   - Consider separate lines per reseller.
   - Move the credentials to `.env` or the database, rotate them, and re-enable TLS verification (D10).
7. **Stop relaying bytes through PHP (D7, bandwidth).** Two options:
   - **Recommended: authenticate in Laravel, deliver through Nginx.** On a VPS, return `X-Accel-Redirect` to an internal Nginx `location` that `proxy_pass`es to the provider, with `proxy_buffering off` and long timeouts. PHP is freed after a few milliseconds, Nginx handles Range natively, and the credentials stay server-side. This is a contained change to `proxyStream` plus an Nginx block.
   - **Simplest: always 302 to the provider** (the existing `?redirect=1` path). This gives zero server load, but **exposes the provider's credentials to every subscriber** (D11). It is only acceptable if the provider issues per-subscriber or per-reseller lines.
8. **Remove `?redirect=1` for normal users** (D11) once 7 is done, or restrict it to diagnostics.
9. Do not pass provider-specific fields such as `direct_source` through to apps (D12) without reviewing them.

**Hosting:** a VPS with Nginx sized for peak bandwidth (relay or `X-Accel` option). Shared hosting is not recommended for any variant that proxies video.

---

## 10. Repair or Redesign?

**Repair, with one targeted architectural change.**
- Fixes 1-6 are contained edits in `XtreamCodeController.php` (roughly the `getVodExtension`, `proxyStream`, `streamLive`/`streamMovie` areas) and do not affect the rest of the platform.
- The **delivery path** (fix 7) is the only part that should be redesigned. Keep Laravel for authentication, subscribers and the catalog, and move byte delivery to Nginx (or to redirects). That is a change to one function plus server configuration, **not a backend rebuild.** The panel, subscriber management and Xtream API emulation can stay as they are.

---

## Final Questions

1. **Is the failure caused by the Laravel application, the provider, the hosting, or something unknown?**
   - **The application is confirmed to contribute.** The extension bug (cached for 7 days), masked errors, lingering connections, the per-viewer PHP process, the HEAD response and the live cut-off are all reproduced.
   - **The provider's connection limit and the host's resource limits are likely contributors but unconfirmed.** They need step 1 and step 6.
   - The realistic answer is a **combination**, with the application's defects turning provider and host limits into failures the player cannot explain.
2. **Does the application proxy every video through PHP?** **Yes,** for live, movies, series, catch-up and `/hls/*`, unless `?redirect=1` is used or a local content item points elsewhere (lines 1096, 1130, 1163, 1190, 1226, 1066).
3. **Is the streaming implementation technically sound?** **Partly.** Range, 206 and seeking pass through correctly. However, error handling (D3/D4), HEAD (D5), connection cleanup (D6), format resolution (D1/D2) and the one-process-per-viewer design (D7) are not sound for production IPTV.
4. **Could shared hosting be responsible for the interruptions?** **Plausibly, yes.** The design holds one PHP process per viewer for hours and doubles the bandwidth, which is exactly what shared-host limits restrict. This is not proven: it needs the host's resource logs (step 6).
5. **Could provider connection limits explain the failures?** **Yes, very plausibly.** All subscribers share one account. MP4 playback, retries and lingering connections each add extra simultaneous connections. A simulated one-connection line reproduced the "seek fails, player gets an empty 200" behaviour. This needs the provider's real limit (step 1).
6. **Why might some videos play while others don't?**
   - The extension lookup gives some IDs another movie's extension and caches it for 7 days.
   - Titles in containers other than mp4 or mkv have no fallback.
   - MP4s with a trailing index need parallel connections that a limited line rejects.
   - Whether a title fails can depend on how many other people are watching at that moment.
7. **Can we resolve this without rebuilding the entire backend?** **Yes.** See section 10: targeted fixes in one controller, plus moving byte delivery to Nginx or redirects.
8. **What is the first thing to test?** **Step 1:** read the provider account's `max_connections` and `active_cons`, which takes a single request. **Then step 2:** the A/B/C comparison on one failing MP4. Those two results together separate application, provider and hosting causes.
