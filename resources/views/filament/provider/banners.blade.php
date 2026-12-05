@php
    $provider = \App\Filament\Provider\Support\ProviderAccess::provider();
    $status = $provider?->status?->value;
    // The first day after sign-up the banner starts with "your account was created", then says it is under review.
    $fresh = $status === 'pending' && $provider->created_at?->gt(now()->subDay());
@endphp

@if ($provider && $status !== 'approved')
    <div @class([
        'farah-status-banner',
        'is-pending' => $status === 'pending',
        'is-rejected' => $status === 'rejected',
        'is-suspended' => $status === 'suspended',
    ]) role="alert">
        <div class="farah-status-banner-title">{{ __($fresh ? 'provider.banner.created' : "provider.banner.{$status}.title") }}</div>
        <div class="farah-status-banner-body">{{ __("provider.banner.{$status}.body") }}</div>
        @if (in_array($status, ['rejected', 'suspended'], true) && filled($provider->rejection_reason))
            <div class="farah-status-banner-reason"><strong>{{ __('provider.fields.reason') }}:</strong> {{ $provider->rejection_reason }}</div>
        @endif
    </div>

    <style>
        .farah-status-banner { border-radius: .7rem; padding: .55rem .9rem; margin-block: 1rem 0; border: 1px solid; }
        .farah-status-banner-title { font-weight: 700; font-size: .875rem; }
        .farah-status-banner-body { font-size: .8rem; opacity: .9; margin-top: .1rem; line-height: 1.5; }
        .farah-status-banner-reason { font-size: .8rem; margin-top: .3rem; }
        .farah-status-banner.is-pending { background: rgba(245,158,11,.1); border-color: rgba(245,158,11,.4); color: #92400e; }
        .farah-status-banner.is-rejected, .farah-status-banner.is-suspended { background: rgba(225,29,72,.08); border-color: rgba(225,29,72,.35); color: #9f1239; }
        .dark .farah-status-banner.is-pending { color: #fcd34d; }
        .dark .farah-status-banner.is-rejected, .dark .farah-status-banner.is-suspended { color: #fda4af; }
    </style>
@endif
