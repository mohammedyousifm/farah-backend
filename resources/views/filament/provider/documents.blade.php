@php
    $colors = ['done' => 'success', 'waiting' => 'warning', 'todo' => 'gray', 'problem' => 'danger'];
@endphp
<x-filament-panels::page>
    <x-filament::section icon="heroicon-o-document-check" :heading="__('provider.documents.needed_title')"
        :description="$rows === [] ? __('provider.documents.optional_hint') : __('provider.documents.needed_hint')">
        @if ($rows !== [])
            <ul class="farah-docs">
                @foreach ($rows as $row)
                    <li class="farah-doc" wire:key="slot-{{ $row['key'] }}">
                        <div class="farah-doc-main">
                            <div class="farah-doc-name">{{ $row['label'] }}</div>
                            @if (filled($row['why']))<div class="farah-doc-sub">{{ $row['why'] }}</div>@endif
                            @if ($row['doc'])
                                <div class="farah-doc-sub">
                                    @if ($row['state'] === 'done' && $row['doc']->reviewed_at)
                                        {{ __('provider.documents.approved_at', ['date' => $row['doc']->reviewed_at->translatedFormat('j F Y')]) }}
                                    @elseif ($row['state'] === 'waiting')
                                        {{-- Before the request is sent nothing is "under review" yet: it is only attached. --}}
                                        {{ __($draft ? 'provider.documents.attached_at' : 'provider.documents.sent_at', ['date' => $row['doc']->created_at->translatedFormat('j F Y')]) }}
                                    @endif
                                </div>
                            @endif
                            @if ($row['state'] === 'problem' && filled($row['doc']?->rejection_reason))
                                <div class="farah-doc-reason">{{ __('provider.fields.reason') }}: {{ $row['doc']->rejection_reason }}</div>
                            @endif
                            @error("uploads.{$row['key']}") <div class="farah-doc-reason">{{ $message }}</div> @enderror
                        </div>
                        <x-filament::badge :color="$colors[$row['tone']]">{{ $row['status'] }}</x-filament::badge>
                        <div class="farah-doc-actions">
                            @if ($row['doc']?->panelUrl())
                                <a class="farah-doc-link" href="{{ $row['doc']->panelUrl() }}" target="_blank" rel="noopener">{{ __('provider.actions.open_file') }}</a>
                            @endif
                            @if ($canManage && $row['doc'] && $row['state'] !== 'done' && ! ($underReview && $row['state'] === 'waiting'))
                                <button type="button" class="farah-doc-link is-danger" wire:click="remove({{ $row['doc']->id }})"
                                    wire:confirm="{{ __('provider.documents.remove_hint') }}">{{ __('filament-actions::delete.single.label') }}</button>
                            @endif
                            @if ($canManage && $row['can_attach'])
                                <label class="farah-doc-attach" wire:loading.class="is-busy" wire:target="uploads.{{ $row['key'] }}">
                                    <input type="file" accept="application/pdf,image/jpeg,image/png" wire:model="uploads.{{ $row['key'] }}">
                                    <span wire:loading.remove wire:target="uploads.{{ $row['key'] }}">{{ __($row['doc'] ? 'provider.documents.replace' : 'provider.documents.attach') }}</span>
                                    <span wire:loading wire:target="uploads.{{ $row['key'] }}">{{ __('provider.documents.attaching') }}</span>
                                </label>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
            <div class="farah-doc-note">
                <p>{{ __('provider.documents.auto_submit') }}</p>
                <p>{{ __('provider.documents.file_hint') }}</p>
            </div>
        @endif
    </x-filament::section>

    @if ($others->isNotEmpty())
        <x-filament::section icon="heroicon-o-folder" :heading="__('provider.documents.others_title')">
            <ul class="farah-docs">
                @foreach ($others as $doc)
                    <li class="farah-doc" wire:key="doc-{{ $doc->id }}">
                        <div class="farah-doc-main">
                            <div class="farah-doc-name">{{ $doc->type->getLabel() }}@if ($doc->sector) — {{ $doc->sector->tr('name') }}@endif</div>
                            @if (filled($doc->title))<div class="farah-doc-sub">{{ $doc->title }}</div>@endif
                            @if ($doc->status === \App\Enums\DocumentStatus::Rejected && filled($doc->rejection_reason))
                                <div class="farah-doc-reason">{{ __('provider.fields.reason') }}: {{ $doc->rejection_reason }}</div>
                            @endif
                        </div>
                        <x-filament::badge :color="$doc->status->getColor()">{{ $doc->status->getLabel() }}</x-filament::badge>
                        <div class="farah-doc-actions">
                            @if ($doc->panelUrl())
                                <a class="farah-doc-link" href="{{ $doc->panelUrl() }}" target="_blank" rel="noopener">{{ __('provider.actions.open_file') }}</a>
                            @endif
                            @if ($canManage && $doc->status !== \App\Enums\DocumentStatus::Approved)
                                <button type="button" class="farah-doc-link is-danger" wire:click="remove({{ $doc->id }})"
                                    wire:confirm="{{ __('store.documents.delete_hint') }}">{{ __('filament-actions::delete.single.label') }}</button>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    <style>
        .farah-docs { display: flex; flex-direction: column; }
        .farah-doc { display: flex; align-items: center; gap: .75rem 1rem; flex-wrap: wrap; padding: .85rem 0; border-top: 1px solid rgba(120,120,130,.18); }
        .farah-doc:first-child { border-top: 0; padding-top: 0; }
        .farah-doc:last-child { padding-bottom: 0; }
        .farah-doc-main { flex: 1 1 14rem; min-width: 0; }
        .farah-doc-name { font-weight: 600; font-size: .9rem; }
        .farah-doc-sub { font-size: .8rem; opacity: .7; margin-top: .1rem; }
        .farah-doc-reason { font-size: .8rem; color: #dc2626; margin-top: .15rem; }
        .farah-doc-actions { display: flex; align-items: center; gap: .9rem; min-width: 9rem; justify-content: flex-end; }
        .farah-doc-link { font-size: .8125rem; font-weight: 600; color: var(--primary-600, #a21caf); cursor: pointer; }
        .farah-doc-link:hover { text-decoration: underline; }
        .farah-doc-link.is-danger { color: #dc2626; }
        .farah-doc-attach { display: inline-flex; align-items: center; height: 2.1rem; padding: 0 1rem; border-radius: .5rem; font-size: .8125rem; font-weight: 600;
            color: #fff; background: var(--primary-600, #a21caf); cursor: pointer; white-space: nowrap; }
        .farah-doc-attach input[type=file] { position: absolute; width: 1px; height: 1px; opacity: 0; overflow: hidden; clip: rect(0, 0, 0, 0); }
        .farah-doc-attach { position: relative; }
        .farah-doc-attach:hover { background: var(--primary-500, #c026d3); }
        .farah-doc-attach:focus-within { outline: 2px solid var(--primary-500, #a21caf); outline-offset: 2px; }
        .farah-doc-attach.is-busy { opacity: .65; pointer-events: none; }
        .farah-doc-note { font-size: .8rem; opacity: .8; margin-top: 1rem; padding: .6rem .8rem; border-radius: .6rem; background: rgba(127,127,127,.09); display: grid; gap: .2rem; }
        .dark .farah-doc-link { color: var(--primary-400, #e879f9); }
    </style>
</x-filament-panels::page>
