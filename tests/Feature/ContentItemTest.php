<?php

namespace Tests\Feature;

use App\Models\ContentItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContentItemTest extends TestCase
{
    use RefreshDatabase;

    protected function authenticateMaster(): User
    {
        $user = User::factory()->create([
            'email' => 'admin@xtreamcable.local',
        ]);
        $this->actingAs($user);

        return $user;
    }

    public function test_master_admin_can_create_content_item(): void
    {
        $this->authenticateMaster();

        $response = $this->postJson('/api/content', [
            'name' => 'Xtreme Sports HD',
            'contentType' => 'live_tv',
            'category' => 'Sports',
            'country' => 'United States',
            'source' => 'Primary origin',
            'streamUrl' => 'http://origin.example.com/live/ch1.m3u8',
            'logoUrl' => 'http://origin.example.com/logos/ch1.png',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('item.name', 'Xtreme Sports HD')
            ->assertJsonPath('item.content_type', 'live_tv')
            ->assertJsonPath('item.contentType', 'live_tv')
            ->assertJsonPath('item.category', 'Sports')
            ->assertJsonPath('item.stream_url', 'http://origin.example.com/live/ch1.m3u8')
            ->assertJsonPath('item.logo_url', 'http://origin.example.com/logos/ch1.png')
            ->assertJsonPath('item.country', 'United States');

        $this->assertDatabaseHas('content_items', [
            'name' => 'Xtreme Sports HD',
            'content_type' => 'live_tv',
            'category' => 'Sports',
            'stream_url' => 'http://origin.example.com/live/ch1.m3u8',
            'logo_url' => 'http://origin.example.com/logos/ch1.png',
        ]);
    }

    public function test_master_admin_can_update_content_item(): void
    {
        $this->authenticateMaster();

        $item = ContentItem::create([
            'name' => 'Original Channel',
            'content_type' => 'live_tv',
            'category' => 'Entertainment',
            'country' => 'United States',
            'source' => 'Primary origin',
            'status' => 'active',
        ]);

        $response = $this->patchJson("/api/content/{$item->id}", [
            'name' => 'Updated Channel',
            'category' => 'News',
            'contentType' => 'movie',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('item.name', 'Updated Channel')
            ->assertJsonPath('item.category', 'News')
            ->assertJsonPath('item.content_type', 'movie');

        $this->assertDatabaseHas('content_items', [
            'id' => $item->id,
            'name' => 'Updated Channel',
            'category' => 'News',
            'content_type' => 'movie',
        ]);
    }

    public function test_master_admin_can_delete_content_item(): void
    {
        $this->authenticateMaster();

        $item = ContentItem::create([
            'name' => 'To Delete',
            'content_type' => 'live_tv',
        ]);

        $response = $this->deleteJson("/api/content/{$item->id}");

        $response->assertStatus(204);
        $this->assertDatabaseMissing('content_items', [
            'id' => $item->id,
        ]);
    }
}
