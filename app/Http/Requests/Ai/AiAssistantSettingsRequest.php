<?php

namespace App\Http\Requests\Ai;

use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Exceptions\AiEntitlementException;
use App\Services\Ai\Subscription\AiEntitlementGuard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class AiAssistantSettingsRequest extends FormRequest
{
    public function rules(): array
    {
        $presence = $this->isMethod('PATCH') ? ['sometimes', 'required'] : ['required'];

        return [
            'assistant_name' => [...$presence, 'string', 'max:50'],
            'personality_tone' => [...$presence, 'in:friendly_peer,casual,formal,strict_coach'],
            'thinking_effort' => [...$presence, Rule::enum(ThinkingEffort::class)],
            'custom_instructions' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function after(AiEntitlementGuard $guard): array
    {
        return [
            function (Validator $validator) use ($guard): void {
                if ($validator->errors()->isNotEmpty() || ! $this->has('thinking_effort')) {
                    return;
                }

                try {
                    $guard->assertThinkingEffortAllowed(
                        $this->user(),
                        ThinkingEffort::from($this->input('thinking_effort')),
                    );
                } catch (AiEntitlementException $exception) {
                    $validator->errors()->add('thinking_effort', $exception->getMessage());
                }
            },
        ];
    }
}
