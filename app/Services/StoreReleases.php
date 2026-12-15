<?php

namespace App\Services;

use App\Models\AppVersion;
use App\Models\AuditLog;
use App\Models\DeviceToken;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Follows the versions live in the App Store and Google Play (hourly, farah:store-releases).
 *
 * A newer version in the store is noted as "latest". While the "force app update" setting is on, that
 * version then becomes the oldest one the server accepts, so older apps show their update screen.
 *
 * A wrong minimum locks everyone out, so it is raised only when the release has been out for WAIT_HOURS
 * (stores take time to offer it to every phone) AND a signed-in phone reports that exact version: the
 * number on a store page is typed by hand and can differ from the one inside the app. The minimum is
 * never lowered here; only a person lowers it, from the admin page.
 */
class StoreReleases
{
    public const WAIT_HOURS = 24;

    /** @return array<string, string> what happened per platform (shown by the command) */
    public function run(): array
    {
        $result = [];

        foreach (AppVersion::PLATFORMS as $platform) {
            try {
                $live = $platform === 'ios' ? $this->appStore() : $this->googlePlay();
            } catch (Throwable $e) {
                Log::warning("store version: {$platform} could not be read", ['error' => $e->getMessage()]);
                $result[$platform] = 'unreadable';

                continue;
            }

            // Not in the store yet, or a page without a version: nothing to follow.
            $result[$platform] = $live !== null && preg_match(AppVersion::FORMAT, $live) ? $this->follow($platform, $live) : 'not found';
        }

        return $result;
    }

    public function follow(string $platform, string $live): string
    {
        $row = AppVersion::find($platform);

        if (! $row) {
            return 'no row';
        }

        if (version_compare($live, $row->latest, '>')) {
            $row->update(['latest' => $live]); // also restarts the wait (AppVersion::saving)

            return "latest is now {$live}";
        }

        if (! Setting::get('force_update')) {
            return "{$live} live, forced update is off";
        }

        // Another store server may still answer with the release before: only the recorded one counts.
        if ($live !== $row->latest || version_compare($live, $row->min_supported, '<=')) {
            return "{$live} live, minimum stays {$row->min_supported}";
        }

        if (! $row->latest_since || $row->latest_since->gt(now()->subHours(self::WAIT_HOURS))) {
            return "{$live} live for less than ".self::WAIT_HOURS.' hours';
        }

        if (! DeviceToken::where('platform', $platform)->where('app_version', $live)->exists()) {
            Log::warning("store version: {$platform} {$live} is live but no phone reports it; the minimum stays {$row->min_supported}");

            return "{$live} live but no phone reports it";
        }

        $before = $row->min_supported;
        $row->update(['min_supported' => $live]);
        AuditLog::record('app_version.updated', null, ['platform' => $platform, 'min_supported' => $before], ['platform' => $platform, 'min_supported' => $live]);
        Log::info("store version: {$platform} now needs {$live}");

        return "minimum raised to {$live}";
    }

    private function appStore(): ?string
    {
        $response = Http::connectTimeout(5)->timeout(15)->get('https://itunes.apple.com/lookup', [
            'bundleId' => config('farah.stores.ios_bundle'), 'country' => 'sa',
        ])->throw();

        return $response->json('results.0.version');
    }

    /** Google has no public API for this: the version is read from the store page. */
    private function googlePlay(): ?string
    {
        $response = Http::connectTimeout(5)->timeout(15)->get('https://play.google.com/store/apps/details', [
            'id' => config('farah.stores.android_id'), 'hl' => 'en', 'gl' => 'SA',
        ]);

        if ($response->status() === 404) {
            return null; // not published yet
        }

        return preg_match('/"141":\[\[\["(\d+(?:\.\d+)+)"\]\]/', $response->throw()->body(), $m) ? $m[1] : null;
    }
}
