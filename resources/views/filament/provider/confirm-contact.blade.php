{{-- The code for the e-mail / mobile, right under its field and only while a code is awaited: one joined
     box (code + confirm). Asking again is the button inside the field itself. --}}
<div class="farah-confirm">
    <div class="farah-confirm-group">
        <input type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" dir="ltr"
            class="farah-confirm-code" wire:model="data.{{ $kind }}_code"
            wire:keydown.enter.prevent="confirmCode('{{ $kind }}')"
            placeholder="{{ __('provider.register.code_placeholder') }}" aria-label="{{ __("provider.register.{$kind}_code") }}">
        <button type="button" class="farah-confirm-button" wire:click="confirmCode('{{ $kind }}')" wire:loading.class="is-busy" wire:target="confirmCode('{{ $kind }}')">{{ __('provider.register.confirm_code') }}</button>
    </div>
    @error("data.{$kind}_code") <span class="farah-confirm-error">{{ $message }}</span> @enderror
</div>
