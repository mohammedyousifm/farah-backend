<?php

namespace Tests\Feature\Admin;

use App\Enums\ProviderStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Enums\VenueStatus;
use App\Filament\Resources\Providers\Pages\CreateProvider;
use App\Models\Provider;
use App\Models\User;
use App\Services\ProviderService;
use App\Support\AdminEntry;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/**
 * "Add provider" in the admin is the sign-up done on the provider's behalf: a NEW owner account and the
 * provider are made together; no existing user is picked.
 *
 * Run: php artisan test tests/Feature/Admin/AdminAddsProviderTest.php
 */
class AdminAddsProviderTest extends AdminTestCase
{
    private function form(array $over = []): array
    {
        return $over + [
            'owner_name' => 'سالم العتيبي', 'owner_email' => 'Salem@Example.com', 'owner_phone' => '0551234567',
            'owner_password' => 'Farah-Owner-2026', 'name_ar' => 'ملاعب سالم', 'name_en' => 'Salem Courts',
        ];
    }

    public function test_adding_a_provider_makes_a_new_owner_account_with_it(): void
    {
        $this->actingAs($this->superAdmin());
        $users = User::count();

        // Only the first step is asked: no logo, bank or contact tabs here.
        Livewire::test(CreateProvider::class)->assertFormFieldDoesNotExist('owner_id')
            ->assertFormFieldDoesNotExist('iban')->assertFormFieldDoesNotExist('logo')
            ->fillForm($this->form())->call('create')->assertHasNoFormErrors();

        $owner = User::where('email', 'salem@example.com')->firstOrFail();
        $provider = Provider::where('owner_id', $owner->id)->firstOrFail();

        $this->assertSame($users + 1, User::count());
        $this->assertSame(UserType::Provider, $owner->type);
        $this->assertTrue($owner->isActive());
        $this->assertNotNull($owner->email_verified_at);
        $this->assertSame('+966551234567', $owner->phone);
        $this->assertTrue(Hash::check('Farah-Owner-2026', $owner->password));
        // A draft, as after a sign-up (the steps are completed in the dashboard), reachable on the owner's
        // contacts, and the owner is its first member.
        $this->assertSame(ProviderStatus::Pending, $provider->status);
        $this->assertTrue($provider->isDraft());
        $this->assertSame(['salem@example.com', '+966551234567'], [$provider->email, $provider->phone]);
        $this->assertTrue($provider->members()->where('user_id', $owner->id)->where('role', 'owner')->exists());
        $this->assertDatabaseHas('audit_logs', ['action' => 'provider.created_by_admin']);
    }

    public function test_an_e_mail_or_mobile_already_registered_is_refused_and_nothing_is_made(): void
    {
        $this->actingAs($this->superAdmin());
        User::factory()->create(['email' => 'salem@example.com', 'phone' => '+966551234567']);
        [$users, $providers] = [User::count(), Provider::count()];

        Livewire::test(CreateProvider::class)->fillForm($this->form())->call('create')
            ->assertHasFormErrors(['owner_email', 'owner_phone']);
        Livewire::test(CreateProvider::class)->fillForm($this->form(['owner_email' => '', 'owner_password' => '']))->call('create')
            ->assertHasFormErrors(['owner_email', 'owner_password']);

        $this->assertSame([$users, $providers], [User::count(), Provider::count()]);
    }

    public function test_an_admin_opens_the_provider_dashboard_with_a_link_that_works_once(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin);
        Livewire::test(CreateProvider::class)->fillForm($this->form())->call('create')->assertHasNoFormErrors();
        $provider = Provider::where('name_ar', 'ملاعب سالم')->firstOrFail();

        $link = AdminEntry::link($provider, $admin);
        $this->assertNotNull($link);
        $this->assertDatabaseHas('audit_logs', ['action' => 'provider.entered_by_admin', 'user_id' => $admin->id]);
        $path = parse_url($link, PHP_URL_PATH);

        // The link signs the admin in to the provider's dashboard as its owner, and says so on every page.
        $this->get($path)->assertRedirect();
        $this->assertSame($provider->owner_id, auth('provider')->id());
        $this->assertSame($admin->id, session(AdminEntry::SESSION_KEY));
        $this->get(Filament::getPanel('provider')->getUrl($provider))->assertOk()
            ->assertSee(__('provider.admin_entry.leave'));

        // Used once: the same link opens nothing again, and neither does a made-up one.
        auth('provider')->logout();
        $this->get($path)->assertForbidden();
        $this->get('/enter-store/'.str_repeat('a', 64))->assertForbidden();
        $this->assertNull(auth('provider')->id());
    }

    public function test_the_link_is_not_made_for_an_owner_who_is_suspended_and_it_expires(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin);
        Livewire::test(CreateProvider::class)->fillForm($this->form())->call('create')->assertHasNoFormErrors();
        $provider = Provider::where('name_ar', 'ملاعب سالم')->firstOrFail();

        $path = parse_url(AdminEntry::link($provider, $admin), PHP_URL_PATH);
        $this->travel(2)->minutes();
        $this->get($path)->assertForbidden();

        $provider->owner->update(['status' => UserStatus::Suspended]);
        $this->assertNull(AdminEntry::link($provider->fresh(), $admin));
    }

    /** Approving a provider whose complete store was never sent publishes that store too (no hidden draft). */
    public function test_approving_a_provider_publishes_its_complete_draft_store(): void
    {
        $provider = $this->provider();
        $venue = $this->venue($provider, ['lat' => 24.7136, 'lng' => 46.6753]);
        $venue->update(['status' => VenueStatus::Draft, 'submitted_at' => null, 'published_at' => null]);
        $provider->update(['status' => ProviderStatus::Pending, 'submitted_at' => now()]);

        app(ProviderService::class)->approve($provider->fresh(), $this->superAdmin());

        $this->assertSame(VenueStatus::Published, $venue->fresh()->status);
    }
}
