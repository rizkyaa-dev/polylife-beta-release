<?php

namespace App\Services\Ai\Actions;

use App\Actions\Keuangan\SaveKeuanganAction;
use App\Models\User;
use App\Support\Validation\WorkspacePayloadLimits;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

class CreateKeuanganAction implements AiWriteAction
{
    public function __construct(
        private readonly SaveKeuanganAction $saveKeuangan
    ) {}

    public function toolName(): string
    {
        return 'create_keuangan';
    }

    public function validatePayload(array $payload): array
    {
        return Validator::make($payload, [
            'jenis' => ['required', 'in:pemasukan,pengeluaran'],
            'kategori' => WorkspacePayloadLimits::keuanganKategoriRules(),
            'nominal' => WorkspacePayloadLimits::keuanganNominalRules(),
            'tanggal' => ['required', 'date'],
            'deskripsi' => WorkspacePayloadLimits::mysqlTextRules(),
        ])->validate();
    }

    public function execute(User $user, array $payload): Model
    {
        $validated = $this->validatePayload($payload);

        return ($this->saveKeuangan)(null, (int) $user->id, $validated);
    }
}
