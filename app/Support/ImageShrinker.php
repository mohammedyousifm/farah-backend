<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Gallery photos are shown on phones: a photo straight from a camera (often 10 MB and more) is brought down to
 * a size a phone can load quickly. The file keeps its path and format; GIFs and videos are left as they are.
 */
class ImageShrinker
{
    public const MAX_SIDE = 1600;

    /** True when the file was rewritten smaller. Never throws: a photo that cannot be read simply stays as it is. */
    public static function shrink(string $disk, ?string $path, int $maxSide = self::MAX_SIDE): bool
    {
        try {
            if (! $path || ! function_exists('imagecreatefromstring') || ! Storage::disk($disk)->exists($path)) {
                return false;
            }

            $file = Storage::disk($disk)->path($path);
            $info = @getimagesize($file);
            if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
                return false;
            }
            [$width, $height, $type] = $info;
            // Small enough already, or too large to open safely in memory.
            if (max($width, $height) <= $maxSide || $width * $height > 60_000_000) {
                return false;
            }

            $source = @imagecreatefromstring((string) file_get_contents($file));
            if (! $source) {
                return false;
            }
            $ratio = $maxSide / max($width, $height);
            $target = imagescale($source, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)), IMG_BICUBIC);
            if (! $target) {
                return false;
            }
            imagesavealpha($target, true);

            $temp = $file.'.tmp';
            $saved = match ($type) {
                IMAGETYPE_JPEG => imagejpeg($target, $temp, 84),
                IMAGETYPE_PNG => imagepng($target, $temp, 8),
                default => imagewebp($target, $temp, 84),
            };

            return $saved && filesize($temp) < filesize($file) ? rename($temp, $file) : (@unlink($temp) && false);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
