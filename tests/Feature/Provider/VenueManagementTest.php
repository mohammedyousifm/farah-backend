<?php

namespace Tests\Feature\Provider;

use App\Enums\VenueStatus;
use App\Exceptions\BusinessException;
use App\Filament\Provider\Pages\Dashboard;
use App\Filament\Provider\Resources\Venues\Pages\CreateVenue;
use App\Filament\Provider\Resources\Venues\Pages\EditVenue;
use App\Filament\Provider\Resources\Venues\Pages\ListVenues;
use App\Filament\Provider\Resources\Venues\Pages\ViewVenue;
use App\Filament\Provider\Resources\Venues\RelationManagers\ActivitiesRelationManager;
use App\Filament\Provider\Resources\Venues\RelationManagers\ResourcesRelationManager;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Widgets\OnboardingWidget;
use App\Http\Resources\ActivityResource;
use App\Models\Activity;
use App\Models\Category;
use App\Models\Sector;
use App\Models\Venue;
use App\Services\VenueService;
use App\Support\MapsLink;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Venues in the provider panel: create wizard with working hours, activities and
 * numbered resources, submit for review, editing rules and the set-up checklist.
 */
class VenueManagementTest extends ProviderPanelTestCase
{
    /** Form state of the weekly hours: every day $open -> $close, with overrides per weekday. */
    private function hours(array $overrides = [], string $open = '10:00', string $close = '00:00'): array
    {
        $rows = [];
        foreach (range(0, 6) as $day) {
            $rows[$day] = ($overrides[$day] ?? []) + ['opens_at' => $open, 'closes_at' => $close, 'is_closed' => false];
        }

        return $rows;
    }

    public function test_a_provider_has_one_venue(): void
    {
        $this->asOwner();

        // With a venue: no "add", the create page is closed, and the menu opens the venue itself.
        $this->assertFalse(VenueResource::canCreate());
        $this->get(VenueResource::getUrl('create', tenant: $this->provider))->assertForbidden();
        Livewire::test(ListVenues::class)->assertActionHidden('create');
        $this->assertSame(VenueResource::getUrl('view', ['record' => $this->venue]), VenueResource::getNavigationUrl());

        try {
            app(VenueService::class)->create($this->provider, ['name_ar' => 'فرع ثانٍ', 'city_id' => $this->city->id]);
            $this->fail('A second venue was created.');
        } catch (BusinessException $e) {
            $this->assertSame(__('api.venues.one_venue_only'), $e->getMessage());
        }
        $this->assertSame(1, $this->provider->venues()->count());

        // Without one: the list with "add".
        $this->venue->forceDelete();
        $this->assertTrue(VenueResource::canCreate());
        $this->assertSame(VenueResource::getUrl(), VenueResource::getNavigationUrl());
    }

    public function test_create_page_is_a_wizard_with_the_form_sections(): void
    {
        $this->venue->forceDelete(); // a provider adds a venue only when it has none
        $this->asOwner();

        $this->assertSame(['details', 'location', 'hours', 'booking_rules'], array_keys(VenueResource::formSections()));
        $this->assertSame(['details', 'location', 'booking_rules'], array_keys(VenueResource::formSections(withHours: false)));

        $this->get(VenueResource::getUrl('create', tenant: $this->provider))
            ->assertOk()
            ->assertSee(__('provider.venues.business_step.title'))
            ->assertSee(__('provider.tabs.hours'))
            ->assertSee(__('provider.tabs.booking_rules'));

        Livewire::test(CreateVenue::class)
            ->assertSee(__('provider.days.0'))
            ->assertSee(__('provider.days.6'))
            ->fillForm(['name_ar' => '', 'city_id' => null])
            ->call('create')
            // The details step is not "complete" while empty: the summary and the logo are asked for.
            ->assertHasFormErrors(['name_ar' => 'required', 'city_id' => 'required', 'summary_ar' => 'required', 'logo' => 'required']);
    }

    public function test_the_store_form_starts_from_the_sign_up_details_and_its_maps_link(): void
    {
        $this->venue->forceDelete();
        Http::fake(['maps.app.goo.gl/*' => Http::response('', 302, [
            'Location' => 'https://www.google.com/maps/place/Boulevard+World,+Riyadh/@24.78,46.60,17z/data=!3m1!4b1!4m6!3m5!8m2!3d24.7855041!4d46.6026496',
        ]), 'www.google.com/*' => Http::response('<html></html>')]);
        $this->provider->update(['name_ar' => 'منشأة الاختبار', 'phone' => '+966512223344', 'maps_url' => 'https://maps.app.goo.gl/TestLink1']);
        $this->asOwner();

        Livewire::test(CreateVenue::class)
            ->assertSchemaStateSet([
                'name_ar' => 'منشأة الاختبار', 'phone' => '0512223344',
                'lat' => 24.7855041, 'lng' => 46.6026496, 'address' => 'Boulevard World, Riyadh',
            ])
            // A second branch: another link fills the point again.
            ->fillForm(['maps_link' => 'https://www.google.com/maps/place/x/@21.5,39.2,17z/data=!3d21.5433!4d39.1728'])
            ->assertSchemaStateSet(['lat' => 21.5433, 'lng' => 39.1728]);

        $this->assertSame(['lat' => 24.7136, 'lng' => 46.6753, 'address' => null], MapsLink::parse('https://maps.google.com/?q=24.7136,46.6753'));
        $this->assertFalse(MapsLink::parse('https://www.google.com/maps/@not-a-point'));
    }

    /** SSRF: a short link that redirects off Google (an old goo.gl link can point anywhere) is not followed. */
    public function test_a_maps_short_link_is_never_followed_away_from_google(): void
    {
        Http::fake([
            'goo.gl/*' => Http::response('', 302, ['Location' => 'https://169.254.169.254/latest/meta-data/@24.7,46.6']),
            '169.254.169.254/*' => Http::response('secret'),
        ]);

        $this->assertNull(MapsLink::resolve('https://goo.gl/maps/Internal1'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '169.254.169.254'));
        $this->assertTrue(MapsLink::isGoogleHost('consent.google.com'));
        $this->assertFalse(MapsLink::isGoogleHost('google.com.evil.example'));
        $this->assertFalse(MapsLink::isGoogleHost('evilgoogle.com'));
    }

    /** The logo a new store is not created without (a PNG file a few bytes long). */
    private function pictures(): array
    {
        Storage::fake('public');

        return ['logo' => [UploadedFile::fake()->image('logo.png', 64, 64)]];
    }

    public function test_what_was_typed_survives_a_refresh_and_a_second_create_click_is_not_a_403(): void
    {
        $this->venue->forceDelete();
        $this->asOwner();

        Livewire::test(CreateVenue::class)->set('data.summary_ar', 'نص لم يُحفظ بعد');
        // A refresh (a new page) brings it back.
        $page = Livewire::test(CreateVenue::class)->assertSet('data.summary_ar', 'نص لم يُحفظ بعد');

        $page->fillForm(['name_ar' => 'صالة', 'city_id' => $this->city->id, 'phone' => '0512223344', 'audience' => 'all', 'lat' => 24.7136, 'lng' => 46.6753,
            'advance_booking_days' => 7, 'hours' => $this->hours()] + $this->pictures())
            ->call('create')->assertHasNoFormErrors()
            // The same page sending "create" again goes to the store, not to a 403.
            ->call('create')->assertRedirect();
        $this->assertSame(1, $this->provider->venues()->count());

        // Sent: the draft is gone.
        Livewire::test(ListVenues::class);
        $this->venue = $this->provider->venues()->first();
        $this->venue->forceDelete();
        Livewire::test(CreateVenue::class)->assertSet('data.summary_ar', null);
    }

    public function test_venue_is_created_with_hours_then_activities_resources_and_submitted(): void
    {
        $this->venue->forceDelete(); // a provider adds a venue only when it has none
        $this->asOwner();

        Livewire::test(CreateVenue::class)
            ->fillForm([
                'name_ar' => 'صالة الاختبار',
                'name_en' => 'Test hall',
                'summary_ar' => 'بلياردو وبولينج',
                ...$this->pictures(),
                'city_id' => $this->city->id,
                'address' => 'طريق الملك فهد',
                'lat' => 24.7136,
                'lng' => 46.6753,
                'phone' => '0512223344',
                'audience' => 'families',
                'min_age' => 12,
                'advance_booking_days' => 7,
                // Friday closed, Saturday open past midnight.
                'hours' => $this->hours([5 => ['is_closed' => true], 6 => ['opens_at' => '16:00', 'closes_at' => '02:00']]),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $venue = Venue::where('name_ar', 'صالة الاختبار')->firstOrFail();
        $this->assertSame($this->provider->id, $venue->provider_id);
        $this->assertSame(VenueStatus::Draft, $venue->status);
        $this->assertSame('families', $venue->audience);
        $this->assertSame(7, (int) $venue->advance_booking_days);
        $this->assertSame('+966512223344', $venue->phone);

        $hours = $venue->hours()->get()->keyBy('weekday');
        $this->assertCount(7, $hours);
        $this->assertSame(['10:00', '00:00'], [$hours[0]->opens(), $hours[0]->closes()]);
        $this->assertTrue($hours[5]->is_closed);
        $this->assertNull($hours[5]->opens_at);
        $this->assertSame(['16:00', '02:00'], [$hours[6]->opens(), $hours[6]->closes()]);

        $view = ['record' => $venue->getRouteKey()];
        $managers = ['ownerRecord' => $venue, 'pageClass' => ViewVenue::class];

        // The view page explains the hours, including "until the next day".
        $this->get(VenueResource::getUrl('view', ['record' => $venue], tenant: $this->provider))->assertOk()
            ->assertSee('16:00 - 02:00 ('.__('provider.venues.next_day').')')
            ->assertSee(__('provider.days.5').': '.__('provider.venues.closed'));

        // Nothing to book yet: VenueService refuses the submission and says why.
        Livewire::test(ViewVenue::class, $view)->callAction('submit')->assertNotified(__('api.venues.no_activities'));
        $this->assertSame(VenueStatus::Draft, $venue->fresh()->status);

        // An activity type the provider is not approved for is listed as "needs approval": picking it adds the
        // activity switched off and waiting for review, and the type joins the store's types as pending.
        $foreignSector = Sector::where('slug', 'bowling')->firstOrFail();
        Category::create(['sector_id' => $foreignSector->id, 'name_ar' => 'بولينج كلاسيك', 'name_en' => 'Classic', 'slug' => 'bowling-classic', 'is_active' => true]);
        Livewire::test(ActivitiesRelationManager::class, $managers)
            ->callTableAction('create', data: ['sector_id' => $foreignSector->id, 'name_ar' => 'بولينج', 'price_per_hour' => 80, 'slot_minutes' => 60, 'min_slots' => 1, 'max_slots' => 2])
            ->assertHasTableActionErrors(['image' => 'required']); // an activity is not added without its picture
        Livewire::test(ActivitiesRelationManager::class, $managers)
            ->callTableAction('create', data: ['sector_id' => $foreignSector->id, 'name_ar' => 'بولينج', 'price_per_hour' => 80, 'slot_minutes' => 60, 'min_slots' => 1, 'max_slots' => 2, 'image' => [UploadedFile::fake()->image('activity.png', 64, 64)]])
            ->assertHasNoTableActionErrors();
        $bowling = $venue->activities()->where('sector_id', $foreignSector->id)->firstOrFail();
        $this->assertSame([Activity::PENDING, false], [$bowling->review_status, $bowling->is_active]);
        $this->assertSame('pending', $this->provider->sectors()->whereKey($foreignSector->id)->first()->pivot->status);

        // Approving the activity approves the type for the store.
        app(VenueService::class)->approveActivity($bowling, $this->admin);
        $this->assertSame('approved', $this->provider->sectors()->whereKey($foreignSector->id)->first()->pivot->status);
        $bowling->delete();

        Livewire::test(ActivitiesRelationManager::class, $managers)
            ->callTableAction('create', data: [
                'sector_id' => $this->sector->id, 'name_ar' => 'بلياردو', 'name_en' => 'Billiards', 'description_ar' => 'طاولات احترافية',
                'price_per_hour' => 60, 'slot_minutes' => 30, 'min_slots' => 2, 'max_slots' => 6, 'capacity' => 4, 'is_active' => true,
                'image' => [UploadedFile::fake()->image('activity.png', 64, 64)],
            ])
            ->assertHasNoTableActionErrors();
        $activity = $venue->activities()->firstOrFail();
        $this->assertSame([$this->sector->id, 60.0, 30, 2, 6, 4], [$activity->sector_id, $activity->price_per_hour, $activity->slot_minutes, $activity->min_slots, $activity->max_slots, (int) $activity->capacity]);
        Storage::disk('public')->assertExists($activity->image);
        $this->assertStringContainsString('activities/', (string) (new ActivityResource($activity))->resolve(request())['image_url']);
        $this->assertSame(30.0, $activity->slotPrice());
        $this->assertSame(60.0, $venue->fresh()->min_price);

        // max_slots below min_slots is a form error.
        Livewire::test(ActivitiesRelationManager::class, $managers)
            ->callTableAction('edit', $activity, data: ['min_slots' => 4, 'max_slots' => 2])
            ->assertHasTableActionErrors(['max_slots']);

        // An activity without resources is still not bookable.
        Livewire::test(ViewVenue::class, $view)->callAction('submit')->assertNotified(__('api.venues.no_activities'));

        // Quick add: 10 numbered tables, then 2 more from the activity row continue the numbering.
        Livewire::test(ResourcesRelationManager::class, $managers)
            ->callTableAction('add_many', data: ['activity_id' => $activity->id, 'count' => 10, 'prefix_ar' => 'طاولة', 'prefix_en' => 'Table'])
            ->assertHasNoTableActionErrors();
        Livewire::test(ActivitiesRelationManager::class, $managers)
            ->callTableAction('add_resources', $activity, data: ['count' => 2, 'prefix_ar' => 'طاولة', 'prefix_en' => 'Table'])
            ->assertHasNoTableActionErrors();
        $names = $activity->resources()->pluck('name_ar')->all();
        $this->assertCount(12, $names);
        $this->assertSame(['طاولة 1', 'طاولة 2', 'طاولة 10', 'طاولة 11', 'طاولة 12'], [$names[0], $names[1], $names[9], $names[10], $names[11]]);
        $this->assertSame('Table 12', $activity->resources()->get()->last()->name_en);

        // A single named resource, then rename / deactivate it.
        Livewire::test(ResourcesRelationManager::class, $managers)
            ->callTableAction('create', data: ['activity_id' => $activity->id, 'name_ar' => 'طاولة VIP', 'is_active' => true])
            ->assertHasNoTableActionErrors();
        $vip = $activity->resources()->where('name_ar', 'طاولة VIP')->firstOrFail();
        Livewire::test(ResourcesRelationManager::class, $managers)
            ->callTableAction('edit', $vip, data: ['activity_id' => $activity->id, 'name_ar' => 'الطاولة الذهبية', 'is_active' => false])
            ->assertHasNoTableActionErrors();
        $this->assertSame(['الطاولة الذهبية', false], [$vip->fresh()->name_ar, $vip->fresh()->is_active]);

        Livewire::test(ViewVenue::class, $view)->callAction('submit')->assertNotified(__('provider.venues.submitted'));
        $this->assertSame(VenueStatus::PendingReview, $venue->fresh()->status);
        $this->assertNotNull($venue->fresh()->submitted_at);

        // Already under review: the action is gone.
        Livewire::test(ViewVenue::class, $view)->assertActionHidden('submit');
    }

    public function test_hours_change_without_review_but_editing_details_goes_back_to_review(): void
    {
        $this->asOwner();
        $record = ['record' => $this->venue->getRouteKey()];
        $this->assertSame(VenueStatus::Published, $this->venue->status);

        // Working hours: saved directly, the venue stays live.
        Livewire::test(ViewVenue::class, $record)
            ->callAction('hours', data: ['hours' => $this->hours([1 => ['is_closed' => true]], '12:00', '23:00')])
            ->assertHasNoActionErrors()
            ->assertNotified(__('provider.venues.hours_saved'));
        $hours = $this->venue->hours()->get()->keyBy('weekday');
        $this->assertSame(['12:00', '23:00'], [$hours[0]->opens(), $hours[0]->closes()]);
        $this->assertTrue($hours[1]->is_closed);
        $this->assertSame(VenueStatus::Published, $this->venue->fresh()->status);

        // An open day needs both times.
        Livewire::test(ViewVenue::class, $record)
            ->callAction('hours', data: ['hours' => $this->hours([2 => ['opens_at' => null]])])
            ->assertHasActionErrors(['hours.2.opens_at']);

        // The same action is offered from the list.
        Livewire::test(ListVenues::class)->assertCanSeeTableRecords([$this->venue])->assertTableActionVisible('hours', $this->venue);

        // Details: saved through VenueService::update. A live store STAYS live (PRV1-22 / PRV2-02): the
        $this->venue->forceFill(['lat' => 24.7136, 'lng' => 46.6753])->saveQuietly(); // a live store has its point
        // identity change (name) is only marked for the admins, the ordinary field is simply saved.
        $this->get(VenueResource::getUrl('edit', ['record' => $this->venue], tenant: $this->provider))->assertOk()
            ->assertSee(__('store.venue.edit_published_hint'));
        Livewire::test(EditVenue::class, $record)
            ->fillForm(['name_en' => 'Renamed venue', 'advance_booking_days' => 30])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified(__('store.venue.saved.flagged'));
        $fresh = $this->venue->fresh();
        $this->assertSame(['Renamed venue', 30, VenueStatus::Published], [$fresh->name_en, (int) $fresh->advance_booking_days, $fresh->status]);
        $this->assertNotNull($fresh->edited_at);
        $this->assertSame(['name_en'], $fresh->edited_fields);

        // An ordinary field alone: saved silently, no new marker.
        $fresh->update(['edited_at' => null, 'edited_fields' => null]);
        Livewire::test(EditVenue::class, $record)->fillForm(['advance_booking_days' => 21])->call('save')
            ->assertHasNoFormErrors()->assertNotified(__('store.venue.saved.saved'));
        $this->assertSame([VenueStatus::Published, null], [$this->venue->fresh()->status, $this->venue->fresh()->edited_at]);
        // Hours were not touched by the details form.
        $this->assertSame('12:00', $fresh->hours()->where('weekday', 0)->first()->opens());
    }

    public function test_a_store_with_a_logo_shows_it_and_can_still_be_saved(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('providers/1/logo.png', 'x');
        Storage::disk('public')->put('providers/2/other.png', 'x');
        $this->provider->update(['logo' => 'providers/1/logo.png']);
        $this->venue->update(['lat' => 24.7, 'lng' => 46.7]);
        $this->asOwner();
        $page = ['record' => $this->venue->getRouteKey()];

        Livewire::test(EditVenue::class, $page)->fillForm(['advance_booking_days' => 25])->call('save')->assertHasNoFormErrors();
        $this->assertSame(25, (int) $this->venue->fresh()->advance_booking_days);
        $this->assertSame('providers/1/logo.png', $this->provider->fresh()->logo);
        Storage::disk('public')->assertExists('providers/1/logo.png');

        // The box loads the picture from the dashboard's own address, not the website's (the browser refuses that one).
        $box = Livewire::test(EditVenue::class, $page)->instance()->form->getComponent('logo', withHidden: true);
        $this->assertSame(['/storage/providers/1/logo.png'], array_column($box->getUploadedFiles(), 'url'));

        // Another business's file is still refused.
        Livewire::test(EditVenue::class, $page)->set('data.logo', ['providers/2/other.png'])->call('save')->assertHasFormErrors(['logo']);
        $this->assertSame('providers/1/logo.png', $this->provider->fresh()->logo);
    }

    public function test_the_old_cover_shows_in_the_logo_box_and_a_new_logo_replaces_it(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('demo/venues/cover.jpg', 'x');
        $this->provider->update(['logo' => null]);
        $this->venue->update(['lat' => 24.7, 'lng' => 46.7, 'cover_image' => 'demo/venues/cover.jpg']);
        $this->venue->activities()->update(['image' => null]);
        $this->asOwner();
        $page = ['record' => $this->venue->getRouteKey()];

        // Shown, and an ordinary save leaves it as it was.
        $edit = Livewire::test(EditVenue::class, $page);
        $this->assertSame(['demo/venues/cover.jpg'], array_values($edit->get('data.logo')));
        $edit->fillForm(['advance_booking_days' => 25])->call('save')->assertHasNoFormErrors();
        $this->assertSame('demo/venues/cover.jpg', $this->venue->fresh()->picture());

        // A new picture is what customers see from now on.
        Livewire::test(EditVenue::class, $page)->set('data.logo', [])->fillForm(['logo' => UploadedFile::fake()->image('new.png')])
            ->call('save')->assertHasNoFormErrors();
        $this->assertNotNull($this->provider->fresh()->logo);
        $this->assertSame($this->provider->fresh()->logo, $this->venue->fresh()->picture());
        Storage::disk('public')->assertExists(['demo/venues/cover.jpg', $this->provider->fresh()->logo]);
    }

    public function test_an_approved_activity_without_a_picture_can_still_change_its_price(): void
    {
        $this->asOwner();
        $activity = $this->venue->activities()->firstOrFail();
        $activity->forceFill(['image' => null, 'review_status' => Activity::APPROVED])->saveQuietly();

        Livewire::test(ActivitiesRelationManager::class, ['ownerRecord' => $this->venue, 'pageClass' => ViewVenue::class])
            ->callTableAction('edit', $activity, ['price_per_hour' => 77])->assertHasNoTableActionErrors();
        $this->assertSame(77.0, (float) $activity->fresh()->price_per_hour);
    }

    public function test_suspended_venue_is_locked_and_records_with_bookings_cannot_be_deleted(): void
    {
        $order = $this->booking();
        $booking = $order->bookings->first();
        $this->asOwner();
        $managers = ['ownerRecord' => $this->venue, 'pageClass' => ViewVenue::class];

        // Bookings keep their activity and resource.
        Livewire::test(ActivitiesRelationManager::class, $managers)->callTableAction('delete', $booking->activity)
            ->assertNotified(__('provider.venues.activity_has_bookings'));
        Livewire::test(ResourcesRelationManager::class, $managers)->callTableAction('delete', $booking->resource)
            ->assertNotified(__('provider.venues.resource_has_bookings'));
        $this->assertNotNull($booking->activity->fresh());
        $this->assertNotNull($booking->resource->fresh());

        // A free resource can go.
        $free = $this->activity($this->venue)->resources->last();
        Livewire::test(ResourcesRelationManager::class, $managers)->callTableAction('delete', $free);
        $this->assertNull($free->fresh());

        // A venue with orders cannot be deleted.
        $this->assertFalse(VenueResource::canDelete($this->venue));

        app(VenueService::class)->suspend($this->venue, $this->admin, 'Complaint');
        $suspended = $this->venue->fresh();
        $this->assertFalse(VenueResource::canEdit($suspended));
        $this->get(VenueResource::getUrl('edit', ['record' => $suspended], tenant: $this->provider))->assertForbidden();
        $this->get(VenueResource::getUrl('view', ['record' => $suspended], tenant: $this->provider))->assertOk()->assertSee('Complaint');
        Livewire::test(ViewVenue::class, ['record' => $suspended->getRouteKey()])->assertActionHidden('hours')->assertActionHidden('submit');
        Livewire::test(ActivitiesRelationManager::class, ['ownerRecord' => $suspended, 'pageClass' => ViewVenue::class])
            ->assertTableActionHidden('create')
            ->assertTableActionHidden('edit', $booking->activity);
    }

    /** WEB-20: without "venues.manage" a team member does not reach the store pages at all. */
    public function test_staff_without_venues_manage_does_not_open_the_store(): void
    {
        $this->actingAs($this->staff(['orders.view']), 'provider');
        $this->panel();

        $this->assertFalse(VenueResource::canViewAny());
        $this->assertFalse(VenueResource::canCreate());
        $this->assertFalse(VenueResource::canEdit($this->venue));
        $this->get(VenueResource::getUrl('index', tenant: $this->provider))->assertForbidden();
        $this->get(VenueResource::getUrl('view', ['record' => $this->venue], tenant: $this->provider))->assertForbidden();
    }

    public function test_dashboard_guides_an_approved_provider_until_a_venue_is_live(): void
    {
        // Published venue: no checklist.
        $this->asOwner();
        $this->assertFalse(OnboardingWidget::needsVenueSetup($this->provider));
        $this->get(Dashboard::getUrl(tenant: $this->provider))->assertOk()->assertDontSee(__('provider.onboarding.venue_title'));

        // No venue at all: every step is open and points at "create venue".
        $this->venue->forceDelete();
        $this->assertTrue(OnboardingWidget::needsVenueSetup($this->provider));
        $steps = collect(OnboardingWidget::venueSteps($this->provider))->keyBy('key');
        $this->assertSame(['venue', 'hours', 'activities', 'submit'], $steps->keys()->all());
        $this->assertSame([false, false, false, false], $steps->pluck('done')->all());
        $this->assertSame(VenueResource::getUrl('create'), $steps['venue']['url']);
        $this->get(Dashboard::getUrl(tenant: $this->provider))->assertOk()
            ->assertSee(__('provider.onboarding.venue_title'))
            ->assertSee(__('provider.onboarding.step_activities'))
            ->assertDontSee('provider.onboarding.');

        // Draft venue with hours but nothing to book.
        $draft = app(VenueService::class)->create($this->provider, ['name_ar' => 'مسودة', 'city_id' => $this->city->id, 'lat' => 24.7136, 'lng' => 46.6753]);
        $this->assertSame([true, true, false, false], array_column(OnboardingWidget::venueSteps($this->provider), 'done'));

        // Activity without resources, then with resources.
        $activity = $draft->activities()->create(['sector_id' => $this->sector->id, 'name_ar' => 'بلياردو', 'price_per_hour' => 50]);
        $steps = OnboardingWidget::venueSteps($this->provider);
        $this->assertFalse($steps[2]['done']);
        $this->assertSame(__('provider.onboarding.resources_todo'), $steps[2]['detail']);
        $activity->resources()->create(['name_ar' => 'طاولة 1']);
        $this->assertSame([true, true, true, false], array_column(OnboardingWidget::venueSteps($this->provider), 'done'));

        // Submitted: the checklist says it is with the Farah team; once published it disappears.
        app(VenueService::class)->submit($draft);
        $this->assertSame([true, true, true, true], array_column(OnboardingWidget::venueSteps($this->provider), 'done'));
        Livewire::test(OnboardingWidget::class)->assertSee(__('provider.onboarding.venue_ready'));
        app(VenueService::class)->approve($draft->fresh(), $this->admin);
        $this->assertFalse(OnboardingWidget::needsVenueSetup($this->provider));
    }

    public function test_an_activity_whose_category_was_switched_off_can_still_be_saved(): void
    {
        $this->asOwner();
        $activity = $this->activity($this->venue);
        $category = Category::create(['sector_id' => $activity->sector_id, 'name_ar' => 'سنوكر', 'name_en' => 'Snooker', 'slug' => 'snooker-off', 'is_active' => false]);
        Category::where('sector_id', $activity->sector_id)->update(['is_active' => false]);
        $activity->update(['category_id' => $category->id, 'image' => UploadedFile::fake()->image('a.png', 64, 64)->store('activities', 'public')]);
        $managers = ['ownerRecord' => $this->venue, 'pageClass' => ViewVenue::class];

        Livewire::test(ActivitiesRelationManager::class, $managers)
            ->callTableAction('edit', $activity, data: ['name_ar' => 'سنوكر جديد'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(['سنوكر جديد', $category->id], [$activity->fresh()->name_ar, $activity->fresh()->category_id]);

        // A type with no categories says so and is not saved.
        $other = Sector::where('slug', 'bowling')->firstOrFail();
        Category::where('sector_id', $other->id)->update(['is_active' => false]);
        Livewire::test(ActivitiesRelationManager::class, $managers)
            ->mountTableAction('edit', $activity)
            ->setTableActionData(['sector_id' => $other->id])
            ->assertFormFieldExists('category_id', checkFieldUsing: fn ($field) => $field->getPlaceholder() === __('provider.venues.no_category'))
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['category_id' => __('provider.venues.no_category')]);
        $this->assertSame([$activity->sector_id, $category->id], [$activity->fresh()->sector_id, $activity->fresh()->category_id]);
    }
}
