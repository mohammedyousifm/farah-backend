<x-filament-widgets::widget>
    <x-filament::section icon="heroicon-o-arrow-trending-up" icon-color="primary">
        <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .8rem 1.2rem;">
            <div>
                <div style="font-weight: 700;">{{ __('provider.dashboard.upgrade_title') }}</div>
                <div style="font-size: .9rem; opacity: .8; margin-top: .15rem;">{{ __('provider.dashboard.upgrade_body') }}</div>
            </div>
            <x-filament::button :href="$url" tag="a" icon="heroicon-o-sparkles">{{ __('provider.dashboard.upgrade_action') }}</x-filament::button>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
