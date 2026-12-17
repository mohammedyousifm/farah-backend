<?php

namespace Tests\Feature\Provider;

use App\Enums\DocumentType;
use App\Enums\OrderStatus;
use App\Enums\ProviderStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessException;
use App\Filament\Provider\Pages\Auth\RegisterProvider;
use App\Filament\Provider\Pages\CheckIn;
use App\Filament\Provider\Pages\Dashboard;
use App\Filament\Provider\Pages\EditProviderProfile;
use App\Filament\Provider\Pages\Schedule;
use App\Filament\Provider\Resources\Bookings\BookingResource;
use App\Filament\Provider\Resources\Documents\DocumentResource;
use App\Filament\Provider\Resources\Documents\Pages\ManageDocuments;
use App\Filament\Provider\Resources\Ledger\LedgerEntryResource;
use App\Filament\Provider\Resources\Orders\OrderResource;
use App\Filament\Provider\Resources\Orders\Pages\ViewOrder;
use App\Filament\Provider\Resources\Orders\RelationManagers\BookingsRelationManager;
use App\Filament\Provider\Resources\Orders\RelationManagers\RefundsRelationManager;
use App\Filament\Provider\Resources\Reviews\Pages\ManageReviews;
use App\Filament\Provider\Resources\Reviews\ReviewResource;
use App\Filament\Provider\Resources\SectorRequests\Pages\ManageSectorRequests;
use App\Filament\Provider\Resources\SectorRequests\SectorRequestResource;
use App\Filament\Provider\Resources\Settlements\SettlementResource;
use App\Filament\Provider\Resources\Team\MemberResource;
use App\Filament\Provider\Resources\Team\Pages\ManageMembers;
use App\Filament\Provider\Resources\Venues\Pages\ViewVenue;
use App\Filament\Provider\Resources\Venues\RelationManagers\ActivitiesRelationManager;
use App\Filament\Provider\Resources\Venues\RelationManagers\MediaRelationManager;
use App\Filament\Provider\Resources\Venues\RelationManagers\ResourcesRelationManager;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Widgets\BalancesWidget;
use App\Filament\Provider\Widgets\LatestOrdersWidget;
use App\Filament\Provider\Widgets\OnboardingWidget;
use App\Filament\Provider\Widgets\ProviderStatsWidget;
use App\Filament\Support\Fmt;
use App\Models\City;
use App\Models\OtpCode;
use App\Models\Provider;
use App\Models\ProviderMember;
use App\Models\Review;
use App\Models\Sector;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\ProviderService;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Provider web dashboard (/provider): every page renders in both languages, tenancy,
 * member permissions, onboarding / suspended restrictions and the account workflows.
 */
class ProviderPanelTest extends ProviderPanelTestCase
{
    /** @return array<string, string> name => url */
    private function pageUrls(Provider $tenant): array
    {
        Filament::setCurrentPanel(Filament::getPanel('provider'));
        $venue = $tenant->venues()->first();
        $order = $tenant->orders()->first();
        $t = ['tenant' => $tenant];

        $urls = [
            'dashboard' => Dashboard::getUrl(...$t),
            'profile' => EditProviderProfile::getUrl(...$t),
            'check-in' => CheckIn::getUrl(...$t),
            'schedule' => Schedule::getUrl(...$t),
            'documents' => DocumentResource::getUrl(...$t),
            'sector-requests' => SectorRequestResource::getUrl(...$t),
            'venues' => VenueResource::getUrl(...$t),
            'venues.create' => VenueResource::getUrl('create', ...$t),
            'bookings' => BookingResource::getUrl(...$t),
            'orders' => OrderResource::getUrl(...$t),
            'team' => MemberResource::getUrl(...$t),
            'ledger' => LedgerEntryResource::getUrl(...$t),
            'settlements' => SettlementResource::getUrl(...$t),
            'reviews' => ReviewResource::getUrl(...$t),
        ];
        if ($venue) {
            $urls['venues.view'] = VenueResource::getUrl('view', ['record' => $venue], ...$t);
            $urls['venues.edit'] = VenueResource::getUrl('edit', ['record' => $venue], ...$t);
        }
        if ($order) {
            $urls['orders.view'] = OrderResource::getUrl('view', ['record' => $order], ...$t);
        }

        return $urls;
    }

    public function test_owner_can_open_every_page_in_both_languages(): void
    {
        $this->booking();
        $urls = $this->pageUrls($this->provider);
        $this->assertArrayHasKey('orders.view', $urls);

        $this->actingAs($this->owner, 'provider');
        // One venue per provider: with a venue already there, "create" is closed.
        $this->assertStatuses(['venues.create' => $urls['venues.create']], 403);
        unset($urls['venues.create']);
        $this->assertStatuses($urls, 200);

        $this->withSession(['admin_locale' => 'en']);
        $this->assertStatuses($urls, 200);
        foreach ($urls as $url) {
            $html = (string) $this->get($url)->getContent();
            $this->assertDoesNotMatchRegularExpression('/provider\.(fields|resources|nav|dashboard|balances|venues|schedule|bookings|orders|team|permissions|checkin|onboarding|banner|profile|sectors|sector_requests|documents|settlements|finance|tabs|days|reviews|register|actions)\.[a-z_]+/', $html, "Untranslated key on {$url}");
            $this->assertDoesNotMatchRegularExpression('/(enums|api)\.[a-z_]+\.[a-z_]+/', strip_tags($html), "Untranslated key on {$url}");
        }
    }

    /** Widgets and relation managers load lazily, so render them directly. */
    public function test_the_payment_page_reads_like_a_receipt(): void
    {
        $order = $this->booking();
        $this->asOwner();
        $page = fn () => Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertOk();

        $page()->assertSee($order->number)->assertSee(__('provider.orders.net'))->assertSee(Fmt::sar($order->providerNetAfterRefunds()))
            ->assertDontSee(__('provider.orders.refunded'))->assertDontSee(__('provider.orders.other'))->assertDontSee(__('provider.no_value'));
        $this->assertFalse(RefundsRelationManager::canViewForRecord($order, ViewOrder::class));

        // Never paid: no share is promised.
        $order->forceFill(['status' => OrderStatus::Expired, 'confirmed_at' => null])->saveQuietly();
        $page()->assertSee(__('provider.orders.not_counted'))->assertDontSee(__('provider.orders.net'));
    }

    public function test_widgets_and_relation_managers_render(): void
    {
        $order = $this->booking();
        $this->venue->media()->create(['type' => 'video', 'url' => 'https://example.com/v.mp4', 'sort_order' => 1]);
        $this->asOwner();

        foreach ([ProviderStatsWidget::class, LatestOrdersWidget::class, BalancesWidget::class, OnboardingWidget::class] as $widget) {
            Livewire::test($widget)->assertOk();
        }

        $activity = $this->activity($this->venue);
        Livewire::test(ActivitiesRelationManager::class, ['ownerRecord' => $this->venue, 'pageClass' => ViewVenue::class])
            ->assertOk()->assertCanSeeTableRecords([$activity]);
        Livewire::test(ResourcesRelationManager::class, ['ownerRecord' => $this->venue, 'pageClass' => ViewVenue::class])
            ->assertOk()->assertCanSeeTableRecords($activity->resources);
        Livewire::test(MediaRelationManager::class, ['ownerRecord' => $this->venue, 'pageClass' => ViewVenue::class])
            ->assertOk()->assertCanSeeTableRecords($this->venue->media);

        Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $order, 'pageClass' => ViewOrder::class])
            ->assertOk()->assertCanSeeTableRecords($order->bookings);
        $refund = $order->refunds()->create(['number' => 'REF-TEST', 'type' => 'full', 'amount' => $order->total, 'status' => 'processed']);
        Livewire::test(RefundsRelationManager::class, ['ownerRecord' => $order, 'pageClass' => ViewOrder::class])->assertOk()->assertCanSeeTableRecords([$refund]);
    }

    public function test_root_redirects_to_the_default_tenant(): void
    {
        $this->actingAs($this->owner, 'provider')->get('/provider')
            ->assertRedirect(Dashboard::getUrl(tenant: $this->provider));
    }

    public function test_member_permissions_decide_which_modules_open(): void
    {
        $this->booking();
        $urls = $this->pageUrls($this->provider);
        $only = fn (array $names) => array_intersect_key($urls, array_flip($names));

        // Sees orders and bookings, nothing else.
        $this->actingAs($this->staff(['orders.view']), 'provider');
        $this->assertStatuses($only(['dashboard', 'orders', 'orders.view', 'bookings', 'schedule']), 200);
        // The store, its reviews and its activity types open only with their own permission (WEB-20).
        $this->assertStatuses($only(['profile', 'documents', 'check-in', 'team', 'ledger', 'settlements', 'venues', 'venues.view', 'venues.create', 'venues.edit', 'reviews', 'sectors']), 403);

        // Counter staff: check-in only.
        $this->flushSession(); // AuthenticateSession ties the session to one user's password hash
        $this->actingAs($this->staff(['bookings.checkin'], 'door@example.com'), 'provider');
        $this->assertStatuses($only(['dashboard', 'check-in']), 200);
        $this->assertStatuses($only(['orders', 'bookings', 'schedule', 'venues', 'venues.create', 'venues.edit', 'ledger', 'reviews', 'sectors']), 403);

        // Venue manager: venues and the schedule, no orders.
        $this->flushSession();
        $this->actingAs($this->staff(['venues.manage'], 'venues@example.com'), 'provider');
        $this->assertStatuses($only(['venues', 'venues.edit', 'schedule']), 200);
        $this->assertStatuses($only(['orders', 'bookings', 'check-in', 'venues.create']), 403); // create: the provider already has its venue
    }

    public function test_deactivated_member_loses_access(): void
    {
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'password', 'type' => UserType::Customer, 'status' => 'active']);
        $this->provider->members()->create(['user_id' => $staff->id, 'role' => 'manager', 'is_active' => false]);

        $this->actingAs($staff, 'provider')->get('/provider')->assertForbidden();
    }

    public function test_user_cannot_reach_another_providers_tenant_or_records(): void
    {
        $other = $this->provider(null, 'Other');
        $foreignVenue = $this->venue($other);
        $foreignOrder = $this->booking($foreignVenue);
        $otherUrls = $this->pageUrls($other);

        $this->actingAs($this->owner, 'provider');
        $this->assertStatuses(array_intersect_key($otherUrls, array_flip(['dashboard', 'venues', 'bookings', 'schedule', 'orders', 'ledger'])), 404);

        // Another provider's record under my own tenant URL.
        $this->get(VenueResource::getUrl('view', ['record' => $foreignVenue], tenant: $this->provider))->assertNotFound();
        $this->get(VenueResource::getUrl('edit', ['record' => $foreignVenue], tenant: $this->provider))->assertNotFound();
        $this->get(OrderResource::getUrl('view', ['record' => $foreignOrder], tenant: $this->provider))->assertNotFound();

        // Lists and the schedule never show the other provider's data.
        $this->get(BookingResource::getUrl(tenant: $this->provider))->assertOk()->assertDontSee($foreignOrder->bookings->first()->code);
        $this->get(Schedule::getUrl(['venueId' => $foreignVenue->id], tenant: $this->provider))->assertOk()
            ->assertDontSee($foreignOrder->bookings->first()->code);
    }

    public function test_admin_and_customer_cannot_use_the_provider_panel(): void
    {
        $customer = $this->customer('+966502222222', ['email' => 'customer0@example.com', 'password' => 'password']);

        $this->actingAs($this->admin, 'provider')->get('/provider')->assertForbidden();
        $this->actingAs($customer, 'provider')->get('/provider')->assertForbidden();
        auth('provider')->logout();

        Filament::setCurrentPanel(Filament::getPanel('provider'));
        foreach (['admin@farah.sa', 'customer0@example.com'] as $email) {
            Livewire::test(Login::class)
                ->fillForm(['email' => $email, 'password' => 'password'])
                ->call('authenticate')
                ->assertHasFormErrors(['email']);
            $this->assertGuest('provider');
        }

        Livewire::test(Login::class)
            ->fillForm(['email' => 'owner@example.com', 'password' => 'password'])
            ->call('authenticate')
            ->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($this->owner, 'provider');
    }

    public function test_pending_provider_reads_every_page_but_changes_only_the_setup_ones(): void
    {
        $this->provider->update(['status' => ProviderStatus::Pending, 'submitted_at' => null, 'iban' => null, 'bank_name' => null]);
        $urls = $this->pageUrls($this->provider->fresh());

        $this->actingAs($this->owner, 'provider');
        // Every page can be opened and read before approval (the day-to-day ones are simply empty); what acts on
        // bookings (check-in) stays closed until the account is approved.
        $this->assertStatuses(array_intersect_key($urls, array_flip(['dashboard', 'profile', 'documents', 'sectors', 'sector-requests', 'team', 'venues', 'venues.view', 'bookings', 'schedule', 'orders', 'ledger', 'settlements', 'reviews'])), 200);
        $this->assertStatuses(array_intersect_key($urls, array_flip(['venues.create', 'check-in'])), 403);
        $this->get($urls['dashboard'])
            ->assertSee(__('provider.onboarding.title'))
            ->assertSee(__('provider.banner.created'))
            ->assertSee(__('provider.onboarding.account_venue'))
            ->assertDontSee(__('provider.onboarding.step_documents'))
            ->assertDontSee('provider.onboarding.');

        $missing = OnboardingWidget::missingProfileFields($this->provider->fresh());
        // The bank account is part of the first step: this provider has none yet, so it is asked for.
        $this->assertContains(__('provider.fields.iban'), $missing);
        $this->assertContains(__('provider.fields.bank_name'), $missing);
        $this->assertSame([], OnboardingWidget::documentChecklist($this->provider)); // no extra request
        $this->assertSame([], OnboardingWidget::requiredDocuments($this->provider)); // no file is required by default
    }

    public function test_suspended_provider_is_read_only(): void
    {
        app(ProviderService::class)->suspend($this->provider, $this->admin, 'Test');
        $urls = $this->pageUrls($this->provider->fresh());

        $this->actingAs($this->owner, 'provider');
        $this->assertStatuses(array_intersect_key($urls, array_flip(['dashboard', 'venues', 'venues.view', 'bookings', 'schedule', 'orders', 'ledger', 'profile'])), 200);
        $this->assertStatuses(array_intersect_key($urls, array_flip(['venues.create', 'venues.edit', 'check-in'])), 403);
        $this->get($urls['dashboard'])->assertSee(__('provider.banner.suspended.title'));

        // The schedule is visible but nothing can be booked or blocked.
        $this->panel($this->provider->fresh());
        $this->assertFalse(Schedule::canBook());
        $this->assertFalse(Schedule::canBlock());
    }

    public function test_sign_up_refuses_an_email_or_mobile_already_in_use_before_sending_a_code(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('provider'));
        User::create(['name' => 'Taken', 'email' => 'Taken.Person@example.com', 'phone' => '+966559998877', 'password' => 'password', 'type' => 'customer', 'status' => 'active']);
        $codes = OtpCode::count();

        Livewire::test(RegisterProvider::class)
            ->fillForm(['name' => 'New Owner', 'email' => 'taken.person@example.com', 'phone' => '0559998877'])
            ->call('sendCode', 'email')
            ->assertHasErrors(['data.email'])
            ->call('sendCode', 'phone')
            ->assertHasErrors(['data.phone']);

        $this->assertSame($codes, OtpCode::count());
    }

    public function test_registration_creates_a_pending_provider_and_signs_in(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('provider'));

        Livewire::test(RegisterProvider::class)
            ->fillForm([
                'name' => 'New Owner',
                'email' => 'new.owner@example.com',
                'phone' => '0551234567',
                'password' => 'Secret-pass-123',
                'name_ar' => 'منشأة جديدة',
                'name_en' => 'New Co',
                'cr_number' => '1010101010',
                'city_id' => City::first()->id,

                'terms' => true,
            ])
            ->call('sendCode', 'email')->set('data.email_code', '1234')->call('confirmCode', 'email')->call('sendCode', 'phone')->set('data.phone_code', '1234')->call('confirmCode', 'phone')
            ->call('register')
            ->assertHasNoFormErrors();

        $user = User::where('email', 'new.owner@example.com')->firstOrFail();
        $provider = $user->ownedProvider;
        $this->assertSame(UserType::Provider, $user->type);
        $this->assertSame('+966551234567', $user->phone);
        $this->assertTrue(Hash::check('Secret-pass-123', $user->password));
        $this->assertSame(ProviderStatus::Pending, $provider->status);
        // Not with the Farah team yet: the owner completes the steps, then sends the request.
        $this->assertTrue($provider->isDraft());
        $this->assertSame('establishment', $provider->type->value);
        // The map link is not asked at sign-up any more: it belongs to the store.
        $this->assertNull($provider->maps_url);
        $this->assertTrue($provider->members()->where('user_id', $user->id)->where('role', 'owner')->exists());
        $this->assertAuthenticatedAs($user, 'provider');
        // The e-mail and the mobile were confirmed with a code on the sign-up page: the dashboard opens at once.
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertNotNull($user->phone_verified_at);
        $this->actingAs($user->fresh(), 'provider')->get(Dashboard::getUrl(tenant: $provider))->assertOk();
    }

    public function test_registration_checks_mobile_and_password_and_mistakes_cost_no_try(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('provider'));

        $form = [
            'name' => 'New Owner', 'email' => 'strict.owner@example.com', 'phone' => '05512345',
            'password' => 'password1',
            'name_ar' => 'منشأة', 'cr_number' => '1010101010',
            'city_id' => City::first()->id, 'terms' => true,
        ];
        $page = Livewire::test(RegisterProvider::class);

        // Five wrong presses in a row: each shows the mistakes, none uses up a try.
        foreach (range(1, 5) as $ignored) {
            $page->fillForm($form)->call('register')->assertHasFormErrors(['phone', 'password']);
        }
        $this->assertSame(0, User::where('email', 'strict.owner@example.com')->count());

        // A Latin text in the Arabic name is refused (FARAH-DATA-001).
        $page->fillForm([...$form, 'phone' => '0551234560', 'password' => 'Secret#2026', 'name_ar' => 'Xena Cochran'])
            ->call('register')->assertHasFormErrors(['name_ar']);

        // A strong password and a valid mobile go through; no bank details are asked at sign-up.
        $page->fillForm([...$form, 'phone' => '0551234560', 'password' => 'Secret#2026'])
            ->call('sendCode', 'email')->set('data.email_code', '1234')->call('confirmCode', 'email')->call('sendCode', 'phone')->set('data.phone_code', '1234')->call('confirmCode', 'phone')
            ->call('register')->assertHasNoFormErrors();

        $user = User::where('email', 'strict.owner@example.com')->firstOrFail();
        $this->assertSame('+966551234560', $user->phone);
        $this->assertNull($user->ownedProvider->iban);
    }

    public function test_the_platform_asks_for_a_document_and_the_provider_sees_exactly_that(): void
    {
        Storage::fake('local');
        $service = app(ProviderService::class);
        $this->provider->update(['status' => ProviderStatus::Pending, 'approved_at' => null]);

        $service->requestDocument($this->provider, DocumentType::License, 'ترخيص نشاط الألعاب الإلكترونية', $this->admin);

        $rows = OnboardingWidget::documentChecklist($this->provider);
        $this->assertCount(1, $rows);
        $this->assertSame('todo', $rows[0]['state']);
        $this->assertStringContainsString('ترخيص نشاط الألعاب الإلكترونية', $rows[0]['label']);
        $this->assertSame('document_requested', $this->owner->notifications()->latest()->first()?->data['key']);

        // Approval waits for it.
        try {
            $service->approve($this->provider, $this->admin);
            $this->fail('approved with a requested document missing');
        } catch (BusinessException $e) {
            $this->assertSame('requested_documents', $e->errorCode);
        }

        // The provider uploads it: the request is answered and waits for review; a rejection opens it again.
        $this->asOwner();
        $document = DocumentResource::store(['type' => 'license', 'file_path' => UploadedFile::fake()->create('l.pdf', 10)->store('d', 'local')]);
        $this->assertSame('waiting', OnboardingWidget::documentChecklist($this->provider)[0]['state']);
        $this->assertFalse(OnboardingWidget::hasOpenRequests($this->provider));

        $service->rejectDocument($document, $this->admin, 'غير واضح');
        $this->assertTrue(OnboardingWidget::hasOpenRequests($this->provider));
    }

    public function test_profile_documents_sector_request_and_review_reply(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $this->provider->update(['iban' => 'SA0380000000608010167519']);
        $order = $this->booking();
        $review = Review::create([
            'user_id' => $this->customer('+966503333333')->id, 'order_id' => $order->id, 'venue_id' => $this->venue->id,
            'provider_id' => $this->provider->id, 'rating' => 5, 'comment' => 'Great tables', 'status' => 'published',
        ]);
        $this->asOwner();

        Livewire::test(EditProviderProfile::class)
            ->fillForm(['name_en' => 'Layali Updated', 'bio_ar' => 'نبذة جديدة'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Layali Updated', $this->provider->fresh()->name_en);

        $docs = $this->provider->documents()->count();
        // The admin chose which documents every store attaches; each is one row with its own "attach" button.
        Setting::put('required_document_types', 'commercial_register,vat_certificate', 'providers');
        Livewire::test(ManageDocuments::class)
            ->assertSee(DocumentType::VatCertificate->getLabel())
            ->set('uploads.vat_certificate__0', UploadedFile::fake()->create('vat.pdf', 100, 'application/pdf'))
            ->assertHasNoErrors();
        $this->assertSame($docs + 1, $this->provider->documents()->count());
        $attached = $this->provider->documents()->latest('id')->first();
        $this->assertSame(['pending', 'vat_certificate'], [$attached->status->value, $attached->type->value]);

        // A file of another kind is refused and nothing is kept.
        Livewire::test(ManageDocuments::class)
            ->set('uploads.vat_certificate__0', UploadedFile::fake()->create('vat.exe', 100, 'application/x-msdownload'))
            ->assertHasErrors(['uploads.vat_certificate__0']);
        $this->assertSame($docs + 1, $this->provider->documents()->count());

        $sector = Sector::whereNotIn('id', $this->provider->sectors()->pluck('sectors.id'))->firstOrFail();
        Livewire::test(ManageSectorRequests::class)
            ->callAction('create', ['sector_id' => $sector->id, 'description' => 'please'])
            ->assertHasNoActionErrors();
        $this->assertTrue($this->provider->sectorRequests()->where('sector_id', $sector->id)->where('status', 'pending')->exists());

        Livewire::test(ManageReviews::class)
            ->assertCanSeeTableRecords([$review])
            ->callTableAction('reply', $review, ['reply' => 'شكراً لك'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('شكراً لك', $review->fresh()->provider_reply);
    }

    public function test_team_invite_grants_the_new_permission_names_and_notifies(): void
    {
        Notification::fake();
        $this->asOwner();

        $this->assertSame(
            ['venues.manage', 'orders.view', 'orders.offline', 'bookings.checkin', 'finance.view', 'team.manage', 'reviews.reply', 'profile.manage'],
            ProviderMember::PERMISSIONS,
        );
        foreach (MemberResource::permissionOptions() as $permission => $label) {
            $this->assertStringNotContainsString('provider.permissions', $label, $permission);
        }

        Livewire::test(ManageMembers::class)
            ->callAction('invite', [
                'name' => 'Door Staff', 'email' => 'door@example.com', 'phone' => '0559998887',
                'role' => 'staff', 'permissions' => ['bookings.checkin'],
                'access' => 'password', 'password' => 'Temp-pass-123',
            ])
            ->assertHasNoActionErrors();

        $member = User::where('email', 'door@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('Temp-pass-123', $member->password));
        $membership = ProviderMember::where('user_id', $member->id)->where('provider_id', $this->provider->id)->firstOrFail();
        $this->assertTrue($membership->allows('bookings.checkin'));
        $this->assertFalse($membership->allows('venues.manage'));
        $this->assertFalse($membership->allows('finance.view'));
        Notification::assertSentTo($member, SystemNotification::class);
    }

    /**
     * Account takeover: inviting an existing account (an app customer signs in by OTP and has no password) must never
     * give it a password chosen by the inviter, who could then sign in as that person and act for their own store.
     */
    public function test_team_invite_never_sets_a_password_on_an_existing_account(): void
    {
        Notification::fake();
        $victim = $this->customer('+966501231234', ['name' => 'Other Owner', 'email' => 'victim@example.com']);
        $this->assertNull($victim->password);
        $this->asOwner();

        foreach ([['email' => 'victim@example.com', 'phone' => null], ['email' => 'someone-new@example.com', 'phone' => '0501231234']] as $i => $who) {
            Livewire::test(ManageMembers::class)
                ->callAction('invite', $who + [
                    'name' => 'Victim', 'role' => 'staff', 'permissions' => ['orders.view'],
                    'access' => 'password', 'password' => 'Attacker-pass-1',
                ])
                ->assertHasNoActionErrors();
            if ($i === 0) {
                ProviderMember::where('user_id', $victim->id)->update(['is_active' => false]);
            }
        }

        $this->assertNull($victim->fresh()->password);
        $this->assertFalse(User::where('email', 'someone-new@example.com')->exists());
    }

    /** Staff holding team.manage cannot hand out more than they hold (same rule as the provider API). */
    public function test_staff_with_team_manage_cannot_grant_more_than_they_hold(): void
    {
        Notification::fake();
        $this->actingAs($this->staff(['team.manage', 'orders.view']), 'provider');
        $this->panel();

        Livewire::test(ManageMembers::class)->callAction('invite', [
            'name' => 'Alt', 'email' => 'alt@example.com', 'role' => 'manager', 'access' => 'reset_link',
        ]);
        Livewire::test(ManageMembers::class)->callAction('invite', [
            'name' => 'Alt', 'email' => 'alt2@example.com', 'role' => 'staff', 'permissions' => ['finance.view'], 'access' => 'reset_link',
        ]);
        $this->assertFalse(User::whereIn('email', ['alt@example.com', 'alt2@example.com'])->exists());

        $other = $this->staff(['orders.view'], 'other@example.com');
        $membership = ProviderMember::where('user_id', $other->id)->firstOrFail();
        Livewire::test(ManageMembers::class)->callTableAction('edit_access', $membership, ['role' => 'manager']);
        Livewire::test(ManageMembers::class)->callTableAction('edit_access', $membership, ['role' => 'staff', 'permissions' => ['profile.manage']]);
        $this->assertSame('staff', $membership->fresh()->role);
        $this->assertSame(['orders.view'], $membership->fresh()->permissions);

        // Within their own rights it works.
        Livewire::test(ManageMembers::class)->callAction('invite', [
            'name' => 'Helper', 'email' => 'helper@example.com', 'role' => 'staff', 'permissions' => ['orders.view'], 'access' => 'reset_link',
        ])->assertHasNoActionErrors();
        $this->assertTrue(User::where('email', 'helper@example.com')->exists());
    }

    /** A dashboard upload field only takes a fresh upload or the record's own path, never another provider's file. */
    public function test_upload_fields_reject_a_tampered_file_path(): void
    {
        Storage::fake('local');
        $other = $this->provider(null, 'Other');
        Setting::put('required_document_types', 'commercial_register', 'providers'); // the upload slot under test
        $secret = "providers/{$other->id}/documents/national-id.pdf";
        Storage::disk('local')->put($secret, '%PDF-1.4 secret');
        $this->asOwner();

        $docs = $this->provider->documents()->count();
        Livewire::test(ManageDocuments::class)
            ->set('uploads.commercial_register__0', ['tampered' => $secret])
            ->assertHasErrors(['uploads.commercial_register__0']);
        $this->assertSame($docs, $this->provider->documents()->count());
        $this->assertTrue(Storage::disk('local')->exists($secret));
    }

    public function test_global_search_is_scoped_to_the_tenant(): void
    {
        $mine = $this->booking();
        $other = $this->provider(null, 'Other');
        $foreignVenue = $this->venue($other, ['name_ar' => 'صالة الجيران', 'name_en' => 'Neighbour hall']);
        $foreign = $this->booking($foreignVenue);
        $this->asOwner();

        $search = Filament::getGlobalSearchProvider();
        $titles = fn (string $q) => collect($search->getResults($q)?->getCategories() ?? [])->flatten(1)->map(fn ($r) => (string) $r->title)->all();

        $this->assertContains($mine->number, $titles($mine->number));
        $this->assertNotContains($foreign->number, $titles($foreign->number));
        $this->assertContains($mine->bookings->first()->code, $titles($mine->bookings->first()->code));
        $this->assertSame([], $titles($foreign->bookings->first()->code));
        $this->assertContains($this->venue->name_ar, $titles(mb_substr($this->venue->name_ar, 0, 5)));
        $this->assertSame([], $titles('الجيران'));
    }
}
