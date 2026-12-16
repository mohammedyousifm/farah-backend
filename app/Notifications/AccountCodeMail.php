<?php

namespace App\Notifications;

use Filament\Auth\MultiFactor\Email\Notifications\VerifyEmailAuthentication;
use Illuminate\Notifications\Messages\MailMessage;

/** The dashboard code by e-mail, in words that fit signing in and changing account details alike. */
class AccountCodeMail extends VerifyEmailAuthentication
{
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('api.otp.subject'))
            ->line(__('api.otp.message', ['code' => $this->code]))
            ->line(__('two_factor.mail_note', ['minutes' => $this->codeExpiryMinutes]));
    }
}
