<x-filament-widgets::widget>
    @if ($requested !== [])
        {{-- Asked for by the platform while reviewing: exactly what, and where to upload it. --}}
        <x-filament::section :heading="__('provider.documents.requested_title')" :description="__('provider.documents.requested_hint')" icon="heroicon-o-document-plus" icon-color="warning" class="farah-onboarding-requested">
            <ul class="farah-onboarding-items">
                @foreach ($requested as $item)
                    <li class="is-{{ $item['state'] }}">
                        <span class="farah-onboarding-dot" aria-hidden="true"></span>
                        <span>{{ $item['label'] }}</span>
                        <span class="farah-onboarding-item-status">{{ $item['status'] }}</span>
                    </li>
                @endforeach
            </ul>
            @if ($requestsUrl)
                <div style="margin-top: .8rem">
                    <x-filament::button :href="$requestsUrl" tag="a" size="sm" color="warning" icon="heroicon-o-arrow-up-tray">{{ __('provider.documents.upload_requested') }}</x-filament::button>
                </div>
            @endif
        </x-filament::section>
    @endif

    @if ($steps !== [])
    <x-filament::section :heading="$title" :description="$description" icon="heroicon-o-rocket-launch">
        <div class="farah-onboarding-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress }}">
            <div class="farah-onboarding-progress-bar" style="width: {{ $progress }}%"></div>
        </div>
        <p class="farah-onboarding-progress-label">
            {{ $readyForReview ? $readyLabel : __('provider.onboarding.count', ['done' => $completed, 'total' => $total]) }}
        </p>
        {{-- The one thing to do now, with its button: no need to read the whole list to find it. --}}
        @if ($next && ! $readyForReview)
            <div class="farah-onboarding-next">
                <div>
                    <span class="farah-onboarding-next-tag">{{ __('provider.onboarding.next') }}</span>
                    <strong>{{ __('provider.onboarding.short.'.$next['key']) }}</strong>
                </div>
                @if ($next['url'])
                    <x-filament::button :href="$next['url']" tag="a" size="sm" color="primary" icon="heroicon-m-arrow-left" icon-position="after">{{ __('provider.onboarding.open') }}</x-filament::button>
                @endif
            </div>
        @endif

        <ol class="farah-onboarding">
            @foreach ($steps as $i => $step)
                <li @class(['is-done' => $step['state'] === 'done', 'is-'.$step['state'], 'is-review' => $step['key'] === 'review'])>
                    <span class="farah-onboarding-num" aria-hidden="true">
                        @if ($step['state'] === 'done')
                            ✓
                        @elseif ($step['state'] === 'waiting')
                            ⏳
                        @elseif ($step['state'] === 'problem')
                            !
                        @elseif ($step['key'] === 'review')
                            ⏳
                        @else
                            {{ $i + 1 }}
                        @endif
                    </span>
                    <div class="farah-onboarding-body">
                        <div class="farah-onboarding-label">
                            {{ $step['label'] }}
                            <span class="farah-onboarding-state">{{ __('provider.onboarding.state.'.$step['state']) }}</span>
                        </div>
                        @if (! empty($step['detail']))
                            <div class="farah-onboarding-detail">{{ $step['detail'] }}</div>
                        @endif
                        @if (! empty($step['items']))
                            <ul class="farah-onboarding-items">
                                @foreach ($step['items'] as $item)
                                    <li class="is-{{ $item['tone'] ?? $item['state'] }}">
                                        <span class="farah-onboarding-dot" aria-hidden="true"></span>
                                        <span>{{ $item['label'] }}</span>
                                        <span class="farah-onboarding-item-status">{{ $item['status'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                    @if ($step['url'] && ! $step['done'])
                        <x-filament::button :href="$step['url']" tag="a" size="sm" color="primary">{{ __('provider.onboarding.open') }}</x-filament::button>
                    @elseif ($step['url'])
                        <x-filament::link :href="$step['url']" size="sm" color="gray">{{ __('provider.onboarding.view') }}</x-filament::link>
                    @endif
                </li>
            @endforeach
        </ol>
        @if ($rejectedDocuments > 0)
            <p class="farah-onboarding-warn">{{ __('provider.onboarding.rejected_documents', ['count' => $rejectedDocuments]) }}</p>
        @endif
        {{-- Everything is in: one button sends the request to the Farah team. Nothing reaches them before it. --}}
        @if ($canSubmit ?? false)
            <div class="farah-onboarding-next" style="margin: .9rem 0 0">
                <div>
                    <span class="farah-onboarding-next-tag">{{ __('provider.onboarding.next') }}</span>
                    <strong>{{ __('provider.onboarding.short.review') }}</strong>
                </div>
                <x-filament::button wire:click="submit" wire:confirm="{{ __('provider.onboarding.submit_confirm') }}" icon="heroicon-o-paper-airplane" color="success">{{ __('provider.onboarding.submit_button') }}</x-filament::button>
            </div>
        @endif
        @if ($canResubmit ?? false)
            <div style="margin-top: .9rem">
                <x-filament::button wire:click="resubmit" wire:confirm="{{ __('store.onboarding.resubmit_hint') }}" icon="heroicon-o-paper-airplane" color="success">{{ __('store.onboarding.resubmit') }}</x-filament::button>
            </div>
        @endif
    </x-filament::section>
    @endif

    <style>
        .farah-onboarding-requested { margin-bottom: 1rem; }
        .farah-onboarding-progress { height: .5rem; border-radius: 999px; background: rgba(127,127,127,.15); overflow: hidden; }
        .farah-onboarding-progress-bar { height: 100%; border-radius: 999px; background: var(--primary-600); transition: width .4s; }
        .farah-onboarding-progress-label { font-size: .85rem; opacity: .75; margin: .4rem 0 1rem; }
        .farah-onboarding { display: grid; gap: .6rem; }
        .farah-onboarding > li { display: flex; align-items: flex-start; gap: .75rem; padding: .8rem .9rem; border-radius: .75rem; border: 1px solid rgba(127,127,127,.2); flex-wrap: wrap; }
        .farah-onboarding > li.is-done { border-color: rgba(16,185,129,.35); background: rgba(16,185,129,.05); }
        .farah-onboarding-num { width: 1.9rem; height: 1.9rem; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; background: rgba(127,127,127,.15); flex-shrink: 0; }
        .farah-onboarding > li.is-done .farah-onboarding-num { background: #0F7B55; color: #fff; }
        .farah-onboarding-body { flex: 1; min-width: 12rem; }
        .farah-onboarding-next { display: flex; align-items: center; justify-content: space-between; gap: .75rem; flex-wrap: wrap; padding: .7rem .9rem; margin-bottom: 1rem; border-radius: .75rem; border: 1px solid color-mix(in srgb, var(--primary-500) 45%, transparent); background: color-mix(in srgb, var(--primary-500) 9%, transparent); }
        .farah-onboarding-next-tag { display: block; font-size: .75rem; opacity: .75; }
        .farah-onboarding-state { display: inline-block; margin-inline-start: .4rem; padding: .05rem .55rem; border-radius: 999px; font-size: .72rem; font-weight: 600; vertical-align: middle; background: rgba(127,127,127,.16); }
        .is-done > .farah-onboarding-body .farah-onboarding-state { background: rgba(16,185,129,.16); color: #047857; }
        .is-waiting > .farah-onboarding-body .farah-onboarding-state { background: rgba(245,158,11,.18); color: #b45309; }
        .is-problem > .farah-onboarding-body .farah-onboarding-state { background: rgba(225,29,72,.14); color: #be123c; }
        .dark .is-done > .farah-onboarding-body .farah-onboarding-state { color: #6ee7b7; }
        .dark .is-waiting > .farah-onboarding-body .farah-onboarding-state { color: #fcd34d; }
        .dark .is-problem > .farah-onboarding-body .farah-onboarding-state { color: #fda4af; }
        .farah-onboarding > li.is-waiting { border-color: rgba(245,158,11,.35); }
        .farah-onboarding > li.is-problem { border-color: rgba(225,29,72,.4); }
        .farah-onboarding > li.is-waiting .farah-onboarding-num { background: rgba(245,158,11,.2); }
        .farah-onboarding > li.is-problem .farah-onboarding-num { background: #e11d48; color: #fff; }
        .farah-onboarding-label { font-weight: 600; }
        .farah-onboarding-detail { font-size: .85rem; opacity: .75; margin-top: .15rem; }
        .farah-onboarding-items { display: grid; gap: .25rem; margin-top: .4rem; font-size: .85rem; }
        .farah-onboarding-items li { display: flex; align-items: center; gap: .5rem; }
        .farah-onboarding-dot { width: .55rem; height: .55rem; border-radius: 999px; background: rgba(127,127,127,.5); flex-shrink: 0; }
        .farah-onboarding-items li.is-done .farah-onboarding-dot { background: #10b981; }
        .farah-onboarding-items li.is-waiting .farah-onboarding-dot { background: #f59e0b; }
        .farah-onboarding-items li.is-problem .farah-onboarding-dot { background: #e11d48; }
        .farah-onboarding-item-status { opacity: .65; margin-inline-start: auto; }
        .farah-onboarding-warn { margin-top: .75rem; color: #e11d48; font-size: .9rem; }
    </style>
</x-filament-widgets::widget>
