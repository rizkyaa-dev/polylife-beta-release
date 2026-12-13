<?php

namespace App\Actions\User;

use App\Models\AdminAssignment;
use App\Models\User;

class UpsertAdminAssignmentAction
{
    public function __invoke(User $user, string $status, ?string $revokeReason, int $actorId): void
    {
        $affiliationType = trim((string) ($user->affiliation_type ?? '')) ?: 'other';
        $affiliationName = trim((string) ($user->affiliation_name ?? '')) ?: 'Unassigned Affiliation';
        $affiliationTemplateId = $user->affiliation_template_id;

        if ($status === 'active') {
            $this->revokeOtherActiveAssignments(
                $user,
                $affiliationType,
                $affiliationName,
                $affiliationTemplateId,
                $actorId,
                $revokeReason ?: 'Afiliasi admin dipindahkan.'
            );
        }

        $payload = [
            'affiliation_template_id' => $affiliationTemplateId,
            'status' => $status,
            'contact_email' => $user->email,
        ];

        if ($status === 'active') {
            $payload += [
                'assigned_by' => $actorId,
                'assigned_at' => now(),
                'revoked_by' => null,
                'revoked_at' => null,
                'revoke_reason' => null,
            ];
        } else {
            $payload += [
                'revoked_by' => $actorId,
                'revoked_at' => now(),
                'revoke_reason' => $revokeReason,
            ];
        }

        AdminAssignment::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'affiliation_type' => $affiliationType,
                'affiliation_name' => $affiliationName,
            ],
            $payload
        );
    }

    public function syncForUser(User $user, int $actorId, ?string $revokeReason = null): void
    {
        if (
            $user->isAdminOnly()
            && $user->isActiveAccount()
            && $user->affiliation_status === 'verified'
            && filled($user->affiliation_name)
        ) {
            ($this)($user, 'active', $revokeReason, $actorId);

            return;
        }

        $reason = $revokeReason ?: (! $user->isActiveAccount()
            ? ($user->ban_reason_text ?: 'Akun admin diblokir.')
            : ($user->affiliation_status !== 'verified'
                ? 'Afiliasi admin tidak terverifikasi.'
                : 'Role admin dicabut.'));

        AdminAssignment::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->update([
                'status' => 'revoked',
                'revoked_by' => $actorId,
                'revoked_at' => now(),
                'revoke_reason' => $reason,
                'updated_at' => now(),
            ]);

        if ($user->isAdminOnly() && filled($user->affiliation_name)) {
            ($this)($user, 'revoked', $reason, $actorId);
        }
    }

    private function revokeOtherActiveAssignments(
        User $user,
        string $affiliationType,
        string $affiliationName,
        ?int $affiliationTemplateId,
        int $actorId,
        string $revokeReason
    ): void {
        AdminAssignment::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereNot(function ($query) use ($affiliationType, $affiliationName, $affiliationTemplateId): void {
                if ($affiliationTemplateId !== null) {
                    $query->where('affiliation_template_id', $affiliationTemplateId);
                } else {
                    $query->whereNull('affiliation_template_id');
                }

                $query->where('affiliation_type', $affiliationType)
                    ->where('affiliation_name', $affiliationName);
            })
            ->update([
                'status' => 'revoked',
                'revoked_by' => $actorId,
                'revoked_at' => now(),
                'revoke_reason' => $revokeReason,
                'updated_at' => now(),
            ]);
    }
}
