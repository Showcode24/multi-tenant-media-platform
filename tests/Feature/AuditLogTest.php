<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_credentials_are_scrubbed_at_any_depth(): void
    {
        $out = AuditLogger::scrub([
            'name' => 'Ann', 'password' => 'x', 'raw_password' => 'y', 'line_password' => 'z',
            'config' => ['api_key' => 'k', 'webhook_secret' => 's', 'url' => 'https://example.test'],
            'two_factor' => ['totp_secret' => 't', 'recovery_codes' => ['a']],
        ]);
        $this->assertSame('Ann', $out['name']);
        $this->assertSame('https://example.test', $out['config']['url']);
        foreach ([$out['password'], $out['raw_password'], $out['line_password'], $out['config']['api_key'],
            $out['config']['webhook_secret'], $out['two_factor']['totp_secret'], $out['two_factor']['recovery_codes']] as $v) {
            $this->assertSame(AuditLogger::REDACTED, $v);
        }
    }

    public function test_records_actor_entity_and_scrubbed_diff(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);
        $sub = Subscriber::create(['name' => 'A', 'username' => 'audit1', 'password' => 'h', 'raw_password' => 'p1', 'status' => 'active']);
        $sub->update(['status' => 'paused', 'raw_password' => 'p2']);

        $entry = app(AuditLogger::class)->record('subscriber.updated', $sub, AuditLogger::diff($sub));

        $this->assertSame('master', $entry->actor_type);
        $this->assertSame($admin->id, $entry->actor_id);
        $this->assertSame(['Subscriber', (string) $sub->id], [$entry->entity_type, $entry->entity_id]);
        $this->assertEquals(['from' => 'active', 'to' => 'paused'], $entry->fresh()->changes['status'], 'MySQL JSON may reorder keys');
        $this->assertSame(AuditLogger::REDACTED, $entry->fresh()->changes['raw_password']);
        $this->assertStringNotContainsString('p2', json_encode($entry->fresh()->changes));
    }

    public function test_reseller_session_is_the_actor(): void
    {
        $this->withSession(['reseller_id' => 7])->get('/');
        $entry = app(AuditLogger::class)->record('reseller.test');
        $this->assertSame(['reseller', 7], [$entry->actor_type, $entry->actor_id]);
    }

    public function test_entries_cannot_be_changed_or_deleted(): void
    {
        $entry = app(AuditLogger::class)->record('auth.login_failed', 'User', ['username' => 'x'], '0');
        try {
            $entry->update(['action' => 'other']);
            $this->fail('update must be refused');
        } catch (LogicException) {
        }
        try {
            $entry->delete();
            $this->fail('delete must be refused');
        } catch (LogicException) {
        }
        $this->assertSame('auth.login_failed', AuditLog::find($entry->id)->action);
    }
}
