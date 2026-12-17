<?php

namespace Tests\Feature\Provider;

use App\Enums\DocumentStatus;
use App\Exceptions\BusinessException;
use App\Filament\Provider\Pages\EditProviderProfile;
use App\Filament\Provider\Resources\Documents\DocumentResource;
use App\Models\Bank;
use App\Models\Settlement;
use App\Models\User;
use App\Services\ProviderService;
use App\Services\SettlementService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/** A stolen store account must not be able to send the payouts to another bank account. */
class IbanChangeTest extends ProviderPanelTestCase
{
    private const OLD = 'SA0380000000608010167519';

    private const NEW = 'SA4420000001234567891234';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $bank = Bank::query()->value('name_ar') ?? Bank::create(['name_ar' => 'مصرف الراجحي', 'name_en' => 'Al Rajhi', 'is_active' => true])->name_ar;
        $this->provider->update(['bank_name' => $bank]);
        // As every live store is: approved, with an approved certificate that does not say which IBAN it is for.
        $this->provider->documents()->where('type', 'iban_letter')->update(['status' => 'approved', 'number' => null]);
        $this->asOwner();
    }

    private function settlement(string $iban): Settlement
    {
        return Settlement::create(['number' => 'STL-'.uniqid(), 'provider_id' => $this->provider->id, 'period_from' => today(), 'period_to' => today(),
            'gross_amount' => 100, 'commission_amount' => 10, 'refunds_amount' => 0, 'adjustments_amount' => 0, 'net_amount' => 90,
            'status' => 'pending_approval', 'bank_snapshot' => ['iban' => $iban]]);
    }

    private function refusal(Settlement $settlement): ?string
    {
        try {
            app(SettlementService::class)->approve($settlement, $this->admin());

            return null;
        } catch (BusinessException $e) {
            return $e->getMessage();
        }
    }

    private function admin(): User
    {
        return User::where('type', 'admin')->first() ?? User::create(['name' => 'Finance', 'email' => 'f@farah.test', 'type' => 'admin', 'status' => 'active']);
    }

    public function test_the_dashboard_takes_another_iban_only_with_a_new_certificate(): void
    {
        $page = Livewire::test(EditProviderProfile::class)->assertFormFieldHidden('iban_certificate');

        // Everything else is saved without one, and the same IBAN typed with spaces is not a change.
        $page->fillForm(['account_holder' => 'Layali Co', 'iban' => 'sa03 8000 0000 6080 1016 7519'])->assertFormFieldHidden('iban_certificate')
            ->call('save')->assertHasNoFormErrors();

        $page->fillForm(['iban' => self::NEW])->assertFormFieldVisible('iban_certificate')->assertSee(__('provider.profile.iban_changed'))
            ->call('save')->assertHasFormErrors(['iban_certificate']);
        $this->assertSame(self::OLD, $this->provider->fresh()->iban);
        $this->assertNull($this->refusal($this->settlement(self::OLD)));

        $page->fillForm(['iban' => self::NEW, 'iban_certificate' => [UploadedFile::fake()->create('new.pdf', 50, 'application/pdf')]])
            ->call('save')->assertHasNoFormErrors();
        $page->call('save')->assertHasNoFormErrors(); // saving again changes nothing

        $this->assertSame(self::NEW, $this->provider->fresh()->iban);
        $letters = $this->provider->documents()->where('type', 'iban_letter')->orderBy('id')->get();
        $this->assertSame([[self::OLD, 'approved'], [self::NEW, 'pending']], $letters->map(fn ($d) => [$d->number, $d->status->value])->all());
    }

    public function test_money_waits_until_the_new_certificate_is_approved(): void
    {
        $before = $this->settlement(self::OLD);
        Livewire::test(EditProviderProfile::class)
            ->fillForm(['iban' => self::NEW, 'iban_certificate' => [UploadedFile::fake()->create('new.pdf', 50, 'application/pdf')]])
            ->call('save')->assertHasNoFormErrors();
        $new = $this->provider->documents()->where('number', self::NEW)->firstOrFail();
        $after = $this->settlement(self::NEW);

        $this->assertSame(__('admin.settlements.iban_unconfirmed'), $this->refusal($after));
        app(ProviderService::class)->rejectDocument($new, $this->admin(), 'not a bank letter');
        $this->assertSame(__('admin.settlements.iban_unconfirmed'), $this->refusal($after));

        // Taking the new paper away does not bring the old one back to speak for the new account.
        DocumentResource::remove($new->fresh());
        $this->assertSame(__('admin.settlements.iban_unconfirmed'), $this->refusal($after));
        Livewire::test(EditProviderProfile::class)->assertFormFieldVisible('iban_certificate')->call('save')->assertHasFormErrors(['iban_certificate'])
            ->fillForm(['iban_certificate' => [UploadedFile::fake()->create('right.pdf', 50, 'application/pdf')]])->call('save')->assertHasNoFormErrors();

        app(ProviderService::class)->approveDocument($this->provider->documents()->where('number', self::NEW)->firstOrFail(), $this->admin());
        $this->assertNull($this->refusal($after));
        $this->assertSame(__('admin.settlements.iban_changed'), $this->refusal($before)); // made for the old account
    }

    public function test_the_api_follows_the_same_rule(): void
    {
        Sanctum::actingAs($this->provider->owner);

        $this->putJson('/api/v1/provider/profile', ['iban' => self::OLD, 'account_holder' => 'Layali Co'])->assertOk();
        $this->putJson('/api/v1/provider/profile', ['iban' => self::NEW])->assertStatus(422)->assertJsonValidationErrors('iban_certificate');
        $this->putJson('/api/v1/provider/profile', ['iban' => null])->assertOk(); // cannot be emptied to be set freely later
        $this->assertSame(self::OLD, $this->provider->fresh()->iban);

        $this->post('/api/v1/provider/profile', ['iban' => self::NEW, 'iban_certificate' => UploadedFile::fake()->create('new.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(self::NEW, $this->provider->fresh()->iban);
        $this->assertSame(DocumentStatus::Pending, $this->provider->documents()->where('number', self::NEW)->firstOrFail()->status);
        $this->assertTrue(ProviderService::ibanUnconfirmed($this->provider->fresh()));
    }
}
