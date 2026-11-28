<?php

namespace App\Http\Controllers;

use App\Models\AffiliationBroadcast;
use App\Services\BroadcastImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BroadcastImageController extends Controller
{
    public function __construct(
        private readonly BroadcastImageService $broadcastImageService
    ) {
    }

    public function __invoke(Request $request, string $path): StreamedResponse
    {
        $normalizedPath = str_replace('\\', '/', ltrim($path, '/'));

        if (
            $normalizedPath === ''
            || Str::contains($normalizedPath, ['../', '..\\'])
            || ! Str::startsWith($normalizedPath, 'broadcasts/')
            || Str::startsWith($normalizedPath, 'broadcasts/__normalized/')
        ) {
            abort(404);
        }

        $disk = Storage::disk('public');
        $servedPath = $this->broadcastImageService->resolveServingPath($normalizedPath);

        if (! $disk->exists($servedPath)) {
            abort(404);
        }

        $cacheControl = 'public, max-age=86400';

        if (Schema::hasTable('affiliation_broadcasts')) {
            $matchingBroadcasts = AffiliationBroadcast::query()
                ->whereIn('image_path', [
                    $normalizedPath,
                    'storage/'.$normalizedPath,
                    '/storage/'.$normalizedPath,
                ])
                ->get(['id', 'created_by', 'status', 'published_at', 'target_mode']);

            if ($matchingBroadcasts->isNotEmpty()) {
                $isPublicGlobal = $matchingBroadcasts->contains(
                    fn (AffiliationBroadcast $broadcast): bool => $broadcast->isPublished()
                        && $broadcast->published_at !== null
                        && $broadcast->published_at->lte(now())
                        && $broadcast->target_mode === AffiliationBroadcast::TARGET_MODE_GLOBAL
                );

                if (! $isPublicGlobal) {
                    $user = $request->user();
                    if (! $user) {
                        abort(404);
                    }

                    $canView = $user->isSuperAdmin()
                        || $matchingBroadcasts->contains(
                            fn (AffiliationBroadcast $broadcast): bool => (int) $broadcast->created_by === (int) $user->id
                        )
                        || AffiliationBroadcast::query()
                            ->whereKey($matchingBroadcasts->modelKeys())
                            ->visibleToUser($user)
                            ->exists();

                    if (! $canView) {
                        abort(404);
                    }

                    $cacheControl = 'private, max-age=3600';
                }
            }
        }

        return $disk->response($servedPath, null, [
            'Cache-Control' => $cacheControl,
        ]);
    }
}
