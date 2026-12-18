<?php

namespace App\Models;

use App\Models\Concerns\Localized;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The invoice of a plan paid online (SubscriptionInvoiceService). Written once and never edited: the seller, the
 * store and the amounts are the ones of the day it was issued.
 *
 * @property int $id
 * @property string $number
 * @property int $provider_id
 * @property int $provider_subscription_id
 * @property int $payment_id
 * @property Carbon $issued_at
 * @property string $plan_name_ar
 * @property string|null $plan_name_en
 * @property int $duration_days
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property float $net
 * @property float $vat_rate
 * @property float $vat_amount
 * @property float $total
 * @property string $currency
 * @property array<string, string|null> $seller
 * @property array<string, string|null> $buyer
 * @property-read Provider $provider
 * @property-read ProviderSubscription $subscription
 * @property-read Payment $payment
 *
 * @mixin \Eloquent
 */
class SubscriptionInvoice extends Model
{
    use Localized;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'net' => 'float',
            'vat_rate' => 'float',
            'vat_amount' => 'float',
            'total' => 'float',
            'seller' => 'array',
            'buyer' => 'array',
        ];
    }

    /** The PDF, for someone signed in to a dashboard that may see it (PrivateFileController checks). */
    public function pdfUrl(): string
    {
        return route('files.subscription-invoice', ['invoice' => $this->id, 'lang' => app()->getLocale() === 'en' ? 'en' : 'ar']);
    }

    /** Title on paper: a full tax invoice for a VAT-registered store, a simplified one for any other. */
    public function title(): string
    {
        return __(match (true) {
            blank($this->seller['vat_number'] ?? null) => 'invoice.plain_title',
            filled($this->buyer['vat_number'] ?? null) => 'invoice.full_tax_title',
            default => 'invoice.tax_title',
        });
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class)->withTrashed();
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(ProviderSubscription::class, 'provider_subscription_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
