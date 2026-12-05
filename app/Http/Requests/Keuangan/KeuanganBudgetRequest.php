<?php

namespace App\Http\Requests\Keuangan;

use App\Support\Validation\WorkspacePayloadLimits;
use Illuminate\Foundation\Http\FormRequest;

class KeuanganBudgetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'kategori' => WorkspacePayloadLimits::keuanganKategoriRules(),
            'nominal_limit' => WorkspacePayloadLimits::keuanganBudgetLimitRules(),
            'bulan' => ['required', 'integer', 'between:1,12'],
            'tahun' => ['required', 'integer', 'min:2000', 'max:2100'],
        ];
    }

    public function messages(): array
    {
        return [
            'kategori.required' => 'Pilih atau masukkan nama pos kategori anggaran.',
            'nominal_limit.required' => 'Nominal plafon anggaran harus diisi.',
            'nominal_limit.min' => 'Nominal plafon anggaran minimal Rp 1.000.',
            'bulan.between' => 'Bulan tidak valid.',
            'tahun.required' => 'Tahun anggaran harus diisi.',
        ];
    }
}
