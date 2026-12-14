<?php

namespace Tests\Unit\Streaming;

use App\Services\Streaming\StreamMetadataCache;
use PHPUnit\Framework\TestCase;

class StreamMetadataCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p2d_meta_'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function test_learns_from_206_content_range(): void
    {
        $c = new StreamMetadataCache($this->dir);
        $k = $c->key('movie', 'http://example.invalid/x');
        $this->assertSame('learned', $c->learn($k, 206, ['content-range' => 'bytes 0-99/5000', 'content-type' => 'video/mp4']));
        $this->assertSame(5000, $c->get($k)['size']);
        $this->assertSame('video/mp4', $c->get($k)['type']);
        $this->assertSame('unchanged', $c->learn($k, 206, ['content-range' => 'bytes 10-99/5000', 'content-type' => 'video/mp4']));
    }

    public function test_learns_from_identity_200_only(): void
    {
        $c = new StreamMetadataCache($this->dir);
        $k = $c->key('movie', 'a');
        $this->assertSame('ignored', $c->learn($k, 200, ['content-length' => '5000', 'content-encoding' => 'gzip', 'content-type' => 'video/mp4']));
        $this->assertNull($c->get($k));
        $this->assertSame('learned', $c->learn($k, 200, ['content-length' => '5000', 'content-type' => 'video/mp4']));
    }

    public function test_never_invents_type_or_size(): void
    {
        $c = new StreamMetadataCache($this->dir);
        $k = $c->key('movie', 'b');
        $this->assertSame('ignored', $c->learn($k, 206, ['content-range' => 'bytes 0-99/5000']), 'no type');
        $this->assertSame('ignored', $c->learn($k, 206, ['content-range' => 'bytes 0-99/*', 'content-type' => 'video/mp4']), 'unknown size');
        $this->assertSame('ignored', $c->learn($k, 206, ['content-range' => 'bytes 99-0/5000', 'content-type' => 'video/mp4']), 'bad range');
        $this->assertSame('ignored', $c->learn($k, 200, ['content-type' => 'video/mp4']), 'no length');
        $this->assertSame('ignored', $c->learn($k, 503, ['content-length' => '10', 'content-type' => 'text/html']), 'error status');
        $this->assertSame('ignored', $c->learn($k, 200, ['content-length' => '0', 'content-type' => 'video/mp4']), 'empty');
        $this->assertNull($c->get($k));
    }

    public function test_conflict_invalidates_and_blocks_relearning(): void
    {
        $c = new StreamMetadataCache($this->dir);
        $k = $c->key('movie', 'c');
        $c->learn($k, 206, ['content-range' => 'bytes 0-9/5000', 'content-type' => 'video/mp4']);
        $this->assertSame('conflict', $c->learn($k, 206, ['content-range' => 'bytes 0-9/6000', 'content-type' => 'video/mp4']));
        $this->assertNull($c->get($k));
        $this->assertSame('blocked', $c->learn($k, 206, ['content-range' => 'bytes 0-9/6000', 'content-type' => 'video/mp4']));
        $this->assertNull($c->get($k));
    }

    public function test_expired_entries_are_not_trusted_and_cooloff_ends(): void
    {
        $c = new StreamMetadataCache($this->dir, 0, 0);
        $k = $c->key('movie', 'd');
        $c->learn($k, 206, ['content-range' => 'bytes 0-9/5000', 'content-type' => 'video/mp4']);
        sleep(1);
        $this->assertNull($c->get($k), 'TTL 0 -> expired');

        $c->invalidate($k);
        sleep(1);
        $this->assertSame('learned', $c->learn($k, 206, ['content-range' => 'bytes 0-9/5000', 'content-type' => 'video/mp4']));
    }

    public function test_key_depends_on_kind_and_url_and_hides_them(): void
    {
        $c = new StreamMetadataCache($this->dir);
        $this->assertNotSame($c->key('movie', 'u'), $c->key('series', 'u'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $c->key('movie', 'http://user:pass@h/x'));
    }

    public function test_corrupt_file_means_no_metadata(): void
    {
        $c = new StreamMetadataCache($this->dir);
        $k = $c->key('movie', 'e');
        @mkdir($this->dir, 0700, true);
        file_put_contents($this->dir.DIRECTORY_SEPARATOR.$k.'.json', '{not json');
        $this->assertNull($c->get($k));
        file_put_contents($this->dir.DIRECTORY_SEPARATOR.$k.'.json', json_encode(['size' => '5000', 'type' => 'video/mp4', 'learned_at' => time()]));
        $this->assertNull($c->get($k), 'string size is not trusted');
    }
}
