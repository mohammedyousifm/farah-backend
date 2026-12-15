<?php

namespace App\Filament\Widgets;

use App\Filament\Support\Brand;
use App\Services\KpiService;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class OrdersBySectorChart extends ChartWidget
{
    /** Figures load with the page; they do not ask the server again every few seconds. */
    protected ?string $pollingInterval = null;

    protected static bool $isLazy = false;

    use InteractsWithPageFilters;

    protected static bool $isDiscovered = false;

    public static function canView(): bool
    {
        $user = auth()->user();

        return (bool) ($user?->can('reports.view') || $user?->can('reports.manage') || $user?->can('orders.manage'));
    }

    protected static ?int $sort = 4;

    protected ?string $maxHeight = '280px';

    public function getHeading(): ?string
    {
        return __('admin.kpi.by_sector');
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    protected function getData(): array
    {
        [$from, $to] = KpiService::range($this->pageFilters['from'] ?? null, $this->pageFilters['to'] ?? null);
        $s = app(KpiService::class)->ordersBySector($from, $to);
        $palette = Brand::CHART;

        return [
            'labels' => $s['labels'],
            'datasets' => [[
                'label' => __('admin.kpi.gmv'),
                'data' => $s['gmv'],
                'backgroundColor' => array_slice(array_merge($palette, $palette), 0, max(1, count($s['gmv']))),
            ]],
        ];
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['position' => 'bottom', 'labels' => ['font' => ['family' => 'Almarai', 'size' => 13], 'usePointStyle' => true, 'padding' => 16]]],
            'scales' => ['x' => ['display' => false], 'y' => ['display' => false]],
        ];
    }
}
