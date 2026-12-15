<?php

namespace App\Filament\Provider\Pages\Auth;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Pages\EmailVerification\EmailVerificationPrompt as BasePrompt;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Confirm your e-mail" after sign-up. Besides "send again" (Filament's page), somebody who mistyped the
 * address can correct it (with the account password) and get a new link, and can sign out (PRV1-23):
 * before, the only way out of this screen was to write to support.
 */
class EmailVerificationPrompt extends BasePrompt
{
    public function changeEmailAction(): Action
    {
        return Action::make('changeEmail')
            ->label(__('store.verify.change_email'))
            ->icon('heroicon-o-pencil-square')->color('gray')
            ->modalDescription(__('store.verify.change_email_hint'))
            ->modalSubmitActionLabel(__('store.verify.change_email_submit'))
            ->schema([
                TextInput::make('email')->label(__('provider.fields.email'))->email()->required()->maxLength(120)
                    ->extraInputAttributes(['dir' => 'ltr'])
                    ->rule(fn () => Rule::unique('users', 'email')->ignore(Filament::auth()->id())),
                TextInput::make('current_password')->label(__('store.verify.password'))->password()->revealable()->required()
                    ->extraInputAttributes(['dir' => 'ltr', 'autocomplete' => 'current-password']),
            ])
            ->action(function (array $data): void {
                $user = Filament::auth()->user();

                try {
                    $this->rateLimit(5);
                } catch (TooManyRequestsException $exception) {
                    $this->getRateLimitedNotification($exception)?->send();

                    return;
                }
                if (! Hash::check((string) $data['current_password'], (string) $user->password)) {
                    throw ValidationException::withMessages(['mountedActions.0.data.current_password' => __('store.verify.wrong_password')]);
                }

                $email = strtolower(trim($data['email']));
                $user->forceFill(['email' => $email, 'email_verified_at' => null])->save();
                // The business keeps the same contact address as its owner while it is still being set up.
                $user->ownedProvider()->where('email', '!=', $email)->update(['email' => $email]);

                $this->sendEmailVerificationNotification($user);
                Notification::make()->success()->title(__('store.verify.email_changed', ['email' => $email]))->send();
            });
    }

    public function signOutAction(): Action
    {
        return Action::make('signOut')
            ->label(__('filament-panels::layout.actions.logout.label'))
            ->icon('heroicon-o-arrow-left-on-rectangle')->color('gray')->link()
            ->action(function () {
                Filament::auth()->logout();
                session()->invalidate();
                session()->regenerateToken();

                return redirect()->to(Filament::getLoginUrl());
            });
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            ...parent::content($schema)->getComponents(),
            Actions::make([$this->changeEmailAction(), $this->signOutAction()]),
        ]);
    }
}
