<?php

namespace App\Rules;

use App\Services\OtpService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A Saudi VAT registration number: 15 digits starting with 3 (Arabic digits are read as 0-9), not a filler. */
class VatNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) && ! is_int($value)) {
            return;
        }
        $number = preg_replace('/\D/', '', OtpService::latinDigits((string) $value)) ?? '';

        if ($number !== '' && (! preg_match('/^3\d{14}$/', $number) || preg_match('/^(\d)\1{14}$/', $number))) {
            $fail(__('store.validation.vat_format'));
        }
    }
}
