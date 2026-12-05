<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\AuthController;
use App\Models\AffiliationBroadcast;
use App\Models\User;
use App\Services\BroadcastImageService;
use App\Support\Security\BroadcastMediaPath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BroadcastImageController extends Controller
{
    public function __construct(
        private readonly BroadcastImageService $broadcastImageService
    ) {
    }

    public function __invoke(Request $request, string $path): StreamedResponse
    {
        $canonicalPath = BroadcastMediaPath::canonicalizeForRequest($path);
        abort_if($canonicalPath === null, 404);
        abort_unless(Schema::hasTable('affiliation_broadcasts'), 404);

        $matchingBroadcasts = AffiliationBroadcast::query()
            ->whereIn('image_path', BroadcastMediaPath::lookupVariants($canonicalPath))
            ->get(['id', 'created_by', 'image_path', 'status', 'published_at', 'target_mode'])
            ->filter(fn (AffiliationBroadcast $broadcast): bool => BroadcastMediaPath::canonicalizeStoredPath($broadcast->image_path) === $canonicalPath)
            ->values();

        if ($matchingBroadcasts->isEmpty()) {
            abort(404);
        }

        $isPublicGlobal = $matchingBroadcasts->contains(
            fn (AffiliationBroadcast $broadcast): bool => $broadcast->isPublished()
                && $broadcast->published_at !== null
                && $broadcast->published_at->lte(now())
                && $broadcast->target_mode === AffiliationBroadcast::TARGET_MODE_GLOBAL
        );

        $headers = [
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if (! $isPublicGlobal) {
            $user = $this->resolveAuthenticatedUser($request);
            if ($user === null || ! $user->isActiveAccount()) {
                abort(404);
            }

            $canView = $user->canAccessSuperAdminPanel()
                || ($user->canAccessAdminPanel() && $matchingBroadcasts->contains(
                    fn (AffiliationBroadcast $broadcast): bool => (int) $broadcast->created_by === (int) $user->id
                ))
                || AffiliationBroadcast::query()
                    ->whereKey($matchingBroadcasts->modelKeys())
                    ->visibleToUser($user)
                    ->exists();

            if (! $canView) {
                abort(404);
            }

            $headers = [
                'Cache-Control' => 'private, max-age=3600',
                'Vary' => 'Cookie, Authorization',
                'X-Content-Type-Options' => 'nosniff',
            ];
        }

        $resolved = $this->broadcastImageService->resolveDiskAndPath($canonicalPath);
        abort_if($resolved === null, 404);

        return Storage::disk($resolved['disk'])->response($resolved['path'], null, $headers);
    }

    private function resolveAuthenticatedUser(Request $request): ?User
    {
        $webUser = $request->user();
        if ($webUser instanceof User) {
            return $webUser;
        }

        $sanctumUser = $request->user('sanctum');
        if (! $sanctumUser instanceof User) {
            return null;
        }

        $token = $sanctumUser->currentAccessToken();
        if ($token !== null && ! $sanctumUser->tokenCan(AuthController::MOBILE_API_ABILITY)) {
            return null;
        }

        return $sanctumUser;
    }
}
