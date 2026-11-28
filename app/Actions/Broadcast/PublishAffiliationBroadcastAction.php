<?php

namespace App\Actions\Broadcast;

use App\Jobs\DispatchAffiliationBroadcastPushJob;
use App\Models\AffiliationBroadcast;
use App\Models\User;
use App\Queries\Broadcast\BroadcastTargetOptionsQuery;
use Illuminate\Validation\ValidationException;

class PublishAffiliationBroadcastAction
{
    public function __construct(
        private readonly BroadcastTargetOptionsQuery $broadcastTargetOptionsQuery
    ) {
    }

    public function __invoke(AffiliationBroadcast $broadcast, ?User $actor = null): void
    {
        if (! $broadcast->isDraft()) {
            throw ValidationException::withMessages([
                'broadcast' => 'Hanya broadcast draft yang bisa dipublish.',
            ]);
        }

        $actor ??= $broadcast->creator;

        if ($actor instanceof User) {
            $targetContext = $this->broadcastTargetOptionsQuery->forActor($actor);

            if ($targetContext['creationBlocked']) {
                throw ValidationException::withMessages([
                    'targets' => 'Akun admin belum memiliki assignment afiliasi aktif. Hubungi super admin untuk menetapkan afiliasi.',
                ]);
            }

            if (
                $broadcast->target_mode === AffiliationBroadcast::TARGET_MODE_GLOBAL
                && (! $actor->isSuperAdmin() || ! $targetContext['canUseGlobal'])
            ) {
                throw ValidationException::withMessages([
                    'target_mode' => 'Hanya super admin yang dapat mempublish broadcast global.',
                ]);
            }

            if ($broadcast->target_mode === AffiliationBroadcast::TARGET_MODE_AFFILIATION) {
                $broadcast->loadMissing('targets');
                $selectedTargets = $this->broadcastTargetOptionsQuery->resolveSelectedTargets(
                    $this->broadcastTargetOptionsQuery->selectedValues($broadcast),
                    $targetContext['targetOptions'],
                    $broadcast->target_mode
                );

                if ($selectedTargets === []) {
                    throw ValidationException::withMessages([
                        'broadcast' => 'Broadcast belum memiliki target afiliasi.',
                    ]);
                }
            }
        } elseif (
            $broadcast->target_mode === AffiliationBroadcast::TARGET_MODE_AFFILIATION
            && ! $broadcast->targets()->exists()
        ) {
            throw ValidationException::withMessages([
                'broadcast' => 'Broadcast belum memiliki target afiliasi.',
            ]);
        }

        $broadcast->status = AffiliationBroadcast::STATUS_PUBLISHED;
        $broadcast->published_at = now();
        $broadcast->save();

        if ($broadcast->send_push) {
            DispatchAffiliationBroadcastPushJob::dispatch($broadcast->id);
        }
    }
}
