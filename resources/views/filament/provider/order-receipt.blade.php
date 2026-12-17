@php
    use App\Enums\OrderStatus;
    use App\Filament\Support\Fmt;

    $order = $getRecord();
    $refunded = (float) $order->refunded_amount;
    // Money that never arrived, or a counter booking taken back, is not in the store's balance.
    $counted = $order->confirmed_at !== null && ($order->status !== OrderStatus::Cancelled || $refunded > 0);
    $commission = $order->commissionAfterRefunds();
    $net = $order->providerNetAfterRefunds();
    // Who bears a refund can differ from the plain sum: shown as a line of its own, so the column always adds up.
    $other = round($net - ($order->total - $refunded - $commission), 2);
    $minus = fn (float $amount) => '− '.Fmt::sar($amount);
@endphp
<dl class="farah-receipt">
    <div>
        <dt>{{ $counted ? __('provider.orders.paid') : __('provider.fields.total') }}
            @if ($order->vat_amount > 0)<small>{{ __('provider.orders.vat_in', ['amount' => Fmt::sar($order->vat_amount)]) }}</small>@endif
        </dt>
        <dd>{{ Fmt::sar($order->total) }}</dd>
    </div>
    @if ($counted)
        @if ($refunded > 0)
            <div><dt>{{ __('provider.orders.refunded') }}</dt><dd>{{ $minus($refunded) }}</dd></div>
        @endif
        <div><dt>{{ __('provider.orders.commission') }}</dt><dd>{{ $commission > 0 ? $minus($commission) : ($order->commission_amount > 0 ? Fmt::sar(0) : __('provider.orders.no_commission')) }}</dd></div>
        @if (abs($other) >= .01)
            <div><dt>{{ __('provider.orders.other') }}</dt><dd>{{ $other < 0 ? $minus(-$other) : Fmt::sar($other) }}</dd></div>
        @endif
        <div class="is-net"><dt>{{ __('provider.orders.net') }}</dt><dd>{{ Fmt::sar($net) }}</dd></div>
    @endif
</dl>
@unless ($counted)
    <p class="farah-receipt-note">{{ __($order->status === OrderStatus::Cancelled ? 'provider.orders.cancelled_note' : 'provider.orders.not_counted') }}</p>
@endunless
