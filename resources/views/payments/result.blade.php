@extends('payments.layout')

@php
    $paid = $payment->status->value === 'paid';
    $returned = in_array($payment->status->value, ['refunded', 'partially_refunded'], true);
    $isPlan = isset($payment->payload['subscription_id']);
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
        <div class="icon {{ $paid ? 'ok' : 'bad' }}">{{ $paid ? '✓' : '✕' }}</div>

        @if ($paid)
            <h1>تم الدفع بنجاح</h1>
            <p class="muted">{{ $isPlan ? 'تم استلام دفعتك. ارجع إلى «باقتي» لرؤية الباقة وتاريخ بدايتها وانتهائها.' : 'تم تأكيد حجزك. يمكنك العودة إلى التطبيق لعرض رمز الحجز.' }}</p>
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

        @foreach ($payment->orders as $order)
            <div class="muted">{{ $order->number }} &middot; {{ $order->status->getLabel() }}</div>
        @endforeach

        @if ($payment->payload['return_url'] ?? null)
            <a class="btn btn-app" href="{{ $payment->payload['return_url'] }}">العودة إلى لوحة التحكم</a>
        @else
            <a class="btn btn-app" href="farah://payments/{{ $payment->reference }}?status={{ $payment->status->value }}">العودة إلى التطبيق</a>
            <p class="muted">إن لم يفتح التطبيق تلقائياً، أغلق هذه الصفحة وارجع إليه: حالة الدفع تظهر فيه مباشرة.</p>
        @endif
        <p><code>{{ $payment->reference }}</code></p>
    </div>
@endsection
