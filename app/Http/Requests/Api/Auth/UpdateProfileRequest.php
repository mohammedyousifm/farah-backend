<?php

namespace App\Http\Requests\Api\Auth;

use App\Http\Requests\Api\ApiRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends ApiRequest
{
    /** "  سعد   الحربي " is saved as "سعد الحربي"; an e-mail is kept in small letters (that is how sign-in looks it up). */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim(preg_replace('/\s+/u', ' ', $this->input('name')))]);
        }
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email'))) ?: null]);
        }
    }

    public function rules(): array
    {
        $id = $this->user()->id;

        return [
            // First name and family name: at least two words of two characters or more, each starting with a letter,
            // written in letters (any language) with ' and - allowed: no digits, symbols, emoji or HTML.
            'name' => ['sometimes', 'required', 'string', 'max:120', 'regex:/^\p{L}\S+(\s\p{L}\S+)+$/u', 'not_regex:/[^\p{L}\p{M}\s\'’\-]/u'],
            // An address still sitting on a deleted account is free to use.
            'email' => ['sometimes', 'nullable', 'email', 'max:120', Rule::unique('users', 'email')->ignore($id)->withoutTrashed()],
            'city_id' => ['sometimes', 'nullable', 'exists:cities,id'],
            // GPS point from the phone; both or neither (null clears it).
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            // A real age: born 1920 or later, and at least 10 years old.
            'birth_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:1920-01-01', 'before_or_equal:-10 years'],
            'gender' => ['sometimes', 'nullable', 'in:male,female'],
            'locale' => ['sometimes', 'in:ar,en'],
            'marketing_consent' => ['sometimes', 'boolean'],
            'tracking_consent' => ['sometimes', 'boolean'],
            'avatar' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.not_regex' => __('validation.custom.name.letters'),
            'birth_date.after_or_equal' => __('validation.custom.birth_date.range'),
            'birth_date.before_or_equal' => __('validation.custom.birth_date.range'),
        ];
    }
}
