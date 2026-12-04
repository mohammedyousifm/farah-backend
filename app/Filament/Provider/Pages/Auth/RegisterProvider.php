<?php

namespace App\Filament\Provider\Pages\Auth;

use App\Enums\ProviderType;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessException;
use App\Filament\Concerns\KeepsDraft;
use App\Filament\Support\Fmt;
use App\Filament\Support\SaudiInput;
use App\Models\City;
use App\Models\Plan;
use App\Models\Sector;
use App\Models\User;
use App\Rules\ArabicText;
use App\Rules\CommercialRegister;
use App\Rules\GoogleMapsLink;
use App\Rules\VatNumber;
use App\Services\OtpService;
use App\Services\ProviderService;
use App\Services\SubscriptionService;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Events\Registered;
use Filament\Auth\Http\Responses\Contracts\RegistrationResponse;
use Filament\Auth\Pages\Register;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use SensitiveParameter;

/**
 * Sign-up for NEW providers: the user account and the provider (ProviderService::register → status pending),
 * then signs the user in. Plans are not part of sign-up: the dashboard offers the upgrade (UpgradePlanWidget).
 * The e-mail and the mobile are confirmed with a code on the first step itself, so nothing is asked afterwards.
 */
class RegisterProvider extends Register
{
    use KeepsDraft;

    protected Width|string|null $maxWidth = Width::FourExtraLarge;

    /** The paid plan of the website's "Start with this plan" link (?plan=), asked for once the account exists. */
    #[Locked]
    public ?int $chosenPlan = null;

    /** The e-mail / mobile whose code was entered correctly on this page (normalised). */
    #[Locked]
    public ?string $verifiedEmail = null;

    #[Locked]
    public ?string $verifiedPhone = null;

    /** The e-mail / mobile a code was last sent to: its code field is open. */
    #[Locked]
    public ?string $emailCodeFor = null;

    #[Locked]
    public ?string $phoneCodeFor = null;

    private const PROVIDER_FIELDS = [
        'name_ar', 'name_en', 'cr_number', 'legal_name', 'vat_number',
        'city_id', 'maps_url', 'website', 'sector_ids',
    ];

    public function getTitle(): string|Htmlable
    {
        return __('provider.register.title');
    }

    public function getHeading(): string|Htmlable|null
    {
        return __('provider.register.heading');
    }

    public function form(Schema $schema): Schema
    {
        $plan = $this->chosenPlan ? Plan::active()->find($this->chosenPlan) : null;

        // Two steps, each checked before the next one opens: the person, then the business and what happens after
        // sending. No plan is asked for here: everyone starts on the free plan and upgrades from the dashboard
        // ("My plan"). Bank details are not asked here either (they are needed for the first payout and are
        // filled in "Business profile"); documents and the store follow inside the dashboard.
        return $schema->components([
            Wizard::make([
                Step::make('account')->label(__('provider.register.account'))->icon('heroicon-o-user')
                    ->schema([$this->accountSection()])
                    // "Next" opens the business step only once both codes were entered.
                    ->afterValidation(fn () => $this->ensureContactsConfirmed()),
                Step::make('business')->label(__('provider.register.business'))->icon('heroicon-o-building-storefront')
                    ->schema([
                        $this->businessSection(),
                        Section::make(__('provider.register.next_title'))->icon('heroicon-o-list-bullet')->schema([
                            Text::make(__('provider.register.next_1')),
                            Text::make(__('provider.register.next_2')),
                            Text::make(__('provider.register.next_3')),
                            Text::make(__('provider.register.next_4')),
                            // Came from "Start with this plan" on the website: said here, asked for after sign-up.
                            ...($plan && ! $plan->is_free
                                ? [Text::make(__('provider.register.plan_from_site', ['plan' => $plan->tr('name')]))]
                                : []),
                        ]),
                        // The account is created only by someone who accepted the terms and the privacy policy.
                        Checkbox::make('terms')->accepted()->dehydrated(false)
                            ->label(new HtmlString(__('store.register.terms', [
                                'terms' => e(route('site.page', 'terms')), 'privacy' => e(route('site.page', 'privacy')),
                            ])))
                            ->validationMessages(['accepted' => __('store.register.terms_required')]),
                    ]),
            ])->submitAction(new HtmlString(Blade::render('<x-filament::button type="submit" wire:target="register">{{ $label }}</x-filament::button>', ['label' => __('provider.register.submit')])))
                ->nextAction(fn (Action $action) => $action->label(__('provider.register.continue')))
                ->previousAction(fn (Action $action) => $action->label(__('provider.register.back')))
                ->extraAttributes(['class' => 'farah-signup-wizard']),
            View::make('filament.provider.register-wizard-style'),
            View::make('filament.keep-draft'),
        ]);
    }

    /** The wizard has its own "create account" button on the last step. */
    protected function getFormActions(): array
    {
        return [];
    }

    private function accountSection(): Section
    {
        return Section::make(__('provider.register.account'))->columns(2)->schema([
            // A real name: at least three characters with letters in it (not "1" or "***").
            $this->checkOnBlur($this->getNameFormComponent()->label(__('provider.fields.full_name'))
                ->minLength(3)->rule('regex:/\p{L}{2,}/u')
                ->validationMessages(['regex' => __('store.validation.person_name'), 'min' => __('store.validation.person_name')])),
            $this->confirmable('email', $this->checkOnBlur($this->getEmailFormComponent())),
            $this->codeField('email'),
            $this->confirmable('phone', $this->checkOnBlur(SaudiInput::mobile()->label(__('provider.fields.mobile'))->required()
                ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                    if ($value && User::withTrashed()->where('phone', OtpService::normalize($value))->exists()) {
                        $fail(__('provider.register.phone_taken'));
                    }
                }))),
            $this->codeField('phone'),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
        ]);
    }

    private function businessSection(): Section
    {
        return Section::make(__('provider.register.business'))->columns(2)->schema([
            TextInput::make('name_ar')->label(__('provider.fields.business_name_ar'))->required()->maxLength(150)->rule(new ArabicText),
            TextInput::make('name_en')->label(__('provider.fields.business_name_en'))->maxLength(150)
                ->rule('not_regex:/\p{Arabic}/u')->validationMessages(['not_regex' => __('store.validation.latin_name')]),
            // Arabic digits are accepted (turned into 0-9); a number another business registered with is refused.
            $this->checkOnBlur(SaudiInput::digits('cr_number', 10)->label(__('provider.fields.cr_number'))->required()
                ->rule(new CommercialRegister)),
            TextInput::make('legal_name')->label(__('provider.fields.legal_name'))->maxLength(200),
            $this->checkOnBlur(SaudiInput::digits('vat_number', 15)->label(__('provider.fields.vat_number'))
                ->rule(new VatNumber)),
            Select::make('city_id')->label(__('provider.fields.city'))->required()->searchable()
                ->options(fn () => City::where('is_active', true)->orderBy('sort_order')->pluck(Fmt::col('name'), 'id')),
            $this->checkOnBlur(TextInput::make('maps_url')->label(__('provider.fields.maps_url'))->url()->rule('url:http,https')->required()->maxLength(500)
                ->rule(new GoogleMapsLink)->placeholder('https://maps.app.goo.gl/...')
                ->extraInputAttributes(['dir' => 'ltr'])),
            $this->checkOnBlur(TextInput::make('website')->label(__('provider.register.website_optional'))->url()->rule('url:http,https')->maxLength(200)
                ->validationMessages(['url' => __('store.validation.website')])
                ->placeholder('https://')->extraInputAttributes(['dir' => 'ltr'])),
            // A searchable multi-select: type to filter, pick as many types as the store offers.
            Select::make('sector_ids')->label(__('provider.fields.sectors'))->required()->columnSpanFull()
                ->multiple()->searchable()->preload()
                ->options(fn () => Sector::where('is_active', true)->orderBy('sort_order')->pluck(Fmt::col('name'), 'id'))
                ->placeholder(__('provider.register.sectors_placeholder'))
                ->helperText(__('provider.register.sectors_hint')),
        ]);
    }

    /** Under the e-mail / mobile field: a small "confirm" button, and "confirmed" once its code was entered. */
    private function confirmable(string $kind, Field $field): Field
    {
        return $field->belowContent([
            Action::make("send_{$kind}_code")->label(__("provider.register.verify_{$kind}"))
                ->link()->size('sm')->icon('heroicon-m-paper-airplane')
                ->visible(fn () => ! $this->isConfirmed($kind) && ! $this->codeOpen($kind))
                ->action(fn () => $this->sendCode($kind)),
            Text::make(__('provider.register.verified'))->color('success')
                ->visible(fn () => $this->isConfirmed($kind)),
        ]);
    }

    /** The code field, open only after a code was sent to what is typed in the field above it. */
    private function codeField(string $kind): TextInput
    {
        return TextInput::make("{$kind}_code")->label(__("provider.register.{$kind}_code"))
            ->visible(fn () => $this->codeOpen($kind))
            ->dehydrated(false)->maxLength(8)
            ->extraInputAttributes(['dir' => 'ltr', 'inputmode' => 'numeric', 'autocomplete' => 'one-time-code'])
            ->belowContent([
                Action::make("confirm_{$kind}_code")->label(__('provider.register.confirm_code'))
                    ->button()->size('sm')
                    ->action(fn () => $this->confirmCode($kind)),
                Action::make("resend_{$kind}_code")->label(__('provider.register.resend_code'))
                    ->link()->size('sm')
                    ->action(fn () => $this->sendCode($kind)),
            ]);
    }

    /** What is typed in the e-mail / mobile field right now, in the form the codes are kept under. */
    private function contact(string $kind): string
    {
        $value = trim((string) ($this->data[$kind] ?? ''));

        return $value === '' ? '' : OtpService::normalize($value);
    }

    private function isConfirmed(string $kind): bool
    {
        $confirmed = $kind === 'email' ? $this->verifiedEmail : $this->verifiedPhone;

        // Changing the address or the number afterwards means confirming again.
        return $confirmed !== null && $confirmed === $this->contact($kind);
    }

    private function codeOpen(string $kind): bool
    {
        $sentTo = $kind === 'email' ? $this->emailCodeFor : $this->phoneCodeFor;

        return ! $this->isConfirmed($kind) && $sentTo !== null && $sentTo === $this->contact($kind);
    }

    /** Sends the code to the e-mail / mobile typed in the form (after the field itself passes its checks). */
    public function sendCode(string $kind): void
    {
        abort_unless(in_array($kind, ['email', 'phone'], true), 404);
        $this->validateOnly("data.{$kind}");

        try {
            $this->rateLimit(10);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return;
        }

        $to = $this->contact($kind);
        try {
            app(OtpService::class)->send($to, 'provider_signup', request()->ip());
            Notification::make()->success()->title(__('provider.register.code_sent', ['to' => $this->data[$kind]]))->send();
        } catch (BusinessException $e) {
            // "Wait a minute before asking again": the code already sent is still good, so its field stays open.
            Notification::make()->warning()->title($e->getMessage())->send();
        }

        $kind === 'email' ? $this->emailCodeFor = $to : $this->phoneCodeFor = $to;
    }

    public function confirmCode(string $kind): void
    {
        abort_unless(in_array($kind, ['email', 'phone'], true), 404);
        $to = $this->contact($kind);
        $code = OtpService::latinDigits(trim((string) ($this->data["{$kind}_code"] ?? '')));

        if ($to === '' || $code === '') {
            throw ValidationException::withMessages(["data.{$kind}_code" => __('provider.register.code_required')]);
        }

        try {
            app(OtpService::class)->verify($to, $code);
        } catch (BusinessException $e) {
            throw ValidationException::withMessages(["data.{$kind}_code" => $e->getMessage()]);
        }

        $kind === 'email' ? $this->verifiedEmail = $to : $this->verifiedPhone = $to;
        $this->data["{$kind}_code"] = null;
        $this->resetErrorBag(["data.{$kind}", "data.{$kind}_code"]);
    }

    /** Both codes entered, for the address and the number that are in the form now. */
    private function ensureContactsConfirmed(): void
    {
        $missing = [];
        foreach (['email', 'phone'] as $kind) {
            if (! $this->isConfirmed($kind)) {
                $missing["data.{$kind}"] = __("provider.register.verify_{$kind}_first");
            }
        }

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }
    }

    public function mount(): void
    {
        // Before the form is built, which mentions the plan picked on the website.
        $plan = (int) request()->query('plan');
        if ($plan && Plan::active()->whereKey($plan)->exists()) {
            $this->chosenPlan = $plan;
        }

        parent::mount();
        $this->restoreDraft();

        // A draft kept by an older build may still carry a plan: the form no longer has that field.
        unset($this->data['plan_id']);
    }

    protected function draftExcept(): array
    {
        return ['password', 'passwordConfirmation', 'email_code', 'phone_code'];
    }

    /** Errors show as soon as the person leaves a field, not only after pressing "create account". */
    private function checkOnBlur(Field $field): Field
    {
        return $field->live(onBlur: true)
            ->afterStateUpdated(fn (Field $component) => $this->validateOnly($component->getStatePath()));
    }

    protected function getPasswordFormComponent(): Component
    {
        // The match with the confirmation is checked on the confirmation field, so leaving this one first
        // does not already say "does not match".
        return $this->checkOnBlur(TextInput::make('password')
            ->label(__('filament-panels::auth/pages/register.form.password.label'))
            ->password()->revealable(filament()->arePasswordsRevealable())->required()
            ->rule(Password::default())->showAllValidationMessages()
            ->validationAttribute(__('filament-panels::auth/pages/register.form.password.validation_attribute'))
            // The rules are shown only while the empty field has the cursor: not before it is clicked, and gone
            // at the first character (register-wizard-style). What is still missing shows as errors on leaving.
            ->helperText(new HtmlString('<span class="farah-password-hint">'.e(__('provider.register.password_hint')).'</span>'))
            ->extraFieldWrapperAttributes(['class' => 'farah-password-field'])
            ->extraInputAttributes(['dir' => 'ltr', 'autocomplete' => 'new-password', 'placeholder' => ' '])
            ->dehydrateStateUsing(fn (#[SensitiveParameter] $state) => Hash::make($state)));
    }

    protected function getPasswordConfirmationFormComponent(): Component
    {
        return $this->checkOnBlur(TextInput::make('passwordConfirmation')
            ->label(__('filament-panels::auth/pages/register.form.password_confirmation.label'))
            ->password()->revealable(filament()->arePasswordsRevealable())->required()
            ->same('password')
            ->extraInputAttributes(['dir' => 'ltr', 'autocomplete' => 'new-password'])
            ->dehydrated(false));
    }

    /**
     * Filament counts every press of the button, mistakes included, and stops at two a minute. Here the form is
     * checked first (a mistake costs no try) and a complete form gets five tries a minute.
     */
    public function register(): ?RegistrationResponse
    {
        $this->form->validate();
        $this->ensureContactsConfirmed();

        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $user = $this->wrapInDatabaseTransaction(function (): Model {
            $this->callHook('beforeValidate');
            $data = $this->form->getState();
            $this->callHook('afterValidate');

            $data = $this->mutateFormDataBeforeRegister($data);

            $this->callHook('beforeRegister');
            $user = $this->handleRegistration($data);
            $this->form->model($user)->saveRelationships();
            $this->callHook('afterRegister');

            return $user;
        });

        event(new Registered($user));

        $this->sendEmailVerificationNotification($user);

        Filament::auth()->login($user);

        session()->regenerate();

        // AUTH-ADMIN-001: the reply to the final step must not carry the new password back to the browser.
        $this->data['password'] = null;
        $this->data['passwordConfirmation'] = null;

        return app(RegistrationResponse::class);
    }

    protected function handleRegistration(#[SensitiveParameter] array $data): Model
    {
        $user = User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'phone' => $data['phone'] ?? null,
            'password' => $data['password'],
            'type' => UserType::Customer,
            'status' => UserStatus::Active,
            'locale' => app()->getLocale(),
        ]);
        // Both were confirmed with a code on the sign-up page (ensureContactsConfirmed), so no e-mail link follows.
        $user->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();

        $provider = Arr::only($data, self::PROVIDER_FIELDS);
        $provider['type'] = ProviderType::Establishment->value;
        $provider['email'] = $user->email;
        $provider['phone'] = $user->phone;
        $provider['sector_ids'] = array_map('intval', (array) ($provider['sector_ids'] ?? []));

        $created = app(ProviderService::class)->register($user, array_filter($provider, fn ($v) => $v !== null && $v !== ''));

        // A paid plan picked on the website goes to the platform as a request; the free plan needs nothing.
        $plan = $this->chosenPlan ? Plan::active()->find($this->chosenPlan) : null;
        if ($plan && ! $plan->is_free) {
            app(SubscriptionService::class)->request($created, $plan, $user);
        }

        $this->forgetDraft();

        return $user->fresh();
    }
}
