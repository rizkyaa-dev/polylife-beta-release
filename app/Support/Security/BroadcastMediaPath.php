<?php

namespace App\Support\Security;

use Illuminate\Support\Str;
use League\Flysystem\WhitespacePathNormalizer;

final class BroadcastMediaPath
{
    /**
     * Canonicalize an incoming broadcast media route path and reject any
     * non-canonical, traversal, dot-segment, whitespace, or internal path.
     */
    public static function canonicalizeForRequest(string $rawPath): ?string
    {
        if (
            $rawPath === ''
            || str_contains($rawPath, '\\')
            || str_contains($rawPath, "\0")
            || preg_match('/[\x00-\x1F\x7F]/', $rawPath) === 1
            || preg_match('/[\p{C}\s]/u', $rawPath) === 1
            || str_starts_with($rawPath, '/')
            || str_ends_with($rawPath, '/')
        ) {
            return null;
        }

        $segments = explode('/', $rawPath);

        if (count($segments) < 2 || $segments[0] !== 'broadcasts') {
            return null;
        }

        if (strtolower($segments[1]) === '__normalized') {
            return null;
        }

        foreach (array_slice($segments, 1) as $segment) {
            if (
                $segment === ''
                || $segment === '.'
                || $segment === '..'
                || str_contains($segment, '..')
                || str_ends_with($segment, '.')
                || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $segment) !== 1
            ) {
                return null;
            }
        }

        try {
            $flysystemNormalized = (new WhitespacePathNormalizer)->normalizePath($rawPath);
        } catch (\Throwable) {
            return null;
        }

        return $flysystemNormalized === $rawPath ? $rawPath : null;
    }

    /**
     * Canonicalize a persisted broadcast image path from DB/model input.
     */
    public static function canonicalizeStoredPath(?string $storedPath): ?string
    {
        $trimmed = trim((string) ($storedPath ?? ''));
        if ($trimmed === '') {
            return null;
        }

        if (Str::startsWith($trimmed, '/storage/')) {
            $candidate = Str::after($trimmed, '/storage/');
        } elseif (Str::startsWith($trimmed, 'storage/')) {
            $candidate = Str::after($trimmed, 'storage/');
        } else {
            $candidate = ltrim($trimmed, '/');
        }

        return self::canonicalizeForRequest($candidate);
    }

    /**
     * @return list<string>
     */
    public static function lookupVariants(string $canonicalPath): array
    {
        return [
            $canonicalPath,
            'storage/'.$canonicalPath,
            '/storage/'.$canonicalPath,
        ];
    }
}
