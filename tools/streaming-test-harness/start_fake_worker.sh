#!/usr/bin/env bash
# Phase 2D test worker: scratch app, FAKE provider only. .env is not modified: the process environment
# overrides XTREAM_* (Laravel's dotenv never overwrites existing variables), and every outbound HTTP(S)
# request except 127.0.0.1/localhost is forced through a dead proxy (127.0.0.1:9), so nothing can reach
# the real provider. Usage: start_fake_worker.sh <port> [faults:0|1] [host: only http://127.0.0.1:18190 or http://localhost:18190]
S="C:/Users/user/AppData/Local/Temp/claude/s/895620537638/scratchpad"
export http_proxy=http://127.0.0.1:9 https_proxy=http://127.0.0.1:9 HTTP_PROXY=http://127.0.0.1:9 HTTPS_PROXY=http://127.0.0.1:9
export ALL_PROXY=http://127.0.0.1:9 all_proxy=http://127.0.0.1:9
export no_proxy=127.0.0.1,localhost NO_PROXY=127.0.0.1,localhost
export XTREAM_HOST="${3:-http://127.0.0.1:18190}" XTREAM_USERNAME=p2d_dummy_user XTREAM_PASSWORD=p2d_dummy_pass
export XTREAM_ALLOW_REDIRECT=0
export XTREAM_GATE_TRACE="$S/p2d/run/gate_trace.jsonl"
export XTREAM_GATE_FAULTS="${2:-0}"
cd "$S/xtream-local/public" && exec "$S/php/php.exe" -d zend.exception_ignore_args=On -d display_errors=Off -d log_errors=On \
  -S "127.0.0.1:$1" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
