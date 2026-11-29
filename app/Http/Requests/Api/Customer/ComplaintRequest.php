<?php

namespace App\Http\Requests\Api\Customer;

use App\Http\Requests\Api\ApiRequest;
use App\Models\Complaint;
use App\Models\Venue;

class ComplaintRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'type' => ['required', 'in:'.implode(',', Complaint::TYPES)],
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
            'order_id' => ['nullable', 'integer'],
            // A venue the customer can see in the app, or one they booked at: never a draft / suspended venue
            // picked by guessing ids (its name would leak and its provider would get the complaint).
            'venue_id' => ['nullable', 'integer', function ($attribute, $value, $fail) {
                $known = Venue::visible()->whereKey($value)->exists()
                    || $this->user()->orders()->where('venue_id', $value)->exists();
                if (! $known) {
                    $fail(__('validation.custom.venue_id.unavailable'));
                }
            }],
        ];
    }
}
