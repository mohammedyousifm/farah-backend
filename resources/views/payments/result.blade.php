@extends('payments.layout')

@php
    $paid = $payment->status->value === 'paid';
    $returned = in_array($payment->status->value, ['refunded', 'partially_refunded'], true);
    $isPlan = isset($payment->payload['subscription_id']);
    $plan = $paid && $isPlan ? \App\Models\ProviderSubscription::with('plan')->find($payment->payload['subscription_id']) : null;
    $day = fn ($date) => $date->timezone(config('farah.timezone'))->format('Y-m-d');
    // Nothing was charged on this page: the order / plan was paid elsewhere, or a newer page replaced this one.
    $closed = $payment->status->value === 'failed' && in_array($payment->failure_reason, ['already_paid', 'superseded', 'order_expired', 'abandoned'], true);
    $closedText = match ($payment->failure_reason) {
        'already_paid' => $isPlan ? __('api.plans.paid_elsewhere') : __('api.payments.paid_elsewhere'),
        'superseded' => __('api.payments.superseded'),
        'order_expired' => __('api.payments.order_expired'),
        default => __('api.payments.page_closed'),
    };
@endphp

@section('title', $paid ? 'تم الدفع بنجاح' : 'لم يتم الدفع')

@section('content')
    <div class="center">
        @if ($sandbox ?? true)<span class="sandbox">وضع تجريبي</span>@endif
        <div class="icon {{ $paid || $returned ? 'ok' : 'bad' }}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $paid || $returned ? 'M5 12.5l4.5 4.5L19 7.5' : 'M6 6l12 12M18 6L6 18' }}"/></svg>
        </div>

        @if ($paid)
            <h1>تم الدفع بنجاح</h1>
            @if (! $isPlan)
                <p class="muted">تم تأكيد حجزك. ستجد رمز الحجز في التطبيق.</p>
            @elseif ($plan?->starts_at?->isFuture())
                <p class="muted">تبدأ باقتك الجديدة بعد انتهاء باقتك الحالية.</p>
            @elseif ($plan?->starts_at)
                <p class="muted">باقتك تعمل الآن.</p>
            @else
                <p class="muted">ستبدأ باقتك خلال لحظات.</p>
            @endif
        @elseif ($returned)
            <h1>أُعيد المبلغ إليك</h1>
            <p class="muted">{{ $isPlan ? 'طلب الباقة هذا مدفوع مسبقاً أو لم يعد بانتظار الدفع، فأُعيد المبلغ كاملاً إلى وسيلة الدفع نفسها.' : 'هذا الطلب مدفوع مسبقاً، فأُعيد المبلغ الزائد كاملاً إلى وسيلة الدفع نفسها. حجزك مؤكد كما هو.' }}</p>
        @elseif ($closed)
            <h1>لم يُخصم منك شيء</h1>
            <p class="muted">{{ $error ?? $closedText }}</p>
        @else
            <h1>لم تكتمل عملية الدفع</h1>
            <p class="muted">{{ $error ?? ($isPlan ? 'تم رفض العملية. يمكنك المحاولة مرة أخرى من صفحة «باقتي».' : 'تم رفض العملية. يمكنك المحاولة مرة أخرى من التطبيق.') }}</p>
        @endif

        <div class="amount">{{ number_format($payment->amount, 2) }} <small>ر.س</small></div>

        @if ($plan || $payment->orders->isNotEmpty())
            <ul class="lines">
                @if ($plan)
                    <li><span>الباقة</span><strong>{{ $plan->plan->name_ar }}</strong></li>
                    @if ($plan->starts_at?->isFuture())
                        <li><span>تبدأ في</span><bdi>{{ $day($plan->starts_at) }}</bdi></li>
                    @endif
                    @if ($number = \App\Models\SubscriptionInvoice::where('payment_id', $payment->id)->value('number'))
                        <li><span>رقم الفاتورة</span><bdi>{{ $number }}</bdi></li>
                    @endif
                    @if ($plan->ends_at)
                        <li><span>سارية حتى</span><bdi>{{ $day($plan->ends_at) }}</bdi></li>
                    @endif
                @endif
                @foreach ($payment->orders as $order)
                    <li><span>طلب <bdi>{{ $order->number }}</bdi></span><strong>{{ $order->status->getLabel() }}</strong></li>
                @endforeach
            </ul>
        @endif

        @if ($payment->payload['return_url'] ?? null)
            <a class="btn btn-app" href="{{ $payment->payload['return_url'] }}">العودة إلى لوحة التحكم</a>
        @else
            <a class="btn btn-app" href="farah://payments/{{ $payment->reference }}?status={{ $payment->status->value }}">العودة إلى التطبيق</a>
            <p class="muted">إن لم يفتح التطبيق، أغلق هذه الصفحة وارجع إليه.</p>
        @endif
        {{-- Only where the payer may need to quote it to support. --}}
        @unless ($paid)
            <p class="ref">رقم العملية: <bdi>{{ $payment->reference }}</bdi></p>
        @endunless
    </div>
@endsection
