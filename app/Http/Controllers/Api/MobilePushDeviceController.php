<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class MobilePushDeviceController
{
    public function __invoke(Request $request): Response
    {
        $session = $request->user()->currentAccessToken();
        abort_unless($session instanceof PersonalAccessToken, 403);

        $value = $request->validate([
            'fid' => ['required', 'string', 'max:128', 'regex:/\A[A-Za-z0-9_\-]+\z/'],
        ])['fid'];
        $hash = hash('sha256', $value);

        DB::transaction(function () use ($session, $value, $hash): void {
            abort_unless(PersonalAccessToken::query()->lockForUpdate()->find($session->id), 401);
            $devices = DB::table('mobile_push_devices');
            // A renewed login takes ownership of the installation's current token.
            (clone $devices)->where('access_token_id', $session->id)
                ->where('installation_hash', '!=', $hash)->delete();
            $devices->upsert([[
                'access_token_id' => $session->id,
                'installation_hash' => $hash,
                'installation_id' => encrypt($value),
                'updated_at' => now(),
            ]], ['installation_hash'], ['access_token_id', 'installation_id', 'updated_at']);
        }, 3);

        return response()->noContent();
    }
}
