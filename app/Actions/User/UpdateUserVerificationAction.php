<?php

namespace App\Actions\User;

use App\Models\AdminAssignment;
use App\Models\User;
use App\Support\Endmin\AuditLogger;
use Illuminate\Validation\ValidationException;

class UpdateUserVerificationAction
{
    public function __construct(
        private readonly CaptureUserSnapshotAction $captureUserSnapshotAction,
        private readonly UpsertAdminAssignmentAction $upsertAdminAssignmentAction
    ) {
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function __invoke(User $actor, User $user, array $validated, bool $emailVerified): void
    {
        $before = ($this->captureUserSnapshotAction)($user);
        $oldAdminLevel = $user->adminLevel();
        $affiliationStatusChanged = $validated['affiliation_status'] !== $user->affiliation_status;

        if (
            $validated['affiliation_status'] === 'verified'
            && blank($user->affiliation_template_id)
            && blank($user->affiliation_name)
        ) {
            throw ValidationException::withMessages([
                'affiliation_status' => 'Lengkapi afiliasi user sebelum menandai sebagai terverifikasi.',
            ]);
        }

        $user->email_verified_at = $emailVerified ? ($user->email_verified_at ?: now()) : null;
        $user->affiliation_status = $validated['affiliation_status'];

        if ($validated['affiliation_status'] === 'verified') {
            $user->affiliation_verified_at = $user->affiliation_verified_at ?: now();
            $user->affiliation_verified_by = $actor->id;
        } else {
            $user->affiliation_verified_at = null;
            $user->affiliation_verified_by = null;
        }

        $user->save();

        if ($oldAdminLevel === User::ADMIN_LEVEL_ADMIN && $affiliationStatusChanged) {
            if ($user->affiliation_status !== 'verified' || ! $user->isActiveAccount()) {
                AdminAssignment::query()
                    ->where('user_id', $user->id)
                    ->where('status', 'active')
                    ->update([
                        'status' => 'revoked',
                        'revoked_by' => $actor->id,
                        'revoked_at' => now(),
                        'revoke_reason' => 'Afiliasi admin tidak terverifikasi.',
                        'updated_at' => now(),
                    ]);
            }

            ($this->upsertAdminAssignmentAction)(
                $user,
                $user->affiliation_status === 'verified' && $user->isActiveAccount() ? 'active' : 'revoked',
                $user->affiliation_status === 'verified' ? null : 'Afiliasi admin tidak terverifikasi.',
                $actor->id
            );
        }

        AuditLogger::log(
            actor: $actor,
            module: 'verification',
            action: 'quick_update',
            targetUser: $user,
            before: $before,
            after: ($this->captureUserSnapshotAction)($user)
        );
    }
}
