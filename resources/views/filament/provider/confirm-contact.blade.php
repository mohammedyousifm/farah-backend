{{-- Confirming the e-mail / mobile on the sign-up page, right under its field: a link, then a short code box,
     then "confirmed". One fixed height for the three states, so the fields below never move. --}}
@php $state = $getLivewire()->contactState($kind); @endphp
<div class="farah-confirm">
    @if ($state === 'confirmed')
        <span class="farah-confirm-ok">{{ __('provider.register.verified') }}</span>
    @elseif ($state === 'code')
        <input type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" dir="ltr"
            class="farah-confirm-code" wire:model="data.{{ $kind }}_code"
            wire:keydown.enter.prevent="confirmCode('{{ $kind }}')"
            placeholder="{{ __('provider.register.code_placeholder') }}" aria-label="{{ __("provider.register.{$kind}_code") }}">
        <button type="button" class="farah-confirm-button" wire:click="confirmCode('{{ $kind }}')" wire:loading.class="is-busy" wire:target="confirmCode('{{ $kind }}')">{{ __('provider.register.confirm_code') }}</button>
        <button type="button" class="farah-confirm-link" wire:click="sendCode('{{ $kind }}')" wire:loading.class="is-busy" wire:target="sendCode('{{ $kind }}')">{{ __('provider.register.resend_code') }}</button>
        @error("data.{$kind}_code") <span class="farah-confirm-error">{{ $message }}</span> @enderror
    @elseif ($state === 'idle')
        <button type="button" class="farah-confirm-link" wire:click="sendCode('{{ $kind }}')" wire:loading.class="is-busy" wire:target="sendCode('{{ $kind }}')">{{ __("provider.register.verify_{$kind}") }}</button>
    @endif
</div>
