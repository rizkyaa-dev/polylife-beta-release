<?php

namespace App\Listeners\Auth;

use App\Models\User;
use App\Services\Security\UserSessionRevocationService;
use Illuminate\Auth\Events\PasswordReset;

class RevokeSessionsOnPasswordReset
{
    public function __construct(
        private readonly UserSessionRevocationService $sessionRevocation
    ) {
    }

    public function handle(PasswordReset $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $this->sessionRevocation->revokeAll($event->user);
    }
}
