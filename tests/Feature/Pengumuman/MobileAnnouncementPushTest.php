<?php

use App\Http\Controllers\Api\AuthController;
use App\Jobs\SendCampusAnnouncementPush;
use App\Models\AffiliationBroadcast;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

test('mobile push registration rotates the token and is removed on logout', function () {
    $user = User::factory()->create();
    $session = $user->createToken('test', [AuthController::MOBILE_API_ABILITY], now()->addDay());
    $url = route('api.v1.push.device');

    $this->putJson($url, ['fid' => 'old-installation-id'])->assertUnauthorized();
    $this->withToken($session->plainTextToken)->putJson($url, ['fid' => 'old-installation-id'])->assertNoContent();
    $this->putJson($url, ['fid' => 'new-installation-id'])->assertNoContent();
    $this->putJson($url, ['fid' => 'new-installation-id'])->assertNoContent();

    $this->assertDatabaseCount('mobile_push_devices', 1);
    expect(decrypt(DB::table('mobile_push_devices')->value('installation_id')))->toBe('new-installation-id');

    $this->postJson(route('api.v1.auth.logout'))->assertOk();
    $this->assertDatabaseCount('mobile_push_devices', 0);
});

test('only eligible campus devices receive a notification and unregistered devices are removed', function (bool $withImage) {
    Storage::fake('public');
    Storage::disk('public')->put('broadcasts/poster.jpg', 'poster');
    config(['services.fcm.project_id' => 'test-project']);
    Http::preventStrayRequests();
    $url = 'https://fcm.googleapis.com/v1/projects/test-project/messages:send';
    Http::fake([$url => Http::response([
        'error' => ['details' => [['errorCode' => 'UNREGISTERED']]],
    ], 404)]);

    $campusUser = User::factory()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Campus A',
        'affiliation_status' => 'verified',
    ]);
    $otherUser = User::factory()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Campus B',
        'affiliation_status' => 'verified',
    ]);
    foreach (['campus-a-device' => $campusUser, 'campus-b-device' => $otherUser] as $token => $user) {
        DB::table('mobile_push_devices')->insert([
            'access_token_id' => $user->createToken('test', [AuthController::MOBILE_API_ABILITY], now()->addDay())->accessToken->id,
            'installation_hash' => hash('sha256', $token),
            'installation_id' => encrypt($token),
            'updated_at' => now(),
        ]);
    }

    $broadcast = AffiliationBroadcast::query()->create([
        'created_by' => $campusUser->id,
        'title' => 'Campus A only',
        'body' => "Info\n   ".str_repeat('a', 110),
        'image_path' => $withImage ? 'broadcasts/poster.jpg' : null,
        'target_mode' => 'affiliation',
        'status' => 'published',
        'published_at' => now(),
        'send_push' => true,
    ]);
    $broadcast->targets()->create(['affiliation_type' => 'university', 'affiliation_name' => 'Campus A']);

    (new class($broadcast->id) extends SendCampusAnnouncementPush
    {
        protected function accessToken(): string
        {
            return 'test-oauth-token';
        }
    })->handle();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->url() === $url
        && $request['message']['fid'] === 'campus-a-device'
        && $request['message']['data']['type'] === 'campus_announcement'
        && $request['message']['data']['broadcast_id'] === (string) $broadcast->id
        && $request['message']['notification']['title'] === $broadcast->title
        && $request['message']['notification']['body'] === 'Info '.str_repeat('a', 95).'…');
    $image = Http::recorded()->first()[0]['message']['notification']['image'] ?? null;
    if ($withImage) {
        $this->get($image)->assertOk()->assertStreamedContent('poster');
        $this->get(strtok($image, '?'))->assertForbidden();
        $this->travel(25)->hours();
        $this->get($image)->assertForbidden();
    } else {
        expect($image)->toBeNull();
    }
    $this->assertDatabaseMissing('mobile_push_devices', ['installation_hash' => hash('sha256', 'campus-a-device')]);
    $this->assertDatabaseHas('mobile_push_devices', ['installation_hash' => hash('sha256', 'campus-b-device')]);
})->with([true, false]);
