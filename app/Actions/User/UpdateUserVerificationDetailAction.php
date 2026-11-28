<?php

namespace App\Actions\User;

use App\Actions\Affiliation\ResolveAffiliationTemplateAction;
use App\Models\AdminAssignment;
use App\Models\User;
use App\Support\Endmin\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class UpdateUserVerificationDetailAction
{
    public function __construct(
        private readonly CaptureUserSnapshotAction $captureUserSnapshotAction,
        private readonly ResolveAffiliationTemplateAction $resolveAffiliationTemplateAction,
        private readonly UpsertAdminAssignmentAction $upsertAdminAssignmentAction
    ) {
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function __invoke(User $actor, User $user, array $validated, bool $emailVerified): void
    {
        $isSelf = (int) $actor->id === (int) $user->id;
        if ($user->isSuperAdmin() && ! $isSelf && mb_strtolower(trim((string) $validated['email'])) !== mb_strtolower(trim((string) $user->email))) {
            throw ValidationException::withMessages([
                'email' => 'Email super admin lain tidak dapat diubah.',
            ]);
        }

        $before = ($this->captureUserSnapshotAction)($user);
        $oldAdminLevel = $user->adminLevel();
        $oldAffiliationStatus = $user->affiliation_status;
        $oldTemplateId = (int) ($user->affiliation_template_id ?? 0);
        $oldAffiliationType = trim((string) ($user->affiliation_type ?? ''));
        $oldAffiliationName = trim((string) ($user->affiliation_name ?? ''));

        $user->name = $validated['name'];
        $user->email = $validated['email'];
        $user->affiliation_type = ($validated['affiliation_type'] ?? null) ?: null;
        $user->affiliation_name = ($validated['affiliation_name'] ?? null) ?: null;
        $user->affiliation_template_id = null;
        $user->student_id_type = ($validated['student_id_type'] ?? null) ?: null;
        $user->student_id_number = ($validated['student_id_number'] ?? null) ?: null;
        $user->affiliation_status = $validated['affiliation_status'];
        $user->email_verified_at = $emailVerified ? ($user->email_verified_at ?: now()) : null;

        if ($validated['affiliation_status'] === 'verified') {
            if ($user->affiliation_name) {
                $template = ($this->resolveAffiliationTemplateAction)(
                    $actor,
                    null,
                    $user->affiliation_type,
                    $user->affiliation_name
                );
                $user->affiliation_template_id = $template->id;
                $user->affiliation_type = $template->affiliation_type;
                $user->affiliation_name = $template->affiliation_name;
            }

            $user->affiliation_verified_at = ($validated['affiliation_verified_at'] ?? null)
                ? Carbon::parse($validated['affiliation_verified_at'])
                : ($user->affiliation_verified_at ?: now());
            $user->affiliation_verified_by = ($validated['affiliation_verified_by'] ?? null) ?: $actor->id;
        } else {
            $user->affiliation_verified_at = null;
            $user->affiliation_verified_by = null;
        }

        $user->save();

        $affiliationChanged = $oldTemplateId !== (int) ($user->affiliation_template_id ?? 0)
            || $oldAffiliationType !== trim((string) ($user->affiliation_type ?? ''))
            || $oldAffiliationName !== trim((string) ($user->affiliation_name ?? ''));
        $affiliationStatusChanged = $oldAffiliationStatus !== $user->affiliation_status;

        if ($oldAdminLevel === User::ADMIN_LEVEL_ADMIN && ($affiliationChanged || $affiliationStatusChanged)) {
            if ($user->affiliation_status === 'verified' && $user->isActiveAccount()) {
                AdminAssignment::query()
                    ->where('user_id', $user->id)
                    ->where('status', 'active')
                    ->where(function ($query) use ($user): void {
                        $query->where('affiliation_template_id', '!=', $user->affiliation_template_id)
                            ->orWhereNull('affiliation_template_id')
                            ->orWhere('affiliation_name', '!=', $user->affiliation_name);
                    })
                    ->update([
                        'status' => 'revoked',
                        'revoked_by' => $actor->id,
                        'revoked_at' => now(),
                        'revoke_reason' => 'Afiliasi admin dipindahkan.',
                        'updated_at' => now(),
                    ]);
            } else {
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
            action: 'detail_update',
            targetUser: $user,
            before: $before,
            after: ($this->captureUserSnapshotAction)($user)
        );
    }
}
