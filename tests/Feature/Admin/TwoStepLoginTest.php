<?php

namespace Tests\Feature\Admin;

use App\Auth\AccountCode;
use App\Filament\Pages\Auth\EditProfile;
use App\Models\User;
use App\Notifications\AccountCodeMail;
use App\Services\Integrations\Contracts\SmsSender;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/** Dashboard codes: by e-mail, SMS or both, for signing in and for changing the account. */
class TwoStepLoginTest extends AdminTestCase
{
    /** @var array<int, array{0: string, 1: string}> phone, message */
    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(SmsSender::class, new class($this->texts) implements SmsSender
        {
            public function __construct(private array &$sent) {}

            public function send(string $phone, string $message): bool
            {
                $this->sent[] = [$phone, $message];

                return true;
            }
        });
    }

    private function lastCode(): string
    {
        preg_match('/\b(\d{6})\b/', end($this->texts)[1], $m);

        return $m[1];
    }

    public function test_both_dashboards_use_the_one_code_of_the_account(): void
    {
        foreach (['admin', 'provider'] as $panel) {
            $ids = array_map(fn ($provider) => $provider->getId(), Filament::getPanel($panel)->getMultiFactorAuthenticationProviders());
            $this->assertSame(['account_code'], array_values($ids), $panel);
        }
    }

    public function test_a_code_goes_where_the_person_chose_and_works_once(): void
    {
        Notification::fake();
        $admin = $this->superAdmin();
        $this->actingAs($admin);
        $codes = AccountCode::make();

        // SMS chosen without a number: the e-mail is used, so nobody is locked out.
        $admin->forceFill(['phone' => null, 'otp_channel' => 'sms'])->save();
        $this->assertSame([$admin->email], $codes->contacts($admin));

        $admin->forceFill(['phone' => '+966501112233'])->save();
        $this->assertSame(['+966501112233'], $codes->contacts($admin));
        $this->assertTrue($codes->sendCode($admin));
        $this->assertSame('+966501112233', $this->texts[0][0]);
        $code = $this->lastCode();

        $this->assertFalse($codes->verifyCode($code === '000000' ? '111111' : '000000', $admin));
        // A code issued for one account, or for a new contact, never opens another.
        $this->assertFalse($codes->verifyCode($code, $this->otherAdmin()));
        $this->assertFalse($codes->check($code, $admin, '+966559998877'));
        $this->assertTrue($codes->verifyCode($code, $admin));
        $this->assertFalse($codes->verifyCode($code, $admin), 'a code works once');

        // Expired codes are refused, and five wrong tries stop the right one too.
        $codes->sendCode($admin);
        $this->travel(6)->minutes();
        $this->assertFalse($codes->verifyCode($this->lastCode(), $admin));
        $codes->sendCode($admin);
        $code = $this->lastCode();
        foreach (range(1, 5) as $ignored) {
            $codes->check($code === '000000' ? '111111' : '000000', $admin);
        }
        $this->assertFalse($codes->check($code, $admin));

        // Both: one code, two places. Two sends a minute at most.
        $this->travel(2)->minutes();
        $admin->forceFill(['otp_channel' => 'both'])->save();
        $this->assertTrue($codes->sendCode($admin));
        Notification::assertSentOnDemand(AccountCodeMail::class, fn ($mail) => $mail->code === $this->lastCode());
        $this->assertTrue($codes->sendCode($admin));
        $this->assertFalse($codes->sendCode($admin));
    }

    public function test_a_new_number_needs_the_chosen_code_and_a_code_of_its_own(): void
    {
        Notification::fake();
        $admin = $this->superAdmin();
        $admin->forceFill(['phone' => '+966501112233', 'otp_channel' => 'sms', 'has_sms_authentication' => true])->save();
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $page = Livewire::test(EditProfile::class)->fillForm(['phone' => '0559998877'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('+966501112233', $admin->fresh()->phone, 'nothing is saved before the codes');
        $this->assertSame(['+966501112233', '+966559998877'], array_column($this->texts, 0));
        [$own, $new] = array_map(fn ($text) => preg_replace('/\D/', '', $text[1]), $this->texts);

        $page->setActionData(['code' => $own, 'phone_code' => $own === '000000' ? '111111' : '000000'])->callMountedAction()->assertHasActionErrors(['phone_code']);
        $this->assertSame('+966501112233', $admin->fresh()->phone);

        $page->setActionData(['code' => $own, 'phone_code' => $new])->callMountedAction()->assertHasNoActionErrors();
        $admin->refresh();
        $this->assertSame('+966559998877', $admin->phone);
        $this->assertNotNull($admin->phone_verified_at);
        $this->assertTrue($admin->has_sms_authentication);

        // A number that belongs to someone else is refused.
        $this->otherAdmin()->forceFill(['phone' => '+966500000009'])->save();
        Livewire::test(EditProfile::class)->fillForm(['phone' => '0500000009'])->call('save')->assertHasFormErrors(['phone']);
    }

    public function test_a_new_password_needs_the_current_one_and_a_code(): void
    {
        $admin = $this->superAdmin();
        $admin->forceFill(['phone' => '+966501112233', 'otp_channel' => 'sms', 'password' => 'Old-Passw0rd!x'])->save();
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $new = ['password' => 'N3w-Passw0rd!x', 'passwordConfirmation' => 'N3w-Passw0rd!x'];

        Livewire::test(EditProfile::class)->fillForm([...$new, 'currentPassword' => 'wrong'])->call('save')->assertHasFormErrors(['currentPassword']);
        $this->assertSame([], $this->texts);

        $page = Livewire::test(EditProfile::class)->fillForm([...$new, 'currentPassword' => 'Old-Passw0rd!x'])->call('save')->assertHasNoFormErrors();
        $this->assertTrue(Hash::check('Old-Passw0rd!x', $admin->fresh()->password));

        $page->setActionData(['code' => $this->lastCode()])->callMountedAction()->assertHasNoActionErrors();
        $this->assertTrue(Hash::check('N3w-Passw0rd!x', $admin->fresh()->password));
    }

    private function otherAdmin(): User
    {
        return User::firstOrCreate(['email' => 'second@farah.test'], ['name' => 'Second', 'password' => 'password-1', 'type' => 'admin', 'status' => 'active']);
    }
}
