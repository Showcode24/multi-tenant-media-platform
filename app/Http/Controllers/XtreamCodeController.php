<?php

namespace App\Http\Controllers;

use App\Models\ContentCategory;
use App\Models\ContentItem;
use App\Models\EpgSchedule;
use App\Models\Reseller;
use App\Models\Subscriber;
use App\Models\UserGroup;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use App\Services\Providers\CatalogueService;
use App\Services\Providers\ProviderEndpoint;
use App\Services\Providers\ProviderRegistry;
use App\Services\Providers\ProviderSelector;
use App\Services\Providers\StreamSessionRecorder;
use App\Services\Streaming\GateTrace;
use App\Services\Streaming\RangeResolver;
use App\Services\Streaming\StreamAdmission;
use App\Services\Streaming\StreamMetadataCache;
use App\Services\Streaming\StreamTransfer;

class XtreamCodeController extends Controller
{
    /**
     * Authenticate subscriber credentials.
     */
    protected function authenticateSubscriber($username, $password)
    {
        $app = app();
        if (! $app->bound('request')) {
            try {
                $app->instance('request', request());
            } catch (\Throwable $e) {
                // Ignore if request context not available
            }
        }

        if (! Model::getConnectionResolver()) {
            if (! $app->bound('db')) {
                $provider = new DatabaseServiceProvider($app);
                $provider->register();
                $provider->boot();
            }
            Model::setConnectionResolver($app->make('db'));
        }

        $username = trim((string) $username);
        $password = trim((string) $password);

        if ($username === '' || $password === '') {
            return null;
        }

        // 1. Match Subscriber by username or name (case-insensitive)
        $subscriber = Subscriber::whereRaw('LOWER(username) = ?', [strtolower($username)])->first();
        if (! $subscriber) {
            $subscriber = Subscriber::whereRaw('LOWER(name) = ?', [strtolower($username)])->first();
        }

        if ($subscriber) {
            $isValidPass = false;
            if ($subscriber->raw_password && $subscriber->raw_password === $password) {
                $isValidPass = true;
            } elseif ($subscriber->password && $subscriber->password === $password) {
                $isValidPass = true;
            } elseif ($subscriber->password && Hash::check($password, $subscriber->password)) {
                $isValidPass = true;
            }

            if ($isValidPass) {
                // If account is paused, disabled, or suspended, immediately block stream access!
                if ($subscriber->status && in_array(strtolower($subscriber->status), ['paused', 'disabled', 'suspended'])) {
                    return null;
                }

                // Check if account has expired
                if ($subscriber->expires_at && strtotime($subscriber->expires_at) < time()) {
                    if ($subscriber->status !== 'expired') {
                        $subscriber->status = 'expired';
                        $subscriber->save();
                    }

                    return null;
                }

                return $subscriber;
            }
        }

        // 2. Fallback: Match Reseller by name or email (case-insensitive)
        $reseller = Reseller::whereRaw('LOWER(name) = ?', [strtolower($username)])
            ->orWhereRaw('LOWER(email) = ?', [strtolower($username)])
            ->first();

        if ($reseller) {
            $isValidPass = false;
            if ($reseller->raw_password && $reseller->raw_password === $password) {
                $isValidPass = true;
            } elseif ($reseller->password && $reseller->password === $password) {
                $isValidPass = true;
            } elseif ($reseller->password && Hash::check($password, $reseller->password)) {
                $isValidPass = true;
            }

            if ($isValidPass) {
                $dummySub = new Subscriber;
                $dummySub->id = $reseller->id;
                $dummySub->name = $reseller->name;
                $dummySub->username = $reseller->name;
                $dummySub->raw_password = $password;
                $dummySub->status = 'active';
                $dummySub->expires_at = now()->addYear();

                return $dummySub;
            }
        }

        return null;
    }

    /**
     * The legacy provider from .env: XTREAM_* (all three set), else XTREAM_DEFAULT_*.
     * Stream Sources are no longer read here: the old query named a column that does not exist (it failed on
     * MySQL and was silently skipped). Provider accounts live in provider_lines; when any line is enabled the
     * .env provider is not used for streaming or catalogues.
     */
    private function getUpstreamConfig(): array
    {
        return ProviderRegistry::legacyConfig();
    }

    /**
     * The provider whose catalogue (categories, IDs, info) is served to apps: the primary enabled provider
     * line, else the .env provider.
     */
    protected function catalogueConfig(): array
    {
        $primary = $this->providers()->primary();

        return $primary ? $primary->config() : $this->getUpstreamConfig();
    }

    /** Cache scope of the provider whose catalogue is currently served. */
    public function catalogueCacheScope(): string
    {
        return self::providerCacheScope($this->catalogueConfig());
    }

    /**
     * Short non-reversible scope for cache keys and file names: hash of provider host + username.
     */
    public static function providerCacheScope(array $config): string
    {
        $host = strtolower(rtrim((string) ($config['host'] ?? ''), '/'));

        return substr(hash('sha256', $host."\n".(string) ($config['username'] ?? '')), 0, 12);
    }

    /**
     * Local content items are published under this offset so their IDs can never be confused with
     * provider stream IDs (fix for the ID collision, audit B-06). Below 2^31 for 32-bit app clients.
     */
    public const LOCAL_ID_OFFSET = 1900000000;

    public static function localPublicId(int $contentItemId): int
    {
        return self::LOCAL_ID_OFFSET + $contentItemId;
    }

    /** The local ContentItem for a published local ID, or null for anything else (provider IDs). */
    protected function localItemForPublicId($streamId): ?ContentItem
    {
        $id = trim((string) $streamId);
        if (! ctype_digit($id) || (int) $id <= self::LOCAL_ID_OFFSET) {
            return null;
        }

        return ContentItem::find((int) $id - self::LOCAL_ID_OFFSET);
    }

    /**
     * Fetch and cache JSON from upstream Xtream provider.
     */
    private function fetchUpstream(string $action, array $params = [], int $cacheSeconds = 1800, ?array $config = null)
    {
        $config ??= $this->catalogueConfig();
        if (($config['host'] ?? '') === '') {
            return null;
        }
        // Scoped to the provider account: a catalogue fetched from provider A is never served as provider B's.
        $cacheKey = 'xtream_'.self::providerCacheScope($config).'_'.$action.'_'.md5(serialize($params));

        return Cache::remember($cacheKey, $cacheSeconds, function () use ($config, $action, $params) {
            $queryParams = array_merge([
                'username' => $config['username'],
                'password' => $config['password'],
                'action' => $action,
            ], $params);

            $url = $config['host'].'/player_api.php?'.http_build_query($queryParams);

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
            curl_setopt($ch, CURLOPT_USERAGENT, 'VLC/3.0.18 LibVLC/3.0.18');
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && $response) {
                $json = json_decode($response, true);
                if (is_array($json)) {
                    return $json;
                }
            }

            return null;
        });
    }

    /**
     * Fetch raw JSON string from upstream Xtream provider without memory-heavy decoding.
     */
    private function fetchUpstreamRaw(string $action, array $params = [], int $cacheSeconds = 1800, ?array $config = null): ?string
    {
        $config ??= $this->catalogueConfig();
        if (($config['host'] ?? '') === '') {
            return null;
        }
        $cacheFile = storage_path('framework/cache/xtream_'.self::providerCacheScope($config).'_'.$action.'_'.md5(serialize($params)).'.json');

        if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheSeconds) {
            $content = file_get_contents($cacheFile);
            if ($content !== false && strlen($content) > 2) {
                return $content;
            }
        }

        $queryParams = array_merge([
            'username' => $config['username'],
            'password' => $config['password'],
            'action' => $action,
        ], $params);

        $url = $config['host'].'/player_api.php?'.http_build_query($queryParams);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_USERAGENT, 'VLC/3.0.18 LibVLC/3.0.18');
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200 && $response && (str_starts_with(trim($response), '[') || str_starts_with(trim($response), '{'))) {
            @file_put_contents($cacheFile, $response);

            return $response;
        }

        return null;
    }

    /**
     * Get pre-cached list of live catalog categories with region tags.
     */
    public static function getLiveCatalogCategories(): array
    {
        $cacheFile = storage_path('app/live_categories.json');
        if (file_exists($cacheFile)) {
            $content = @file_get_contents($cacheFile);
            if ($content) {
                $data = json_decode($content, true);
                if (is_array($data) && ! empty($data)) {
                    return $data;
                }
            }
        }

        return [];
    }

    /**
     * Generate synthetic EPG blocks with archive replay enabled for Catchup TV.
     */
    protected function generateCatchupEpg($streamId, bool $isShort = false): array
    {
        $listings = [];
        $now = time();
        $slotSeconds = 2 * 3600; // 2 hour slots

        if ($isShort) {
            // For short EPG (live channel guide on TV), start from CURRENT slot right now today!
            $startBoundary = floor($now / $slotSeconds) * $slotSeconds;
            $endBoundary = $startBoundary + (24 * 3600); // next 24 hours of programming
        } else {
            // For full catchup table, allow 2 days back up to tomorrow
            $daysBack = 2;
            $startBoundary = floor(($now - ($daysBack * 86400)) / $slotSeconds) * $slotSeconds;
            $endBoundary = ceil(($now + 86400) / $slotSeconds) * $slotSeconds;
        }

        for ($t = $startBoundary; $t < $endBoundary; $t += $slotSeconds) {
            $slotStart = $t;
            $slotEnd = $t + $slotSeconds;
            $dateStr = date('D, M j', $slotStart);
            $timeStr = date('g:i A', $slotStart).' - '.date('g:i A', $slotEnd);
            $title = "Program {$timeStr} ({$dateStr})";
            $desc = "Broadcast programming for {$dateStr} {$timeStr}.";

            $isPastOrNow = ($slotStart <= $now);

            $listings[] = [
                'id' => (string) $slotStart,
                'epg_id' => (string) $slotStart,
                'title' => base64_encode($title),
                'lang' => 'en',
                'start' => date('Y-m-d H:i:s', $slotStart),
                'end' => date('Y-m-d H:i:s', $slotEnd),
                'description' => base64_encode($desc),
                'channel_id' => (string) $streamId,
                'start_timestamp' => (string) $slotStart,
                'stop_timestamp' => (string) $slotEnd,
                'now_playing' => ($now >= $slotStart && $now < $slotEnd) ? 1 : 0,
                'has_archive' => $isPastOrNow ? 1 : 0,
            ];
        }

        return [
            'epg_listings' => $listings,
        ];
    }

    /**
     * Xtream Codes Player API Endpoint (/player_api.php)
     * Every response passes a final guard that removes provider credentials.
     */
    public function playerApi(Request $request)
    {
        $action = (string) $request->query('action', $request->input('action', ''));

        return $this->withoutProviderSecrets($this->handlePlayerApi($request), $action);
    }

    protected function handlePlayerApi(Request $request)
    {
        try {
            $app = app();
            if ($request && $app) {
                try {
                    $app->instance('request', $request);
                } catch (\Throwable $e) {
                }
            }

            $username = $request->query('username', $request->input('username'));
            $password = $request->query('password', $request->input('password'));
            $action = $request->query('action', $request->input('action'));

            $subscriber = $this->authenticateSubscriber($username, $password);

            if (! $subscriber) {
                return response()->json([
                    'user_info' => [
                        'auth' => 0,
                        'status' => 'Disabled',
                        'message' => 'Invalid username, password, or account expired.',
                    ],
                ], 200);
            }

            $allowedCategories = null;
            if (! empty($subscriber->group_id)) {
                try {
                    $group = UserGroup::find($subscriber->group_id);
                    if ($group && ! empty($group->categories) && is_array($group->categories) && count($group->categories) > 0) {
                        $allowedCategories = array_map('strval', $group->categories);
                    }
                } catch (\Throwable $e) {
                }
            }

            $host = $request->getHost() ?: 'xtremetelevisiontv.com';
            $scheme = $request->getScheme() ?: 'https';
            $port = (string) ($request->getPort() ?: ($scheme === 'https' ? '443' : '80'));

            // Action 1: Default Login & User Info
            if (empty($action)) {
                return response()->json([
                    'user_info' => [
                        'username' => $subscriber->username ?: $username,
                        'password' => $subscriber->raw_password ?: $password,
                        'message' => 'Welcome to XTREME CABLE',
                        'auth' => 1,
                        'status' => 'Active',
                        'exp_date' => $subscriber->expires_at ? (string) strtotime($subscriber->expires_at) : '1893456000',
                        'is_trial' => '0',
                        'active_cons' => '0',
                        'created_at' => $subscriber->created_at ? (string) strtotime($subscriber->created_at) : (string) time(),
                        'max_connections' => (string) max(1, min(6, (int) ($subscriber->max_connections ?: 1))),
                        'allowed_output_formats' => ['m3u8', 'ts', 'rtmp', 'mp4', 'mkv', 'avi'],
                    ],
                    'server_info' => [
                        'url' => $host,
                        'port' => $port,
                        'https_port' => '443',
                        'server_protocol' => $scheme,
                        'rtmp_port' => '8888',
                        'timezone' => config('app.timezone', 'UTC'),
                        'timestamp_now' => time(),
                        'time_now' => date('Y-m-d H:i:s'),
                    ],
                ]);
            }

            // Action 2: Live Categories
            if ($action === 'get_live_categories') {
                $categories = $this->fetchUpstream('get_live_categories', [], 3600);
                $categories = $this->withSyntheticCategory('live', $categories);

                if (! is_array($categories) || empty($categories)) {
                    $categories = ContentCategory::all()->map(function ($cat) {
                        return [
                            'category_id' => (string) $cat->id,
                            'category_name' => $cat->name,
                            'parent_id' => 0,
                        ];
                    })->values()->all();
                }

                if ($allowedCategories !== null) {
                    $categories = array_values(array_filter($categories, function ($cat) use ($allowedCategories) {
                        return in_array((string) ($cat['category_id'] ?? ''), $allowedCategories, true);
                    }));
                }

                return response()->json($categories ?: []);
            }

            // Action 3: Live Streams
            if ($action === 'get_live_streams') {
                $catId = $request->query('category_id', $request->input('category_id'));
                if ($allowedCategories !== null && $catId !== null && $catId !== '' && ! in_array((string) $catId, $allowedCategories, true)) {
                    return response()->json([]);
                }

                $params = [];
                if ($catId !== null && $catId !== '') {
                    $params['category_id'] = $catId;
                }

                $streams = $this->catalogue()->active('live')
                    ? json_decode((string) file_get_contents($this->catalogue()->listingFile('live', $params['category_id'] ?? null)), true)
                    : $this->fetchUpstream('get_live_streams', $params, 1800);

                if (! is_array($streams) || empty($streams)) {
                    $query = ContentItem::where('status', 'active')->where(function ($q) {
                        $q->where('content_type', 'live_tv')->orWhereNull('content_type');
                    });

                    if ($catId) {
                        $query->where('category', $catId);
                    }

                    $items = $query->get();
                    $streams = $items->map(function ($item, $idx) use ($scheme, $host) {
                        return [
                            'num' => $idx + 1,
                            'name' => $item->name,
                            'stream_type' => 'live',
                            'stream_id' => self::localPublicId((int) $item->id),
                            'stream_icon' => $item->logo_url ?: "{$scheme}://{$host}/build/assets/logo-B_Ap3gNk.png",
                            'epg_channel_id' => $item->name,
                            'added' => (string) strtotime($item->created_at),
                            'category_id' => (string) ($item->category ?: '1'),
                            'custom_sid' => '',
                            'tv_archive' => 1,
                            'direct_source' => '', // never publish a local item's upstream URL (it may carry credentials)
                            'tv_archive_duration' => 7,
                        ];
                    })->values()->all();
                } else {
                    $streams = $this->withoutProviderDirectSource($streams);
                    foreach ($streams as &$st) {
                        $st['tv_archive'] = 1;
                        $st['tv_archive_duration'] = 7;
                    }
                    unset($st);
                }

                if ($allowedCategories !== null && ($catId === null || $catId === '')) {
                    $streams = array_values(array_filter($streams, function ($st) use ($allowedCategories) {
                        return in_array((string) ($st['category_id'] ?? ''), $allowedCategories, true);
                    }));
                }

                return response()->json($streams ?: []);
            }

            // Action 4: VOD Categories
            if ($action === 'get_vod_categories') {
                $categories = $this->fetchUpstream('get_vod_categories', [], 3600);
                $categories = $this->withSyntheticCategory('movie', $categories);

                if (! is_array($categories) || empty($categories)) {
                    $categories = ContentCategory::all()->map(function ($cat) {
                        return [
                            'category_id' => (string) $cat->id,
                            'category_name' => $cat->name,
                            'parent_id' => 0,
                        ];
                    })->values()->all();
                }

                return response()->json($categories ?: []);
            }

            // Action 5: VOD Streams (Movies)
            if ($action === 'get_vod_streams') {
                $catId = $request->query('category_id', $request->input('category_id'));
                $params = [];
                if ($catId !== null && $catId !== '') {
                    $params['category_id'] = $catId;
                }

                $raw = $this->catalogue()->active('movie')
                    ? (string) file_get_contents($this->catalogue()->listingFile('movie', $params['category_id'] ?? null))
                    : $this->fetchUpstreamRaw('get_vod_streams', $params, 1800);
                if ($raw !== null) {
                    return $this->providerCatalogResponse($raw);
                }

                $query = ContentItem::where('content_type', 'movie')->where('status', 'active');
                if ($catId) {
                    $query->where('category', $catId);
                }
                $items = $query->get();
                $streams = $items->map(function ($item, $idx) {
                    return [
                        'num' => $idx + 1,
                        'name' => $item->name,
                        'stream_type' => 'movie',
                        'stream_id' => self::localPublicId((int) $item->id),
                        'stream_icon' => $item->logo_url ?? '',
                        'rating' => '5.0',
                        'added' => (string) strtotime($item->created_at),
                        'category_id' => (string) ($item->category ?: '1'),
                        'container_extension' => 'mp4',
                        'custom_sid' => '',
                        'direct_source' => '', // never publish a local item's upstream URL (it may carry credentials)
                    ];
                })->values()->all();

                return response()->json($streams ?: []);
            }

            // Action 6: VOD Info
            if ($action === 'get_vod_info') {
                $vodId = $request->query('vod_id', $request->input('vod_id'));
                [$infoConfig, $providerVodId] = $this->providerRefFor('movie', (string) $vodId);
                $info = $infoConfig ? $this->fetchUpstream('get_vod_info', ['vod_id' => $providerVodId], 7200, $infoConfig) : null;
                if (is_array($info) && isset($info['movie_data']) && is_array($info['movie_data']) && $providerVodId !== (string) $vodId) {
                    // The app keeps using the public ID.
                    $info['movie_data']['stream_id'] = (int) $vodId;
                }

                return response()->json($this->withoutProviderDirectSource($info ?: []));
            }

            // Action 7: Series Categories
            if ($action === 'get_series_categories') {
                $categories = $this->fetchUpstream('get_series_categories', [], 3600);

                if (! is_array($categories) || empty($categories)) {
                    $categories = ContentCategory::all()->map(function ($cat) {
                        return [
                            'category_id' => (string) $cat->id,
                            'category_name' => $cat->name,
                            'parent_id' => 0,
                        ];
                    })->values()->all();
                }

                return response()->json($categories ?: []);
            }

            // Action 8: Series List
            if ($action === 'get_series') {
                $catId = $request->query('category_id', $request->input('category_id'));
                $params = [];
                if ($catId !== null && $catId !== '') {
                    $params['category_id'] = $catId;
                }

                $raw = $this->fetchUpstreamRaw('get_series', $params, 1800);
                if ($raw !== null) {
                    return $this->providerCatalogResponse($raw);
                }

                $query = ContentItem::where('content_type', 'series')->where('status', 'active');
                if ($catId) {
                    $query->where('category', $catId);
                }
                $items = $query->get();
                $series = $items->map(function ($item, $idx) {
                    return [
                        'num' => $idx + 1,
                        'name' => $item->name,
                        'series_id' => self::localPublicId((int) $item->id),
                        'cover' => '',
                        'plot' => '',
                        'cast' => '',
                        'director' => '',
                        'genre' => $item->category ?? '',
                        'releaseDate' => date('Y-m-d'),
                        'rating' => '5.0',
                        'category_id' => (string) ($item->category ?: '1'),
                    ];
                })->values()->all();

                return response()->json($series ?: []);
            }

            // Action 9: Series Info (Seasons & Episodes)
            if ($action === 'get_series_info') {
                $seriesId = $request->query('series_id', $request->input('series_id'));
                $info = $this->fetchUpstream('get_series_info', ['series_id' => $seriesId], 7200);

                return response()->json($this->withoutProviderDirectSource($info ?: []));
            }

            // Action 10: EPG
            if ($action === 'get_short_epg') {
                $streamId = $request->query('stream_id', $request->input('stream_id'));
                [$epgConfig, $providerSid] = $this->providerRefFor('live', (string) $streamId);
                $params = ['stream_id' => $providerSid];
                if ($request->filled('limit')) {
                    $params['limit'] = $request->query('limit', $request->input('limit'));
                }
                $epg = $epgConfig ? $this->fetchUpstream('get_short_epg', $params, 600, $epgConfig) : null;

                if (! is_array($epg) || empty($epg['epg_listings']) || isset($epg['error'])) {
                    $epg = $this->generateCatchupEpg($streamId, true);
                }

                return response()->json($epg ?: ['epg_listings' => []]);
            }

            if ($action === 'get_simple_data_table') {
                $streamId = $request->query('stream_id', $request->input('stream_id'));
                [$epgConfig, $providerSid] = $this->providerRefFor('live', (string) $streamId);
                $params = ['stream_id' => $providerSid];
                $table = $epgConfig ? $this->fetchUpstream('get_simple_data_table', $params, 600, $epgConfig) : null;

                if (! is_array($table) || empty($table['epg_listings']) || isset($table['error'])) {
                    $table = $this->generateCatchupEpg($streamId, false);
                }

                return response()->json($table ?: ['epg_listings' => []]);
            }

            // Generic passthrough: only explicitly allowed Xtream actions may reach the provider.
            if (in_array($action, self::XTREAM_ALLOWED_ACTIONS, true)) {
                $allParams = $request->except(['username', 'password', 'action']);
                $res = $this->fetchUpstream($action, $allParams, 1800);

                return response()->json($res !== null ? $this->withoutProviderDirectSource($res) : []);
            }

            // Unknown action: refused without contacting the provider.
            return response()->json(['error' => 'Unsupported action'], 400);
        } catch (\Throwable $e) {
            Log::error('playerApi error: '.$e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json([
                'user_info' => [
                    'auth' => 0,
                    'status' => 'Disabled',
                    'message' => 'Internal server error: '.$e->getMessage(),
                ],
            ], 200);
        }
    }

    /**
     * Xtream player_api actions this server supports. All are handled explicitly above;
     * anything else is refused without contacting the provider.
     */
    private const XTREAM_ALLOWED_ACTIONS = [
        'get_live_categories', 'get_live_streams',
        'get_vod_categories', 'get_vod_streams', 'get_vod_info',
        'get_series_categories', 'get_series', 'get_series_info',
        'get_short_epg', 'get_simple_data_table',
    ];

    /** Adds the "more titles" category when the shared catalogue lists titles outside the primary's categories. */
    private function withSyntheticCategory(string $kind, $categories)
    {
        try {
            if (! is_array($categories) || empty($categories) || ! $this->catalogue()->active($kind)
                || ! $this->catalogue()->needsSyntheticCategory($kind)) {
                return $categories;
            }
        } catch (\Throwable $e) {
            return $categories;
        }
        $categories[] = [
            'category_id' => CatalogueService::syntheticCategoryId($kind),
            'category_name' => CatalogueService::syntheticCategoryName($kind),
            'parent_id' => 0,
        ];

        return $categories;
    }

    /**
     * [provider config, provider stream ID] serving public ID $publicId of $kind (first candidate line),
     * or [null, $publicId] when no provider carries it.
     */
    private function providerRefFor(string $kind, string $publicId): array
    {
        $c = $this->catalogue()->candidates($kind, $publicId)[0] ?? null;

        return $c ? [$c['endpoint']->config(), (string) $c['providerStreamId']] : [null, $publicId];
    }

    /**
     * One candidate per provider line that carries the title, built by $urlFor(endpoint, providerStreamId, knownExt).
     */
    private function providerCandidates(string $kind, string $publicId, callable $urlFor): array
    {
        $out = [];
        foreach ($this->catalogue()->candidates($kind, $publicId) as $c) {
            if ($c['endpoint']->host === '') {
                continue;
            }
            $built = $urlFor($c['endpoint'], (string) $c['providerStreamId'], $c['ext'] ?? null);
            $out[] = [
                'url' => $built['url'],
                'contentType' => $built['contentType'] ?? null,
                'endpoint' => $c['endpoint'],
                'providerStreamId' => (string) $c['providerStreamId'],
            ];
        }

        return $out;
    }

    private function movieExtFor(string $providerStreamId, string $requestedExt, array $config, ?string $knownExt): string
    {
        $cached = $this->normalizeExtension(Cache::get($this->vodExtensionCacheKey($providerStreamId, $config)));
        if ($cached) {
            return $cached;
        }
        $known = $this->normalizeExtension($knownExt);

        return $known ?? $this->getVodExtension($providerStreamId, $requestedExt, $config);
    }

    /** The URL a redirect would point to: the single URL, or the first candidate's. */
    private function firstTargetUrl($target): ?string
    {
        if (is_string($target)) {
            return $target;
        }

        return $target[0]['url'] ?? null;
    }

    private function providerRedirectDisabled()
    {
        return response("Direct provider redirect is disabled.\n", 403, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Raw provider catalog JSON -> JSON response without provider direct_source values.
     */
    private function providerCatalogResponse(string $raw)
    {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return response()->json($this->withoutProviderDirectSource($decoded));
        }

        // Not JSON: returned as before; withoutProviderSecrets() still guards it.
        return response($raw, 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Blank every "direct_source" in provider data (it can carry the provider's own stream URL).
     * Nothing else is touched.
     */
    private function withoutProviderDirectSource($data)
    {
        if (! is_array($data)) {
            return $data;
        }
        foreach ($data as $key => $value) {
            if ($key === 'direct_source') {
                $data[$key] = '';
            } elseif (is_array($value)) {
                $data[$key] = $this->withoutProviderDirectSource($value);
            }
        }

        return $data;
    }

    /**
     * Final guard for player_api: blank any value that carries the provider's credentials.
     * Logs only the action and how many values were blanked.
     */
    private function withoutProviderSecrets($response, string $action)
    {
        try {
            $configs = $this->providers()->allConfigs();
            $redacted = 0;

            if ($response instanceof \Illuminate\Http\JsonResponse) {
                $clean = $response->getData(true);
                foreach ($configs as $config) {
                    $clean = $this->redactProviderSecrets($clean, $config, $redacted);
                }
                if ($redacted > 0) {
                    $response->setData($clean);
                }
            } elseif ($response instanceof \Symfony\Component\HttpFoundation\Response) {
                $content = $response->getContent();
                foreach ($configs as $config) {
                    if (is_string($content) && $this->containsProviderSecret($content, $config)) {
                        $redacted = 1;
                        $response = response()->json(['error' => 'Response withheld'], 502);
                        break;
                    }
                }
            }

            if ($redacted > 0) {
                Log::warning('player_api.provider_secret_redacted', ['action' => $action, 'values' => $redacted]);
            }
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Response withheld'], 502);
        }

        return $response;
    }

    private function redactProviderSecrets($data, array $config, int &$redacted)
    {
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = $this->redactProviderSecrets($value, $config, $redacted);
            }

            return $data;
        }
        if (is_string($data) && $this->containsProviderSecret($data, $config)) {
            $redacted++;

            return '';
        }

        return $data;
    }

    /**
     * True when $value carries the provider username/password: as the whole value, inside an Xtream
     * path (/user/pass/) or query string (username=/password=), or (for passwords of 6+ characters) anywhere.
     * Provider URLs WITHOUT credentials (e.g. artwork on the provider host) are left alone.
     */
    private function containsProviderSecret(string $value, array $config): bool
    {
        $user = (string) ($config['username'] ?? '');
        $pass = (string) ($config['password'] ?? '');
        if ($value === '' || ($user === '' && $pass === '')) {
            return false;
        }
        if (($user !== '' && $value === $user) || ($pass !== '' && $value === $pass)) {
            return true;
        }

        foreach (array_unique([$pass, rawurlencode($pass), urlencode($pass)]) as $p) {
            if ($p === '') {
                continue;
            }
            if (strlen($pass) >= 6 && str_contains($value, $p)) {
                return true;
            }
            if (str_contains($value, '/'.$p.'/') || preg_match('#[?&]password='.preg_quote($p, '#').'(&|$)#i', $value)) {
                return true;
            }
        }

        $host = (string) parse_url((string) ($config['host'] ?? ''), PHP_URL_HOST);
        foreach (array_unique([$user, rawurlencode($user), urlencode($user)]) as $u) {
            if ($u === '') {
                continue;
            }
            if (preg_match('#[?&]username='.preg_quote($u, '#').'(&|$)#i', $value)) {
                return true;
            }
            if ($host !== '' && str_contains($value, $host) && str_contains($value, '/'.$u.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * M3U & M3U8 Playlist Generator (/get.php)
     */
    public function getM3u(Request $request)
    {
        try {
            $app = app();
            if ($request && ! $app->bound('request')) {
                $app->instance('request', $request);
            }

            $username = $request->query('username', $request->input('username'));
            $password = $request->query('password', $request->input('password'));
            $output = $request->query('output', 'ts');

            $subscriber = $this->authenticateSubscriber($username, $password);

            if (! $subscriber) {
                return response("#EXTM3U\n#Invalid credentials or account expired\n", 200, [
                    'Content-Type' => 'text/plain',
                ]);
            }

            $allowedCategories = null;
            if (! empty($subscriber->group_id)) {
                try {
                    $group = UserGroup::find($subscriber->group_id);
                    if ($group && ! empty($group->categories) && is_array($group->categories) && count($group->categories) > 0) {
                        $allowedCategories = array_map('strval', $group->categories);
                    }
                } catch (\Throwable $e) {
                }
            }

            $scheme = $request ? $request->getScheme() : 'https';
            $host = $request ? $request->getHost() : 'xtremetelevisiontv.com';
            $portStr = ($request && $request->getPort() && ! in_array($request->getPort(), [80, 443])) ? ':'.$request->getPort() : '';
            $baseUrl = "{$scheme}://{$host}{$portStr}";

            $epgUrl = "{$baseUrl}/xmltv.php?username={$username}&password={$password}";
            $m3u = "#EXTM3U url-tvg=\"{$epgUrl}\"\n";

            $items = ContentItem::where('status', 'active')->get();

            $ext = $output === 'm3u8' ? 'm3u8' : 'ts';
            if (! $items->isEmpty()) {
                foreach ($items as $item) {
                    if ($allowedCategories !== null && ! in_array((string) $item->category, $allowedCategories, true) && ! in_array((string) $item->id, $allowedCategories, true)) {
                        continue;
                    }
                    $categoryName = $item->category ?: 'General';
                    $publicId = self::localPublicId((int) $item->id);
                    $streamUrl = "{$baseUrl}/live/{$username}/{$password}/{$publicId}.{$ext}";

                    $m3u .= "#EXTINF:-1 tvg-id=\"{$publicId}\" tvg-name=\"{$item->name}\" group-title=\"{$categoryName}\" catchup=\"default\" catchup-days=\"7\",{$item->name}\n";
                    $m3u .= "{$streamUrl}\n";
                }
            } else {
                $upstreamStreams = $this->catalogue()->active('live')
                    ? json_decode((string) file_get_contents($this->catalogue()->listingFile('live', null)), true)
                    : $this->fetchUpstream('get_live_streams', [], 1800);
                if (is_array($upstreamStreams)) {
                    foreach ($upstreamStreams as $st) {
                        $cid = (string) ($st['category_id'] ?? '');
                        if ($allowedCategories !== null && ! in_array($cid, $allowedCategories, true)) {
                            continue;
                        }
                        $sid = $st['stream_id'] ?? '';
                        $name = $st['name'] ?? "Stream {$sid}";
                        $catName = $st['category_name'] ?? 'Live TV';
                        $logo = $st['stream_icon'] ?? '';
                        $streamUrl = "{$baseUrl}/live/{$username}/{$password}/{$sid}.{$ext}";

                        $m3u .= "#EXTINF:-1 tvg-id=\"{$sid}\" tvg-name=\"{$name}\" tvg-logo=\"{$logo}\" group-title=\"{$catName}\" catchup=\"default\" catchup-days=\"7\",{$name}\n";
                        $m3u .= "{$streamUrl}\n";
                    }
                }
            }

            return response($m3u, 200, [
                'Content-Type' => 'audio/x-mpegurl',
                'Content-Disposition' => 'attachment; filename="xtreamcable_'.$username.'.m3u"',
            ]);
        } catch (\Throwable $e) {
            return response("#EXTM3U\n#Error: ".$e->getMessage()."\n", 200, [
                'Content-Type' => 'text/plain',
            ]);
        }
    }

    /**
     * Cache key for resolved VOD container extensions.
     * "v2": entries written by the old substring matcher (key "vod_ext_<id>") could belong to a
     * different movie, so they are deliberately never read again.
     */
    private const VOD_EXT_CACHE_PREFIX = 'vod_ext_v2_';

    private const VOD_EXT_CACHE_SECONDS = 86400 * 7;

    /** Upstream statuses that usually mean "line busy / connection limit reached" and may clear after a moment. */
    private const STREAM_RETRYABLE_STATUSES = [401, 403, 429, 458, 503, 509, 513];

    /** Total upstream attempts for a retryable status (first try included). */
    private const STREAM_MAX_ATTEMPTS = 3;

    /** Drop an upstream transfer that delivers no data at all for this long (stalled provider / dead socket). */
    private const STREAM_STALL_SECONDS = 300;

    /** A stream slot that has not been refreshed for this long is treated as gone. */
    private const STREAM_SLOT_STALE_SECONDS = 120;

    private const STREAM_SLOT_HEARTBEAT_SECONDS = 15;

    /**
     * Resolve the exact upstream container extension for a VOD stream ID.
     */
    protected function getVodExtension($streamId, $requestedExt = 'mp4', ?array $config = null): string
    {
        // $streamId is a PROVIDER stream ID of $config's provider. Local content items are never looked up
        // here (they have their own published ID range, see LOCAL_ID_OFFSET).
        $streamId = trim((string) $streamId);
        $requested = $this->normalizeExtension($requestedExt) ?? 'mp4';
        $config ??= $this->catalogueConfig();

        if ($streamId === '') {
            return $requested;
        }

        $cached = $this->normalizeExtension(Cache::get($this->vodExtensionCacheKey($streamId, $config)));
        if ($cached) {
            return $cached;
        }

        // Exact-ID lookup in this provider's cached catalog (never a prefix / neighbouring-entry match).
        $ext = $this->findVodExtensionInCatalogCache($streamId, $config);
        if ($ext) {
            $this->rememberVodExtension($streamId, $ext, $config);

            return $ext;
        }

        // Fast upstream lookup using get_vod_info
        try {
            $info = $this->fetchUpstream('get_vod_info', ['vod_id' => $streamId], 86400 * 7, $config);
            $ext = $this->normalizeExtension($info['movie_data']['container_extension'] ?? $info['info']['container_extension'] ?? null);
            if ($ext) {
                $this->rememberVodExtension($streamId, $ext, $config);

                return $ext;
            }
        } catch (\Throwable $e) {
        }

        // The extension the player asked for comes from the provider's own catalog entry.
        // It is used as-is but NOT cached, so a later exact lookup can still win.
        return $requested;
    }

    private function normalizeExtension($ext): ?string
    {
        $ext = strtolower(trim(ltrim(trim((string) $ext), '.')));

        return preg_match('/^[a-z0-9]{1,5}$/', $ext) ? $ext : null;
    }

    private function vodExtensionCacheKey(string $streamId, ?array $config): string
    {
        return self::VOD_EXT_CACHE_PREFIX.self::providerCacheScope($config ?? $this->catalogueConfig()).'_'.$streamId;
    }

    private function rememberVodExtension(string $streamId, string $ext, ?array $config = null): void
    {
        Cache::put($this->vodExtensionCacheKey($streamId, $config), $ext, self::VOD_EXT_CACHE_SECONDS);
    }

    private function forgetVodExtension(string $streamId, ?array $config = null): void
    {
        Cache::forget($this->vodExtensionCacheKey($streamId, $config));
    }

    /**
     * Find the container_extension of exactly this stream_id in the provider's cached get_vod_streams files.
     * Only the JSON object that owns the matching "stream_id" is read, so a similar ID (prefix)
     * or a neighbouring movie can never supply the extension.
     */
    private function findVodExtensionInCatalogCache(string $streamId, ?array $config = null): ?string
    {
        $scope = self::providerCacheScope($config ?? $this->catalogueConfig());
        $files = glob(storage_path('framework/cache/xtream_'.$scope.'_get_vod_streams_*.json')) ?: [];
        $idPattern = '/"stream_id"\s*:\s*"?'.preg_quote($streamId, '/').'"?\s*[,}]/';

        foreach ($files as $file) {
            $content = @file_get_contents($file);
            if (! $content || ! preg_match_all($idPattern, $content, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches[0] as $match) {
                $entry = $this->extractJsonObjectAt($content, (int) $match[1]);
                if (! is_array($entry) || trim((string) ($entry['stream_id'] ?? '')) !== $streamId) {
                    continue;
                }

                $ext = $this->normalizeExtension($entry['container_extension'] ?? null);
                if ($ext) {
                    return $ext;
                }
            }
        }

        return null;
    }

    /**
     * Decode the innermost JSON object that contains byte offset $offset.
     */
    private function extractJsonObjectAt(string $content, int $offset): ?array
    {
        $start = strrpos($content, '{', $offset - strlen($content));
        if ($start === false) {
            return null;
        }

        $length = strlen($content);
        $limit = min($length, $start + 65536);
        $depth = 0;
        $inString = false;

        for ($i = $start; $i < $limit; $i++) {
            $c = $content[$i];
            if ($inString) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === '"') {
                    $inString = false;
                }

                continue;
            }
            if ($c === '"') {
                $inString = true;
            } elseif ($c === '{' || $c === '[') {
                $depth++;
            } elseif ($c === '}' || $c === ']') {
                $depth--;
                if ($depth === 0) {
                    $decoded = json_decode(substr($content, $start, $i - $start + 1), true);

                    return is_array($decoded) ? $decoded : null;
                }
            }
        }

        return null;
    }

    /**
     * Proxy video/audio stream directly to client with transparent Range and HTTP 206 forwarding.
     *
     * Upstream failures are returned to the player with a real error status (never an empty 200),
     * the upstream connection is closed as soon as the viewer disconnects, and live streams are only
     * cut when the subscriber exceeds their own max_connections.
     *
     * $target is either one URL (a local content item or an HLS segment: its provider account is recognised
     * from the credentials it carries) or a list of candidates, one per provider line that carries the title:
     *   [['url' => ..., 'endpoint' => ProviderEndpoint|null, 'providerStreamId' => ..., 'contentType' => ...], ...]
     *
     * Connection gates (Phase 2D, per provider account since the multi-provider work): every upstream
     * stream connection is opened only while this request holds one of that account's slots
     * (UpstreamConnectionGate, as many slots as the account's connection limit). A newer request of the SAME
     * player supersedes its previous stream and, for movies/series with trusted metadata, gets its headers
     * early so the player closes its previous request; the new upstream connection opens only after the
     * previous one is closed and its slot released. Anyone else is refused when the account is full.
     *
     * Failover: candidates are ordered by ProviderSelector. A line that is full or fails BEFORE the first
     * byte reaches the player is released and the next line is tried (failover.max_candidates at most).
     * Once headers or bytes went out, the provider is never switched.
     *
     * ($attempt is kept for signature compatibility; retries are handled internally.)
     */
    protected function proxyStream($target, string $defaultContentType = 'video/mp2t', ?Request $request = null, ?string $streamId = null, ?string $contextType = null, $subscriber = null, int $attempt = 1, ?string $routeKind = null)
    {
        $rangeHeader = null;
        if ($request) {
            $rangeHeader = $request->header('Range') ?: $request->server('HTTP_RANGE');
        } elseif (! empty($_SERVER['HTTP_RANGE'])) {
            $rangeHeader = $_SERVER['HTTP_RANGE'];
        }

        // Keep running after the viewer disconnects so the write callback can see the abort,
        // stop cURL and close the upstream socket (instead of PHP dying mid-transfer and leaking it).
        @ignore_user_abort(true);
        @set_time_limit(0);
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        @ini_set('zlib.output_compression', 'Off');

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $isHeadRequest = ($request && $request->isMethod('HEAD')) || (! empty($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'HEAD');

        $routeKind = $routeKind ?? ($contextType ?? 'other');
        $owner = $this->streamOwnerKey($subscriber);
        $player = $owner.'|'.$this->clientFingerprint($request);
        $requestTrace = [
            'kind' => $routeKind,
            'stream' => $streamId,
            'head' => $isHeadRequest,
            'range' => $rangeHeader ? substr((string) $rangeHeader, 0, 60) : null,
        ];

        $candidates = $this->prepareCandidates($target, $defaultContentType);
        if ($candidates === []) {
            GateTrace::ev('request_failed', $requestTrace + ['result' => 'no_provider']);
            $this->sendGateRefusal(404, 'Stream not available from any provider.', $isHeadRequest);
            exit;
        }

        // A player stays on the line it started this title on: a seek must read the same file.
        $bindKey = $this->bindingKey($player, $routeKind, $streamId);
        $bound = $bindKey ? $this->boundGateKey($bindKey) : null;
        $candidates = count($candidates) > 1 ? app(ProviderSelector::class)->order($candidates, $bound) : $candidates;
        if ($bound !== null && $candidates[0]['gateKey'] === $bound && ($isHeadRequest || $this->rangeStart($rangeHeader) > 0)) {
            $candidates = [$candidates[0]];
        }
        $candidates = array_slice($candidates, 0, max(1, (int) config('services.xtream.failover.max_candidates', 3)));

        // Trusted metadata (movies/series only, and only when a single line can serve the request: sizes
        // differ between providers) and the resolved single range.
        $earlyCapable = in_array($routeKind, ['movie', 'series'], true) && count($candidates) === 1;
        $metaCache = null;
        $metaKey = null;
        $meta = null;
        $plan = null;
        if ($earlyCapable) {
            try {
                $metaCache = StreamMetadataCache::make();
                $metaKey = $metaCache->key($routeKind, $candidates[0]['url']);
                $meta = $metaCache->get($metaKey);
            } catch (\Throwable $e) {
                $meta = null;
            }
            $ifRange = $request ? (string) $request->header('If-Range', '') : '';
            if ($meta && $ifRange === '') {
                $plan = RangeResolver::resolve(RangeResolver::parse($rangeHeader), $meta['size']);
            }
        }

        // Answerable locally from trusted metadata (HEAD, unsatisfiable range): no gate, no provider connection.
        if ($plan && ($plan['status'] === 416 || $isHeadRequest)) {
            $this->emitPlannedHeaders($plan, $meta['type']);
            GateTrace::ev('headers_sent', $requestTrace + ['status' => $plan['status'], 'source' => 'local_metadata']);
            GateTrace::ev('request_completed', $requestTrace + ['result' => 'local_answer', 'status' => $plan['status']]);
            exit;
        }

        $slot = null;
        $outcome = 'unknown';
        $current = null;
        $count = count($candidates);
        try {
            foreach ($candidates as $i => $cand) {
                $isLast = $i === $count - 1;
                $token = bin2hex(random_bytes(12));
                $trace = $requestTrace + ['token' => substr($token, 0, 12), 'gate' => $cand['gateKey'], 'attempt' => $i + 1];
                GateTrace::ev('request_accepted', $trace + ['owner' => $owner, 'player' => substr(hash('sha256', $player), 0, 12)]);

                try {
                    $admission = StreamAdmission::make($cand['gateKey'], $cand['slots']);
                } catch (\Throwable $e) {
                    // Fail closed: without a working lock no upstream connection may be opened.
                    GateTrace::ev('request_failed', $trace + ['result' => 'gate_unavailable']);
                    if ($isLast) {
                        $this->sendGateRefusal(503, 'Stream gate unavailable.', $isHeadRequest);
                        $outcome = 'gate_unavailable';
                    }

                    continue;
                }

                $transfer = new StreamTransfer($token);
                $transfer->registry = $admission->registry();
                $transfer->metaCache = $metaCache;
                $transfer->metaKey = $metaKey;
                $transfer->learnMetadata = in_array($routeKind, ['movie', 'series'], true);
                if ($transfer->learnMetadata && $metaCache === null) {
                    // Several candidates: still learn this line's metadata for later single-line requests.
                    try {
                        $transfer->metaCache = StreamMetadataCache::make();
                        $transfer->metaKey = $transfer->metaCache->key($routeKind, $cand['url']);
                    } catch (\Throwable $e) {
                        $transfer->learnMetadata = false;
                    }
                }
                $transfer->fault = GateTrace::fault($request);
                $transfer->traceFields = $trace;
                $current = [$admission, $transfer];

                // Fatal errors skip finally: release from a shutdown function too (idempotent, and never while
                // the cURL handle still exists).
                register_shutdown_function(function () use ($admission, $transfer, $player) {
                    $this->finishGate($admission, $transfer, $player, 'shutdown');
                });

                $run = $this->runGatedStream($admission, $transfer, [
                    'targetUrl' => $cand['url'],
                    'defaultContentType' => $cand['contentType'],
                    'request' => $request,
                    'streamId' => $streamId,
                    'providerStreamId' => $cand['providerStreamId'] ?? $streamId,
                    'endpoint' => $cand['endpoint'],
                    'gateKey' => $cand['gateKey'],
                    'lineId' => $cand['lineId'],
                    'contextType' => $contextType,
                    'subscriber' => $subscriber,
                    'rangeHeader' => $rangeHeader,
                    'isHead' => $isHeadRequest,
                    'owner' => $owner,
                    'player' => $player,
                    'plan' => $plan,
                    'meta' => $meta,
                    'routeKind' => $routeKind,
                    'allowFailover' => ! $isLast,
                    'attempt' => $i + 1,
                ], $slot);

                // The slot first (the handle is already destroyed), then the advisory per-subscriber slot.
                $this->finishGate($admission, $transfer, $player, 'finally');
                $this->releaseStreamSlot($slot);
                $slot = null;
                $this->sessions()->finish($transfer->sessionId, $run['outcome'], $run['result'], $transfer->firstByteAfter(), $run['reason']);
                $current = null;

                if ($run['failover']) {
                    if ($run['reason'] !== 'line_full') {
                        ProviderSelector::startCooldown($cand['gateKey']);
                    }
                    GateTrace::ev('failover', $trace + ['reason' => $run['reason']]);
                    $outcome = 'failover_exhausted';

                    continue;
                }

                $outcome = $run['outcome'];
                if (($run['result']['headers_sent'] ?? false) && ! ($run['result']['error_sent'] ?? false)) {
                    if ($bindKey && $bound !== $cand['gateKey']) {
                        $this->bindLine($bindKey, $cand['gateKey']);
                    }
                    if ($routeKind === 'live' && $request && ! empty($run['result']['effective_origin'])) {
                        // HLS segments of this playlist come from where the playlist really came from.
                        $this->grantHls($request, $subscriber, $run['result']['effective_origin'], $cand['lineId'], $cand['gateKey']);
                    }
                }
                break;
            }
        } catch (\Throwable $e) {
            $outcome = 'exception:'.class_basename($e);
            if ($current) {
                [$a, $t] = $current;
                $this->finishGate($a, $t, $player, 'finally');
                $this->sessions()->finish($t->sessionId, 'exception', null, $t->firstByteAfter(), class_basename($e));
            }
            $this->releaseStreamSlot($slot);
            GateTrace::ev('request_completed', $requestTrace + ['result' => $outcome]);
            if (! headers_sent()) {
                throw $e; // normal Laravel error response
            }
            // Headers (with a Content-Length) already went out: an error page must never be appended to the
            // media body. Report it and end the response; the player sees a short read.
            try {
                report($e);
            } catch (\Throwable $ignored) {
            }
            exit;
        }

        GateTrace::ev('request_completed', $requestTrace + ['result' => $outcome]);
        exit;
    }

    /**
     * Normalise $target into candidates with their gate (provider account) and connection limit.
     */
    private function prepareCandidates($target, string $defaultContentType): array
    {
        $list = is_string($target) ? [['url' => $target, 'endpoint' => $this->providers()->endpointForUrl($target)]] : (array) $target;
        $out = [];
        foreach ($list as $t) {
            if (empty($t['url'])) {
                continue;
            }
            /** @var ProviderEndpoint|null $endpoint */
            $endpoint = $t['endpoint'] ?? null;
            $out[] = [
                'url' => (string) $t['url'],
                'endpoint' => $endpoint,
                'providerStreamId' => isset($t['providerStreamId']) ? (string) $t['providerStreamId'] : null,
                'contentType' => $t['contentType'] ?? $defaultContentType,
                // A URL of no known provider account (e.g. a local item elsewhere) has its own "direct" gate.
                'gateKey' => $endpoint ? $endpoint->gateKey : 'direct',
                'slots' => $endpoint ? $endpoint->maxConnections : max(1, (int) config('services.xtream.direct_max_connections', 1)),
                'lineId' => $endpoint?->lineId,
            ];
        }

        return $out;
    }

    private function bindingKey(string $player, string $routeKind, ?string $streamId): ?string
    {
        if ($streamId === null || $streamId === '' || ! $this->providers()->usingLines()) {
            return null;
        }

        return 'stream_bind_'.substr(hash('sha256', $player."\n".$routeKind."\n".$streamId), 0, 40);
    }

    private function boundGateKey(string $bindKey): ?string
    {
        try {
            $v = Cache::get($bindKey);
        } catch (\Throwable $e) {
            return null;
        }

        return is_string($v) && $v !== '' ? $v : null;
    }

    private function bindLine(string $bindKey, string $gateKey): void
    {
        try {
            Cache::put($bindKey, $gateKey, max(60, (int) config('services.xtream.failover.sticky_seconds', 21600)));
        } catch (\Throwable $e) {
        }
    }

    private function rangeStart(?string $rangeHeader): int
    {
        return ($rangeHeader && preg_match('/bytes\s*=\s*(\d+)\s*-/i', $rangeHeader, $m)) ? (int) $m[1] : 0;
    }

    protected function providers(): ProviderRegistry
    {
        return app(ProviderRegistry::class);
    }

    protected function catalogue(): CatalogueService
    {
        return app(CatalogueService::class);
    }

    private function sessions(): StreamSessionRecorder
    {
        return app(StreamSessionRecorder::class);
    }

    /**
     * Admission, optional early headers, waiting for the slot, then the relay.
     *
     * @return array{outcome: string, failover: bool, reason: ?string, result: ?array}
     */
    private function runGatedStream(StreamAdmission $admission, StreamTransfer $transfer, array $c, ?array &$slot): array
    {
        $trace = $transfer->traceFields;
        $isHead = $c['isHead'];
        $plan = $c['plan'];
        $cfg = (array) config('services.xtream.gate', []);

        GateTrace::ev('lock_attempt', $trace);
        // HEAD without metadata may not supersede a running stream (it is not playback).
        $state = $admission->enter($transfer->token, $c['owner'], $c['player'], ['kind' => $c['routeKind']], ! $isHead);

        if ($state === StreamAdmission::REFUSED) {
            GateTrace::ev('admission_refused', $trace);
            if ($c['allowFailover']) {
                return ['outcome' => 'line_full', 'failover' => true, 'reason' => 'line_full', 'result' => null];
            }
            $this->sendGateRefusal(503, 'Stream provider connection is in use (connection limit reached).', $isHead);

            return ['outcome' => 'refused_503', 'failover' => false, 'reason' => 'line_full', 'result' => null];
        }

        $earlySent = false;
        if ($state === StreamAdmission::WAIT) {
            GateTrace::ev('handover_wait', $trace + ['early' => (bool) $plan]);
            if ($plan) {
                // Headers before the provider is contacted: the player closes its previous request on these.
                $this->emitPlannedHeaders($plan, $c['meta']['type']);
                $earlySent = true;
                $transfer->early = $plan + ['type' => $c['meta']['type']];
                GateTrace::ev('headers_sent', $trace + ['status' => $plan['status'], 'source' => 'early_metadata', 'length' => $plan['length']]);
            }
            if ($transfer->fault === 'exception_after_early_headers') {
                throw new \RuntimeException('injected test fault');
            }

            $deadline = microtime(true) + (float) ($cfg['wait_seconds'] ?? 10);
            $pollUs = max(5, (int) ($cfg['poll_ms'] ?? 25)) * 1000;
            while (true) {
                usleep($pollUs);
                $s = $admission->poll($transfer->token, $c['owner'], $c['player'], ['kind' => $c['routeKind']]);
                if ($s === StreamAdmission::ACQUIRED) {
                    break;
                }
                if ($s === StreamAdmission::SUPERSEDED || $s === StreamAdmission::REFUSED || microtime(true) > $deadline) {
                    $why = $s === StreamAdmission::WAITING ? 'gate_timeout' : $s;
                    GateTrace::ev('handover_abandoned', $trace + ['why' => $why, 'early' => $earlySent]);
                    if (! $earlySent) {
                        $why === StreamAdmission::SUPERSEDED
                            ? $this->sendGateRefusal(409, 'Stream replaced by a newer request from this player.', $isHead)
                            : $this->sendGateRefusal(503, 'Stream provider connection is in use (connection limit reached).', $isHead);
                    }

                    // With early headers sent no status can follow: ending the response closes the connection.
                    return ['outcome' => 'handover_'.$why, 'failover' => false, 'reason' => $why, 'result' => null];
                }
            }
        }

        GateTrace::ev('lock_acquired', $trace + ['path' => $state === StreamAdmission::WAIT ? 'handover' : 'free']);

        // A HEAD probe is not a playback connection: it must not count against (or cut) running streams.
        $slot = $isHead ? null : $this->registerStreamSlot($c['subscriber'], $c['contextType']);
        $transfer->startedAt = microtime(true);
        if (! $isHead) {
            $transfer->sessionId = $this->sessions()->start($c['lineId'], $c['gateKey'], $c['subscriber'], $c['routeKind'],
                $c['streamId'], $c['providerStreamId'], $c['attempt']);
        }

        return $earlySent ? $this->relayAfterEarlyHeaders($transfer, $c) : $this->relayNormal($transfer, $c, $slot);
    }

    /**
     * Relay for a request whose headers were already sent from trusted metadata (never fails over).
     */
    private function relayAfterEarlyHeaders(StreamTransfer $transfer, array $c): array
    {
        $attempts = 0;
        do {
            if ($attempts > 0) {
                usleep(500000 * $attempts);
            }
            $attempts++;
            $result = $this->relayUpstream($c['targetUrl'], $c['defaultContentType'], $c['rangeHeader'], false, $c['contextType'], null, $transfer);
        } while ($result['stopped'] === 'early_upstream_retryable' && $result['bytes'] === 0
            && $attempts < self::STREAM_MAX_ATTEMPTS && ! connection_aborted());

        if ($result['stopped'] === 'upstream_mismatch' && $transfer->metaCache && $transfer->metaKey) {
            // The provider no longer matches what was promised: forget it and stop early headers for a while.
            $transfer->metaCache->invalidate($transfer->metaKey);
            GateTrace::ev('metadata_invalidated', $transfer->traceFields);
        }

        $this->logStreamOutcome($result, [
            'context' => $c['contextType'],
            'stream_id' => $c['streamId'],
            'line' => $c['lineId'],
            'ext' => $this->normalizeExtension(pathinfo(parse_url($c['targetUrl'], PHP_URL_PATH) ?? '', PATHINFO_EXTENSION)),
            'fallback_ext' => null,
            'attempts' => $attempts,
            'client_status' => $result['stopped'] === 'upstream_mismatch' ? 0 : null,
            'head' => false,
            'range' => true,
            'early_headers' => true,
            'subscriber_id' => $c['subscriber']->id ?? null,
        ]);

        $outcome = 'early_'.($result['stopped'] ?? ($result['curl_errno'] ? 'curl_error' : 'complete'));

        return ['outcome' => $outcome, 'failover' => false, 'reason' => $this->failureReason($result), 'result' => $result];
    }

    /**
     * Pre-gate relay flow (retries and extension fallback), strictly sequential inside one slot hold.
     * With another line still available, a provider failure before the first byte returns failover
     * instead of an error (same-URL retries are skipped then: the next line is the better retry).
     */
    private function relayNormal(StreamTransfer $transfer, array $c, ?array $slot): array
    {
        $targetUrl = $c['targetUrl'];
        $request = $c['request'];
        $isHeadRequest = $c['isHead'];
        $contextType = $c['contextType'];
        $rangeHeader = $c['rangeHeader'];
        $providerConfig = $c['endpoint'] ? $c['endpoint']->config() : null;
        $providerStreamId = (string) ($c['providerStreamId'] ?? '');
        $started = microtime(true);
        $fallbackUsed = null;

        $result = $this->relayUpstream($targetUrl, $c['defaultContentType'], $rangeHeader, $isHeadRequest, $contextType, $slot, $transfer);
        $attempts = 1;

        // Connection-limit style refusals can clear once a previous stream on the line has closed.
        while (! $c['allowFailover'] && ! $result['headers_sent'] && $result['stopped'] === null && ! $isHeadRequest
            && in_array($result['http_code'], self::STREAM_RETRYABLE_STATUSES, true)
            && $attempts < self::STREAM_MAX_ATTEMPTS && ! connection_aborted()) {
            usleep(500000 * $attempts);
            $attempts++;
            $result = $this->relayUpstream($targetUrl, $c['defaultContentType'], $rangeHeader, $isHeadRequest, $contextType, $slot, $transfer);
        }

        // Movies: the provider may store this title under a different container. Try the extension
        // the player asked for and the mp4<->mkv twin, once each, and remember what actually works.
        if (! $result['headers_sent'] && $result['stopped'] === null && $contextType === 'movie' && $providerStreamId !== '' && $providerConfig
            && in_array($result['http_code'], [404, 410], true)
            && ($base = $this->providerMovieUrlBase($targetUrl, $providerStreamId, $providerConfig)) !== null) {
            $this->forgetVodExtension($providerStreamId, $providerConfig);
            $currentExt = $this->normalizeExtension(pathinfo(parse_url($targetUrl, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));

            foreach ($this->vodFallbackExtensions($currentExt, $request) as $altExt) {
                if (connection_aborted()) {
                    break;
                }
                $altType = ($altExt === 'mkv') ? 'video/x-matroska' : 'video/mp4';
                if ($transfer->metaCache) {
                    $transfer->metaKey = $transfer->metaCache->key($c['routeKind'], $base.'.'.$altExt);
                }
                $altResult = $this->relayUpstream($base.'.'.$altExt, $altType, $rangeHeader, $isHeadRequest, $contextType, $slot, $transfer);
                $attempts++;
                if ($altResult['headers_sent']) {
                    $this->rememberVodExtension($providerStreamId, $altExt, $providerConfig);
                    $fallbackUsed = $altExt;
                }
                if ($altResult['headers_sent'] || $altResult['stopped'] !== null) {
                    $result = $altResult;
                    break;
                }
            }
        }

        $failover = ! $result['headers_sent'] && $c['allowFailover'] && $this->failoverEligible($result);

        $clientStatus = null;
        if (! $failover && ! $result['headers_sent'] && $result['stopped'] !== 'client_aborted') {
            $clientStatus = $this->sendStreamError($result, $isHeadRequest);
            $result['error_sent'] = true;
            GateTrace::ev('headers_sent', $transfer->traceFields + ['status' => $clientStatus, 'source' => 'error']);
        }

        $this->logStreamOutcome($result, [
            'context' => $contextType,
            'stream_id' => $c['streamId'],
            'line' => $c['lineId'],
            'ext' => $this->normalizeExtension(pathinfo(parse_url($targetUrl, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION)),
            'fallback_ext' => $fallbackUsed,
            'attempts' => $attempts,
            'client_status' => $failover ? 'failover' : $clientStatus,
            'head' => $isHeadRequest,
            'range' => $rangeHeader ? true : false,
            'subscriber_id' => $c['subscriber']->id ?? null,
            'seconds' => round(microtime(true) - $started, 2),
        ]);

        if ($failover) {
            return ['outcome' => 'failover', 'failover' => true, 'reason' => $this->failureReason($result), 'result' => $result];
        }
        $outcome = $clientStatus !== null ? 'error_'.$clientStatus : ($result['stopped'] ?? ($result['curl_errno'] ? 'curl_error' : 'complete'));

        return ['outcome' => $outcome, 'failover' => false, 'reason' => $clientStatus !== null ? $this->failureReason($result) : null, 'result' => $result];
    }

    /** A provider-side failure with nothing sent to the player yet: another line may serve the request. */
    private function failoverEligible(array $result): bool
    {
        if (! in_array($result['stopped'], [null, 'stalled'], true) || connection_aborted()) {
            return false;
        }

        return $result['curl_errno'] !== 0 || $result['http_code'] === 0
            || ($result['http_code'] >= 400 && $result['http_code'] !== 416);
    }

    /** Normal ends of a transfer (viewer left, newer request, promised length done): not failures. */
    private const NORMAL_STOPS = ['complete', 'client_aborted', 'superseded', 'yielded', 'budget_complete', 'head_done'];

    private function failureReason(array $result): ?string
    {
        if (in_array($result['stopped'], self::NORMAL_STOPS, true)) {
            return null;
        }
        if ($result['stopped'] !== null) {
            return (string) $result['stopped'];
        }
        if ($result['curl_errno'] !== 0) {
            return 'curl_'.$result['curl_errno'];
        }

        return $result['http_code'] >= 400 || $result['http_code'] === 0 ? 'http_'.$result['http_code'] : null;
    }

    /**
     * Release the account slot: never while the upstream cURL handle still exists (it may still hold the
     * provider socket). Idempotent; called from finally and from a shutdown function.
     */
    private function finishGate(StreamAdmission $admission, StreamTransfer $transfer, string $player, string $where): void
    {
        if ($transfer->finished) {
            return;
        }
        if ($transfer->handleAlive()) {
            // Fail safe: keep the lock. It is freed when the process frees the handle / ends the request.
            GateTrace::ev('release_deferred_handle_alive', $transfer->traceFields + ['where' => $where]);

            return;
        }

        try {
            $released = $admission->leave($transfer->token, $player);
        } catch (\Throwable $e) {
            // Records could not be updated (meta lock unavailable): still free the slot itself.
            $released = $admission->releaseGateOnly();
            GateTrace::ev('release_records_failed', $transfer->traceFields);
        }
        $transfer->finished = true;
        if ($released) {
            GateTrace::ev('lock_released', $transfer->traceFields + ['where' => $where]);
        }
    }

    private function streamOwnerKey($subscriber): string
    {
        if (! $subscriber || empty($subscriber->id)) {
            return 'anon';
        }

        // Reseller logins use an unsaved stand-in subscriber whose id is the reseller id: keep them apart.
        return ($subscriber->exists ? 's_' : 'r_').$subscriber->id;
    }

    /**
     * Client fingerprint = hash(client IP + User-Agent). NOT a device identifier: two identical players
     * behind one NAT look the same, and a player that changes its User-Agent or IP looks new.
     */
    private function clientFingerprint(?Request $request): string
    {
        $ip = $request ? (string) $request->ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $ua = $request ? (string) $request->userAgent() : (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');

        return substr(hash('sha256', $ip."\n".$ua), 0, 32);
    }

    /**
     * Headers built from trusted metadata (early 200/206, or a local HEAD / 416 answer), flushed at once.
     */
    private function emitPlannedHeaders(array $plan, string $contentType): void
    {
        http_response_code($plan['status']);
        if ($plan['status'] === 416) {
            header('Content-Range: bytes */'.$plan['size'], true);
            header('Content-Length: 0', true);
            header('Content-Type: text/plain; charset=utf-8', true);
        } else {
            header('Content-Type: '.$contentType, true);
            header('Content-Length: '.$plan['length'], true);
            if ($plan['status'] === 206) {
                header("Content-Range: bytes {$plan['first']}-{$plan['last']}/{$plan['size']}", true);
            }
        }
        header('Accept-Ranges: bytes', true);
        $this->sendCommonStreamHeaders();
        flush();
    }

    private function sendGateRefusal(int $status, string $message, bool $isHeadRequest): void
    {
        if (! headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8', true);
            header('Cache-Control: no-store', true);
            header('Access-Control-Allow-Origin: *', true);
            if ($status === 503) {
                header('Retry-After: 5', true);
            }
        }
        if (! $isHeadRequest) {
            echo $message."\n";
        }
        flush();
    }

    /**
     * One upstream transfer. Never exits; returns what happened.
     *
     * With $transfer->early set, the response headers were already sent: the provider is asked for exactly
     * the promised absolute range, its answer must match it, and exactly Content-Length bytes are relayed.
     *
     * @return array{headers_sent: bool, http_code: int, curl_errno: int, stopped: ?string, bytes: int}
     */
    private function relayUpstream(string $targetUrl, string $defaultContentType, ?string $rangeHeader, bool $isHeadRequest, ?string $contextType, ?array $slot, ?StreamTransfer $transfer = null): array
    {
        $headers = [
            'User-Agent: VLC/3.0.18 LibVLC/3.0.18',
            'Accept: */*',
            'Connection: close',
        ];

        $early = $transfer?->early;

        // Only send Range to upstream if the client specifically asked for a Range.
        // A plain HEAD on a movie is probed with a 2-byte GET (many Xtream providers mishandle HEAD);
        // emitStreamHeaders() converts the answer back into full-file headers.
        if ($early) {
            $headers[] = 'Range: '.RangeResolver::upstreamRange($early);
        } elseif ($rangeHeader) {
            $headers[] = 'Range: '.$rangeHeader;
        } elseif ($isHeadRequest && $contextType === 'movie') {
            $headers[] = 'Range: bytes=0-1';
        }

        $ch = curl_init($targetUrl);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 0);
        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1);
        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, self::STREAM_STALL_SECONDS);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_AUTOREFERER, true);
        // Every hop (redirects included) closes before the next connection opens; never reuse a connection.
        curl_setopt($ch, CURLOPT_FORBID_REUSE, true);
        curl_setopt($ch, CURLOPT_FRESH_CONNECT, true);
        if ($transfer) {
            $transfer->attachHandle($ch);
            if ($transfer->fault === 'leak_handle_reference') {
                // TEST ONLY (XTREAM_GATE_FAULTS=1 + X-Gate-Fault): an extra reference outlives relayUpstream, so the
                // handle is still alive when the gate is released -> exercises the deferred-release path.
                self::$testLeakedHandles[] = $ch;
            }
        }

        $cfg = (array) config('services.xtream.gate', []);
        $nodataSeconds = (int) ($cfg['nodata_seconds'] ?? 30);
        $supersedeEvery = max(0.05, ((int) ($cfg['supersede_check_ms'] ?? 250)) / 1000);
        $trace = $transfer ? $transfer->traceFields : [];

        $headersSent = false;
        $finalHttpCode = 0;
        $collectedHeaders = [];
        $upInfo = [];
        $isRedirecting = false;
        $stopped = null;
        $bytes = 0;
        $verified = false;
        $lastCheck = microtime(true);
        $lastHeartbeat = time();
        $lastDataAt = microtime(true);
        $lastSupersedeCheck = 0.0;

        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $headerLine) use (&$finalHttpCode, &$collectedHeaders, &$upInfo, &$isRedirecting, &$stopped, $transfer) {
            try {
                $len = strlen($headerLine);
                $trimmed = trim($headerLine);
                if (empty($trimmed)) {
                    return $len;
                }

                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $trimmed, $m)) {
                    $code = (int) $m[1];
                    if (in_array($code, [301, 302, 303, 307, 308])) {
                        $isRedirecting = true;
                        $collectedHeaders = [];
                    } else {
                        $isRedirecting = false;
                        $finalHttpCode = $code;
                        $collectedHeaders = [];
                    }
                    $upInfo = [];

                    return $len;
                }

                if (! $isRedirecting) {
                    $colonPos = strpos($trimmed, ':');
                    if ($colonPos !== false) {
                        $name = strtolower(trim(substr($trimmed, 0, $colonPos)));
                        $value = trim(substr($trimmed, $colonPos + 1));

                        if ($name === 'accept-ranges') {
                            $collectedHeaders['accept-ranges'] = 'Accept-Ranges: bytes';
                        } elseif (in_array($name, ['content-type', 'content-length', 'content-range', 'content-disposition'])) {
                            $collectedHeaders[$name] = "{$name}: {$value}";
                        }
                        if (in_array($name, ['content-type', 'content-length', 'content-range', 'content-encoding'], true)) {
                            $upInfo[$name] = $value;
                        }
                    }
                }

                return $len;
            } catch (\Throwable $e) {
                $stopped ??= 'callback_exception';
                if ($transfer) {
                    $transfer->callbackError = get_class($e);
                }

                return 0;
            }
        });

        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$headersSent, &$finalHttpCode, &$collectedHeaders, &$upInfo, &$stopped, &$bytes, &$verified, &$lastCheck, &$lastHeartbeat, &$lastDataAt, &$lastSupersedeCheck, $supersedeEvery, $defaultContentType, $isHeadRequest, $rangeHeader, $contextType, $slot, $transfer, $early, $trace) {
            try {
                // Viewer disconnected: stop cURL so the upstream connection is closed right away.
                if (connection_aborted() || connection_status() !== CONNECTION_NORMAL) {
                    $stopped = 'client_aborted';

                    return 0;
                }

                // A newer request of the same player is waiting for this slot.
                if ($transfer && (microtime(true) - $lastSupersedeCheck) >= $supersedeEvery) {
                    $lastSupersedeCheck = microtime(true);
                    if ($transfer->isSuperseded()) {
                        $stopped = 'superseded';

                        return 0;
                    }
                }

                if ($slot) {
                    $now = microtime(true);
                    if ($contextType === 'live' && ($now - $lastCheck) >= 0.8) {
                        $lastCheck = $now;
                        // Cut only when this stream was evicted because the subscriber exceeded max_connections.
                        if (! $this->isStreamSlotActive($slot)) {
                            $stopped = 'yielded';

                            return 0;
                        }
                    }
                    if ((time() - $lastHeartbeat) >= self::STREAM_SLOT_HEARTBEAT_SECONDS) {
                        $lastHeartbeat = time();
                        $this->touchStreamSlot($slot);
                    }
                }

                if ($early) {
                    // Headers were already sent from metadata: the provider must deliver exactly that range.
                    if (! $verified) {
                        if (! RangeResolver::upstreamMatches($early, $finalHttpCode, $upInfo['content-range'] ?? null, $upInfo['content-length'] ?? null)) {
                            $stopped = ($bytes === 0 && in_array($finalHttpCode, self::STREAM_RETRYABLE_STATUSES, true))
                                ? 'early_upstream_retryable' : 'upstream_mismatch';
                            GateTrace::ev('upstream_answer_rejected', $trace + ['status' => $finalHttpCode]);

                            return 0;
                        }
                        $verified = true;
                        $transfer->earlyVerified = true;
                        if (($upInfo['content-type'] ?? null) !== $early['type'] && $transfer->metaCache && $transfer->metaKey) {
                            $transfer->metaCache->invalidate($transfer->metaKey); // bytes are right; stop trusting the type
                        }
                    }
                    $remaining = $early['length'] - $bytes;
                    $out = strlen($chunk) > $remaining ? substr($chunk, 0, max(0, $remaining)) : $chunk;
                    if ($out !== '') {
                        if ($bytes === 0) {
                            GateTrace::ev('first_body_byte', $trace);
                            if ($transfer) {
                                $transfer->firstByteAt ??= microtime(true);
                            }
                        }
                        echo $out;
                        flush();
                        $bytes += strlen($out);
                    }
                    $lastDataAt = microtime(true);
                    $this->injectWriteFault($transfer, $bytes);
                    if (connection_aborted()) {
                        $stopped = 'client_aborted';

                        return 0;
                    }
                    if (strlen($out) < strlen($chunk)) {
                        $stopped = 'budget_complete'; // never relay more than the promised Content-Length

                        return 0;
                    }

                    return strlen($chunk);
                }

                // Upstream error body: discard it (never forward provider HTML/JSON into a video player).
                if ($finalHttpCode >= 400) {
                    return strlen($chunk);
                }

                if (! $headersSent) {
                    if ($transfer && $transfer->learnMetadata && in_array($finalHttpCode, [200, 206], true)) {
                        $learned = $transfer->metaCache->learn($transfer->metaKey, $finalHttpCode, $upInfo);
                        GateTrace::ev('metadata_'.$learned, $trace);
                    }
                    $this->emitStreamHeaders($finalHttpCode, $collectedHeaders, $rangeHeader, $isHeadRequest, $contextType, $defaultContentType);
                    $headersSent = true;
                    GateTrace::ev('headers_sent', $trace + ['status' => http_response_code(), 'source' => 'upstream']);

                    // HEAD: headers are all the player wants; stop before any body is relayed.
                    if ($isHeadRequest) {
                        $stopped = 'head_done';

                        return 0;
                    }
                }

                if ($bytes === 0) {
                    GateTrace::ev('first_body_byte', $trace);
                    if ($transfer) {
                        $transfer->firstByteAt ??= microtime(true);
                    }
                }
                echo $chunk;
                flush();
                $bytes += strlen($chunk);
                $lastDataAt = microtime(true);
                $this->injectWriteFault($transfer, $bytes);

                if (connection_aborted()) {
                    $stopped = 'client_aborted';

                    return 0;
                }

                return strlen($chunk);
            } catch (\Throwable $e) {
                // Nothing may escape a cURL callback: an escaping exception could keep the handle alive.
                $stopped = 'callback_exception';
                if ($transfer) {
                    $transfer->callbackError = get_class($e);
                }

                return 0;
            }
        });

        // Runs even when no data flows: stops a superseded or silent transfer.
        curl_setopt($ch, CURLOPT_NOPROGRESS, false);
        curl_setopt($ch, CURLOPT_XFERINFOFUNCTION, function ($ch, $dlTotal, $dlNow, $ulTotal, $ulNow) use (&$stopped, &$lastDataAt, &$lastSupersedeCheck, $supersedeEvery, $nodataSeconds, $transfer) {
            try {
                $now = microtime(true);
                if ($transfer && ($now - $lastSupersedeCheck) >= $supersedeEvery) {
                    $lastSupersedeCheck = $now;
                    if ($transfer->isSuperseded()) {
                        $stopped ??= 'superseded';

                        return 1;
                    }
                }
                if ($nodataSeconds > 0 && ($now - $lastDataAt) >= $nodataSeconds) {
                    $stopped ??= 'stalled';

                    return 1;
                }

                return 0;
            } catch (\Throwable $e) {
                $stopped ??= 'callback_exception';

                return 1;
            }
        });

        GateTrace::ev('upstream_connect_start', $trace);
        $effectiveUrl = '';
        try {
            curl_exec($ch);
            $curlErrno = curl_errno($ch);
            $effectiveUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        } finally {
            curl_close($ch);
            unset($ch);
        }
        GateTrace::ev('upstream_handle_destroyed', $trace + [
            'handle_alive' => $transfer ? $transfer->handleAlive() : null,
            'stopped' => $stopped,
            'http_code' => $finalHttpCode,
            'curl_errno' => $curlErrno,
            'bytes' => $bytes,
        ]);
        if ($stopped === 'client_aborted') {
            GateTrace::ev('client_disconnect_detected', $trace);
        }

        if ($early) {
            if (! $verified && $stopped === null) {
                $stopped = in_array($finalHttpCode, self::STREAM_RETRYABLE_STATUSES, true) ? 'early_upstream_retryable' : 'upstream_mismatch';
            }
            $headersSent = true;
        } elseif (! $headersSent && $stopped === null && $curlErrno === 0 && $finalHttpCode >= 200 && $finalHttpCode < 400) {
            // Upstream answered successfully but with no body (e.g. empty file or HEAD-style reply).
            if ($transfer && $transfer->learnMetadata && in_array($finalHttpCode, [200, 206], true)) {
                $transfer->metaCache->learn($transfer->metaKey, $finalHttpCode, $upInfo);
            }
            $this->emitStreamHeaders($finalHttpCode, $collectedHeaders, $rangeHeader, $isHeadRequest, $contextType, $defaultContentType);
            $headersSent = true;
        }
        GateTrace::ev('relay_result', $trace + ['stopped' => $stopped, 'http_code' => $finalHttpCode, 'bytes' => $bytes]);

        return [
            'headers_sent' => $headersSent,
            'http_code' => $finalHttpCode,
            'curl_errno' => $curlErrno,
            'stopped' => $stopped,
            'bytes' => $bytes,
            // scheme://host[:port] the provider finally answered from (after redirects); never the path,
            // which carries credentials. Used as the HLS segment origin of live playlists.
            'effective_origin' => $this->urlOrigin($effectiveUrl),
        ];
    }

    private function urlOrigin(string $url): ?string
    {
        $p = parse_url($url);
        if (empty($p['scheme']) || empty($p['host']) || ! in_array(strtolower($p['scheme']), ['http', 'https'], true)) {
            return null;
        }

        return strtolower($p['scheme']).'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
    }

    /**
     * Test-only faults (see GateTrace::fault), after the first 256 KiB of body.
     */
    /** TEST ONLY: see the leak_handle_reference fault. Always empty unless test faults are enabled. */
    private static array $testLeakedHandles = [];

    private function injectWriteFault(?StreamTransfer $transfer, int $bytes): void
    {
        if (! $transfer || $transfer->fault === null || $bytes < 262144) {
            return;
        }
        if ($transfer->fault === 'exception_in_write') {
            throw new \RuntimeException('injected test fault');
        }
        if ($transfer->fault === 'fatal_in_write') {
            $transfer->fault = null;
            @ini_set('memory_limit', '64M');
            $waste = str_repeat('x', 512 * 1024 * 1024); // E_ERROR: allowed memory size exhausted (uncatchable)
            echo strlen($waste);
        }
    }

    /**
     * Send the success status + headers for a relayed stream.
     */
    private function emitStreamHeaders(int $finalHttpCode, array $collectedHeaders, ?string $rangeHeader, bool $isHeadRequest, ?string $contextType, string $defaultContentType): void
    {
        if ($isHeadRequest && ! $rangeHeader && $contextType === 'movie') {
            // We probed upstream with "Range: bytes=0-1". Report the whole file, not the 2-byte probe.
            $total = null;
            if (! empty($collectedHeaders['content-range']) && preg_match('#/\s*(\d+)\s*$#', $collectedHeaders['content-range'], $m)) {
                $total = $m[1];
            }
            if ($total !== null) {
                $collectedHeaders['content-length'] = "content-length: {$total}";
            } elseif ($finalHttpCode !== 200) {
                unset($collectedHeaders['content-length']); // size unknown; better none than a wrong one
            }
            unset($collectedHeaders['content-range']);
            $sendCode = 200;
        } elseif ($rangeHeader && ! empty($collectedHeaders['content-range'])) {
            $sendCode = 206;
        } else {
            $sendCode = ($finalHttpCode === 206 || $finalHttpCode === 0) ? 200 : $finalHttpCode;
        }

        http_response_code($sendCode);

        foreach ($collectedHeaders as $name => $hdr) {
            if ($name === 'accept-ranges') {
                continue;
            }
            if ($sendCode !== 206 && $name === 'content-range') {
                continue;
            }
            if ($contextType === 'live' && in_array($name, ['content-length', 'content-range'])) {
                continue;
            }
            header($hdr, true);
        }

        if ($contextType === 'movie') {
            header('Accept-Ranges: bytes', true);
        }

        if (empty($collectedHeaders['content-type'])) {
            header("Content-Type: {$defaultContentType}", true);
        }

        $this->sendCommonStreamHeaders();
    }

    private function sendCommonStreamHeaders(): void
    {
        header('Access-Control-Allow-Origin: *', true);
        header('Access-Control-Allow-Headers: Range, Origin, Content-Type, Accept', true);
        header('Cache-Control: no-cache, no-store, must-revalidate', true);
        header('Pragma: no-cache', true);
        header('Expires: 0', true);
        header('X-Accel-Buffering: no', true);
        header('X-LiteSpeed-Buffer: no', true);
        header('X-LiteSpeed-Abort-On-Done: 1', true);
    }

    /**
     * Tell the player why the stream failed, with a real HTTP status. Returns the status sent.
     */
    private function sendStreamError(array $result, bool $isHeadRequest): int
    {
        $code = $result['http_code'];

        if ($result['stopped'] === 'yielded') {
            [$status, $message] = [409, 'Stream replaced by a newer stream on this line (connection limit reached).'];
        } elseif ($result['stopped'] === 'superseded') {
            [$status, $message] = [409, 'Stream replaced by a newer request from this player.'];
        } elseif (in_array($result['stopped'], ['stalled', 'callback_exception'], true)) {
            [$status, $message] = [502, 'Stream provider error.'];
        } elseif ($code === 0 || $result['curl_errno'] !== 0 && $code < 400) {
            [$status, $message] = ($result['curl_errno'] === CURLE_OPERATION_TIMEDOUT)
                ? [504, 'Stream provider timed out.']
                : [502, 'Stream provider unreachable.'];
        } elseif ($code === 404 || $code === 410) {
            [$status, $message] = [404, 'Stream not found at provider.'];
        } elseif ($code === 416) {
            [$status, $message] = [416, 'Requested range not satisfiable.'];
        } elseif (in_array($code, self::STREAM_RETRYABLE_STATUSES, true)) {
            [$status, $message] = [503, 'Stream provider refused the connection (line busy or connection limit reached).'];
        } else {
            [$status, $message] = [502, 'Stream provider error.'];
        }

        if (! headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8', true);
            header('Cache-Control: no-store', true);
            header('Access-Control-Allow-Origin: *', true);
            header('X-Stream-Upstream-Status: '.($code ?: 'none'), true);
            if ($status === 503) {
                header('Retry-After: 5', true);
            }
        }
        if (! $isHeadRequest) {
            echo $message."\n";
        }

        return $status;
    }

    /**
     * Log failures only. No URLs, hosts or credentials are written.
     */
    private function logStreamOutcome(array $result, array $context): void
    {
        $context['upstream_status'] = $result['http_code'];
        $context['curl_errno'] = $result['curl_errno'];
        $context['curl_error'] = $result['curl_errno'] ? curl_strerror($result['curl_errno']) : null;
        $context['stopped'] = $result['stopped'];
        $context['bytes'] = $result['bytes'];

        try {
            if ($context['client_status'] !== null) {
                Log::warning('stream.upstream_failure', $context);
            } elseif ($context['fallback_ext'] !== null) {
                Log::info('stream.extension_fallback', $context);
            } elseif ($result['stopped'] === null && $result['curl_errno'] !== 0) {
                Log::warning('stream.upstream_interrupted', $context);
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * "{host}/movie/{user}/{pass}/{streamId}" when $targetUrl is a provider movie URL, else null.
     */
    private function providerMovieUrlBase(string $targetUrl, string $streamId, array $config): ?string
    {
        $base = "{$config['host']}/movie/{$config['username']}/{$config['password']}/{$streamId}";

        return str_starts_with($targetUrl, $base.'.') ? $base : null;
    }

    /**
     * Alternative containers to try for a movie: the extension the player requested, then the mp4/mkv twin.
     */
    private function vodFallbackExtensions(?string $currentExt, ?Request $request): array
    {
        $candidates = [];
        $requested = $request ? $this->normalizeExtension($request->route('ext')) : null;
        if ($requested && $requested !== $currentExt) {
            $candidates[] = $requested;
        }
        $twin = $currentExt === 'mp4' ? 'mkv' : ($currentExt === 'mkv' ? 'mp4' : null);
        if ($twin && ! in_array($twin, $candidates, true)) {
            $candidates[] = $twin;
        }

        return array_slice($candidates, 0, 2);
    }

    /**
     * Subscriber connection limit, same rule as advertised to apps in player_api (user_info.max_connections).
     */
    private function subscriberConnectionLimit($subscriber): int
    {
        return max(1, min(6, (int) ($subscriber->max_connections ?: 1)));
    }

    /**
     * Register a running stream for this subscriber. If that takes the subscriber over their own
     * max_connections, the oldest LIVE streams are evicted (they stop within ~1 s). Movies are never cut.
     */
    private function registerStreamSlot($subscriber, ?string $contextType): ?array
    {
        if (! $subscriber || empty($subscriber->id) || ! in_array($contextType, ['live', 'movie'], true)) {
            return null;
        }

        // Reseller logins use an unsaved stand-in subscriber whose id is the reseller id: keep them apart.
        $key = 'stream_slots_'.($subscriber->exists ? 's' : 'r').'_'.$subscriber->id;
        $token = bin2hex(random_bytes(8));
        $limit = $this->subscriberConnectionLimit($subscriber);

        $this->mutateStreamSlots($key, function (array $slots) use ($token, $contextType, $limit) {
            $slots[$token] = ['type' => $contextType, 'started' => microtime(true), 'seen' => time()];

            while (count($slots) > $limit) {
                $oldestLive = null;
                foreach ($slots as $t => $s) {
                    if ($t !== $token && ($s['type'] ?? null) === 'live'
                        && ($oldestLive === null || $s['started'] < $slots[$oldestLive]['started'])) {
                        $oldestLive = $t;
                    }
                }
                if ($oldestLive === null) {
                    break;
                }
                unset($slots[$oldestLive]);
            }

            return $slots;
        });

        return ['key' => $key, 'token' => $token, 'type' => $contextType];
    }

    private function isStreamSlotActive(array $slot): bool
    {
        try {
            $slots = Cache::get($slot['key']);
        } catch (\Throwable $e) {
            return true;
        }

        // No registry at all (cache cleared / unavailable): never cut a stream on missing data.
        return ! is_array($slots) || isset($slots[$slot['token']]);
    }

    private function touchStreamSlot(array $slot): void
    {
        $this->mutateStreamSlots($slot['key'], function (array $slots) use ($slot) {
            if (isset($slots[$slot['token']])) {
                $slots[$slot['token']]['seen'] = time();
            } elseif ($slot['type'] === 'movie') {
                // A movie paused for a long time may have been pruned as stale; it is still running.
                $slots[$slot['token']] = ['type' => 'movie', 'started' => microtime(true), 'seen' => time()];
            }

            return $slots;
        });
    }

    private function releaseStreamSlot(?array $slot): void
    {
        if (! $slot) {
            return;
        }

        $this->mutateStreamSlots($slot['key'], function (array $slots) use ($slot) {
            unset($slots[$slot['token']]);

            return $slots;
        });
    }

    private function mutateStreamSlots(string $key, callable $mutator): void
    {
        $apply = function () use ($key, $mutator) {
            $slots = Cache::get($key);
            $slots = is_array($slots) ? $slots : [];
            $now = time();
            $slots = array_filter($slots, fn ($s) => is_array($s) && ($now - ($s['seen'] ?? 0)) <= self::STREAM_SLOT_STALE_SECONDS);
            $slots = $mutator($slots);
            if ($slots) {
                Cache::put($key, $slots, 21600);
            } else {
                Cache::forget($key);
            }
        };

        try {
            Cache::lock('lock_'.$key, 5)->block(3, $apply);
        } catch (\Throwable $e) {
            try {
                $apply();
            } catch (\Throwable $e) {
            }
        }
    }

    /**
     * Proxy HLS chunks (/hls/{any})
     */
    public function proxyHls(Request $request, $any = '')
    {
        $path = $request->path();
        $path = preg_replace('#^public/#', '', $path);

        // Only a plain relative segment path: no traversal, no scheme, no host switching (never an open proxy).
        if (! preg_match('#^hls/[A-Za-z0-9._~\-/=%+]+$#', $path) || str_contains($path, '..') || str_contains($path, '//')) {
            return response("Invalid HLS path\n", 400);
        }

        // Segments carry no credentials, so they are served only to a client that opened an authenticated
        // live stream recently (grant keyed by IP + User-Agent), and the account is re-checked every time.
        $grant = $this->hlsGrant($request);
        $subscriber = $grant ? $this->subscriberFromHlsGrant($grant) : null;
        if (! $subscriber) {
            return response("HLS access requires an authenticated live stream.\n", 403);
        }

        $origin = (string) ($grant['origin'] ?? '');
        if ($origin === '') {
            $origin = rtrim((string) config('services.xtream.hls_host', ''), '/');
            if ($origin !== '' && ! preg_match('#^https?://#i', $origin)) {
                $origin = 'http://'.$origin;
            }
        }
        if ($origin === '') {
            return response('HLS source is not configured.', 503);
        }
        $this->putHlsGrant($request, $grant); // sliding window while the segments keep coming

        // Segments count against the connection limit of the account that served the playlist.
        $endpoint = $this->hlsEndpoint($grant);
        if (! $endpoint && ! empty($grant['line'])) {
            return response('HLS source is no longer available.', 503); // the playlist's line was disabled
        }
        $target = $endpoint ? [['url' => "{$origin}/{$path}", 'endpoint' => $endpoint]] : "{$origin}/{$path}";

        return $this->proxyStream($target, 'video/mp2t', $request, null, 'live', $subscriber, 1, 'hls');
    }

    private function hlsEndpoint(array $grant): ?ProviderEndpoint
    {
        $gate = (string) ($grant['gate'] ?? '');
        if ($gate === 'account') {
            return $this->providers()->usingLines() ? null : $this->providers()->legacy();
        }
        if (! empty($grant['line'])) {
            $endpoint = $this->providers()->line((int) $grant['line']);

            return ($endpoint && $endpoint->enabled) ? $endpoint : null;
        }

        return null;
    }

    private const HLS_GRANT_SECONDS = 900;

    private function hlsGrantKey(Request $request): string
    {
        return 'hls_grant_'.$this->clientFingerprint($request);
    }

    private function hlsGrant(Request $request): ?array
    {
        try {
            $grant = Cache::get($this->hlsGrantKey($request));
        } catch (\Throwable $e) {
            return null;
        }

        return is_array($grant) && isset($grant['owner']) ? $grant : null;
    }

    private function putHlsGrant(Request $request, array $grant): void
    {
        try {
            Cache::put($this->hlsGrantKey($request), $grant, self::HLS_GRANT_SECONDS);
        } catch (\Throwable $e) {
        }
    }

    /** Record that this client opened an authenticated live stream (origin: provider base, server-side only). */
    private function grantHls(Request $request, $subscriber, ?string $origin = null, ?int $lineId = null, ?string $gateKey = null): void
    {
        $owner = $this->streamOwnerKey($subscriber);
        if ($owner === 'anon') {
            return;
        }
        $this->putHlsGrant($request, ['owner' => $owner, 'id' => (int) $subscriber->id, 'origin' => $origin, 'line' => $lineId, 'gate' => $gateKey]);
    }

    /** The grant's account, still active and not expired, or null. */
    private function subscriberFromHlsGrant(array $grant)
    {
        $id = (int) ($grant['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        if (str_starts_with((string) $grant['owner'], 's_')) {
            $sub = Subscriber::find($id);
            if (! $sub || ($sub->status && in_array(strtolower($sub->status), ['paused', 'disabled', 'suspended', 'expired'], true))
                || ($sub->expires_at && strtotime($sub->expires_at) < time())) {
                return null;
            }

            return $sub;
        }
        $reseller = Reseller::find($id);
        if (! $reseller || in_array(strtolower((string) $reseller->status), ['suspended', 'disabled', 'inactive'], true)) {
            return null;
        }
        $dummy = new Subscriber;
        $dummy->id = $reseller->id;
        $dummy->name = $reseller->name;
        $dummy->status = 'active';

        return $dummy;
    }

    /**
     * Live TV Stream Route (/live/{username}/{password}/{stream_id}.{ext})
     */
    public function streamLive(Request $request, $username, $password, $stream_id, $ext = 'ts')
    {
        $subscriber = $this->authenticateSubscriber($username, $password);

        if (! $subscriber) {
            return response("Unauthorized stream access\n", 403);
        }

        $item = $this->localItemForPublicId($stream_id); // provider IDs never resolve to local items
        $itemUrl = $item ? (! empty($item->stream_url) ? $item->stream_url : $item->source) : null;
        if ($itemUrl && (str_starts_with($itemUrl, 'http://') || str_starts_with($itemUrl, 'https://'))) {
            $targetUrl = $itemUrl;
        } else {
            $cleanExt = ltrim($ext ?: 'ts', '.');
            $targetUrl = $this->providerCandidates('live', (string) $stream_id,
                fn (ProviderEndpoint $e, string $pid) => ['url' => $e->streamUrl('live', $pid, $cleanExt)]);
        }

        if ($request->query('redirect') === '1') {
            if (! config('services.xtream.allow_redirect')) {
                return $this->providerRedirectDisabled();
            }
            $redirectUrl = $this->firstTargetUrl($targetUrl);
            if ($redirectUrl === null) {
                return response("Stream not available from any provider.\n", 404);
            }

            return redirect()->away($redirectUrl, 302, ['Access-Control-Allow-Origin' => '*']);
        }

        $contentType = (strtolower($ext) === 'm3u8') ? 'application/x-mpegURL' : 'video/mp2t';
        $first = is_array($targetUrl) ? ($targetUrl[0]['endpoint'] ?? null) : null;
        // Until the playlist's real origin is known (learnt from the provider's final URL), segments go to the
        // serving account's own host.
        $this->grantHls($request, $subscriber, $first?->lineId !== null ? $first->host : null, $first?->lineId, $first?->gateKey);

        return $this->proxyStream($targetUrl, $contentType, $request, (string) $stream_id, 'live', $subscriber, 1, 'live');
    }

    /**
     * VOD Movie Stream Route (/movie/{username}/{password}/{stream_id}.{ext})
     */
    public function streamMovie(Request $request, $username, $password, $stream_id, $ext = 'mp4')
    {
        $subscriber = $this->authenticateSubscriber($username, $password);

        if (! $subscriber) {
            return response("Unauthorized stream access\n", 403);
        }

        $item = $this->localItemForPublicId($stream_id); // provider IDs never resolve to local items
        $itemUrl = $item ? (! empty($item->stream_url) ? $item->stream_url : $item->source) : null;
        if ($itemUrl && (str_starts_with($itemUrl, 'http://') || str_starts_with($itemUrl, 'https://'))) {
            $targetUrl = $itemUrl;
            $cleanExt = pathinfo(parse_url($itemUrl, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION) ?: $ext;
        } else {
            $targetUrl = $this->providerCandidates('movie', (string) $stream_id, function (ProviderEndpoint $e, string $pid, ?string $known) use ($ext) {
                $candExt = $this->movieExtFor($pid, (string) $ext, $e->config(), $known);

                return ['url' => $e->streamUrl('movie', $pid, $candExt), 'contentType' => $candExt === 'mkv' ? 'video/x-matroska' : 'video/mp4'];
            });
            $firstUrl = $this->firstTargetUrl($targetUrl);
            $cleanExt = $firstUrl !== null ? (pathinfo(parse_url($firstUrl, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION) ?: $ext) : $ext;
        }

        if ($request->query('redirect') === '1') {
            if (! config('services.xtream.allow_redirect')) {
                return $this->providerRedirectDisabled();
            }
            $redirectUrl = $this->firstTargetUrl($targetUrl);
            if ($redirectUrl === null) {
                return response("Stream not available from any provider.\n", 404);
            }

            return redirect()->away($redirectUrl, 302, [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Headers' => 'Range, Origin, Content-Type, Accept',
            ]);
        }

        $contentType = (strtolower($cleanExt) === 'mkv') ? 'video/x-matroska' : 'video/mp4';

        return $this->proxyStream($targetUrl, $contentType, $request, (string) $stream_id, 'movie', $subscriber, 1, 'movie');
    }

    /**
     * Series Episode Stream Route (/series/{username}/{password}/{stream_id}.{ext})
     */
    public function streamSeries(Request $request, $username, $password, $stream_id, $ext = 'mp4')
    {
        $subscriber = $this->authenticateSubscriber($username, $password);

        if (! $subscriber) {
            return response("Unauthorized stream access\n", 403);
        }

        $item = $this->localItemForPublicId($stream_id); // provider IDs never resolve to local items
        $itemUrl = $item ? (! empty($item->stream_url) ? $item->stream_url : $item->source) : null;
        if ($itemUrl && (str_starts_with($itemUrl, 'http://') || str_starts_with($itemUrl, 'https://'))) {
            $targetUrl = $itemUrl;
        } else {
            // Episode IDs belong to the primary line's catalogue: never sent to another line.
            $cleanExt = ltrim($ext ?: 'mp4', '.');
            $targetUrl = $this->providerCandidates('series', (string) $stream_id,
                fn (ProviderEndpoint $e, string $pid) => ['url' => $e->streamUrl('series', $pid, $cleanExt)]);
        }

        if ($request->query('redirect') === '1') {
            if (! config('services.xtream.allow_redirect')) {
                return $this->providerRedirectDisabled();
            }
            $redirectUrl = $this->firstTargetUrl($targetUrl);
            if ($redirectUrl === null) {
                return response("Stream not available from any provider.\n", 404);
            }

            return redirect()->away($redirectUrl, 302, [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Headers' => 'Range, Origin, Content-Type, Accept',
            ]);
        }

        $contentType = (strtolower($ext) === 'mkv') ? 'video/x-matroska' : 'video/mp4';

        return $this->proxyStream($targetUrl, $contentType, $request, (string) $stream_id, 'movie', $subscriber, 1, 'series');
    }

    /**
     * Timeshift / Catchup Stream Route (/timeshift/{username}/{password}/{duration}/{start}/{stream_id}.{ext})
     */
    public function streamTimeshift(Request $request, $username, $password, $duration, $start, $stream_id, $ext = 'ts')
    {
        $subscriber = $this->authenticateSubscriber($username, $password);

        if (! $subscriber) {
            return response("Unauthorized stream access\n", 403);
        }

        $cleanExt = ltrim($ext ?: 'ts', '.');
        $targetUrl = $this->providerCandidates('live', (string) $stream_id, function (ProviderEndpoint $e, string $pid) use ($duration, $start, $cleanExt) {
            $c = $e->config();

            return ['url' => "{$c['host']}/timeshift/{$c['username']}/{$c['password']}/{$duration}/{$start}/{$pid}.{$cleanExt}"];
        });

        if ($request->query('redirect') === '1') {
            if (! config('services.xtream.allow_redirect')) {
                return $this->providerRedirectDisabled();
            }
            $redirectUrl = $this->firstTargetUrl($targetUrl);
            if ($redirectUrl === null) {
                return response("Stream not available from any provider.\n", 404);
            }

            return redirect()->away($redirectUrl, 302, [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Headers' => 'Range, Origin, Content-Type, Accept',
            ]);
        }

        $contentType = (strtolower($cleanExt) === 'm3u8') ? 'application/x-mpegURL' : 'video/mp2t';

        return $this->proxyStream($targetUrl, $contentType, $request, (string) $stream_id, 'movie', $subscriber, 1, 'timeshift');
    }

    /**
     * Legacy Timeshift Entrypoint (/streaming/timeshift.php or /timeshift.php)
     */
    public function streamTimeshiftPhp(Request $request)
    {
        $username = $request->query('username', $request->input('username'));
        $password = $request->query('password', $request->input('password'));
        $stream_id = $request->query('stream', $request->input('stream'));
        $duration = $request->query('duration', $request->input('duration', 60));
        $start = $request->query('start', $request->input('start', ''));

        $subscriber = $this->authenticateSubscriber($username, $password);

        if (! $subscriber) {
            return response("Unauthorized stream access\n", 403);
        }

        $targetUrl = $this->providerCandidates('live', (string) $stream_id, function (ProviderEndpoint $e, string $pid) use ($duration, $start) {
            $c = $e->config();

            return ['url' => "{$c['host']}/streaming/timeshift.php?".http_build_query([
                'username' => $c['username'],
                'password' => $c['password'],
                'stream' => $pid,
                'duration' => $duration,
                'start' => $start,
            ])];
        });

        if ($request->query('redirect') === '1') {
            if (! config('services.xtream.allow_redirect')) {
                return $this->providerRedirectDisabled();
            }
            $redirectUrl = $this->firstTargetUrl($targetUrl);
            if ($redirectUrl === null) {
                return response("Stream not available from any provider.\n", 404);
            }

            return redirect()->away($redirectUrl, 302, [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Headers' => 'Range, Origin, Content-Type, Accept',
            ]);
        }

        return $this->proxyStream($targetUrl, 'video/mp2t', $request, $stream_id !== null ? (string) $stream_id : null, null, $subscriber, 1, 'timeshift');
    }

    /**
     * XMLTV EPG Generator (/xmltv.php)
     */
    public function xmltv(Request $request)
    {
        $app = app();
        if ($request && $app) {
            try {
                $app->instance('request', $request);
            } catch (\Throwable $e) {
            }
        }

        $username = $request->query('username', $request->input('username'));
        $password = $request->query('password', $request->input('password'));

        $subscriber = $this->authenticateSubscriber($username, $password);

        if (! $subscriber) {
            return response('<?xml version="1.0" encoding="UTF-8"?><tv></tv>', 200, [
                'Content-Type' => 'text/xml',
            ]);
        }

        $schedules = EpgSchedule::where('status', 'active')->get();

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml .= "<tv generator-info-name=\"XTREME CABLE EPG\">\n";

        $channels = ContentItem::where('status', 'active')->get();
        foreach ($channels as $chan) {
            $xml .= "  <channel id=\"{$chan->id}\">\n";
            $xml .= '    <display-name>'.htmlspecialchars($chan->name)."</display-name>\n";
            $xml .= "  </channel>\n";
        }

        if ($schedules->isEmpty()) {
            $now = time();
            $slot = 2 * 3600;
            $startSlot = floor($now / $slot) * $slot;
            foreach ($channels as $chan) {
                for ($i = 0; $i < 12; $i++) {
                    $slotStart = $startSlot + ($i * $slot);
                    $slotEnd = $slotStart + $slot;
                    $start = date('YmdHis O', $slotStart);
                    $stop = date('YmdHis O', $slotEnd);
                    $timeStr = date('g:i A', $slotStart).' - '.date('g:i A', $slotEnd);
                    $title = htmlspecialchars("{$chan->name} Live ({$timeStr})");
                    $xml .= "  <programme start=\"{$start}\" stop=\"{$stop}\" channel=\"{$chan->id}\">\n";
                    $xml .= "    <title lang=\"en\">{$title}</title>\n";
                    $xml .= "  </programme>\n";
                }
            }
        } else {
            foreach ($schedules as $prog) {
                $start = date('YmdHis O', strtotime($prog->starts_at));
                $stop = date('YmdHis O', strtotime($prog->ends_at));
                $xml .= "  <programme start=\"{$start}\" stop=\"{$stop}\" channel=\"{$prog->channel_name}\">\n";
                $xml .= '    <title lang="en">'.htmlspecialchars($prog->program_name)."</title>\n";
                $xml .= "  </programme>\n";
            }
        }

        $xml .= '</tv>';

        return response($xml, 200, [
            'Content-Type' => 'text/xml',
        ]);
    }
}
