<?php

namespace Tests\Feature;

use App\Http\Controllers\XtreamCodeController;
use App\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Phase 1 streaming fixes: movie extension lookup and per-subscriber stream slots.
 * No network access: catalog data is written as local cache files and get_vod_info is pre-cached.
 */
class StreamingFixesTest extends TestCase
{
    use RefreshDatabase;

    private array $catalogFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->catalogFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function invokePrivate(string $method, ...$args)
    {
        $m = new ReflectionMethod(XtreamCodeController::class, $method);
        $m->setAccessible(true);

        return $m->invoke(new XtreamCodeController, ...$args);
    }

    private function writeCatalog(string $name, array $entries, bool $stringIds = false): void
    {
        if ($stringIds) {
            $entries = array_map(function ($e) {
                $e['stream_id'] = (string) $e['stream_id'];

                return $e;
            }, $entries);
        }
        $file = storage_path('framework/cache/xtream_'.$this->scope().'_get_vod_streams_phpunit_'.$name.'.json');
        file_put_contents($file, json_encode($entries));
        $this->catalogFiles[] = $file;
    }

    /** Stop getVodExtension() from asking the real provider (get_vod_info) for these IDs. */
    private function noUpstreamInfo(string ...$ids): void
    {
        foreach ($ids as $id) {
            Cache::put('xtream_'.$this->scope().'_get_vod_info_'.md5(serialize(['vod_id' => $id])), [], 600);
        }
    }

    public function test_similar_prefix_ids_resolve_their_own_extension(): void
    {
        $this->writeCatalog('prefix', [
            ['stream_id' => 9183088, 'name' => 'Long ID', 'container_extension' => 'mkv'],
            ['stream_id' => 918308, 'name' => 'Short ID', 'container_extension' => 'mp4'],
        ]);
        $this->noUpstreamInfo('918308', '9183088');

        $this->assertSame('mp4', $this->invokePrivate('getVodExtension', '918308', 'mp4'));
        $this->assertSame('mkv', $this->invokePrivate('getVodExtension', '9183088', 'mkv'));
    }

    public function test_string_ids_and_neighbouring_entries_are_not_mixed_up(): void
    {
        $this->writeCatalog('strings', [
            ['stream_id' => 9550123, 'name' => 'A', 'container_extension' => 'avi'],
            ['stream_id' => 955012, 'name' => 'B', 'container_extension' => 'mkv'],
        ], true);
        $this->noUpstreamInfo('955012');

        $this->assertSame('mkv', $this->invokePrivate('getVodExtension', '955012', 'mkv'));
    }

    public function test_entry_without_extension_does_not_borrow_another_movies_extension(): void
    {
        $this->writeCatalog('missing', [
            ['stream_id' => 9800001, 'name' => 'First', 'container_extension' => 'avi'],
            ['stream_id' => 9800003, 'name' => 'No ext'],
            ['stream_id' => 9800004, 'name' => 'Next', 'container_extension' => 'mkv'],
        ]);
        $this->noUpstreamInfo('9800003');

        // Falls back to what the player requested, and does not cache that guess.
        $this->assertSame('mp4', $this->invokePrivate('getVodExtension', '9800003', 'mp4'));
        $this->assertNull(Cache::get('vod_ext_v2_'.$this->scope().'_9800003'));
    }

    public function test_stale_extension_cached_by_old_matcher_is_ignored(): void
    {
        Cache::put('vod_ext_918308', 'mkv', 600); // value the old substring matcher would have stored
        $this->writeCatalog('stale', [
            ['stream_id' => 918308, 'name' => 'Short ID', 'container_extension' => 'mp4'],
        ]);
        $this->noUpstreamInfo('918308');

        $this->assertSame('mp4', $this->invokePrivate('getVodExtension', '918308', 'mp4'));
        $this->assertSame('mp4', Cache::get('vod_ext_v2_'.$this->scope().'_918308'));
    }

    private function subscriber(int $maxConnections): Subscriber
    {
        $sub = Subscriber::create([
            'name' => 'Slot User '.$maxConnections,
            'username' => 'slotuser'.$maxConnections,
            'password' => Hash::make('x'),
            'raw_password' => 'x',
            'status' => 'active',
            'expires_at' => now()->addDays(30),
        ]);
        $sub->max_connections = $maxConnections;
        $sub->save();

        return $sub->fresh();
    }

    public function test_second_live_stream_cuts_first_only_when_over_the_subscribers_limit(): void
    {
        $one = $this->subscriber(1);
        $a = $this->invokePrivate('registerStreamSlot', $one, 'live');
        $b = $this->invokePrivate('registerStreamSlot', $one, 'live');
        $this->assertFalse($this->invokePrivate('isStreamSlotActive', $a), 'max_connections=1: older live stream yields');
        $this->assertTrue($this->invokePrivate('isStreamSlotActive', $b));

        $two = $this->subscriber(2);
        $c = $this->invokePrivate('registerStreamSlot', $two, 'live');
        $d = $this->invokePrivate('registerStreamSlot', $two, 'live');
        $this->assertTrue($this->invokePrivate('isStreamSlotActive', $c), 'max_connections=2: both live streams keep playing');
        $this->assertTrue($this->invokePrivate('isStreamSlotActive', $d));
    }

    public function test_released_slot_frees_capacity_and_movies_are_never_cut(): void
    {
        $one = $this->subscriber(1);
        $movie = $this->invokePrivate('registerStreamSlot', $one, 'movie');
        $live = $this->invokePrivate('registerStreamSlot', $one, 'live');
        $this->assertTrue($this->invokePrivate('isStreamSlotActive', $movie));
        $this->assertTrue($this->invokePrivate('isStreamSlotActive', $live));

        $this->invokePrivate('releaseStreamSlot', $movie);
        $this->invokePrivate('releaseStreamSlot', $live);
        $this->assertNull(Cache::get($live['key']));

        $this->assertNull($this->invokePrivate('registerStreamSlot', null, 'live'));
    }

    /** Catalogue cache scope of the provider configured for this test (keys are provider-scoped). */
    private function scope(): string
    {
        return (new XtreamCodeController)->catalogueCacheScope();
    }
}
