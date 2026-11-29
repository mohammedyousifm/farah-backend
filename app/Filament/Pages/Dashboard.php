<?php

namespace App\Filament\Pages;

use App\Filament\NavGroup;
use App\Filament\Widgets\ExpiringDocumentsWidget;
use App\Filament\Widgets\KpiStatsWidget;
use App\Filament\Widgets\LatestOrdersWidget;
use App\Filament\Widgets\OrdersBySectorChart;
use App\Filament\Widgets\SalesChart;
use App\Filament\Widgets\WorkQueueWidget;
use App\Support\LocalTime;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static string|\UnitEnum|null $navigationGroup = NavGroup::Home;

    public static function getNavigationLabel(): string
    {
        return __('admin.dashboard.title');
    }

    public function getTitle(): string
    {
        return __('admin.dashboard.title');
    }

    /**
     * Every admin lands here after signing in, so every admin may open it (a role without "dashboard" used to
     * get a bare 403 page with no menu and no way to sign out). What it shows still follows the permissions:
     * figures and charts need "dashboard", and each work-queue card needs its own module.
     */
    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public static function seesFigures(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->can('dashboard.view') || $user?->can('dashboard.manage'));
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            DatePicker::make('from')->label(__('admin.fields.from'))->default(fn () => LocalTime::now()->subDays(29)->toDateString())
                ->live()->maxDate(fn (Get $get) => $get('to'))->visible(fn () => static::seesFigures()),
            DatePicker::make('to')->label(__('admin.fields.to'))->default(fn () => LocalTime::today())
                ->live()->minDate(fn (Get $get) => $get('from'))->visible(fn () => static::seesFigures()),
        ]);
    }

    public function getWidgets(): array
    {
        if (! static::seesFigures()) {
            return [WorkQueueWidget::class];
        }

        return [
            KpiStatsWidget::class,
            WorkQueueWidget::class,
            SalesChart::class,
            OrdersBySectorChart::class,
            LatestOrdersWidget::class,
            ExpiringDocumentsWidget::class,
        ];
    }

    public function getColumns(): int|array
    {
        return ['md' => 2, 'xl' => 2];
    }
}
