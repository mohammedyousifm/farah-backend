<?php

namespace Tests\Feature\Admin;

use App\Enums\DocumentStatus;
use App\Enums\ProviderStatus;
use App\Enums\VenueStatus;
use App\Filament\Resources\Providers\Pages\ViewProvider;
use App\Filament\Resources\Providers\ProviderResource;
use App\Filament\Resources\Providers\RelationManagers as ProviderTabs;
use App\Filament\Resources\StaticPages\StaticPageResource;
use App\Filament\Resources\Users\RelationManagers\OrdersRelationManager as CustomerOrders;
use App\Filament\Resources\Venues\Pages\ViewVenue;
use App\Filament\Resources\Venues\RelationManagers as VenueTabs;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Page;
use App\Models\Sector;
use App\Models\User;
use App\Services\ProviderService;
use App\Services\VenueService;
use App\Support\LocalTime;
use App\Support\PhoneSearch;

/** QA round 2026-11-29, admin panel: the bell, tabs that follow permissions, role map, review rules, search, local time. */
class QaAdminFixesTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->world();
        $this->usePanel();
    }

    // ------------------------------------------------------------------ ADM1-16 / ADM2-17

    public function test_the_admin_top_bar_has_the_notifications_bell(): void
    {
        $this->actingAs($this->superAdmin('support'));

        $this->get('/admin')->assertOk()->assertSee('fi-topbar-database-notifications-btn', false);
    }

    // ------------------------------------------------------------------ ADM1-17 / ADM2-16

    /** @return array<string, array{0: class-string, 1: string}> tab => [relation manager, module it needs] */
    private function tabs(): array
    {
        return [
            'provider.documents' => [ProviderTabs\DocumentsRelationManager::class, 'documents'],
            'provider.sectors' => [ProviderTabs\SectorsRelationManager::class, 'providers'],
            'provider.members' => [ProviderTabs\MembersRelationManager::class, 'providers'],
            'provider.venues' => [ProviderTabs\VenuesRelationManager::class, 'venues'],
            'provider.orders' => [ProviderTabs\OrdersRelationManager::class, 'orders'],
            'provider.settlements' => [ProviderTabs\SettlementsRelationManager::class, 'settlements'],
            'venue.activities' => [VenueTabs\ActivitiesRelationManager::class, 'venues'],
            'venue.bookings' => [VenueTabs\BookingsRelationManager::class, 'orders'],
            'venue.orders' => [VenueTabs\OrdersRelationManager::class, 'orders'],
            'customer.orders' => [CustomerOrders::class, 'orders'],
        ];
    }

    public function test_each_role_sees_only_the_tabs_of_modules_it_may_view(): void
    {
        // What each built-in role must and must not reach from a provider / venue page.
        $expected = [
            'content' => ['venue.activities' => true, 'venue.bookings' => false, 'venue.orders' => false, 'provider.orders' => false, 'provider.settlements' => false],
            'operations' => ['provider.documents' => true, 'provider.orders' => true, 'venue.bookings' => true, 'provider.settlements' => false],
            'support' => ['provider.orders' => true, 'venue.bookings' => true, 'provider.settlements' => false, 'provider.documents' => false],
            'finance' => ['provider.orders' => true, 'provider.settlements' => true, 'venue.orders' => true, 'provider.documents' => false],
            'super_admin' => ['provider.orders' => true, 'provider.settlements' => true, 'venue.bookings' => true, 'provider.documents' => true],
        ];

        foreach ($expected as $role => $cases) {
            $user = $this->superAdmin($role, "tabs-{$role}@farah.test");
            $this->actingAs($user);

            foreach ($this->tabs() as $name => [$manager, $module]) {
                $owner = str_starts_with($name, 'venue.') ? $this->venue : (str_starts_with($name, 'customer.') ? $this->buyer : $this->provider);
                $page = str_starts_with($name, 'venue.') ? ViewVenue::class : ViewProvider::class;
                $visible = $manager::canViewForRecord($owner, $page);

                // The tab follows its module's permission, for every relation manager of both pages.
                $this->assertSame($user->can("{$module}.view") || $user->can("{$module}.manage"), $visible, "{$role}: {$name}");
                if (array_key_exists($name, $cases)) {
                    $this->assertSame($cases[$name], $visible, "{$role}: {$name}");
                }
            }
        }
    }

    public function test_a_role_without_orders_does_not_get_booking_codes_or_phones_on_the_venue_page(): void
    {
        $this->actingAs($this->superAdmin('content'));

        $this->get('/admin/venues/'.$this->venue->getRouteKey())->assertOk()
            ->assertDontSee($this->order->number)
            ->assertDontSee($this->order->bookings->first()->code);
    }

    // ------------------------------------------------------------------ ADM2-19 / ADM2-23 / ADM2-24

    public function test_only_someone_who_manages_settlements_may_change_bank_details(): void
    {
        $this->actingAs($this->superAdmin('operations'));
        $this->assertTrue(ProviderResource::canManage());
        $this->assertFalse(ProviderResource::canEditBank());

        $this->actingAs($this->superAdmin('finance'));
        $this->assertTrue(ProviderResource::canEditBank());
    }

    public function test_system_pages_cannot_be_deleted_but_other_pages_can(): void
    {
        $this->actingAs($this->superAdmin());
        $terms = Page::firstOrCreate(['slug' => 'terms'], ['title_ar' => 'الشروط', 'title_en' => 'Terms', 'is_published' => true]);
        $other = Page::create(['slug' => 'qa-extra-page', 'title_ar' => 'صفحة', 'title_en' => 'Page', 'is_published' => true]);

        $this->assertFalse(StaticPageResource::canDelete($terms));
        $this->assertTrue(StaticPageResource::canDelete($other));
    }

    public function test_built_in_roles_reach_what_their_work_needs_and_no_more(): void
    {
        $this->actingAs($this->superAdmin('operations'));
        $this->get('/admin/orders')->assertOk();
        $this->get('/admin/audit-logs')->assertOk();
        $this->get('/admin/settlements')->assertForbidden();
        $this->get('/admin/settings')->assertForbidden();

        // AuthenticateSession pins the session to one user; start clean for the next role.
        $this->flushSession();
        auth()->guard('web')->logout();
        $this->actingAs($this->superAdmin('finance'));
        $this->get('/admin/users')->assertOk();
        $this->get('/admin/venues')->assertOk();
        $this->get('/admin/audit-logs')->assertForbidden();
    }

    public function test_an_admin_without_the_dashboard_permission_still_lands_on_a_usable_page(): void
    {
        $role = \Spatie\Permission\Models\Role::findOrCreate('qa-viewer', 'web');
        $role->syncPermissions(['providers.view']);
        $user = $this->superAdmin('qa-viewer');
        $this->actingAs($user);

        $this->get('/admin')->assertOk()->assertSee(__('admin.queue.providers'))->assertDontSee(__('admin.queue.refunds'));
        $this->get('/admin/orders')->assertForbidden();
    }

    // ------------------------------------------------------------------ ADM1-05 / 06 / 07 / 04

    public function test_a_type_left_unticked_at_approval_takes_its_activities_out_of_the_app(): void
    {
        $darts = Sector::create(['name_ar' => 'دارت', 'name_en' => 'Darts', 'slug' => 'qa-darts', 'is_active' => true]);
        $this->provider->sectors()->attach($darts->id, ['status' => 'pending']);
        $dartsActivity = $this->venue->activities()->create([
            'sector_id' => $darts->id, 'name_ar' => 'دارت', 'name_en' => 'Darts', 'price_per_hour' => 50, 'slot_minutes' => 60, 'min_slots' => 1, 'max_slots' => 2,
        ]);
        $billiards = $this->venue->activities()->where('sector_id', $this->sector->id)->first();
        $this->provider->documents()->update(['status' => DocumentStatus::Approved]);
        $this->provider->update(['status' => ProviderStatus::Pending]);

        app(ProviderService::class)->approve($this->provider->fresh(), $this->admin(), [$this->sector->id]);

        $this->assertSame('pending', $this->provider->sectors()->where('sectors.id', $darts->id)->first()->pivot->status);
        $this->assertSame(Activity::PENDING, $dartsActivity->fresh()->review_status);
        $this->assertFalse((bool) $dartsActivity->fresh()->is_active);
        $this->assertTrue((bool) $billiards->fresh()->is_active);

        // Rejecting the type later: reason kept on its activities, owner told, audit row written.
        app(ProviderService::class)->decideSector($this->provider, $darts, 'rejected', $this->admin(), 'No licence');
        $this->assertSame(Activity::REJECTED, $dartsActivity->fresh()->review_status);
        $this->assertSame('No licence', $dartsActivity->fresh()->review_note);
        $this->assertSame(1, $this->provider->owner->notifications()->where('data->key', 'provider_sector_rejected')->count());
        $this->assertTrue(AuditLog::where('action', 'provider_sector.rejected')->exists());
    }

    public function test_a_venue_is_not_published_while_its_provider_is_not_approved(): void
    {
        $this->provider->update(['status' => ProviderStatus::Pending]);

        $this->assertBusiness('provider_not_approved', fn () => app(VenueService::class)->approve($this->pendingVenue->fresh(), $this->admin()));
        $this->assertSame(VenueStatus::PendingReview, $this->pendingVenue->fresh()->status);
    }

    public function test_reactivating_a_provider_does_not_republish_a_venue_suspended_on_its_own(): void
    {
        $service = app(ProviderService::class);
        $own = $this->venue($this->provider, ['name_en' => 'Second']);
        app(VenueService::class)->suspend($own, $this->admin(), 'Its own problem');

        $service->suspend($this->provider, $this->admin(), 'Provider problem');
        $this->assertSame(VenueStatus::Suspended, $this->venue->fresh()->status);

        $service->reactivate($this->provider->fresh(), $this->admin());
        $this->assertSame(VenueStatus::Published, $this->venue->fresh()->status);
        $this->assertSame(VenueStatus::Suspended, $own->fresh()->status);
        $this->assertSame('Its own problem', $own->fresh()->rejection_reason);
        $this->assertSame(1, $this->provider->owner->notifications()->where('data->key', 'provider_reactivated')->count());
    }

    public function test_an_expired_document_is_not_approved_and_does_not_count(): void
    {
        \App\Models\Setting::put('required_document_types', 'commercial_register', 'providers'); // the register is asked for in this case
        $document = $this->provider->documents()->first();
        $document->update(['expires_at' => now()->subYear()->toDateString()]);

        $this->assertBusiness('document_expired', fn () => app(ProviderService::class)->approveDocument($document->fresh(), $this->admin()));

        $document->update(['status' => DocumentStatus::Approved]);
        $this->assertBusiness('missing_commercial_register', fn () => app(ProviderService::class)->assertRequiredDocuments($this->provider, []));
    }

    // ------------------------------------------------------------------ ADM1-21 / ADM2-21, ADM1-12

    public function test_a_mobile_is_found_however_it_is_typed(): void
    {
        foreach (['0502222222', '٠٥٠٢٢٢٢٢٢٢', '+966502222222', '966 50 222 2222', '00966502222222', '502222222'] as $typed) {
            $this->assertSame('502222222', PhoneSearch::core($typed), $typed);
            $this->assertTrue(PhoneSearch::where(User::query(), 'phone', $typed)->whereKey($this->buyer->id)->exists(), $typed);
        }

        $this->assertNull(PhoneSearch::core('Sara'));
        $this->assertSame('شركة 123', PhoneSearch::normalize('شركة ١٢٣'));
    }

    public function test_day_filters_are_days_on_the_business_clock(): void
    {
        config(['farah.timezone' => 'Asia/Riyadh']);

        // 01:30 in Riyadh on the 30th is 22:30 UTC on the 29th: it belongs to the 30th.
        $this->assertSame('2026-11-29 21:00:00', LocalTime::startOfDay('2026-11-30')->toDateTimeString());
        $this->assertSame('2026-11-30 20:59:59', LocalTime::endOfDay('2026-11-30')->toDateTimeString());
        $this->assertSame('2026-11-30 01:30', LocalTime::format(new \DateTimeImmutable('2026-11-29 22:30:00', new \DateTimeZone('UTC'))));
    }
}
