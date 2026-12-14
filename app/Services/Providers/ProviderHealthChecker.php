<?php

namespace App\Services\Providers;

use App\Models\ActivityLog;
use App\Models\ProviderLine;

/**
 * Active health check of a provider line: one authenticated player_api request (account info only, no
 * action). It is an API call, not a stream connection, so it never takes one of the line's stream slots.
 *
 * Healthy   = the provider answered, authenticated the account, reports it Active and not expired.
 * Unhealthy = authentication refused / account not active or expired (at once), or any other failure on
 *             `unhealthy_after` consecutive checks (default 2).
 * Failure details are short codes; the request URL (which carries credentials) is never stored or logged.
 */
class ProviderHealthChecker
{
    public function check(ProviderLine $line): array
    {
        $endpoint = ProviderEndpoint::fromLine($line);
        $url = $endpoint->host.'/player_api.php?'.http_build_query(['username' => $endpoint->username, 'password' => $endpoint->password]);

        $started = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => (int) config('services.xtream.health.connect_timeout', 8),
            CURLOPT_TIMEOUT => (int) config('services.xtream.health.timeout', 15),
            CURLOPT_USERAGENT => 'VLC/3.0.18 LibVLC/3.0.18',
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $latency = (int) round((microtime(true) - $started) * 1000);

        [$ok, $reason, $definitive, $info] = $this->evaluate($errno, $code, is_string($body) ? $body : '');

        return $this->record($line, $ok, $reason, $definitive, $latency, $info);
    }

    /** @return array{0: bool, 1: ?string, 2: bool, 3: array} ok, failure code, definitive failure, user_info */
    public function evaluate(int $errno, int $code, string $body): array
    {
        if ($errno !== 0) {
            return [false, $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'connect_error_'.$errno, false, []];
        }
        if ($code !== 200) {
            return [false, 'http_'.$code, in_array($code, [401, 403], true), []];
        }
        $json = json_decode($body, true);
        $info = is_array($json) && isset($json['user_info']) && is_array($json['user_info']) ? $json['user_info'] : null;
        if ($info === null) {
            return [false, 'invalid_response', false, []];
        }
        if ((string) ($info['auth'] ?? '0') !== '1') {
            return [false, 'auth_failed', true, $info];
        }
        if (strtolower((string) ($info['status'] ?? '')) !== 'active') {
            return [false, 'account_not_active', true, $info];
        }
        $exp = $info['exp_date'] ?? null;
        if (is_numeric($exp) && (int) $exp > 0 && (int) $exp < time()) {
            return [false, 'account_expired', true, $info];
        }

        return [true, null, false, $info];
    }

    public function record(ProviderLine $line, bool $ok, ?string $reason, bool $definitive, int $latencyMs, array $info): array
    {
        $before = $line->health_status;
        $now = now();
        $line->last_checked_at = $now;
        $line->health_latency_ms = $latencyMs;
        if (isset($info['max_connections']) && is_numeric($info['max_connections'])) {
            $line->provider_max_connections = min(65535, (int) $info['max_connections']);
        }
        if (isset($info['active_cons']) && is_numeric($info['active_cons'])) {
            $line->provider_active_connections = min(65535, (int) $info['active_cons']);
        }
        if (isset($info['exp_date']) && is_numeric($info['exp_date']) && (int) $info['exp_date'] > 0) {
            $line->provider_expires_at = \Illuminate\Support\Carbon::createFromTimestamp((int) $info['exp_date']);
        }

        if ($ok) {
            $line->health_status = ProviderLine::HEALTH_HEALTHY;
            $line->health_message = null;
            $line->consecutive_failures = 0;
            $line->last_success_at = $now;
        } else {
            $line->consecutive_failures = min(65535, (int) $line->consecutive_failures + 1);
            $line->last_failure_at = $now;
            $line->health_message = $reason;
            if ($definitive || $line->consecutive_failures >= (int) config('services.xtream.health.unhealthy_after', 2)) {
                $line->health_status = ProviderLine::HEALTH_UNHEALTHY;
            }
        }
        $line->saveQuietly();

        if ($before !== $line->health_status) {
            try {
                ActivityLog::create([
                    'event_type' => 'provider_line.health_changed',
                    'message' => "Provider line {$line->name} is now {$line->health_status}".($reason ? " ({$reason})" : '').'.',
                    'entity_type' => 'provider_line',
                    'entity_id' => $line->id,
                ]);
            } catch (\Throwable $e) {
            }
        }

        return ['line' => $line->id, 'status' => $line->health_status, 'latency_ms' => $latencyMs, 'reason' => $reason];
    }
}
