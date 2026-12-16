<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProviderSubscription;
use App\Models\Refund;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Notifications\SystemNotification;
use App\Services\Integrations\Contracts\ChecksPaymentOutcome;
use App\Services\Integrations\Contracts\ClosesCheckout;
use App\Services\Integrations\Contracts\PaymentGateway;
use App\Services\Integrations\IntegrationLogger;
use App\Support\AdminNotifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class PaymentService
{
    public function __construct(
        private PaymentGateway $gateway,
        private OrderService $orders,
        private RefundService $refunds,
    ) {}

    /** Why a checkout that was never paid got closed (stored in payments.failure_reason). */
    public const VOID_SUPERSEDED = 'superseded';      // a newer checkout was opened for the same thing

    public const VOID_ALREADY_PAID = 'already_paid';   // the order / plan was paid through another checkout

    public const VOID_ORDER_EXPIRED = 'order_expired'; // the payment window of the order ended

    public const VOID_WITHDRAWN = 'order_withdrawn';   // the customer took the order back before paying

    public const VOID_ABANDONED = 'abandoned';         // opened and left

    /**
     * One payable checkout per order at a time. Pressing "pay" again gives back the checkout that is still
     * open (same link); if it can no longer be used it is closed before a new one is created, so two live
     * checkout pages for the same order never exist.
     *
     * @param  Collection<int, Order>  $orders
     */
    public function checkout(User $user, Collection $orders): Payment
    {
        foreach ($orders as $order) {
            // Paid already, only not confirmed yet: finish that instead of asking for the money again.
            if ($order->user_id === $user->id && ($paid = $this->unconfirmedPayment($order))) {
                $this->markPaid($paid);
                $order->refresh();
            }
            $this->orders->assertPayable($order, $user);
        }

        return DB::transaction(function () use ($user, $orders) {
            // The order rows are locked: two "pay" taps at the same moment are answered one after the other.
            $ids = $orders->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
            $locked = Order::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($locked->count() !== $ids->count() || $locked->contains(fn (Order $o) => $o->status !== OrderStatus::PendingPayment)) {
                throw new BusinessException(__('api.payments.order_not_payable'), 'order_not_payable');
            }

            $amount = round($locked->sum('total'), 2);
            $open = $this->openCheckouts($ids);

            $reusable = $open->first(fn (Payment $p) => $p->checkout_url
                && $p->user_id === $user->id
                && abs($p->amount - $amount) < 0.001
                && collect($p->payload['order_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all() === $ids->all()
                && $p->created_at->gt(now()->subMinutes((int) Setting::get('order_payment_timeout_minutes'))));

            $this->void($open->reject(fn (Payment $p) => $reusable && $p->is($reusable)), self::VOID_SUPERSEDED);

            if ($reusable) {
                Order::whereIn('id', $ids)->update(['payment_id' => $reusable->id]);

                return $reusable;
            }

            $payment = Payment::create([
                'reference' => (string) Str::uuid(),
                'user_id' => $user->id,
                'amount' => $amount,
                'currency' => config('farah.currency'),
                'gateway' => config('farah.integrations.payment.driver'),
                'status' => PaymentStatus::Initiated,
                // Orders this payment was created for; they stay attached even if a retry re-links them.
                'payload' => ['order_ids' => $ids->all()],
            ]);

            $checkout = IntegrationLogger::call('payment', 'create_checkout', ['reference' => $payment->reference, 'amount' => $payment->amount],
                fn () => $this->gateway->createCheckout($payment, ['orders' => $locked->pluck('number')->all()]));

            $payment->update(['gateway_payment_id' => $checkout['id'], 'checkout_url' => $checkout['checkout_url']]);
            Order::whereIn('id', $ids)->update(['payment_id' => $payment->id]);

            return $payment;
        });
    }

    /**
     * Checkouts still waiting for the customer (never the wallet's own instant payments) for any of these orders.
     *
     * @param  Collection<int, int>  $orderIds
     * @return \Illuminate\Database\Eloquent\Collection<int, Payment>
     */
    public function openCheckouts(Collection $orderIds, ?int $exceptPaymentId = null)
    {
        if ($orderIds->isEmpty()) {
            return Payment::whereRaw('1 = 0')->get();
        }

        return Payment::where('status', PaymentStatus::Initiated)
            ->where('gateway', '!=', WalletService::GATEWAY)
            ->when($exceptPaymentId, fn ($q) => $q->whereKeyNot($exceptPaymentId))
            ->where(function ($q) use ($orderIds) {
                $q->whereIn('id', Order::whereIn('id', $orderIds)->whereNotNull('payment_id')->select('payment_id'));
                foreach ($orderIds as $id) {
                    $q->orWhereJsonContains('payload->order_ids', (int) $id);
                }
            })
            ->lockForUpdate()
            ->get();
    }

    /**
     * Close checkouts that were never paid, quietly (no "payment failed" notification: nothing was attempted).
     * Only a checkout still "initiated" is touched. If the gateway captures one of them anyway, markPaid()
     * still runs and the money is either used for the order or returned at once.
     *
     * @param  iterable<Payment>  $payments
     */
    public function void(iterable $payments, string $reason): int
    {
        $ids = collect($payments)->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }

        $open = Payment::whereIn('id', $ids)->where('status', PaymentStatus::Initiated)->get();
        $count = Payment::whereIn('id', $open->pluck('id'))->where('status', PaymentStatus::Initiated)
            ->update(['status' => PaymentStatus::Failed, 'failure_reason' => $reason]);
        $this->closeAtGateway($open);

        return $count;
    }

    /**
     * Close the gateway's own page of checkouts that were just closed here, so a card cannot be charged for
     * something already paid or given up. Done after the surrounding transaction commits and never fatal: a
     * page the gateway could not close is still covered by markPaid(), which returns the money at once.
     *
     * @param  iterable<Payment>  $payments
     */
    public function closeAtGateway(iterable $payments): void
    {
        $gateway = $this->gateway;
        if (! $gateway instanceof ClosesCheckout) {
            return;
        }

        $mine = collect($payments)
            ->filter(fn (Payment $p) => $p->gateway === config('farah.integrations.payment.driver') && filled($p->gateway_payment_id))
            ->values();
        if ($mine->isEmpty()) {
            return;
        }

        DB::afterCommit(function () use ($mine, $gateway) {
            foreach ($mine as $payment) {
                try {
                    IntegrationLogger::call('payment', 'close_checkout', ['reference' => $payment->reference], function () use ($gateway, $payment) {
                        $gateway->closeCheckout($payment);

                        return ['closed' => true];
                    });
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /** Scheduler: checkouts opened and left (order paid another way, expired, or a plan page closed). */
    public function closeAbandoned(): int
    {
        $before = now()->subMinutes((int) Setting::get('order_payment_timeout_minutes') + 30);
        $abandoned = fn () => Payment::where('status', PaymentStatus::Initiated)->where('created_at', '<', $before)
            ->where('gateway', '!=', WalletService::GATEWAY);

        // A gateway that can be asked is asked first: a checkout that was in fact paid (its webhook never came)
        // is confirmed instead of closed, and one the gateway could not answer for waits for the next run.
        $unknown = [];
        if ($this->gateway instanceof ChecksPaymentOutcome) {
            foreach ($abandoned()->where('gateway', config('farah.integrations.payment.driver'))->limit(200)->get() as $payment) {
                try {
                    $this->reconcile($payment);
                } catch (\Throwable $e) {
                    report($e);
                    $unknown[] = $payment->id;
                }
            }
        }

        return $abandoned()->whereNotIn('id', $unknown)
            ->update(['status' => PaymentStatus::Failed, 'failure_reason' => self::VOID_ABANDONED]);
    }

    /**
     * Ask the gateway what happened to a checkout that is not paid here (the payer just came back from its page,
     * or the checkout is about to be closed). True when it turned out to be paid: it is then applied exactly as
     * its webhook would be, and the webhook arriving later changes nothing.
     */
    public function reconcile(Payment $payment): bool
    {
        if (! $this->gateway instanceof ChecksPaymentOutcome
            || $payment->gateway !== config('farah.integrations.payment.driver')
            || ! in_array($payment->status, [PaymentStatus::Initiated, PaymentStatus::Failed], true)) {
            return false;
        }

        $data = IntegrationLogger::call('payment', 'check_status', ['reference' => $payment->reference],
            fn () => $this->gateway->outcome($payment));
        if (! is_array($data) || ($data['status'] ?? null) !== 'paid') {
            return false;
        }

        $this->assertAmountMatches($payment, $data);
        $this->markPaid($payment, $data['gateway_payment_id'], $data['method']);

        return true;
    }

    /**
     * Process a gateway webhook exactly once (unique gateway+event_id).
     * Returns false if the event was a duplicate.
     *
     * The signature is verified before the event id is claimed, so a forged
     * request can never "use up" the id of a genuine event.
     */
    /** The bank refused a card on a checkout that can still be paid: keep the reason, tell the customer. */
    private function noteDeclined(string $reference, ?string $reason): void
    {
        $payment = Payment::where('reference', $reference)->where('status', PaymentStatus::Initiated)->first();
        if (! $payment) {
            return;
        }

        $payment->update(['failure_reason' => Str::limit('declined: '.($reason ?: 'card refused'), 180, '')]);

        $order = $payment->orders()->first();
        if ($payment->user && $order) {
            SystemNotification::send($payment->user, 'payment_declined', ['number' => $order->number], ['order_id' => $order->id]);
        }
    }

    public function handleWebhook(string $rawBody, ?string $signature): bool
    {
        $payload = json_decode($rawBody, true);
        $payload = is_array($payload) ? $payload : [];
        $valid = $this->gateway->verifySignature($rawBody, $signature);
        $data = $this->gateway->parseWebhook($payload);
        $gateway = config('farah.integrations.payment.driver');

        if (! $valid) {
            // Forged calls are refused every time but recorded only up to 30 an hour, with no body kept:
            // enough for the team to see an attack, never enough to fill the table.
            if (RateLimiter::tooManyAttempts('webhook:invalid-signature', 30)) {
                throw new BusinessException('Invalid signature', 'invalid_signature', 401);
            }
            RateLimiter::hit('webhook:invalid-signature', 3600);

            WebhookEvent::create([
                'gateway' => $gateway,
                'event_id' => 'invalid:'.Str::uuid(), // never collides with (or blocks) the genuine event id
                'type' => Str::limit(is_scalar($data['type'] ?? null) ? (string) $data['type'] : '', 60) ?: null,
                'payload' => [],
                'signature_valid' => false,
                'error' => 'invalid signature (claimed id: '.Str::limit(is_scalar($data['event_id'] ?? null) ? (string) $data['event_id'] : '-', 100).')',
            ]);

            throw new BusinessException('Invalid signature', 'invalid_signature', 401);
        }

        if (! is_scalar($data['event_id'] ?? null) || ! $data['event_id']) {
            throw new BusinessException('Missing event id', 'invalid_webhook', 400);
        }

        try {
            $event = WebhookEvent::create([
                'gateway' => $gateway,
                'event_id' => $data['event_id'],
                'type' => $data['type'],
                // Some gateways send their shared secret inside the body: it is never kept.
                'payload' => Arr::except($payload, ['secret_token']),
                'signature_valid' => true,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Received before. Done → acknowledge only. Failed half-way (e.g. a database conflict, answered with
            // 500) → this is the gateway's retry and it must be applied now, or a paid order stays unconfirmed.
            // markPaid / markFailed lock the payment row, so a retry racing the first attempt changes nothing twice.
            $event = WebhookEvent::where('gateway', $gateway)->where('event_id', $data['event_id'])->first();
            if (! $event || $event->processed_at) {
                return false;
            }
            $event->update(['error' => null]);
        }

        // An event this platform does not act on (a declined attempt on a page that can be tried again, the
        // gateway's own notices): acknowledged and kept, nothing changes.
        if ($data['status'] === 'ignored') {
            $event->update(['processed_at' => now()]);

            return true;
        }

        // A declined attempt on a page that is still open: noted on the checkout, the customer is told.
        if ($data['status'] === 'declined') {
            $this->noteDeclined((string) $data['payment_reference'], $data['failure_reason'] ?? null);
            $event->update(['processed_at' => now()]);

            return true;
        }

        try {
            $payment = Payment::where('reference', $data['payment_reference'])->firstOrFail();

            if ($data['status'] === 'paid') {
                $this->assertAmountMatches($payment, $data);
                $this->markPaid($payment, $data['gateway_payment_id'], $data['method']);
            } else {
                $this->markFailed($payment, $data['failure_reason']);
            }

            $event->update(['processed_at' => now()]);
        } catch (\Throwable $e) {
            $event->update(['error' => $e->getMessage()]);
            throw $e;
        }

        return true;
    }

    public function markPaid(Payment $payment, ?string $gatewayId = null, ?string $method = null): void
    {
        $claimed = DB::transaction(function () use ($payment, $gatewayId, $method) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded], true)) {
                return false; // money already went back: nothing to confirm
            }
            if ($locked->status === PaymentStatus::Paid) {
                // Paid before. If confirming its orders failed that time (the webhook answered 500), this retry
                // finishes it; OrderService::confirm leaves an order that is already confirmed as it is.
                return 'retry';
            }

            $locked->update([
                'status' => PaymentStatus::Paid,
                'paid_at' => now(),
                'gateway_payment_id' => $gatewayId ?? $locked->gateway_payment_id,
                'method' => $method,
                'failure_reason' => null,
            ]);

            return true;
        });

        if ($claimed === false) {
            return;
        }

        $payment->refresh();

        if ($claimed === 'retry') {
            if ($this->unfinished(collect([$payment]), [RefundStatus::Failed])->isEmpty()) {
                return; // everything was done the first time
            }
        }

        // A provider paying for a plan: no orders, the plan starts.
        if (isset($payment->payload['subscription_id'])) {
            app(SubscriptionService::class)->activateFromPayment($payment);

            return;
        }

        // Orders created for this payment, plus any currently linked to it.
        $ids = collect($payment->payload['order_ids'] ?? [])
            ->merge(Order::where('payment_id', $payment->id)->pluck('id'))
            ->map(fn ($id) => (int) $id)->unique()->sort()->values();

        foreach (Order::whereIn('id', $ids)->get() as $order) {
            try {
                $this->orders->confirm($order, $payment);
            } catch (BusinessException $e) {
                if ($e->errorCode === 'already_paid') {
                    // Paid twice (e.g. two checkout sessions): return this payment's share.
                    $this->refunds->refundDuplicatePayment($payment, $order);
                } else {
                    // The slots were booked by someone else after the hold expired, or the venue is gone.
                    $order->update(['payment_id' => $payment->id]);
                    $this->refunds->refundUnfulfillable($order->fresh());
                }
            }
        }

        // Paid: any other checkout page still open for these orders can no longer take money.
        DB::transaction(fn () => $this->void($this->openCheckouts($ids, $payment->id), self::VOID_ALREADY_PAID));
    }

    /** The payment that took the money for an order still waiting to be confirmed, or null. */
    public function unconfirmedPayment(Order $order): ?Payment
    {
        return $order->status === OrderStatus::PendingPayment && $order->payment_id
            ? Payment::whereKey($order->payment_id)->where('status', PaymentStatus::Paid)->first()
            : null;
    }

    /**
     * The payments among these that took the money but gave nothing for it yet: an order not confirmed and not
     * refunded, an order paid twice whose second payment was not returned, or a plan not started.
     *
     * @param  Collection<int, Payment>  $payments
     * @param  array<int, RefundStatus>  $ignoring  refunds in these states do not count as "given back"
     * @return Collection<int, Payment>
     */
    private function unfinished(Collection $payments, array $ignoring = []): Collection
    {
        $attached = fn (Payment $p) => collect($p->payload['order_ids'] ?? [])->map(fn ($id) => (int) $id);
        $orders = Order::whereIn('id', $payments->flatMap($attached))->orWhereIn('payment_id', $payments->pluck('id'))
            ->get(['id', 'status', 'payment_id']);
        $refunded = Refund::whereIn('payment_id', $payments->pluck('id'))->whereNotIn('status', $ignoring)
            ->get(['payment_id', 'order_id'])->map(fn (Refund $r) => $r->payment_id.':'.$r->order_id)->flip();
        $plans = ProviderSubscription::whereIn('id', $payments->map(fn (Payment $p) => $p->payload['subscription_id'] ?? null)->filter())
            ->where('status', SubscriptionStatus::Pending)->pluck('id')->flip();

        return $payments->filter(fn (Payment $p) => isset($p->payload['subscription_id'])
            ? $plans->has((int) $p->payload['subscription_id'])
            : $orders->contains(fn (Order $o) => ($o->payment_id === $p->id || $attached($p)->contains($o->id))
                && ! $refunded->has($p->id.':'.$o->id)
                && ($o->isPaid() ? $o->payment_id !== $p->id : true)))->values();
    }

    /**
     * Money taken, work not finished (the process died, or confirming failed and the gateway never called again):
     * confirm the order now, or give the money back when the table is gone. Safe to run at any time: markPaid()
     * and confirm() lock their rows. A refund the gateway refused is left to the team, not tried every minute.
     */
    public function finishPaid(): int
    {
        $done = 0;

        // The last minute is left to the request that is probably still working on it.
        Payment::where('status', PaymentStatus::Paid)->whereBetween('paid_at', [now()->subDays(3), now()->subMinute()])
            ->chunkById(500, function (Collection $payments) use (&$done) {
                foreach ($this->unfinished($payments) as $payment) {
                    try {
                        $this->markPaid($payment);
                        $done++;
                    } catch (\Throwable $e) {
                        report($e);
                        AdminNotifier::send(['finance'], 'admin_payment_stuck', ['amount' => number_format($payment->amount, 2), 'reference' => $payment->reference], ['payment_id' => $payment->id]);
                    }
                }
            });

        return $done;
    }

    public function markFailed(Payment $payment, ?string $reason = null): void
    {
        $updated = Payment::whereKey($payment->id)->where('status', PaymentStatus::Initiated)
            ->update(['status' => PaymentStatus::Failed, 'failure_reason' => $reason]);

        if ($updated === 0) {
            return; // already paid / failed
        }

        $payment->refresh();

        if ($payment->user) {
            // order_id lets the app open the order so the customer can pay again inside the payment window.
            $orderId = Order::where('payment_id', $payment->id)->value('id') ?? ($payment->payload['order_ids'][0] ?? null);
            SystemNotification::send($payment->user, 'payment_failed', [], array_filter(['payment_reference' => $payment->reference, 'order_id' => $orderId]));
        }
    }

    /** A captured amount / currency that differs from what we asked for is never auto-confirmed. */
    private function assertAmountMatches(Payment $payment, array $data): void
    {
        $amount = $data['amount'] ?? null;
        $currency = $data['currency'] ?? null;

        $amountMismatch = $amount !== null && abs((float) $amount - $payment->amount) > 0.001;
        $currencyMismatch = $currency !== null && strtoupper((string) $currency) !== strtoupper($payment->currency);

        if ($amountMismatch || $currencyMismatch) {
            $payment->update(['failure_reason' => 'amount_mismatch: '.$amount.' '.$currency]);

            throw new BusinessException(__('api.payments.amount_mismatch'), 'amount_mismatch', 422);
        }
    }
}
