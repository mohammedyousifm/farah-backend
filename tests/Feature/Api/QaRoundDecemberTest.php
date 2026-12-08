<?php

namespace Tests\Feature\Api;

use App\Enums\UserType;
use App\Models\Order;
use App\Models\Review;
use App\Models\Sector;
use App\Services\VenueService;
use App\Support\ArabicSearch;
use Laravel\Sanctum\Sanctum;

/** Fixes from the QA round of 2026-12-06: withdrawing an unpaid order, team accounts, public reviews, search. */
class QaRoundDecemberTest extends ApiTestCase
{
    public function test_a_customer_withdraws_an_unpaid_order_and_the_time_is_free_again(): void
    {
        $venue = $this->venue($this->provider());
        $customer = $this->customer();
        Sanctum::actingAs($customer);
        $line = $this->line($venue, 1, null, $venue->activities->first()->resources->first()->id);

        $order = $this->postJson('/api/v1/bookings', $line)->assertCreated()->json('data.order');

        $this->postJson("/api/v1/orders/{$order['id']}/withdraw")->assertOk();
        $this->getJson("/api/v1/orders/{$order['id']}")->assertOk()->assertJsonPath('data.status.value', 'cancelled');
        // A second time there is nothing left to withdraw.
        $this->postJson("/api/v1/orders/{$order['id']}/withdraw")->assertStatus(409)->assertJsonPath('code', 'order_not_pending');
        // The same table and time can be booked again at once.
        $this->postJson('/api/v1/bookings', $line)->assertCreated();

        // Someone else's order is not found.
        Sanctum::actingAs($this->customer('+966502222222'));
        $other = Order::where('user_id', $customer->id)->latest('id')->firstOrFail();
        $this->postJson("/api/v1/orders/{$other->id}/withdraw")->assertNotFound();
    }

    public function test_a_team_account_does_not_sign_in_to_the_customer_app(): void
    {
        $this->customer('+966503030303', ['email' => 'team@farah.sa', 'email_verified_at' => now(), 'type' => UserType::Admin]);

        $this->postJson('/api/v1/auth/otp/request', ['identifier' => 'team@farah.sa'])->assertStatus(403)->assertJsonPath('code', 'staff_not_allowed');
        $this->postJson('/api/v1/auth/otp/verify', ['identifier' => '+966503030303', 'code' => '1234'])->assertStatus(403);
    }

    public function test_public_reviews_show_a_first_name_and_plain_text_only(): void
    {
        $venue = $this->venue($this->provider());
        $customer = $this->customer('+966504040404', ['name' => 'فيصل الغامدي']);
        Sanctum::actingAs($customer);
        $order = $this->postJson('/api/v1/bookings', $this->line($venue, 1))->assertCreated()->json('data.order');
        Review::create(['user_id' => $customer->id, 'venue_id' => $venue->id, 'provider_id' => $venue->provider_id, 'order_id' => $order['id'],
            'rating' => 5, 'comment' => 'ممتاز <b>جداً</b>', 'provider_reply' => 'شكراً <script>alert(1)</script>لك', 'status' => 'published']);

        $review = $this->getJson("/api/v1/venues/{$venue->id}/reviews")->assertOk()->json('data.0');

        $this->assertSame(['name' => 'فيصل'], $review['user']);
        $this->assertArrayNotHasKey('order_id', $review);
        $this->assertSame('ممتاز جداً', $review['comment']);
        $this->assertSame('شكراً alert(1)لك', $review['provider_reply']);
    }

    public function test_search_finds_a_name_typed_with_the_article_or_another_vowel(): void
    {
        $this->venue($this->provider(), ['name_ar' => 'صالة بولينج الكورنيش']);

        foreach (['بولينج', 'البولينج', 'بولنج', 'الكورنيش'] as $typed) {
            $this->getJson('/api/v1/venues?q='.urlencode($typed))->assertOk()->assertJsonCount(1, 'data');
        }
        $this->getJson('/api/v1/venues?q='.urlencode('كارتنج'))->assertOk()->assertJsonCount(0, 'data');
        $this->assertNull(ArabicSearch::loose('billiards'));
    }

    public function test_a_closed_day_keeps_its_hours_for_when_it_reopens(): void
    {
        $venue = $this->venue($this->provider());
        $service = app(VenueService::class);
        $service->syncHours($venue, [['weekday' => 2, 'opens_at' => '16:00', 'closes_at' => '02:00', 'is_closed' => false]]);

        $service->syncHours($venue, [['weekday' => 2, 'is_closed' => true]]);
        $day = $venue->hours()->where('weekday', 2)->firstOrFail();
        $this->assertFalse($day->isOpen());
        $this->assertSame('16:00', $day->opens());

        $service->syncHours($venue, [['weekday' => 2, 'opens_at' => $day->opens(), 'closes_at' => $day->closes(), 'is_closed' => false]]);
        $this->assertTrue($venue->hours()->where('weekday', 2)->firstOrFail()->isOpen());
    }

    public function test_similar_stores_offer_the_same_kind_of_activity_and_nothing_else(): void
    {
        $provider = $this->provider();
        $venue = $this->venue($provider);
        $like = $this->venue($provider, ['name_ar' => 'صالة مشابهة']);
        $other = $this->venue($provider, ['name_ar' => 'نشاط آخر']);
        $sector = Sector::create(['slug' => 'other-kind', 'name_ar' => 'نوع آخر', 'name_en' => 'Other kind', 'is_active' => true]);
        $other->activities()->update(['sector_id' => $sector->id, 'category_id' => null]);

        $ids = collect($this->getJson("/api/v1/venues/{$venue->id}/similar")->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($like->id));
        $this->assertFalse($ids->contains($other->id));
        $this->assertFalse($ids->contains($venue->id));
    }

    public function test_an_english_reader_gets_the_english_address_when_the_store_typed_one(): void
    {
        $venue = $this->venue($this->provider(), ['address' => 'طريق الملك فهد', 'address_en' => 'King Fahd Road']);

        $this->getJson("/api/v1/venues/{$venue->id}", ['Accept-Language' => 'en'])->assertOk()->assertJsonPath('data.address', 'King Fahd Road');
        $this->getJson("/api/v1/venues/{$venue->id}", ['Accept-Language' => 'ar'])->assertOk()->assertJsonPath('data.address', 'طريق الملك فهد');
    }
}
