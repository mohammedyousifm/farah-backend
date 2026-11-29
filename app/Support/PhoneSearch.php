<?php

namespace App\Support;

use App\Services\OtpService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Searching by a mobile number the way people type it. Numbers are stored as +9665XXXXXXXX, while staff type
 * 05XXXXXXXX (often with Arabic digits ٠٥…, spaces or dashes). The part that is the same in every spelling is
 * the national number without its leading zero (5XXXXXXXX), so that is what the database is asked for.
 *
 *   PhoneSearch::normalize('٠٥٥٢٠٠٠٠٠٨')        → '552000008'   (any search box: phone-like text → that part)
 *   PhoneSearch::normalize('شركة ١٢٣')           → 'شركة 123'    (other text: only the digits are made Latin)
 *   PhoneSearch::where($query, 'phone', $text)   → WHERE phone LIKE '%552000008%'
 */
class PhoneSearch
{
    /** Arabic-Indic and Persian digits → 0-9. */
    public static function latinDigits(string $text): string
    {
        return OtpService::latinDigits($text);
    }

    /**
     * The stored part of a (whole or half-typed) Saudi mobile: "0552000008", "055 200 0008", "+966552000008",
     * "00966552000008", "552000008" and "0552" give "552000008" / "552". Null when the text is not a mobile number.
     */
    public static function core(string $term): ?string
    {
        $digits = preg_replace('/[\s\-().\x{200E}\x{200F}]+/u', '', self::latinDigits(trim($term)));

        if (! preg_match('/^\+?\d{2,15}$/', (string) $digits)) {
            return null;
        }

        $digits = ltrim($digits, '+');
        $digits = preg_replace('/^(?:00966|966|0)(?=5)/', '', $digits);

        return str_starts_with($digits, '5') ? $digits : null;
    }

    /** What to look for when the same box searches names, numbers and phones. */
    public static function normalize(string $term): string
    {
        return self::core($term) ?? self::latinDigits($term);
    }

    /** LIKE pattern ("contains") for a phone column. */
    public static function pattern(string $term): string
    {
        return Like::contains(self::normalize($term));
    }

    /** Adds "phone column contains what was typed, in any spelling" to the query. */
    public static function where(Builder $query, string $column, string $term, string $boolean = 'and'): Builder
    {
        return $query->where($column, 'like', self::pattern($term), $boolean);
    }
}
