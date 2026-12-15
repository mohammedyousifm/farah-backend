<?php

namespace Tests\Feature\Admin;

use App\Enums\ProviderStatus;
use App\Enums\UserType;
use App\Filament\Resources\Providers\Pages\CreateProvider;
use App\Models\Provider;
use App\Models\User;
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

        Livewire::test(CreateProvider::class)->assertFormFieldDoesNotExist('owner_id')
            ->fillForm($this->form())->call('create')->assertHasNoFormErrors();

        $owner = User::where('email', 'salem@example.com')->firstOrFail();
        $provider = Provider::where('owner_id', $owner->id)->firstOrFail();

        $this->assertSame($users + 1, User::count());
        $this->assertSame(UserType::Provider, $owner->type);
        $this->assertTrue($owner->isActive());
        $this->assertNotNull($owner->email_verified_at);
        $this->assertSame('+966551234567', $owner->phone);
        $this->assertTrue(Hash::check('Farah-Owner-2026', $owner->password));
        // With the Farah team at once, reachable on the owner's contacts, and the owner is its first member.
        $this->assertSame(ProviderStatus::Pending, $provider->status);
        $this->assertNotNull($provider->submitted_at);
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
}
