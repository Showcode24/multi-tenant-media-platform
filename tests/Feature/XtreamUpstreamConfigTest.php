<?php

namespace Tests\Feature;

use App\Http\Controllers\XtreamCodeController;
use App\Models\StreamSource;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Provider configuration order: XTREAM_* environment (all three set) > active Stream Source > XTREAM_DEFAULT_* fallback (.env).
 * Only made-up values are used. The built-in default is never printed, even when an assertion fails.
 * No network access: hosts point at a closed local port and get_vod_info is pre-cached.
 */
class XtreamUpstreamConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Never let real fallback values from .env reach these tests (or their failure messages).
        config(['services.xtream.default_host' => null, 'services.xtream.default_username' => null,
            'services.xtream.default_password' => null, 'services.xtream.hls_host' => null]);
    }

    private function upstream(): array
    {
        $m = new ReflectionMethod(XtreamCodeController::class, 'getUpstreamConfig');
        $m->setAccessible(true);

        return $m->invoke(new XtreamCodeController);
    }

    private function setEnvConfig(?string $host, ?string $user, ?string $pass): void
    {
        config(['services.xtream.host' => $host, 'services.xtream.username' => $user, 'services.xtream.password' => $pass]);
    }

    private function addStreamSource(): void
    {
        StreamSource::create([
            'name' => 'Test source',
            'url' => 'http://source.test:8080/get.php?username=srcuser&password=srcpass&type=m3u_plus',
            'status' => 'active',
        ]);
    }

    public function test_environment_values_are_used_when_all_three_are_set(): void
    {
        $this->setEnvConfig('http://127.0.0.1:9/', 'envuser', 'envpass');

        $this->assertSame(['host' => 'http://127.0.0.1:9', 'username' => 'envuser', 'password' => 'envpass'], $this->upstream());
    }

    public function test_environment_values_win_over_an_active_stream_source(): void
    {
        $this->addStreamSource();
        $this->setEnvConfig('http://127.0.0.1:9', 'envuser', 'envpass');

        $this->assertSame('envuser', $this->upstream()['username']);
        $this->assertSame('http://127.0.0.1:9', $this->upstream()['host']);
    }

    public function test_host_without_scheme_gets_http(): void
    {
        $this->setEnvConfig('127.0.0.1:9', 'envuser', 'envpass');

        $this->assertSame('http://127.0.0.1:9', $this->upstream()['host']);
    }

    public function test_partial_environment_is_ignored_and_stream_sources_are_never_used(): void
    {
        // Stream Sources are informational since the provider-lines work (the old lookup named a column that
        // does not exist and silently failed on MySQL). A partial environment falls through to XTREAM_DEFAULT_*.
        $this->addStreamSource();

        foreach ([['http://127.0.0.1:9', null, null], ['http://127.0.0.1:9', 'envuser', ''], [null, 'envuser', 'envpass'], ['  ', 'envuser', 'envpass']] as $partial) {
            $this->setEnvConfig(...$partial);
            $this->assertSame(['host' => '', 'username' => '', 'password' => ''], $this->upstream());
        }
    }

    public function test_without_environment_an_active_stream_source_is_not_used(): void
    {
        $this->setEnvConfig(null, null, null);
        $this->addStreamSource();

        $this->assertSame(['host' => '', 'username' => '', 'password' => ''], $this->upstream());
    }

    public function test_without_environment_or_stream_source_the_env_fallback_is_used(): void
    {
        config(['services.xtream.host' => null, 'services.xtream.username' => null, 'services.xtream.password' => null,
            'services.xtream.default_host' => 'http://fallback.test:8000/', 'services.xtream.default_username' => 'fbuser',
            'services.xtream.default_password' => 'fbpass']);

        $this->assertTrue($this->upstream() === ['host' => 'http://fallback.test:8000', 'username' => 'fbuser', 'password' => 'fbpass'],
            'the XTREAM_DEFAULT_* fallback was not used');
    }

    public function test_nothing_configured_gives_empty_provider_and_no_hardcoded_credentials(): void
    {
        config(['services.xtream.host' => null, 'services.xtream.username' => null, 'services.xtream.password' => null,
            'services.xtream.default_host' => null, 'services.xtream.default_username' => null, 'services.xtream.default_password' => null]);

        // assertTrue, not assertSame: a failure must never print provider values.
        $this->assertTrue($this->upstream() === ['host' => '', 'username' => '', 'password' => ''], 'provider config is not empty');
        $source = file_get_contents(app_path('Http/Controllers/XtreamCodeController.php'));
        $this->assertDoesNotMatchRegularExpression("#\\\$(host|user|pass) = '[^']+';#", $source, 'hardcoded provider default found');
    }

    public function test_movie_stream_url_is_built_from_environment_values(): void
    {
        config(['services.xtream.allow_redirect' => true]); // this test checks the opt-in redirect
        $this->setEnvConfig('http://127.0.0.1:9', 'envuser', 'envpass');
        Subscriber::create([
            'name' => 'Env User', 'username' => 'envsub', 'password' => Hash::make('subpass'),
            'raw_password' => 'subpass', 'status' => 'active', 'expires_at' => now()->addDays(30),
        ]);
        Cache::put('xtream_'.(new XtreamCodeController)->catalogueCacheScope().'_get_vod_info_'.md5(serialize(['vod_id' => '4440001'])), [], 600); // no provider lookup

        $response = $this->get('/movie/envsub/subpass/4440001.mkv?redirect=1');

        $response->assertStatus(302);
        $this->assertSame('http://127.0.0.1:9/movie/envuser/envpass/4440001.mkv', $response->headers->get('Location'));
    }
}
