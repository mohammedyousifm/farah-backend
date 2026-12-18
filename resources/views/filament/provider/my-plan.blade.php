@php
    $date = fn ($d) => $d->timezone(config('farah.timezone'))->format('Y-m-d');
    // Without a running paid plan the provider is on the free plan.
    $running = $current?->plan ?? $freePlan;
    $features = $plans->sortByDesc(fn ($p) => $p->items->count())->flatMap(fn ($p) => $p->items)->unique(fn ($i) => $i->feature->value)->values();
@endphp
<x-filament-panels::page>
    {{-- Only what the cards do not say: the end date of a paid plan, the next one, or why paying is not open yet --}}
    @if ($current || $upcoming || ! $approved)
        <div class="farah-plan-now">
            @if ($current)
                <div>
                    <strong>{{ $current->plan->tr('name') }}</strong>
                    <x-filament::badge color="success">{{ __('provider.plans.until', ['date' => $date($current->ends_at)]) }} · {{ __('provider.plans.days_left', ['days' => $current->daysLeft()]) }}</x-filament::badge>
                </div>
            @endif
            <span class="farah-plan-muted">
                @if ($upcoming)
                    {{ __('provider.plans.upcoming', ['plan' => $upcoming->plan->tr('name'), 'from' => $date($upcoming->starts_at), 'to' => $date($upcoming->ends_at)]) }}
                @elseif (! $approved)
                    {{ __('provider.plans.after_approval') }}
                @else
                    {{ __('provider.plans.starts_after') }}
                @endif
            </span>
        </div>
    @endif

    @if ($plans->isEmpty())
        <p class="farah-plan-muted">{{ __('provider.plans.none_available') }}</p>
    @else
        <div class="farah-plan-grid">
            @foreach ($plans as $plan)
                @php
                    $isCurrent = $plan->id === $running?->id;
                    $own = $plan->items->keyBy(fn ($i) => $i->feature->value);
                @endphp
                <section @class(['farah-plan-card', 'is-current' => $isCurrent])>
                    <h2 class="farah-plan-name">{{ $plan->tr('name') }}</h2>
                    <div class="farah-plan-price">
                        @if ($plan->is_free)
                            {{ __('provider.plans.free') }}
                        @else
                            {{ \App\Filament\Support\Fmt::sar($plan->price) }} <small>/ {{ __('provider.plans.for_days', ['days' => $plan->duration_days]) }}</small>
                        @endif
                    </div>
                    @if ($vatRate > 0)
                        <div class="farah-plan-vat">{{ $plan->is_free ? '' : __('provider.plans.plus_vat', ['rate' => \App\Services\SubscriptionInvoiceService::rate($vatRate)]) }}</div>
                    @endif

                    {{-- The same list in every card, with what the plan includes marked: plans compare across. --}}
                    <ul class="farah-plan-features">
                        <li><x-filament::icon icon="heroicon-m-check" class="farah-plan-mark" /> <span>{{ __('provider.plans.basics') }}</span></li>
                        @foreach ($features as $feature)
                            @php $item = $own->get($feature->feature->value); @endphp
                            <li @class(['is-off' => ! $item])>
                                <x-filament::icon :icon="$item ? 'heroicon-m-check' : 'heroicon-m-minus'" class="farah-plan-mark" />
                                <span>
                                    @unless ($item)<span class="fi-sr-only">{{ __('provider.plans.not_included') }}: </span>@endunless
                                    {{ $feature->feature->getLabel() }}
                                    @if ($item?->value)<small>({{ __('provider.plans.up_to', ['count' => $item->value]) }})</small>@endif
                                    @if ($item && ! $plan->is_free && $item->days && $item->days < $plan->duration_days)<small>({{ __('provider.plans.for_days', ['days' => $item->days]) }})</small>@endif
                                </span>
                            </li>
                        @endforeach
                    </ul>

                    <div class="farah-plan-cta">
                        @if ($isCurrent && ! ($current && $canRequest && ! $upcoming && $current->daysLeft() <= 14))
                            <span class="farah-plan-yours">{{ __('provider.plans.current') }}</span>
                        @elseif (! $plan->is_free && $canRequest && ! $upcoming)
                            {{-- Renewing adds the new period after the running one ends. --}}
                            {{ ($this->buyAction)(['plan' => $plan->id, 'renew' => $isCurrent, 'price' => $plan->price]) }}
                        @endif
                    </div>
                </section>
            @endforeach
        </div>
    @endif

    @if ($history->isNotEmpty())
        <x-filament::section :heading="__('provider.plans.history')" collapsible collapsed>
            <table class="farah-plan-table">
                <thead>
                    <tr>
                        <th>{{ __('provider.plans.plan') }}</th>
                        <th>{{ __('provider.fields.status') }}</th>
                        <th>{{ __('provider.plans.price') }}</th>
                        <th>{{ __('provider.plans.from') }}</th>
                        <th>{{ __('provider.plans.to') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($history as $row)
                        <tr>
                            <td>{{ $row->plan->tr('name') }}</td>
                            <td>
                                <x-filament::badge :color="$row->isExpired() ? 'gray' : $row->status->getColor()">
                                    {{ $row->isExpired() ? __('enums.subscription_status.expired') : $row->status->getLabel() }}
                                </x-filament::badge>
                            </td>
                            <td>{{ \App\Filament\Support\Fmt::sar($row->price) }}</td>
                            <td>{{ $date($row->starts_at) }}</td>
                            <td>{{ $row->ends_at ? $date($row->ends_at) : '-' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif

    <style>
        .farah-plan-now { display: flex; align-items: center; justify-content: space-between; gap: .5rem 1.5rem; flex-wrap: wrap; }
        .farah-plan-now > div { display: flex; align-items: center; gap: .65rem; flex-wrap: wrap; }
        .farah-plan-muted { font-size: .9rem; opacity: .7; }
        .farah-plan-grid { display: grid; gap: 1.25rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 17rem), 1fr)); }
        .farah-plan-card { background: #fff; border: 1px solid rgba(127,127,127,.22); border-radius: 1rem; padding: 1.75rem; display: flex; flex-direction: column; }
        .dark .farah-plan-card { background: rgba(255,255,255,.04); }
        .farah-plan-card.is-current { border: 2px solid var(--primary-600); padding: calc(1.75rem - 1px); }
        .farah-plan-name { font-weight: 600; font-size: 1.05rem; }
        .farah-plan-price { font-size: 1.9rem; font-weight: 700; line-height: 1.4; margin-top: .35rem; }
        .farah-plan-price small { font-size: .9rem; font-weight: 400; opacity: .65; }
        .farah-plan-vat { font-size: .85rem; opacity: .65; min-height: 1.35rem; }
        .farah-plan-features { display: grid; gap: .8rem; margin: 1.5rem 0 1.75rem; padding-top: 1.5rem; border-top: 1px solid rgba(127,127,127,.18); align-content: start; }
        .farah-plan-features li { display: flex; align-items: flex-start; gap: .6rem; line-height: 1.5; }
        .farah-plan-features li.is-off { opacity: .45; }
        .farah-plan-features small { opacity: .7; }
        .farah-plan-mark { width: 1.2rem; height: 1.2rem; flex: none; margin-top: .15rem; color: var(--primary-600); }
        .farah-plan-features li.is-off .farah-plan-mark { color: inherit; }
        .farah-plan-cta { margin-top: auto; min-height: 2.75rem; }
        .farah-plan-buy { width: 100%; }
        .farah-plan-yours { display: flex; align-items: center; justify-content: center; min-height: 2.75rem; border-radius: .5rem; background: rgba(127,127,127,.1); font-weight: 600; }
        .farah-plan-table { width: 100%; font-size: .875rem; }
        .farah-plan-table th { text-align: start; font-weight: 600; opacity: .7; padding: .4rem .5rem; }
        .farah-plan-table td { padding: .5rem; border-top: 1px solid rgba(127,127,127,.15); }
    </style>
</x-filament-panels::page>
