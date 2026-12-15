<?php

namespace App\Filament\Provider\Pages;

use App\Enums\SubscriptionStatus;
use App\Exceptions\BusinessException;
use App\Filament\Provider\ProviderNavGroup;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\Fmt;
use App\Models\Plan;
use App\Models\ProviderSubscription;
use App\Services\SubscriptionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

/**
 * "My plan", open from sign-up on: the running plan (the free plan when no paid plan runs) with each feature
 * and its end date, the pending request, and the plans the provider can move to. Asking for a paid plan only
 * sends a request; the platform activates it once paid and the provider is approved.
 */
class MyPlan extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = ProviderNavGroup::Account;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'my-plan';

    protected string $view = 'filament.provider.my-plan';

    public static function canAccess(): bool
    {
        return ProviderAccess::canView('plans', 'finance.view');
    }

    public static function canRequest(): bool
    {
        return ProviderAccess::canManage('plans', 'profile.manage');
    }

    public static function getNavigationLabel(): string
    {
        return __('provider.plans.title');
    }

    public function getTitle(): string
    {
        return __('provider.plans.title');
    }

    protected function getViewData(): array
    {
        $provider = ProviderAccess::provider();
        $subscriptions = app(SubscriptionService::class);

        return [
            'current' => $subscriptions->current($provider),
            'freePlan' => Plan::free(),
            'pending' => $provider->subscriptions()->where('status', SubscriptionStatus::Pending)->with('plan')->latest('id')->first(),
            'plans' => Plan::active()->with('items')->orderByDesc('is_free')->orderBy('sort_order')->orderBy('price')->get(),
            'onboarding' => ProviderAccess::onboarding(),
            'history' => $provider->subscriptions()->with('plan')->latest('id')->limit(10)->get(),
            'upcoming' => $subscriptions->queued($provider)->first(),
            // The paid plan that ended most recently (last 30 days), shown while the store is on the free plan.
            'ended' => $provider->subscriptions()->where('status', SubscriptionStatus::Active)
                ->whereBetween('ends_at', [now()->subDays(30), now()])->with('plan')->latest('ends_at')->first(),
            'canRequest' => static::canRequest(),
            'approved' => $provider->isApproved(),
        ];
    }

    public function requestAction(): Action
    {
        return Action::make('request')
            ->label(fn (array $arguments) => __(($arguments['renew'] ?? false) ? 'provider.plans.renew' : 'provider.plans.choose'))
            ->icon('heroicon-o-arrow-up-circle')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments) => __('provider.plans.confirm_heading', ['plan' => Plan::find($arguments['plan'] ?? 0)?->tr('name')]))
            // The text fits the situation: a running paid plan is named with its end date, and the new plan is
            // said to start after it (no paid day is lost); an approved store is not told to wait for approval.
            ->modalDescription(function (array $arguments) {
                $provider = ProviderAccess::provider();
                $subscriptions = app(SubscriptionService::class);
                $plan = Plan::find($arguments['plan'] ?? 0);
                // The amount and the period first, and that sending the request charges nothing.
                $base = ($plan ? __('provider.plans.confirm_price', ['price' => Fmt::sar($plan->price), 'days' => $plan->duration_days]).' ' : '')
                    .__($provider->isApproved() ? 'provider.plans.confirm_approved' : 'provider.plans.confirm_body');
                $last = $subscriptions->nextStart($provider);

                if (! $last || ! $plan) {
                    return $base;
                }

                $running = $subscriptions->current($provider) ?? $subscriptions->queued($provider)->first();

                return __('provider.plans.confirm_running', [
                    'current' => $running?->plan?->tr('name') ?? '',
                    'plan' => $plan->tr('name'),
                    'date' => $last->copy()->timezone(config('farah.timezone'))->format('Y-m-d'),
                    'days' => $plan->duration_days,
                ]).' '.$base;
            })
            ->visible(fn () => static::canRequest())
            ->action(function (array $arguments) {
                try {
                    app(SubscriptionService::class)->request(ProviderAccess::provider(), Plan::active()->findOrFail($arguments['plan'] ?? 0), auth()->user());
                    Notification::make()->success()->title(__('provider.plans.requested'))->send();
                } catch (BusinessException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                }
            });
    }

    /** Pays the waiting plan online (after approval): opens the gateway's checkout page. */
    public function payAction(): Action
    {
        return Action::make('pay')
            ->label(__('provider.plans.pay_now'))
            ->icon('heroicon-o-credit-card')
            ->visible(fn () => static::canRequest() && ProviderAccess::provider()->isApproved())
            ->action(function () {
                $pending = ProviderAccess::provider()->subscriptions()->where('status', SubscriptionStatus::Pending)->latest('id')->first();
                try {
                    $payment = app(SubscriptionService::class)->checkout($pending ?? throw new BusinessException(__('api.plans.not_payable')), auth()->user(), static::getUrl());

                    return redirect()->away($payment->checkout_url);
                } catch (BusinessException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                }
            });
    }

    public function cancelRequestAction(): Action
    {
        return Action::make('cancelRequest')
            ->label(__('provider.plans.cancel_request'))
            ->color('gray')->size('sm')
            ->requiresConfirmation()
            ->visible(fn () => static::canRequest())
            ->action(function () {
                $pending = ProviderAccess::provider()->subscriptions()->where('status', SubscriptionStatus::Pending)->first();
                if ($pending) {
                    app(SubscriptionService::class)->cancel($pending, auth()->user());
                }
                Notification::make()->success()->title(__('provider.plans.request_cancelled'))->send();
            });
    }

    /** @return Collection<int, array{label: string, detail: ?string, ends: string, running: bool}> */
    public static function featureRows(ProviderSubscription $subscription): Collection
    {
        $tz = config('farah.timezone');

        return $subscription->features->map(fn ($f) => [
            'label' => $f->feature->getLabel(),
            'detail' => $f->value ? __('provider.plans.up_to', ['count' => $f->value]) : null,
            'ends' => $f->ends_at->timezone($tz)->format('Y-m-d'),
            'running' => $f->isRunning(),
        ]);
    }
}
