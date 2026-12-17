<?php

namespace App\Auth;

use App\Models\User;
use App\Notifications\AccountCodeMail;
use App\Services\Integrations\Contracts\SmsSender;
use Closure;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\Contracts\HasBeforeChallengeHook;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\View;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/**
 * Every code of the dashboards: signing in, and changing the e-mail, mobile number, password or these settings.
 * Each person chooses once, in "My account", where all of them go: e-mail, SMS, or both (the same code).
 *
 * A 6-digit code, hashed in the server-side session, valid a few minutes, two sends a minute, five wrong tries.
 * A new e-mail or number gets a code of its own, so a mistyped one can never take over the account.
 */
class AccountCode implements HasBeforeChallengeHook, MultiFactorAuthenticationProvider
{
    public const CHANNELS = ['email', 'sms', 'both'];

    private const MINUTES = 5;

    private const TRIES = 5;

    /** New addresses and numbers one person may have codes sent to in an hour (SMS cost, harassment). */
    private const NEW_CONTACTS_PER_HOUR = 10;

    public function __construct(protected SmsSender $sms) {}

    public static function make(): static
    {
        return app(static::class);
    }

    public function getId(): string
    {
        return 'account_code';
    }

    public function getLoginFormLabel(): string
    {
        return __('two_factor.title');
    }

    /** Whether signing in asks for a code. */
    public function isEnabled(Authenticatable $user): bool
    {
        return $user instanceof User && ($user->has_sms_authentication || $user->has_email_authentication);
    }

    /** Where this person's codes really go: without a number, SMS is not possible and the e-mail is used. */
    public function contacts(User $user): array
    {
        $channel = $user->otp_channel ?? 'email';
        $contacts = array_filter([
            $channel === 'sms' ? null : $user->email,
            $channel === 'email' ? null : $user->phone,
        ]);

        return array_values($contacts ?: array_filter([$user->email ?: $user->phone]));
    }

    /** Sends a fresh code to the person's chosen place(s). False when nothing went out. */
    public function sendCode(User $user): bool
    {
        return $this->issue($this->slot($user), $this->contacts($user), $user);
    }

    /** Sends a code to an e-mail or number the person wants to start using. */
    public function sendToNew(User $user, string $contact): bool
    {
        $key = 'account-code-new:'.$user->getKey();
        if (RateLimiter::tooManyAttempts($key, self::NEW_CONTACTS_PER_HOUR)) {
            return false;
        }
        RateLimiter::hit($key, 3600);

        return $this->issue($this->slot($user, $contact), [$contact], $user);
    }

    /** Right or wrong, without using the code up (a form may have a second code to check). */
    public function check(#[SensitiveParameter] mixed $code, User $user, ?string $contact = null): bool
    {
        $slot = $this->slot($user, $contact);
        $sent = session($slot);

        if (! is_string($code) || ! is_array($sent) || now()->timestamp > $sent['expires']
            || RateLimiter::tooManyAttempts("tries:{$slot}", self::TRIES)) {
            return false;
        }
        if (! Hash::check($code, $sent['hash'])) {
            RateLimiter::hit("tries:{$slot}", self::MINUTES * 60);

            return false;
        }

        return true;
    }

    /** A code works once. */
    public function forget(User $user, ?string $contact = null): void
    {
        session()->forget($this->slot($user, $contact));
    }

    public function verifyCode(#[SensitiveParameter] mixed $code, User $user): bool
    {
        if (! $this->check($code, $user)) {
            return false;
        }
        $this->forget($user);

        return true;
    }

    public function beforeChallenge(Authenticatable $user): void
    {
        // No message went out (asked too often): say so, instead of a page that claims "we sent the code".
        if ($user instanceof User && ! $this->sendCode($user)) {
            $this->sayTooMany();
        }
    }

    /** The choice and the switch are part of the "My account" form itself. */
    public function getManagementSchemaComponents(): array
    {
        return [];
    }

    public function getChallengeFormComponents(Authenticatable $user): array
    {
        /** @var User $user */
        return [
            $this->header($user),
            $this->input('code', $user)->label(__('two_factor.one_time'))->autofocus()->rule(fn (): Closure => function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($user): void {
                if (! $this->verifyCode($value, $user)) {
                    $fail(__('two_factor.invalid'));
                }
            }),
        ];
    }

    /** The large icon, the title and where the code was sent, above the code box. */
    public function header(User $user): View
    {
        $contacts = $this->contacts($user);
        $mail = str_contains($contacts[0] ?? '@', '@');

        return View::make('filament.auth.code-header')->viewData([
            'icon' => $mail ? 'heroicon-s-envelope' : 'heroicon-s-device-phone-mobile',
            'title' => __('two_factor.by.'.(count($contacts) > 1 ? 'both' : ($mail ? 'email' : 'sms'))),
            'text' => __('two_factor.enter', ['to' => $this->named($contacts)]),
        ]);
    }

    private function named(array $contacts): string
    {
        return implode(' '.__('two_factor.and').' ', array_map(self::mask(...), $contacts));
    }

    /** The box for one code (one wide box), naming where it was sent, with "send again" under it. */
    public function input(string $name, User $user, ?string $contact = null): TextInput
    {
        $to = $this->named($contact ? [$contact] : $this->contacts($user));

        return TextInput::make($name)
            ->rules(['bail', 'digits:6'])
            ->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'one-time-code', 'maxlength' => 6, 'dir' => 'ltr', 'class' => 'farah-code-input'])
            ->label(__($contact ? 'two_factor.code_new' : 'two_factor.code_sent', ['to' => $to]))
            ->validationAttribute(__('two_factor.code'))
            ->belowContent(Action::make("resend_{$name}")
                ->label(__('two_factor.resend'))
                ->link()
                ->action(function () use ($user, $contact): void {
                    if (! ($contact ? $this->sendToNew($user, $contact) : $this->sendCode($user))) {
                        $this->sayTooMany();

                        return;
                    }
                    Notification::make()->title(__('two_factor.resent'))->success()->send();
                }))
            ->required();
    }

    public function sayTooMany(): void
    {
        Notification::make()->title(__('two_factor.too_many'))->danger()->persistent()->send();
    }

    /** "+9665••••••67" / "mo••••@example.com": enough to recognise it, not enough to copy it from the screen. */
    public static function mask(string $contact): string
    {
        if (str_contains($contact, '@')) {
            [$name, $domain] = explode('@', $contact, 2);
            $masked = mb_substr($name, 0, mb_strlen($name) > 3 ? 2 : 1).'••••@'.$domain;
        } else {
            $masked = strlen($contact) < 6 ? $contact : substr($contact, 0, 5).str_repeat('•', max(0, strlen($contact) - 7)).substr($contact, -2);
        }

        // Left-to-right isolate marks: inside Arabic text it would otherwise read backwards.
        return "\u{2066}{$masked}\u{2069}";
    }

    /** One code, sent to every contact given. True when at least one message went out. */
    private function issue(string $slot, array $contacts, User $user): bool
    {
        if ($contacts === [] || RateLimiter::tooManyAttempts("send:{$slot}", 2)) {
            return false;
        }
        RateLimiter::hit("send:{$slot}");

        $code = $this->generateCode();
        session()->put($slot, ['hash' => Hash::make($code), 'expires' => now()->addMinutes(self::MINUTES)->timestamp]);
        RateLimiter::clear("tries:{$slot}");

        $locale = $user->locale ?? app()->getLocale();
        $sent = false;
        foreach ($contacts as $contact) {
            if (str_contains($contact, '@')) {
                Notifications::route('mail', $contact)->notify((new AccountCodeMail($code, self::MINUTES))->locale($locale));
                $sent = true;
            } else {
                $sent = $this->sms->send($contact, __('api.otp.message', ['code' => $code], $locale)) || $sent;
            }
        }

        return $sent;
    }

    private function generateCode(): string
    {
        // A developer's machine sends no SMS: the fixed development code stands in, padded to six digits.
        if (app()->isLocal() && filled(config('farah.otp.dev_code'))) {
            return str_pad((string) config('farah.otp.dev_code'), 6, '0', STR_PAD_RIGHT);
        }

        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** A code only ever satisfies the account, and the new contact, it was sent for. */
    private function slot(User $user, ?string $contact = null): string
    {
        return 'account_code:'.$user->getKey().':'.($contact ? sha1($contact) : 'own');
    }
}
