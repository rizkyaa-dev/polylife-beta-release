<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGuestModeEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('app.guest_mode_enabled', false)) {
            return redirect()->route('landing');
        }

        return $next($request);
    }
}
