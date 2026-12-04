<?php

namespace App\Filament\Provider\Widgets;

use App\Enums\SubscriptionStatus;
use App\Filament\Provider\Pages\MyPlan;
use App\Filament\Provider\Support\ProviderAccess;
use App\Models\Plan;
use App\Services\SubscriptionService;
use Filament\Widgets\Widget;

/**
 * "Upgrade your plan", at the bottom of the dashboard. Plans are not chosen at sign-up: a provider on the free
 * plan (no running paid plan and no request waiting) is offered the upgrade here, one click from "My plan".
 */
class UpgradePlanWidget extends Widget
{
    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.provider.upgrade-plan';

    public static function canView(): bool
    {
        $provider = ProviderAccess::provider();
        if (! $provider || ! MyPlan::canAccess()) {
            return false;
        }

        return Plan::active()->where('is_free', false)->exists()
            && ! app(SubscriptionService::class)->current($provider)
            && ! $provider->subscriptions()->where('status', SubscriptionStatus::Pending)->exists();
    }

    protected function getViewData(): array
    {
        return ['url' => MyPlan::getUrl()];
    }
}
