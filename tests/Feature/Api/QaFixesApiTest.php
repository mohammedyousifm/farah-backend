<?php

namespace Tests\Feature\Api;

use App\Enums\VenueStatus;
use App\Models\OtpCode;
use App\Models\Payment;
use App\Models\Sector;
use App\Models\Setting;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;

/** Fixes from the QA round of 2026-11-29: sign-in codes, account deletion, e-mail as a key, maintenance mode. */
class QaFixesApiTest extends ApiTestCase
{
    public function test_a_wrong_attempt_does_not_move_the_expiry_of_the_code(): void
    {
        $this->postJson('/api/v1/auth/otp/request', ['identifier' => '0501717171'])->assertOk();
        $expires = OtpCode::firstOrFail()->expires_at;

        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/otp/verify', ['identifier' => '0501717171', 'code' => '0000'])->assertStatus(422);
        $this->assertTrue($expires->equalTo(OtpCode::firstOrFail()->expires_at));

        // Five minutes after it was issued the code is dead, wrong attempt or not.
        $this->travel(4)->minutes();
        $this->postJson('/api/v1/auth/otp/verify', ['identifier' => '0501717171', 'code' => '1234'])
            ->assertStatus(422)->assertJsonPath('code', 'otp_expired');
    }

    public function test_only_codes_really_sent_count_against_the_number_and_the_wait_is_in_minutes(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/otp/request', ['identifier' => '0501818181'])->assertOk();
            // Refused "wait a minute" answers and wrong guesses are not counted.
            $this->postJson('/api/v1/auth/otp/request', ['identifier' => '0501818181'])->assertStatus(429)->assertJsonPath('code', $i < 4 ? 'otp_throttled' : 'otp_send_limit');
            $this->postJson('/api/v1/auth/otp/verify', ['identifier' => '0501818181', 'code' => '0000'])->assertStatus(422);
            $this->travel(61)->seconds();
        }

        $response = $this->withHeader('Accept-Language', 'ar')->postJson('/api/v1/auth/otp/request', ['identifier' => '+966501818181'])
            ->assertStatus(429)->assertJsonPath('code', 'otp_send_limit');
        $this->assertGreaterThan(60, $response->json('retry_after'));
        $this->assertStringContainsString('دقائق', $response->json('message'));
        $this->assertSame(5, OtpCode::count());
    }

    public function test_number_and_code_are_read_in_every_spelling(): void
    {
        $this->postJson('/api/v1/auth/otp/request', ['identifier' => '٠٥٠١٩١٩١٩١'])->assertOk()->assertJsonPath('data.identifier', '+966501919191');
        $this->postJson('/api/v1/auth/otp/verify', ['identifier' => '00966 50 191 9191', 'code' => '١٢٣٤'])
            ->assertOk()->assertJsonPath('data.user.phone', '+966501919191');
    }

    public function test_an_unverified_email_does_not_open_the_account(): void
    {
        $user = $this->customer('+966502020202');
        Sanctum::actingAs($user);
        $this->putJson('/api/v1/me', ['email' => 'Someone.Else@Example.com'])->assertOk()
            ->assertJsonPath('data.email', 'someone.else@example.com')->assertJsonPath('data.email_verified', false);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/otp/request', ['identifier' => 'someone.else@example.com'])
            ->assertStatus(422)->assertJsonPath('code', 'email_not_verified');
        $this->postJson('/api/v1/auth/otp/verify', ['identifier' => 'SOMEONE.else@example.com', 'code' => '1234'])
            ->assertStatus(422)->assertJsonPath('code', 'email_not_verified');
        $this->assertSame(0, $user->tokens()->count());

        // A verified address still signs in.
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->postJson('/api/v1/auth/otp/request', ['identifier' => 'someone.else@example.com'])->assertOk();
        $this->postJson('/api/v1/auth/otp/verify', ['identifier' => 'someone.else@example.com', 'code' => '1234'])
            ->assertOk()->assertJsonPath('data.user.id', $user->id);
    }

    public function test_an_account_with_a_paid_upcoming_booking_or_wallet_money_cannot_be_deleted(): void
    {
        $customer = $this->customer('+966502121212');
        $venue = $this->venue($this->provider());
        Sanctum::actingAs($customer);

        $booked = $this->postJson('/api/v1/bookings', $this->line($venue, 1))->assertCreated()->json('data');
        app(PaymentService::class)->markPaid(Payment::where('reference', $booked['payment']['reference'])->firstOrFail(), 'pay_qa', 'mada');

        $this->deleteJson('/api/v1/me')->assertStatus(422)
            ->assertJsonPath('code', 'account_delete_blocked')
            ->assertJsonPath('data.reasons', ['upcoming_bookings'])
            ->assertJsonPath('data.upcoming_bookings', 1);
        $this->assertNotSoftDeleted($customer);

        // After the visit, wallet money still holds the account.
        $this->travel(5)->days();
        User::whereKey($customer->id)->update(['wallet_balance' => 25]);
        $this->deleteJson('/api/v1/me')->assertStatus(422)
            ->assertJsonPath('data.reasons', ['wallet_balance'])
            ->assertJsonPath('data.wallet_balance', 25);

        User::whereKey($customer->id)->update(['wallet_balance' => 0]);
        $this->deleteJson('/api/v1/me')->assertOk();
        $this->assertSoftDeleted($customer);
        // The deleted account does not keep the number or the e-mail from being used again.
        $gone = $customer->newQueryWithoutScopes()->find($customer->id);
        $this->assertSame([null, null], [$gone->phone, $gone->email]);
    }

    public function test_the_email_of_a_deleted_account_is_free_again(): void
    {
        $old = $this->customer('+966502323231', ['email' => 'reuse@example.com']);
        $old->delete();

        Sanctum::actingAs($this->customer('+966502323232'));
        $this->putJson('/api/v1/me', ['email' => 'reuse@example.com'])->assertOk()->assertJsonPath('data.email', 'reuse@example.com');
        $this->assertNull(User::withTrashed()->find($old->id)->email);
    }

    public function test_booking_needs_a_name_and_names_are_letters_only(): void
    {
        $venue = $this->venue($this->provider());
        Sanctum::actingAs($this->customer('+966502424242', ['name' => '']));

        $this->postJson('/api/v1/bookings', $this->line($venue, 1))->assertStatus(422)->assertJsonPath('code', 'profile_incomplete');

        foreach (['12 34', '.. ..', '<b>x1</b> <i>y2</i>', 'Sara 2 Ahmed'] as $bad) {
            $this->putJson('/api/v1/me', ['name' => $bad])->assertStatus(422)->assertJsonValidationErrors('name');
        }
        $this->putJson('/api/v1/me', ['name' => '  ريم    العنزي '])->assertOk()->assertJsonPath('data.name', 'ريم العنزي');
        $this->putJson('/api/v1/me', ['birth_date' => now()->subYear()->toDateString()])->assertStatus(422)->assertJsonValidationErrors('birth_date');
        $this->putJson('/api/v1/me', ['birth_date' => '1800-01-01'])->assertStatus(422)->assertJsonValidationErrors('birth_date');

        $this->postJson('/api/v1/bookings', $this->line($venue, 1))->assertCreated();
    }

    public function test_maintenance_mode_refuses_changes_but_keeps_reading_and_sign_in(): void
    {
        $venue = $this->venue($this->provider());
        Setting::put('maintenance_mode', true);

        $this->getJson('/api/v1/app/config')->assertOk()->assertJsonPath('data.maintenance_mode', true);
        $this->getJson('/api/v1/venues')->assertOk();
        $this->postJson('/api/v1/auth/otp/request', ['identifier' => '0502525252'])->assertOk();

        Sanctum::actingAs($this->customer('+966502525253'));
        $this->getJson('/api/v1/bookings')->assertOk();
        $this->postJson('/api/v1/bookings', $this->line($venue, 1))->assertStatus(503)->assertJsonPath('code', 'maintenance');
        $this->putJson('/api/v1/me', ['name' => 'Sara Ahmed'])->assertStatus(503);
        // The gateway is still heard (here: refused for its signature, not for maintenance).
        $this->postJson('/api/v1/payments/webhook', [])->assertStatus(401);

        Setting::put('maintenance_mode', false);
        $this->postJson('/api/v1/bookings', $this->line($venue, 1))->assertCreated();
    }

    public function test_api_answers_json_to_any_caller_and_survives_odd_input(): void
    {
        // A browser / plain curl: no Accept header asking for JSON.
        $this->get('/api/v1/me', ['Accept' => 'text/html'])->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
        $this->delete('/api/v1/venues', [], ['Accept' => 'text/html'])->assertStatus(405)->assertJsonPath('code', 'method_not_allowed');

        Sanctum::actingAs($this->customer('+966502626262'));
        $this->getJson('/api/v1/orders?status[]=confirmed')->assertOk();
        $this->getJson('/api/v1/bookings?status[]=x')->assertOk();
        $this->getJson('/api/v1/orders/99999999999999999999')->assertStatus(404)->assertJsonPath('code', 'not_found');
        $this->postJson('/api/v1/orders/99999999999999999999/pay')->assertStatus(404);
    }

    public function test_a_complaint_cannot_name_a_venue_the_customer_cannot_see(): void
    {
        $draft = $this->venue($this->provider(), ['status' => VenueStatus::Draft, 'published_at' => null]);
        $open = $this->venue($this->provider(null, 'Open'));
        Sanctum::actingAs($this->customer('+966502727272'));

        $payload = ['type' => 'feedback', 'subject' => 'x', 'body' => 'y'];
        $this->postJson('/api/v1/complaints', $payload + ['venue_id' => $draft->id])->assertStatus(422)->assertJsonValidationErrors('venue_id');
        $this->postJson('/api/v1/complaints', $payload + ['venue_id' => $open->id])->assertCreated()->assertJsonPath('data.venue_id', $open->id);
    }

    public function test_search_folds_arabic_spellings_and_looks_at_activity_types(): void
    {
        $venue = $this->venue($this->provider(), ['name_ar' => 'ديوانية الملقا', 'city_id' => $this->city->id]);
        $this->venue($this->provider(null, 'Other'), ['name_ar' => 'صالة أخرى'], ['name_ar' => 'بولينج', 'name_en' => 'Bowling', 'sector_id' => Sector::where('slug', '!=', 'billiards')->firstOrFail()->id]);

        $ids = fn (string $q) => collect($this->getJson('/api/v1/venues?q='.urlencode($q))->assertOk()->json('data'))->pluck('id')->all();

        foreach (['ديوانيه', 'الملقى', 'ديوانيه الملقا', 'ديوانيةالملقا', $this->sector->name_ar] as $q) {
            $this->assertSame([$venue->id], $ids($q), $q);
        }
        $this->assertSame([], $ids('ديوانيه بولينج'));
    }
}
