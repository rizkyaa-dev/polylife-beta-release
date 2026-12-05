<?php

namespace App\Services\Ai\Actions;

use App\Actions\Tugas\SaveTugasAction;
use App\Models\User;
use App\Rules\AfterWorkspaceNowRule;
use App\Support\Time\WorkspaceClock;
use App\Support\Validation\WorkspacePayloadLimits;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class CreateTugasAction implements UserAwareAiWriteAction
{
    public function __construct(private readonly SaveTugasAction $saveTugas) {}

    public function toolName(): string
    {
        return 'create_tugas';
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
        if (isset($validated['matkul_id'])) {
            Validator::make($validated, [
                'matkul_id' => [Rule::exists('matkuls', 'id')->where('user_id', $user->id)],
            ])->validate();
        }

        return ($this->saveTugas)(null, (int) $user->id, $validated, false);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validateWithTimezone(array $payload, ?User $user): array
    {
        $tz = app(WorkspaceClock::class)->timezone($user);

        return Validator::make($payload, [
            'nama_tugas' => ['required', 'string', 'max:150'],
            'deskripsi' => WorkspacePayloadLimits::mysqlTextRules(),
            'deadline' => ['required', 'date_format:Y-m-d H:i:s', new AfterWorkspaceNowRule($tz)],
            'status_selesai' => ['required', 'boolean'],
            'matkul_id' => ['nullable', 'integer'],
        ])->validate();
    }
}
