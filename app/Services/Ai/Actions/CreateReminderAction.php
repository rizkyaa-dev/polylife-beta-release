<?php

namespace App\Services\Ai\Actions;

use App\Actions\Reminder\StoreReminderAction;
use App\Models\User;
use App\Rules\AfterWorkspaceNowRule;
use App\Support\Time\WorkspaceClock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

final class CreateReminderAction implements UserAwareAiWriteAction
{
    public function __construct(private readonly StoreReminderAction $storeReminder) {}

    public function toolName(): string
    {
        return 'create_reminder';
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

        return ($this->storeReminder)((int) $user->id, $validated, $validated);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validateWithTimezone(array $payload, ?User $user): array
    {
        $tz = app(WorkspaceClock::class)->timezone($user);

        return Validator::make($payload, [
            'reminder_target' => ['required', 'in:todolist,tugas,jadwal,kegiatan'],
            'todolist_id' => ['nullable', 'integer'],
            'tugas_id' => ['nullable', 'integer'],
            'jadwal_id' => ['nullable', 'integer'],
            'kegiatan_id' => ['nullable', 'integer'],
            'waktu_reminder' => ['required', 'date_format:Y-m-d H:i:s', new AfterWorkspaceNowRule($tz)],
            'aktif' => ['required', 'boolean'],
        ])->validate();
    }
}
