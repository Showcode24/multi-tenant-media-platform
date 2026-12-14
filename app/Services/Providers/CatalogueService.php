<?php

namespace App\Services\Providers;

use App\Models\CatalogItem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Read side of the shared catalogue.
 *
 * - candidates(): which enabled provider lines carry a logical title, with the stream ID it has THERE.
 * - listingJson(): the app-facing stream list built from catalog_items (public IDs), file-cached per
 *   catalogue version.
 *
 * Catalogue mode is active for a kind (movie / live) once provider lines are in use and a sync has stored
 * titles of that kind; until then the primary line's own catalogue is passed through (its IDs are the
 * public IDs, exactly as before).
 */
class CatalogueService
{
    public const KINDS = ['movie' => 'get_vod_streams', 'live' => 'get_live_streams'];

    private array $hasItems = [];

    public function __construct(private ProviderRegistry $providers) {}

    public static function syntheticCategoryId(string $kind): string
    {
        return (string) config('services.xtream.catalogue.synthetic_category_ids.'.$kind, $kind === 'live' ? '990002' : '990001');
    }

    public static function syntheticCategoryName(string $kind): string
    {
        return $kind === 'live' ? 'More channels' : 'More titles';
    }

    public function active(string $kind): bool
    {
        if (! $this->providers->usingLines()) {
            return false;
        }
        if (! array_key_exists($kind, $this->hasItems)) {
            try {
                $this->hasItems[$kind] = CatalogItem::where('kind', $kind)->where('active', true)->exists();
            } catch (\Throwable $e) {
                $this->hasItems[$kind] = false;
            }
        }

        return $this->hasItems[$kind];
    }

    /**
     * Provider lines that can serve $publicId (enabled lines only), primary line first.
     * Without a catalogue entry the ID is the primary provider's own stream ID (pass-through mode).
     *
     * @return list<array{endpoint: ProviderEndpoint, providerStreamId: string, ext: ?string}>
     */
    public function candidates(string $kind, string $publicId): array
    {
        if (! $this->providers->usingLines()) {
            $legacy = $this->providers->legacy();

            return $legacy ? [['endpoint' => $legacy, 'providerStreamId' => $publicId, 'ext' => null]] : [];
        }

        $primary = $this->providers->primary();
        if (isset(self::KINDS[$kind]) && ctype_digit($publicId)) {
            try {
                $item = CatalogItem::where('kind', $kind)->where('public_id', (int) $publicId)->first();
            } catch (\Throwable $e) {
                $item = null;
            }
            if ($item) {
                $out = [];
                foreach ($item->sources()->get() as $src) {
                    $endpoint = $this->providers->enabledLines()[$src->provider_line_id] ?? null;
                    if ($endpoint) {
                        $out[] = ['endpoint' => $endpoint, 'providerStreamId' => (string) $src->provider_stream_id, 'ext' => $src->container_extension];
                    }
                }
                usort($out, fn ($a, $b) => ($a['endpoint']->lineId === $primary?->lineId ? 0 : 1) <=> ($b['endpoint']->lineId === $primary?->lineId ? 0 : 1));

                return $out; // empty: the title is no longer carried by any enabled line
            }
        }

        if (ctype_digit($publicId) && (int) $publicId >= CatalogItem::SECONDARY_ID_OFFSET) {
            return []; // our own numbering (secondary-only title no longer listed): never a provider ID
        }

        // Not in the shared catalogue: an ID of the primary line's own catalogue (series episodes, titles
        // added since the last sync, or no sync yet). Never sent to another line.
        return $primary ? [['endpoint' => $primary, 'providerStreamId' => $publicId, 'ext' => null]] : [];
    }

    public static function version(string $kind): int
    {
        try {
            return (int) Cache::get('catalog_version_'.$kind, 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function bumpVersion(string $kind): void
    {
        try {
            Cache::forever('catalog_version_'.$kind, self::version($kind) + 1);
        } catch (\Throwable $e) {
        }
    }

    /** Is there any listed title whose category does not belong to the primary line? */
    public function needsSyntheticCategory(string $kind): bool
    {
        $primaryId = $this->providers->primary()?->lineId;

        return $this->listedQuery($kind)->where(function ($q) use ($primaryId) {
            $q->whereNull('category_line_id')->orWhere('category_line_id', '!=', (int) $primaryId);
        })->exists();
    }

    /**
     * JSON array of the app-facing entries for $kind (optionally one category). Written to a cache file
     * per catalogue version, primary line and category; the path is returned.
     */
    public function listingFile(string $kind, ?string $categoryId): string
    {
        $primaryId = (int) $this->providers->primary()?->lineId;
        $synthetic = self::syntheticCategoryId($kind);
        $file = storage_path('framework/cache/catalog_'.$kind.'_v'.self::version($kind).'_p'.$primaryId.'_c'.md5((string) $categoryId).'.json');
        if (is_file($file)) {
            return $file;
        }

        $query = $this->listedQuery($kind);
        if ($categoryId !== null && $categoryId !== '') {
            if ($categoryId === $synthetic) {
                $query->where(fn ($q) => $q->whereNull('category_line_id')->orWhere('category_line_id', '!=', $primaryId));
            } else {
                $query->where('category_id', $categoryId)->where('category_line_id', $primaryId);
            }
        }

        $tmp = $file.'.'.bin2hex(random_bytes(4)).'.tmp';
        $fh = fopen($tmp, 'wb');
        fwrite($fh, '[');
        $num = 0;
        $query->select(['id', 'public_id', 'name', 'category_id', 'category_line_id', 'container_extension', 'payload'])
            ->chunkById(2000, function ($items) use (&$num, $fh, $primaryId, $synthetic, $kind) {
                foreach ($items as $item) {
                    $entry = json_decode((string) $item->payload, true);
                    $entry = is_array($entry) ? $entry : [];
                    $entry['num'] = ++$num;
                    $entry['name'] = $entry['name'] ?? $item->name;
                    $entry['stream_type'] = $kind === 'live' ? 'live' : 'movie';
                    $entry['stream_id'] = (int) $item->public_id;
                    $entry['category_id'] = ((int) $item->category_line_id === $primaryId && $item->category_id !== null)
                        ? (string) $item->category_id : $synthetic;
                    if ($kind === 'movie') {
                        $entry['container_extension'] = $item->container_extension ?: ($entry['container_extension'] ?? 'mp4');
                    }
                    $entry['direct_source'] = '';
                    fwrite($fh, ($num > 1 ? ',' : '').json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                }
            });
        fwrite($fh, ']');
        fclose($fh);
        @rename($tmp, $file);

        return is_file($file) ? $file : $tmp;
    }

    /** Active titles of $kind carried by at least one enabled line. */
    private function listedQuery(string $kind)
    {
        return CatalogItem::query()->where('kind', $kind)->where('active', true)
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))->from('catalog_item_sources')
                    ->join('provider_lines', 'provider_lines.id', '=', 'catalog_item_sources.provider_line_id')
                    ->whereColumn('catalog_item_sources.catalog_item_id', 'catalog_items.id')
                    ->where('provider_lines.enabled', true);
            });
    }
}
