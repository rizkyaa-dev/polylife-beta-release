<?php

namespace App\Http\Requests\Keuangan;

use App\Support\Validation\WorkspacePayloadLimits;
use Illuminate\Foundation\Http\FormRequest;

abstract class KeuanganRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'jenis' => ['required', 'in:pemasukan,pengeluaran'],
            'kategori' => WorkspacePayloadLimits::keuanganKategoriRules(),
            'deskripsi' => WorkspacePayloadLimits::mysqlTextRules(),
            'nominal' => WorkspacePayloadLimits::keuanganNominalRules(),
            'tanggal' => ['required', 'date'],
        ];
    }
}
