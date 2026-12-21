<?php

namespace App\Jobs;

use App\Models\AffiliationBroadcast;
use App\Models\User;
use App\Support\Security\BroadcastMediaPath;
use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use GuzzleHttp\Client;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

class SendCampusAnnouncementPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 85;

    public function __construct(public int $broadcastId, public int $afterDevice = 0) {}

    public function handle(): void
    {
        $project = config('services.fcm.project_id');
        $broadcast = AffiliationBroadcast::query()->published()->find($this->broadcastId);
        if (! $project || ! $broadcast?->send_push) {
            return;
        }

        $devices = DB::table('mobile_push_devices')
            ->join('personal_access_tokens as sessions', 'sessions.id', '=', 'access_token_id')
            ->where('sessions.tokenable_type', (new User)->getMorphClass())
            ->where('sessions.expires_at', '>', now())
            ->when(config('sanctum.expiration'), fn ($query, $minutes) => $query
                ->where('sessions.created_at', '>', now()->subMinutes((int) $minutes)))
            ->where('mobile_push_devices.id', '>', $this->afterDevice)
            ->orderBy('mobile_push_devices.id')
            ->limit(9)
            ->get(['mobile_push_devices.*', 'sessions.tokenable_id as user_id']);
        if ($devices->isEmpty()) {
            return;
        }
        $body = trim(preg_replace('/\s+/u', ' ', $broadcast->body));
        $notification = [
            'title' => trim($broadcast->title) ?: 'Pengumuman Kampus',
            'body' => mb_substr($body, 0, 100).(mb_strlen($body) > 100 ? '…' : ''),
        ];
        $path = BroadcastMediaPath::canonicalizeStoredPath($broadcast->image_path);
        if ($path !== null) {
            $notification['image'] = URL::temporarySignedRoute(
                'broadcast-images.push', now()->addDay(),
                ['broadcast' => $broadcast->id, 'path' => $path],
            );
        }

        $rows = $devices->take(8);
        $accessToken = null;
        $users = User::query()->whereKey($rows->pluck('user_id')->unique()->all())->get()->keyBy('id');
        $visible = [];

        foreach ($rows as $device) {
            $user = $users->get($device->user_id);
            if (! $user || ! $user->hasVerifiedEmail() || $user->isAdmin()
                || ! ($visible[$user->id] ??= AffiliationBroadcast::query()
                    ->visibleToUser($user)->whereKey($broadcast->id)->exists())) {
                continue;
            }

            $accessToken ??= $this->accessToken();
            $response = Http::withToken($accessToken)->connectTimeout(3)->timeout(8)
                ->post('https://fcm.googleapis.com/v1/projects/'.rawurlencode($project).'/messages:send', [
                    'message' => [
                        'fid' => decrypt($device->installation_id),
                        'notification' => $notification,
                        'data' => [
                            'type' => 'campus_announcement',
                            'broadcast_id' => (string) $broadcast->id,
                        ],
                        'android' => [
                            'priority' => 'HIGH',
                            'ttl' => '86400s',
                            'restricted_package_name' => 'site.polylife.app',
                            'notification' => [
                                'channel_id' => 'campus_announcements',
                                'tag' => 'campus-announcement-'.$broadcast->id,
                            ],
                        ],
                    ],
                ]);

            if ($response->successful()) {
                continue;
            }

            if (collect($response->json('error.details'))->contains('errorCode', 'UNREGISTERED')) {
                DB::table('mobile_push_devices')->where('id', $device->id)
                    ->where('installation_hash', $device->installation_hash)->delete();
            } else {
                Log::warning('Campus announcement FCM delivery failed.', [
                    'broadcast_id' => $broadcast->id,
                    'status' => $response->status(),
                ]);
            }
        }
        if ($devices->count() > $rows->count()) {
            self::dispatch($broadcast->id, $rows->last()->id);
        }
    }

    protected function accessToken(): string
    {
        $credentials = ApplicationDefaultCredentials::getCredentials(
            'https://www.googleapis.com/auth/firebase.messaging',
        );
        $handler = HttpHandlerFactory::build(new Client(['connect_timeout' => 3, 'timeout' => 8]));
        $token = $credentials->fetchAuthToken($handler)['access_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new \RuntimeException('Could not authorize Firebase Cloud Messaging.');
        }

        return $token;
    }
}
