<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Customer\AvailabilityRequest;
use App\Http\Requests\Api\Customer\VenueIndexRequest;
use App\Http\Resources\ProviderProfileResource;
use App\Http\Resources\PublicReviewResource;
use App\Http\Resources\VenueCardResource;
use App\Http\Resources\VenueResource;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\Provider;
use App\Models\Venue;
use App\Services\AvailabilityService;
use App\Services\RecommendationService;
use App\Services\SubscriptionService;
use App\Support\ArabicSearch;
use App\Support\Geo;
use App\Support\Like;
use App\Support\Promoted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Customer-facing discovery: search, filters, venue details, free slots, reviews, recommendations. */
class VenueController extends Controller
{
    public function index(VenueIndexRequest $request): AnonymousResourceCollection
    {
        $query = $this->withFavorite(Venue::visible()->with(VenueCardResource::RELATIONS), $request);

        // Every word typed must be found somewhere: the venue's name, summary or address, its city, one of its
        // activities, or the type / category of an activity («قيمنق», «ألعاب»). Spelling variants are folded.
        foreach (ArabicSearch::words((string) $request->q) as $spellings) {
            $in = function (Builder $where, array $columns) use ($spellings): void {
                $where->where(function (Builder $any) use ($columns, $spellings) {
                    foreach ($columns as $column) {
                        foreach ($spellings as $spelling) {
                            $any->orWhereRaw(ArabicSearch::column($column).' like ?', [Like::contains($spelling)]);
                        }
                        if (($loose = ArabicSearch::loose(end($spellings))) !== null) {
                            $any->orWhereRaw(ArabicSearch::column($column, true).' like ?', [Like::contains($loose)]);
                        }
                    }
                });
            };

            $query->where(function (Builder $w) use ($in) {
                $in($w, ['venues.name_ar', 'venues.name_en', 'venues.summary_ar', 'venues.address']);
                $w->orWhereHas('city', fn (Builder $c) => $in($c, ['cities.name_ar', 'cities.name_en']))
                    ->orWhereHas('activities', fn (Builder $a) => $a->where('is_active', true)->where(function (Builder $n) use ($in) {
                        $in($n, ['activities.name_ar', 'activities.name_en']);
                        $n->orWhereHas('sector', fn (Builder $s) => $in($s, ['sectors.name_ar', 'sectors.name_en']))
                            ->orWhereHas('category', fn (Builder $c) => $in($c, ['categories.name_ar', 'categories.name_en']));
                    }));
            });
        }

        // A venue has no sector of its own: it matches through the activities it offers.
        if ($request->sector_id || $request->category_id) {
            $query->whereHas('activities', fn ($a) => $a->where('is_active', true)
                ->when($request->sector_id, fn ($w, $v) => $w->where('sector_id', $v))
                ->when($request->category_id, fn ($w, $v) => $w->where(fn ($c) => $c->where('category_id', $v)
                    ->orWhereIn('category_id', fn ($sub) => $sub->select('id')->from('categories')->where('parent_id', $v)))));
        }

        $query
            ->when($request->city_id, fn ($q, $v) => $q->where('city_id', $v))
            ->when($request->provider_id, fn ($q, $v) => $q->where('provider_id', $v))
            ->when($request->filled('price_min'), fn ($q) => $q->where('min_price', '>=', $request->price_min))
            ->when($request->filled('price_max'), fn ($q) => $q->where('min_price', '<=', $request->price_max))
            ->when($request->audience, fn ($q, $v) => $q->whereIn('audience', [$v, 'all']))
            ->when($request->boolean('featured'), fn ($q) => $q->where('is_featured', true));

        // The phone's point if it sent one, else the location saved in the customer's profile.
        $point = $request->filled('lat') && $request->filled('lng')
            ? ['lat' => (float) $request->lat, 'lng' => (float) $request->lng]
            : $request->user('sanctum')?->location();
        $hasGeo = $point !== null;
        if ($hasGeo) {
            Geo::withDistance($query, $point['lat'], $point['lng'], $request->filled('radius') ? (float) $request->radius : null);
        }

        // "Nearest" and "recommended" (what the app opens with): the stores that pay first, then everyone by
        // distance or rating. A sort the customer picks by price, rating or date is left as it is.
        match ($request->input('sort', $hasGeo ? 'nearest' : 'recommended')) {
            'latest' => $query->latest('published_at'),
            'price' => $query->orderBy('min_price'),
            'rating' => $query->orderByDesc('rating_avg')->orderByDesc('rating_count'),
            'nearest' => $hasGeo ? Geo::orderByDistance($this->paidFirst($query, true)) : $this->recommended($query),
            default => $this->recommended($query, $hasGeo),
        };

        return VenueCardResource::collection($query->orderBy('venues.id')->paginate($request->integer('per_page', 20))->withQueryString());
    }

    public function show(Request $request, string $venue): VenueResource
    {
        $model = $this->withFavorite(Venue::visible(), $request)
            ->where(fn ($q) => ctype_digit($venue) ? $q->whereKey($venue) : $q->where('slug', $venue))
            ->with(VenueResource::RELATIONS)
            ->firstOrFail();

        Venue::whereKey($model->id)->toBase()->increment('views_count');

        return new VenueResource($model);
    }

    public function reviews(Request $request, int $venue): AnonymousResourceCollection
    {
        $model = Venue::visible()->findOrFail($venue);
        // A review the signed-in reader has reported is no longer shown to them.
        $reader = $request->user('sanctum');
        $reviews = $model->reviews()->published()
            ->when($reader, fn ($q) => $q->whereDoesntHave('reports', fn ($r) => $r->where('user_id', $reader->id)))
            ->with('user')->latest()->paginate(20);

        return PublicReviewResource::collection($reviews)->additional(['meta' => [
            'rating_avg' => $model->rating_avg,
            'rating_count' => $model->rating_count,
            'distribution' => $model->reviews()->published()
                ->selectRaw('rating, COUNT(*) as total')->groupBy('rating')->pluck('total', 'rating'),
        ]]);
    }

    public function similar(Request $request, int $venue, RecommendationService $recommendations): AnonymousResourceCollection
    {
        $model = Venue::visible()->findOrFail($venue);

        return VenueCardResource::collection(
            $recommendations->similarTo($model, $request->user('sanctum'), min($request->integer('limit', 10) ?: 10, 30))
        );
    }

    public function recommendations(Request $request, RecommendationService $recommendations): AnonymousResourceCollection
    {
        $user = $request->user('sanctum');

        return VenueCardResource::collection(
            $recommendations->forUser($user, min($request->integer('limit', 10) ?: 10, 30), $request->integer('city_id') ?: $user?->city_id, point: $user?->location())
        );
    }

    /**
     * Every slot of the activity on one day, per resource (table, lane, ...), with its state:
     * available | booked | past | closed (beyond the venue's advance booking window).
     */
    public function availability(AvailabilityRequest $request, int $activity, AvailabilityService $availability): JsonResponse
    {
        $model = Activity::where('is_active', true)
            ->whereHas('venue', fn ($q) => $q->withoutTrashed()->visible())
            ->with(['venue.hours', 'resources'])
            ->findOrFail($activity);

        $timezone = AvailabilityService::timezone();
        $now = CarbonImmutable::now($timezone);
        $day = $availability->forDate($model, $request->input('date') ?: $now->format('Y-m-d'));

        // After midnight in a venue that closes late (14:00 → 03:00): the hours still open tonight belong to
        // yesterday's working day. Asked for "today", they are listed first, so the customer at 00:30 can book
        // 01:00 and 02:00 without knowing about working days.
        $tonight = [];
        if ($day['date'] === $now->format('Y-m-d')) {
            $yesterday = $now->subDay()->format('Y-m-d');
            $window = $availability->window($model->venue, $yesterday);

            if ($window && $window[1]->greaterThan($now) && $window[1]->format('Y-m-d') === $day['date']) {
                foreach ($availability->day($model, $yesterday)['resources'] as $row) { // holds were released by forDate() above
                    $tonight[$row['resource']->id] = array_values(array_filter($row['slots'], fn (array $slot) => $slot['status'] !== 'past'
                        && $slot['starts_at']->setTimezone($timezone)->format('Y-m-d') === $day['date']));
                }
                if (array_filter($tonight) !== [] && ! $day['is_open']) {
                    // Closed today as a working day, yet still open now from last night.
                    $day = ['is_open' => true, 'opens_at' => '00:00', 'closes_at' => $window[1]->format('H:i')] + $day;
                }
            }
        }

        // Times this customer holds with an order not paid yet: the app shows "complete payment" on them
        // instead of "booked", so the customer does not take the hold for somebody else's booking.
        $mine = [];
        if ($customer = $request->user('sanctum')) {
            $mine = Booking::query()
                ->where('activity_id', $model->id)
                ->whereHas('order', fn ($q) => $q->where('user_id', $customer->id)
                    ->where('status', OrderStatus::PendingPayment)->where('expires_at', '>', now()))
                ->get(['order_id', 'resource_id', 'starts_at', 'ends_at'])
                ->map(fn ($b) => [$b->resource_id, $b->starts_at->getTimestamp(), $b->ends_at->getTimestamp(), $b->order_id])->all();
        }
        $unpaid = function (int $resourceId, array $slot) use ($mine): ?int {
            foreach ($mine as [$resource, $from, $to, $orderId]) {
                if ($resource === $resourceId && $slot['status'] === 'booked'
                    && $slot['starts_at']->getTimestamp() >= $from && $slot['starts_at']->getTimestamp() < $to) {
                    return $orderId;
                }
            }

            return null;
        };

        return response()->json(['data' => [
            'activity_id' => $model->id,
            'venue_id' => $model->venue_id,
            'date' => $day['date'],
            'timezone' => $day['timezone'],
            'is_open' => $day['is_open'],
            'opens_at' => $day['opens_at'],
            'closes_at' => $day['closes_at'],
            'slot_minutes' => $day['slot_minutes'],
            'slot_price' => $day['slot_price'],
            'currency' => config('farah.currency'),
            'min_slots' => $model->min_slots,
            'max_slots' => $model->max_slots,
            'resources' => collect($day['resources'])->map(fn (array $row) => [
                'id' => $row['resource']->id,
                'name' => $row['resource']->tr('name'),
                'slots' => array_map(fn (array $slot) => [
                    'starts_at' => $slot['starts_at']->toIso8601String(),
                    'ends_at' => $slot['ends_at']->toIso8601String(),
                    'time' => $slot['starts_at']->setTimezone($timezone)->format('H:i'),
                    'end_time' => $slot['ends_at']->setTimezone($timezone)->format('H:i'),
                    'status' => $slot['status'],
                    // the customer's own unpaid order holding this time (null for everyone else)
                    'unpaid_order_id' => $unpaid($row['resource']->id, $slot),
                    // true = left over from last night's opening hours (listed before today's own slots)
                    'tonight' => $slot['tonight'] ?? false,
                ], [...array_map(fn (array $slot) => $slot + ['tonight' => true], $tonight[$row['resource']->id] ?? []), ...$row['slots']]),
            ])->values(),
        ]]);
    }

    public function provider(Request $request, Provider $provider): ProviderProfileResource
    {
        abort_unless($provider->isApproved(), 404);

        $provider->load(['city', 'sectors' => fn ($q) => $q->wherePivot('status', 'approved')]);
        $provider->setRelation('venues', $this->withFavorite(
            Venue::visible()->where('provider_id', $provider->id)->with(VenueCardResource::RELATIONS), $request
        )->orderByDesc('is_featured')->orderByDesc('rating_avg')->limit(50)->get());

        return new ProviderProfileResource($provider);
    }

    /** Stores that pay first, then featured, then the best rated. */
    private function recommended(Builder $query, bool $hasGeo = false): Builder
    {
        return $this->paidFirst($query, $hasGeo)->orderByDesc('is_featured')->orderByDesc('rating_avg')->orderByDesc('rating_count');
    }

    /** Premium stores, then professional ones; with a position, only those near the customer. */
    private function paidFirst(Builder $query, bool $hasGeo): Builder
    {
        return Promoted::tiers($query, app(SubscriptionService::class)->searchTiers(), $hasGeo ? Geo::homeRadius() : null);
    }

    private function withFavorite(Builder $query, Request $request): Builder
    {
        $userId = $request->user('sanctum')?->id;

        return $userId
            ? $query->withExists(['favoritedBy as is_favorite' => fn ($q) => $q->where('users.id', $userId)])
            : $query;
    }
}
