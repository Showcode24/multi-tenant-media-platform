<?php

namespace Tests\Unit\Streaming;

use App\Services\Streaming\RangeResolver;
use PHPUnit\Framework\TestCase;

class RangeResolverTest extends TestCase
{
    private const S = 1000;

    private function plan(?string $h): ?array
    {
        return RangeResolver::resolve(RangeResolver::parse($h), self::S);
    }

    public function test_no_range_is_full_200(): void
    {
        $p = $this->plan(null);
        $this->assertSame([200, 0, 999, 1000], [$p['status'], $p['first'], $p['last'], $p['length']]);
        $this->assertSame('bytes=0-', RangeResolver::upstreamRange($p));
    }

    public function test_open_and_closed_ranges(): void
    {
        $p = $this->plan('bytes=100-');
        $this->assertSame([206, 100, 999, 900], [$p['status'], $p['first'], $p['last'], $p['length']]);
        $this->assertSame('bytes=100-', RangeResolver::upstreamRange($p));

        $p = $this->plan('bytes=100-199');
        $this->assertSame([206, 100, 199, 100], [$p['status'], $p['first'], $p['last'], $p['length']]);
        $this->assertSame('bytes=100-199', RangeResolver::upstreamRange($p));

        // last beyond the end is clipped (RFC 9110 14.1.2)
        $p = $this->plan('bytes=900-5000');
        $this->assertSame([206, 900, 999, 100], [$p['status'], $p['first'], $p['last'], $p['length']]);
    }

    public function test_suffix_ranges(): void
    {
        $p = $this->plan('bytes=-100');
        $this->assertSame([206, 900, 999], [$p['status'], $p['first'], $p['last']]);
        $p = $this->plan('bytes=-5000');
        $this->assertSame([206, 0, 999], [$p['status'], $p['first'], $p['last']]);
        $this->assertSame(416, $this->plan('bytes=-0')['status']);
    }

    public function test_unsatisfiable_first_byte_is_416(): void
    {
        $this->assertSame(416, $this->plan('bytes=1000-')['status']);
        $this->assertSame(416, $this->plan('bytes=5000-6000')['status']);
        $this->assertSame(206, $this->plan('bytes=999-')['status']);
    }

    public function test_ineligible_syntaxes_never_get_a_local_answer(): void
    {
        foreach (['bytes=0-1,5-9', 'items=0-10', 'bytes=10-5', 'bytes=abc', 'bytes=', 'bytes 0-1', 'bytes=-'] as $h) {
            $this->assertSame('ineligible', RangeResolver::parse($h)['type'], $h);
            $this->assertNull($this->plan($h), $h);
        }
    }

    public function test_unknown_size_gives_no_plan(): void
    {
        $this->assertNull(RangeResolver::resolve(RangeResolver::parse('bytes=0-'), 0));
    }

    public function test_upstream_verification_is_exact(): void
    {
        $p = $this->plan('bytes=100-');
        $this->assertTrue(RangeResolver::upstreamMatches($p, 206, 'bytes 100-999/1000', null));
        $this->assertFalse(RangeResolver::upstreamMatches($p, 206, 'bytes 100-999/1001', null));
        $this->assertFalse(RangeResolver::upstreamMatches($p, 206, 'bytes 101-999/1000', null));
        $this->assertFalse(RangeResolver::upstreamMatches($p, 206, null, '900'));
        $this->assertFalse(RangeResolver::upstreamMatches($p, 200, null, '1000'), 'a 200 cannot satisfy a mid-file plan');

        $full = $this->plan(null);
        $this->assertTrue(RangeResolver::upstreamMatches($full, 200, null, '1000'));
        $this->assertFalse(RangeResolver::upstreamMatches($full, 200, null, '999'));
        $this->assertFalse(RangeResolver::upstreamMatches($full, 200, null, null));
        $this->assertFalse(RangeResolver::upstreamMatches($full, 503, null, '1000'));
    }
}
