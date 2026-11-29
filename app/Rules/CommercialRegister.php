<?php

namespace App\Rules;

use App\Enums\ProviderStatus;
use App\Models\Provider;
use App\Services\OtpService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A commercial register number: 10 digits (Arabic digits are read as 0-9), not a filler such as 0000000000,
 * and not already used by another business on the platform. A rejected or deleted registration does not hold
 * the number, so the same business can apply again.
 */
class CommercialRegister implements ValidationRule
{
    public function __construct(private ?int $ignoreProviderId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) && ! is_int($value)) {
            return;
        }
        $number = self::clean((string) $value);
        if ($number === '') {
            return;
        }

        if (! preg_match('/^\d{10}$/', $number) || preg_match('/^(\d)\1{9}$/', $number)) {
            $fail(__('store.validation.cr_format'));

            return;
        }

        if (self::holder($number, $this->ignoreProviderId)) {
            $fail(__('store.validation.cr_taken'));
        }
    }

    public static function clean(string $value): string
    {
        return preg_replace('/\D/', '', OtpService::latinDigits($value)) ?? '';
    }

    /** Another live business registered with this number (rejected / deleted ones do not count), if any. */
    public static function holder(?string $number, ?int $ignoreProviderId = null): ?Provider
    {
        if (blank($number)) {
            return null;
        }

        return Provider::where('cr_number', $number)
            ->where('status', '!=', ProviderStatus::Rejected)
            ->when($ignoreProviderId, fn ($q, $id) => $q->whereKeyNot($id))
            ->first();
    }
}
