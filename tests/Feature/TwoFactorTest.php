<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    public function test_totp_matches_the_rfc_6238_sha1_vectors(): void
    {
        $key = '12345678901234567890';
        foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924',
            2000000000 => '69279037', 20000000000 => '65353130'] as $t => $want) {
            $this->assertSame($want, Totp::codeAt($key, intdiv($t, 30), 8));
        }
        $secret = Totp::base32Encode($key);
        $this->assertSame($key, Totp::base32Decode($secret));
        $this->assertNotNull(Totp::verify($secret, Totp::code($secret, 1000000), 1000000));
        $this->assertNotNull(Totp::verify($secret, Totp::code($secret, 1000000 - 30), 1000000), 'one step of drift accepted');
        $this->assertNull(Totp::verify($secret, Totp::code($secret, 1000000 - 90), 1000000));
        $this->assertNull(Totp::verify($secret, 'abc123', 1000000));
    }

    public function test_setup_confirm_login_challenge_recovery_and_disable(): void
    {
        $user = User::factory()->create(['email' => 'boss@example.test', 'password' => Hash::make('right-pass')]);

        // Without two-factor login, login works as before.
        $this->postJson('/api/login', ['username' => 'boss@example.test', 'password' => 'right-pass'])->assertOk()->assertJson(['authenticated' => true]);

        $secret = $this->postJson('/api/v1/two-factor/setup')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('secret');
        $this->postJson('/api/v1/two-factor/confirm', ['code' => '000000'])->assertStatus(422);
        $codes = $this->postJson('/api/v1/two-factor/confirm', ['code' => Totp::code($secret)])->assertOk()->json('recovery_codes');
        $this->assertCount(8, $codes);
        $this->assertArrayNotHasKey('two_factor_secret', $user->fresh()->toArray());
        $this->postJson('/api/logout');

        // Password alone no longer logs in.
        $this->postJson('/api/login', ['username' => 'boss@example.test', 'password' => 'right-pass'])->assertOk()
            ->assertJson(['authenticated' => false, 'two_factor_required' => true]);
        $this->getJson('/api/v1/me')->assertStatus(401);
        $this->postJson('/api/v1/two-factor/challenge', ['code' => '000000'])->assertStatus(401);
        $code = Totp::code($secret);
        $this->postJson('/api/v1/two-factor/challenge', ['code' => $code])->assertOk()->assertJson(['authenticated' => true]);
        $this->getJson('/api/v1/me')->assertOk()->assertJson(['role' => 'master']);
        $this->postJson('/api/logout');

        // The same code cannot be replayed; a recovery code works once.
        $this->postJson('/api/login', ['username' => 'boss@example.test', 'password' => 'right-pass']);
        $this->postJson('/api/v1/two-factor/challenge', ['code' => $code])->assertStatus(401);
        $this->postJson('/api/v1/two-factor/challenge', ['recovery_code' => strtolower($codes[0])])->assertOk();
        $this->postJson('/api/logout');
        $this->postJson('/api/login', ['username' => 'boss@example.test', 'password' => 'right-pass']);
        $this->postJson('/api/v1/two-factor/challenge', ['recovery_code' => $codes[0]])->assertStatus(401);
        $this->postJson('/api/v1/two-factor/challenge', ['recovery_code' => $codes[1]])->assertOk();

        $this->deleteJson('/api/v1/two-factor', ['password' => 'wrong'])->assertStatus(422);
        $this->deleteJson('/api/v1/two-factor', ['password' => 'right-pass'])->assertOk();
        $this->postJson('/api/logout');
        $this->postJson('/api/login', ['username' => 'boss@example.test', 'password' => 'right-pass'])->assertJson(['authenticated' => true]);

        $actions = AuditLog::pluck('action')->all();
        foreach (['auth.two_factor_enabled', 'auth.two_factor_failed', 'auth.two_factor_recovery_code_used', 'auth.two_factor_disabled'] as $a) {
            $this->assertContains($a, $actions);
        }
        $this->assertStringNotContainsString($secret, json_encode(AuditLog::all()->toArray()));
    }

    public function test_challenge_without_a_pending_login_is_refused_and_resellers_cannot_set_up(): void
    {
        $this->postJson('/api/v1/two-factor/challenge', ['code' => '123456'])->assertStatus(401);
        $this->withSession(['reseller_id' => 1])->postJson('/api/v1/two-factor/setup')->assertStatus(403);
    }
}
