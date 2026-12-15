<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * One row per platform (android, ios): the newest version in the store and the oldest one the server accepts.
 * An app older than `min_supported` is refused with 426 and shows its "update required" screen
 * (see RefuseOutdatedApp). The minimum is asked on every API call, so it is cached and the cache is
 * dropped whenever a row changes.
 *
 * @property string $platform
 * @property string $latest
 * @property string $min_supported
 * @property Carbon|null $latest_since
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AppVersion extends Model
{
    public const PLATFORMS = ['android', 'ios'];

    public const FORMAT = '/^\d+(\.\d+){1,3}$/';

    private const CACHE_KEY = 'app_versions.minimums';

    protected $primaryKey = 'platform';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['platform', 'latest', 'min_supported', 'latest_since'];

    protected function casts(): array
    {
        return ['latest_since' => 'datetime'];
    }

    protected static function booted(): void
    {
        // A new "latest" starts its own clock: it can be required only after it has been out for a day.
        static::saving(function (AppVersion $version): void {
            if ($version->isDirty('latest')) {
                $version->latest_since = now();
            }
        });
        static::saved(fn () => static::forgetMinimums());
        static::deleted(fn () => static::forgetMinimums());
    }

    /** The oldest version accepted for a platform, or null when the platform has no row. */
    public static function minimum(string $platform): ?string
    {
        $all = Cache::memo()->rememberForever(self::CACHE_KEY, fn () => static::pluck('min_supported', 'platform')->all());

        return $all[$platform] ?? null;
    }

    public static function forgetMinimums(): void
    {
        Cache::memo()->forget(self::CACHE_KEY);
    }
}
