{{-- Who this page is about: the business, its state with Farah, and the way to what customers see. --}}
<div class="farah-biz">
    @if ($logo = $provider->logoUrl())
        <img class="farah-biz-logo" src="{{ $logo }}" alt="">
    @else
        <span class="farah-biz-logo"><x-filament::icon icon="heroicon-o-building-storefront" /></span>
    @endif
    <div class="farah-biz-text">
        <div class="farah-biz-name">
            <strong>{{ \App\Filament\Support\Fmt::tr($provider, 'name') }}</strong>
            <x-filament::badge :color="$provider->status->getColor()">{{ $provider->status->getLabel() }}</x-filament::badge>
        </div>
        @if ($missing !== [])
            <span class="farah-biz-missing">{{ __('provider.profile.missing', ['items' => implode('، ', $missing)]) }}</span>
        @elseif ($provider->city)
            <span class="farah-biz-city">{{ \App\Filament\Support\Fmt::tr($provider->city, 'name') }}</span>
        @endif
    </div>
    @if ($storeUrl)
        <x-filament::button tag="a" :href="$storeUrl" color="gray" icon="heroicon-o-building-storefront">{{ __('provider.profile.edit_store') }}</x-filament::button>
    @endif
</div>
<style>
    .farah-biz { display: flex; flex-wrap: wrap; align-items: center; gap: 1rem; padding: 1.25rem 1.5rem; border: 1px solid var(--gray-200); border-radius: .75rem; background: #fff; }
    .farah-biz-logo { width: 4rem; height: 4rem; flex: none; border-radius: 1rem; object-fit: cover; background: var(--primary-50); color: var(--primary-600); display: grid; place-items: center; }
    .farah-biz-logo svg { width: 1.9rem; height: 1.9rem; }
    .farah-biz-text { flex: 1 1 14rem; min-width: 0; }
    .farah-biz-name { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem; }
    .farah-biz-name strong { font-size: 1.25rem; line-height: 1.5; overflow-wrap: anywhere; }
    .farah-biz-city { color: var(--gray-500); font-size: .925rem; }
    .farah-biz-missing { color: var(--warning-700); font-size: .925rem; font-weight: 600; }
    .dark .farah-biz { border-color: rgb(255 255 255 / .1); background: rgb(255 255 255 / .04); }
    .dark .farah-biz-logo { background: rgb(255 255 255 / .06); color: var(--primary-400); }
    .dark .farah-biz-city { color: var(--gray-400); }
    .dark .farah-biz-missing { color: var(--warning-400); }
</style>
