@php
    $provider = \App\Filament\Provider\Support\ProviderAccess::provider();
    $status = $provider?->status?->value;
    // The first day after sign-up the banner starts with "your account was created", then says it is under review.
    // Not sent for approval yet: the banner asks for the steps, never says "under review".
    $fresh = $status === 'pending' && $provider->isDraft();
    // What the owner has to do now: the banner names that one task and links to it, instead of repeating
    // the same general instructions on every page.
    $next = $provider && in_array($status, ['pending', 'rejected'], true)
        ? \App\Filament\Provider\Widgets\OnboardingWidget::nextStep($provider) : null;
@endphp

@if ($provider && ($enteredBy = \App\Support\AdminEntry::admin()))
    {{-- An admin is working inside this dashboard for the owner: said on every page, with the way out. --}}
    <div class="farah-admin-entry" role="status">
        <span>{{ __('provider.admin_entry.notice', ['name' => $provider->name_ar]) }}</span>
        <form method="post" action="{{ filament()->getLogoutUrl() }}">
            @csrf
            <button type="submit">{{ __('provider.admin_entry.leave') }}</button>
        </form>
    </div>
    <style>
        .farah-admin-entry { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-block: 1rem 0; padding: .5rem .9rem; border-radius: .7rem; background: #1f2937; color: #fff; font-size: .875rem; font-weight: 600; }
        .farah-admin-entry button { background: #fff; color: #1f2937; border-radius: .5rem; padding: .25rem .8rem; font-weight: 700; font-size: .8rem; cursor: pointer; }
    </style>
@endif

@if ($provider && $status !== 'approved')
    <div @class([
        'farah-status-banner',
        'is-pending' => $status === 'pending',
        'is-rejected' => $status === 'rejected',
        'is-suspended' => $status === 'suspended',
    ]) role="alert">
        <div class="farah-status-banner-title">{{ __($fresh ? 'provider.banner.created' : "provider.banner.{$status}.title") }}</div>
        @if ($next)
            <div class="farah-status-banner-body">
                {{ __('provider.onboarding.next') }}:
                @if ($next['url'])
                    <a class="farah-status-banner-link" href="{{ $next['url'] }}">{{ __('provider.onboarding.short.'.$next['key']) }} ←</a>
                @else
                    <strong>{{ __('provider.onboarding.short.'.$next['key']) }}</strong>
                @endif
            </div>
        @else
            <div class="farah-status-banner-body">{{ __("provider.banner.{$status}.body") }}</div>
        @endif
        @if (in_array($status, ['rejected', 'suspended'], true) && filled($provider->rejection_reason))
            <div class="farah-status-banner-reason"><strong>{{ __('provider.fields.reason') }}:</strong> {{ $provider->rejection_reason }}</div>
        @endif
    </div>

    <style>
        .farah-status-banner { border-radius: .7rem; padding: .55rem .9rem; margin-block: 1rem 0; border: 1px solid; }
        .farah-status-banner-title { font-weight: 700; font-size: .875rem; }
        .farah-status-banner-body { font-size: .8rem; opacity: .9; margin-top: .1rem; line-height: 1.5; }
        .farah-status-banner-reason { font-size: .8rem; margin-top: .3rem; }
        .farah-status-banner-link { font-weight: 700; text-decoration: underline; text-underline-offset: 3px; }
        .farah-status-banner.is-pending { background: rgba(245,158,11,.1); border-color: rgba(245,158,11,.4); color: #92400e; }
        .farah-status-banner.is-rejected, .farah-status-banner.is-suspended { background: rgba(225,29,72,.08); border-color: rgba(225,29,72,.35); color: #9f1239; }
        .dark .farah-status-banner.is-pending { color: #fcd34d; }
        .dark .farah-status-banner.is-rejected, .dark .farah-status-banner.is-suspended { color: #fda4af; }
    </style>
@endif
