<?php

namespace Tests\Feature;

use App\Http\Controllers\XtreamCodeController;
use App\Models\ActivityLog;
use App\Models\ContentItem;
use App\Models\Reseller;
use App\Models\Server;
use App\Models\StreamSource;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Stage 1 fixes from SERVER_INFRASTRUCTURE_AND_PROVIDER_ROUTING_AUDIT.md section 10A.
 * Made-up values only; no network access (closed local ports).
 */
class ProviderSecurityRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.xtream' => array_merge((array) config('services.xtream'), [
            'host' => 'http://127.0.0.1:9', 'username' => 'provuser', 'password' => 'provpass1',
            'default_host' => null, 'default_username' => null, 'default_password' => null,
            'hls_host' => 'http://127.0.0.1:9', 'allow_redirect' => false,
        ])]);
        CapturingXtreamController::$captured = [];
        $this->app->bind(XtreamCodeController::class, CapturingXtreamController::class);
    }

    private function subscriber(array $attrs = []): Subscriber
    {
        return Subscriber::create(array_merge([
            'name' => 'Sec Sub', 'username' => 'secsub', 'password' => Hash::make('secpass'),
            'status' => 'active', 'expires_at' => now()->addMonth(),
        ], $attrs));
    }

    // ---- A. HLS ---------------------------------------------------------------------------------

    public function test_anonymous_hls_request_is_refused_and_never_reaches_the_stream_gate(): void
    {
        $this->get('/hls/abc/segment1.ts')->assertStatus(403);
        $this->assertSame([], CapturingXtreamController::$captured);
    }

    public function test_hls_path_traversal_and_odd_paths_are_rejected(): void
    {
        $this->get('/hls/..%2F..%2Fetc/passwd')->assertStatus(400);
        $this->get('/hls/a//b.ts')->assertStatus(400);
        $this->assertSame([], CapturingXtreamController::$captured);
    }

    public function test_hls_is_served_to_the_client_of_an_authenticated_live_stream_under_its_identity(): void
    {
        $sub = $this->subscriber();
        $this->get('/live/secsub/secpass/101.m3u8')->assertOk();
        $this->get('/hls/abc/segment1.ts')->assertOk();

        $hls = end(CapturingXtreamController::$captured);
        $this->assertSame('hls', $hls['routeKind']);
        $this->assertSame($sub->id, $hls['subscriber']->id, 'HLS runs as the subscriber, never as anon');
        $this->assertSame('http://127.0.0.1:9/hls/abc/segment1.ts', $hls['target']);
    }

    public function test_hls_grant_is_withdrawn_when_the_account_is_suspended(): void
    {
        $sub = $this->subscriber();
        $this->get('/live/secsub/secpass/101.m3u8')->assertOk();
        $sub->update(['status' => 'suspended']);

        $this->get('/hls/abc/segment1.ts')->assertStatus(403);
    }

    public function test_hls_grant_does_not_carry_over_to_another_client(): void
    {
        $this->subscriber();
        $this->withHeader('User-Agent', 'PlayerA')->get('/live/secsub/secpass/101.m3u8')->assertOk();

        $this->withHeader('User-Agent', 'SomeoneElse')->get('/hls/abc/segment1.ts')->assertStatus(403);
    }

    // ---- C. Reseller exposure -------------------------------------------------------------------

    public function test_reseller_bootstrap_contains_no_infrastructure_or_upstream_urls(): void
    {
        Server::create(['name' => 'Origin', 'host' => 'origin.test', 'capacity' => 100, 'status' => 'operational']);
        StreamSource::create(['name' => 'Feed', 'url' => 'http://feed.test/get.php?username=srcuser&password=srcpass', 'status' => 'active']);
        ContentItem::create(['name' => 'Item', 'content_type' => 'movie', 'stream_url' => 'http://feed.test/movie/srcuser/srcpass/1.mp4', 'source' => 'http://feed.test/x', 'status' => 'active']);
        ActivityLog::create(['event_type' => 'server.created', 'message' => 'Server Origin was added.', 'entity_type' => 'server', 'entity_id' => 1]);
        $reseller = Reseller::create(['name' => 'R1', 'email' => 'r1@example.test', 'capacity' => 10, 'credits' => 5, 'status' => 'active']);

        $res = $this->withSession(['reseller_id' => $reseller->id])->getJson('/api/bootstrap')->assertOk();

        $this->assertSame([], $res->json('servers'));
        $this->assertSame([], $res->json('sources'));
        foreach ($res->json('content') as $item) {
            $this->assertArrayNotHasKey('stream_url', $item);
            $this->assertArrayNotHasKey('streamUrl', $item);
            $this->assertArrayNotHasKey('source', $item);
        }
        $this->assertStringNotContainsString('srcpass', $res->getContent());
        $this->assertStringNotContainsString('server.created', $res->getContent());

        $activity = $this->withSession(['reseller_id' => $reseller->id])->getJson('/api/activity?scope=stream')->assertOk();
        $this->assertSame(0, $activity->json('total'));
    }

    public function test_master_sees_stream_source_urls_masked_and_credential_urls_are_refused(): void
    {
        $admin = User::factory()->create();
        StreamSource::create(['name' => 'Feed', 'url' => 'http://feed.test/get.php?username=srcuser&password=srcpass', 'status' => 'active']);

        $list = $this->actingAs($admin)->getJson('/api/sources')->assertOk();
        $this->assertStringNotContainsString('srcpass', $list->getContent());
        $this->assertStringNotContainsString('srcuser', $list->getContent());

        $this->actingAs($admin)->postJson('/api/sources', ['name' => 'X', 'url' => 'http://p.test/get.php?username=a&password=b'])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/sources', ['name' => 'X', 'url' => 'http://a:b@p.test/feed'])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/sources', ['name' => 'X', 'url' => 'http://p.test/live/a/b/1.ts'])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/sources', ['name' => 'Clean', 'url' => 'https://cdn.example.test/feed'])->assertStatus(201);
    }

    public function test_stream_sources_are_master_only(): void
    {
        $reseller = Reseller::create(['name' => 'R2', 'email' => 'r2@example.test', 'capacity' => 10, 'credits' => 5, 'status' => 'active']);
        $this->withSession(['reseller_id' => $reseller->id])->getJson('/api/sources')->assertStatus(403);
        $this->withSession(['reseller_id' => $reseller->id])->getJson('/api/servers')->assertStatus(403);
    }

    // ---- D. Provider-scoped catalogue caches ----------------------------------------------------

    public function test_catalogue_cache_of_provider_a_is_never_served_for_provider_b(): void
    {
        $fetch = new ReflectionMethod(XtreamCodeController::class, 'fetchUpstream');
        $fetch->setAccessible(true);
        $controller = new XtreamCodeController;

        $a = ['host' => 'http://127.0.0.1:9', 'username' => 'alpha', 'password' => 'x'];
        $b = ['host' => 'http://127.0.0.1:9', 'username' => 'bravo', 'password' => 'y'];
        $keyA = 'xtream_'.XtreamCodeController::providerCacheScope($a).'_get_live_categories_'.md5(serialize([]));
        Cache::put($keyA, [['category_id' => '1', 'category_name' => 'A only']], 600);

        $this->assertSame('A only', $fetch->invoke($controller, 'get_live_categories', [], 600, $a)[0]['category_name']);
        $this->assertNull($fetch->invoke($controller, 'get_live_categories', [], 600, $b), 'provider B must not see A\'s cache');
        $this->assertNotSame(XtreamCodeController::providerCacheScope($a), XtreamCodeController::providerCacheScope($b));
    }

    // ---- E. Content ID collision ----------------------------------------------------------------

    public function test_provider_movie_id_never_plays_a_local_item_with_the_same_number(): void
    {
        $this->subscriber();
        $item = ContentItem::create(['name' => 'Local promo', 'content_type' => 'movie', 'stream_url' => 'http://promo.test/promo.mp4', 'status' => 'active']);
        Cache::put('vod_ext_v2_'.XtreamCodeController::providerCacheScope(['host' => 'http://127.0.0.1:9', 'username' => 'provuser']).'_'.$item->id, 'mp4', 600);

        $this->get("/movie/secsub/secpass/{$item->id}.mp4")->assertOk();
        $call = end(CapturingXtreamController::$captured);
        $this->assertStringStartsWith('http://127.0.0.1:9/movie/', $call['target'], 'provider ID goes to the provider');
        $this->assertStringNotContainsString('promo.test', $call['target']);

        $public = XtreamCodeController::localPublicId($item->id);
        $this->get("/movie/secsub/secpass/{$public}.mp4")->assertOk();
        $this->assertSame('http://promo.test/promo.mp4', end(CapturingXtreamController::$captured)['target']);
    }

    public function test_local_items_are_listed_with_their_published_ids_and_without_upstream_urls(): void
    {
        $this->subscriber();
        $item = ContentItem::create(['name' => 'Local ch', 'content_type' => 'live_tv', 'stream_url' => 'http://feed.test/live/u/p/1.ts', 'status' => 'active']);

        // Provider unreachable (closed port): player_api falls back to local items.
        $streams = $this->getJson('/player_api.php?username=secsub&password=secpass&action=get_live_streams')->assertOk()->json();
        $this->assertSame(XtreamCodeController::localPublicId($item->id), $streams[0]['stream_id']);
        $this->assertSame('', $streams[0]['direct_source']);
    }
}

/** Records where a playback request would be sent instead of streaming (proxyStream ends the process). */
class CapturingXtreamController extends XtreamCodeController
{
    public static array $captured = [];

    protected function proxyStream($targetUrl, string $defaultContentType = 'video/mp2t', $request = null, ?string $streamId = null, ?string $contextType = null, $subscriber = null, int $attempt = 1, ?string $routeKind = null)
    {
        self::$captured[] = ['target' => $targetUrl, 'streamId' => $streamId, 'contextType' => $contextType, 'subscriber' => $subscriber, 'routeKind' => $routeKind];

        return response('captured', 200);
    }
}
