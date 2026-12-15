<?php

namespace Tests\Feature\Provider;

use App\Filament\Provider\Pages\EditProviderProfile;
use App\Filament\Provider\Resources\Venues\Pages\CreateVenue;
use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Provider\Widgets\OnboardingWidget;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * An account the Farah team added has no register number and no city (sign-up asks for both). Its owner is
 * taken to "add the store", whose first step asks for what is missing, and can also fill it on the business
 * details page. A register number that is already there stays locked.
 *
 * Run: php artisan test tests/Feature/Provider/AdminMadeAccountTest.php
 */
class AdminMadeAccountTest extends ProviderPanelTestCase
{
    private function hours(array $overrides = []): array
    {
        $rows = [];
        foreach (range(0, 6) as $day) {
            $rows[$day] = ($overrides[$day] ?? []) + ['opens_at' => '10:00', 'closes_at' => '00:00', 'is_closed' => false];
        }

        return $rows;
    }

    public function test_the_first_step_leads_to_add_store_which_asks_for_the_register_number(): void
    {
        $this->venue->forceDelete();
        $this->provider->update(['cr_number' => null, 'city_id' => null]);
        $this->asOwner();

        $step = collect(OnboardingWidget::accountSteps($this->provider->fresh()))->firstWhere('key', 'venue');
        $this->assertSame(VenueResource::getUrl('create'), $step['url']);

        Storage::fake('public');
        $form = [
            'name_ar' => 'صالة', 'summary_ar' => 'بلياردو', 'city_id' => $this->city->id, 'phone' => '0512223344', 'audience' => 'all',
            'lat' => 24.7136, 'lng' => 46.6753, 'advance_booking_days' => 7, 'hours' => $this->hours(),
            'logo' => [UploadedFile::fake()->image('logo.png', 64, 64)],
        ];

        Livewire::test(CreateVenue::class)->fillForm($form)->call('create')->assertHasFormErrors(['cr_number' => 'required']);
        Livewire::test(CreateVenue::class)->fillForm($form + ['cr_number' => '1010998877'])->call('create')->assertHasNoFormErrors();

        // The business now has what sign-up would have asked for.
        $this->assertSame(['1010998877', $this->city->id], [$this->provider->fresh()->cr_number, $this->provider->fresh()->city_id]);
        $this->assertSame([], OnboardingWidget::missingProfileFields($this->provider->fresh()));
    }

    public function test_a_store_closed_all_week_does_not_pass_the_hours_step(): void
    {
        $this->venue->forceDelete();
        $this->asOwner();
        $closed = $this->hours(array_fill(0, 7, ['is_closed' => true]));

        // "Next" pressed on the hours step (the fifth): refused while every day is closed, taken with open days.
        Livewire::test(CreateVenue::class)->fillForm(['hours' => $closed])->goToWizardStep(6)->assertWizardCurrentStep(5);
        Livewire::test(CreateVenue::class)->fillForm(['hours' => $this->hours()])->goToWizardStep(6)->assertWizardCurrentStep(6);
    }

    public function test_the_register_number_is_filled_once_on_the_details_page_then_locked(): void
    {
        $this->provider->update(['cr_number' => null, 'city_id' => null]);
        $this->asOwner();

        Livewire::test(EditProviderProfile::class)->call('save')->assertHasFormErrors(['cr_number' => 'required', 'city_id' => 'required']);
        Livewire::test(EditProviderProfile::class)->fillForm(['cr_number' => '1010998877', 'city_id' => $this->city->id])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('1010998877', $this->provider->fresh()->cr_number);

        // Already there: the field is locked, and a forged value is not taken.
        Livewire::test(EditProviderProfile::class)->assertFormFieldIsDisabled('cr_number')
            ->set('data.cr_number', '1010000001')->call('save');
        $this->assertSame('1010998877', $this->provider->fresh()->cr_number);
    }

    public function test_the_first_step_is_not_complete_without_the_bank_account_and_the_iban_certificate(): void
    {
        $this->venue->forceDelete();
        $this->provider->update(['bank_name' => null, 'account_holder' => null, 'iban' => null]);
        $this->provider->documents()->delete();
        $this->asOwner();
        Storage::fake('public');
        Storage::fake('local');

        $this->assertContains(__('enums.document_type.iban_letter'), OnboardingWidget::missingProfileFields($this->provider->fresh()));

        $form = [
            'name_ar' => 'صالة', 'summary_ar' => 'بلياردو', 'city_id' => $this->city->id, 'phone' => '0512223344', 'audience' => 'all',
            'lat' => 24.7136, 'lng' => 46.6753, 'advance_booking_days' => 7, 'hours' => $this->hours(),
            'logo' => [UploadedFile::fake()->image('logo.png', 64, 64)],
        ];

        Livewire::test(CreateVenue::class)->fillForm($form)->call('create')
            ->assertHasFormErrors(['bank_name' => 'required', 'account_holder' => 'required', 'iban' => 'required', 'iban_certificate' => 'required']);
        $this->assertSame(0, $this->provider->venues()->count());

        $bank = \App\Models\Bank::query()->value('name_ar') ?? \App\Models\Bank::create(['name_ar' => 'مصرف الراجحي', 'name_en' => 'Al Rajhi', 'is_active' => true])->name_ar;
        Livewire::test(CreateVenue::class)->fillForm($form + [
            'bank_name' => $bank, 'account_holder' => 'مؤسسة ليالي', 'iban' => 'SA0380000000608010167519',
            'iban_certificate' => [UploadedFile::fake()->create('iban.pdf', 120, 'application/pdf')],
        ])->call('create')->assertHasNoFormErrors();

        $provider = $this->provider->fresh();
        $this->assertSame(['SA0380000000608010167519', 'مؤسسة ليالي'], [$provider->iban, $provider->account_holder]);
        $certificate = $provider->documents()->where('type', 'iban_letter')->firstOrFail();
        Storage::disk('local')->assertExists($certificate->file_path);
        Storage::disk('public')->assertMissing($certificate->file_path); // a private paper
        $this->assertSame([], OnboardingWidget::missingProfileFields($provider));
    }
}
