<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Reseller;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LinePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_line_password_is_encrypted_and_follows_raw_password(): void
    {
        $sub = Subscriber::create(['name' => 's', 'username' => 'lp1', 'password' => Hash::make('pw-one'), 'raw_password' => 'pw-one']);
        $stored = DB::table('subscribers')->where('id', $sub->id)->value('line_password');
        $this->assertNotSame('pw-one', $stored);
        $this->assertSame('pw-one', Crypt::decryptString($stored));
        $this->assertSame('pw-one', DB::table('subscribers')->where('id', $sub->id)->value('raw_password'), 'raw_password unchanged');

        $sub->update(['raw_password' => 'pw-two']);
        $this->assertSame('pw-two', $sub->fresh()->line_password);
        $this->assertArrayNotHasKey('line_password', $sub->fresh()->toArray());
    }

    public function test_migration_backfills_existing_rows(): void
    {
        $id = DB::table('subscribers')->insertGetId(['name' => 'old', 'username' => 'old1', 'raw_password' => 'legacy-pw', 'line_password' => null]);
        $migration = require database_path('migrations/2026_12_16_000002_add_line_password_to_subscribers.php');
        $migration->down();
        $migration->up();
        $this->assertSame('legacy-pw', Crypt::decryptString(DB::table('subscribers')->where('id', $id)->value('line_password')));
    }

    public function test_reveal_is_scoped_and_audited(): void
    {
        $a = Reseller::create(['name' => 'A', 'email' => 'a@example.test']);
        $b = Reseller::create(['name' => 'B', 'email' => 'b@example.test']);
        $mine = Subscriber::create(['name' => 'm', 'username' => 'mine', 'raw_password' => 'mine-pw', 'reseller_id' => $a->id]);
        $theirs = Subscriber::create(['name' => 't', 'username' => 'theirs', 'raw_password' => 'their-pw', 'reseller_id' => $b->id]);

        $this->postJson("/api/v1/subscribers/{$mine->id}/reveal-password")->assertStatus(401);
        $this->withSession(['reseller_id' => $a->id])->postJson("/api/v1/subscribers/{$mine->id}/reveal-password")
            ->assertOk()->assertExactJson(['password' => 'mine-pw'])->assertHeader('Cache-Control', 'no-store, private');
        $this->flushSession();
        $this->withSession(['reseller_id' => $a->id])->postJson("/api/v1/subscribers/{$theirs->id}/reveal-password")->assertNotFound();
        $this->flushSession();
        $this->actingAs(User::factory()->create())->postJson("/api/v1/subscribers/{$theirs->id}/reveal-password")
            ->assertOk()->assertExactJson(['password' => 'their-pw']);

        $entries = AuditLog::where('action', 'subscriber.password_revealed')->orderBy('id')->get();
        $this->assertSame([['reseller', (string) $mine->id], ['master', (string) $theirs->id]],
            $entries->map(fn ($e) => [$e->actor_type, $e->entity_id])->all());
        $this->assertStringNotContainsString('pw', json_encode($entries->pluck('changes')));
    }
}
