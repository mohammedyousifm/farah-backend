<?php

namespace App\Console\Commands;

use App\Models\Venue;
use App\Models\VenueMedia;
use App\Support\ImageShrinker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One-off for photos uploaded before uploads were shrunk on arrival: brings store covers and gallery photos
 * down to the size a phone needs. Files keep their path and format; a photo already small enough is left alone.
 */
class ShrinkImages extends Command
{
    protected $signature = 'farah:shrink-images {--dry-run : Only list the photos that would be shrunk}';

    protected $description = 'Shrink store covers and gallery photos that are larger than a phone needs';

    public function handle(): int
    {
        $paths = VenueMedia::where('type', 'image')->whereNotNull('path')->pluck('path')
            ->merge(Venue::whereNotNull('cover_image')->pluck('cover_image'))
            ->filter()->unique()->values();

        $disk = Storage::disk('public');
        $done = 0;
        $saved = 0;

        foreach ($paths as $path) {
            if (! $disk->exists($path)) {
                continue;
            }
            $before = $disk->size($path);
            $size = @getimagesize($disk->path($path));
            if (! $size || max($size[0], $size[1]) <= ImageShrinker::MAX_SIDE) {
                continue;
            }

            if ($this->option('dry-run')) {
                $this->line(sprintf('would shrink  %s  %dx%d  %s', $path, $size[0], $size[1], $this->kb($before)));
                $done++;

                continue;
            }

            if (ImageShrinker::shrink('public', $path)) {
                clearstatcache(true, $disk->path($path));
                $after = $disk->size($path);
                $saved += $before - $after;
                $done++;
                $this->line(sprintf('shrunk  %s  %s -> %s', $path, $this->kb($before), $this->kb($after)));
            }
        }

        $this->info(sprintf('%d of %d photos %s%s', $done, $paths->count(), $this->option('dry-run') ? 'would be shrunk' : 'shrunk',
            $this->option('dry-run') ? '' : ', '.$this->kb($saved).' saved'));

        return self::SUCCESS;
    }

    private function kb(int $bytes): string
    {
        return number_format($bytes / 1024).' KB';
    }
}
