<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\CatalogItemSource;
use App\Models\ProviderLine;
use App\Models\StreamSession;
use App\Services\Providers\CatalogueService;
use App\Services\Providers\ProviderHealthChecker;
use App\Services\Providers\ProviderRegistry;
use App\Services\Providers\ProviderSelector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Provider Lines admin API (master admin only, see routes/api.php).
 *
 * Credentials are write-only: responses carry a masked username hint and never the password. On update an
 * empty username/password keeps the stored value. Health is set only by real checks, never by the admin.
 */
class ProviderLineController extends Controller
{
    public function index(ProviderSelector $selector)
    {
        $lines = ProviderLine::orderBy('priority')->orderByDesc('weight')->orderBy('id')->get();
        $ids = $lines->pluck('id')->all();
        $since = now()->subDay();

        $stats = $ids === [] ? collect() : StreamSession::query()
            ->whereIn('provider_line_id', $ids)->where('started_at', '>=', $since)
            ->groupBy('provider_line_id')
            ->select('provider_line_id',
                DB::raw('COUNT(*) as sessions'),
                DB::raw('SUM(CASE WHEN failure_reason IS NOT NULL THEN 1 ELSE 0 END) as failed'),
                DB::raw('AVG(first_byte_ms) as avg_first_byte_ms'))
            ->get()->keyBy('provider_line_id');
        $titles = $ids === [] ? collect() : CatalogItemSource::query()->whereIn('provider_line_id', $ids)
            ->groupBy('provider_line_id', 'kind')->select('provider_line_id', 'kind', DB::raw('COUNT(*) as n'))->get();

        $primary = app(ProviderRegistry::class)->usingLines() ? app(ProviderRegistry::class)->primary()?->lineId : null;
        $items = $lines->map(function (ProviderLine $line) use ($selector, $stats, $titles, $primary) {
            $slots = max(1, (int) $line->max_connections);
            $active = $selector->activeConnections($line->gate_key, $slots);
            $s = $stats->get($line->id);

            return $line->toArray() + [
                'active_connections' => $active,
                'utilisation' => round($active / $slots, 2),
                'cooling_down' => ProviderSelector::inCooldown($line->gate_key),
                'is_primary' => $line->id === $primary,
                'sessions_24h' => (int) ($s->sessions ?? 0),
                'failed_24h' => (int) ($s->failed ?? 0),
                'avg_first_byte_ms' => isset($s->avg_first_byte_ms) ? (int) round($s->avg_first_byte_ms) : null,
                'catalogue' => [
                    'movie' => (int) ($titles->first(fn ($t) => $t->provider_line_id === $line->id && $t->kind === 'movie')->n ?? 0),
                    'live' => (int) ($titles->first(fn ($t) => $t->provider_line_id === $line->id && $t->kind === 'live')->n ?? 0),
                ],
            ];
        })->values();

        return response()->json([
            'items' => $items,
            'using_lines' => $primary !== null,
            'recent_failures' => $ids === [] ? [] : StreamSession::query()->whereIn('provider_line_id', $ids)
                ->whereNotNull('failure_reason')
                ->orderByDesc('id')->limit(20)
                ->get(['id', 'provider_line_id', 'kind', 'outcome', 'failure_reason', 'upstream_status', 'started_at']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $line = ProviderLine::create($data);
        $this->changed();
        $this->log('provider_line.created', "Provider line {$line->name} was added.", $line);

        return response()->json(['item' => $line->fresh()], 201);
    }

    public function show($id)
    {
        return response()->json(['item' => ProviderLine::findOrFail($id)]);
    }

    public function update(Request $request, $id)
    {
        $line = ProviderLine::findOrFail($id);
        $data = $this->validated($request, $line);
        $credentialsChanged = isset($data['username']) || isset($data['password']) || (isset($data['base_url']) && ProviderLine::normalizeBaseUrl($data['base_url']) !== $line->base_url);
        $line->fill($data);
        if ($credentialsChanged) {
            // A different account / host: the old health result no longer applies.
            $line->health_status = ProviderLine::HEALTH_UNKNOWN;
            $line->consecutive_failures = 0;
        }
        $line->save();
        $this->changed();
        $this->log('provider_line.updated', "Provider line {$line->name} was updated".($credentialsChanged ? ' (connection details changed).' : '.'), $line);

        return response()->json(['item' => $line->fresh()]);
    }

    public function destroy($id)
    {
        $line = ProviderLine::findOrFail($id);
        $name = $line->name;
        $line->delete(); // catalogue mappings cascade; sessions keep their statistics with a null line
        $this->changed();
        $this->log('provider_line.deleted', "Provider line {$name} was removed.", null, (int) $id);

        return response()->noContent();
    }

    /** Run a health check now (account info request; uses no stream slot). */
    public function check($id, ProviderHealthChecker $checker)
    {
        $line = ProviderLine::findOrFail($id);
        $result = $checker->check($line);
        app(ProviderRegistry::class)->forget();

        return response()->json(['item' => $line->fresh(), 'result' => $result]);
    }

    private function validated(Request $request, ?ProviderLine $line): array
    {
        $creating = $line === null;
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$req, 'string', 'max:120'],
            'base_url' => [$req, 'string', 'max:255', 'regex:#^(https?://)?[A-Za-z0-9.\-]+(:\d{1,5})?/?$#'],
            'username' => [$creating ? 'required' : 'nullable', 'string', 'max:255'],
            'password' => [$creating ? 'required' : 'nullable', 'string', 'max:255'],
            'max_connections' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'enabled' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'weight' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ], [
            'base_url.regex' => 'Enter the provider address only (scheme, host and port), without a path or credentials.',
        ]);

        // Editing: a blank username/password keeps the stored value.
        foreach (['username', 'password'] as $field) {
            if (! $creating && (! array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '')) {
                unset($data[$field]);
            }
        }

        $user = $data['username'] ?? ($line ? (string) $line->username : '');
        $pass = $data['password'] ?? ($line ? (string) $line->password : '');
        if ($creating || isset($data['username']) || isset($data['password'])) {
            $fp = ProviderLine::fingerprint($user, $pass);
            $dupe = ProviderLine::where('account_fingerprint', $fp)->when($line, fn ($q) => $q->where('id', '!=', $line->id))->first();
            if ($dupe) {
                abort(response()->json([
                    'message' => "This provider account is already configured as line \"{$dupe->name}\". The same account under another address would double its connection limit.",
                    'errors' => ['username' => ['This provider account already exists.']],
                ], 422));
            }
        }

        return $data;
    }

    private function changed(): void
    {
        app(ProviderRegistry::class)->forget();
        foreach (array_keys(CatalogueService::KINDS) as $kind) {
            CatalogueService::bumpVersion($kind); // listings depend on which lines are enabled and primary
        }
    }

    private function log(string $event, string $message, ?ProviderLine $line, ?int $id = null): void
    {
        try {
            ActivityLog::create(['event_type' => $event, 'message' => $message, 'entity_type' => 'provider_line', 'entity_id' => $line?->id ?? $id]);
        } catch (\Throwable $e) {
        }
    }
}
