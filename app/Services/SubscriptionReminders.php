<?php

namespace App\Services;

use App\Enums\SubscriptionStatus;
use App\Models\ProviderSubscription;
use App\Notifications\SystemNotification;

/** The daily messages about a paid plan: it ends soon, it has ended. Each is sent once per subscription. */
class SubscriptionReminders
{
    public function __construct(private SubscriptionService $subscriptions) {}

    /**
     * Daily: tells each owner, once, that the paid plan ends within $days days, unless a renewal is already
     * waiting or queued after it. Returns how many were told.
     */
    public function remindExpiring(int $days = 3): int
    {
        $count = 0;

        ProviderSubscription::query()
            ->where('status', SubscriptionStatus::Active)
            ->whereNull('expiry_notified_at')
            ->whereBetween('ends_at', [now(), now()->addDays($days)])
            ->with(['plan', 'provider.owner'])
            ->get()
            ->each(function (ProviderSubscription $subscription) use (&$count) {
                $renewed = ProviderSubscription::where('provider_id', $subscription->provider_id)->whereKeyNot($subscription->id)
                    ->where(fn ($q) => $q->where('status', SubscriptionStatus::Pending)
                        ->orWhere(fn ($q) => $q->where('status', SubscriptionStatus::Active)->where('starts_at', '>=', $subscription->ends_at)))
                    ->exists();

                // Claimed first, so two runs never send it twice.
                if (ProviderSubscription::whereKey($subscription->id)->whereNull('expiry_notified_at')->update(['expiry_notified_at' => now()]) === 0 || $renewed) {
                    return;
                }

                if ($owner = $subscription->provider?->owner) {
                    SystemNotification::send($owner, 'subscription_expiring', [
                        'plan' => $subscription->plan->name_ar,
                        'date' => $subscription->ends_at->timezone(config('farah.timezone'))->format('Y-m-d'),
                    ], ['subscription_id' => $subscription->id]);
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Daily: tells each owner, once, that the paid plan has ended and the store is back on the free plan.
     * Skipped when another paid plan took over (a renewal that was queued). Only plans that ended in the
     * last week are announced, so nothing old is dug up.
     */
    public function notifyEnded(): int
    {
        $count = 0;

        ProviderSubscription::query()
            ->where('status', SubscriptionStatus::Active)
            ->whereNull('ended_notified_at')
            ->whereBetween('ends_at', [now()->subDays(7), now()])
            ->with(['plan', 'provider.owner'])
            ->get()
            ->each(function (ProviderSubscription $subscription) use (&$count) {
                if (ProviderSubscription::whereKey($subscription->id)->whereNull('ended_notified_at')->update(['ended_notified_at' => now()]) === 0) {
                    return;
                }
                if (! $subscription->provider || $this->subscriptions->current($subscription->provider) || ! ($owner = $subscription->provider->owner)) {
                    return;
                }

                SystemNotification::send($owner, 'subscription_ended', ['plan' => $subscription->plan->name_ar], ['subscription_id' => $subscription->id]);
                $count++;
            });

        return $count;
    }
}
