{{-- Sign-up wizard buttons. Filament keeps an empty "cancel" slot on the first step, which pushed "Next" to the
     far end (the left in Arabic). Without it: step 1 shows "Next" at the start (right in Arabic); later steps
     show "Back" at the start and "Next" / "Create account" at the end. --}}
<style>
    .farah-signup-wizard .fi-sc-wizard-footer > div:nth-child(2) { display: none !important; }

    /* The password rules: hidden until the empty field is clicked, hidden again at the first character. */
    .farah-password-field:not(:has(input:focus:placeholder-shown)) .fi-sc:has(.farah-password-hint) { display: none; }
    /* Confirm e-mail / mobile under the field: same height whatever it shows, so nothing below it moves. */
    .farah-confirm { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; min-height: 2.1rem; font-size: .85rem; }
    .farah-confirm-code { width: 5.5rem; height: 2rem; padding: 0 .5rem; text-align: center; letter-spacing: .2em; border-radius: .5rem;
        border: 1px solid rgba(120,120,130,.45); background: transparent; color: inherit; font-size: .9rem; }
    .farah-confirm-code:focus { outline: 2px solid var(--primary-500, #a21caf); outline-offset: 1px; }
    .farah-confirm-button { height: 2rem; padding: 0 .8rem; border-radius: .5rem; font-weight: 600; color: #fff; background: var(--primary-600, #a21caf); }
    .farah-confirm-link { font-weight: 600; color: var(--primary-600, #a21caf); }
    .farah-confirm-link:hover { text-decoration: underline; }
    .farah-confirm button[disabled] { opacity: .6; }
    .farah-confirm-ok { font-weight: 600; color: #15803d; }
    .dark .farah-confirm-ok { color: #4ade80; }
    .dark .farah-confirm-link { color: var(--primary-400, #e879f9); }
    .farah-confirm-error { flex-basis: 100%; color: #dc2626; }
</style>
