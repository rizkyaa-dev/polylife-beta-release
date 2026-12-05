<?php

namespace App\Services\Security;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UserSessionRevocationService
{
    public function revokeAll(User $user, ?string $exceptSessionId = null): void
    {
        $this->deleteDatabaseSessions($user, $exceptSessionId);
        $this->revokeSanctumTokens($user);
    }

    public function syncCurrentWebSessionPasswordHash(Request $request, User $user): void
    {
        $session = $this->resolveSessionStore($request);
        if ($session === null) {
            return;
        }

        $passwordHash = $user->getAuthPassword();
        if (! is_string($passwordHash) || $passwordHash === '') {
            return;
        }

        $guardName = (string) config('auth.defaults.guard', 'web');
        $guard = Auth::guard($guardName);

        try {
            if (method_exists($guard, 'hashPasswordForCookie')) {
                $passwordHash = $guard->hashPasswordForCookie($passwordHash);
            }
        } catch (\BadMethodCallException) {
            // Fall back to raw auth password hash when the guard does not support HMAC hashing.
        }

        $session->put([
            'password_hash_'.$guardName => $passwordHash,
        ]);
    }

    public function resolveSessionId(Request $request): ?string
    {
        $session = $this->resolveSessionStore($request);
        if ($session === null) {
            return null;
        }

        $id = (string) $session->getId();

        return $id !== '' ? $id : null;
    }

    private function resolveSessionStore(Request $request): mixed
    {
        if ($request->hasSession()) {
            return $request->session();
        }

        if (app()->bound('session.store')) {
            return app('session.store');
        }

        return null;
    }

    private function deleteDatabaseSessions(User $user, ?string $exceptSessionId = null): void
    {
        $table = (string) config('session.table', 'sessions');

        if ($table === '' || ! Schema::hasTable($table)) {
            return;
        }

        DB::table($table)
            ->where('user_id', $user->id)
            ->when(
                $exceptSessionId !== null && $exceptSessionId !== '',
                fn ($query) => $query->where('id', '!=', $exceptSessionId)
            )
            ->delete();
    }

    private function revokeSanctumTokens(User $user): void
    {
        if (method_exists($user, 'tokens')) {
            $user->tokens()->delete();
        }
    }
}
