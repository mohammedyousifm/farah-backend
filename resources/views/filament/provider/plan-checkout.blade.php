{{-- The step between choosing a plan and the payment page: what is bought and what will be charged. --}}
@php $sar = fn ($amount) => \App\Filament\Support\Fmt::sar($amount); @endphp
<div class="farah-pay">
    <div class="farah-pay-plan">
        <div>
            <strong>{{ $plan->tr('name') }}</strong>
            <span>{{ __('provider.plans.for_days', ['days' => $plan->duration_days]) }}</span>
        </div>
        @if ($plan->tr('description'))<p>{{ $plan->tr('description') }}</p>@endif
        <p>{{ $startsAt ? __('provider.plans.checkout_starts_on', ['date' => $startsAt->timezone(config('farah.timezone'))->format('Y/m/d')]) : __('provider.plans.checkout_starts_now') }}</p>
    </div>

    @if ($plan->items->isNotEmpty())
        <ul class="farah-pay-features">
            @foreach ($plan->items as $item)
                <li>
                    <x-filament::icon icon="heroicon-m-check" class="farah-pay-mark" />
                    <span>{{ $item->feature->getLabel() }}
                        @if ($item->value)<small>({{ __('provider.plans.up_to', ['count' => $item->value]) }})</small>@endif
                        @if ($item->days && $item->days < $plan->duration_days)<small>({{ __('provider.plans.for_days', ['days' => $item->days]) }})</small>@endif
                    </span>
                </li>
            @endforeach
        </ul>
    @endif

    <dl class="farah-pay-sum">
        <div><dt>{{ __('provider.plans.checkout_fee') }}</dt><dd>{{ $sar($amounts['net']) }}</dd></div>
        @if ($amounts['vat_amount'] > 0)
            <div><dt>{{ __('invoice.vat', ['rate' => \App\Services\SubscriptionInvoiceService::rate($amounts['vat_rate'])]) }}</dt><dd>{{ $sar($amounts['vat_amount']) }}</dd></div>
        @endif
        <div class="is-total"><dt>{{ __('provider.plans.checkout_total') }}</dt><dd>{{ $sar($amounts['total']) }}</dd></div>
    </dl>

    <p class="farah-pay-note">{{ __('provider.plans.checkout_note') }}</p>

    <style>
        .farah-pay { display: grid; gap: 1.1rem; }
        .farah-pay-plan { padding: 1rem 1.1rem; border-radius: .75rem; background: color-mix(in srgb, var(--primary-600) 8%, transparent); }
        .farah-pay-plan > div { display: flex; align-items: baseline; justify-content: space-between; gap: 1rem; }
        .farah-pay-plan strong { font-size: 1.15rem; font-weight: 700; }
        .farah-pay-plan span, .farah-pay-plan p { font-size: .9rem; opacity: .75; }
        .farah-pay-plan p { margin-top: .35rem; line-height: 1.6; }
        .farah-pay-features { display: grid; gap: .55rem; font-size: .93rem; }
        .farah-pay-features li { display: flex; gap: .5rem; align-items: flex-start; }
        .farah-pay-features small { opacity: .7; }
        .farah-pay-mark { width: 1.15rem; height: 1.15rem; flex: none; margin-top: .15rem; color: var(--primary-600); }
        .farah-pay-sum { border-top: 1px solid rgba(127,127,127,.2); padding-top: .9rem; display: grid; gap: .6rem; }
        .farah-pay-sum > div { display: flex; justify-content: space-between; gap: 1rem; }
        .farah-pay-sum dd { font-variant-numeric: tabular-nums; white-space: nowrap; }
        .farah-pay-sum .is-total { border-top: 1px dashed rgba(127,127,127,.35); padding-top: .75rem; font-size: 1.2rem; font-weight: 700; }
        .farah-pay-note { font-size: .85rem; opacity: .7; line-height: 1.6; }
    </style>
</div>
