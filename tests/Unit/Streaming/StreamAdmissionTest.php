<?php

namespace Tests\Unit\Streaming;

use App\Services\Streaming\StreamAdmission;
use App\Services\Streaming\StreamIntentRegistry;
use App\Services\Streaming\UpstreamConnectionGate;
use PHPUnit\Framework\TestCase;

/**
 * Two admission objects = two independent lock handles on the same files, as two PHP workers would have.
 * (Cross-process behaviour is covered by the Phase 2D harness, T8/T9.)
 */
class StreamAdmissionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p2d_gate_'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function worker(): StreamAdmission
    {
        $g = new UpstreamConnectionGate($this->dir);
        $g->ensureUsable();

        return new StreamAdmission($g, StreamIntentRegistry::forGate($g));
    }

    public function test_free_gate_is_acquired_and_second_handle_is_refused_to_other_subscriber(): void
    {
        $w1 = $this->worker();
        $w2 = $this->worker();
        $this->assertSame(StreamAdmission::ACQUIRED, $w1->enter('t1', 's_1', 's_1|p'));
        $this->assertTrue($w1->holdsGate());
        $this->assertSame(StreamAdmission::REFUSED, $w2->enter('t2', 's_2', 's_2|p'));
        $this->assertFalse($w2->holdsGate());
        $this->assertFalse($w1->registry()->isSuperseded('t1'), 'another subscriber never supersedes');
    }

    public function test_same_subscriber_other_device_is_refused(): void
    {
        $w1 = $this->worker();
        $w2 = $this->worker();
        $w1->enter('t1', 's_1', 's_1|deviceA');
        $this->assertSame(StreamAdmission::REFUSED, $w2->enter('t2', 's_1', 's_1|deviceB'));
        $this->assertFalse($w1->registry()->isSuperseded('t1'));
    }

    public function test_same_player_supersedes_then_acquires_after_leave(): void
    {
        $w1 = $this->worker();
        $w2 = $this->worker();
        $w1->enter('t1', 's_1', 's_1|p');
        $this->assertSame(StreamAdmission::WAIT, $w2->enter('t2', 's_1', 's_1|p'));
        $this->assertTrue($w1->registry()->isSuperseded('t1'));
        $this->assertSame(StreamAdmission::WAITING, $w2->poll('t2', 's_1', 's_1|p'));

        $this->assertTrue($w1->leave('t1', 's_1|p'));
        $this->assertSame(StreamAdmission::ACQUIRED, $w2->poll('t2', 's_1', 's_1|p'));
        $this->assertSame('t2', $w2->registry()->holder()['token']);
        $this->assertFalse($w2->registry()->isSuperseded('t1'), 'marker cleaned on leave');
    }

    public function test_stale_waiter_is_superseded_by_newer_and_never_acquires(): void
    {
        $w1 = $this->worker();
        $w2 = $this->worker();
        $w3 = $this->worker();
        $w1->enter('t1', 's_1', 's_1|p');
        $w2->enter('t2', 's_1', 's_1|p');
        $this->assertSame(StreamAdmission::WAIT, $w3->enter('t3', 's_1', 's_1|p'));
        $w1->leave('t1', 's_1|p');
        $this->assertSame(StreamAdmission::SUPERSEDED, $w2->poll('t2', 's_1', 's_1|p'));
        $this->assertFalse($w2->holdsGate());
        $this->assertSame(StreamAdmission::ACQUIRED, $w3->poll('t3', 's_1', 's_1|p'));
    }

    public function test_waiter_is_refused_if_another_subscriber_takes_the_slot(): void
    {
        $w1 = $this->worker();
        $w2 = $this->worker();
        $w3 = $this->worker();
        $w1->enter('t1', 's_1', 's_1|p');
        $w2->enter('t2', 's_1', 's_1|p');
        $w1->leave('t1', 's_1|p');
        $this->assertSame(StreamAdmission::ACQUIRED, $w3->enter('t3', 's_2', 's_2|q'));
        $this->assertSame(StreamAdmission::REFUSED, $w2->poll('t2', 's_1', 's_1|p'));
    }

    public function test_head_without_wait_never_supersedes(): void
    {
        $w1 = $this->worker();
        $w2 = $this->worker();
        $w1->enter('t1', 's_1', 's_1|p');
        $this->assertSame(StreamAdmission::REFUSED, $w2->enter('t2', 's_1', 's_1|p', [], false));
        $this->assertFalse($w1->registry()->isSuperseded('t1'));
    }

    public function test_leave_is_idempotent_and_frees_the_gate(): void
    {
        $w1 = $this->worker();
        $w2 = $this->worker();
        $w1->enter('t1', 's_1', 's_1|p');
        $this->assertTrue($w1->leave('t1', 's_1|p'));
        $this->assertFalse($w1->leave('t1', 's_1|p'));
        $this->assertFalse($w1->releaseGateOnly());
        $this->assertNull($w1->registry()->holder());
        $this->assertSame(StreamAdmission::ACQUIRED, $w2->enter('t2', 's_2', 's_2|q'));
    }

    public function test_unknown_holder_is_refused_not_bypassed(): void
    {
        $w1 = $this->worker();
        $w2 = $this->worker();
        $w1->enter('t1', 's_1', 's_1|p');
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'account.holder*.json') as $f) {
            @unlink($f); // holder records are per slot since the multi-slot gate
        }
        $this->assertSame(StreamAdmission::REFUSED, $w2->enter('t2', 's_1', 's_1|p'));
    }

    public function test_lock_key_does_not_depend_on_provider_host(): void
    {
        $this->assertSame('account', UpstreamConnectionGate::KEY);
        $this->assertSame('account', (new UpstreamConnectionGate($this->dir))->key());
    }
}
