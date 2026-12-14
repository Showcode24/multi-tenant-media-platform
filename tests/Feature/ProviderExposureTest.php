<?php

namespace Tests\Feature;

use App\Http\Controllers\XtreamCodeController;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Security changes: opt-in provider redirect, provider direct_source / credential removal in
 * player_api responses, allowlisted actions. Made-up provider values only. The "provider" is a
 * local listening socket, so any attempted provider connection is detected (and nothing leaves the PC).
 */
class ProviderExposureTest extends TestCase
{
    use RefreshDatabase;

    private const PUSER = 'provuser77';

    private const PPASS = 'provPass#9931';

    /** @var resource */
    private $provider;

    private string $host;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        stream_set_blocking($this->provider, false);
        $this->host = 'http://'.stream_socket_get_name($this->provider, false);
        config(['services.xtream' => ['host' => $this->host, 'username' => self::PUSER, 'password' => self::PPASS, 'allow_redirect' => false]]);

        Subscriber::create([
            'name' => 'Sec User', 'username' => 'secuser', 'password' => Hash::make('secpass'),
            'raw_password' => 'secpass', 'status' => 'active', 'expires_at' => now()->addDays(30),
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        fclose($this->provider);
        parent::tearDown();
    }

    private function providerWasContacted(): bool
    {
        return @stream_socket_accept($this->provider, 0) !== false;
    }

    private function upstream(string $action, array $params, $data): void
    {
        Cache::put('xtream_'.$this->scope().'_'.$action.'_'.md5(serialize($params)), $data, 600);
    }

    private function upstreamRaw(string $action, array $params, array $data): void
    {
        $file = storage_path('framework/cache/xtream_'.$this->scope().'_'.$action.'_'.md5(serialize($params)).'.json');
        file_put_contents($file, json_encode($data));
        $this->files[] = $file;
    }

    private function providerUrl(string $path): string
    {
        return $this->host.'/'.$path.'/'.self::PUSER.'/'.self::PPASS.'/1.mkv';
    }

    private function api(string $query)
    {
        return $this->get('/player_api.php?username=secuser&password=secpass'.$query);
    }

    private function assertNoProviderSecret(string $body): void
    {
        foreach ([self::PUSER, self::PPASS, rawurlencode(self::PPASS), json_encode(self::PPASS)] as $secret) {
            $this->assertFalse(str_contains($body, trim($secret, '"')), 'provider credential found in response');
        }
    }

    // ---- 3. redirect ----

    private function redirectUrls(): array
    {
        Cache::put('xtream_'.$this->scope().'_get_vod_info_'.md5(serialize(['vod_id' => '4440001'])), [], 600);

        return [
            'live' => '/live/secuser/secpass/101.ts?redirect=1',
            'movie' => '/movie/secuser/secpass/4440001.mkv?redirect=1',
            'series' => '/series/secuser/secpass/202.mp4?redirect=1',
            'timeshift' => '/timeshift/secuser/secpass/60/2026-12-14:10-00/101.ts?redirect=1',
            'timeshift.php' => '/timeshift.php?username=secuser&password=secpass&stream=101&duration=60&start=2026-12-14:10-00&redirect=1',
        ];
    }

    public function test_redirect_is_refused_by_default_on_all_five_handlers(): void
    {
        foreach ($this->redirectUrls() as $name => $url) {
            $r = $this->get($url);
            $this->assertSame(403, $r->getStatusCode(), "$name should refuse ?redirect=1");
            $this->assertNull($r->headers->get('Location'), "$name must not redirect");
            $this->assertNoProviderSecret($r->getContent());
        }
        $this->assertFalse($this->providerWasContacted());
    }

    public function test_redirect_works_only_when_explicitly_enabled(): void
    {
        config(['services.xtream.allow_redirect' => true]);
        foreach ($this->redirectUrls() as $name => $url) {
            $r = $this->get($url);
            $this->assertSame(302, $r->getStatusCode(), "$name should redirect when enabled");
            $this->assertStringStartsWith($this->host.'/', (string) $r->headers->get('Location'));
        }
    }

    public function test_invalid_subscriber_still_gets_403_before_redirect_check(): void
    {
        $this->get('/movie/secuser/wrong/1.mkv?redirect=1')->assertStatus(403)->assertSee('Unauthorized');
    }

    // ---- 4. direct_source + credential guard ----

    public function test_vod_and_series_lists_lose_provider_direct_source_but_keep_metadata(): void
    {
        $this->upstreamRaw('get_vod_streams', [], [
            ['num' => 1, 'name' => 'Movie A', 'stream_id' => 501, 'stream_icon' => 'https://image.tmdb.org/a.jpg',
                'container_extension' => 'mkv', 'rating' => '7.1', 'category_id' => '10', 'direct_source' => $this->providerUrl('movie')],
            ['num' => 2, 'name' => 'Movie B', 'stream_id' => 502, 'stream_icon' => $this->host.'/images/b.png',
                'container_extension' => 'mp4', 'direct_source' => ''],
        ]);
        $this->upstreamRaw('get_series', [], [
            ['num' => 1, 'name' => 'Show A', 'series_id' => 601, 'cover' => 'https://image.tmdb.org/s.jpg', 'plot' => 'A plot.', 'direct_source' => $this->providerUrl('series')],
        ]);

        $vod = $this->api('&action=get_vod_streams')->assertOk();
        $this->assertNoProviderSecret($vod->getContent());
        $this->assertSame(['', ''], array_column($vod->json(), 'direct_source'));
        $this->assertSame(['Movie A', 'Movie B'], array_column($vod->json(), 'name'));
        $this->assertSame(['mkv', 'mp4'], array_column($vod->json(), 'container_extension'));
        $this->assertSame(['https://image.tmdb.org/a.jpg', $this->host.'/images/b.png'], array_column($vod->json(), 'stream_icon'), 'artwork is kept');

        $series = $this->api('&action=get_series')->assertOk();
        $this->assertNoProviderSecret($series->getContent());
        $this->assertSame('', $series->json('0.direct_source'));
        $this->assertSame('A plot.', $series->json('0.plot'));
        $this->assertSame('https://image.tmdb.org/s.jpg', $series->json('0.cover'));
        $this->assertFalse($this->providerWasContacted());
    }

    public function test_live_streams_and_info_responses_lose_direct_source_and_credentials(): void
    {
        $this->upstream('get_live_streams', [], [
            ['num' => 1, 'name' => 'Channel 1', 'stream_id' => 45, 'stream_icon' => 'https://logo.test/c1.png', 'epg_channel_id' => 'c1', 'category_id' => '3', 'direct_source' => $this->providerUrl('live')],
        ]);
        $this->upstream('get_vod_info', ['vod_id' => '501'], [
            'info' => ['name' => 'Movie A', 'plot' => 'Plot text', 'movie_image' => 'https://image.tmdb.org/a.jpg',
                // credentials outside direct_source: caught by the final guard
                'youtube_trailer' => $this->host.'/get.php?username='.self::PUSER.'&password='.rawurlencode(self::PPASS)],
            'movie_data' => ['stream_id' => 501, 'container_extension' => 'mkv', 'direct_source' => $this->providerUrl('movie')],
        ]);
        $this->upstream('get_series_info', ['series_id' => '601'], [
            'info' => ['name' => 'Show A', 'cover' => 'https://image.tmdb.org/s.jpg'],
            'episodes' => ['1' => [['id' => '9001', 'title' => 'Ep 1', 'container_extension' => 'mp4', 'direct_source' => $this->providerUrl('series')]]],
        ]);

        $live = $this->api('&action=get_live_streams')->assertOk();
        $this->assertNoProviderSecret($live->getContent());
        $this->assertSame('', $live->json('0.direct_source'));
        $this->assertSame('Channel 1', $live->json('0.name'));
        $this->assertSame(1, $live->json('0.tv_archive'));

        $info = $this->api('&action=get_vod_info&vod_id=501')->assertOk();
        $this->assertNoProviderSecret($info->getContent());
        $this->assertSame('', $info->json('movie_data.direct_source'));
        $this->assertSame('', $info->json('info.youtube_trailer'));
        $this->assertSame('Plot text', $info->json('info.plot'));
        $this->assertSame('mkv', $info->json('movie_data.container_extension'));
        $this->assertSame('https://image.tmdb.org/a.jpg', $info->json('info.movie_image'));

        $sinfo = $this->api('&action=get_series_info&series_id=601')->assertOk();
        $this->assertNoProviderSecret($sinfo->getContent());
        $this->assertSame('', $sinfo->json('episodes.1.0.direct_source'));
        $this->assertSame('Ep 1', $sinfo->json('episodes.1.0.title'));
        $this->assertFalse($this->providerWasContacted());
    }

    public function test_credentials_in_any_other_field_are_blanked_by_the_final_guard(): void
    {
        $this->upstream('get_vod_categories', [], [
            ['category_id' => '1', 'category_name' => 'Action', 'parent_id' => 0],
            ['category_id' => '2', 'category_name' => self::PPASS, 'parent_id' => 0],
            ['category_id' => '3', 'category_name' => 'x', 'parent_id' => 0, 'note' => 'see '.$this->host.'/movie/'.self::PUSER.'/'.self::PPASS.'/'],
        ]);

        $r = $this->api('&action=get_vod_categories')->assertOk();
        $this->assertNoProviderSecret($r->getContent());
        $this->assertSame(['Action', '', 'x'], array_column($r->json(), 'category_name'));
        $this->assertSame('', $r->json('2.note'));
    }

    public function test_login_and_legitimate_catalog_actions_still_work(): void
    {
        $this->api('')->assertOk()->assertJsonPath('user_info.auth', 1)->assertJsonPath('user_info.username', 'secuser')
            ->assertJsonPath('user_info.password', 'secpass');

        $this->upstream('get_live_categories', [], [['category_id' => '3', 'category_name' => 'News', 'parent_id' => 0]]);
        $this->upstream('get_series_categories', [], [['category_id' => '7', 'category_name' => 'Drama', 'parent_id' => 0]]);
        $this->upstream('get_short_epg', ['stream_id' => '45'], ['epg_listings' => [['id' => '1', 'title' => 'TmV3cw==', 'start' => '2026-12-14 10:00:00']]]);

        $this->api('&action=get_live_categories')->assertOk()->assertJsonPath('0.category_name', 'News');
        $this->api('&action=get_series_categories')->assertOk()->assertJsonPath('0.category_name', 'Drama');
        $this->api('&action=get_short_epg&stream_id=45')->assertOk()->assertJsonPath('epg_listings.0.title', 'TmV3cw==');
        $this->assertFalse($this->providerWasContacted());
    }

    // ---- 5. allowlist ----

    public function test_unknown_actions_are_refused_without_contacting_the_provider(): void
    {
        foreach (['get_account_info', 'get_user_info', 'get_panel_config', 'delete_line', 'get_live_categoriesX'] as $action) {
            $r = $this->api('&action='.$action);
            $this->assertSame(400, $r->getStatusCode(), "$action should be refused");
            $this->assertSame(['error' => 'Unsupported action'], $r->json());
            $this->assertFalse(Cache::has('xtream_'.$this->scope().'_'.$action.'_'.md5(serialize([]))), "$action must not be looked up");
        }
        $this->assertFalse($this->providerWasContacted(), 'provider must not be contacted for unknown actions');
    }

    /** Catalogue cache scope of the provider configured for this test (keys are provider-scoped). */
    private function scope(): string
    {
        return (new XtreamCodeController)->catalogueCacheScope();
    }
}
