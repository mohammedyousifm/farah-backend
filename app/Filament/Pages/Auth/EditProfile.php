<?php

namespace App\Filament\Pages\Auth;

use App\Auth\AccountCode;
use App\Filament\Support\SaudiInput;
use App\Models\User;
use App\Services\OtpService;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * "My account" in both dashboards, one tab at a time: details, password, two-step login.
 *
 * Only the name is saved straight away. A new e-mail, mobile number or password, and any change to the code
 * settings, waits until the person types the code sent to the place they chose (AccountCode). A new e-mail or
 * number also gets its own code, so it is known to work before the old one is let go.
 */
class EditProfile extends BaseEditProfile
{
    /** The checked change waiting for its code: encrypted in the server-side session, never in the page. */
    private const PENDING = 'account.pending_change';

    private const PENDING_MINUTES = 15;

    public function form(Schema $schema): Schema
    {
        $filled = fn (Get $get): bool => filled($get('password'));

        return $schema->inlineLabel(false)->components([
            Tabs::make()->columnSpanFull()->tabs([
                Tab::make(__('two_factor.details'))->icon('heroicon-o-user')->columns(['md' => 2, 'xl' => 3])->schema([
                    $this->getNameFormComponent(),
                    $this->getEmailFormComponent()->live(condition: false)->extraInputAttributes(['dir' => 'ltr'])
                        ->helperText(fn () => $this->getUser()->email_verified_at ? null : __('two_factor.email_unverified')),
                    $this->getPhoneFormComponent(),
                ]),
                Tab::make(__('two_factor.password'))->icon('heroicon-o-key')->columns(['md' => 2, 'xl' => 3])->schema([
                    $this->getCurrentPasswordFormComponent()->visible(true)->required($filled)->belowContent(null),
                    $this->getPasswordFormComponent(),
                    $this->getPasswordConfirmationFormComponent()->visible(true)->required($filled),
                ]),
                Tab::make(__('two_factor.title'))->icon('heroicon-o-shield-check')->schema([
                    Radio::make('otp_channel')->label(__('two_factor.channel'))->required()
                        ->options(fn (): array => collect(AccountCode::CHANNELS)->mapWithKeys(fn ($c) => [$c => __("two_factor.channels.{$c}")])->all())
                        ->descriptions(fn (): array => $this->channelDescriptions())
                        ->disableOptionWhen(fn (string $value, Get $get): bool => $value !== 'email' && blank($get('phone'))),
                    Toggle::make('login_code')->label(__('two_factor.login'))->helperText(__('two_factor.login_hint')),
                ]),
            ]),
        ]);
    }

    /** The code settings are a tab of the form, not a block under it. */
    #[Unexposed]
    public function getMultiFactorAuthenticationContentComponent(): ?Component
    {
        return null;
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var User $user */
        $user = $this->getUser();

        // Only what the form shows goes to the page.
        return [
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'otp_channel' => $user->otp_channel ?? 'email',
            'login_code' => AccountCode::make()->isEnabled($user),
        ];
    }

    protected function getPhoneFormComponent(): Component
    {
        return SaudiInput::mobile()
            ->label(__('two_factor.phone'))
            ->helperText(fn () => $this->getUser()->phone_verified_at || blank($this->getUser()->phone) ? null : __('two_factor.phone_unverified'))
            // SMS needs a number: without one the codes go to the e-mail.
            ->live(onBlur: true)
            ->afterStateUpdated(fn (?string $state, Set $set) => blank($state) ? $set('otp_channel', 'email') : null)
            // Compared in its stored form (+9665...), whatever way it was typed.
            ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                if (filled($value) && $this->taken('phone', OtpService::normalize((string) $value))) {
                    $fail(__('two_factor.phone_taken'));
                }
            });
    }

    /**
     * AUTH-ADMIN-001: the passwords are emptied after every save, also when it is refused, so the reply never
     * carries them back.
     */
    #[Exposed]
    public function save(): void
    {
        try {
            // Every save may test the current password: slowed down per page and per person.
            $this->rateLimit(5);
            $key = 'account-save:'.Filament::getUserScopedAuthIdentifier();
            if (RateLimiter::tooManyAttempts($key, 5)) {
                throw new TooManyRequestsException(static::class, 'save', request()->ip(), RateLimiter::availableIn($key));
            }
            RateLimiter::hit($key);

            $this->submit($this->changes($this->form->getState()));
        } catch (TooManyRequestsException $e) {
            $this->getRateLimitedNotification($e)?->send();
        } catch (ValidationException $e) {
            // The box the message belongs to may be in another tab: say it on top too.
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first() ?? __('validation.current_password'))->send();

            throw $e;
        } finally {
            $this->data['password'] = null;
            $this->data['passwordConfirmation'] = null;
            $this->data['currentPassword'] = null;
        }
    }

    /** Opened by save() when a change needs a code; on its own it does nothing. */
    #[Unexposed]
    public function confirmChangeAction(): Action
    {
        return Action::make('confirmChange')
            ->modalHeading(__('two_factor.confirm_title'))
            ->modalIcon('heroicon-o-shield-check')
            ->modalWidth(Width::Medium)
            ->closeModalByClickingAway(false)
            ->modalSubmitActionLabel(__('two_factor.confirm'))
            ->schema(fn (): array => $this->codeInputs())
            ->action(fn () => $this->confirmed());
    }

    /** What really differs from the saved account. The password arrives here already hashed. */
    private function changes(#[SensitiveParameter] array $data): array
    {
        /** @var User $user */
        $user = $this->getUser();
        $changes = [];
        foreach (['name', 'email', 'phone', 'otp_channel'] as $field) {
            if (array_key_exists($field, $data) && ($data[$field] ?: null) !== ($user->{$field} ?: null)) {
                $changes[$field] = $data[$field] ?: null;
            }
        }
        if (filled($data['password'] ?? null)) {
            $changes['password'] = $data['password'];
        }
        if ((bool) ($data['login_code'] ?? false) !== AccountCode::make()->isEnabled($user)) {
            $changes['login_code'] = (bool) ($data['login_code'] ?? false);
        }

        return $changes;
    }

    private function submit(#[SensitiveParameter] array $changes): void
    {
        session()->forget(self::PENDING);

        if (array_diff(array_keys($changes), ['name']) === []) {
            $this->apply($changes);

            return;
        }

        /** @var User $user */
        $user = $this->getUser();
        session()->put(self::PENDING, encrypt([
            'user' => $user->getKey(),
            'until' => now()->addMinutes(self::PENDING_MINUTES)->timestamp,
            'changes' => $changes,
        ]));

        $codes = AccountCode::make();
        $sent = $codes->sendCode($user);
        foreach ($this->newContacts($changes) as $contact) {
            $sent = $codes->sendToNew($user, $contact) && $sent;
        }
        if (! $sent) {
            $codes->sayTooMany();
        }

        $this->mountAction('confirmChange');
    }

    private function pending(): ?array
    {
        $pending = session()->has(self::PENDING) ? decrypt(session(self::PENDING)) : null;

        return $pending && $pending['user'] === $this->getUser()->getKey() && $pending['until'] >= now()->timestamp
            ? $pending['changes']
            : null;
    }

    /** E-mail and number that have to prove they receive codes, by the name of their box. */
    private function newContacts(array $changes): array
    {
        /** @var User $user */
        $user = $this->getUser();
        $startsSms = ($changes['otp_channel'] ?? 'email') !== 'email' && ! $user->phone_verified_at;

        return array_filter([
            'email_code' => $changes['email'] ?? null,
            'phone_code' => $changes['phone'] ?? ($startsSms && ! array_key_exists('phone', $changes) ? $user->phone : null),
        ]);
    }

    /** @return array<OneTimeCodeInput> */
    private function codeInputs(): array
    {
        /** @var User $user */
        $user = $this->getUser();
        $codes = AccountCode::make();

        return collect(['code' => null, ...$this->newContacts($this->pending() ?? [])])
            ->map(fn (?string $contact, string $name) => $codes->input($name, $user, $contact)
                ->rule(fn (): \Closure => function (string $attribute, #[SensitiveParameter] mixed $value, \Closure $fail) use ($codes, $user, $contact): void {
                    if (! $codes->check($value, $user, $contact)) {
                        $fail(__('two_factor.invalid'));
                    }
                }))
            ->values()->all();
    }

    /** Every code was right: use them up and save. */
    private function confirmed(): void
    {
        $changes = $this->pending();
        session()->forget(self::PENDING);

        if ($changes === null) {
            Notification::make()->danger()->title(__('two_factor.expired'))->send();

            return;
        }

        /** @var User $user */
        $user = $this->getUser();
        $proved = $this->newContacts($changes);
        foreach ([null, ...array_values($proved)] as $contact) {
            AccountCode::make()->forget($user, $contact);
        }

        // Someone else may have taken it while the code was on its way.
        foreach (['email', 'phone'] as $field) {
            if (filled($changes[$field] ?? null) && $this->taken($field, $changes[$field])) {
                Notification::make()->danger()->title(__("two_factor.{$field}_taken"))->send();

                return;
            }
        }

        $this->apply($changes, $proved);
    }

    private function apply(#[SensitiveParameter] array $changes, array $proved = []): void
    {
        /** @var User $user */
        $user = $this->getUser();
        $login = $changes['login_code'] ?? AccountCode::make()->isEnabled($user);
        unset($changes['login_code']);

        $user->forceFill($changes);
        if (isset($proved['email_code'])) {
            $user->email_verified_at = now();
        }
        if (isset($proved['phone_code'])) {
            $user->phone_verified_at = now();
        } elseif (blank($user->phone)) {
            $user->phone_verified_at = null;
            $user->otp_channel = 'email';
        }
        $channel = $user->otp_channel ?? 'email';
        $user->forceFill([
            'has_email_authentication' => $login && $channel !== 'sms',
            'has_sms_authentication' => $login && $channel !== 'email',
        ])->save();

        if (isset($changes['password'])) {
            // This browser stays signed in; every other one is signed out.
            session()->put('password_hash_'.Filament::getAuthGuard(), $user->getAuthPassword());
        }

        $this->fillForm();
        $this->getSavedNotification()?->send();
    }

    private function taken(string $field, string $value): bool
    {
        return User::withTrashed()->where($field, $value)->whereKeyNot($this->getUser()->getKey())->exists();
    }

    private function channelDescriptions(): array
    {
        /** @var User $user */
        $user = $this->getUser();

        return [
            'email' => filled($user->email) ? AccountCode::mask($user->email) : null,
            'sms' => filled($user->phone) ? AccountCode::mask($user->phone) : __('two_factor.no_phone'),
            'both' => __('two_factor.both_hint'),
        ];
    }
}
