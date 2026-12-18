<?php

namespace App\Notifications;

use App\Models\SubscriptionInvoice;
use App\Services\SubscriptionInvoiceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "Thank you for subscribing", with the invoice attached as a PDF. Queued: the payment never waits for it. */
class SubscriptionInvoiceMail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public SubscriptionInvoice $invoice) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $previous = app()->getLocale();
        app()->setLocale(($notifiable->locale ?? null) === 'en' ? 'en' : 'ar'); // the PDF too is in the reader's language

        try {
            $invoice = $this->invoice;
            $day = fn ($date) => $date?->timezone(config('farah.timezone'))->format('Y/m/d');
            $money = fn (float $amount) => number_format($amount, 2).' '.__('invoice.sar');
            $plan = $invoice->tr('plan_name');

            return (new MailMessage)
                ->subject(__('store.invoice_mail.subject', ['plan' => $plan]).' - Farah')
                ->greeting(__('store.mail.greeting', ['name' => $notifiable->name ?? '']))
                ->line(__('store.invoice_mail.thanks', ['plan' => $plan]))
                ->line(__('store.invoice_mail.period', ['from' => $day($invoice->starts_at), 'to' => $day($invoice->ends_at)]))
                ->line(__('store.invoice_mail.net', ['amount' => $money($invoice->net)]))
                ->line(__('store.invoice_mail.vat', ['rate' => SubscriptionInvoiceService::rate($invoice->vat_rate), 'amount' => $money($invoice->vat_amount)]))
                ->line('**'.__('store.invoice_mail.total', ['amount' => $money($invoice->total)]).'**')
                ->line(__('store.invoice_mail.attached', ['number' => $invoice->number]))
                ->action(__('store.mail.action'), url('/provider'))
                ->line(__('store.mail.footer'))
                ->salutation(__('store.mail.salutation'))
                ->attachData(app(SubscriptionInvoiceService::class)->pdf($invoice), $invoice->number.'.pdf', ['mime' => 'application/pdf']);
        } finally {
            app()->setLocale($previous);
        }
    }
}
