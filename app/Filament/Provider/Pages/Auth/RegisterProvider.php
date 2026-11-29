<?php

namespace App\Filament\Provider\Pages\Auth;

use App\Enums\ProviderType;
use App\Enums\UserStatus;
use App\Enums\UserType;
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
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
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
use SensitiveParameter;

/**
 * Sign-up for NEW providers: the plan first, then the user account and the provider
 * (ProviderService::register → status pending), then signs the user in.
 */
class RegisterProvider extends Register
{
    use KeepsDraft;

    protected Width|string|null $maxWidth = Width::FourExtraLarge;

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
        $plans = Plan::active()->with('items')->orderByDesc('is_free')->orderBy('sort_order')->orderBy('price')->get();

        // Three steps, each checked before the next one opens: the person, the business, then the plan and what
        // happens after sending. Bank details are not asked here (they are needed for the first payout and are
        // filled in "Business profile"); documents and the store follow inside the dashboard.
        return $schema->components([
            Wizard::make([
                Step::make('account')->label(__('provider.register.account'))->icon('heroicon-o-user')
                    ->schema([$this->accountSection()]),
                Step::make('business')->label(__('provider.register.business'))->icon('heroicon-o-building-storefront')
                    ->schema([$this->businessSection()]),
                Step::make('plan')->label(__('provider.register.plan_step'))->icon('heroicon-o-paper-airplane')
                    ->schema([
                        // The plan is chosen before the account exists (here, or from the website's ?plan= link). A paid
                        // plan becomes a request that is paid online once the provider is approved; until then: free.
                        Section::make(__('provider.register.plan'))->description(__('provider.register.plan_hint'))
                            ->visible($plans->isNotEmpty())
                            ->schema([
                                Radio::make('plan_id')->hiddenLabel()->required($plans->isNotEmpty())
                                    ->options($plans->mapWithKeys(fn (Plan $p) => [$p->id => $p->tr('name').' · '.($p->is_free
                                        ? __('provider.plans.free')
                                        : Fmt::sar($p->price).' / '.__('provider.plans.for_days', ['days' => $p->duration_days]))]))
                                    ->descriptions($plans->mapWithKeys(fn (Plan $p) => [$p->id => $p->items
                                        ->map(fn ($item) => $item->feature->getLabel().($item->value ? ' ('.__('provider.plans.up_to', ['count' => $item->value]).')' : ''))
                                        ->implode('، ')]))
                                    ->default(fn () => $plans->firstWhere('id', (int) request()->query('plan'))?->id ?? $plans->firstWhere('is_free', true)?->id)
                                    ->in($plans->pluck('id')->all()),
                            ]),
                        Section::make(__('provider.register.next_title'))->icon('heroicon-o-list-bullet')->schema([
                            Text::make(__('provider.register.next_1')),
                            Text::make(__('provider.register.next_2')),
                            Text::make(__('provider.register.next_3')),
                            Text::make(__('provider.register.next_4')),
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
            $this->checkOnBlur($this->getEmailFormComponent()),
            $this->checkOnBlur(SaudiInput::mobile()->label(__('provider.fields.mobile'))->required()
                ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                    if ($value && User::withTrashed()->where('phone', OtpService::normalize($value))->exists()) {
                        $fail(__('provider.register.phone_taken'));
                    }
                })),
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

    public function mount(): void
    {
        parent::mount();
        $this->restoreDraft();

        // "Start with this plan" on the website (?plan=) wins over a plan kept in an older draft.
        $plan = (int) request()->query('plan');
        if ($plan && Plan::active()->whereKey($plan)->exists()) {
            $this->data['plan_id'] = $plan;
        }
    }

    protected function draftExcept(): array
    {
        return ['password', 'passwordConfirmation'];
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
            ->helperText(__('provider.register.password_hint'))
            ->extraInputAttributes(['dir' => 'ltr', 'autocomplete' => 'new-password'])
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

        $provider = Arr::only($data, self::PROVIDER_FIELDS);
        $provider['type'] = ProviderType::Establishment->value;
        $provider['email'] = $user->email;
        $provider['phone'] = $user->phone;
        $provider['sector_ids'] = array_map('intval', (array) ($provider['sector_ids'] ?? []));

        $created = app(ProviderService::class)->register($user, array_filter($provider, fn ($v) => $v !== null && $v !== ''));

        // A paid plan picked at sign-up goes to the platform as a request; the free plan needs nothing.
        $plan = Plan::active()->find($data['plan_id'] ?? null);
        if ($plan && ! $plan->is_free) {
            app(SubscriptionService::class)->request($created, $plan, $user);
        }

        $this->forgetDraft();

        return $user->fresh();
    }
}
