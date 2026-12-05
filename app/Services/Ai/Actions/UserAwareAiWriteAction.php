<?php

namespace App\Services\Ai\Actions;

use App\Models\User;

interface UserAwareAiWriteAction extends AiWriteAction
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function validatePayloadForUser(User $user, array $payload): array;
}
