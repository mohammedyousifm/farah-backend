{{-- The IBAN certificate on file: its state with Farah, and the way to open it. --}}
<div class="farah-cert">
    <x-filament::icon icon="heroicon-o-document-check" class="farah-cert-icon" />
    <div class="farah-cert-text">
        <div class="farah-cert-name">
            <strong>{{ $document->type->getLabel() }}</strong>
            <x-filament::badge :color="$document->status->getColor()">{{ $document->status->getLabel() }}</x-filament::badge>
        </div>
        @if ($document->status === \App\Enums\DocumentStatus::Rejected && filled($document->rejection_reason))
            <span class="is-danger">{{ __('provider.fields.reason') }}: {{ $document->rejection_reason }}</span>
        @elseif ($locked)
            <span>{{ __('provider.profile.cr_locked') }}</span>
        @else
            <span>{{ __('provider.documents.attached_at', ['date' => $document->created_at->translatedFormat('j F Y')]) }}</span>
        @endif
    </div>
    @if ($document->panelUrl())
        <x-filament::button tag="a" :href="$document->panelUrl()" target="_blank" rel="noopener" color="gray" size="sm">{{ __('provider.actions.open_file') }}</x-filament::button>
    @endif
</div>
<style>
    .farah-cert { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; padding: .85rem 1rem; border: 1px solid rgba(127,127,127,.25); border-radius: .75rem; }
    .farah-cert-icon { width: 1.6rem; height: 1.6rem; flex: none; color: var(--primary-600); }
    .dark .farah-cert-icon { color: var(--primary-400); }
    .farah-cert-text { flex: 1 1 10rem; min-width: 0; font-size: .85rem; }
    .farah-cert-text > span { opacity: .75; }
    .farah-cert-text > .is-danger { color: #dc2626; opacity: 1; }
    .farah-cert-name { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; font-size: .9rem; }
</style>
