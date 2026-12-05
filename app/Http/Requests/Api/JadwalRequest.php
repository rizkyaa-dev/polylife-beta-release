<?php

namespace App\Http\Requests\Api;

use App\Services\Jadwal\KuliahScheduleService;
use App\Support\Validation\WorkspacePayloadLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

abstract class JadwalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:180'],
            'type' => ['required', 'string', 'in:kuliah,tugas,ujian,rapat,personal'],
            'start_at' => ['required', 'date', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31 23:59:59'],
            'end_at' => ['required', 'date', 'after:start_at', 'before_or_equal:2100-12-31 23:59:59'],
            'location' => ['nullable', 'string', 'max:180'],
            'notes' => WorkspacePayloadLimits::mysqlTextRules(),
            'completed' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->hasAny(['start_at', 'end_at'])) {
                return;
            }

            $startAt = $this->input('start_at');
            $endAt = $this->input('end_at');

            if (! filled($startAt) || ! filled($endAt)) {
                return;
            }

            $span = Carbon::parse((string) $startAt)->startOfDay()
                ->diffInDays(Carbon::parse((string) $endAt)->startOfDay());

            if ($span > KuliahScheduleService::MAX_SCHEDULE_SPAN_DAYS) {
                $validator->errors()->add(
                    'end_at',
                    'Rentang tanggal jadwal maksimal '.KuliahScheduleService::MAX_SCHEDULE_SPAN_DAYS.' hari.'
                );
            }
        });
    }
}
