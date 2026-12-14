<?php

namespace Tests\Feature;

use App\Mail\ResellerWelcomeMail;
use App\Mail\SubscriberWelcomeMail;
use App\Models\Package;
use App\Models\Reseller;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ResellerPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_master_admin_can_create_reseller_with_auto_generated_password()
    {
        $admin = User::factory()->create();

        $response = $this->actingAs($admin)->postJson('/api/resellers', [
            'name' => 'William IPTV',
            'email' => 'william@example.com',
            'capacity' => 100,
            'credits' => 50,
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure(['item', 'generated_password']);

        $reseller = Reseller::where('email', 'william@example.com')->first();
        $this->assertNotNull($reseller);
        $this->assertNotNull($reseller->password);
        $this->assertTrue(Hash::check($response->json('generated_password'), $reseller->password));
    }

    public function test_reseller_can_login_and_create_subscriber_deducting_credit()
    {
        $reseller = Reseller::create([
            'name' => 'William',
            'email' => 'william@example.com',
            'password' => Hash::make('Reseller#1234'),
            'raw_password' => 'Reseller#1234',
            'capacity' => 100,
            'credits' => 5,
            'status' => 'active',
        ]);

        $loginResponse = $this->postJson('/api/login', [
            'username' => 'william@example.com',
            'password' => 'Reseller#1234',
        ]);

        $loginResponse->assertStatus(200)
            ->assertJson([
                'authenticated' => true,
                'user' => [
                    'role' => 'Reseller',
                    'name' => 'William',
                ],
            ]);

        Mail::fake();

        // Create subscriber as reseller
        $subResponse = $this->postJson('/api/users', [
            'name' => 'John Subscriber',
            'username' => 'john_sub_101',
            'email' => 'john@example.com',
        ]);

        $subResponse->assertStatus(201);

        Mail::assertSent(SubscriberWelcomeMail::class, function ($mail) {
            return $mail->hasTo('john@example.com') && $mail->password !== null && $mail->subscriber->username === 'john_sub_101';
        });

        $reseller->refresh();
        $this->assertEquals(4, $reseller->credits); // Decremented from 5 to 4

        $subscriber = Subscriber::where('username', 'john_sub_101')->first();
        $this->assertNotNull($subscriber);
        $this->assertEquals($reseller->id, $subscriber->reseller_id);
    }

    public function test_master_admin_can_create_reseller_and_welcome_email_is_sent()
    {
        Mail::fake();
        $admin = User::factory()->create();

        $response = $this->actingAs($admin)->postJson('/api/resellers', [
            'name' => 'Arthur',
            'email' => 'arthur@example.com',
            'capacity' => 200,
            'credits' => 1000,
        ]);

        $response->assertStatus(201);

        Mail::assertSent(ResellerWelcomeMail::class, function ($mail) {
            return $mail->hasTo('arthur@example.com') && $mail->password !== null && $mail->reseller->email === 'arthur@example.com';
        });
    }

    public function test_reseller_bootstrap_is_strictly_sandboxed()
    {
        $resellerA = Reseller::create([
            'name' => 'Arthur',
            'email' => 'arthur@example.com',
            'password' => Hash::make('Secret123'),
            'capacity' => 200,
            'credits' => 50,
            'status' => 'active',
        ]);

        $resellerB = Reseller::create([
            'name' => 'OtherReseller',
            'email' => 'other@example.com',
            'password' => Hash::make('Secret123'),
            'capacity' => 100,
            'credits' => 10,
            'status' => 'active',
        ]);

        // Arthur's subscriber
        Subscriber::create([
            'name' => 'Sub A',
            'username' => 'sub_a',
            'reseller_id' => $resellerA->id,
            'status' => 'active',
        ]);

        // Other reseller's subscriber
        Subscriber::create([
            'name' => 'Sub B',
            'username' => 'sub_b',
            'reseller_id' => $resellerB->id,
            'status' => 'active',
        ]);

        $this->withSession(['reseller_id' => $resellerA->id]);

        $response = $this->getJson('/api/bootstrap');
        $response->assertStatus(200);

        $json = $response->json();
        $this->assertEquals(1, $json['summary']['activeSubscribers']);
        $this->assertGreaterThanOrEqual(0, $json['summary']['liveChannels']);
        $this->assertEquals(0, $json['summary']['resellerAccounts']);
        $this->assertCount(0, $json['resellers']); // Cannot see other resellers list
        $this->assertCount(1, $json['users']);
        $this->assertEquals('sub_a', $json['users'][0]['username']);
    }

    public function test_reseller_cannot_assign_subscriber_to_another_reseller_on_create_or_update()
    {
        $resellerA = Reseller::create([
            'name' => 'Arthur',
            'email' => 'arthur@example.com',
            'password' => Hash::make('Secret123'),
            'capacity' => 200,
            'credits' => 50,
            'status' => 'active',
        ]);

        $resellerB = Reseller::create([
            'name' => 'OtherReseller',
            'email' => 'other@example.com',
            'password' => Hash::make('Secret123'),
            'capacity' => 100,
            'credits' => 10,
            'status' => 'active',
        ]);

        $this->withSession(['reseller_id' => $resellerA->id]);

        // Try to create subscriber under reseller B
        $response = $this->postJson('/api/users', [
            'name' => 'Attempt Sub',
            'username' => 'attempt_sub',
            'reseller_id' => $resellerB->id,
        ]);
        $response->assertStatus(201);
        $sub = Subscriber::where('username', 'attempt_sub')->first();
        $this->assertEquals($resellerA->id, $sub->reseller_id); // Forced to reseller A

        // Try to update subscriber to reseller B
        $updateResp = $this->patchJson("/api/users/{$sub->id}", [
            'reseller_id' => $resellerB->id,
        ]);
        $updateResp->assertStatus(200);
        $sub->refresh();
        $this->assertEquals($resellerA->id, $sub->reseller_id); // Stays reseller A
    }

    public function test_subscriber_password_hash_is_hidden_and_update_works()
    {
        $reseller = Reseller::create([
            'name' => 'Arthur',
            'email' => 'arthur@example.com',
            'password' => Hash::make('Secret123'),
            'capacity' => 200,
            'credits' => 50,
            'status' => 'active',
        ]);

        $this->withSession(['reseller_id' => $reseller->id]);

        $createResp = $this->postJson('/api/users', [
            'name' => 'Sub Test',
            'username' => 'sub_test_hash',
            'password' => 'InitialPass123',
        ]);
        $createResp->assertStatus(201);
        $this->assertArrayNotHasKey('password', $createResp->json('item'));

        $sub = Subscriber::where('username', 'sub_test_hash')->first();

        // Update password
        $updateResp = $this->patchJson("/api/users/{$sub->id}", [
            'password' => 'NewCustomPass456',
        ]);
        $updateResp->assertStatus(200);
        $this->assertArrayNotHasKey('password', $updateResp->json('item'));

        $sub->refresh();
        $this->assertTrue(Hash::check('NewCustomPass456', $sub->password));
    }

    public function test_subscriber_assigned_reseller_and_expiry_date_are_reflected(): void
    {
        $reseller = Reseller::create([
            'name' => 'Elite Streamers',
            'email' => 'elite@example.com',
            'password' => Hash::make('Secret123'),
            'capacity' => 100,
            'credits' => 50,
            'status' => 'active',
        ]);

        $package = Package::create([
            'name' => 'Premium 60 Days',
            'duration_days' => 60,
            'price' => 19.99,
        ]);

        $admin = User::factory()->create();

        // 1. Create subscriber via operator/admin with assigned reseller and package
        $createResp = $this->actingAs($admin)->postJson('/api/users', [
            'name' => 'John Subscriber',
            'username' => 'john_sub_expiry',
            'resellerId' => $reseller->id,
            'packageId' => $package->id,
            'expiresAt' => '2026-12-31',
        ]);

        $createResp->assertStatus(201);
        $this->assertEquals($reseller->id, $createResp->json('item.resellerId'));
        $this->assertEquals('Elite Streamers', $createResp->json('item.resellerName'));
        $this->assertStringContainsString('2026-12-31', $createResp->json('item.expiresAt'));

        $sub = Subscriber::where('username', 'john_sub_expiry')->first();
        $this->assertEquals($reseller->id, $sub->reseller_id);

        // 2. Update subscriber with new expiry date
        $updateResp = $this->actingAs($admin)->patchJson("/api/users/{$sub->id}", [
            'expiresAt' => '2027-01-15',
        ]);
        $updateResp->assertStatus(200);
        $this->assertStringContainsString('2027-01-15', $updateResp->json('item.expiresAt'));

        // 3. Verify in /api/bootstrap that resellerName and expiresAt are present
        $bootstrapResp = $this->actingAs($admin)->getJson('/api/bootstrap');
        $bootstrapResp->assertStatus(200);

        $users = collect($bootstrapResp->json('users'));
        $found = $users->firstWhere('username', 'john_sub_expiry');
        $this->assertNotNull($found);
        $this->assertEquals('Elite Streamers', $found['resellerName']);
        $this->assertStringContainsString('2027-01-15', $found['expiresAt']);
    }

    public function test_reseller_updating_subscriber_adds_package_days_and_deducts_credit()
    {
        $reseller = Reseller::create([
            'name' => 'William',
            'email' => 'william_renew@example.com',
            'password' => Hash::make('Reseller#1234'),
            'raw_password' => 'Reseller#1234',
            'capacity' => 100,
            'credits' => 10,
            'status' => 'active',
        ]);

        $package = Package::create([
            'name' => 'TV/Movie & On Demand',
            'duration_days' => 30,
            'price' => 10.00,
        ]);

        $initialExpiry = now()->addDays(15);

        $subscriber = Subscriber::create([
            'name' => 'William Greene',
            'username' => 'wgreene',
            'reseller_id' => $reseller->id,
            'package_id' => $package->id,
            'expires_at' => $initialExpiry,
            'status' => 'active',
            'password' => Hash::make('Xtreme1'),
            'raw_password' => 'Xtreme1',
        ]);

        // Reseller logs in
        $this->postJson('/api/login', [
            'username' => 'william_renew@example.com',
            'password' => 'Reseller#1234',
        ])->assertStatus(200);

        // Reseller updates subscriber (saves changes)
        $response = $this->patchJson("/api/users/{$subscriber->id}", [
            'name' => 'William Greene',
            'phone' => '5555',
            'packageId' => $package->id,
        ]);

        $response->assertStatus(200);

        // Verify credit deducted by 1
        $reseller->refresh();
        $this->assertEquals(9, $reseller->credits);

        // Verify subscriber expiration extended by 30 days
        $subscriber->refresh();
        $expectedExpiry = $initialExpiry->copy()->addDays(30)->format('Y-m-d');
        $this->assertStringContainsString($expectedExpiry, $subscriber->expires_at);
    }

    public function test_updating_subscriber_group_persists_and_reflects_in_bootstrap()
    {
        $reseller = Reseller::create([
            'name' => 'Console Reseller',
            'email' => 'reseller_group@example.com',
            'password' => Hash::make('Reseller#1234'),
            'capacity' => 100,
            'credits' => 10,
            'status' => 'active',
        ]);

        $group1 = UserGroup::create([
            'name' => 'US Market',
            'description' => 'US Channels & Networks',
        ]);

        $group2 = UserGroup::create([
            'name' => 'UK & International',
            'description' => 'UK Channels',
        ]);

        $package = Package::create([
            'name' => 'TV/Movie & On Demand - 1M',
            'duration_days' => 30,
            'price' => 20.00,
        ]);

        $subscriber = Subscriber::create([
            'name' => 'William Greene',
            'username' => 'wgreene_grp',
            'reseller_id' => $reseller->id,
            'package_id' => $package->id,
            'group_id' => $group1->id,
            'expires_at' => now()->addDays(30),
            'status' => 'active',
            'password' => Hash::make('Xtreme1'),
            'raw_password' => 'Xtreme1',
        ]);

        $this->withSession(['reseller_id' => $reseller->id]);

        // Reseller edits subscriber account and changes group to UK & International
        // Note: frontend sends both groupId and existing group_id if not sanitized, or groupId
        $response = $this->patchJson("/api/users/{$subscriber->id}", [
            'name' => 'William Greene',
            'username' => 'wgreene_grp',
            'groupId' => (string) $group2->id,
            'group_id' => (string) $group1->id, // legacy/shadowing key from item
            'packageId' => (string) $package->id,
            'expiresAt' => substr((string) $subscriber->expires_at, 0, 10),
        ]);

        $response->assertStatus(200);
        $this->assertEquals($group2->id, $response->json('item.groupId'));
        $this->assertEquals('UK & International', $response->json('item.groupName'));

        // Verify in database
        $subscriber->refresh();
        $this->assertEquals($group2->id, $subscriber->group_id);

        // Verify in /api/bootstrap
        $bootstrapResp = $this->getJson('/api/bootstrap');
        $bootstrapResp->assertStatus(200);

        $users = collect($bootstrapResp->json('users'));
        $userInList = $users->firstWhere('id', $subscriber->id);
        $this->assertNotNull($userInList);
        $this->assertEquals($group2->id, $userInList['groupId']);
        $this->assertEquals('UK & International', $userInList['groupName']);
    }

    public function test_reseller_can_create_subscriber_with_multiple_devices_deducting_correct_credits()
    {
        $reseller = Reseller::create([
            'name' => 'Device Partner',
            'email' => 'devices@example.com',
            'password' => Hash::make('Reseller#1234'),
            'capacity' => 100,
            'credits' => 20,
            'status' => 'active',
        ]);

        $this->withSession(['reseller_id' => $reseller->id]);

        // Create subscriber with 3 devices for 30 days -> 3 credits
        $response = $this->postJson('/api/users', [
            'name' => 'Multi Device User',
            'username' => 'multi_dev_3',
            'maxConnections' => 3,
        ]);

        $response->assertStatus(201);
        $this->assertEquals(3, $response->json('item.maxConnections'));

        $reseller->refresh();
        $this->assertEquals(17, $reseller->credits); // 20 - 3 = 17

        $sub = Subscriber::where('username', 'multi_dev_3')->first();
        $this->assertEquals(3, $sub->max_connections);

        // Renew the subscriber for +30 days -> should deduct another 3 credits (3 devices * 1 month)
        $renewResp = $this->postJson("/api/users/{$sub->id}/renew", [
            'days' => 30,
        ]);

        $renewResp->assertStatus(200);
        $reseller->refresh();
        $this->assertEquals(14, $reseller->credits); // 17 - 3 = 14
    }

    public function test_xtream_player_api_returns_subscriber_max_connections()
    {
        $sub = Subscriber::create([
            'name' => 'XC Device User',
            'username' => 'xc_dev_user',
            'password' => Hash::make('Pass#9999'),
            'raw_password' => 'Pass#9999',
            'max_connections' => 4,
            'status' => 'active',
            'expires_at' => now()->addDays(30),
        ]);

        $pass = 'Pass#9999';
        $response = $this->get('/player_api.php?username=xc_dev_user&password='.urlencode($pass));
        $response->assertStatus(200)
            ->assertJsonPath('user_info.max_connections', '4')
            ->assertJsonPath('user_info.auth', 1);
    }
}
