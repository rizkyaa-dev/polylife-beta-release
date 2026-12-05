<?php

namespace App\Http\Requests\Catatan;

use App\Support\Validation\WorkspacePayloadLimits;
use Illuminate\Foundation\Http\FormRequest;

abstract class CatatanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'judul' => ['required', 'string', 'max:150'],
            'isi' => WorkspacePayloadLimits::catatanIsiRules(),
            'tanggal' => ['required', 'date'],
            'show_preview' => ['nullable', 'boolean'],
        ];
    }
}
