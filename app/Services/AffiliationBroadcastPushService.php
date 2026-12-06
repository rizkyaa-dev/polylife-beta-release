<?php

namespace App\Services;

use App\Models\AffiliationBroadcast;
use App\Models\AffiliationBroadcastPushLog;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Security\PushEndpointValidator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Minishlink\WebPush\Subscription as WebPushSubscription;
use Minishlink\WebPush\WebPush;

class AffiliationBroadcastPushService
{
    public function dispatchForBroadcast(AffiliationBroadcast $broadcast): array
    {
        if (! $broadcast->send_push || ! $this->canSend()) {
            return ['success' => 0, 'failed' => 0];
        }

        $broadcast->loadMissing('targets');
        $broadcast->push_started_at = now();
        $broadcast->push_completed_at = null;
        $broadcast->push_success_count = 0;
        $broadcast->push_failed_count = 0;
        $broadcast->save();

        $query = $this->recipientQuery($broadcast);
        $webPush = $this->buildWebPush();
        $endpointValidator = app(PushEndpointValidator::class);
        $payload = $this->buildPayload($broadcast);

        $successCount = 0;
        $failedCount = 0;

        $query->chunkById(100, function ($users) use ($broadcast, $webPush, $endpointValidator, $payload, &$successCount, &$failedCount): void {
            $endpointUserMap = [];
            $logs = [];
            $userIds = $users->pluck('id')->all();
            $alreadyProcessed = [];
            if ($userIds !== []) {
                $existingLogs = AffiliationBroadcastPushLog::query()
                    ->where('broadcast_id', $broadcast->id)
                    ->whereIn('user_id', $userIds)
                    ->get(['user_id', 'endpoint']);
                foreach ($existingLogs as $existingLog) {
                    $alreadyProcessed[$existingLog->user_id.':'.$existingLog->endpoint] = true;
                }
            }

            /** @var User $user */
            foreach ($users as $user) {
                foreach ($user->pushSubscriptions as $subscription) {
                    if (isset($alreadyProcessed[$user->id.':'.$subscription->endpoint])) {
                        continue;
                    }
                    if (! $endpointValidator->isSafeForDelivery((string) $subscription->endpoint)) {
                        $failedCount++;
                        $logs[] = [
                            'broadcast_id' => $broadcast->id,
                            'user_id' => $user->id,
                            'endpoint' => $subscription->endpoint,
                            'status' => 'failed',
                            'error_message' => 'Endpoint subscription ditolak oleh kebijakan keamanan.',
                            'sent_at' => null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];

                        continue;
                    }

                    try {
                        $webPush->queueNotification(
                            WebPushSubscription::create([
                                'endpoint' => $subscription->endpoint,
                                'publicKey' => $subscription->p256dh,
                                'authToken' => $subscription->auth_token,
                                'contentEncoding' => $subscription->content_encoding ?: 'aes128gcm',
                            ]),
                            $payload
                        );
                        $endpointUserMap[$subscription->endpoint] = $user->id;
                    } catch (\Throwable $e) {
                        $failedCount++;
                        $logs[] = [
                            'broadcast_id' => $broadcast->id,
                            'user_id' => $user->id,
                            'endpoint' => $subscription->endpoint,
                            'status' => 'failed',
                            'error_message' => mb_substr($e->getMessage(), 0, 1000),
                            'sent_at' => null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    }
                }
            }

            $expiredEndpoints = [];
            try {
                foreach ($webPush->flush() as $report) {
                    $endpoint = (string) $report->getEndpoint();
                    $userId = $endpointUserMap[$endpoint] ?? null;
                    $isSuccess = $report->isSuccess();
                    $status = $isSuccess ? 'sent' : ($report->isSubscriptionExpired() ? 'expired' : 'failed');

                    if ($isSuccess) {
                        $successCount++;
                    } else {
                        $failedCount++;
                    }

                    $logs[] = [
                        'broadcast_id' => $broadcast->id,
                        'user_id' => $userId,
                        'endpoint' => $endpoint,
                        'status' => $status,
                        'error_message' => $isSuccess ? null : mb_substr((string) $report->getReason(), 0, 1000),
                        'sent_at' => $isSuccess ? now() : null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    if ($report->isSubscriptionExpired()) {
                        $expiredEndpoints[] = $endpoint;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('affiliation_broadcast.push_flush_failed', [
                    'broadcast_id' => $broadcast->id,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($expiredEndpoints !== []) {
                PushSubscription::query()->whereIn('endpoint', array_values(array_unique($expiredEndpoints)))->delete();
            }

            if (! empty($logs)) {
                foreach (array_chunk($logs, 200) as $logChunk) {
                    AffiliationBroadcastPushLog::query()->insert($logChunk);
                }
            }
        });

        $broadcast->push_completed_at = now();
        $broadcast->push_success_count = $successCount;
        $broadcast->push_failed_count = $failedCount;
        $broadcast->save();

        return [
            'success' => $successCount,
            'failed' => $failedCount,
        ];
    }

    protected function recipientQuery(AffiliationBroadcast $broadcast)
    {
        $query = User::query()
            ->where('account_status', 'active')
            ->whereNull('banned_at')
            ->with('pushSubscriptions')
            ->whereHas('pushSubscriptions');

        if ($broadcast->target_mode !== AffiliationBroadcast::TARGET_MODE_GLOBAL) {
            $targets = $broadcast->targets
                ->filter(fn ($target) => filled($target->affiliation_name) || filled($target->affiliation_template_id))
                ->values();

            if ($targets->isEmpty()) {
                return $query->whereRaw('1 = 0');
            }

            $query->where('affiliation_status', 'verified');

            $query->where(function ($outerQuery) use ($targets): void {
                foreach ($targets as $target) {
                    $targetTemplateId = filled($target->affiliation_template_id) ? (int) $target->affiliation_template_id : null;
                    $targetName = trim((string) ($target->affiliation_name ?? ''));

                    $outerQuery->orWhere(function ($matchQuery) use ($target, $targetTemplateId, $targetName): void {
                        $matchQuery->where(function ($targetQuery) use ($target, $targetTemplateId, $targetName): void {
                            if ($targetTemplateId !== null) {
                                $targetQuery->where('affiliation_template_id', $targetTemplateId);
                            }

                            if ($targetName !== '') {
                                $legacyClosure = function ($legacyQuery) use ($target, $targetTemplateId, $targetName): void {
                                    if ($targetTemplateId !== null) {
                                        $legacyQuery->whereNull('affiliation_template_id');
                                    }

                                    $legacyQuery->where('affiliation_name', $targetName);

                                    if (filled($target->affiliation_type)) {
                                        $legacyQuery->where(function ($typeQuery) use ($target): void {
                                            $typeQuery->whereNull('affiliation_type')
                                                ->orWhere('affiliation_type', $target->affiliation_type);
                                        });
                                    }
                                };

                                if ($targetTemplateId !== null) {
                                    $targetQuery->orWhere($legacyClosure);
                                } else {
                                    $targetQuery->where($legacyClosure);
                                }
                            }
                        });
                    });
                }
            });
        }

        return $query->orderBy('id');
    }

    protected function canSend(): bool
    {
        $hasKeys = config('services.webpush.public_key') && config('services.webpush.private_key');

        return $hasKeys && class_exists(WebPush::class);
    }

    protected function buildWebPush(): WebPush
    {
        $options = [
            'VAPID' => [
                'subject' => config('services.webpush.subject') ?: config('app.url'),
                'publicKey' => config('services.webpush.public_key'),
                'privateKey' => config('services.webpush.private_key'),
            ],
        ];

        return app(PushEndpointValidator::class)->createWebPush($options);
    }

    protected function buildPayload(AffiliationBroadcast $broadcast): string
    {
        $body = trim((string) $broadcast->body);
        if (mb_strlen($body) > 180) {
            $body = mb_substr($body, 0, 177).'...';
        }

        $url = Route::has('pengumuman.show')
            ? route('pengumuman.show', $broadcast->id)
            : route('workspace.home');

        $imageUrl = $broadcast->image_url;
        if ($imageUrl && ! str_starts_with($imageUrl, 'http://') && ! str_starts_with($imageUrl, 'https://')) {
            $imageUrl = url($imageUrl);
        }

        return json_encode([
            'title' => $broadcast->title,
            'body' => $body,
            'url' => $url,
            'tag' => 'affiliation-broadcast-'.$broadcast->id,
            'image' => $imageUrl,
            'data' => [
                'url' => $url,
                'broadcast_id' => $broadcast->id,
            ],
        ]);
    }
}
