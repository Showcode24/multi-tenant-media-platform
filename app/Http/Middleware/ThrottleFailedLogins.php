<?php

namespace App\Http\Middleware;

use App\Services\Audit\AuditLogger;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Failed-login limits (rebuild design §8). Only FAILED attempts count, so a working app that polls player_api is
 * never slowed down. Applied globally and selected by path, so no existing route definition changes:
 *   console  POST api/login                    -> 401 counts
 *   xtream   player_api, get.php, xmltv         -> 401/403, or a JSON answer with user_info.auth = 0, counts
 *   stream   live/movie/vod/series/timeshift    -> 401/403 counts
 * Over the limit: 429 with Retry-After. The first lockout is written to the audit log (username, never a password).
 * Limits: config('services.login_throttle'). Per-IP limits are generous because many viewers can share one IP.
 */
class ThrottleFailedLogins
{
    public function handle(Request $request, Closure $next): Response
    {
        $cfg = config('services.login_throttle', []);
        $kind = $this->kind($request);
        if ($kind === null || ! ($cfg['enabled'] ?? true)) {
            return $next($request);
        }
        $limits = $cfg[$kind] ?? ['per_user' => 10, 'per_ip' => 60, 'decay' => 600];
        $username = strtolower(trim((string) ($request->route('username') ?? $request->input('username', ''))));
        $ipKey = "login:{$kind}:ip:".$request->ip();
        $userKey = $username === '' ? null : "login:{$kind}:user:".sha1($username);

        foreach ([[$ipKey, $limits['per_ip']], [$userKey, $limits['per_user']]] as [$key, $max]) {
            if ($key && RateLimiter::tooManyAttempts($key, $max)) {
                return $this->tooMany($kind, RateLimiter::availableIn($key));
            }
        }

        $response = $next($request);

        if ($this->failed($kind, $response)) {
            foreach ([[$ipKey, $limits['per_ip']], [$userKey, $limits['per_user']]] as [$key, $max]) {
                if ($key && RateLimiter::hit($key, $limits['decay']) === $max) {
                    app(AuditLogger::class)->record('auth.locked_out', 'login', ['kind' => $kind, 'username' => $username,
                        'scope' => $key === $ipKey ? 'ip' : 'username'], $username === '' ? null : substr($username, 0, 64));
                }
            }
        } elseif ($userKey && $kind === 'console' && $response->getStatusCode() === 200) {
            RateLimiter::clear($userKey);
        }

        return $response;
    }

    private function kind(Request $request): ?string
    {
        $path = preg_replace('#^public/#', '', trim($request->path(), '/'));
        if ($path === 'api/login' || $path === 'api/v1/login' || $path === 'api/v1/two-factor/challenge') {
            return 'console';
        }
        if (preg_match('#^(player_api(\.php)?|get(\.php)?|xmltv(\.php)?)$#', $path)) {
            return 'xtream';
        }
        if (preg_match('#^(live|movie|vod|series|timeshift)/#', $path) || preg_match('#^(streaming/)?timeshift\.php$#', $path)) {
            return 'stream';
        }

        return null;
    }

    private function failed(string $kind, Response $response): bool
    {
        $status = $response->getStatusCode();
        if (in_array($status, [401, 403], true)) {
            return $kind !== 'console' || $status === 401;
        }
        if ($kind === 'xtream' && $status === 200 && $response instanceof JsonResponse) {
            $data = $response->getData(true);

            return is_array($data) && array_key_exists('user_info', $data) && (int) ($data['user_info']['auth'] ?? 1) === 0;
        }

        return false;
    }

    private function tooMany(string $kind, int $retryAfter): Response
    {
        $headers = ['Retry-After' => (string) max(1, $retryAfter)];

        return $kind === 'stream'
            ? response("Too many failed attempts. Try again later.\n", 429, $headers + ['Content-Type' => 'text/plain'])
            : response()->json(['message' => 'Too many failed login attempts. Try again later.'], 429, $headers);
    }
}
