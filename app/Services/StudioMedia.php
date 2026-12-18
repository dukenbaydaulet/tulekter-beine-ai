<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Material media lives either on PixVerse (stored as its HTTPS URL) or, for older files, on the local disk.
 */
class StudioMedia
{
    /**
     * File types the PixVerse asset library accepts.
     */
    public const HOSTABLE = ['jpg', 'jpeg', 'png', 'webp', 'mp4', 'mov'];

    public static function isRemote(?string $value): bool
    {
        return is_string($value) && str_starts_with($value, 'https://');
    }

    /**
     * Something ffmpeg, getimagesize or the PixVerse CLI can read: the URL itself, or the local file path.
     */
    public static function locate(string $value): string
    {
        return self::isRemote($value) ? $value : Storage::disk('local')->path($value);
    }

    public static function exists(?string $value): bool
    {
        return self::isRemote($value) || ($value && Storage::disk('local')->exists($value));
    }

    /**
     * Upload a local file to the PixVerse asset library.
     *
     * @return array{id: string, url: string}
     */
    public function upload(string $path, ?string $extension = null, ?string $token = null): array
    {
        $extension = strtolower((string) $extension);
        $copy = null;
        if ($extension !== '' && strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== $extension) {
            $copy = sys_get_temp_dir().'/studio-upload-'.bin2hex(random_bytes(8)).'.'.$extension;
            File::copy($path, $copy);
        }
        try {
            $process = StudioPhoto::pixverse(['asset', 'upload', $copy ?? $path, '--json'], $token);
            $process->setTimeout(300)->run();
        } finally {
            if ($copy) {
                File::delete($copy);
            }
        }
        $result = json_decode($process->getOutput(), true) ?: [];
        if (! $process->isSuccessful() || ! self::isRemote($result['url'] ?? null)) {
            throw new RuntimeException('PixVerse upload failed: '.trim($result['error'] ?? $process->getErrorOutput()));
        }

        return ['id' => (string) ($result['asset_id'] ?? $result['id'] ?? ''), 'url' => $result['url']];
    }
}
