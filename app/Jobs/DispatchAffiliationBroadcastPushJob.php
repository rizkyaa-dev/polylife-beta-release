<?php

namespace App\Jobs;

use App\Models\AffiliationBroadcast;
use App\Services\AffiliationBroadcastPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class DispatchAffiliationBroadcastPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $broadcastId)
    {
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('broadcast-push:'.$this->broadcastId))
                ->dontRelease()
                ->expireAfter(960),
        ];
    }

    /**
     * Execute the job.
     */
    public function handle(AffiliationBroadcastPushService $service): void
    {
        $broadcast = AffiliationBroadcast::query()
            ->with('targets')
            ->find($this->broadcastId);

        if (! $broadcast || ! $broadcast->isPublished() || ! $broadcast->send_push) {
            return;
        }

        $service->dispatchForBroadcast($broadcast);

        if (config('services.fcm.project_id')) {
            SendCampusAnnouncementPush::dispatch($broadcast->id)->afterCommit();
        }
    }
}
