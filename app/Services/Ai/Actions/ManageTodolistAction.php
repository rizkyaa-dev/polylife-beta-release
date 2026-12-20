<?php

namespace App\Services\Ai\Actions;

use App\Models\Todolist;
use App\Models\User;
use App\Services\Ai\ProposalFreshnessGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ManageTodolistAction implements AiWriteAction
{
    public function __construct(private readonly ProposalFreshnessGuard $freshness) {}

    public function toolName(): string
    {
        return 'manage_todolist';
    }

    public function validatePayload(array $payload): array
    {
        return Validator::make($payload, [
            'expected_record_hash' => ProposalFreshnessGuard::validationRules(),
            'todolist_id' => ['required', 'integer'],
            'operation' => ['required', 'in:complete,reopen,rename'],
            'new_name' => ['nullable', 'required_if:operation,rename', 'string', 'max:150'],
        ])->validate();
    }

    public function execute(User $user, array $payload): Model
    {
        $validated = $this->validatePayload($payload);
        $todo = Todolist::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($validated['todolist_id']);
        $this->freshness->assertUnchanged($todo, $validated['expected_record_hash'], 'Todolist');

        match ($validated['operation']) {
            'complete' => $todo->update(['status' => true]),
            'reopen' => $todo->update(['status' => false]),
            'rename' => $todo->update(['nama_item' => trim($validated['new_name'])]),
        };
        if ($validated['operation'] === 'complete') {
            $todo->reminders()->where('aktif', true)->update([
                'aktif' => false,
                'server_version' => DB::raw('COALESCE(server_version, 1) + 1'),
                'updated_at' => now(),
            ]);
        }

        return $todo->fresh();
    }
}
