<?php

namespace Tests\Feature\Api;

use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Filament\Resources\AppVersions\Pages\ManageAppVersions;
use App\Models\AppVersion;
use App\Models\DeviceToken;
use App\Models\Setting;
use App\Models\User;
use App\Services\StoreReleases;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The forced update: an app older than `min_supported` for its platform gets 426, and the minimum is
 * raised from the stores only when that is safe.
 *
 * Run: php artisan test tests/Feature/Api/ForcedUpdateTest.php
 */
class ForcedUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function android(string $version, string $header = 'X-Platform'): array
    {
        return ['X-App-Version' => $version, $header => 'android'];
    }

    public function test_the_first_minimum_blocks_nobody(): void
    {
        $this->assertSame('1.0.0', AppVersion::minimum('android'));
        $this->assertSame('1.0.0', AppVersion::minimum('ios'));
        $this->getJson('/api/v1/venues', $this->android('1.0.0'))->assertOk();
    }

    public function test_an_old_version_gets_426(): void
    {
        AppVersion::find('android')->update(['latest' => '1.2.0', 'min_supported' => '1.2.0']);

        $this->getJson('/api/v1/venues', $this->android('1.1.9'))->assertStatus(426)
            ->assertJsonPath('code', 'update_required')->assertJsonPath('min_supported', '1.2.0');
        // The platform header of the builds already on phones is understood too, and 1.10 is newer than 1.2.
        $this->getJson('/api/v1/venues', $this->android('1.0.0', 'X-App-Platform'))->assertStatus(426);
        $this->getJson('/api/v1/venues', $this->android('1.10.0'))->assertOk();
        // The update screen itself must still load.
        $this->getJson('/api/v1/app/config', $this->android('1.0.0'))->assertOk()->assertJsonPath('data.min_app_version.android', '1.2.0');
    }

    public function test_the_current_version_passes_and_the_other_platform_is_untouched(): void
    {
        AppVersion::find('android')->update(['latest' => '1.2.0', 'min_supported' => '1.2.0']);

        $this->getJson('/api/v1/venues', $this->android('1.2.0'))->assertOk();
        $this->getJson('/api/v1/venues', ['X-App-Version' => '1.0.0', 'X-Platform' => 'ios'])->assertOk();
    }

    public function test_requests_without_the_headers_pass(): void
    {
        AppVersion::find('android')->update(['latest' => '9.0.0', 'min_supported' => '9.0.0']);

        $this->getJson('/api/v1/venues')->assertOk();
        $this->getJson('/api/v1/venues', ['X-App-Version' => '1.0.0'])->assertOk();
        $this->getJson('/api/v1/venues', ['X-Platform' => 'android'])->assertOk();
    }

    public function test_a_changed_minimum_is_seen_at_once(): void
    {
        $this->getJson('/api/v1/venues', $this->android('1.0.0'))->assertOk(); // fills the cache

        AppVersion::find('android')->update(['latest' => '1.1.0', 'min_supported' => '1.1.0']);
        $this->getJson('/api/v1/venues', $this->android('1.0.0'))->assertStatus(426);

        AppVersion::find('android')->update(['min_supported' => '1.0.0']);
        $this->getJson('/api/v1/venues', $this->android('1.0.0'))->assertOk();
    }

    public function test_a_phone_reports_its_version_when_it_registers(): void
    {
        Sanctum::actingAs($user = User::factory()->create(['status' => UserStatus::Active]));

        $this->postJson('/api/v1/me/device-tokens', ['token' => 'tok-1', 'platform' => 'android'], $this->android('1.0.0'))->assertCreated();

        $this->assertSame('1.0.0', DeviceToken::where('user_id', $user->id)->value('app_version'));
    }

    public function test_the_store_version_is_required_only_when_it_is_safe(): void
    {
        $releases = app(StoreReleases::class);
        $row = fn () => AppVersion::find('android');
        $phone = fn (string $version) => DeviceToken::create(['user_id' => User::factory()->create()->id, 'token' => 'tok-'.$version, 'platform' => 'android', 'app_version' => $version]);

        // A new release is noted, and required of nobody yet.
        $releases->follow('android', '1.2.0');
        $this->assertSame(['1.2.0', '1.0.0'], [$row()->latest, $row()->min_supported]);

        // Switch off: a day later and with a phone on it, it is still only noted.
        $phone('1.2.0');
        $this->travel(25)->hours();
        $releases->follow('android', '1.2.0');
        $this->assertSame('1.0.0', $row()->min_supported);

        // Switch on: required now that it is a day old and a phone reports it.
        Setting::put('force_update', true);
        $releases->follow('android', '1.2.0');
        $this->assertSame('1.2.0', $row()->min_supported);
        $this->getJson('/api/v1/venues', $this->android('1.0.0'))->assertStatus(426);

        // The next release waits its own 24 hours...
        $releases->follow('android', '1.3.0');
        $releases->follow('android', '1.3.0');
        $this->assertSame(['1.3.0', '1.2.0'], [$row()->latest, $row()->min_supported]);

        // ...and a phone that really runs it: a store number nobody runs locks nobody out.
        $this->travel(25)->hours();
        $releases->follow('android', '1.3.0');
        $this->assertSame('1.2.0', $row()->min_supported);
        $phone('1.3.0');
        $releases->follow('android', '1.3.0');
        $this->assertSame('1.3.0', $row()->min_supported);

        // An older answer from the store never lowers anything.
        $releases->follow('android', '1.1.0');
        $this->assertSame(['1.3.0', '1.3.0'], [$row()->latest, $row()->min_supported]);
    }

    public function test_the_admin_edits_the_versions_but_not_above_the_latest(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->create(['type' => UserType::Admin]);
        $admin->assignRole('super_admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ManageAppVersions::class)->assertSuccessful()
            ->callTableAction('edit', AppVersion::find('ios'), ['latest' => '1.1.0', 'min_supported' => '1.2.0'])
            ->assertHasTableActionErrors(['min_supported']);
        $this->assertSame('1.0.0', AppVersion::minimum('ios'));

        Livewire::test(ManageAppVersions::class)
            ->callTableAction('edit', AppVersion::find('ios'), ['latest' => '1.1.0', 'min_supported' => '1.1.0'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('1.1.0', AppVersion::minimum('ios'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'app_version.updated']);
    }
}
