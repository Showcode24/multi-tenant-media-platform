<?php

namespace Tests\Unit\Streaming;

use App\Services\Streaming\StreamAdmission;
use App\Services\Streaming\StreamIntentRegistry;
use App\Services\Streaming\UpstreamConnectionGate;
use PHPUnit\Framework\TestCase;

/**
 * Per-provider gates with N slots. Each worker() is an independent lock handle, as a separate PHP worker
 * would hold (cross-process behaviour is exercised by the two-provider end-to-end run).
 */
class MultiSlotGateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mp_gate_'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function worker(string $key = 'account', int $slots = 1): StreamAdmission
    {
        $g = new UpstreamConnectionGate($this->dir, $key, $slots);
        $g->ensureUsable();

        return new StreamAdmission($g, StreamIntentRegistry::forGate($g));
    }

    public function test_two_slots_admit_two_streams_and_refuse_the_third(): void
    {
        [$a, $b, $c] = [$this->worker('line-1', 2), $this->worker('line-1', 2), $this->worker('line-1', 2)];
        $this->assertSame(StreamAdmission::ACQUIRED, $a->enter('t1', 's_1', 's_1|p'));
        $this->assertSame(StreamAdmission::ACQUIRED, $b->enter('t2', 's_2', 's_2|p'));
        $this->assertSame(StreamAdmission::REFUSED, $c->enter('t3', 's_3', 's_3|p'));
        $this->assertSame(2, $c->activeConnections());

        $this->assertTrue($a->leave('t1', 's_1|p'));
        $this->assertSame(1, $c->activeConnections());
        $this->assertSame(StreamAdmission::ACQUIRED, $c->enter('t3', 's_3', 's_3|p'), 'a released slot is reusable');
    }

    public function test_slot_count_is_the_limit_even_if_more_slot_files_exist(): void
    {
        // A line whose limit was lowered from 3 to 1 while three streams ran.
        $old = [$this->worker('line-5', 3), $this->worker('line-5', 3)];
        $old[0]->enter('t1', 's_1', 's_1|p');
        $old[1]->enter('t2', 's_2', 's_2|p');
        $this->assertSame(StreamAdmission::REFUSED, $this->worker('line-5', 1)->enter('t3', 's_3', 's_3|p'));
    }

    public function test_lines_have_independent_gates(): void
    {
        $a = $this->worker('line-1', 1);
        $b = $this->worker('line-2', 1);
        $this->assertSame(StreamAdmission::ACQUIRED, $a->enter('t1', 's_1', 's_1|p'));
        $this->assertSame(StreamAdmission::ACQUIRED, $b->enter('t2', 's_2', 's_2|p'), 'line 2 is not blocked by line 1');
        $this->assertSame(StreamAdmission::REFUSED, $this->worker('line-1', 1)->enter('t3', 's_3', 's_3|p'));
        $this->assertSame(StreamAdmission::REFUSED, $this->worker('line-2', 1)->enter('t4', 's_4', 's_4|p'));
    }

    public function test_legacy_account_gate_is_separate_from_lines(): void
    {
        $this->worker('account', 1)->enter('t1', 's_1', 's_1|p');
        $this->assertSame(StreamAdmission::ACQUIRED, $this->worker('line-1', 1)->enter('t2', 's_2', 's_2|p'));
    }

    public function test_same_player_on_another_line_supersedes_its_old_stream(): void
    {
        $a = $this->worker('line-1', 1);
        $b = $this->worker('line-2', 1);
        $a->enter('t1', 's_1', 's_1|p');
        $this->assertSame(StreamAdmission::ACQUIRED, $b->enter('t2', 's_1', 's_1|p'));
        $this->assertTrue($a->registry()->isSuperseded('t1'), 'switching provider stops the previous stream');
    }

    public function test_full_line_refuses_other_subscribers_but_lets_the_holder_hand_over(): void
    {
        $a = $this->worker('line-3', 1);
        $a->enter('t1', 's_1', 's_1|p');
        $this->assertSame(StreamAdmission::REFUSED, $this->worker('line-3', 1)->enter('t2', 's_2', 's_2|q'));
        $this->assertSame(StreamAdmission::WAIT, $this->worker('line-3', 1)->enter('t3', 's_1', 's_1|p'));
        $this->assertTrue($a->registry()->isSuperseded('t1'));
    }

    public function test_invalid_gate_keys_are_rejected(): void
    {
        foreach (['', '../x', 'Line-1', 'a/b', str_repeat('a', 41)] as $bad) {
            try {
                new UpstreamConnectionGate($this->dir, $bad, 1);
                $this->fail("key accepted: {$bad}");
            } catch (\InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
    }
}
