<?php

namespace App\Http\Requests\Api\Auth;

use App\Http\Requests\Api\ApiRequest;
use App\Services\OtpService;

class VerifyOtpRequest extends ApiRequest
{
    /** Same reading of the number as when the code was requested; a code typed as ١٢٣٤ is 1234. */
    protected function prepareForValidation(): void
    {
        $code = $this->input('code');

        $this->merge([
            'identifier' => is_string($this->input('identifier')) || is_int($this->input('identifier')) ? RequestOtpRequest::tidy((string) $this->input('identifier')) : null,
            'code' => is_string($code) || is_int($code) ? preg_replace('/\s/u', '', OtpService::latinDigits((string) $code)) : $code,
        ]);
    }

    public function rules(): array
    {
        return [
            'identifier' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'regex:/^\d{4,8}$/'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'locale' => ['nullable', 'in:ar,en'],
        ];
    }

    public function messages(): array
    {
        return ['code.regex' => __('validation.custom.code.digits')];
    }
}
