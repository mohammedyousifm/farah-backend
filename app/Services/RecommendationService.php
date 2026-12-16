<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PlanFeature;
use App\Http\Resources\VenueCardResource;
use App\Models\Activity;
use App\Models\BehaviorEvent;
use App\Models\RecommendationRule;
use App\Models\User;
use App\Models\Venue;
use App\Support\Geo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Rule-based recommendations (FR-AI-01/02). Each active rule contributes
 * candidate venues scored by its weight; results are merged and ranked.
 * A venue is matched through the activities it offers (their type and category).
 * Behaviour is only read for users who gave tracking consent.
 */
class RecommendationService
{
    /** What the customer did themselves weighs more than any rule an admin sets (those go up to about 40). */
    private const BOOKED = 60;

    private const BOOKED_AGAIN = 15;

    private const FAVORITE = 50;

    private const CLOSE_BY = 45;

    /** "Close by", in km. */
    private const CLOSE_KM = 5;

    /**
     * @param  array{lat: float, lng: float}|null  $point  the customer's position: only stores near it are listed
     * @return Collection<int, Venue>
     */
    public function forUser(?User $user, int $limit = 10, ?int $cityId = null, ?Venue $context = null, ?array $point = null): Collection
    {
        $scores = [];
        $signals = $this->signals($user, $context);
        $cityId ??= $user?->city_id;

        foreach (RecommendationRule::where('is_active', true)->get() as $rule) {
            $params = $rule->params ?? [];
            $take = (int) ($params['limit'] ?? 20);

            $ids = match ($rule->strategy) {
                'same_category' => $signals['categories'] ? $this->offering('category_id', $signals['categories'])->limit($take)->pluck('id') : collect(),
                'same_sector' => $signals['sectors'] ? $this->offering('sector_id', $signals['sectors'])->limit($take)->pluck('id') : collect(),
                'favorites_similar' => $signals['favorite_sectors'] ? $this->offering('sector_id', $signals['favorite_sectors'])->limit($take)->pluck('id') : collect(),
                'popular_in_city' => $cityId ? $this->base()->where('city_id', $cityId)->withCount('orders')->orderByDesc('orders_count')->limit($take)->pluck('id') : collect(),
                'trending' => $this->base()->where('published_at', '>=', now()->subDays((int) ($params['days'] ?? 14)))->orderByDesc('views_count')->limit($take)->pluck('id'),
                'top_rated' => $this->base()->where('rating_count', '>=', (int) ($params['min_reviews'] ?? 3))->orderByDesc('rating_avg')->limit($take)->pluck('id'),
                // "upcoming" made sense for dated events only; old rules with it behave as "latest".
                'latest', 'upcoming' => $this->base()->latest('published_at')->limit($take)->pluck('id'),
                default => collect(),
            };

            foreach ($ids->values() as $position => $id) {
                // Earlier positions inside a rule score slightly higher.
                $scores[$id] = ($scores[$id] ?? 0) + $rule->weight * (1 - $position / max($take, 1) / 2);
            }
        }

        // Places the customer booked (more for each time they came back) and the ones they marked as favourite.
        foreach ($this->bookedTimes($user) as $id => $times) {
            $scores[$id] = ($scores[$id] ?? 0) + self::BOOKED + self::BOOKED_AGAIN * min($times - 1, 4);
        }
        foreach ($user?->favorites()->pluck('venues.id') ?? [] as $id) {
            $scores[$id] = ($scores[$id] ?? 0) + self::FAVORITE;
        }

        // With a position: close by counts, and what is out of reach is not suggested at all.
        $distances = $point ? Geo::withDistance($this->base(), $point['lat'], $point['lng'], Geo::homeRadius())->get()->pluck('distance_km', 'id')->all() : null;
        if ($distances) {
            $scores = array_intersect_key($scores, $distances);
            foreach ($distances as $id => $km) {
                if ($km <= self::CLOSE_KM) {
                    $scores[$id] = ($scores[$id] ?? 0) + self::CLOSE_BY * (1 - $km / self::CLOSE_KM / 2);
                }
            }
        }

        unset($scores[$context?->id]);

        arsort($scores);
        // Stores whose plan includes "recommendations" take the first places (up to a third of the list).
        $ids = array_slice(array_values(array_unique([...$this->promoted($cityId, $context, max(1, intdiv($limit, 3)), $distances ?: null), ...array_keys($scores)])), 0, $limit);

        if ($ids === []) {
            return $this->cards($this->base(), $user)
                ->when($context, fn ($q) => $q->whereKeyNot($context->id))
                ->orderByDesc('is_featured')->orderByDesc('rating_avg')->latest('published_at')
                ->limit($limit)->get();
        }

        // Visible only: a place booked or marked earlier may have closed since.
        return $this->cards($this->base(), $user)->whereIn('id', $ids)->get()
            ->sortBy(fn (Venue $v) => array_search($v->id, $ids))->values();
    }

    /**
     * Stores like this one: they offer an activity of the same type or category. The same city comes first, then
     * the best rated. Nothing unrelated is added to fill the list: a store with no like shows none.
     *
     * @return Collection<int, Venue>
     */
    public function similarTo(Venue $venue, ?User $user, int $limit = 10): Collection
    {
        $own = $venue->activities()->where('is_active', true)->get(['sector_id', 'category_id']);
        $sectors = $own->pluck('sector_id')->filter()->unique()->values()->all();
        $categories = $own->pluck('category_id')->filter()->unique()->values()->all();
        if ($sectors === [] && $categories === []) {
            return new Collection;
        }

        return $this->cards($this->base(), $user)
            ->whereKeyNot($venue->id)
            ->whereHas('activities', fn ($q) => $q->where('is_active', true)
                ->where(fn ($w) => $w->whereIn('sector_id', $sectors)->orWhereIn('category_id', $categories)))
            ->orderByRaw('city_id = ? desc', [$venue->city_id])
            ->orderByDesc('rating_avg')->orderByDesc('rating_count')->latest('published_at')
            ->limit($limit)->get();
    }

    /** Eager loads what a venue card shows, including the user's favourite flag. */
    public function cards(Builder $query, ?User $user): Builder
    {
        return $query->with(VenueCardResource::RELATIONS)
            ->when($user, fn ($q) => $q->withExists(['favoritedBy as is_favorite' => fn ($f) => $f->where('users.id', $user->id)]));
    }

    /**
     * Visible venues of stores holding the "recommendations" plan feature, the user's city first, best rated first;
     * with a position, only those near it.
     *
     * @param  array<int, float>|null  $distances  venue id => km, of the venues near the customer
     * @return array<int, int>
     */
    private function promoted(?int $cityId, ?Venue $context, int $take, ?array $distances): array
    {
        $providers = app(SubscriptionService::class)->providerIdsWith(PlanFeature::Recommended);
        if ($providers === []) {
            return [];
        }

        return $this->base()->whereIn('provider_id', $providers)
            ->when($context, fn ($q) => $q->whereKeyNot($context->id))
            ->when($distances, fn ($q) => $q->whereIn('id', array_keys($distances)))
            ->when($cityId, fn ($q) => $q->orderByRaw('city_id = ? desc', [$cityId]))
            ->orderByDesc('rating_avg')->limit($take)->pluck('id')->all();
    }

    /** @return array<int, int> venue id => paid orders the customer made there */
    private function bookedTimes(?User $user): array
    {
        return $user
            ? $user->orders()->whereIn('status', [OrderStatus::Confirmed, OrderStatus::Completed])->toBase()
                ->selectRaw('venue_id, count(*) as times')->groupBy('venue_id')->pluck('times', 'venue_id')->map(fn ($n) => (int) $n)->all()
            : [];
    }

    private function base(): Builder
    {
        return Venue::visible();
    }

    /** Visible venues with an active activity whose $column is one of $ids. */
    private function offering(string $column, array $ids): Builder
    {
        return $this->base()
            ->whereHas('activities', fn ($q) => $q->where('is_active', true)->whereIn($column, $ids))
            ->orderByDesc('rating_avg');
    }

    private function signals(?User $user, ?Venue $context): array
    {
        $signals = ['categories' => [], 'sectors' => [], 'favorite_sectors' => []];
        $venueIds = $context ? [$context->id] : [];

        if ($user) {
            $signals['favorite_sectors'] = $this->activityColumn($user->favorites()->pluck('venues.id')->all(), 'sector_id');
            // Places the customer already booked say what they like to play.
            $venueIds = array_merge($venueIds, $user->orders()->latest('id')->limit(20)->pluck('venue_id')->all());

            if ($user->tracking_consent) {
                $viewed = BehaviorEvent::where('user_id', $user->id)
                    ->whereIn('name', ['view_venue', 'start_booking', 'purchase'])
                    ->where('subject_type', (new Venue)->getMorphClass())
                    ->where('created_at', '>=', now()->subDays(60))
                    ->latest('id')->limit(50)->pluck('subject_id');
                $venueIds = array_merge($venueIds, $viewed->all());
            }
        }

        $signals['categories'] = $this->activityColumn($venueIds, 'category_id');
        $signals['sectors'] = $this->activityColumn($venueIds, 'sector_id');

        return $signals;
    }

    /** Distinct sector / category ids of the active activities of these venues. */
    private function activityColumn(array $venueIds, string $column): array
    {
        $venueIds = array_values(array_unique(array_filter($venueIds)));

        if ($venueIds === []) {
            return [];
        }

        return Activity::whereIn('venue_id', $venueIds)->where('is_active', true)
            ->whereNotNull($column)->distinct()->pluck($column)->all();
    }
}
