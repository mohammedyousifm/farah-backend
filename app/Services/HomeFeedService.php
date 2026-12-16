<?php

namespace App\Services;

use App\Enums\PlanFeature;
use App\Enums\ProviderStatus;
use App\Models\Category;
use App\Models\HomeSection;
use App\Models\HomeSectionItem;
use App\Models\Provider;
use App\Models\Sector;
use App\Models\User;
use App\Models\Venue;
use App\Support\Geo;
use App\Support\Promoted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Builds the flexible home screen from admin-managed, schedulable sections.
 * Each section resolves to a list of venues / categories / sectors / providers
 * or manual banner items (image, video, GIF).
 */
class HomeFeedService
{
    public function __construct(
        private RecommendationService $recommendations,
        private SubscriptionService $subscriptions,
    ) {}

    /**
     * @param  array{lat: float, lng: float}|null  $point  the customer's position: venue and store rows keep to what is
     *                                                     near them (config farah.api.home_radius_km), each row in its own order
     * @return Collection<int, array{section: HomeSection, items: Collection}>
     */
    public function build(?User $user, ?int $cityId = null, ?array $point = null): Collection
    {
        $sections = HomeSection::live()->with('items')->get();

        // A position with nothing around it (travelling, abroad, an old saved point) says nothing useful:
        // the page then follows the customer's city as if no position was shared.
        if ($point && ! Geo::withDistance(Venue::visible(), $point['lat'], $point['lng'], $this->radius())->exists()) {
            $point = null;
        }

        // Stores whose plan includes the moving banner get a slide in the first banner; with no banner set up
        // by the admins, one is opened for them at the top of the page.
        $banner = $sections->firstWhere('type', 'banner');
        if (! $banner && $this->sliderVenues()->isNotEmpty()) {
            $sections->prepend(new HomeSection(['type' => 'banner', 'layout' => 'hero', 'source' => 'manual', 'max_items' => 10]));
        }

        return $sections
            ->map(fn (HomeSection $section) => ['section' => $section, 'items' => $this->resolve($section, $user, $cityId, $point)])
            ->filter(fn ($row) => $row['items']->isNotEmpty())
            ->values();
    }

    public function resolve(HomeSection $section, ?User $user, ?int $cityId, ?array $point = null): Collection
    {
        $params = $section->source_params ?? [];
        $limit = $section->max_items;

        if ($section->type === 'banner') {
            return $this->isFirstBanner($section) ? $this->manual($section)->concat($this->slides()) : $this->manual($section);
        }
        if ($section->source === 'manual' && $section->type !== 'venues') {
            return $this->manual($section);
        }

        return match ($section->type) {
            'venues' => $this->venues($section, $params, $limit, $user, $cityId, $point),
            'categories' => Category::where('is_active', true)->whereNull('parent_id')
                ->when($params['sector_id'] ?? null, fn ($q, $id) => $q->where('sector_id', $id))
                ->orderBy('sort_order')->limit($limit)->get(),
            // Only activity types the customer can actually book somewhere: a tile never opens an empty list.
            'sectors' => Sector::where('is_active', true)
                ->whereHas('activities', fn ($a) => $a->where('is_active', true)->whereHas('venue', fn ($v) => $v->withoutTrashed()->visible()))
                ->orderBy('sort_order')->limit($limit)->get(),
            // Best rated first; with a position, only the stores near the customer.
            'providers' => $point
                ? $this->withDistances($this->providersWithPicture()->orderByDesc('rating_avg')->get(), $point)
                    ->filter(fn ($provider) => $provider->distance_km === null || $provider->distance_km <= $this->radius())->take($limit)->values()
                : $this->providersWithPicture()->orderByDesc('rating_avg')->limit($limit)->get(),
            default => collect(),
        };
    }

    /**
     * Approved providers, each with the picture of its store at hand: a business that uploaded no logo is shown
     * with its store's picture in the row, not with a blank icon (one sub-select, no query per provider).
     */
    private function providersWithPicture(): Builder
    {
        return Provider::where('status', ProviderStatus::Approved)->select('providers.*')->addSelect([
            'store_picture' => Venue::select('cover_image')->whereColumn('provider_id', 'providers.id')
                ->whereNotNull('cover_image')->whereNull('deleted_at')->orderBy('id')->limit(1),
        ]);
    }

    private function venues(HomeSection $section, array $params, int $limit, ?User $user, ?int $cityId, ?array $point): Collection
    {
        if ($section->source === 'recommended') {
            $venues = $this->recommendations->forUser($user, $limit, $cityId);

            // The recommendation order is kept; the position only adds the distance shown on each card.
            return $point ? $this->withDistances($venues, $point) : $venues;
        }

        $query = $this->recommendations->cards(Venue::visible(), $user)
            ->when($cityId && ! $point, fn ($q) => $q->where('city_id', $cityId));

        // With the customer's position a row keeps its meaning ("top rated" is sorted by rating, "new" by date)
        // and lists only what is near them. A venue with no map point counts as near in the customer's own city.
        if ($point) {
            // A box around the customer first (plain column comparisons), then the exact distance inside it.
            $dLat = $this->radius() / 111;
            $dLng = $this->radius() / (111 * max(0.1, cos(deg2rad($point['lat']))));

            Geo::withDistance($query, $point['lat'], $point['lng'])
                ->where(fn ($near) => $near
                    ->where(fn ($none) => $none->whereNull('venues.lat')->where('venues.city_id', (int) $cityId))
                    ->orWhere(fn ($box) => $box
                        ->whereBetween('venues.lat', [$point['lat'] - $dLat, $point['lat'] + $dLat])
                        ->whereBetween('venues.lng', [$point['lng'] - $dLng, $point['lng'] + $dLng])))
                ->havingRaw('(distance_km IS NULL OR distance_km <= ?)', [$this->radius()]);
        }

        // Venues are matched to a sector / category through their active activities.
        $offering = fn (string $column, mixed $id) => $query
            ->whereHas('activities', fn ($q) => $q->where('is_active', true)->where($column, $id ?? 0))
            ->orderByDesc('is_featured')->orderByDesc('rating_avg');

        // "Featured" rows also carry the stores whose plan includes the home-page feature, and those come first.
        $planned = $section->source === 'featured' ? $this->subscriptions->providerIdsWith(PlanFeature::HomeFeatured) : [];

        match ($section->source) {
            'manual' => $query->whereIn('id', $section->items->where('link_type', 'venue')->pluck('link_value')),
            'featured' => Promoted::first($query->where(fn ($q) => $q->where('is_featured', true)->orWhereIn('venues.provider_id', $planned)), $planned, 'venues.provider_id')
                ->orderByDesc('rating_avg'),
            // Only stores customers have rated: an unrated store is not "top rated".
            'top_rated' => $query->where('rating_count', '>', 0)->orderByDesc('rating_avg')->orderByDesc('rating_count'),
            'popular' => $query->withCount('orders')->orderByDesc('orders_count'),
            'category' => $offering('category_id', $params['category_id'] ?? null),
            'sector' => $offering('sector_id', $params['sector_id'] ?? null),
            // "upcoming" belonged to dated events; sections still set to it list the newest venues.
            default => $query->latest('published_at'),
        };

        return $query->limit($limit)->get();
    }

    /** Sets `distance_km` from the point on each loaded venue / provider (null without coordinates); the order is kept. */
    private function withDistances(Collection $rows, array $point): Collection
    {
        return $rows->each(function ($row) use ($point) {
            $row->distance_km = $row->lat !== null && $row->lng !== null
                ? Geo::km($point['lat'], $point['lng'], (float) $row->lat, (float) $row->lng)
                : null;
        });
    }

    /** How far from the customer a venue may be to appear on their home page, in km. */
    private function radius(): float
    {
        return (float) max(1, (int) config('farah.api.home_radius_km', 75));
    }

    /** Is this the banner that carries the plan slides (the first live banner, or the one opened for them)? */
    private function isFirstBanner(HomeSection $section): bool
    {
        $first = once(fn () => HomeSection::live()->where('type', 'banner')->value('id'));

        return ! $section->exists || $section->id === $first;
    }

    /** One slide per store with the "moving banner" plan feature: its cover, its name, a tap opens it. */
    private function slides(): Collection
    {
        return $this->sliderVenues()->map(fn (Venue $venue) => new HomeSectionItem([
            'title_ar' => $venue->name_ar,
            'title_en' => $venue->name_en,
            'media_type' => 'image',
            'media_url' => $venue->coverUrl(),
            'link_type' => 'venue',
            'link_value' => (string) $venue->id,
        ]));
    }

    /** Visible venues with a cover photo whose store's plan includes the moving banner (memoized per request). */
    private function sliderVenues(): Collection
    {
        return once(function () {
            $providers = $this->subscriptions->providerIdsWith(PlanFeature::HomeSlider);

            return $providers === [] ? collect() : Venue::visible()->whereIn('provider_id', $providers)
                // a slide needs a picture: the business logo (or a cover kept from before)
                ->where(fn ($q) => $q->whereNotNull('cover_image')->orWhereHas('provider', fn ($p) => $p->whereNotNull('logo')))
                ->with('provider')->orderByDesc('rating_avg')->limit(10)->get();
        });
    }

    private function manual(HomeSection $section): Collection
    {
        // An item that opens a store is shown only while customers can open that store.
        $linked = $section->items->where('link_type', 'venue')->pluck('link_value')->filter()->map(fn ($id) => (int) $id);
        $open = $linked->isEmpty() ? collect() : Venue::visible()->whereIn('id', $linked)->pluck('id');

        return $section->items
            ->filter(fn (HomeSectionItem $item) => $item->is_active !== false && ($item->link_type !== 'venue' || $open->contains((int) $item->link_value)))
            ->values();
    }
}
