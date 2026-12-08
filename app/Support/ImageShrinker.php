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
            $ratio = $maxSide / max($width, $height);
            // Running out of memory cannot be caught, so the room is checked first: the file itself, the opened
            // picture (about 5 bytes a pixel) and the smaller copy. A photo there is no room for stays as it is.
            $needed = (int) (filesize($file) + $width * $height * 5 * (1 + $ratio * $ratio) + 16 * 1024 * 1024);
            if (! self::room($needed)) {
                return false;
            }

            $source = @imagecreatefromstring((string) file_get_contents($file));
            if (! $source) {
                return false;
            }
            $target = imagescale($source, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)), IMG_BICUBIC);
            if (! $target) {
                return false;
            }
            imagesavealpha($target, true);

            unset($source); // the full-size picture is no longer needed

            $temp = $file.'.tmp';
            $saved = match ($type) {
                IMAGETYPE_JPEG => imagejpeg($target, $temp, 84),
                IMAGETYPE_PNG => imagepng($target, $temp, 8),
                default => imagewebp($target, $temp, 84),
            };
            unset($target);

            return $saved && filesize($temp) < filesize($file) ? rename($temp, $file) : (@unlink($temp) && false);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** True when $bytes more fit under the memory limit, raising the limit (to 512 MB at most) when that is what it takes. */
    private static function room(int $bytes): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit <= 0) {
            return true; // no limit
        }
        $wanted = memory_get_usage(true) + $bytes;
        if ($wanted <= $limit) {
            return true;
        }

        return $wanted <= 512 * 1024 * 1024 && @ini_set('memory_limit', '512M') !== false;
    }
}
