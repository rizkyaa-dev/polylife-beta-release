<?php

namespace App\Actions\Auth;

use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Services\Security\UserSessionRevocationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SecurePasswordUpdateAction
{
    public function __construct(
        private readonly UserSessionRevocationService $sessionRevocation
    ) {
    }

    public function __invoke(User $user, string $currentPassword, string $newPassword): void
    {
        $request = request();
        $webGuard = Auth::guard('web');
        $currentSessionId = $this->sessionRevocation->resolveSessionId($request);
        $isSameWebSession = $currentSessionId !== null
            && $webGuard->check()
            && (int) $webGuard->id() === (int) $user->id;

        $user->forceFill([
            'password' => Hash::make($newPassword),
            'remember_token' => Str::random(60),
        ])->save();

        if ($isSameWebSession) {
            $webGuard->setUser($user);

            if (method_exists($webGuard, 'logoutOtherDevices')) {
                $webGuard->logoutOtherDevices($newPassword);
            }

            $user->refresh();
            $this->sessionRevocation->syncCurrentWebSessionPasswordHash($request, $user);
            $this->sessionRevocation->revokeAll($user, $currentSessionId);
        } else {
            $this->sessionRevocation->revokeAll($user);
        }

        $user->notify(new PasswordChangedNotification(
            ipAddress: $request->ip(),
            userAgent: $request->userAgent()
        ));
    }
}
