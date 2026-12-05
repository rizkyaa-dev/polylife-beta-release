<?php

namespace App\Http\Requests\Jadwal;

use App\Services\Jadwal\KuliahScheduleService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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
            'jenis' => ['required', Rule::in(['kuliah', 'libur', 'uts', 'uas', 'lomba', 'lainnya'])],
            'tanggal_mulai' => ['required', 'date', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'tanggal_selesai' => ['required', 'date', 'after_or_equal:tanggal_mulai', 'before_or_equal:2100-12-31'],
            'semester' => ['nullable', 'integer', 'min:1', 'max:14'],
            'catatan_tambahan' => ['nullable', 'string', 'max:500'],
            'matkul_ids' => ['nullable', 'array'],
            'matkul_ids.*' => [
                'nullable',
                Rule::exists('matkuls', 'id')->where(fn ($query) => $query->where('user_id', $this->user()->id)),
            ],
            'matkul_create' => ['nullable', 'boolean'],
            'matkul_nama' => [Rule::requiredIf(fn () => $this->boolean('matkul_create')), 'nullable', 'string', 'max:120'],
            'matkul_kode' => ['nullable', 'string', 'max:20'],
            'matkul_semester' => ['nullable', 'integer', 'min:1', 'max:14'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->hasAny(['tanggal_mulai', 'tanggal_selesai'])) {
                return;
            }

            $startDate = $this->input('tanggal_mulai');
            $endDate = $this->input('tanggal_selesai');

            if (! filled($startDate) || ! filled($endDate)) {
                return;
            }

            $span = Carbon::parse((string) $startDate)->startOfDay()
                ->diffInDays(Carbon::parse((string) $endDate)->startOfDay());

            if ($span > KuliahScheduleService::MAX_SCHEDULE_SPAN_DAYS) {
                $validator->errors()->add(
                    'tanggal_selesai',
                    'Rentang tanggal jadwal maksimal '.KuliahScheduleService::MAX_SCHEDULE_SPAN_DAYS.' hari.'
                );
            }
        });

        $validator->after(function (Validator $validator): void {
            if (! $this->boolean('matkul_create')) {
                return;
            }

            $kode = trim((string) $this->input('matkul_kode', ''));
            if ($kode === '' || ! $this->user()) {
                return;
            }

            $exists = DB::table('matkuls')
                ->where('user_id', $this->user()->id)
                ->whereRaw('LOWER(kode) = ?', [Str::lower($kode)])
                ->exists();

            if ($exists) {
                $validator->errors()->add('matkul_kode', 'Kode mata kuliah sudah digunakan.');
            }
        });
    }

    public function jadwalData(): array
    {
        return collect($this->validated())->except([
            'matkul_ids',
            'matkul_create',
            'matkul_kode',
            'matkul_nama',
            'matkul_semester',
        ])->toArray();
    }

    public function selectedMatkulIds(): array
    {
        return $this->validated('matkul_ids', []);
    }

    public function shouldCreateMatkul(): bool
    {
        return (bool) $this->validated('matkul_create', false);
    }

    public function matkulFields(): array
    {
        return collect($this->validated())
            ->only(['matkul_kode', 'matkul_nama', 'matkul_semester'])
            ->toArray();
    }
}
