<?php

namespace App\Http\Controllers;

use App\Models\AffiliationBroadcast;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PengumumanCreatorAvatarController extends Controller
{
    public function __invoke(Request $request, User $user): Response
    {
        $viewer = $request->user();

        $canViewCreator = $viewer && $viewer->isActiveAccount() && (
            (int) $viewer->id === (int) $user->id
            || AffiliationBroadcast::query()
                ->where('created_by', $user->id)
                ->visibleToUser($viewer)
                ->exists()
        );

        abort_unless($canViewCreator, 404);

        $avatar = $user->profileAvatar;
        abort_if(! $avatar, 404);

        $etag = '"'.sha1('creator-avatar:'.$avatar->id.':'.$avatar->updated_at.':'.$avatar->size).'"';
        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304)
                ->header('ETag', $etag)
                ->header('Cache-Control', 'private, max-age=3600');
        }

        return response($avatar->image)
            ->header('Content-Type', $avatar->mime_type)
            ->header('Content-Length', (string) $avatar->size)
            ->header('ETag', $etag)
            ->header('Cache-Control', 'private, max-age=3600');
    }
}
