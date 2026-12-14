<?php

namespace App\Services;

use App\Enums\VenueStatus;
use App\Exceptions\BusinessException;
use App\Models\Activity;
use App\Models\Provider;
use App\Models\Sector;
use App\Models\User;
use App\Models\Venue;
use App\Notifications\SystemNotification;
use App\Support\AdminNotifier;
use App\Support\Once;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Venue lifecycle: draft → pending_review → published / rejected → suspended. */
class VenueService
{
    /** A provider runs one venue and offers any number of activities inside it. */
    public function create(Provider $provider, array $data, ?array $hours = null): Venue
    {
        if ($provider->venues()->exists()) {
            throw new BusinessException(__('api.venues.one_venue_only'), 'venue_limit');
        }

        return DB::transaction(function () use ($provider, $data, $hours) {
            $venue = $provider->venues()->create(array_merge($data, [
                'slug' => $this->slug($data['name_en'] ?? $data['name_ar']),
                'status' => VenueStatus::Draft,
            ]));
            $this->syncHours($venue, $hours ?? self::defaultHours());

            return $venue;
        });
    }

    /** Identity of a store: a change to one of these on a live store is shown to the admins afterwards. */
    public const SENSITIVE_FIELDS = ['name_ar', 'name_en', 'city_id', 'address', 'lat', 'lng'];

    /** What the last update() did: "saved", "flagged" (live store, identity changed) or "resubmitted" (rejected store). */
    public string $outcome = 'saved';

    /**
     * Owner edits. A published store is NEVER taken down by an edit: it stays live and keeps taking bookings.
     * Ordinary fields are simply saved; a change to its identity (SENSITIVE_FIELDS) is saved too, marked on the
     * store (edited_at / edited_fields) and reported to the admins for a look after the fact.
     * A rejected store that is edited goes back to review, as before (it is not live anyway).
     */
    public function update(Venue $venue, array $data, ?array $hours = null): Venue
    {
        $this->outcome = 'saved';
        $wasPublished = $venue->status === VenueStatus::Published;
        $resubmit = $venue->status === VenueStatus::Rejected;

        $changed = DB::transaction(function () use ($venue, $data, $hours, $resubmit, $wasPublished) {
            $venue->fill($data);
            $changed = array_values(array_intersect(self::SENSITIVE_FIELDS, array_keys($venue->getDirty())));

            if ($resubmit) {
                $venue->fill(['status' => VenueStatus::PendingReview, 'submitted_at' => now()]);
            } elseif ($wasPublished && $changed !== []) {
                $venue->fill([
                    'edited_at' => now(),
                    'edited_fields' => array_values(array_unique(array_merge((array) $venue->edited_fields, $changed))),
                ]);
            }
            $venue->save();

            if ($hours !== null) {
                $this->syncHours($venue, $hours);
            }

            return $changed;
        });

        if ($resubmit) {
            $this->outcome = 'resubmitted';
        } elseif ($wasPublished && $changed !== []) {
            $this->outcome = 'flagged';
            AdminNotifier::send(['operations'], 'admin_venue_edited', [
                'venue' => $venue->name_ar,
                'fields' => collect($changed)->map(fn (string $f) => __('store.venue.fields.'.$f, [], 'ar'))->unique()->implode('، '),
            ], ['venue_id' => $venue->id]);
        }

        return $venue->fresh();
    }

    /** Admin looked at the changes an owner made to a live store: clear the "edited since approval" marker. */
    public function acknowledgeEdits(Venue $venue): void
    {
        $venue->update(['edited_at' => null, 'edited_fields' => null]);
    }

    /**
     * Replace the weekly working hours. Changing hours does not touch existing bookings.
     *
     * @param  array<int, array{weekday: int, opens_at?: ?string, closes_at?: ?string, is_closed?: bool}>  $hours
     */
    public function syncHours(Venue $venue, array $hours): void
    {
        foreach ($hours as $row) {
            $weekday = (int) $row['weekday'];
            if ($weekday < 0 || $weekday > 6) {
                continue;
            }
            $closed = (bool) ($row['is_closed'] ?? false) || empty($row['opens_at']) || empty($row['closes_at']);

            // A closed day keeps the hours it had (or the ones sent with it), so reopening it brings them back.
            $times = ! empty($row['opens_at']) && ! empty($row['closes_at'])
                ? ['opens_at' => $row['opens_at'], 'closes_at' => $row['closes_at']]
                : [];

            $venue->hours()->updateOrCreate(['weekday' => $weekday], ['is_closed' => $closed] + $times);
        }

        $venue->unsetRelation('hours');
    }

    /** Open every day 10:00 → 00:00 until the provider sets real hours. */
    public static function defaultHours(): array
    {
        return array_map(fn (int $d) => ['weekday' => $d, 'opens_at' => '10:00', 'closes_at' => '00:00', 'is_closed' => false], range(0, 6));
    }

    public function submit(Venue $venue): Venue
    {
        if (! in_array($venue->status, [VenueStatus::Draft, VenueStatus::Rejected], true)) {
            throw new BusinessException(__('api.venues.cannot_submit'), 'wrong_status');
        }
        // A provider that is not approved yet may submit too: its store is published when the provider
        // itself is approved (ProviderService::approve), so the owner sends a single request.
        if (! $venue->activities()->where('is_active', true)->whereHas('resources', fn ($q) => $q->where('is_active', true))->exists()) {
            throw new BusinessException(__('api.venues.no_activities'), 'no_activities');
        }
        if (! $venue->hours()->where('is_closed', false)->exists()) {
            throw new BusinessException(__('api.venues.no_hours'), 'no_hours');
        }
        // Customers find a store by distance and open its map: a store without a point cannot be reviewed.
        if ($venue->lat === null || $venue->lng === null) {
            throw new BusinessException(__('store.venue.no_location'), 'no_location');
        }

        $venue->update(['status' => VenueStatus::PendingReview, 'submitted_at' => now()]);

        return $venue;
    }

    public function approve(Venue $venue, User $by): void
    {
        // Customers only see stores of approved providers: publishing this one now would tell the admin and the
        // owner "it is live" while it stays hidden. (Approving the provider publishes its waiting store itself.)
        if (! $venue->provider?->isApproved()) {
            throw new BusinessException(__('admin.venues.provider_not_approved'), 'provider_not_approved');
        }

        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($venue, 'status', VenueStatus::Published)) {
            return;
        }

        $venue->update([
            'status' => VenueStatus::Published,
            'reviewed_by' => $by->id,
            'reviewed_at' => now(),
            'published_at' => $venue->published_at ?? now(),
            'rejection_reason' => null,
            'suspended_with_provider' => false,
            'edited_at' => null,
            'edited_fields' => null,
        ]);

        SystemNotification::send($venue->provider->owner, 'venue_approved', ['venue' => $venue->name_ar], ['venue_id' => $venue->id]);
    }

    public function reject(Venue $venue, User $by, string $reason): void
    {
        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($venue, 'status', VenueStatus::Rejected)) {
            return;
        }

        $venue->update(['status' => VenueStatus::Rejected, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'rejection_reason' => $reason]);
        SystemNotification::send($venue->provider->owner, 'venue_rejected', ['venue' => $venue->name_ar, 'reason' => $reason], ['venue_id' => $venue->id]);
    }

    /** Hides the venue and stops new bookings. Bookings already paid stay valid. */
    public function suspend(Venue $venue, User $by, string $reason): void
    {
        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($venue, 'status', VenueStatus::Suspended)) {
            return;
        }

        $venue->update(['status' => VenueStatus::Suspended, 'rejection_reason' => $reason, 'reviewed_by' => $by->id, 'reviewed_at' => now()]);
        SystemNotification::send($venue->provider->owner, 'venue_suspended', ['venue' => $venue->name_ar, 'reason' => $reason], ['venue_id' => $venue->id]);
    }

    /**
     * Review state for an activity the provider is adding now. Before the store is live the activity is
     * reviewed together with the store; once the store is live each new activity waits for its own review
     * and stays hidden from customers until then.
     *
     * @return array{review_status: string, is_active?: bool}
     */
    public function newActivityState(Venue $venue): array
    {
        return $venue->status === VenueStatus::Published
            ? ['review_status' => Activity::PENDING, 'is_active' => false, 'review_note' => null, 'reviewed_at' => null]
            : ['review_status' => Activity::APPROVED];
    }

    /** Provider edits: an activity that is not approved cannot be switched on, and editing a rejected one sends it back to review. */
    public function activityUpdateState(Activity $activity, array $data): array
    {
        if ($activity->isApproved()) {
            return $data;
        }

        return ['is_active' => false, 'review_status' => Activity::PENDING, 'review_note' => null] + $data;
    }

    /**
     * Activity types a store may use straight away: those approved for it (before its own approval, the ones it chose
     * at sign-up, which are approved together with it).
     *
     * @return array<int, int> sector ids
     */
    public function readySectorIds(Provider $provider): array
    {
        return ($provider->isApproved() ? $provider->approvedSectors() : $provider->sectors())->pluck('sectors.id')->all();
    }

    /**
     * Any active type can be picked for an activity. One the store is not approved for yet joins its types as
     * "pending", and the activity waits for the platform's review: approving the activity approves the type too.
     * Returns the review state the activity must take ([] when the type is ready).
     */
    public function prepareSector(Provider $provider, int $sectorId): array
    {
        if (in_array($sectorId, $this->readySectorIds($provider), true)) {
            return [];
        }
        if (! Sector::whereKey($sectorId)->where('is_active', true)->exists()) {
            throw new BusinessException(__('api.venues.sector_not_allowed'), 'sector_not_allowed', 403);
        }

        // A store still being set up picks its types by adding activities: the type joins the account and is
        // reviewed with the whole request, so the activity needs no review of its own.
        if (! $provider->isApproved()) {
            $provider->sectors()->syncWithoutDetaching([$sectorId => ['status' => 'pending']]);

            return [];
        }

        $provider->sectors()->syncWithoutDetaching([$sectorId => ['status' => 'pending']]);
        AdminNotifier::send(['operations'], 'admin_activity_new_sector',
            ['name' => $provider->name_ar, 'sector' => Sector::find($sectorId)?->name_ar], ['provider_id' => $provider->id]);

        return ['review_status' => Activity::PENDING, 'is_active' => false, 'review_note' => null, 'reviewed_at' => null];
    }

    public function approveActivity(Activity $activity, User $by): void
    {
        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($activity, 'review_status', Activity::APPROVED)) {
            return;
        }

        // Approving an activity of a type the store was not approved for approves that type for the store as well.
        $provider = $activity->venue->provider;
        if ($provider->sectors()->wherePivot('status', 'pending')->where('sectors.id', $activity->sector_id)->exists()) {
            $provider->sectors()->updateExistingPivot($activity->sector_id, ['status' => 'approved']);
        }

        $activity->update(['review_status' => Activity::APPROVED, 'is_active' => true, 'review_note' => null, 'reviewed_at' => now()]);
        SystemNotification::send($activity->venue->provider->owner, 'activity_approved', ['activity' => $activity->name_ar], ['venue_id' => $activity->venue_id, 'activity_id' => $activity->id]);
    }

    public function rejectActivity(Activity $activity, User $by, string $reason): void
    {
        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($activity, 'review_status', Activity::REJECTED)) {
            return;
        }

        $activity->update(['review_status' => Activity::REJECTED, 'is_active' => false, 'review_note' => $reason, 'reviewed_at' => now()]);
        SystemNotification::send($activity->venue->provider->owner, 'activity_rejected', ['activity' => $activity->name_ar, 'reason' => $reason], ['venue_id' => $activity->venue_id, 'activity_id' => $activity->id]);
    }

    /** A provider may only offer activities in sectors (activity types) it is approved for. */
    public function assertSectorAllowed(Provider $provider, int $sectorId): void
    {
        // Before approval the provider prepares its store with the activity types it asked for at
        // registration; they are approved together with the provider.
        $allowed = $provider->isApproved() ? $provider->approvedSectors() : $provider->sectors();

        if (! $allowed->where('sectors.id', $sectorId)->exists()) {
            throw new BusinessException(__('api.venues.sector_not_allowed'), 'sector_not_allowed', 403);
        }
    }

    private function slug(string $name): string
    {
        $base = Str::slug($name) ?: 'venue';

        return $base.'-'.Str::lower(Str::random(6));
    }
}
