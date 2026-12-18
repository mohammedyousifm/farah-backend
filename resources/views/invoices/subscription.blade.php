@php
    /** @var \App\Models\SubscriptionInvoice $model */
    $model = $invoice['model'];
    $start = $rtl ? 'right' : 'left';
    $end = $rtl ? 'left' : 'right';
    $lang = $rtl ? 'ar' : 'en';
    $tz = config('farah.timezone');
    $money = fn ($amount) => number_format((float) $amount, 2).' '.__('invoice.sar');
    $taxed = filled($model->seller['vat_number'] ?? null);
@endphp
<html dir="{{ $rtl ? 'rtl' : 'ltr' }}" lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    @include('invoices.style')
</head>
<body>
    <table class="brand">
        <tr>
            <td style="text-align: {{ $start }}">
                <div class="brand-name">فرة | Farah</div>
                <div class="title">{{ $model->title() }}</div>
            </td>
            <td style="text-align: {{ $end }}">
                <div><span class="label">{{ __('invoice.number') }}:</span> <b>{{ $model->number }}</b></div>
                <div><span class="label">{{ __('invoice.issued_at') }}:</span> {{ $model->issued_at->timezone($tz)->format('Y/m/d H:i') }}</div>
            </td>
        </tr>
    </table>

    <table>
        <tr>
            @foreach (['seller' => $model->seller, 'buyer' => $model->buyer] as $side => $party)
                @if ($side === 'buyer')<td width="2%"></td>@endif
                <td width="49%" class="box" style="vertical-align: top">
                    <div class="box-title">{{ __('invoice.'.$side) }}</div>
                    <div><b>{{ $party['name_'.$lang] ?? $party['name_ar'] }}</b></div>
                    @if ($party['vat_number'] ?? null)
                        <div><span class="label">{{ __('invoice.vat_number') }}:</span> {{ $party['vat_number'] }}</div>
                    @endif
                    @if ($party['cr_number'] ?? null)
                        <div><span class="label">{{ __('invoice.cr_number') }}:</span> {{ $party['cr_number'] }}</div>
                    @endif
                    @if ($party['address_'.$lang] ?? null)
                        <div class="muted">{{ $party['address_'.$lang] }}</div>
                    @endif
                    @if ($party['phone'] ?? null)
                        <div><bdo dir="ltr">{{ $party['phone'] }}</bdo></div>
                    @endif
                </td>
            @endforeach
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th>{{ __('invoice.description') }}</th>
                <th>{{ __('invoice.period') }}</th>
                <th class="num">{{ __('invoice.quantity') }}</th>
                <th class="num">{{ __('invoice.net_short') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>{{ __('invoice.plan_line', ['plan' => $model->tr('plan_name'), 'days' => $model->duration_days]) }}</td>
                <td>{{ __('invoice.from_to', ['from' => $model->starts_at?->timezone($tz)->format('Y/m/d'), 'to' => $model->ends_at?->timezone($tz)->format('Y/m/d')]) }}</td>
                <td class="num">1</td>
                <td class="num">{{ $money($model->net) }}</td>
            </tr>
        </tbody>
    </table>

    <table style="margin-top: 14px">
        <tr>
            <td width="45%" style="vertical-align: top; text-align: {{ $start }}">
                @if ($qr)
                    <img src="{{ $qr }}" width="120" height="120" alt="">
                    <div class="muted">{{ __('invoice.qr_hint') }}</div>
                @endif
            </td>
            <td width="55%" style="vertical-align: top">
                <table class="totals">
                    @if ($taxed)
                        <tr><td>{{ __('invoice.net') }}</td><td class="num">{{ $money($model->net) }}</td></tr>
                        <tr><td>{{ __('invoice.vat', ['rate' => \App\Services\SubscriptionInvoiceService::rate($model->vat_rate)]) }}</td><td class="num">{{ $money($model->vat_amount) }}</td></tr>
                    @endif
                    <tr class="grand"><td>{{ $taxed ? __('invoice.total_with_vat') : __('invoice.total') }}</td><td class="num">{{ $money($model->total) }}</td></tr>
                    <tr><td>{{ __('invoice.status') }}</td><td class="num">{{ __('invoice.paid_online') }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    @unless ($taxed)
        <div class="note">{{ __('invoice.not_registered') }}</div>
    @endunless
</body>
</html>
