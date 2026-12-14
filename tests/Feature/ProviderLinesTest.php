<?php

namespace Tests\Feature;

use App\Http\Controllers\XtreamCodeController;
use App\Models\ActivityLog;
use App\Models\CatalogItem;
use App\Models\ProviderLine;
use App\Models\Reseller;
use App\Models\StreamSource;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Providers\CatalogueService;
use App\Services\Providers\CatalogueSync;
use App\Services\Providers\ProviderEndpoint;
use App\Services\Providers\ProviderHealthChecker;
use App\Services\Providers\ProviderRegistry;
use App\Services\Providers\ProviderSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Multi-provider: provider line API, credential handling, migration import, shared catalogue, routing,
 * selection and health. Made-up accounts on closed local ports only; nothing contacts a real provider.
 */
class ProviderLinesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.xtream' => array_merge((array) config('services.xtream'), [
            'host' => 'http://127.0.0.1:9', 'username' => 'envuser', 'password' => 'envpass99',
            'default_host' => null, 'default_username' => null, 'default_password' => null,
            'hls_host' => null, 'allow_redirect' => false,
        ])]);
        CapturingXtreamController::$captured = [];
        $this->app->bind(XtreamCodeController::class, CapturingXtreamController::class);
        foreach (array_keys(CatalogueService::KINDS) as $kind) {
            CatalogueService::bumpVersion($kind);
        }
    }

    private function line(array $attrs = []): ProviderLine
    {
        $line = ProviderLine::create(array_merge([
            'name' => 'Line', 'base_url' => 'http://127.0.0.1:19001', 'username' => 'lineuser1', 'password' => 'linepass1',
            'max_connections' => 1, 'enabled' => true, 'priority' => 100, 'weight' => 1,
        ], $attrs));
        app(ProviderRegistry::class)->forget();

        return $line;
    }

    private function subscriber(): Subscriber
    {
        return Subscriber::create(['name' => 'MP Sub', 'username' => 'mpsub', 'password' => Hash::make('mppass'),
            'status' => 'active', 'expires_at' => now()->addMonth()]);
    }

    // ---- Provider line API and credentials --------------------------------------------------------

    public function test_master_creates_a_line_and_credentials_are_never_returned(): void
    {
        $admin = User::factory()->create();
        $res = $this->actingAs($admin)->postJson('/api/provider-lines', [
            'name' => 'Main', 'base_url' => 'http://Prov.Example.test:8080/', 'username' => 'secretuser',
            'password' => 'secretpass77', 'max_connections' => 2, 'enabled' => false,
        ])->assertCreated();

        $body = $res->getContent();
        $this->assertStringNotContainsString('secretuser', $body);
        $this->assertStringNotContainsString('secretpass77', $body);
        $this->assertStringNotContainsString('account_fingerprint', $body);
        $this->assertSame('se•••r', $res->json('item.username_hint'));
        $this->assertSame('http://prov.example.test:8080', $res->json('item.base_url'));

        $raw = DB::table('provider_lines')->first();
        $this->assertNotSame('secretpass77', $raw->password, 'stored encrypted');
        $this->assertStringNotContainsString('secretpass77', $raw->password);
        $this->assertSame('secretpass77', ProviderLine::first()->password);

        $index = $this->actingAs($admin)->getJson('/api/provider-lines')->assertOk();
        $this->assertStringNotContainsString('secretpass77', $index->getContent());
        $this->assertSame(0, $index->json('items.0.active_connections'));

        foreach (ActivityLog::all() as $log) {
            $this->assertStringNotContainsString('secretpass77', json_encode($log->toArray()));
            $this->assertStringNotContainsString('secretuser', json_encode($log->toArray()));
        }
    }

    public function test_blank_password_on_edit_keeps_the_stored_password(): void
    {
        $admin = User::factory()->create();
        $line = $this->line(['password' => 'keepme123']);
        $line->forceFill(['health_status' => 'healthy'])->save();

        $this->actingAs($admin)->putJson("/api/provider-lines/{$line->id}", ['name' => 'Renamed', 'username' => '', 'password' => ''])->assertOk();
        $line->refresh();
        $this->assertSame('Renamed', $line->name);
        $this->assertSame('keepme123', $line->password);
        $this->assertSame('lineuser1', $line->username);
        $this->assertSame('healthy', $line->health_status, 'no credential change: health kept');

        $this->actingAs($admin)->putJson("/api/provider-lines/{$line->id}", ['password' => 'newpass456'])->assertOk();
        $line->refresh();
        $this->assertSame('newpass456', $line->password);
        $this->assertSame('unknown', $line->health_status, 'new credentials must be checked again');
    }

    public function test_same_account_under_another_host_alias_is_rejected(): void
    {
        $admin = User::factory()->create();
        $this->line(['base_url' => 'http://alias-one.test', 'username' => 'Dupe', 'password' => 'pw-dupe-1']);
        $this->actingAs($admin)->postJson('/api/provider-lines', [
            'name' => 'Alias', 'base_url' => 'http://alias-two.test', 'username' => 'dupe', 'password' => 'pw-dupe-1',
        ])->assertStatus(422)->assertJsonPath('errors.username.0', 'This provider account already exists.');
        $this->assertSame(1, ProviderLine::count());
    }

    public function test_health_cannot_be_set_by_the_admin_and_base_url_must_be_an_address(): void
    {
        $admin = User::factory()->create();
        $res = $this->actingAs($admin)->postJson('/api/provider-lines', [
            'name' => 'X', 'base_url' => 'http://p.test', 'username' => 'u1', 'password' => 'p1',
            'health_status' => 'healthy', 'status' => 'operational',
        ])->assertCreated();
        $this->assertSame('unknown', $res->json('item.health_status'));

        $this->actingAs($admin)->postJson('/api/provider-lines', [
            'name' => 'Y', 'base_url' => 'http://p.test/live/u/p/', 'username' => 'u2', 'password' => 'p2',
        ])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/provider-lines', [
            'name' => 'Z', 'base_url' => 'http://u:p@p.test', 'username' => 'u3', 'password' => 'p3',
        ])->assertStatus(422);
    }

    public function test_resellers_have_no_access_to_provider_lines(): void
    {
        $line = $this->line();
        $reseller = Reseller::create(['name' => 'R', 'email' => 'r@example.test', 'capacity' => 5, 'credits' => 1, 'status' => 'active']);
        foreach ([['getJson', '/api/provider-lines'], ['postJson', '/api/provider-lines'], ['putJson', "/api/provider-lines/{$line->id}"],
            ['deleteJson', "/api/provider-lines/{$line->id}"], ['postJson', "/api/provider-lines/{$line->id}/check"]] as [$m, $url]) {
            $this->withSession(['reseller_id' => $reseller->id])->{$m}($url)->assertStatus(403);
        }
        $this->flushSession();
        $this->getJson('/api/provider-lines')->assertStatus(401);
        $this->assertSame(1, ProviderLine::count());
    }

    public function test_migration_imports_credential_sources_as_disabled_lines_and_masks_them(): void
    {
        $src = StreamSource::create(['name' => 'Old feed', 'url' => 'http://old.test:8080/get.php?username=olduser&password=oldpass9', 'status' => 'active']);
        $migration = require database_path('migrations/2026_12_15_000001_create_provider_lines_table.php');
        (new \ReflectionMethod($migration, 'importStreamSources'))->invoke($migration);

        $line = ProviderLine::first();
        $this->assertNotNull($line);
        $this->assertFalse($line->enabled, 'imported lines are disabled until reviewed');
        $this->assertSame('http://old.test:8080', $line->base_url);
        $this->assertSame('olduser', $line->username);
        $this->assertSame('oldpass9', $line->password);
        $row = DB::table('stream_sources')->where('id', $src->id)->first();
        $this->assertStringNotContainsString('oldpass9', $row->url);
        $this->assertSame($line->id, (int) $row->provider_line_id);
        $this->assertSame('http://old.test:8080/get.php?username=olduser&password=oldpass9', \Illuminate\Support\Facades\Crypt::decryptString(DB::table('provider_lines')->value('imported_source_url')));
    }

    // ---- Shared catalogue and routing -------------------------------------------------------------

    private function twoLineCatalogue(): array
    {
        $l1 = $this->line(['name' => 'One', 'base_url' => 'http://127.0.0.1:19001', 'username' => 'one', 'password' => 'onepass1', 'priority' => 10]);
        $l2 = $this->line(['name' => 'Two', 'base_url' => 'http://127.0.0.1:19002', 'username' => 'two', 'password' => 'twopass2', 'priority' => 20]);
        $sync = app(CatalogueSync::class);
        $sync->import($l1, 'movie', true, [
            ['stream_id' => 101, 'name' => 'Alpha (2020)', 'category_id' => '5', 'container_extension' => 'mkv', 'direct_source' => 'http://x/one/onepass1/1'],
            ['stream_id' => 102, 'name' => 'Beta', 'category_id' => '5', 'container_extension' => 'mp4'],
        ]);
        $sync->import($l2, 'movie', false, [
            ['stream_id' => 9001, 'name' => 'ALPHA  (2020)', 'category_id' => '77', 'container_extension' => 'mp4'],
            ['stream_id' => 9002, 'name' => 'Gamma', 'category_id' => '77', 'container_extension' => 'mp4'],
        ]);
        app(ProviderRegistry::class)->forget();

        return [$l1, $l2];
    }

    public function test_catalogue_maps_titles_across_lines_with_stable_public_ids(): void
    {
        [$l1, $l2] = $this->twoLineCatalogue();

        $this->assertSame(3, CatalogItem::where('kind', 'movie')->count());
        $alpha = CatalogItem::where('public_id', 101)->firstOrFail();
        $this->assertSame(2, $alpha->sources()->count(), 'same title on both lines is one logical title');
        $gamma = CatalogItem::where('name', 'Gamma')->firstOrFail();
        $this->assertSame(CatalogItem::SECONDARY_ID_OFFSET + 1, (int) $gamma->public_id);
        $this->assertLessThan(2 ** 31, (int) $gamma->public_id);

        $c = app(CatalogueService::class)->candidates('movie', '101');
        $this->assertSame([$l1->id, $l2->id], array_map(fn ($x) => $x['endpoint']->lineId, $c));
        $this->assertSame(['101', '9001'], array_column($c, 'providerStreamId'));
        $this->assertSame([], app(CatalogueService::class)->candidates('movie', (string) (CatalogItem::SECONDARY_ID_OFFSET + 50)));
        // Not in the catalogue (e.g. added since the last sync): the primary line's own ID, never another line.
        $u = app(CatalogueService::class)->candidates('movie', '555');
        $this->assertCount(1, $u);
        $this->assertSame($l1->id, $u[0]['endpoint']->lineId);

        // Re-import keeps public IDs; a title gone from a line loses that mapping only.
        app(CatalogueSync::class)->import($l2, 'movie', false, [['stream_id' => 9002, 'name' => 'Gamma']]);
        $this->assertSame(1, $alpha->sources()->count());
        $this->assertSame((int) $gamma->public_id, (int) CatalogItem::where('name', 'Gamma')->value('public_id'));
    }

    public function test_an_empty_or_error_catalogue_never_wipes_a_lines_mappings(): void
    {
        [$l1] = $this->twoLineCatalogue();
        $fh = fopen('php://memory', 'w+b');
        fwrite($fh, '{"user_info":{"auth":0}}');
        rewind($fh);
        try {
            app(CatalogueSync::class)->import($l1, 'movie', true, \App\Services\Providers\JsonArrayStream::objects($fh));
            $this->fail('an empty catalogue must not be accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('The provider returned no catalogue entries', CatalogueSync::safeMessage($e));
        }
        $this->assertSame(2, \App\Models\CatalogItemSource::where('provider_line_id', $l1->id)->count());
    }

    public function test_player_api_serves_the_shared_catalogue_with_a_synthetic_category(): void
    {
        [$l1] = $this->twoLineCatalogue();
        $this->subscriber();
        $scope = XtreamCodeController::providerCacheScope($l1->upstreamConfig());
        Cache::put('xtream_'.$scope.'_get_vod_categories_'.md5(serialize([])), [['category_id' => '5', 'category_name' => 'Films', 'parent_id' => 0]], 600);

        $cats = $this->getJson('/player_api.php?username=mpsub&password=mppass&action=get_vod_categories')->assertOk()->json();
        $this->assertSame(['5', CatalogueService::syntheticCategoryId('movie')], array_column($cats, 'category_id'));

        $res = $this->get('/player_api.php?username=mpsub&password=mppass&action=get_vod_streams')->assertOk();
        $list = json_decode($res->getContent(), true);
        $this->assertSame([101, 102, CatalogItem::SECONDARY_ID_OFFSET + 1], array_column($list, 'stream_id'));
        $this->assertSame(['5', '5', CatalogueService::syntheticCategoryId('movie')], array_column($list, 'category_id'));
        $this->assertStringNotContainsString('onepass1', $res->getContent());
        $this->assertStringNotContainsString('twopass2', $res->getContent());

        $synthetic = $this->get('/player_api.php?username=mpsub&password=mppass&action=get_vod_streams&category_id='.CatalogueService::syntheticCategoryId('movie'));
        $this->assertSame(['Gamma'], array_column(json_decode($synthetic->getContent(), true), 'name'));
    }

    public function test_disabled_line_titles_disappear_from_listings_and_playback(): void
    {
        [, $l2] = $this->twoLineCatalogue();
        $admin = User::factory()->create();
        $this->subscriber();
        $this->actingAs($admin)->patchJson("/api/provider-lines/{$l2->id}", ['enabled' => false])->assertOk();
        app(ProviderRegistry::class)->forget();

        $list = json_decode($this->get('/player_api.php?username=mpsub&password=mppass&action=get_vod_streams')->getContent(), true);
        $this->assertSame([101, 102], array_column($list, 'stream_id'));
        $this->assertCount(1, app(CatalogueService::class)->candidates('movie', '101'));
    }

    public function test_movie_playback_gets_one_candidate_per_line_with_that_lines_ids(): void
    {
        [$l1, $l2] = $this->twoLineCatalogue();
        $this->subscriber();

        $this->get('/movie/mpsub/mppass/101.mp4')->assertOk();
        $call = end(CapturingXtreamController::$captured);
        $this->assertSame('movie', $call['routeKind']);
        $this->assertSame('101', $call['streamId'], 'the public ID is the binding key');
        $this->assertSame([
            'http://127.0.0.1:19001/movie/one/onepass1/101.mkv',
            'http://127.0.0.1:19002/movie/two/twopass2/9001.mp4',
        ], array_column($call['candidates'], 'url'));
        $this->assertSame(['line-'.$l1->id, 'line-'.$l2->id], array_map(fn ($c) => $c['endpoint']->gateKey, $call['candidates']));

        $gamma = CatalogItem::SECONDARY_ID_OFFSET + 1;
        $this->get("/movie/mpsub/mppass/{$gamma}.mp4")->assertOk();
        $this->assertSame(['http://127.0.0.1:19002/movie/two/twopass2/9002.mp4'], array_column(end(CapturingXtreamController::$captured)['candidates'], 'url'));
    }

    public function test_series_and_unknown_ids_go_to_the_primary_line_only(): void
    {
        $this->twoLineCatalogue();
        $this->subscriber();
        $this->get('/series/mpsub/mppass/4444.mkv')->assertOk();
        $this->assertSame(['http://127.0.0.1:19001/series/one/onepass1/4444.mkv'], array_column(end(CapturingXtreamController::$captured)['candidates'], 'url'));
    }

    public function test_live_and_timeshift_use_the_live_mapping(): void
    {
        [$l1, $l2] = $this->twoLineCatalogue();
        $sync = app(CatalogueSync::class);
        $sync->import($l1, 'live', true, [['stream_id' => 7, 'name' => 'News HD', 'category_id' => '1']]);
        $sync->import($l2, 'live', false, [['stream_id' => 70, 'name' => 'News HD', 'category_id' => '9']]);
        $this->subscriber();

        $this->get('/live/mpsub/mppass/7.ts')->assertOk();
        $this->assertSame([
            'http://127.0.0.1:19001/live/one/onepass1/7.ts',
            'http://127.0.0.1:19002/live/two/twopass2/70.ts',
        ], array_column(end(CapturingXtreamController::$captured)['candidates'], 'url'));

        $this->get('/timeshift/mpsub/mppass/60/2026-12-01:10-00/7.ts')->assertOk();
        $this->assertSame([
            'http://127.0.0.1:19001/timeshift/one/onepass1/60/2026-12-01:10-00/7.ts',
            'http://127.0.0.1:19002/timeshift/two/twopass2/60/2026-12-01:10-00/70.ts',
        ], array_column(end(CapturingXtreamController::$captured)['candidates'], 'url'));
    }

    public function test_env_provider_is_used_only_while_no_line_is_enabled(): void
    {
        $this->subscriber();
        $this->get('/movie/mpsub/mppass/101.mp4')->assertOk();
        $call = end(CapturingXtreamController::$captured);
        $this->assertSame('account', $call['candidates'][0]['endpoint']->gateKey);
        $this->assertStringStartsWith('http://127.0.0.1:9/movie/envuser/', $call['target']);

        $line = $this->line(['enabled' => false]);
        $this->get('/movie/mpsub/mppass/101.mp4')->assertOk();
        $this->assertSame('account', end(CapturingXtreamController::$captured)['candidates'][0]['endpoint']->gateKey, 'disabled lines are not used');

        $line->update(['enabled' => true]);
        app(ProviderRegistry::class)->forget();
        $this->get('/movie/mpsub/mppass/101.mp4')->assertOk();
        $call = end(CapturingXtreamController::$captured);
        $this->assertSame(['line-'.$line->id], array_map(fn ($c) => $c['endpoint']->gateKey, $call['candidates']));
        $this->assertStringNotContainsString('envuser', json_encode(array_column($call['candidates'], 'url')));
    }

    public function test_player_api_guard_redacts_credentials_of_every_line(): void
    {
        [$l1] = $this->twoLineCatalogue();
        $this->subscriber();
        $scope = XtreamCodeController::providerCacheScope($l1->upstreamConfig());
        Cache::put('xtream_'.$scope.'_get_series_info_'.md5(serialize(['series_id' => '5'])), [
            'info' => ['name' => 'S', 'cover' => 'http://127.0.0.1:19002/series/two/twopass2/1.jpg'],
        ], 600);
        $res = $this->get('/player_api.php?username=mpsub&password=mppass&action=get_series_info&series_id=5')->assertOk();
        $this->assertStringNotContainsString('twopass2', $res->getContent());
        $this->assertSame('S', $res->json('info.name'));
    }

    public function test_vod_info_is_asked_from_the_line_serving_the_title_and_keeps_the_public_id(): void
    {
        [, $l2] = $this->twoLineCatalogue();
        $this->subscriber();
        $scope = XtreamCodeController::providerCacheScope($l2->upstreamConfig());
        Cache::put('xtream_'.$scope.'_get_vod_info_'.md5(serialize(['vod_id' => '9002'])), ['info' => ['name' => 'Gamma'], 'movie_data' => ['stream_id' => 9002, 'container_extension' => 'mp4']], 600);
        $gamma = CatalogItem::SECONDARY_ID_OFFSET + 1;
        $res = $this->getJson("/player_api.php?username=mpsub&password=mppass&action=get_vod_info&vod_id={$gamma}")->assertOk();
        $this->assertSame('Gamma', $res->json('info.name'));
        $this->assertSame($gamma, $res->json('movie_data.stream_id'));
    }

    // ---- Selection ---------------------------------------------------------------------------------

    public function test_selector_prefers_sticky_then_healthy_then_free_then_least_loaded_then_priority(): void
    {
        $a = $this->line(['name' => 'A', 'username' => 'ua', 'password' => 'pa', 'priority' => 10]);
        $b = $this->line(['name' => 'B', 'username' => 'ub', 'password' => 'pb', 'priority' => 20]);
        $c = $this->line(['name' => 'C', 'username' => 'uc', 'password' => 'pc', 'priority' => 30, 'weight' => 5]);
        $cand = fn (ProviderLine $l) => ['endpoint' => ProviderEndpoint::fromLine($l->fresh()), 'gateKey' => 'line-'.$l->id, 'slots' => 1];
        $sel = app(ProviderSelector::class);
        $ids = fn (array $o) => array_map(fn ($x) => $x['endpoint']->lineId, $o);

        $this->assertSame([$a->id, $b->id, $c->id], $ids($sel->order([$cand($c), $cand($b), $cand($a)])));
        $this->assertSame([$c->id, $a->id, $b->id], $ids($sel->order([$cand($a), $cand($b), $cand($c)], 'line-'.$c->id)), 'sticky first');

        $a->forceFill(['health_status' => 'unhealthy'])->save();
        ProviderSelector::startCooldown('line-'.$b->id);
        $this->assertSame([$c->id, $b->id, $a->id], $ids($sel->order([$cand($a), $cand($b), $cand($c)])), 'cool-down before unhealthy, both after healthy');
    }

    public function test_selector_puts_full_lines_last(): void
    {
        $a = $this->line(['name' => 'A', 'username' => 'ua', 'password' => 'pa', 'priority' => 10]);
        $b = $this->line(['name' => 'B', 'username' => 'ub', 'password' => 'pb', 'priority' => 20]);
        $gate = \App\Services\Streaming\UpstreamConnectionGate::make('line-'.$a->id, 1);
        $this->assertTrue($gate->withMeta(fn () => $gate->tryAcquire()));
        try {
            $cand = fn (ProviderLine $l) => ['endpoint' => ProviderEndpoint::fromLine($l), 'gateKey' => 'line-'.$l->id, 'slots' => 1];
            $order = app(ProviderSelector::class)->order([$cand($a), $cand($b)]);
            $this->assertSame([$b->id, $a->id], array_map(fn ($x) => $x['endpoint']->lineId, $order));
        } finally {
            $gate->release();
        }
    }

    // ---- Health ------------------------------------------------------------------------------------

    public function test_health_is_derived_only_from_real_check_results(): void
    {
        $checker = app(ProviderHealthChecker::class);
        $ok = json_encode(['user_info' => ['auth' => 1, 'status' => 'Active', 'exp_date' => (string) (time() + 86400), 'max_connections' => '2', 'active_cons' => '1']]);
        $this->assertTrue($checker->evaluate(0, 200, $ok)[0]);
        $this->assertSame('auth_failed', $checker->evaluate(0, 200, json_encode(['user_info' => ['auth' => 0]]))[1]);
        $this->assertSame('account_expired', $checker->evaluate(0, 200, json_encode(['user_info' => ['auth' => 1, 'status' => 'Active', 'exp_date' => '1000']]))[1]);
        $this->assertSame('invalid_response', $checker->evaluate(0, 200, 'operational')[1]);
        $this->assertFalse($checker->evaluate(7, 0, '')[0]);

        $line = $this->line();
        $checker->record($line, false, 'timeout', false, 8000, []);
        $this->assertSame('unknown', $line->fresh()->health_status, 'one transient failure is not enough');
        $checker->record($line, false, 'timeout', false, 8000, []);
        $this->assertSame('unhealthy', $line->fresh()->health_status);
        [$okFlag, , , $info] = $checker->evaluate(0, 200, $ok);
        $checker->record($line, $okFlag, null, false, 120, $info);
        $fresh = $line->fresh();
        $this->assertSame('healthy', $fresh->health_status);
        $this->assertSame(2, $fresh->provider_max_connections);
        $this->assertSame(0, $fresh->consecutive_failures);
        $checker->record($line, false, 'auth_failed', true, 90, []);
        $this->assertSame('unhealthy', $line->fresh()->health_status, 'definitive failures count at once');
    }

    public function test_health_check_of_an_unreachable_line_marks_it_failed_without_leaking_the_url(): void
    {
        $line = $this->line(['base_url' => 'http://127.0.0.1:9', 'username' => 'hcuser', 'password' => 'hcpass55']);
        config(['services.xtream.health.connect_timeout' => 2, 'services.xtream.health.timeout' => 3]);
        $admin = User::factory()->create();
        $res = $this->actingAs($admin)->postJson("/api/provider-lines/{$line->id}/check")->assertOk();
        $this->assertStringNotContainsString('hcpass55', $res->getContent());
        $this->assertSame(1, $line->fresh()->consecutive_failures);
        $this->assertStringNotContainsString('hcpass55', (string) $line->fresh()->health_message);
    }

    public function test_dashboard_health_comes_from_provider_lines(): void
    {
        $admin = User::factory()->create();
        $this->line(['username' => 'h1', 'password' => 'p1'])->forceFill(['health_status' => 'healthy'])->save();
        $this->line(['username' => 'h2', 'password' => 'p2']);
        \App\Models\Server::create(['name' => 'Typed', 'host' => 'x', 'status' => 'operational', 'capacity' => 1]);
        $summary = $this->actingAs($admin)->getJson('/api/bootstrap')->assertOk()->json('summary');
        $this->assertSame(1, $summary['operationalServers']);
        $this->assertSame(2, $summary['totalServers']);
    }
}
