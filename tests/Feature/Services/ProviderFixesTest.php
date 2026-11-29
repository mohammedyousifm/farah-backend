<?php

namespace Tests\Feature\Services;

use App\Enums\BookingStatus;
use App\Enums\ProviderStatus;
use App\Enums\VenueStatus;
use App\Models\BookingSlot;
use App\Models\User;
use App\Notifications\ProviderDecisionMail;
use App\Rules\CommercialRegister;
use App\Services\AvailabilityService;
use App\Services\CheckInService;
use App\Services\OrderService;
use App\Services\ProviderService;
use App\Services\VenueService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;

/**
 * Provider-side QA fixes: no double booking after the selling grid changes (PRV2-01), a live store stays
 * live when edited (PRV1-22 / PRV2-02), the check-in window (PRV2-04), one business per commercial
 * register (PRV1-01) and decisions sent to the owner by e-mail (PRV1-13).
 */
class ProviderFixesTest extends ServiceTestCase
{
    public function test_changing_the_slot_length_never_sells_a_booked_time_again(): void
    {
        $venue = $this->venue($this->provider());
        $activity = $this->activity($venue);
        $table = $activity->resources->first();
        $orders = app(OrderService::class);

        // A customer holds table 1 from 20:00 to 22:00 on the hourly grid.
        $paid = $this->paidOrder($venue, 2, null, $this->slot(3, '20:00'));
        $this->assertSame($table->id, $paid->bookings->first()->resource_id);

        // The owner switches the activity to half-hour slots: 20:30 and 21:30 are new slot starts.
        $activity->update(['slot_minutes' => 30]);
        $date = $this->slot()->setTimezone('Asia/Riyadh')->format('Y-m-d');
        $day = app(AvailabilityService::class)->forDate($this->activity($venue), $date);
        $byTime = collect($day['resources'][0]['slots'])->mapWithKeys(fn ($s) => [$s['starts_at']->setTimezone('Asia/Riyadh')->format('H:i') => $s['status']]);
        $this->assertSame(['booked', 'booked', 'booked', 'booked'], [$byTime['20:00'], $byTime['20:30'], $byTime['21:00'], $byTime['21:30']]);
        $this->assertSame(['available', 'available'], [$byTime['19:30'], $byTime['22:00']]);

        // Booking any of them on the same table is refused; right before and after is fine.
        foreach (['20:00', '20:30', '21:30'] as $time) {
            $this->assertBusiness('slot_taken', fn () => $orders->createOnline(
                $this->customer('+9665'.random_int(10000000, 99999999)),
                [$this->line($venue, 1, $this->slot(3, $time), $table->id)],
            ));
        }
        // A run that starts free and runs into the booking is refused too.
        $this->assertBusiness('slot_taken', fn () => $orders->createOnline(
            $this->customer('+966502222201'), [$this->line($venue, 2, $this->slot(3, '19:30'), $table->id)],
        ));
        $orders->createOnline($this->customer('+966502222202'), [$this->line($venue, 1, $this->slot(3, '19:30'), $table->id)]);
        $orders->createOnline($this->customer('+966502222203'), [$this->line($venue, 1, $this->slot(3, '22:00'), $table->id)]);

        // Without a chosen table the booking lands on another table, never on the taken one.
        $auto = $orders->createOnline($this->customer('+966502222204'), [$this->line($venue, 1, $this->slot(3, '20:30'))]);
        $this->assertNotSame($table->id, $auto->bookings->first()->resource_id);

        // The provider cannot close the booked time either.
        $this->assertBusiness('slot_taken', fn () => app(AvailabilityService::class)
            ->block($table->load('activity.venue.hours'), $this->slot(3, '21:30'), 1, 'maintenance', $venue->provider->owner));

        // The original booking is reported as off the new grid? No: 20:00-22:00 still starts on a boundary,
        // but its slot length differs, so the owner is told about it.
        $this->assertSame(1, app(AvailabilityService::class)->offGrid($venue->fresh())->count());
    }

    public function test_moving_the_opening_time_keeps_existing_bookings_protected(): void
    {
        $venue = $this->venue($this->provider());
        $table = $this->activity($venue)->resources->first();
        $orders = app(OrderService::class);

        $this->paidOrder($venue, 2, null, $this->slot(3, '20:00'));

        // Opening at 10:30 shifts the whole grid by half an hour: 19:30-20:30 and 21:30-22:30 overlap the booking.
        app(VenueService::class)->syncHours($venue, array_map(
            fn (int $d) => ['weekday' => $d, 'opens_at' => '10:30', 'closes_at' => '00:30'], range(0, 6)));
        $venue = $venue->fresh();

        foreach (['19:30', '20:30', '21:30'] as $time) {
            $this->assertBusiness('slot_taken', fn () => $orders->createOnline(
                $this->customer('+9665'.random_int(10000000, 99999999)),
                [$this->line($venue, 1, $this->slot(3, $time), $table->id)],
            ));
        }
        $orders->createOnline($this->customer('+966502222205'), [$this->line($venue, 1, $this->slot(3, '22:30'), $table->id)]);

        $date = $this->slot()->setTimezone('Asia/Riyadh')->format('Y-m-d');
        $day = app(AvailabilityService::class)->forDate($this->activity($venue), $date);
        $byTime = collect($day['resources'][0]['slots'])->mapWithKeys(fn ($s) => [$s['starts_at']->setTimezone('Asia/Riyadh')->format('H:i') => $s['status']]);
        $this->assertSame(['booked', 'booked', 'booked', 'booked'], [$byTime['19:30'], $byTime['20:30'], $byTime['21:30'], $byTime['22:30']]);
        $this->assertSame('available', $byTime['18:30']);
        $this->assertSame(1, app(AvailabilityService::class)->offGrid($venue)->count());
    }

    public function test_every_held_slot_stores_its_end(): void
    {
        $venue = $this->venue($this->provider());
        $table = $this->activity($venue)->resources->first();

        app(OrderService::class)->createOnline($this->customer(), [$this->line($venue, 2, null, $table->id)]);
        $manual = BookingSlot::create(['resource_id' => $table->id, 'starts_at' => $this->slot(5), 'block_reason' => 'maintenance']);

        $this->assertSame(0, BookingSlot::whereNull('ends_at')->count());
        $this->assertTrue($manual->ends_at->equalTo($manual->starts_at->copy()->addMinutes(60)));
    }

    public function test_a_live_store_stays_live_when_its_owner_edits_it(): void
    {
        $this->admin()->assignRole('super_admin');
        $venue = $this->venue($this->provider());
        $service = app(VenueService::class);

        // Ordinary field: saved, nothing else happens.
        $venue = $service->update($venue, ['summary_ar' => 'ملخص جديد.']);
        $this->assertSame(['saved', VenueStatus::Published, null], [$service->outcome, $venue->status, $venue->edited_at]);
        $this->assertTrue($venue->isBookable());

        // Identity field: still live and bookable, marked for the admins, who are told.
        $venue = $service->update($venue, ['name_ar' => 'اسم جديد للمتجر', 'summary_ar' => 'ملخص آخر']);
        $this->assertSame(['flagged', VenueStatus::Published], [$service->outcome, $venue->status]);
        $this->assertNotNull($venue->edited_at);
        $this->assertSame(['name_ar'], $venue->edited_fields);
        $this->assertTrue(User::role('super_admin')->first()->notifications()->where('data->key', 'admin_venue_edited')->exists());
        app(OrderService::class)->createOnline($this->customer(), [$this->line($venue, 1)]); // customers still book

        // The admin has looked: the marker goes.
        $service->acknowledgeEdits($venue);
        $this->assertNull($venue->fresh()->edited_at);

        // A rejected store that is edited goes back to review, as before.
        $venue->update(['status' => VenueStatus::Rejected]);
        $venue = $service->update($venue->fresh(), ['summary_ar' => 'بعد التصحيح']);
        $this->assertSame(['resubmitted', VenueStatus::PendingReview], [$service->outcome, $venue->status]);
    }

    public function test_a_store_without_a_map_point_cannot_be_sent_for_review(): void
    {
        $venue = $this->venue($this->provider(), ['status' => VenueStatus::Draft, 'published_at' => null]);

        $this->assertBusiness('no_location', fn () => app(VenueService::class)->submit($venue));

        $venue->update(['lat' => 24.7136, 'lng' => 46.6753]);
        $this->assertSame(VenueStatus::PendingReview, app(VenueService::class)->submit($venue->fresh())->status);
    }

    public function test_check_in_only_opens_shortly_before_the_booking_and_can_be_undone(): void
    {
        config(['farah.checkin.early_minutes' => 120, 'farah.checkin.undo_minutes' => 30]);
        $provider = $this->provider();
        $venue = $this->venue($provider);
        $booking = $this->paidOrder($venue, 1, null, $this->slot(3, '20:00'))->bookings->first();
        $service = app(CheckInService::class);

        // Three days early: refused, nothing changes.
        $this->assertFalse(CheckInService::isOpen($booking));
        $this->assertBusiness('checkin_too_early', fn () => $service->checkIn($provider, $booking->code, null, $provider->owner));
        $this->assertSame(BookingStatus::Confirmed, $booking->fresh()->status);

        // The same day, three hours before: still too early. Ninety minutes before: accepted.
        $this->travelTo($this->slot(3, '17:00'));
        $this->assertBusiness('checkin_too_early', fn () => $service->checkIn($provider, $booking->code, null, $provider->owner));
        $this->travelTo($booking->starts_at->copy()->subMinutes(90));
        $this->assertSame(BookingStatus::CheckedIn, $service->checkIn($provider, $booking->code, null, $provider->owner)->status);

        // A mistake is undone within the window, by this provider only; later it is too late.
        $this->assertBusiness('booking_not_found', fn () => $service->undo($this->provider(null, 'Other'), $booking->fresh(), $provider->owner));
        $undone = $service->undo($provider, $booking->fresh(), $provider->owner);
        $this->assertSame([BookingStatus::Confirmed, null], [$undone->status, $undone->checked_in_at]);

        $service->checkIn($provider, $booking->code, null, $provider->owner);
        $this->travel(31)->minutes();
        $this->assertBusiness('undo_closed', fn () => $service->undo($provider, $booking->fresh(), $provider->owner));
    }

    public function test_a_cancelled_booking_is_not_reported_as_finished(): void
    {
        $provider = $this->provider();
        $venue = $this->venue($provider);
        $booking = $this->paidOrder($venue, 1, null, $this->slot(1, '20:00'))->bookings->first();
        app(OrderService::class)->releaseBookings([$booking]);

        $this->travelTo($this->slot(2));
        $this->assertBusiness('booking_cancelled', fn () => app(CheckInService::class)->checkIn($provider, $booking->code, null, $provider->owner));
    }

    public function test_a_commercial_register_number_belongs_to_one_live_business(): void
    {
        $first = $this->provider();
        $check = fn (string $number, ?int $ignore = null) => Validator::make(['cr' => $number], ['cr' => [new CommercialRegister($ignore)]])->passes();

        $this->assertFalse($check($first->cr_number));            // taken by another business
        $this->assertTrue($check($first->cr_number, $first->id)); // its own number
        $this->assertFalse($check('0000000000'));                 // a filler
        $this->assertFalse($check('12345'));
        $this->assertTrue($check('7009876543'));
        $this->assertTrue($check('٧٠٠٩٨٧٦٥٤٣'));                  // Arabic digits

        // A rejected registration frees the number.
        $first->update(['status' => ProviderStatus::Rejected]);
        $this->assertTrue($check($first->cr_number));
    }

    public function test_platform_decisions_reach_the_owner_by_email_too(): void
    {
        Notification::fake();
        $owner = $this->customer('+966509998877', ['email' => 'owner@example.com']);
        $provider = $this->provider($owner);
        $provider->update(['status' => ProviderStatus::Pending]);

        app(ProviderService::class)->reject($provider, $this->admin(), 'السجل غير واضح');

        Notification::assertSentTo($owner, ProviderDecisionMail::class, function (ProviderDecisionMail $mail) use ($owner) {
            $message = $mail->toMail($owner);

            return $mail->key === 'provider_rejected'
                && str_contains($message->subject, 'لم يتم اعتماد الحساب')
                && str_contains(implode(' ', $message->introLines), 'السجل غير واضح');
        });

        // An account without an e-mail address only gets the bell.
        $noMail = $this->provider(null, 'NoMail');
        $noMail->update(['status' => ProviderStatus::Pending]);
        app(ProviderService::class)->reject($noMail, $this->admin(), 'سبب');
        Notification::assertNotSentTo($noMail->owner, ProviderDecisionMail::class);
    }
}
