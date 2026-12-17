@php
    use App\Filament\Provider\Resources\Orders\OrderResource;
    use App\Filament\Support\Fmt;

    $order = $getRecord();
    $method = OrderResource::method($order);
@endphp
<div class="farah-order-hero">
    <div>
        <div class="farah-order-total">
            <strong>{{ Fmt::sar($order->total) }}</strong>
            <x-filament::badge :color="$order->status->getColor()" size="lg">{{ $order->status->getLabel() }}</x-filament::badge>
        </div>
        <p>
            {{ $order->customerDisplayName() }}
            @if ($method) <span>·</span> {{ $method }} @endif
            <span>·</span> {{ trans_choice('provider.orders.count', $order->bookings->count()) }}
        </p>
    </div>
    <x-filament::badge color="gray" :icon="$order->channel === 'online' ? 'heroicon-m-device-phone-mobile' : 'heroicon-m-building-storefront'">{{ __("provider.orders.channels.{$order->channel}") }}</x-filament::badge>
</div>
<style>
    .farah-order-hero { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 1rem; padding: 1.5rem; border-radius: .75rem; background: var(--farah-surface); border: 1px solid var(--farah-line); }
    .farah-order-total { display: flex; flex-wrap: wrap; align-items: center; gap: .85rem; }
    .farah-order-total strong { font-size: 2rem; line-height: 1.2; font-weight: 800; color: var(--farah-ink); }
    .farah-order-hero p { margin-top: .5rem; font-size: .9rem; color: var(--farah-ink-soft); }
    .farah-order-hero p span { color: var(--farah-ink-muted); margin-inline: .25rem; }
    .farah-receipt { display: flex; flex-direction: column; gap: .9rem; font-size: .9rem; }
    .farah-receipt > div { display: flex; justify-content: space-between; align-items: baseline; gap: 1rem; color: var(--farah-ink-soft); }
    .farah-order-card, .farah-order-card .fi-section { height: 100%; }
    .farah-receipt dt { flex-shrink: 0; }
    .farah-receipt dd { min-width: 0; overflow-wrap: anywhere; text-align: end; color: var(--farah-ink); font-weight: 600; }
    .farah-receipt dd button { display: flex; align-items: center; gap: .35rem; max-width: 100%; }
    .farah-receipt dd button bdi { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .farah-receipt dd svg { width: 1rem; height: 1rem; flex-shrink: 0; color: var(--farah-ink-muted); }
    .farah-receipt dd button:hover svg { color: var(--primary-600); }
    .farah-receipt dd small { white-space: normal; font-weight: 400; }
    .farah-receipt small { display: block; margin-top: .15rem; font-size: .75rem; white-space: nowrap; color: var(--farah-ink-muted); }
    .farah-receipt .is-net { margin-top: .2rem; padding-top: 1rem; border-top: 1px dashed var(--farah-line); }
    .farah-receipt .is-net dt { font-weight: 700; color: var(--farah-ink); }
    .farah-receipt .is-net dd { font-size: 1.35rem; font-weight: 800; color: var(--success-600); }
    .dark .farah-receipt .is-net dd { color: var(--success-400); }
    .farah-receipt-note { margin-top: 1rem; font-size: .85rem; line-height: 1.7; color: var(--farah-ink-soft); }
</style>
