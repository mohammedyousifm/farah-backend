<?php

namespace App\Http\Requests\Api\Auth;

use App\Http\Requests\Api\ApiRequest;
use App\Services\OtpService;

class RequestOtpRequest extends ApiRequest
{
    /** Every spelling people type is read the same way: ٠٥٥..., 00966 55..., +966-55-..., " 055 ... ". */
    protected function prepareForValidation(): void
    {
        // Only text is tidied: anything else (a list, an object) is left for the "string" rule to refuse.
        $identifier = $this->input('identifier');
        $this->merge(['identifier' => is_string($identifier) || is_int($identifier) ? self::tidy((string) $identifier) : null]);
    }

    public static function tidy(mixed $identifier): mixed
    {
        if (! is_string($identifier) || str_contains($identifier, '@')) {
            return is_string($identifier) ? trim($identifier) : $identifier;
        }

        $digits = preg_replace('/[\s\-()]/u', '', OtpService::latinDigits($identifier));

        return str_starts_with($digits, '00') ? '+'.substr($digits, 2) : $digits;
    }

    public function rules(): array
    {
        return [
            // Saudi mobile (05XXXXXXXX / 5XXXXXXXX / +9665XXXXXXXX / 009665XXXXXXXX) or an email address.
            'identifier' => ['required', 'string', 'max:120', function ($attribute, $value, $fail) {
                $isEmail = filter_var($value, FILTER_VALIDATE_EMAIL);
                $isPhone = preg_match('/^(\+?966|0)?5\d{8}$/', (string) $value);
                if (! $isEmail && ! $isPhone) {
                    $fail(__('validation.custom.identifier.regex'));
                }
            }],
        ];
    }
}
