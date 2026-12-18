<?php

namespace App\Filament\Provider\Pages;

use App\Exceptions\BusinessException;
use App\Filament\Provider\ProviderNavGroup;
use App\Filament\Provider\Support\ProviderAccess;
use App\Filament\Support\Fmt;
use App\Models\Plan;
use App\Services\SubscriptionInvoiceService;
use App\Services\SubscriptionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;

/**
 * "My plan", open from sign-up on: one line with the running plan (the free plan when no paid plan runs), then
 * the plans side by side. Choosing one shows what will be charged (the price, the VAT, the total), then opens the
 * payment page, and the payment starts it.
 */
class MyPlan extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = ProviderNavGroup::Venues;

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
            'vatRate' => SubscriptionInvoiceService::amounts(0)['vat_rate'],
        ];
    }

    /** Choose a plan, see the amount with its VAT, then the gateway's payment page. The plan starts once paid. */
    public function buyAction(): Action
    {
        return Action::make('buy')
            ->label(fn (array $arguments) => __(($arguments['renew'] ?? false) ? 'provider.plans.renew' : 'provider.plans.buy'))
            ->icon('heroicon-o-credit-card')
            ->size('lg')
            ->extraAttributes(['class' => 'farah-plan-buy'])
            ->visible(fn () => static::canRequest())
            ->disabled(fn () => ! ProviderAccess::provider()->isApproved())
            ->modalHeading(__('provider.plans.checkout_title'))
            ->modalWidth(Width::Large)
            ->modalContent(function (array $arguments) {
                $plan = Plan::active()->with('items')->findOrFail($arguments['plan'] ?? 0);

                return view('filament.provider.plan-checkout', [
                    'plan' => $plan,
                    'amounts' => SubscriptionInvoiceService::amounts($plan->price),
                    'startsAt' => app(SubscriptionService::class)->nextStart(ProviderAccess::provider()),
                ]);
            })
            ->modalSubmitActionLabel(fn (array $arguments) => __('provider.plans.checkout_pay', [
                'amount' => Fmt::sar(SubscriptionInvoiceService::amounts((float) Plan::active()->whereKey($arguments['plan'] ?? 0)->value('price'))['total']),
            ]))
            ->action(function (array $arguments) {
                try {
                    $plan = Plan::active()->findOrFail($arguments['plan'] ?? 0);
                    // The price was changed while the window was open: nobody is charged an amount they did not see.
                    if (isset($arguments['price']) && abs((float) $arguments['price'] - $plan->price) > 0.001) {
                        Notification::make()->warning()->title(__('provider.plans.price_changed'))->send();

                        return null;
                    }
                    $payment = app(SubscriptionService::class)->buy(ProviderAccess::provider(), $plan, auth()->user(), static::getUrl());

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
