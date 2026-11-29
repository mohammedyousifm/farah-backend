<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The business clock (config farah.timezone, Asia/Riyadh). Moments are stored in UTC; whatever a person reads
 * or types on the dashboards is on this clock. Table columns, detail entries and date-time pickers are switched
 * in one place (AppServiceProvider::showLocalTime); this class is for the few spots that format by hand
 * and for "from / to" day filters, whose days must be calendar days here, not UTC days.
 */
class LocalTime
{
    public static function timezone(): string
    {
        return config('farah.timezone', 'Asia/Riyadh');
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone());
    }

    /** Today's date on the business clock, e.g. the default of a date picker. */
    public static function today(): string
    {
        return self::now()->toDateString();
    }

    /** A stored moment as text on the business clock. */
    public static function format(?DateTimeInterface $at, string $format = 'Y-m-d H:i'): ?string
    {
        return $at ? CarbonImmutable::instance($at)->setTimezone(self::timezone())->format($format) : null;
    }

    /** First instant (UTC) of a calendar day picked on the business clock. */
    public static function startOfDay(DateTimeInterface|string $date): CarbonImmutable
    {
        return CarbonImmutable::parse(is_string($date) ? substr($date, 0, 10) : $date->format('Y-m-d'), self::timezone())->startOfDay()->utc();
    }

    /** Last instant (UTC) of a calendar day picked on the business clock. */
    public static function endOfDay(DateTimeInterface|string $date): CarbonImmutable
    {
        return CarbonImmutable::parse(is_string($date) ? substr($date, 0, 10) : $date->format('Y-m-d'), self::timezone())->endOfDay()->utc();
    }

    /** "From day / to day" filter on a UTC timestamp column, both days inclusive and read on the business clock. */
    public static function whereDays(Builder $query, string $column, mixed $from, mixed $to): Builder
    {
        return $query
            ->when(filled($from), fn (Builder $q) => $q->where($column, '>=', self::startOfDay($from)))
            ->when(filled($to), fn (Builder $q) => $q->where($column, '<=', self::endOfDay($to)));
    }
}
