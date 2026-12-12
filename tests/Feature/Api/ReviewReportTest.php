<?php

namespace Tests\Feature\Api;

use App\Models\Review;
use Laravel\Sanctum\Sanctum;

/** Any signed-in customer can flag a public review; it then disappears for them and shows up for the team. */
class ReviewReportTest extends ApiTestCase
{
    public function test_customer_reports_a_review_once_and_stops_seeing_it(): void
    {
        $venue = $this->venue($this->provider());
        $writer = $this->customer('+966504040404', ['name' => 'Writer']);
        $review = Review::create(['user_id' => $writer->id, 'venue_id' => $venue->id, 'provider_id' => $venue->provider_id,
            'rating' => 1, 'comment' => 'rude words', 'status' => 'published']);

        // A visitor without an account cannot report.
        $this->postJson("/api/v1/reviews/{$review->id}/report")->assertUnauthorized();

        $reader = $this->customer('+966505050505');
        Sanctum::actingAs($reader);
        $this->assertCount(1, $this->getJson("/api/v1/venues/{$venue->id}/reviews")->assertOk()->json('data'));

        $this->postJson("/api/v1/reviews/{$review->id}/report", ['reason' => 'Offensive <b>language</b>'])->assertOk();
        $this->postJson("/api/v1/reviews/{$review->id}/report")->assertOk();

        $this->assertSame(1, $review->reports()->count());
        $this->assertSame('Offensive language', $review->reports()->value('reason'));
        $this->assertCount(0, $this->getJson("/api/v1/venues/{$venue->id}/reviews")->assertOk()->json('data'));
        // The rating itself still counts until the team hides it.
        $this->assertSame(1, $venue->fresh()->rating_count);

        Sanctum::actingAs($writer);
        $this->assertCount(1, $this->getJson("/api/v1/venues/{$venue->id}/reviews")->assertOk()->json('data'));
    }

    public function test_hidden_review_cannot_be_reported(): void
    {
        $venue = $this->venue($this->provider());
        $writer = $this->customer('+966504040404');
        $review = Review::create(['user_id' => $writer->id, 'venue_id' => $venue->id, 'provider_id' => $venue->provider_id,
            'rating' => 1, 'status' => 'hidden']);

        Sanctum::actingAs($this->customer('+966505050505'));
        $this->postJson("/api/v1/reviews/{$review->id}/report")->assertNotFound();
    }
}
