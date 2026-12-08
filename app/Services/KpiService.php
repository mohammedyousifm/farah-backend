<?php

namespace App\Services;

use App\Enums\ComplaintStatus;
use App\Enums\DocumentStatus;
use App\Enums\ProviderStatus;
use App\Enums\RefundStatus;
use App\Enums\RequestStatus;
use App\Enums\SettlementStatus;
use App\Enums\UserType;
use App\Enums\VenueStatus;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\Complaint;
use App\Models\Dispute;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Provider;
use App\Models\ProviderDocument;
use App\Models\Refund;
use App\Models\SectorRequest;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Venue;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Headline numbers for the admin dashboard (date-range aware). */
class KpiService
{
    /** Booking statuses that count as sold play time (paid and not cancelled). */
    public const PLAYABLE = ['confirmed', 'checked_in', 'completed'];

    /**
     * Whole calendar days in the business timezone (the last 30 by default). The dates come back on that
     * clock for display; the queries below compare them with the UTC columns through utc().
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    public static function range(?string $from = null, ?string $to = null): array
    {
        $timezone = AvailabilityService::timezone();
        $start = $from ? Carbon::parse($from, $timezone)->startOfDay() : Carbon::now($timezone)->subDays(29)->startOfDay();
        $end = $to ? Carbon::parse($to, $timezone)->endOfDay() : Carbon::now($timezone)->endOfDay();

        return [$start, $end];
    }

    /**
     * The range as UTC instants, for comparing with timestamp columns (a binding keeps a date's own clock).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function utc(CarbonInterface $from, CarbonInterface $to): array
    {
        return [Carbon::instance($from)->utc(), Carbon::instance($to)->utc()];
    }

    /** SQL for the business-timezone calendar date of a UTC timestamp column. */
    public static function localDate(string $column): string
    {
        // The current offset of the business timezone (Asia/Riyadh keeps +03:00 all year).
        $offset = Carbon::now(AvailabilityService::timezone())->format('P');

        return "DATE(CONVERT_TZ({$column}, '+00:00', '{$offset}'))";
    }

    public function summary(CarbonInterface $from, CarbonInterface $to): array
    {
        [$from, $to] = self::utc($from, $to);
        // One pass over the paid orders of the range. "refunded" is the money given back on the orders counted
        // here: the same figure as the sales report. A payment taken twice or for a slot already gone was never a
        // sale, so returning it is not a "refund rate".
        $paid = Order::whereIn('status', Order::PAID_STATUSES)->where('channel', 'online')->whereBetween('confirmed_at', [$from, $to])
            ->selectRaw('COUNT(*) AS orders, SUM(total) AS gmv, SUM(refunded_amount) AS refunded')
            ->toBase()
            ->first();

        $gmv = (float) ($paid->gmv ?? 0);
        $count = (int) ($paid->orders ?? 0);
        $refunded = (float) ($paid->refunded ?? 0);

        $commission = (float) LedgerEntry::where('account', 'platform')
            ->whereNotIn('order_id', Order::where('channel', 'offline')->select('id')) // counter bookings carry no commission
            ->whereBetween('created_at', [$from, $to])
            ->sum('amount');

        return [
            'gmv' => round($gmv, 2),
            'orders' => $count,
            'aov' => $count ? round($gmv / $count, 2) : 0,
            'commission' => round($commission, 2),
            'refunded' => round($refunded, 2),
            'refund_rate' => $gmv > 0 ? round($refunded / $gmv * 100, 1) : 0,
            'new_customers' => User::where('type', UserType::Customer)->whereBetween('created_at', [$from, $to])->count(),
            'active_providers' => Provider::where('status', ProviderStatus::Approved)->count(),
            'live_venues' => Venue::visible()->count(),
            'bookings_today' => $this->bookingsToday(),
        ];
    }

    /** Paid bookings that start today on the venues' clock (business timezone). Not range-aware. */
    public function bookingsToday(): int
    {
        $day = Carbon::now(AvailabilityService::timezone());

        return Booking::whereIn('status', self::PLAYABLE)
            ->whereBetween('starts_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])
            ->count();
    }

    /** Work-queue counts shown on the dashboard and as navigation badges. */
    public function queue(): array
    {
        // Memoized per request: the sidebar asks for one badge per resource.
        $key = 'farah.kpi.queue';
        if (app()->bound('request') && request()->attributes->has($key)) {
            return request()->attributes->get($key);
        }

        // Nine counts in one round trip (one sub-select per queue) instead of nine queries on every admin page.
        $queues = [
            'providers' => Provider::where('status', ProviderStatus::Pending)->whereNotNull('submitted_at'), // sent for approval, not still being filled
            'documents' => ProviderDocument::where('status', DocumentStatus::Pending),
            // Nothing can be decided on a store while its provider is rejected or suspended: not counted as waiting.
            'venues' => Venue::where('status', VenueStatus::PendingReview)
                ->whereHas('provider', fn ($p) => $p->whereIn('status', [ProviderStatus::Pending, ProviderStatus::Approved])),
            'activities' => Activity::where('review_status', Activity::PENDING)
                ->whereHas('venue.provider', fn ($p) => $p->whereIn('status', [ProviderStatus::Pending, ProviderStatus::Approved])),
            'sector_requests' => SectorRequest::where('status', RequestStatus::Pending),
            'refunds' => Refund::where('status', RefundStatus::Requested),
            'disputes' => Dispute::whereIn('status', ['open', 'under_review']),
            'complaints' => Complaint::whereIn('status', [ComplaintStatus::Open, ComplaintStatus::InProgress]),
            'settlements' => Settlement::where('status', SettlementStatus::PendingApproval),
        ];

        $query = DB::query();
        foreach ($queues as $name => $queue) {
            $query->selectSub($queue->selectRaw('COUNT(*)'), $name);
        }
        $counts = array_map('intval', (array) $query->first());

        if (app()->bound('request')) {
            request()->attributes->set($key, $counts);
        }

        return $counts;
    }

    /** Daily GMV and commission between two dates (days on the business clock). */
    public function salesSeries(CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = Order::whereIn('status', Order::PAID_STATUSES)->where('channel', 'online')
            ->whereBetween('confirmed_at', self::utc($from, $to))
            ->selectRaw(self::localDate('confirmed_at').' as d, SUM(total) as gmv, SUM(commission_amount) as commission, COUNT(*) as orders')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $timezone = AvailabilityService::timezone();
        $labels = $gmv = $commission = $orders = [];
        for ($day = Carbon::instance($from)->setTimezone($timezone)->startOfDay(); $day->lte($to); $day->addDay()) {
            $key = $day->toDateString();
            $labels[] = $day->format('m-d');
            $gmv[] = round((float) ($rows[$key]->gmv ?? 0), 2);
            $commission[] = round((float) ($rows[$key]->commission ?? 0), 2);
            $orders[] = (int) ($rows[$key]->orders ?? 0);
        }

        return compact('labels', 'gmv', 'commission', 'orders');
    }

    /**
     * Sold play time per activity type (sector): bookings of paid orders confirmed in the range.
     * An order can hold bookings of several activity types, so amounts are summed per booking.
     */
    public function ordersBySector(CarbonInterface $from, CarbonInterface $to): array
    {
        $column = app()->getLocale() === 'en' ? 'sectors.name_en' : 'sectors.name_ar';

        $rows = DB::table('bookings')
            ->join('orders', 'orders.id', '=', 'bookings.order_id')
            ->join('activities', 'activities.id', '=', 'bookings.activity_id')
            ->join('sectors', 'sectors.id', '=', 'activities.sector_id')
            ->whereIn('orders.status', Order::PAID_STATUSES)->where('orders.channel', 'online')
            ->whereIn('bookings.status', self::PLAYABLE)
            ->whereBetween('orders.confirmed_at', self::utc($from, $to))
            ->groupBy('sectors.id', $column)
            ->selectRaw("{$column} as label, COUNT(DISTINCT orders.id) as orders, COUNT(*) as bookings, SUM(bookings.total) as gmv")
            ->orderByDesc('gmv')
            ->get();

        return [
            'labels' => $rows->pluck('label')->all(),
            'orders' => $rows->pluck('orders')->map(fn ($v) => (int) $v)->all(),
            'bookings' => $rows->pluck('bookings')->map(fn ($v) => (int) $v)->all(),
            'gmv' => $rows->pluck('gmv')->map(fn ($v) => round((float) $v, 2))->all(),
        ];
    }
}
