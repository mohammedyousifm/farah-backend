<?php

namespace Tests\Feature\Provider;

use Filament\Facades\Filament;

class SidebarOrderTest extends ProviderPanelTestCase
{
    public function test_daily_work_comes_first_and_the_records_and_team_last(): void
    {
        $this->asOwner();
        $menu = collect(Filament::getNavigation())->map(fn ($group) => [
            $group->getLabel(), collect($group->getItems())->map(fn ($item) => $item->getLabel())->values()->all(),
        ])->values()->all();

        $this->assertSame([
            [null, ['الرئيسية']],
            ['العمل اليومي', ['الحجوزات', 'المدفوعات', 'جدول الحجوزات', 'تسجيل الحضور', 'التسويات', 'التقييمات']],
            ['المتجر', ['بيانات المنشأة', 'المتجر', 'الأنشطة والألعاب', 'باقتي']],
            ['المالية', ['كشف الحساب']],
            ['السجلات والفريق', ['السجل والمستندات', 'طلبات أنواع الأنشطة', 'فريق العمل']],
        ], $menu);
    }
}
