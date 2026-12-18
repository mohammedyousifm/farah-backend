<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\PlanFeature;
use App\Enums\ProviderStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessException;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanItem;
use App\Models\Provider;
use App\Models\ProviderSubscription;
use App\Models\Setting;
use App\Models\SubscriptionFeature;
use App\Models\User;
use App\Notifications\SystemNotification;
use App\Services\Integrations\Contracts\PaymentGateway;
use App\Services\Integrations\IntegrationLogger;
use App\Support\AdminNotifier;
use App\Support\Once;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Provider plans. Every provider is on the free plan (Plan::free()) until a paid plan runs. An approved provider
 * chooses a paid plan and pays it online (buy): the gateway's confirmation starts it, no admin is involved. An
 * admin can also give a plan directly (assign), e.g. after a bank transfer. On activation the plan's features are
 * copied to subscription_features, each with its own end date, so a feature can stop before the subscription
 * does. Everything that depends on a feature asks has() here: hiding a button in a dashboard is never the check.
 */
class SubscriptionService
{
    public function request(Provider $provider, Plan $plan, ?User $by): ProviderSubscription
    {
        if (! in_array($provider->status, [ProviderStatus::Pending, ProviderStatus::Approved], true)) {
            throw new BusinessException(__('api.plans.provider_not_allowed'), 'provider_not_allowed', 403);
        }
        if (! $plan->is_active) {
            throw new BusinessException(__('api.plans.plan_inactive'), 'plan_inactive');
        }
        if ($plan->is_free) {
            throw new BusinessException(__('api.plans.free_is_automatic'), 'free_plan');
        }
        if ($provider->subscriptions()->where('status', SubscriptionStatus::Pending)->exists()) {
            throw new BusinessException(__('api.plans.already_pending'), 'subscription_pending');
        }
        // One plan may wait behind the running one, not a pile of them.
        if ($queued = $this->queued($provider)->first()) {
            throw new BusinessException(__('api.plans.already_queued', [
                'plan' => $queued->plan->name_ar,
                'date' => $queued->starts_at->timezone(config('farah.timezone'))->format('Y-m-d'),
            ]), 'subscription_queued');
        }

        // Nobody is told: it is only a plan waiting to be paid, and the payment starts it.
        return $provider->subscriptions()->create([
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Pending,
            'price' => $plan->price,
            'duration_days' => $plan->duration_days,
            'requested_by' => $by?->id,
        ]);
    }

    /**
     * Choose a plan and pay it, in one step: returns the gateway's checkout. A choice left unpaid earlier is
     * taken up again when it is the same plan at the same price, otherwise it is closed and replaced.
     */
    public function buy(Provider $provider, Plan $plan, User $by, ?string $returnUrl = null): Payment
    {
        if (! $provider->isApproved()) {
            throw new BusinessException(__('api.plans.pay_after_approval'), 'provider_not_approved');
        }

        $subscription = DB::transaction(function () use ($provider, $plan, $by) {
            // Locked, so two taps at the same moment never make two choices.
            Provider::whereKey($provider->id)->lockForUpdate()->first();
            $waiting = $provider->subscriptions()->where('status', SubscriptionStatus::Pending)->latest('id')->get();

            // Its money may be in already, with only the start missing (finished by PaymentService::finishPaid).
            if ($waiting->contains(fn (ProviderSubscription $s) => Payment::where('status', PaymentStatus::Paid)->where('payload->subscription_id', $s->id)->exists())) {
                throw new BusinessException(__('api.plans.paid_elsewhere'), 'subscription_paid');
            }

            $same = $plan->is_active
                ? $waiting->first(fn (ProviderSubscription $s) => $s->plan_id === $plan->id && $s->duration_days === $plan->duration_days && abs($s->price - $plan->price) < 0.001)
                : null;
            $waiting->reject(fn (ProviderSubscription $s) => $same && $s->is($same))->each(fn (ProviderSubscription $s) => $this->cancel($s, $by));

            return $same ?? $this->request($provider, $plan, $by);
        });

        return $this->checkout($subscription, $by, $returnUrl);
    }

    /** An admin gives a plan straight away (paid outside the platform, a gift, a trial). */
    public function assign(Provider $provider, Plan $plan, User $by, ?string $paymentReference = null): ProviderSubscription
    {
        $subscription = $provider->subscriptions()->create([
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Pending,
            'price' => $plan->price,
            'duration_days' => $plan->duration_days,
            'requested_by' => $by->id,
        ]);
        $this->activate($subscription, $by, $paymentReference);

        return $subscription->fresh();
    }

    /**
     * Online payment of a pending paid plan, once the provider is approved. The amount is the price stored on
     * the request (set by the server from the plan, never sent by the browser) plus VAT. Activation happens only when
     * the gateway's signed webhook says "paid" (PaymentService::markPaid → activateFromPayment); a failed,
     * cancelled or abandoned checkout changes nothing.
     *
     * One payable checkout per request at a time: pressing "pay" again gives back the page that is still open,
     * and a page that can no longer be used is closed before a new one is made (a plan is never paid twice).
     */
    public function checkout(ProviderSubscription $subscription, User $by, ?string $returnUrl = null): Payment
    {
        if (! $subscription->provider->isApproved()) {
            throw new BusinessException(__('api.plans.pay_after_approval'), 'provider_not_approved');
        }

        return DB::transaction(function () use ($subscription, $by, $returnUrl) {
            $subscription = ProviderSubscription::whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            if ($subscription->status !== SubscriptionStatus::Pending || $subscription->price <= 0) {
                throw new BusinessException(__('api.plans.not_payable'), 'subscription_not_payable');
            }

            // The plan's price is without VAT: the tax is added here, and noted on the payment for its invoice.
            $amounts = SubscriptionInvoiceService::amounts($subscription->price);
            $amount = $amounts['total'];
            $open = $this->openCheckouts($subscription);
            $reusable = $open->first(fn (Payment $p) => $p->checkout_url
                && abs($p->amount - $amount) < 0.001
                && $p->created_at->gt(now()->subMinutes((int) Setting::get('order_payment_timeout_minutes'))));

            app(PaymentService::class)->void($open->reject(fn (Payment $p) => $reusable && $p->is($reusable)), PaymentService::VOID_SUPERSEDED);

            if ($reusable) {
                return $reusable;
            }

            $payment = Payment::create([
                'reference' => (string) Str::uuid(),
                'user_id' => $by->id,
                'amount' => $amount,
                'currency' => config('farah.currency'),
                'gateway' => config('farah.integrations.payment.driver'),
                'status' => PaymentStatus::Initiated,
                'payload' => ['subscription_id' => $subscription->id, 'return_url' => $returnUrl, 'net' => $amounts['net'], 'vat_rate' => $amounts['vat_rate']],
            ]);

            $checkout = IntegrationLogger::call('payment', 'create_checkout', ['reference' => $payment->reference, 'amount' => $payment->amount],
                fn () => app(PaymentGateway::class)->createCheckout($payment, ['subscription' => $subscription->id, 'return_url' => $returnUrl]));

            $payment->update(['gateway_payment_id' => $checkout['id'], 'checkout_url' => $checkout['checkout_url']]);

            return $payment;
        });
    }

    /** Checkout pages still waiting for this plan request. */
    private function openCheckouts(ProviderSubscription $subscription)
    {
        return Payment::where('status', PaymentStatus::Initiated)
            ->where('payload->subscription_id', $subscription->id)
            ->lockForUpdate()
            ->get();
    }

    /**
     * The gateway confirmed a plan payment. Starts the plan with the payment reference on it. If the request is
     * no longer waiting (already paid through another page, withdrawn, rejected, the store suspended meanwhile)
     * the money is never kept: it goes straight back through the gateway and both the provider and the finance
     * team are told. Only when the gateway refuses the return is finance asked to refund it by hand.
     */
    public function activateFromPayment(Payment $payment): void
    {
        $subscription = ProviderSubscription::find($payment->payload['subscription_id'] ?? 0);

        try {
            if (! $subscription || $subscription->status !== SubscriptionStatus::Pending) {
                throw new BusinessException('subscription_not_pending', 'subscription_not_pending');
            }
            $this->activate($subscription, null, $payment->reference);
        } catch (BusinessException $e) {
            $returned = $this->returnPayment($payment);

            AdminNotifier::send(['finance'], $returned ? 'subscription_payment_returned' : 'subscription_payment_unmatched', [
                'reference' => $payment->reference,
                'amount' => number_format((float) $payment->amount, 2),
            ], ['payment_reference' => $payment->reference, 'subscription_id' => $subscription?->id]);

            if ($returned && $payment->user) {
                SystemNotification::send($payment->user, 'plan_payment_returned', ['amount' => number_format((float) $payment->amount, 2)], ['subscription_id' => $subscription?->id]);
            }

            return;
        }

        // The invoice and its e-mail. The plan runs whatever happens here; a missed one is issued by the scheduler.
        try {
            app(SubscriptionInvoiceService::class)->issue($payment);
        } catch (\Throwable $e) {
            report($e);
        }

        // Nothing for the team to do, the plan already runs: they are told a store paid.
        AdminNotifier::send(['finance'], 'subscription_paid', [
            'provider' => $subscription->provider->name_ar,
            'plan' => $subscription->plan->name_ar,
            'amount' => number_format((float) $payment->amount, 2),
            'date' => $subscription->fresh()->ends_at->timezone(config('farah.timezone'))->format('Y-m-d'),
        ], ['subscription_id' => $subscription->id]);
    }

    /** Gives a captured plan payment back in full, once. False when the gateway did not accept the return. */
    private function returnPayment(Payment $payment): bool
    {
        return DB::transaction(function () use ($payment) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === PaymentStatus::Refunded) {
                return true;
            }
            if ($locked->status !== PaymentStatus::Paid) {
                return false;
            }

            try {
                $result = IntegrationLogger::call('payment', 'refund', ['reference' => $locked->reference, 'amount' => $locked->amount],
                    fn () => app(PaymentGateway::class)->refund($locked, $locked->amount, 'plan request no longer waiting for payment'));
            } catch (\Throwable) {
                $result = null;
            }

            if (($result['status'] ?? null) !== 'succeeded') {
                return false;
            }

            $locked->update([
                'status' => PaymentStatus::Refunded,
                'refunded_amount' => $locked->amount,
                'payload' => ($locked->payload ?? []) + ['returned' => ['gateway_refund_id' => $result['id'] ?? null, 'at' => now()->toIso8601String()]],
            ]);

            return true;
        });
    }

    /**
     * Starts the subscription. A paid day is never lost: while another paid plan is running (the same plan or
     * a different one) the new subscription is queued and starts the moment the last one ends; otherwise it
     * starts now. An admin who wants the new plan at once stops the running one first. $by is null when the
     * gateway's confirmation started it.
     */
    public function activate(ProviderSubscription $subscription, ?User $by, ?string $paymentReference = null): void
    {
        // A plan's days count from the moment the store can use them: approve the provider first.
        if (! $subscription->provider->isApproved()) {
            throw new BusinessException(__('api.plans.approve_provider_first'), 'provider_not_approved');
        }
        if ($subscription->status !== SubscriptionStatus::Pending || ! Once::first($subscription, 'status', SubscriptionStatus::Active)) {
            return;
        }

        DB::transaction(function () use ($subscription, $by, $paymentReference) {
            // The provider row is locked so two activations at the same moment queue one after the other.
            Provider::withTrashed()->whereKey($subscription->provider_id)->lockForUpdate()->first();

            $lastEnd = ProviderSubscription::where('provider_id', $subscription->provider_id)
                ->where('status', SubscriptionStatus::Active)
                ->where('ends_at', '>', now())
                ->whereKeyNot($subscription->id)
                ->max('ends_at');

            $starts = $lastEnd ? Carbon::parse($lastEnd) : now();
            $ends = $starts->copy()->addDays($subscription->duration_days);

            $subscription->update([
                'status' => SubscriptionStatus::Active,
                'starts_at' => $starts,
                'ends_at' => $ends,
                'payment_reference' => $paymentReference,
                'decided_by' => $by?->id,
                'decided_at' => now(),
            ]);

            foreach ($subscription->plan->items as $item) {
                $featureEnds = $item->days ? $starts->copy()->addDays($item->days) : $ends;

                $subscription->features()->create([
                    'provider_id' => $subscription->provider_id,
                    'feature' => $item->feature,
                    'value' => $item->feature->hasValue() ? $item->value : null,
                    'starts_at' => $starts,
                    'ends_at' => $featureEnds->min($ends),
                ]);
            }

            // Any checkout page still open for this request can no longer take money.
            app(PaymentService::class)->void($this->openCheckouts($subscription), PaymentService::VOID_ALREADY_PAID);
        });

        $subscription->refresh();
        $tz = config('farah.timezone');

        if ($subscription->starts_at->isFuture()) {
            SystemNotification::send($subscription->provider->owner, 'subscription_queued', [
                'plan' => $subscription->plan->name_ar,
                'from' => $subscription->starts_at->timezone($tz)->format('Y-m-d'),
                'date' => $subscription->ends_at->timezone($tz)->format('Y-m-d'),
            ], ['subscription_id' => $subscription->id]);

            return;
        }

        SystemNotification::send($subscription->provider->owner, 'subscription_activated', [
            'plan' => $subscription->plan->name_ar,
            'date' => $subscription->ends_at->timezone(config('farah.timezone'))->format('Y-m-d'),
        ], ['subscription_id' => $subscription->id]);
    }

    /**
     * The provider withdraws its own request, or an admin stops a request, a running subscription or one that
     * is queued to start later. With $withQueued the subscriptions waiting behind it are stopped too, so a
     * stopped plan does not come back by itself next month.
     */
    public function cancel(ProviderSubscription $subscription, ?User $by = null, ?string $reason = null, bool $withQueued = false): void
    {
        if (! in_array($subscription->status, [SubscriptionStatus::Pending, SubscriptionStatus::Active], true)
            || ! Once::first($subscription, 'status', SubscriptionStatus::Cancelled)) {
            return;
        }

        $wasActive = $subscription->status === SubscriptionStatus::Active;
        DB::transaction(function () use ($subscription, $reason, $by, $withQueued, $wasActive) {
            if ($wasActive && $withQueued) {
                $this->queued($subscription->provider)->whereKeyNot($subscription->id)->get()
                    ->each(fn (ProviderSubscription $later) => $this->close($later, $reason, $by));
            }
            $this->close($subscription, $reason, $by);
            // A request that is withdrawn must not stay payable through a checkout page opened earlier.
            app(PaymentService::class)->void($this->openCheckouts($subscription), PaymentService::VOID_SUPERSEDED);
        });

        if ($wasActive && $by?->type === UserType::Admin) {
            SystemNotification::send($subscription->provider->owner, 'subscription_cancelled', ['plan' => $subscription->plan->name_ar, 'reason' => $reason ?? '-'], ['subscription_id' => $subscription->id]);
        }
    }

    /** Daily: see SubscriptionReminders::remindExpiring(). Returns how many owners were told. */
    public function remindExpiring(int $days = 3): int
    {
        return app(SubscriptionReminders::class)->remindExpiring($days);
    }

    /** Daily: see SubscriptionReminders::notifyEnded(). Returns how many owners were told. */
    public function notifyEnded(): int
    {
        return app(SubscriptionReminders::class)->notifyEnded();
    }

    /** Paid subscriptions already activated that start later (they wait for the running one to end). */
    public function queued(Provider $provider)
    {
        return $provider->subscriptions()
            ->where('status', SubscriptionStatus::Active)
            ->where('starts_at', '>', now())
            ->with('plan')
            ->orderBy('starts_at');
    }

    /** When a plan activated now would start: the end of the last paid period still ahead, or null for "now". */
    public function nextStart(Provider $provider): ?Carbon
    {
        $end = $provider->subscriptions()->where('status', SubscriptionStatus::Active)->where('ends_at', '>', now())->max('ends_at');

        return $end ? Carbon::parse($end) : null;
    }

    /** The running subscription (active and inside its dates), if any. */
    public function current(Provider $provider): ?ProviderSubscription
    {
        return $provider->subscriptions()
            ->where('status', SubscriptionStatus::Active)
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now())
            ->with(['plan', 'features'])
            ->latest('starts_at')
            ->first();
    }

    /**
     * Does the provider hold this feature right now? Through the free plan, which everyone is on, or through a
     * paid plan's feature, checked on its dates so it stops by itself.
     */
    public function has(Provider|int $provider, PlanFeature $feature): bool
    {
        return (bool) $this->freeItem($feature)
            || $this->running($provider instanceof Provider ? $provider->id : $provider, $feature)->exists();
    }

    /** The free plan's row for this feature, if the free plan includes it (memoized per request). */
    public function freeItem(PlanFeature $feature): ?PlanItem
    {
        return once(fn () => Plan::free())?->items->first(fn (PlanItem $item) => $item->feature === $feature);
    }

    /**
     * Providers holding the feature through a paid plan right now, for ordering lists (memoized per request).
     * When the free plan has it too, everyone does and nobody goes first: the list is empty.
     *
     * @return array<int, int>
     */
    public function providerIdsWith(PlanFeature $feature): array
    {
        if ($this->freeItem($feature)) {
            return [];
        }

        return once(fn () => SubscriptionFeature::query()
            ->where('feature', $feature)
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now())
            ->whereHas('subscription', fn ($q) => $q->where('status', SubscriptionStatus::Active))
            ->distinct()
            ->pluck('provider_id')
            ->map(fn ($id) => (int) $id)
            ->all());
    }

    /**
     * Who comes first in the app's search and activity lists: "top of search" (premium), then "search
     * optimisation" (professional). Everyone else follows.
     *
     * @return array<int, array<int, int>>
     */
    public function searchTiers(): array
    {
        return [$this->providerIdsWith(PlanFeature::SearchBoost), $this->providerIdsWith(PlanFeature::Seo)];
    }

    /**
     * Who comes first in the home page's "featured" rows: the stores that pay for them, premium before
     * professional.
     *
     * @return array<int, array<int, int>>
     */
    public function homeTiers(): array
    {
        $paying = $this->providerIdsWith(PlanFeature::HomeFeatured);

        return [array_values(array_intersect($paying, $this->providerIdsWith(PlanFeature::HomeSlider))), $paying];
    }

    private function running(int $providerId, PlanFeature $feature)
    {
        return SubscriptionFeature::query()
            ->where('provider_id', $providerId)
            ->where('feature', $feature)
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now())
            ->whereHas('subscription', fn ($q) => $q->where('status', SubscriptionStatus::Active));
    }

    /** Cancelled: its features stop now (they keep their history for reports). */
    private function close(ProviderSubscription $subscription, ?string $reason = null, ?User $by = null): void
    {
        // A subscription stopped before it began keeps start = end = now, so it never reads as a period used.
        $subscription->features()->where('starts_at', '>', now())->update(['starts_at' => now()]);
        $subscription->features()->where('ends_at', '>', now())->update(['ends_at' => now()]);
        $subscription->update(array_filter([
            'status' => SubscriptionStatus::Cancelled,
            'starts_at' => $subscription->starts_at?->gt(now()) ? now() : $subscription->starts_at,
            'ends_at' => $subscription->ends_at?->gt(now()) ? now() : $subscription->ends_at,
            'note' => $reason,
            'decided_by' => $by?->id,
            'decided_at' => $by ? now() : null,
        ], fn ($v) => $v !== null));
    }
}
