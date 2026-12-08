<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\ProviderStatus;
use App\Enums\RequestStatus;
use App\Enums\UserType;
use App\Enums\VenueStatus;
use App\Exceptions\BusinessException;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Provider;
use App\Models\ProviderDocument;
use App\Models\ProviderDocumentRequest;
use App\Models\Sector;
use App\Models\SectorRequest;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Support\AdminNotifier;
use App\Support\Once;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Provider onboarding, verification and approval workflow (FR-PRO, FR-ADM). */
class ProviderService
{
    /**
     * $submit = false (the web sign-up): the account exists but is not with the Farah team yet. The owner completes
     * the steps in the dashboard and sends the request with submit(). The app and admin-created accounts send at once.
     */
    public function register(User $owner, array $data, bool $submit = true): Provider
    {
        if ($owner->ownedProvider()->exists()) {
            throw new BusinessException(__('api.providers.already_registered'), 'already_registered');
        }

        return DB::transaction(function () use ($owner, $data, $submit) {
            $sectorIds = $data['sector_ids'] ?? [];
            unset($data['sector_ids']);

            $provider = Provider::create(array_merge($data, [
                'owner_id' => $owner->id,
                'slug' => Str::slug($data['name_en'] ?? '') ?: Str::lower(Str::random(8)),
                'status' => ProviderStatus::Pending,
                'submitted_at' => $submit ? now() : null,
            ]));
            $provider->update(['slug' => $provider->slug.'-'.$provider->id]);

            $provider->members()->create(['user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
            $provider->sectors()->sync(collect($sectorIds)->mapWithKeys(fn ($id) => [$id => ['status' => 'pending']])->all());

            $owner->update(['type' => UserType::Provider]);
            if ($submit) {
                AdminNotifier::send(['operations'], 'admin_provider_pending', ['name' => $provider->name_ar], ['provider_id' => $provider->id]);
            }

            return $provider;
        });
    }

    /**
     * The owner finished the steps and sends the request for approval: only now does it reach the admins' queue.
     * (What "finished" means is checked by the caller, where the steps are defined.)
     */
    public function submit(Provider $provider): void
    {
        if ($provider->status !== ProviderStatus::Pending || $provider->submitted_at) {
            throw new BusinessException(__('admin.wrong_status'), 'wrong_status');
        }

        $provider->update(['submitted_at' => now()]);
        AdminNotifier::send(['operations'], 'admin_provider_pending', ['name' => $provider->name_ar], ['provider_id' => $provider->id]);
        if ($provider->owner) {
            SystemNotification::send($provider->owner, 'provider_submitted', ['name' => $provider->name_ar]);
        }
    }

    public function approve(Provider $provider, User $by, array $sectorIds = []): void
    {
        // Still being filled by its owner: there is no request to decide yet.
        if ($provider->isDraft()) {
            throw new BusinessException(__('admin.providers.draft_hint'), 'not_submitted');
        }

        // One review, one decision: the documents still "under review" are accepted with this approval. A document
        // the admin does not accept is refused on its own first (then it no longer counts below).
        $requested = $provider->documentRequests()->open()->count();
        if ($requested > 0) {
            throw new BusinessException(__('admin.providers.requested_documents', ['count' => $requested]), 'requested_documents');
        }
        $this->assertRequiredDocuments($provider, $sectorIds ?: $provider->sectors()->pluck('sectors.id')->all(), withPending: true);

        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($provider, 'status', ProviderStatus::Approved)) {
            return;
        }

        DB::transaction(function () use ($provider, $by, $sectorIds) {
            $provider->update([
                'status' => ProviderStatus::Approved,
                'approved_at' => now(),
                'approved_by' => $by->id,
                'rejection_reason' => null,
            ]);
            $provider->documents()->where('status', DocumentStatus::Pending)
                ->update(['status' => DocumentStatus::Approved, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'rejection_reason' => null]);

            $ids = $sectorIds ?: $provider->sectors()->pluck('sectors.id')->all();
            foreach ($ids as $id) {
                $provider->sectors()->syncWithoutDetaching([$id => ['status' => 'approved']]);
            }

            // Types the admin left unticked stay "pending": their activities leave the app until each one is
            // reviewed (approving such an activity approves its type too, see VenueService::approveActivity).
            if ($sectorIds) {
                $this->holdActivities($provider, Activity::query()->whereNotIn('sector_id', $ids), Activity::PENDING, null);
            }
        });

        SystemNotification::send($provider->owner, 'provider_approved', ['name' => $provider->name_ar]);

        // One request, one decision: a store the provider already sent for review goes live with the approval.
        foreach ($provider->venues()->where('status', VenueStatus::PendingReview)->get() as $venue) {
            app(VenueService::class)->approve($venue, $by);
        }

        // ...and so do its activities of the approved types that were still waiting for a review.
        $approvedTypes = $provider->sectors()->wherePivot('status', 'approved')->pluck('sectors.id');
        Activity::whereIn('venue_id', $provider->venues()->select('id'))->where('review_status', Activity::PENDING)
            ->whereIn('sector_id', $approvedTypes)->get()
            ->each(fn (Activity $activity) => app(VenueService::class)->approveActivity($activity, $by));
    }

    /**
     * The document types every store must have approved: chosen by the admin in Settings → Providers.
     *
     * @return array<int, DocumentType>
     */
    public static function requiredDocumentTypes(): array
    {
        return collect(explode(',', (string) Setting::get('required_document_types')))
            ->map(fn (string $value) => DocumentType::tryFrom(trim($value)))
            ->filter()->unique()->values()->all();
    }

    /**
     * What a store needs before it can go live: an approved document of every type chosen in the admin settings
     * (the commercial register unless changed), and an approved licence for
     * every activity type that requires one (a licence for that type, or a general one without a type).
     * Checked on the server at approval; signing up stays open so documents can follow inside the dashboard.
     *
     * @param  array<int, int>  $sectorIds
     */
    /** $withPending: documents still under review count too (the provider's approval accepts them with it). */
    public function assertRequiredDocuments(Provider $provider, array $sectorIds, bool $withPending = false): void
    {
        // Approved and still valid: a register or licence past its expiry date does not count.
        $approved = fn () => $provider->documents()->whereIn('status', $withPending ? [DocumentStatus::Approved, DocumentStatus::Pending] : [DocumentStatus::Approved])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now(AvailabilityService::timezone())->toDateString()));

        foreach (self::requiredDocumentTypes() as $type) {
            if ($approved()->where('type', $type)->exists()) {
                continue;
            }
            throw $type === DocumentType::CommercialRegister
                ? new BusinessException(__('admin.providers.missing_commercial_register'), 'missing_commercial_register')
                : new BusinessException(__('admin.providers.missing_document', ['type' => $type->getLabel()]), 'missing_document');
        }

        $unlicensed = Sector::whereIn('id', $sectorIds)->where('requires_license', true)->get()
            ->reject(fn (Sector $sector) => $approved()->where('type', DocumentType::License)
                ->where(fn ($q) => $q->where('sector_id', $sector->id)->orWhereNull('sector_id'))->exists());

        if ($unlicensed->isNotEmpty()) {
            throw new BusinessException(__('admin.providers.missing_license', [
                'sectors' => $unlicensed->map(fn (Sector $s) => $s->tr('name'))->join('، '),
            ]), 'missing_license');
        }
    }

    public function reject(Provider $provider, User $by, string $reason): void
    {
        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($provider, 'status', ProviderStatus::Rejected)) {
            return;
        }

        $provider->update(['status' => ProviderStatus::Rejected, 'rejection_reason' => $reason]);
        SystemNotification::send($provider->owner, 'provider_rejected', ['reason' => $reason]);
    }

    /**
     * The platform's decision on one activity type of a store (the "Activity types" tab of the provider page).
     * Rejecting needs a reason, takes the store's activities of that type out of the app and tells the owner;
     * approving only opens the type (each waiting activity is still approved on the store's page).
     */
    public function decideSector(Provider $provider, Sector $sector, string $status, User $by, ?string $reason = null): void
    {
        $old = $provider->sectors()->where('sectors.id', $sector->id)->first()?->pivot?->status;
        if ($old === null || $old === $status) {
            return;
        }

        DB::transaction(function () use ($provider, $sector, $status, $reason) {
            $provider->sectors()->updateExistingPivot($sector->id, ['status' => $status]);

            if ($status === 'rejected') {
                $this->holdActivities($provider, Activity::query()->where('sector_id', $sector->id), Activity::REJECTED, $reason);
            }
        });

        AuditLog::record('provider_sector.'.$status, $provider, ['sector' => $sector->name_ar, 'status' => $old], array_filter(['sector' => $sector->name_ar, 'status' => $status, 'reason' => $reason]));
        SystemNotification::send($provider->owner, $status === 'rejected' ? 'provider_sector_rejected' : 'provider_sector_approved',
            ['name' => $sector->name_ar, 'reason' => (string) $reason], ['sector_id' => $sector->id]);
    }

    /** Takes the matching activities of the provider's store(s) out of the app, in the given review state. */
    private function holdActivities(Provider $provider, Builder $activities, string $reviewStatus, ?string $note): void
    {
        $activities->whereIn('venue_id', $provider->venues()->select('id'))
            ->where(fn ($q) => $q->whereNull('review_status')->orWhere('review_status', '!=', $reviewStatus))
            ->when($reviewStatus === Activity::PENDING, fn ($q) => $q->where(fn ($q) => $q->whereNull('review_status')->orWhere('review_status', Activity::APPROVED)))
            ->update(['review_status' => $reviewStatus, 'is_active' => false, 'review_note' => $note, 'reviewed_at' => $reviewStatus === Activity::REJECTED ? now() : null]);
    }

    /**
     * A rejected provider fixed what was asked (uploaded the register, corrected the profile) and sends the
     * request again: back to "pending", the admins are told, the owner gets a confirmation in the bell.
     */
    public function resubmit(Provider $provider): void
    {
        if ($provider->status !== ProviderStatus::Rejected) {
            throw new BusinessException(__('admin.wrong_status'), 'wrong_status');
        }

        $provider->update(['status' => ProviderStatus::Pending, 'submitted_at' => now(), 'rejection_reason' => null]);
        AdminNotifier::send(['operations'], 'admin_provider_pending', ['name' => $provider->name_ar], ['provider_id' => $provider->id, 'resubmitted_at' => now()->timestamp]);
        if ($provider->owner) {
            SystemNotification::send($provider->owner, 'provider_resubmitted', ['name' => $provider->name_ar]);
        }
    }

    /** Suspension hides all the provider's venues immediately. */
    public function suspend(Provider $provider, User $by, string $reason): void
    {
        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($provider, 'status', ProviderStatus::Suspended)) {
            return;
        }

        DB::transaction(function () use ($provider, $reason) {
            $provider->update(['status' => ProviderStatus::Suspended, 'rejection_reason' => $reason]);
            // Marked, so that reactivating the provider brings back these stores only — not one that was
            // suspended on its own earlier for a reason of its own.
            $provider->venues()->where('status', VenueStatus::Published)->update(['status' => VenueStatus::Suspended, 'suspended_with_provider' => true]);
        });

        SystemNotification::send($provider->owner, 'provider_suspended', ['reason' => $reason]);
    }

    public function reactivate(Provider $provider, User $by): void
    {
        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($provider, 'status', ProviderStatus::Approved)) {
            return;
        }

        DB::transaction(function () use ($provider, $by) {
            $provider->update(['status' => ProviderStatus::Approved, 'rejection_reason' => null, 'approved_by' => $by->id]);
            $provider->venues()->where('status', VenueStatus::Suspended)->where('suspended_with_provider', true)
                ->update(['status' => VenueStatus::Published, 'suspended_with_provider' => false, 'rejection_reason' => null]);
        });

        SystemNotification::send($provider->owner, 'provider_reactivated', ['name' => $provider->name_ar]);
    }

    /** The platform asks the store for one document (e.g. the license an activity needs); the owner is told what. */
    public function requestDocument(Provider $provider, DocumentType $type, ?string $note, User $by): ProviderDocumentRequest
    {
        $request = $provider->documentRequests()->create([
            'type' => $type, 'note' => filled($note) ? trim($note) : null, 'requested_by' => $by->id,
        ]);

        SystemNotification::send($provider->owner, 'document_requested', ['type' => $request->label()]);

        return $request;
    }

    /** A document came in: it answers the open requests for its type. */
    public function documentUploaded(ProviderDocument $document): void
    {
        $document->provider->documentRequests()->open()->where('type', $document->type)
            ->update(['document_id' => $document->id, 'fulfilled_at' => now()]);

        AdminNotifier::send(['operations'], 'admin_document_uploaded',
            ['name' => $document->provider->name_ar, 'type' => $document->type->getLabel()], ['provider_id' => $document->provider_id]);
    }

    public function approveDocument(ProviderDocument $document, User $by): void
    {
        // A document already past its expiry date proves nothing: the owner uploads the renewed one.
        if ($document->expires_at && $document->expires_at->toDateString() < now(AvailabilityService::timezone())->toDateString()) {
            throw new BusinessException(__('admin.documents.expired_cannot_approve', ['date' => $document->expires_at->toDateString()]), 'document_expired');
        }

        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($document, 'status', DocumentStatus::Approved)) {
            return;
        }

        $document->update(['status' => DocumentStatus::Approved, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'rejection_reason' => null]);
        SystemNotification::send($document->provider->owner, 'document_approved', ['type' => $document->type->getLabel()]);
    }

    public function rejectDocument(ProviderDocument $document, User $by, string $reason): void
    {
        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($document, 'status', DocumentStatus::Rejected)) {
            return;
        }

        $document->update(['status' => DocumentStatus::Rejected, 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'rejection_reason' => $reason]);
        // A rejected answer does not count: the request it answered is open again.
        ProviderDocumentRequest::where('document_id', $document->id)->update(['document_id' => null, 'fulfilled_at' => null]);
        SystemNotification::send($document->provider->owner, 'document_rejected', ['type' => $document->type->getLabel(), 'reason' => $reason]);
    }

    /**
     * Scheduler: warn owners about documents close to expiry and mark expired ones.
     * Returns [warned, expired].
     */
    public function checkDocumentExpiry(): array
    {
        $days = (int) Setting::get('document_expiry_warning_days');
        $warned = 0;

        ProviderDocument::with('provider.owner')
            ->where('status', DocumentStatus::Approved)
            ->whereNull('expiry_notified_at')
            ->whereBetween('expires_at', [now()->toDateString(), now()->addDays($days)->toDateString()])
            ->each(function (ProviderDocument $doc) use (&$warned) {
                SystemNotification::send($doc->provider->owner, 'document_expiring', [
                    'type' => $doc->type->getLabel(),
                    'date' => $doc->expires_at->toDateString(),
                ]);
                $doc->update(['expiry_notified_at' => now()]);
                $warned++;
            });

        $expired = ProviderDocument::where('status', DocumentStatus::Approved)
            ->where('expires_at', '<', now()->toDateString())
            ->update(['status' => DocumentStatus::Expired]);

        return [$warned, $expired];
    }

    public function approveSectorRequest(SectorRequest $request, User $by, ?Sector $existing = null): Sector
    {
        if ($request->status !== RequestStatus::Pending) {
            throw new BusinessException(__('admin.wrong_status'), 'wrong_status');
        }

        return DB::transaction(function () use ($request, $by, $existing) {
            $sector = $existing ?? Sector::create([
                'name_ar' => $request->name_ar,
                'name_en' => $request->name_en ?: $request->name_ar,
                'slug' => Str::slug($request->name_en ?: '') ?: 'sector-'.Str::lower(Str::random(6)),
                'description_ar' => $request->description,
                'is_active' => true,
            ]);

            $request->update(['status' => RequestStatus::Approved, 'sector_id' => $sector->id, 'reviewed_by' => $by->id, 'reviewed_at' => now()]);
            $request->provider->sectors()->syncWithoutDetaching([$sector->id => ['status' => 'approved']]);

            SystemNotification::send($request->provider->owner, 'sector_request_approved', ['name' => $sector->name_ar]);

            return $sector;
        });
    }

    public function rejectSectorRequest(SectorRequest $request, User $by, string $notes): void
    {
        // A second click (or a second admin at the same moment) must not decide or notify twice.
        if (! Once::first($request, 'status', RequestStatus::Rejected)) {
            return;
        }

        $request->update(['status' => RequestStatus::Rejected, 'admin_notes' => $notes, 'reviewed_by' => $by->id, 'reviewed_at' => now()]);
        SystemNotification::send($request->provider->owner, 'sector_request_rejected', ['name' => $request->name_ar, 'reason' => $notes]);
    }
}
