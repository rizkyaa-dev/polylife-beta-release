<?php

namespace App\Services\Ai\Actions;

use App\Actions\Reminder\UpdateReminderAction as CanonicalUpdateReminder;
use App\Models\Reminder;
use App\Models\User;
use App\Rules\AfterWorkspaceNowRule;
use App\Services\Ai\ProposalFreshnessGuard;
use App\Support\Time\WorkspaceClock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

final class UpdateReminderAction implements UserAwareAiWriteAction
{
    public function __construct(
        private readonly CanonicalUpdateReminder $updateReminder,
        private readonly ProposalFreshnessGuard $freshness
    ) {}

    public function toolName(): string
    {
        return 'update_reminder';
    }

    public function validatePayload(array $payload): array
    {
        return $this->validateWithTimezone($payload, null);
    }

    public function validatePayloadForUser(User $user, array $payload): array
    {
        return $this->validateWithTimezone($payload, $user);
    }

    public function execute(User $user, array $payload): Model
    {
        $validated = $this->validatePayloadForUser($user, $payload);
        $reminder = Reminder::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($validated['reminder_id']);
        $this->freshness->assertUnchanged($reminder, $validated['expected_record_hash'], 'Reminder');
        unset($validated['reminder_id'], $validated['expected_record_hash']);

        return ($this->updateReminder)($reminder, (int) $user->id, $validated, $validated);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validateWithTimezone(array $payload, ?User $user): array
    {
        $validated = Validator::make($payload, [
            'reminder_id' => ['required', 'integer'],
            'expected_record_hash' => ProposalFreshnessGuard::validationRules(),
            'reminder_target' => ['required', 'in:todolist,tugas,jadwal,kegiatan'],
            'todolist_id' => ['nullable', 'integer'],
            'tugas_id' => ['nullable', 'integer'],
            'jadwal_id' => ['nullable', 'integer'],
            'kegiatan_id' => ['nullable', 'integer'],
            'waktu_reminder' => ['required', 'date_format:Y-m-d H:i:s'],
            'aktif' => ['required', 'boolean'],
        ])->validate();

        $targetField = $validated['reminder_target'].'_id';
        Validator::make($validated, [$targetField => ['required', 'integer']])->validate();
        if ($validated['aktif']) {
            $tz = app(WorkspaceClock::class)->timezone($user);
            Validator::make($validated, ['waktu_reminder' => [new AfterWorkspaceNowRule($tz)]])->validate();
        }

        return $validated;
    }
}
