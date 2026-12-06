<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ProfileAvatarController extends Controller
{
    public function __invoke(Request $request, User $user): Response
    {
        abort_unless(auth()->id() === $user->id, 403);

        $avatar = $user->profileAvatar;
        abort_if(! $avatar, 404);

        $expectedVersion = (string) (strtotime((string) $avatar->updated_at) ?: '');
        $requestedVersion = trim((string) $request->query('v', ''));
        $cacheControl = ($expectedVersion !== '' && $requestedVersion === $expectedVersion)
            ? 'private, max-age=31536000, immutable'
            : 'private, max-age=3600';

        $etag = '"'.sha1('profile-avatar:'.$avatar->id.':'.$avatar->updated_at.':'.$avatar->size).'"';
        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304)
                ->header('ETag', $etag)
                ->header('Cache-Control', $cacheControl);
        }

        return response($avatar->image)
            ->header('Content-Type', $avatar->mime_type)
            ->header('Content-Length', (string) $avatar->size)
            ->header('ETag', $etag)
            ->header('Cache-Control', $cacheControl);
    }
}
