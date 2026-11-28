<?php

namespace App\Http\Requests\Api;

use App\Models\User;
use App\Support\Security\EmailValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules;

class RegisterRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'email' => is_string($this->input('email')) ? strtolower(trim($this->input('email'), " \t")) : $this->input('email'),
        ]);
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => EmailValidation::rules(lowercase: true, extraRules: ['unique:'.User::class]),
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
        ];
    }
}
