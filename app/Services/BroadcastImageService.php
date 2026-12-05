<?php

namespace App\Services;

use App\Support\Security\BroadcastMediaPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BroadcastImageService
{
    public const PRIVATE_DISK = 'local';
    public const LEGACY_PUBLIC_DISK = 'public';
    public const MAX_SOURCE_DIMENSION = 4096;
    public const MAX_SOURCE_PIXELS = 16777216; // 4096 * 4096
    private const STORAGE_DIR = 'broadcasts';
    private const SCALE_FACTOR = 0.85; // reduce resolution by 15%
    private const QUALITY = 75;
    private const ACCEPTED_UPLOAD_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'avif'];
    private const ACCEPTED_UPLOAD_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'image/bmp',
        'image/x-ms-bmp',
        'image/avif',
    ];

    public function storeOptimized(UploadedFile $file): string
    {
        $mime = strtolower((string) ($file->getMimeType() ?: ''));
        $realPath = $file->getRealPath();

        if ($realPath === false || ! is_file($realPath)) {
            $this->invalidBroadcastImage('File gambar broadcast tidak valid atau rusak.');
        }

        $imageInfo = @getimagesize($realPath);
        if (is_array($imageInfo)) {
            [$width, $height] = $imageInfo;
            if (
                $width <= 0
                || $height <= 0
                || $width > self::MAX_SOURCE_DIMENSION
                || $height > self::MAX_SOURCE_DIMENSION
                || ($width * $height) > self::MAX_SOURCE_PIXELS
            ) {
                $this->invalidBroadcastImage('Resolusi gambar broadcast terlalu besar atau tidak valid (maksimal 4096 x 4096 piksel).');
            }
        }

        if (! $this->isSupportedMime($mime) || ! is_array($imageInfo)) {
            $this->invalidBroadcastImage('File gambar broadcast tidak valid atau rusak.');
        }

        $source = null;
        $canvas = null;

        try {
            $source = $this->createSourceImage($realPath, $mime);
            if (! $source) {
                $this->invalidBroadcastImage('File gambar broadcast tidak valid atau rusak.');
            }

            $source = $this->fixOrientationIfNeeded($source, $realPath, $mime);
            $canvas = $this->resizeImage($source);
            if (! $canvas) {
                $this->invalidBroadcastImage('File gambar broadcast tidak valid atau rusak.');
            }

            [$binary, $extension] = $this->encodeImage($canvas);
            if ($binary === null || $extension === null) {
                $this->invalidBroadcastImage('File gambar broadcast gagal diproses.');
            }

            $optimizedPath = $this->buildPath($extension);
            $stored = Storage::disk(self::PRIVATE_DISK)->put($optimizedPath, $binary, ['visibility' => 'private']);
            if (! $stored) {
                $this->invalidBroadcastImage('File gambar broadcast gagal disimpan.');
            }

            return $optimizedPath;
        } finally {
            $this->destroyImage($canvas);
            $this->destroyImage($source);
        }
    }

    public function delete(?string $path): void
    {
        $canonicalPath = BroadcastMediaPath::canonicalizeStoredPath($path);
        if ($canonicalPath === null) {
            return;
        }

        Storage::disk(self::PRIVATE_DISK)->delete($canonicalPath);
        Storage::disk(self::LEGACY_PUBLIC_DISK)->delete($canonicalPath);
    }

    /**
     * @return array{disk: string, path: string}|null
     */
    public function resolveDiskAndPath(string $canonicalPath): ?array
    {
        $servedPath = $this->resolveServingPath($canonicalPath);

        if (Storage::disk(self::PRIVATE_DISK)->exists($servedPath)) {
            return [
                'disk' => self::PRIVATE_DISK,
                'path' => $servedPath,
            ];
        }

        if (Storage::disk(self::LEGACY_PUBLIC_DISK)->exists($servedPath)) {
            return [
                'disk' => self::LEGACY_PUBLIC_DISK,
                'path' => $servedPath,
            ];
        }

        return null;
    }

    public function resolveServingPath(string $path): string
    {
        return $path;
    }

    private function buildPath(string $extension): string
    {
        return sprintf(
            '%s/%s/%s.%s',
            self::STORAGE_DIR,
            now()->format('Y/m'),
            Str::uuid(),
            $extension
        );
    }

    private function isSupportedMime(string $mime): bool
    {
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            return true;
        }

        if (in_array($mime, ['image/bmp', 'image/x-ms-bmp'], true)) {
            return function_exists('imagecreatefrombmp');
        }

        if ($mime === 'image/avif') {
            return function_exists('imagecreatefromavif');
        }

        return false;
    }

    private function invalidBroadcastImage(string $message): never
    {
        throw ValidationException::withMessages([
            'image' => [$message],
        ]);
    }

    public static function supportsUpload(UploadedFile $file): bool
    {
        $mime = strtolower((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: ''));
        $extension = strtolower((string) ($file->guessExtension() ?: $file->extension() ?: $file->getClientOriginalExtension() ?: ''));

        if ($mime !== '' && in_array($mime, self::ACCEPTED_UPLOAD_MIME_TYPES, true)) {
            return true;
        }

        return $extension !== '' && in_array($extension, self::ACCEPTED_UPLOAD_EXTENSIONS, true);
    }

    /**
     * @return list<string>
     */
    public static function acceptedUploadExtensions(): array
    {
        return self::ACCEPTED_UPLOAD_EXTENSIONS;
    }

    public static function supportedFormatsLabel(): string
    {
        return 'JPG, PNG, WEBP, GIF, BMP, atau AVIF';
    }

    private function createSourceImage(string $path, string $mime)
    {
        return match ($mime) {
            'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : false,
            'image/png' => function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : false,
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            'image/gif' => function_exists('imagecreatefromgif') ? @imagecreatefromgif($path) : false,
            'image/bmp', 'image/x-ms-bmp' => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : false,
            'image/avif' => function_exists('imagecreatefromavif') ? @imagecreatefromavif($path) : false,
            default => false,
        };
    }

    private function fixOrientationIfNeeded($image, string $path, string $mime)
    {
        if ($mime !== 'image/jpeg' || ! function_exists('exif_read_data') || ! function_exists('imagerotate')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $orientation = (int) ($exif['Orientation'] ?? 1);

        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = @imagerotate($image, $angle, 0);
        if (! $rotated) {
            return $image;
        }

        $this->destroyImage($image);

        return $rotated;
    }

    private function resizeImage($source)
    {
        $width = imagesx($source);
        $height = imagesy($source);

        if ($width <= 0 || $height <= 0) {
            return false;
        }

        $newWidth = max(1, (int) floor($width * self::SCALE_FACTOR));
        $newHeight = max(1, (int) floor($height * self::SCALE_FACTOR));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        if (! $canvas) {
            return false;
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $canvas;
    }

    private function encodeImage($canvas): array
    {
        if (function_exists('imagewebp')) {
            ob_start();
            $ok = imagewebp($canvas, null, self::QUALITY);
            $binary = ob_get_clean();

            if ($ok && $binary !== false && $binary !== '') {
                return [$binary, 'webp'];
            }
        }

        if (function_exists('imagejpeg')) {
            ob_start();
            $ok = imagejpeg($canvas, null, 85);
            $binary = ob_get_clean();

            if ($ok && $binary !== false && $binary !== '') {
                return [$binary, 'jpg'];
            }
        }

        return [null, null];
    }

    private function destroyImage($image): void
    {
        if ($image instanceof \GdImage || is_resource($image)) {
            imagedestroy($image);
        }
    }
}
