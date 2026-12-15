<?php

namespace App\Support;

use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\AuditLog;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * An admin opening a provider's own dashboard on the owner's behalf, to fill in what the owner would
 * (store, logo, hours, activities, tables, documents) without a second copy of those screens in the admin.
 *
 * The admin panel can sit on another domain, where the provider session cookie does not reach, so the way
 * in is a link: a random code kept for one minute, usable once, that says which provider and which admin.
 * Every entry is written to the audit log, and the dashboard shows a bar for as long as it lasts.
 */
class AdminEntry
{
    public const SESSION_KEY = 'entered_by_admin';

    private const SECONDS = 60;

    /** The one-time link for this admin and provider, or null when the owner's account cannot be used. */
    public static function link(Provider $provider, User $admin): ?string
    {
        $owner = $provider->owner;

        if (! $owner || $owner->type === UserType::Admin || $owner->status !== UserStatus::Active) {
            return null;
        }

        $code = Str::random(64);
        Cache::put(self::key($code), ['provider' => $provider->id, 'admin' => $admin->id], self::SECONDS);
        AuditLog::record('provider.entered_by_admin', $provider, [], ['owner' => $owner->email]);

        return rtrim((string) config('app.url'), '/').'/enter-store/'.$code;
    }

    /** @return array{provider: int, admin: int}|null the entry behind a code; a code works once */
    public static function redeem(string $code): ?array
    {
        return Cache::pull(self::key($code));
    }

    /** The admin who opened this dashboard session, when it was opened from the admin panel. */
    public static function admin(): ?User
    {
        $id = session(self::SESSION_KEY);

        return $id ? User::where('type', UserType::Admin->value)->find($id) : null;
    }

    private static function key(string $code): string
    {
        return 'admin_entry:'.hash('sha256', $code);
    }
}
