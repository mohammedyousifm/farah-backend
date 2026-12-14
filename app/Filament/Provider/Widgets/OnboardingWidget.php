<?php

namespace App\Filament\Provider\Widgets;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\ProviderStatus;
use App\Enums\RequestStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\VenueStatus;
use App\Exceptions\BusinessException;
use App\Filament\Provider\Pages\Dashboard;
use App\Filament\Provider\Pages\EditProviderProfile;
use App\Filament\Provider\Pages\MyPlan;
use App\Filament\Provider\Pages\Sectors;
use App\Filament\Provider\Resources\Documents\DocumentResource;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Support\ProviderAccess;
use App\Models\Provider;
use App\Models\ProviderDocument;
use App\Models\ProviderDocumentRequest;
use App\Models\Venue;
use App\Services\ProviderService;
use App\Services\VenueService;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Arr;

/**
 * Checklist shown on the dashboard.
 *  - Provider pending / rejected: what is still missing before the Farah team can approve.
 *  - Provider approved without a live venue yet: add a venue, set its hours, add
 *    activities and resources, submit it for review.
 */
class OnboardingWidget extends Widget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.provider.onboarding';

    /** Open document requests: something the platform asked for that has not arrived (or was rejected). */
    public static function hasOpenRequests(?Provider $provider): bool
    {
        return $provider !== null && $provider->documentRequests()->open()->exists();
    }

    /** Profile fields still empty, as translated labels. */
    public static function missingProfileFields(Provider $provider): array
    {
        // Bank details are not asked here: they are needed for the first payout, not for the review.
        $fields = [
            'name_ar' => 'name_ar',
            'city_id' => 'city',
            'phone' => 'phone',
            'cr_number' => 'cr_number',
        ];

        return collect($fields)
            ->filter(fn (string $label, string $attribute) => blank($provider->getAttribute($attribute)))
            ->map(fn (string $label) => __("provider.fields.{$label}"))
            ->values()->all();
    }

    /**
     * Every document the store is expected to attach, one row each: the types chosen in the admin settings
     * (ProviderService::requiredDocumentTypes), a licence for each chosen activity type that requires one, and
     * (with $withRequests) whatever the platform asked for during review that is not one of those already.
     *
     * @return array<int, array{key: string, type: string, sector_id: int|null, label: string, doc: ProviderDocument|null, status: string, state: string, can_attach: bool}>
     */
    public static function documentSlots(Provider $provider, bool $withRequests = true): array
    {
        $documents = $provider->documents()->latest('id')->get();
        $slot = fn (DocumentType $type, ?int $sectorId, string $label, ?ProviderDocument $doc, string $why = '') => [
            'key' => $type->value.'__'.($sectorId ?? 0),
            'type' => $type->value,
            'sector_id' => $sectorId,
            'label' => $label,
            'doc' => $doc,
            // Why this document is asked for, in one line.
            'why' => $why,
            'status' => match (true) {
                $doc === null => __('provider.onboarding.not_uploaded'),
                $doc->status === DocumentStatus::Pending && $provider->isDraft() => __('provider.documents.attached'),
                default => $doc->status->getLabel(),
            },
            // How the row is coloured: an attached document is green for the owner until the request is sent.
            'tone' => match (true) {
                $doc === null => 'todo',
                $doc->status === DocumentStatus::Approved => 'done',
                $doc->status === DocumentStatus::Pending => $provider->isDraft() ? 'done' : 'waiting',
                default => 'problem',
            },
            'state' => match ($doc?->status) {
                DocumentStatus::Approved => 'done',
                DocumentStatus::Pending => 'waiting',
                null => 'todo',
                default => 'problem',
            },
            // An approved document stays as it is, unless it is about to expire.
            'can_attach' => ! $doc || $doc->status !== DocumentStatus::Approved || ($doc->expires_at && $doc->isExpiringSoon()),
        ];

        $slots = [];
        foreach (ProviderService::requiredDocumentTypes() as $type) {
            $slots[] = $slot($type, null, $type->getLabel(), $documents->firstWhere('type', $type), __('provider.documents.why_all'));
        }

        foreach ($provider->sectors()->where('requires_license', true)->get() as $sector) {
            $licence = $documents->first(fn (ProviderDocument $d) => $d->type === DocumentType::License
                && ($d->sector_id === $sector->id || $d->sector_id === null));
            $slots[] = $slot(DocumentType::License, $sector->id, DocumentType::License->getLabel().' — '.$sector->tr('name'), $licence, __('provider.documents.why_sector', ['sector' => $sector->tr('name')]));
        }

        if ($withRequests) {
            $taken = array_column($slots, 'type');
            foreach ($provider->documentRequests()->with('document')->latest('id')->get() as $request) {
                if (in_array($request->type->value, $taken, true) || $request->document?->status === DocumentStatus::Approved) {
                    continue;
                }
                $taken[] = $request->type->value;
                $slots[] = $slot($request->type, null, $request->label(), $request->document, __('provider.documents.why_requested'));
            }
        }

        return $slots;
    }

    /**
     * Documents every store needs before approval (ProviderService::assertRequiredDocuments). Approved ones drop off.
     *
     * @return array<int, array{label: string, status: string, state: string}>
     */
    public static function requiredDocuments(Provider $provider): array
    {
        return collect(static::documentSlots($provider, false))
            ->reject(fn (array $slot) => $slot['state'] === 'done')
            ->map(fn (array $slot) => Arr::only($slot, ['label', 'status', 'state', 'tone']))
            ->values()->all();
    }

    /**
     * Besides the required documents, whatever the platform asked for while reviewing. One row per request
     * still in play (not sent yet, waiting for review, or rejected); approved answers drop off.
     *
     * @return array<int, array{label: string, status: string, state: string}>
     */
    public static function documentChecklist(Provider $provider): array
    {
        return $provider->documentRequests()->with('document')->latest('id')->get()
            ->reject(fn (ProviderDocumentRequest $r) => $r->document?->status === DocumentStatus::Approved)
            ->map(fn (ProviderDocumentRequest $r) => [
                'label' => $r->label(),
                'status' => $r->document?->status->getLabel() ?? __('provider.onboarding.not_uploaded'),
                'state' => match ($r->document?->status) {
                    DocumentStatus::Pending => 'waiting',
                    null => 'todo',
                    default => 'problem',
                },
            ])->values()->all();
    }

    /** Approved provider that has no published venue yet: show the venue set-up steps. */
    public static function needsVenueSetup(?Provider $provider): bool
    {
        return $provider !== null
            && $provider->isApproved()
            && ! $provider->venues()->where('status', VenueStatus::Published)->exists();
    }

    /**
     * Steps to get the first venue live (the newest venue is the one being set up).
     *
     * @return array<int, array{key: string, label: string, done: bool, detail: string, url: ?string}>
     */
    public static function venueSteps(Provider $provider): array
    {
        /** @var Venue|null $venue */
        $venue = $provider->venues()->latest('id')->first();
        $canManage = ProviderAccess::canManage('venues', 'venues.manage');
        $venueUrl = $venue && $canManage ? VenueResource::getUrl('view', ['record' => $venue]) : null;

        $openDays = $venue ? $venue->hours()->where('is_closed', false)->count() : 0;
        $activities = $venue ? $venue->activities()->where('is_active', true)->count() : 0;
        $resources = $venue ? $venue->resources()->where('activities.is_active', true)->where('resources.is_active', true)->count() : 0;
        $submitted = $venue && in_array($venue->status, [VenueStatus::PendingReview, VenueStatus::Published], true);

        return [
            [
                'key' => 'venue',
                'label' => __('provider.onboarding.step_venue'),
                'done' => $venue !== null,
                'detail' => $venue ? VenueResource::title($venue) : __('provider.onboarding.venue_todo'),
                'url' => $venue ? $venueUrl : ($canManage ? VenueResource::getUrl('create') : null),
            ],
            [
                'key' => 'hours',
                'label' => __('provider.onboarding.step_hours'),
                'done' => $openDays > 0,
                'detail' => $openDays > 0
                    ? trans_choice('provider.onboarding.hours_count', $openDays, ['count' => $openDays])
                    : __('provider.onboarding.hours_todo'),
                'url' => $venueUrl,
            ],
            [
                'key' => 'activities',
                'label' => __('provider.onboarding.step_activities'),
                'done' => $activities > 0 && $resources > 0,
                'detail' => $activities > 0 && $resources > 0
                    ? __('provider.onboarding.activities_count', ['activities' => $activities, 'resources' => $resources])
                    : ($activities > 0 ? __('provider.onboarding.resources_todo') : __('provider.onboarding.activities_todo')),
                'url' => $venueUrl,
            ],
            [
                'key' => 'submit',
                'label' => __('provider.onboarding.step_submit'),
                'done' => $submitted,
                'detail' => match (true) {
                    $submitted => __('provider.onboarding.submit_pending'),
                    $venue?->status === VenueStatus::Rejected => __('provider.onboarding.submit_rejected'),
                    default => __('provider.onboarding.submit_todo'),
                },
                'url' => $venueUrl,
            ],
        ];
    }

    /**
     * The steps between a new account and its approval, in order, each with where it stands:
     * done, waiting (sent, with the Farah team), todo, problem (refused: needs the owner again) or locked.
     *
     * @return array<int, array{key: string, label: string, done: bool, state: string, detail: ?string, url: ?string}>
     */
    public static function accountSteps(Provider $provider): array
    {
        $canManage = ProviderAccess::allows('profile.manage');
        $requested = static::documentChecklist($provider);

        $missing = static::missingProfileFields($provider);
        $sectorCount = $provider->sectors()->count();
        $pendingSectorRequests = $provider->sectorRequests()->where('status', RequestStatus::Pending)->count();

        $steps = [
            // Required documents and licences, plus anything the platform asked for while reviewing.
            [
                'key' => 'documents',
                'label' => __('provider.onboarding.step_documents'),
                'done' => collect($docs = [...static::requiredDocuments($provider), ...$requested])->every(fn ($r) => $r['state'] === 'waiting'),
                'items' => $docs,
                'detail' => $docs === [] ? __('provider.onboarding.documents_ok') : null,
                'url' => $canManage ? DocumentResource::getUrl() : null,
            ],
            [
                'key' => 'sectors',
                'label' => __('provider.onboarding.step_sectors'),
                'done' => $sectorCount > 0 || $pendingSectorRequests > 0,
                'detail' => $sectorCount > 0
                    ? trans_choice('provider.onboarding.sectors_count', $sectorCount, ['count' => $sectorCount])
                    : ($pendingSectorRequests > 0 ? __('provider.onboarding.sector_request_pending') : __('provider.onboarding.no_sectors')),
                'url' => Sectors::getUrl(),
            ],
            // Plans from day one: everyone starts on the free plan, so this step is never in the way.
            [
                'key' => 'plan',
                'label' => __('provider.onboarding.step_plan'),
                'done' => true,
                'detail' => ($pendingPlan = $provider->subscriptions()->where('status', SubscriptionStatus::Pending)->with('plan')->first())
                    ? __('provider.onboarding.plan_pending', ['plan' => $pendingPlan->plan->tr('name')])
                    : __('provider.onboarding.plan_free'),
                'url' => MyPlan::canAccess() ? MyPlan::getUrl() : null,
            ],
            // The store, in the order it is built: the store itself, then its activities, then the tables (or lanes,
            // rooms) of each activity. There is no separate "send the store": it goes with the one request below.
            ...(function () use ($provider, $missing, $canManage) {
                $profileUrl = $canManage ? EditProviderProfile::getUrl() : null;
                $store = collect(static::venueSteps($provider))->keyBy('key');
                $venue = $provider->venues()->latest('id')->first();
                $canManage = ProviderAccess::canManage('venues', 'venues.manage');
                $tab = fn (string $relation) => $venue && $canManage ? VenueResource::getUrl('view', ['record' => $venue, 'relation' => $relation]) : null;
                $located = $venue !== null && $venue->lat !== null && $venue->lng !== null;
                $activities = $venue ? $venue->activities()->where('is_active', true)->count() : 0;
                $resources = $venue ? $venue->resources()->where('activities.is_active', true)->where('resources.is_active', true)->count() : 0;

                return [
                    [
                        'key' => 'venue',
                        'label' => __('provider.onboarding.account_venue'),
                        // The store step is complete only when the store can really be sent: it has a place on the
                        // map and at least one open day (the same two things VenueService::submit refuses without).
                        // One step with the business details: a detail missing from sign-up is asked for first.
                        'done' => $missing === [] && $venue !== null && $located && $store['hours']['done'],
                        'detail' => match (true) {
                            $missing !== [] => __('provider.onboarding.missing', ['fields' => implode('، ', $missing)]),
                            $venue === null => $store['venue']['detail'],
                            ! $located => __('provider.onboarding.venue_no_location'),
                            ! $store['hours']['done'] => __('provider.onboarding.venue_no_hours'),
                            default => $store['venue']['detail'],
                        },
                        'url' => $missing !== [] ? $profileUrl : ($venue && $canManage && ! ($located && $store['hours']['done'])
                            ? VenueResource::getUrl('edit', ['record' => $venue])
                            : $store['venue']['url']),
                    ],
                    [
                        'key' => 'activities',
                        'label' => __('provider.onboarding.account_activities'),
                        'done' => $activities > 0,
                        'detail' => $activities > 0
                            ? trans_choice('provider.onboarding.account_activities_count', $activities, ['count' => $activities])
                            : __($venue ? 'provider.onboarding.activities_todo' : 'provider.onboarding.after_store'),
                        'url' => $tab('0'),
                        'locked' => $venue === null,
                    ],
                    [
                        'key' => 'resources',
                        'label' => __('provider.onboarding.account_resources'),
                        'done' => $resources > 0,
                        'detail' => $resources > 0
                            ? trans_choice('provider.onboarding.account_resources_count', $resources, ['count' => $resources])
                            : __($activities > 0 ? 'provider.onboarding.resources_todo' : 'provider.onboarding.after_activity'),
                        'url' => $activities > 0 ? $tab('1') : null,
                        'locked' => $activities === 0,
                    ],
                ];
            })(),
            [
                'key' => 'review',
                'label' => __('provider.onboarding.step_review'),
                'done' => false,
                'detail' => $provider->status === ProviderStatus::Rejected
                    ? __('provider.onboarding.review_rejected')
                    : __('provider.onboarding.review_pending'),
                'url' => null,
            ],
        ];

        // No document is asked for: the step is left out. The Documents page stays in the side menu.
        $steps = array_values(array_filter($steps, fn (array $step) => $step['key'] !== 'documents' || ($step['items'] ?? []) !== []));
        // Activity types are not a step of their own: the type is picked when an activity is added.
        $steps = array_values(array_filter($steps, fn (array $step) => $step['key'] !== 'sectors'));

        // The business details and the store are one step, and it comes first.
        usort($steps, fn (array $a, array $b) => ($a['key'] === 'venue' ? 0 : 1) <=> ($b['key'] === 'venue' ? 0 : 1));

        $venue = $provider->venues()->latest('id')->first();
        $ready = collect($steps)->whereNotIn('key', ['plan', 'review'])->every(fn (array $step) => $step['done']);

        return array_map(function (array $step) use ($provider, $sectorCount, $venue, $ready) {
            $items = collect($step['items'] ?? []);
            $step['state'] = match ($step['key']) {
                'documents' => match (true) {
                    $items->contains('state', 'problem') => 'problem',
                    $items->contains('state', 'todo') => 'todo',
                    // Attached is complete, as far as the owner goes. The review is the team's part, after the
                    // request is sent; a refused document comes back here as "needs a change".
                    default => 'done',
                },
                'sectors' => $sectorCount > 0 ? 'done' : ($step['done'] ? 'waiting' : 'todo'),
                'venue' => match (true) {
                    $venue?->status === VenueStatus::Rejected => 'problem',
                    $step['done'] => 'done',
                    default => 'todo',
                },
                'review' => match (true) {
                    $provider->status === ProviderStatus::Rejected => 'problem',
                    $ready && $provider->isDraft() => 'todo', // everything is in: the owner sends it
                    $ready => 'waiting',
                    default => 'locked',
                },
                default => match (true) {
                    $step['done'] => 'done',
                    $step['locked'] ?? false => 'locked',
                    default => 'todo',
                },
            };
            unset($step['locked']);

            return $step;
        }, $steps);
    }

    /** The first step still waiting for the owner (the one the banner and the summary point at), or null. */
    public static function nextStep(Provider $provider): ?array
    {
        $steps = $provider->isApproved()
            ? (static::needsVenueSetup($provider) ? static::venueSteps($provider) : [])
            : collect(static::accountSteps($provider))->whereNotIn('key', ['plan', 'review'])->all();

        $next = collect($steps)->first(fn (array $step) => ! $step['done']);

        // Nothing left to fill, but the request was not sent: sending it is the next step.
        if (! $next && $provider->isDraft()) {
            return ['key' => 'review', 'label' => __('provider.onboarding.step_review'), 'done' => false, 'url' => Dashboard::getUrl()];
        }

        return $next;
    }

    /**
     * One request covers everything: the stores still in draft (or refused and fixed) are sent with it, so the owner
     * never presses a second "send". A store that cannot be sent (no working hours, no map point) stops the request
     * with the reason.
     */
    protected static function sendStores(Provider $provider): void
    {
        foreach ($provider->venues()->whereIn('status', [VenueStatus::Draft, VenueStatus::Rejected])->get() as $venue) {
            app(VenueService::class)->submit($venue);
        }
    }

    /** The owner sends the completed request for approval; from here it is in the admins' queue. */
    public function submit(): void
    {
        $provider = ProviderAccess::provider();
        abort_unless($provider && ProviderAccess::allows('profile.manage'), 403);

        $ready = collect(static::accountSteps($provider))->whereNotIn('key', ['plan', 'review'])->every(fn (array $step) => $step['done']);
        if (! $ready) {
            Notification::make()->warning()->title(__('provider.onboarding.submit_not_ready'))->send();

            return;
        }

        try {
            static::sendStores($provider);
            app(ProviderService::class)->submit($provider);
            Notification::make()->success()->title(__('provider.onboarding.submitted'))->send();
        } catch (BusinessException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    /** A rejected provider that fixed what was asked sends the request for review again (PRV1-24). */
    public function resubmit(): void
    {
        $provider = ProviderAccess::provider();
        abort_unless($provider && ProviderAccess::allows('profile.manage'), 403);

        try {
            static::sendStores($provider);
            app(ProviderService::class)->resubmit($provider);
            Notification::make()->success()->title(__('store.onboarding.resubmitted'))->send();
        } catch (BusinessException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    protected function getViewData(): array
    {
        $provider = ProviderAccess::provider();

        $requested = static::documentChecklist($provider);
        $requestsUrl = ProviderAccess::allows('profile.manage') ? DocumentResource::getUrl() : null;

        if ($provider->isApproved()) {
            $steps = static::needsVenueSetup($provider) ? static::venueSteps($provider) : [];
            $steps = array_map(fn (array $step) => $step + ['state' => $step['done'] ? 'done' : 'todo'], $steps);
            $completed = collect($steps)->where('done', true)->count();

            return [
                'provider' => $provider,
                'title' => __('provider.onboarding.venue_title'),
                'description' => __('provider.onboarding.venue_description'),
                'readyLabel' => __('provider.onboarding.venue_ready'),
                'canResubmit' => false,
                'canSubmit' => false,
                'steps' => $steps,
                'progress' => $steps ? (int) round($completed / count($steps) * 100) : 100,
                'completed' => $completed,
                'total' => count($steps),
                'next' => collect($steps)->firstWhere('done', false),
                'readyForReview' => $completed === count($steps),
                'rejectedDocuments' => 0,
                'requested' => $requested,
                'requestsUrl' => $requestsUrl,
            ];
        }

        $documents = $provider->documents()->get();
        $canManage = ProviderAccess::allows('profile.manage');
        $steps = static::accountSteps($provider);

        // The plan step (always done) and the platform's review do not count towards the progress.
        $required = collect($steps)->whereNotIn('key', ['plan', 'review']);
        $completed = $required->where('done', true)->count();
        // What the owner sees counted: every row with a tick (the plan row too), out of every row but the review.
        $rows = collect($steps)->where('key', '!=', 'review');

        return [
            'provider' => $provider,
            'title' => __('provider.onboarding.title'),
            'description' => __('provider.onboarding.description'),
            // A rejected request is not "with the team": the owner sends it again once the steps are complete.
            'readyLabel' => match (true) {
                $provider->status === ProviderStatus::Rejected => __('store.onboarding.rejected_ready'),
                $provider->isDraft() => __('provider.onboarding.ready_to_send'),
                default => __('provider.onboarding.ready'),
            },
            'canSubmit' => $provider->isDraft() && $canManage && $completed === $required->count(),
            'canResubmit' => $provider->status === ProviderStatus::Rejected && $canManage && $completed === $required->count(),
            'steps' => $steps,
            'progress' => (int) round($rows->where('done', true)->count() / $rows->count() * 100),
            'completed' => $rows->where('done', true)->count(),
            'total' => $rows->count(),
            'next' => $required->firstWhere('done', false),
            'readyForReview' => $completed === $required->count(),
            'rejectedDocuments' => $documents->where('status', DocumentStatus::Rejected)->count(),
            'requested' => [],
            'requestsUrl' => null,
        ];
    }
}
