<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Exports\InvoicePdf;
use App\Models\Payment;
use App\Models\ProviderSubscription;
use App\Models\Setting;
use App\Models\SubscriptionInvoice;
use App\Notifications\SubscriptionInvoiceMail;
use Illuminate\Support\Facades\DB;

/**
 * What a store pays for a plan, and its invoice. Plan prices are written without VAT: the tax is added on top
 * when the store pays, and the invoice of the payment is issued and e-mailed by itself.
 */
class SubscriptionInvoiceService
{
    public function __construct(private InvoiceService $invoices) {}

    /**
     * The amount to pay for a plan of this price.
     *
     * @return array{net: float, vat_rate: float, vat_amount: float, total: float}
     */
    public static function amounts(float $price): array
    {
        $net = round($price, 2);
        $rate = filled(config('farah.company.vat_number')) ? (float) Setting::get('vat_rate') : 0.0;
        $vat = round($net * $rate / 100, 2);

        return ['net' => $net, 'vat_rate' => $rate, 'vat_amount' => $vat, 'total' => round($net + $vat, 2)];
    }

    /** "15", or "7.5": the rate as it is written. */
    public static function rate(float $rate): string
    {
        return (string) $rate;
    }

    /**
     * Issues the invoice of a plan payment whose plan has started (or is queued), and e-mails it. Safe to call
     * again: one payment has one invoice and it is e-mailed once.
     */
    public function issue(Payment $payment): ?SubscriptionInvoice
    {
        $invoice = DB::transaction(function () use ($payment) {
            // The payment row is the lock: two calls at once queue here, and the second finds the invoice.
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($existing = SubscriptionInvoice::where('payment_id', $payment->id)->first()) {
                return $existing;
            }

            $subscription = ProviderSubscription::with(['plan', 'provider.city'])->find($payment->payload['subscription_id'] ?? 0);
            if ($payment->status !== PaymentStatus::Paid || ! $subscription || $subscription->payment_reference !== $payment->reference) {
                return null;
            }

            $provider = $subscription->provider;
            $issuedAt = $payment->paid_at ?? now();

            return SubscriptionInvoice::create([
                'number' => $this->invoices->takeNumber($issuedAt),
                'provider_id' => $subscription->provider_id,
                'provider_subscription_id' => $subscription->id,
                'payment_id' => $payment->id,
                'issued_at' => $issuedAt,
                'plan_name_ar' => $subscription->plan->name_ar,
                'plan_name_en' => $subscription->plan->name_en,
                'duration_days' => $subscription->duration_days,
                'starts_at' => $subscription->starts_at,
                'ends_at' => $subscription->ends_at,
                ...$this->paidAmounts($payment),
                'currency' => $payment->currency,
                'seller' => config('farah.company'),
                'buyer' => [
                    'name_ar' => $provider->legal_name ?: $provider->name_ar,
                    'name_en' => $provider->legal_name ?: ($provider->name_en ?: $provider->name_ar),
                    'vat_number' => $provider->vat_number,
                    'cr_number' => $provider->cr_number,
                    'address_ar' => collect([$provider->city?->name_ar, $provider->address])->filter()->implode('، ') ?: null,
                    'address_en' => collect([$provider->city?->name_en, $provider->address])->filter()->implode(', ') ?: null,
                    'phone' => $provider->phone,
                ],
            ]);
        }, attempts: 3);

        if ($invoice?->wasRecentlyCreated) {
            $this->mail($invoice);
        }

        return $invoice;
    }

    /**
     * Scheduler: a plan payment of the last days whose invoice could not be made at the time. Only payments
     * opened since plan invoices exist (they carry the VAT they were charged).
     */
    public function issueMissing(): int
    {
        $done = 0;
        Payment::where('status', PaymentStatus::Paid)
            ->whereBetween('paid_at', [now()->subDays(3), now()->subMinute()])
            ->whereNotNull('payload->subscription_id')
            ->whereNotNull('payload->vat_rate')
            ->whereNotIn('id', SubscriptionInvoice::select('payment_id'))
            ->get()
            ->each(function (Payment $payment) use (&$done) {
                try {
                    $done += $this->issue($payment) ? 1 : 0;
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        return $done;
    }

    public function pdf(SubscriptionInvoice $invoice): string
    {
        $taxed = filled($invoice->seller['vat_number'] ?? null);
        $qr = $taxed ? $this->invoices->qrPng($this->invoices->qrContent(
            (string) $invoice->seller['name_ar'],
            (string) $invoice->seller['vat_number'],
            $invoice->issued_at,
            $invoice->total,
            $invoice->vat_amount,
        )) : null;

        return (new InvoicePdf(['number' => $invoice->number, 'model' => $invoice], $qr, 'invoices.subscription'))->render();
    }

    /** What was charged, as noted on the payment; one opened without the note had the VAT inside its amount. */
    private function paidAmounts(Payment $payment): array
    {
        $total = round($payment->amount, 2);
        $rate = (float) ($payment->payload['vat_rate'] ?? self::amounts(0)['vat_rate']);
        $net = isset($payment->payload['net']) ? round((float) $payment->payload['net'], 2) : round($total / (1 + $rate / 100), 2);

        return ['net' => $net, 'vat_rate' => $rate, 'vat_amount' => round($total - $net, 2), 'total' => $total];
    }

    /** To the store's owner, and to the member who paid when that is someone else. A mail problem stops nothing. */
    private function mail(SubscriptionInvoice $invoice): void
    {
        collect([$invoice->provider->owner, $invoice->payment->user])
            ->filter(fn ($user) => filled($user?->email))
            ->unique('email')
            ->each(function ($user) use ($invoice) {
                try {
                    $user->notify(new SubscriptionInvoiceMail($invoice));
                } catch (\Throwable $e) {
                    report($e);
                }
            });
    }
}
