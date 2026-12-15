<?php

namespace App\Support;

use App\Services\OtpService;

/**
 * Builds LIKE patterns from text people type. "%" and "_" mean "anything" to the database, so a search
 * for "50%" or "a_b" must have them escaped, or it matches rows it should not (and "%%%" scans everything).
 */
class Like
{
    /** A pattern matching rows that contain the text anywhere. */
    public static function contains(?string $term): string
    {
        return '%'.self::escape((string) $term).'%';
    }

    /**
     * What a person typed in a search box, in the form it is stored: Arabic digits become 0-9, and a local
     * mobile (05XXXXXXXX) loses its leading zero so it matches the stored +9665XXXXXXXX.
     */
    public static function typed(?string $term): string
    {
        $term = trim(OtpService::latinDigits((string) $term));
        $compact = preg_replace('/[\s-]/', '', $term) ?? '';

        return preg_match('/^0(5\d{2,8})$/', $compact, $m) ? $m[1] : $term;
    }

    public static function escape(string $term): string
    {
        return addcslashes($term, '\\%_');
    }
}
