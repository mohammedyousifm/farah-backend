<?php

namespace App\Filament\Pages\Auth;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard sign-in (both panels). AUTH-ADMIN-001: the typed password never travels back to the browser.
 *
 * Filament keeps the form state (including the password) in the Livewire snapshot it returns after
 * every attempt. Here it is wiped before the reply is built, whatever the outcome. When a two-step code
 * is asked for, Filament checks the password again after the code, so for that short step it waits
 * encrypted in the server-side session instead of in the page, and is removed as soon as the step ends.
 */
class Login extends BaseLogin
{
    private const PENDING = 'auth.pending_login_password';

    private const ACCOUNT_ATTEMPTS = 10;

    private const ACCOUNT_LOCK_SECONDS = 900;

    public function authenticate(): ?LoginResponse
    {
        if ($this->awaitingSecondStep() && blank($this->data['password'] ?? null) && session()->has(self::PENDING)) {
            $this->data['password'] = decrypt(session()->get(self::PENDING));
        }

        // Filament's own limit is per address. This one follows the account, so guesses spread over many
        // addresses are stopped too: 10 wrong passwords for one e-mail pause that e-mail for 15 minutes.
        // Counted per e-mail and address, so a stranger cannot keep an admin locked out from elsewhere;
        // the e-mail alone is paused only after many more wrong tries from all addresses together.
        $email = sha1(Str::lower(trim((string) ($this->data['email'] ?? ''))));
        $account = 'panel-login:'.$email.':'.sha1((string) request()->ip());
        $global = 'panel-login-all:'.$email;
        if (RateLimiter::tooManyAttempts($global, self::ACCOUNT_ATTEMPTS * 5)) {
            $account = $global;
        }
        if (RateLimiter::tooManyAttempts($account, $account === $global ? self::ACCOUNT_ATTEMPTS * 5 : self::ACCOUNT_ATTEMPTS)) {
            $this->data['password'] = null;
            $this->resetErrorBag();
            Notification::make()->danger()
                ->title(__('admin.login.locked_title'))
                ->body(__('admin.login.locked_body', ['seconds' => RateLimiter::availableIn($account)]))
                ->send();

            return null;
        }

        $signedIn = false;

        try {
            $response = parent::authenticate();
            $signedIn = $response !== null;
            if ($signedIn) {
                RateLimiter::clear($account);
            }

            return $response;
        } catch (ValidationException $e) {
            RateLimiter::hit($account, self::ACCOUNT_LOCK_SECONDS);
            if ($account !== $global) {
                RateLimiter::hit($global, self::ACCOUNT_LOCK_SECONDS);
            }

            throw $e;
        } finally {
            if (! $signedIn && $this->awaitingSecondStep() && filled($this->data['password'] ?? null)) {
                session()->put(self::PENDING, encrypt((string) $this->data['password']));
            } elseif (! $this->awaitingSecondStep() || $signedIn) {
                session()->forget(self::PENDING);
            }

            $this->data['password'] = null;
        }
    }

    /**
     * Too many attempts: say plainly that sign-in is paused (even the right password is refused until then),
     * and drop the "wrong credentials" line left under the field by the attempt before.
     */
    protected function getRateLimitedNotification(TooManyRequestsException $exception): ?Notification
    {
        $this->resetErrorBag();

        return Notification::make()->danger()
            ->title(__('admin.login.locked_title'))
            ->body(__('admin.login.locked_body', ['seconds' => $exception->secondsUntilAvailable]));
    }

    /** "Remember me" and "Forgot your password?" share the line under the password. */
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            Flex::make([$this->getRememberFormComponent(), $this->forgotLink()])->from('default')->verticallyAlignCenter(),
        ]);
    }

    protected function getPasswordFormComponent(): Component
    {
        return parent::getPasswordFormComponent()->hint(null);
    }

    protected function forgotLink(): View
    {
        return View::make('filament.auth.forgot-link')->visible(filament()->hasPasswordReset())->grow(false);
    }

    /** The code step has its own title, under its icon (AccountCode::header). */
    public function getHeading(): string|Htmlable|null
    {
        return $this->awaitingSecondStep() ? null : parent::getHeading();
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->awaitingSecondStep() ? null : parent::getSubheading();
    }

    private function awaitingSecondStep(): bool
    {
        return filled($this->userUndertakingMultiFactorAuthentication);
    }
}
