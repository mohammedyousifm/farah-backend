<?php

namespace App\Filament\Pages\Auth;

use App\Filament\Support\SaudiInput;
use App\Models\User;
use App\Services\OtpService;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * "My account" in both dashboards: name, e-mail, mobile number and password, then (below the form)
 * two-step login by SMS, by e-mail, or both.
 */
class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema->inlineLabel(false)->components([
            Section::make(__('two_factor.details'))->icon('heroicon-o-user')->columns(['md' => 2, 'xl' => 3])->schema([
                $this->getNameFormComponent(),
                // Says whether the address was confirmed: an unconfirmed one is not a trusted way to receive codes.
                $this->getEmailFormComponent()->extraInputAttributes(['dir' => 'ltr'])
                    ->helperText(fn () => __($this->getUser()->email_verified_at ? 'two_factor.email_verified' : 'two_factor.email_unverified')),
                $this->getPhoneFormComponent(),
            ]),
            Section::make(__('two_factor.password'))->icon('heroicon-o-key')->columns(['md' => 2])->schema([
                $this->getPasswordFormComponent()->helperText(__('two_factor.password_hint')),
                $this->getPasswordConfirmationFormComponent(),
            ]),
            // Appears by itself, right above the save button, when a change needs it (e-mail, mobile or password).
            $this->getCurrentPasswordFormComponent(),
        ]);
    }

    /** Two-step login: what it is stands beside its switches, not on top of the page. */
    public function getMultiFactorAuthenticationContentComponent(): ?Component
    {
        $section = parent::getMultiFactorAuthenticationContentComponent();

        return $section instanceof Section
            ? $section->label(null)->heading(__('two_factor.title'))->description(__('two_factor.explain'))
                ->icon('heroicon-o-shield-check')->compact(false)->secondary(false)
            : $section;
    }

    protected function getPhoneFormComponent(): Component
    {
        return SaudiInput::mobile()
            ->label(__('two_factor.phone'))
            ->helperText(fn () => __('two_factor.phone_hint').' '.__($this->getUser()->phone_verified_at ? 'two_factor.phone_verified' : 'two_factor.phone_unverified'))
            // Compared in its stored form (+9665...), whatever way it was typed.
            ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                $phone = filled($value) ? OtpService::normalize((string) $value) : null;
                if ($phone && User::withTrashed()->where('phone', $phone)->whereKeyNot($this->getUser()->getKey())->exists()) {
                    $fail(__('two_factor.phone_taken'));
                }
            });
    }

    /**
     * The mobile number signs the person in to the app by SMS code (and acts for their stores there), so changing it
     * asks for the current password, like a new e-mail does: someone at an unlocked computer cannot move it to theirs.
     */
    protected function getCurrentPasswordFormComponent(): Component
    {
        $phoneChanged = function (Get $get): bool {
            $phone = filled($get('phone')) ? OtpService::normalize((string) $get('phone')) : null;

            return $phone !== $this->getUser()->getAttributeValue('phone');
        };

        $component = parent::getCurrentPasswordFormComponent();

        return $component->visible(fn (Get $get): bool => filled($get('password'))
            || $get('email') !== $this->getUser()->getAttributeValue('email')
            || $phoneChanged($get));
    }

    protected function mutateFormDataBeforeSave(#[SensitiveParameter] array $data): array
    {
        $data = parent::mutateFormDataBeforeSave($data);

        // A new number has not proved it receives codes: SMS codes go off until switched on again.
        if (array_key_exists('phone', $data) && $data['phone'] !== $this->getUser()->phone) {
            $data['has_sms_authentication'] = false;
        }

        return $data;
    }

    /**
     * AUTH-ADMIN-001: Filament empties the new password after a successful save only. Here the current and new
     * passwords are emptied after every save, also when it is refused, so the reply never carries them back.
     */
    public function save(): void
    {
        try {
            parent::save();
        } catch (ValidationException $e) {
            // The password boxes are emptied below, which hides the box the message belongs to: say it on top too.
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first() ?? __('validation.current_password'))->send();

            throw $e;
        } finally {
            $this->data['password'] = null;
            $this->data['passwordConfirmation'] = null;
            $this->data['currentPassword'] = null;
        }
    }
}
