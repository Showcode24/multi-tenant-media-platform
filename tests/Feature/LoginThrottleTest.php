<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_console_login_locks_a_username_after_five_failures_and_audits_it(): void
    {
        User::factory()->create(['email' => 'boss@example.test', 'password' => Hash::make('right-pass')]);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['username' => 'boss@example.test', 'password' => 'wrong'])->assertStatus(401);
        }
        $this->postJson('/api/login', ['username' => 'boss@example.test', 'password' => 'right-pass'])
            ->assertStatus(429)->assertHeader('Retry-After');
        $entry = AuditLog::where('action', 'auth.locked_out')->first();
        $this->assertNotNull($entry);
        $this->assertSame('console', $entry->changes['kind']);
        $this->assertStringNotContainsString('wrong', json_encode($entry->changes));
    }

    public function test_successful_console_login_clears_the_username_counter(): void
    {
        User::factory()->create(['email' => 'ok@example.test', 'password' => Hash::make('right-pass')]);
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', ['username' => 'ok@example.test', 'password' => 'wrong']);
        }
        $this->postJson('/api/login', ['username' => 'ok@example.test', 'password' => 'right-pass'])->assertOk();
        $this->postJson('/api/logout');
        $this->postJson('/api/login', ['username' => 'ok@example.test', 'password' => 'wrong'])->assertStatus(401);
    }

    public function test_player_api_counts_only_failures(): void
    {
        Subscriber::create(['name' => 'v', 'username' => 'viewer', 'password' => Hash::make('good'), 'raw_password' => 'good',
            'status' => 'active', 'expires_at' => now()->addMonth(), 'max_connections' => 1]);
        for ($i = 0; $i < 30; $i++) {
            $this->getJson('/player_api.php?username=viewer&password=good')->assertOk()->assertJsonPath('user_info.auth', 1);
        }
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/player_api.php?username=viewer&password=bad')->assertJsonPath('user_info.auth', 0);
        }
        $this->getJson('/player_api.php?username=viewer&password=good')->assertStatus(429);
        $this->getJson('/player_api.php?username=someone-else&password=x')->assertJsonPath('user_info.auth', 0);
    }

    public function test_limits_can_be_switched_off(): void
    {
        config(['services.login_throttle.enabled' => false]);
        for ($i = 0; $i < 8; $i++) {
            $this->postJson('/api/login', ['username' => 'nobody', 'password' => 'x'])->assertStatus(401);
        }
    }
}
