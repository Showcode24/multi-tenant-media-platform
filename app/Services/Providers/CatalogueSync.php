<?php

namespace App\Services\Providers;

use App\Models\CatalogItem;
use App\Models\CatalogItemSource;
use App\Models\ProviderLine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Write side of the shared catalogue: downloads a line's stream list (one API request, never a stream
 * connection) and maps every entry to a logical title.
 *
 * - Primary line: one logical title per entry; its public ID is the provider's own stream ID, so IDs apps
 *   already know keep working.
 * - Other lines: an entry joins the logical title with the same match key (normalised name + year);
 *   otherwise it becomes a new title with a public ID from CatalogItem::SECONDARY_ID_OFFSET upwards.
 * - Entries a line no longer lists lose their mapping; titles without any mapping are hidden.
 */
class CatalogueSync
{
    public function __construct(private ProviderRegistry $providers) {}

    /** @return array<string, array> per "line:kind" stats */
    public function syncAll(?array $lineIds = null, array $kinds = ['movie', 'live']): array
    {
        $lock = Cache::lock('catalogue_sync', 3600);
        if (! $lock->get()) {
            throw new \RuntimeException('Another catalogue sync is running.');
        }
        try {
            $this->providers->forget();
            $primaryId = $this->providers->usingLines() ? $this->providers->primary()?->lineId : null;
            $lines = ProviderLine::where('enabled', true)->orderBy('priority')->orderByDesc('weight')->orderBy('id')->get();
            // The primary line first, so its IDs become the public IDs.
            $lines = $lines->sortBy(fn ($l) => $l->id === $primaryId ? 0 : 1)->values();
            $stats = [];
            foreach ($lines as $line) {
                if ($lineIds !== null && ! in_array($line->id, $lineIds, true)) {
                    continue;
                }
                foreach ($kinds as $kind) {
                    try {
                        $stats["{$line->id}:{$kind}"] = $this->syncLine($line, $kind, $line->id === $primaryId);
                    } catch (\Throwable $e) {
                        $stats["{$line->id}:{$kind}"] = ['error' => self::safeMessage($e)];
                    }
                }
            }

            return $stats;
        } finally {
            $lock->release();
        }
    }

    /** Sync one line's catalogue of one kind from the provider. */
    public function syncLine(ProviderLine $line, string $kind, bool $isPrimary): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xcsync');
        try {
            $this->download(ProviderEndpoint::fromLine($line), CatalogueService::KINDS[$kind], $tmp);
            $fh = fopen($tmp, 'rb');
            try {
                return $this->import($line, $kind, $isPrimary, JsonArrayStream::objects($fh));
            } finally {
                fclose($fh);
            }
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Map entries (provider catalogue objects) of $line to logical titles. Public for tests and for
     * imports from a file.
     */
    public function import(ProviderLine $line, string $kind, bool $isPrimary, iterable $entries): array
    {
        $now = now();
        $lineId = (int) $line->id;

        $existing = []; // provider stream id => catalog_item_id
        foreach (CatalogItemSource::where('provider_line_id', $lineId)->where('kind', $kind)->get(['provider_stream_id', 'catalog_item_id']) as $s) {
            $existing[(string) $s->provider_stream_id] = (int) $s->catalog_item_id;
        }
        $byKey = []; // match key => catalog_item_id (first seen)
        foreach (CatalogItem::where('kind', $kind)->orderBy('id')->get(['id', 'match_key']) as $it) {
            $byKey[$it->match_key] ??= (int) $it->id;
        }
        $nextSecondary = max(CatalogItem::SECONDARY_ID_OFFSET, (int) CatalogItem::where('kind', $kind)
            ->where('public_id', '>=', CatalogItem::SECONDARY_ID_OFFSET)->max('public_id')) + 1;

        $stats = ['entries' => 0, 'new_titles' => 0, 'matched' => 0, 'updated' => 0, 'removed' => 0];
        $seen = [];
        $newSources = [];

        $flush = function () use (&$newSources) {
            if ($newSources) {
                CatalogItemSource::insert($newSources);
                $newSources = [];
            }
        };

        DB::beginTransaction();
        try {
            foreach ($entries as $entry) {
                $pid = isset($entry['stream_id']) && is_scalar($entry['stream_id']) ? trim((string) $entry['stream_id']) : '';
                $name = isset($entry['name']) && is_scalar($entry['name']) ? trim((string) $entry['name']) : '';
                if ($pid === '' || strlen($pid) > 32 || $name === '' || isset($seen[$pid])) {
                    continue;
                }
                $seen[$pid] = true;
                $stats['entries']++;
                $ext = isset($entry['container_extension']) && is_scalar($entry['container_extension'])
                    ? substr(strtolower((string) $entry['container_extension']), 0, 10) : null;
                unset($entry['direct_source']);
                $category = isset($entry['category_id']) && is_scalar($entry['category_id']) ? substr((string) $entry['category_id'], 0, 32) : null;
                $payload = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                if (isset($existing[$pid])) {
                    CatalogItemSource::where('provider_line_id', $lineId)->where('kind', $kind)->where('provider_stream_id', $pid)
                        ->update(['last_seen_at' => $now, 'container_extension' => $ext, 'updated_at' => $now]);
                    if ($isPrimary) {
                        CatalogItem::whereKey($existing[$pid])->where('category_line_id', $lineId)->update([
                            'name' => mb_substr($name, 0, 512), 'category_id' => $category, 'container_extension' => $ext,
                            'payload' => $payload, 'active' => true, 'updated_at' => $now,
                        ]);
                    }
                    $stats['updated']++;
                } else {
                    $key = CatalogItem::matchKey($name);
                    $itemId = $isPrimary ? null : ($byKey[$key] ?? null);
                    if ($itemId === null) {
                        $publicId = null;
                        if ($isPrimary && ctype_digit($pid) && (int) $pid > 0 && (int) $pid < CatalogItem::SECONDARY_ID_OFFSET
                            && ! CatalogItem::where('kind', $kind)->where('public_id', (int) $pid)->exists()) {
                            $publicId = (int) $pid;
                        }
                        $item = CatalogItem::create([
                            'kind' => $kind,
                            'public_id' => $publicId ?? $nextSecondary++,
                            'name' => mb_substr($name, 0, 512),
                            'match_key' => $key,
                            'category_id' => $category,
                            'category_line_id' => $lineId,
                            'container_extension' => $ext,
                            'payload' => $payload,
                            'active' => true,
                        ]);
                        $itemId = (int) $item->id;
                        $byKey[$key] ??= $itemId;
                        $stats['new_titles']++;
                    } else {
                        $stats['matched']++;
                    }
                    $newSources[] = [
                        'catalog_item_id' => $itemId, 'provider_line_id' => $lineId, 'kind' => $kind,
                        'provider_stream_id' => $pid, 'container_extension' => $ext, 'last_seen_at' => $now,
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                    $existing[$pid] = $itemId;
                    if (count($newSources) >= 500) {
                        $flush();
                    }
                }

                if ($stats['entries'] % 2000 === 0) {
                    $flush();
                    DB::commit();
                    DB::beginTransaction();
                }
            }
            $flush();

            // Entries this line no longer lists (exact set difference, independent of clock resolution).
            // An empty result for a line that had titles is treated as a failed download, never as
            // "the provider removed everything".
            if ($stats['entries'] === 0 && $existing !== []) {
                throw new \RuntimeException('The provider returned no catalogue entries; existing mappings were kept.');
            }
            $gone = array_keys(array_diff_key($existing, $seen));
            foreach (array_chunk(array_map('strval', $gone), 500) as $chunk) {
                $stats['removed'] += CatalogItemSource::where('provider_line_id', $lineId)->where('kind', $kind)
                    ->whereIn('provider_stream_id', $chunk)->delete();
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->refreshActiveFlags($kind);
        CatalogueService::bumpVersion($kind);

        return $stats;
    }

    /** Titles without any mapping are hidden; titles with one are shown again. */
    public function refreshActiveFlags(string $kind): void
    {
        $has = fn ($q) => $q->select(DB::raw(1))->from('catalog_item_sources')->whereColumn('catalog_item_sources.catalog_item_id', 'catalog_items.id');
        CatalogItem::where('kind', $kind)->where('active', true)->whereNotExists($has)->update(['active' => false]);
        CatalogItem::where('kind', $kind)->where('active', false)->whereExists($has)->update(['active' => true]);
    }

    private function download(ProviderEndpoint $endpoint, string $action, string $file): void
    {
        $url = $endpoint->host.'/player_api.php?'.http_build_query([
            'username' => $endpoint->username, 'password' => $endpoint->password, 'action' => $action,
        ]);
        $fh = fopen($file, 'wb');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fh,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => (int) config('services.xtream.catalogue.download_timeout', 600),
            CURLOPT_USERAGENT => 'VLC/3.0.18 LibVLC/3.0.18',
            CURLOPT_FAILONERROR => true,
        ]);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fh);
        if (! $ok || $errno !== 0 || $code !== 200) {
            // Never include the URL (it carries the credentials).
            throw new \RuntimeException("catalogue download failed (http {$code}, curl {$errno})");
        }
    }

    public static function safeMessage(\Throwable $e): string
    {
        $m = $e->getMessage();

        return preg_match('/^catalogue download failed|^Another catalogue sync|^The provider returned no catalogue entries/', $m) ? $m : class_basename($e);
    }
}
