<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A platform decision about a store, sent to its owner by e-mail as well as to the dashboard bell:
 * an owner who is not looking at the dashboard still learns that the account was approved, that a
 * document was refused, and so on. Queued; the text is the same as the bell's (lang notifications.php),
 * in the recipient's language (Arabic unless the account says otherwise).
 */
class ProviderDecisionMail extends Notification implements ShouldQueue
{
    use Queueable;

    /** The SystemNotification keys that also go out by e-mail. */
    public const KEYS = [
        'provider_approved', 'provider_rejected', 'provider_suspended',
        'venue_approved', 'venue_rejected', 'venue_suspended',
        'document_rejected', 'document_requested',
        'activity_approved', 'activity_rejected',
    ];

    public function __construct(public string $key, public array $params = []) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = ($notifiable->locale ?? null) === 'en' ? 'en' : 'ar';

        return (new MailMessage)
            ->subject(__("notifications.{$this->key}.title", $this->params, $locale).' - '.($locale === 'en' ? 'Farah' : 'فرة'))
            ->greeting(__('store.mail.greeting', ['name' => $notifiable->name ?? ''], $locale))
            ->line(__("notifications.{$this->key}.title", $this->params, $locale))
            ->line(__("notifications.{$this->key}.body", $this->params, $locale))
            ->action(__('store.mail.action', [], $locale), url('/provider'))
            ->line(__('store.mail.footer', [], $locale))
            ->salutation(__('store.mail.salutation', [], $locale));
    }
}
