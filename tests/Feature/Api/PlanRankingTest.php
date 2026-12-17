<?php

namespace Tests\Feature\Api;

use App\Enums\OrderStatus;
use App\Enums\PlanFeature;
use App\Models\HomeSection;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\RecommendationRule;
use App\Models\User;
use App\Models\Venue;
use App\Services\HomeFeedService;
use App\Services\RecommendationService;
use App\Services\SubscriptionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Provider\ProviderPanelTestCase;

/** Who is shown first in the app: premium stores, then professional ones, then the rest, the nearest first inside each. */
class PlanRankingTest extends ProviderPanelTestCase
{
    private const PRO = [PlanFeature::HomeFeatured, PlanFeature::Seo];

    private const PREMIUM = [PlanFeature::SearchBoost, PlanFeature::HomeFeatured, PlanFeature::HomeSlider, PlanFeature::Recommended, PlanFeature::Seo];

    protected function setUp(): void
    {
        parent::setUp();
        $this->venue->forceDelete(); // each test sets up its own stores
    }

    /** A rated store $km north of the city centre, on a plan with these features. */
    private function store(string $name, float $km, float $rating, array $features = []): Venue
    {
        $provider = $this->provider(null, $name);
        $provider->update(['rating_avg' => $rating, 'lat' => $this->city->lat + $km / 111, 'lng' => $this->city->lng]);
        $venue = $this->venue($provider, ['name_ar' => $name, 'cover_image' => 'venues/x.jpg', 'lat' => $this->city->lat + $km / 111, 'lng' => $this->city->lng]);
        $venue->forceFill(['rating_avg' => $rating, 'rating_count' => 5])->save();

        if ($features !== []) {
            $plan = Plan::create(['name_ar' => $name, 'name_en' => $name, 'price' => 499, 'duration_days' => 30]);
            foreach ($features as $feature) {
                $plan->items()->create(['feature' => $feature]);
            }
            app(SubscriptionService::class)->assign($provider, $plan, $this->admin);
        }

        return $venue;
    }

    private function paidOrder(User $customer, Venue $venue): void
    {
        Order::create([
            'number' => 'T-'.Order::count(), 'user_id' => $customer->id, 'venue_id' => $venue->id, 'provider_id' => $venue->provider_id,
            'status' => OrderStatus::Completed, 'subtotal' => 100, 'total' => 100,
        ]);
    }

    private function point(): array
    {
        return ['lat' => (float) $this->city->lat, 'lng' => (float) $this->city->lng];
    }

    private function section(string $type, string $source): HomeSection
    {
        return HomeSection::create(['title_ar' => $source, 'type' => $type, 'layout' => 'carousel', 'source' => $source, 'max_items' => 10, 'is_active' => true, 'sort_order' => 1]);
    }

    private function resolve(HomeSection $section, bool $withPoint = true): Collection
    {
        return app(HomeFeedService::class)->resolve($section, null, $this->city->id, $withPoint ? $this->point() : null);
    }

    public function test_search_lists_premium_then_professional_then_the_rest_the_nearest_first_inside_each(): void
    {
        $free = $this->store('free near', 1, 5);
        $freeFar = $this->store('free far', 9, 5);
        $pro = $this->store('pro near', 2, 1, self::PRO);
        $proFar = $this->store('pro far', 8, 5, self::PRO);
        $premium = $this->store('premium near', 6, 1, self::PREMIUM);
        $premiumFar = $this->store('premium far', 12, 5, self::PREMIUM);
        $otherCity = $this->store('premium other city', 400, 5, self::PREMIUM);

        $ids = fn (string $query) => collect($this->getJson('/api/v1/venues?'.$query)->assertOk()->json('data'))->pluck('id')->all();
        $at = http_build_query($this->point());
        $expected = [$premium->id, $premiumFar->id, $pro->id, $proFar->id, $free->id, $freeFar->id, $otherCity->id];

        $this->assertSame($expected, $ids($at)); // the app's default with a position
        $this->assertSame($expected, $ids($at.'&sort=nearest&sector_id='.$this->sector->id)); // an activity type tapped
        $this->assertSame($expected, $ids($at.'&sort=nearest&q='.urlencode($this->sector->name_ar))); // typed in search

        // No position: the plans still come first, then the best rated.
        $this->assertSame([$premiumFar->id, $otherCity->id, $premium->id, $proFar->id, $pro->id, $free->id, $freeFar->id], $ids(''));
        // A sort the customer picks is not touched.
        $this->assertSame($free->id, $ids('sort=rating')[0]);
    }

    public function test_the_top_banner_is_for_premium_stores_and_falls_back_to_the_top_stores(): void
    {
        $best = $this->store('best', 1, 4.9);
        $booked = $this->store('booked', 2, 4.5);
        $quiet = $this->store('quiet', 3, 4.5);
        $this->paidOrder($this->customer(), $booked);
        $banner = $this->section('banner', 'manual');
        $banner->items()->create(['title_ar' => 'متجر', 'media_type' => 'image', 'media_url' => 'https://example.com/a.jpg', 'link_type' => 'venue', 'link_value' => $quiet->id]);
        $banner->items()->create(['title_ar' => 'عرض', 'media_type' => 'image', 'media_url' => 'https://example.com/b.jpg']);
        $slides = fn () => $this->resolve($banner->fresh('items'))->pluck('title_ar')->all();

        // Nobody on premium: rating, then bookings. The admin's own offer follows.
        $this->assertSame(['best', 'booked', 'quiet', 'عرض'], $slides());

        // A professional plan does not open the banner; premium does, nearest first.
        $this->store('pro', 1, 5, self::PRO);
        $this->store('premium far', 9, 5, self::PREMIUM);
        $this->store('premium near', 4, 1, self::PREMIUM);
        $this->assertSame(['premium near', 'premium far', 'عرض'], $slides());
    }

    public function test_banner_pictures_are_sent_at_phone_size_not_as_uploaded(): void
    {
        Storage::fake('public');
        foreach (['venues/cover.jpg', 'home/offer.jpg'] as $path) {
            Storage::disk('public')->put($path, UploadedFile::fake()->image('p.jpg', 2400, 1500)->getContent());
        }
        $this->store('best', 1, 4.9)->update(['cover_image' => 'venues/cover.jpg']);
        $banner = $this->section('banner', 'manual');
        $banner->items()->create(['title_ar' => 'عرض', 'media_type' => 'image', 'media_path' => 'home/offer.jpg']);

        $urls = $this->resolve($banner->fresh('items'))->map(fn ($item) => $item->mediaSrc())->all();

        $this->assertCount(2, $urls);
        foreach (['venues/cover', 'home/offer'] as $i => $name) {
            $this->assertStringEndsWith("/thumbs/1080/{$name}.webp", $urls[$i]);
            $this->assertSame(1080, getimagesizefromstring(Storage::disk('public')->get("thumbs/1080/{$name}.webp"))[0]);
        }
    }

    public function test_featured_rows_put_paying_stores_first_and_are_never_empty_without_them(): void
    {
        $rated = $this->store('rated', 1, 5);
        $marked = $this->store('marked', 2, 2);
        $marked->update(['is_featured' => true]);
        $venues = $this->section('venues', 'featured');
        $providers = $this->section('providers', 'top_rated');
        $this->assertSame([$marked->id, $rated->id], $this->resolve($venues)->pluck('id')->all());

        $proFar = $this->store('pro far', 8, 5, self::PRO);
        $pro = $this->store('pro', 3, 1, self::PRO);
        $premium = $this->store('premium', 9, 1, self::PREMIUM);
        $this->assertSame([$premium->id, $pro->id, $proFar->id, $marked->id, $rated->id], $this->resolve($venues)->pluck('id')->all());
        $this->assertSame([$premium->id, $proFar->id, $pro->id, $marked->id, $rated->id], $this->resolve($venues, false)->pluck('id')->all());

        $this->assertSame([$premium->provider_id, $proFar->provider_id, $pro->provider_id, $rated->provider_id, $marked->provider_id],
            $this->resolve($providers)->pluck('id')->intersect([$premium->provider_id, $proFar->provider_id, $pro->provider_id, $rated->provider_id, $marked->provider_id])->values()->all());
    }

    public function test_featured_providers_are_near_the_customer_even_when_only_their_store_has_a_map_point(): void
    {
        $near = $this->store('near', 2, 1);
        $away = $this->store('away', 400, 5, self::PREMIUM);
        Provider::whereKey([$near->provider_id, $away->provider_id])->update(['lat' => null, 'lng' => null]);
        $section = $this->section('providers', 'top_rated');

        $this->assertNotContains($away->provider_id, $this->resolve($section)->pluck('id')->all());
        $this->assertContains($near->provider_id, $this->resolve($section)->pluck('id')->all());
        $this->assertEqualsWithDelta(2, $this->resolve($section)->firstWhere('id', $near->provider_id)->distance_km, 0.1);
        $this->assertContains($away->provider_id, $this->resolve($section, false)->pluck('id')->all()); // no position: everyone
    }

    public function test_suggestions_follow_what_the_customer_booked_marked_and_has_close_by(): void
    {
        $customer = $this->customer();
        $plain = $this->store('plain', 20, 5);
        $close = $this->store('close', 2, 1);
        $favourite = $this->store('favourite', 30, 1);
        $once = $this->store('once', 30, 1);
        $often = $this->store('often', 30, 1);
        $away = $this->store('away', 400, 5);
        foreach ([$once, $often, $often, $often, $away] as $venue) {
            $this->paidOrder($customer, $venue);
        }
        $customer->favorites()->attach($favourite);

        RecommendationRule::query()->delete(); // the customer's own history alone
        $ids = app(RecommendationService::class)->forUser($customer->fresh(), 10, $this->city->id, point: $this->point())->pluck('id')->all();

        $this->assertSame([$often->id, $once->id, $favourite->id, $close->id], $ids);
        $this->assertNotContains($plain->id, $ids);
        $this->assertNotContains($away->id, $ids); // booked, but in another city
    }
}
