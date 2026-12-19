<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Short references people read out and type: an order is eight digits (48213907), the others a prefix and six
 * (RF-482139, STL-482139, CMP-482139, DSP-482139). They are drawn at random, never counted up, so a number tells
 * nothing about how many came before it and the next one cannot be guessed. Nothing is protected by them: every
 * record is still checked against the account that asks for it.
 *
 * Numbers issued before 2026-12-19 keep their older, longer form (ORD-260928-7KQ2M).
 */
class DocNumber
{
    public static function make(string $prefix, string $table, string $column = 'number'): string
    {
        do {
            $number = $prefix === 'ORD'
                ? (string) random_int(10_000_000, 99_999_999)
                : $prefix.'-'.random_int(100_000, 999_999);
        } while (DB::table($table)->where($column, $number)->exists());

        return $number;
    }

    /**
     * Booking code, shown under the customer's QR and typed at the counter: 8 characters without the look-alikes
     * (0/O, 1/I). This one is a secret, since knowing it checks the booking in: 32^8 codes, about a million million.
     */
    public static function bookingCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (DB::table('bookings')->where('code', $code)->exists());

        return $code;
    }
}
