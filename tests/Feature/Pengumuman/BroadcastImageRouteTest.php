<?php

namespace Tests\Feature\Pengumuman;

use App\Models\AffiliationBroadcast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BroadcastImageRouteTest extends TestCase
{
    use RefreshDatabase;
    public function test_broadcast_image_accessor_returns_media_route_for_local_storage_paths(): void
    {
        $broadcast = new AffiliationBroadcast([
            'image_path' => 'storage/broadcasts/2026/04/example.jpg',
        ]);

        $this->assertSame(
            '/media/broadcasts/broadcasts/2026/04/example.jpg',
            $broadcast->image_url
        );
    }

    public function test_broadcast_image_route_streams_public_disk_file(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('broadcasts/2026/04/example.jpg', 'image-content');

        AffiliationBroadcast::query()->create([
            'title' => 'Global Broadcast',
            'body' => 'Public image content',
            'image_path' => 'broadcasts/2026/04/example.jpg',
            'target_mode' => AffiliationBroadcast::TARGET_MODE_GLOBAL,
            'send_push' => false,
            'status' => AffiliationBroadcast::STATUS_PUBLISHED,
            'published_at' => now()->subMinute(),
        ]);

        $response = $this->get('/media/broadcasts/broadcasts/2026/04/example.jpg');

        $response->assertOk();
        $cacheControl = (string) $response->headers->get('cache-control', '');
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=86400', $cacheControl);
        $this->assertSame('image-content', $response->streamedContent());
    }

    public function test_broadcast_image_route_returns_404_for_orphaned_file_without_broadcast_record(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('broadcasts/2026/04/orphan.jpg', 'orphan-content');

        $this->get('/media/broadcasts/broadcasts/2026/04/orphan.jpg')->assertNotFound();
    }

    public function test_broadcast_image_route_rejects_paths_outside_broadcast_directory(): void
    {
        $this->get('/media/broadcasts/avatars/example.jpg')->assertNotFound();
        $this->get('/media/broadcasts/../.env')->assertNotFound();
    }
}
