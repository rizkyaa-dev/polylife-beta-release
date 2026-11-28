<?php

namespace App\Services\Ai\Actions;

use App\Actions\Jadwal\UpdateJadwalAction as CanonicalUpdateJadwal;
use App\Models\Jadwal;
use App\Models\User;
use App\Services\Ai\ProposalFreshnessGuard;
use App\Services\Jadwal\KuliahScheduleService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as LaravelValidator;

final class UpdateJadwalAction implements AiWriteAction
{
    public function __construct(
        private readonly CanonicalUpdateJadwal $updateJadwal,
        private readonly ProposalFreshnessGuard $freshness
    ) {}

    public function toolName(): string
    {
        return 'update_jadwal';
    }

    public function validatePayload(array $payload): array
    {
        $validator = Validator::make($payload, [
            'jadwal_id' => ['required', 'integer'],
            'expected_record_hash' => ProposalFreshnessGuard::validationRules(),
            'jenis' => ['required', Rule::in(['kuliah', 'libur', 'uts', 'uas', 'lomba', 'lainnya'])],
            'tanggal_mulai' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'tanggal_selesai' => ['required', 'date_format:Y-m-d', 'after_or_equal:tanggal_mulai', 'before_or_equal:2100-12-31'],
            'semester' => ['nullable', 'integer', 'between:1,14'],
            'catatan_tambahan' => ['nullable', 'string', 'max:500'],
            'title' => ['nullable', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:255'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i', 'after:start_time'],
            'is_completed' => ['required', 'boolean'],
            'matkul_ids' => ['present', 'array'],
            'matkul_ids.*' => ['integer'],
        ]);

        $validator->after(function (LaravelValidator $validator) use ($payload): void {
            if ($validator->errors()->hasAny(['tanggal_mulai', 'tanggal_selesai'])) {
                return;
            }

            $span = Carbon::parse($payload['tanggal_mulai'])->startOfDay()
                ->diffInDays(Carbon::parse($payload['tanggal_selesai'])->startOfDay());

            if ($span > KuliahScheduleService::MAX_SCHEDULE_SPAN_DAYS) {
                $validator->errors()->add('tanggal_selesai', 'Rentang tanggal jadwal maksimal '.KuliahScheduleService::MAX_SCHEDULE_SPAN_DAYS.' hari.');
            }
        });

        return $validator->validate();
    }

    public function execute(User $user, array $payload): Model
    {
        $validated = $this->validatePayload($payload);
        $schedule = Jadwal::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($validated['jadwal_id']);
        $this->freshness->assertUnchanged($schedule, $validated['expected_record_hash'], 'Jadwal');

        $matkulIds = $validated['matkul_ids'];
        if (! empty($matkulIds)) {
            Validator::make(['matkul_ids' => $matkulIds], [
                'matkul_ids.*' => [Rule::exists('matkuls', 'id')->where('user_id', $user->id)],
            ])->validate();
        }

        unset($validated['jadwal_id'], $validated['expected_record_hash'], $validated['matkul_ids']);

        return ($this->updateJadwal)($schedule, $validated, $matkulIds, false, []);
    }
}
