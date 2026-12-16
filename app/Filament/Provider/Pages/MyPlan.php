<?php

namespace App\Filament\Provider\Pages;

use App\Exceptions\BusinessException;
use App\Filament\Provider\ProviderNavGroup;
use App\Filament\Provider\Support\ProviderAccess;
use App\Models\Plan;
use App\Services\SubscriptionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * "My plan", open from sign-up on: one line with the running plan (the free plan when no paid plan runs), then
 * the plans side by side. Choosing one opens the payment page, and the payment starts it.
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
            'plans' => Plan::active()->with('items')->orderByDesc('is_free')->orderBy('sort_order')->orderBy('price')->get(),
            // Plans that really ran, not choices left unpaid.
            'history' => $provider->subscriptions()->whereNotNull('starts_at')->with('plan')->latest('id')->limit(10)->get(),
            'upcoming' => $subscriptions->queued($provider)->first(),
            'canRequest' => static::canRequest(),
            'approved' => $provider->isApproved(),
        ];
    }

    /** Choose a plan and go straight to the gateway's payment page. The plan starts by itself once paid. */
    public function buyAction(): Action
    {
        return Action::make('buy')
            ->label(fn (array $arguments) => __(($arguments['renew'] ?? false) ? 'provider.plans.renew' : 'provider.plans.buy'))
            ->icon('heroicon-o-credit-card')
            ->size('lg')
            ->extraAttributes(['class' => 'farah-plan-buy'])
            ->visible(fn () => static::canRequest())
            ->disabled(fn () => ! ProviderAccess::provider()->isApproved())
            ->action(function (array $arguments) {
                try {
                    $payment = app(SubscriptionService::class)->buy(ProviderAccess::provider(), Plan::active()->findOrFail($arguments['plan'] ?? 0), auth()->user(), static::getUrl());

                    return redirect()->away($payment->checkout_url);
                } catch (BusinessException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                } catch (\Throwable $e) {
                    // The gateway did not answer: nothing was charged, the provider can try again.
                    report($e);
                    Notification::make()->danger()->title(__('provider.plans.pay_failed'))->send();
                }
            });
    }
}
