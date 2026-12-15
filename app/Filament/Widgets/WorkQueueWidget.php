<?php

namespace App\Filament\Widgets;

use App\Enums\SubscriptionStatus;
use App\Models\ProviderSubscription;
use App\Services\KpiService;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Items waiting for an admin decision; each card links to its work-queue. */
class WorkQueueWidget extends StatsOverviewWidget
{
    /** Figures load with the page; they do not ask the server again every few seconds. */
    protected ?string $pollingInterval = null;

    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected function getHeading(): ?string
    {
        return __('admin.kpi.work_queue');
    }

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $q = app(KpiService::class)->queue();
        $q['subscriptions'] = ProviderSubscription::where('status', SubscriptionStatus::Pending)->count();

        // [link, icon, module]. Each link opens the list already narrowed to what the card counts
        // (a status tab, or Filament's `filters[...]` query key). A card shows only to someone who may open its page.
        $cards = [
            'providers' => ['providers?tab=pending', 'heroicon-o-building-storefront', 'providers'],
            'documents' => ['provider-documents', 'heroicon-o-document-check', 'documents'],
            'venues' => ['providers?tab=store_review', 'heroicon-o-building-storefront', 'providers'],
            'activities' => ['venues?tab=all&filters[pending_activities][isActive]=1', 'heroicon-o-puzzle-piece', 'venues'],
            'sector_requests' => ['sector-requests', 'heroicon-o-squares-plus', 'sectors'],
            'subscriptions' => ['subscriptions?filters[status][value]=pending', 'heroicon-o-rectangle-stack', 'plans'],
            'refunds' => ['refunds', 'heroicon-o-arrow-uturn-left', 'refunds'],
            'complaints' => ['complaints', 'heroicon-o-chat-bubble-left-right', 'complaints'],
            'settlements' => ['settlements?tab=pending_approval', 'heroicon-o-building-library', 'settlements'],
        ];
        $user = auth()->user();
        $cards = array_filter($cards, fn (array $c) => $user?->can("{$c[2]}.view") || $user?->can("{$c[2]}.manage"));
        // "/admin/..." locally, "/..." when the dashboard has its own host (ADMIN_DOMAIN).
        $base = trim(Filament::getPanel('admin')->getPath(), '/');

        return collect($cards)->map(fn ($c, $key) => Stat::make(__("admin.queue.{$key}"), (string) $q[$key])
            ->icon($c[1])
            ->color($q[$key] > 0 ? 'warning' : 'gray')
            ->url(url(ltrim("{$base}/{$c[0]}", '/'))))->values()->all();
    }
}
