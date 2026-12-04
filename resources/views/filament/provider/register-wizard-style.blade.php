{{-- Sign-up wizard buttons. Filament keeps an empty "cancel" slot on the first step, which pushed "Next" to the
     far end (the left in Arabic). Without it: step 1 shows "Next" at the start (right in Arabic); later steps
     show "Back" at the start and "Next" / "Create account" at the end. --}}
<style>
    .farah-signup-wizard .fi-sc-wizard-footer > div:nth-child(2) { display: none !important; }

    /* The password rules: hidden until the empty field is clicked, hidden again at the first character. */
    .farah-password-field:not(:has(input:focus:placeholder-shown)) .fi-sc:has(.farah-password-hint) { display: none; }
    /* One scale of type on the sign-up form: labels and inputs 14px, everything said under a field (confirm
       line, hints, errors) 12.5px, so a message never looks louder than the field it belongs to. */
    .farah-signup-wizard { --farah-note: .78rem; }
    .farah-signup-wizard .fi-grid { row-gap: 1rem; }
    .farah-signup-wizard .fi-fo-field-wrp-error-list { margin: 0; }
    .farah-signup-wizard .fi-fo-field-wrp-error-message,
    .farah-signup-wizard .fi-fo-field-wrp-helper-text,
    .farah-signup-wizard .farah-password-hint { font-size: var(--farah-note); line-height: 1.45; }

    /* Confirm e-mail / mobile under the field: same height whatever it shows, so nothing below it moves. */
    .farah-confirm { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; min-height: 1.9rem; font-size: var(--farah-note); line-height: 1.45; }
    .farah-confirm-code { width: 5.5rem; height: 1.9rem; padding: 0 .5rem; text-align: center; letter-spacing: .2em; border-radius: .45rem;
        border: 1px solid rgba(120,120,130,.45); background: transparent; color: inherit; font-size: .8125rem; }
    .farah-confirm-code:focus { outline: 2px solid var(--primary-500, #a21caf); outline-offset: 1px; }
    .farah-confirm-button { height: 1.9rem; padding: 0 .9rem; border-radius: .45rem; font-weight: 600; color: #fff; background: var(--primary-600, #a21caf); cursor: pointer; }
    .farah-confirm-button:hover { background: var(--primary-500, #c026d3); }
    .farah-confirm-button:active { transform: translateY(1px); }
    /* A link to look at, a full button to press: the padding is the pressable area. */
    .farah-confirm-link { min-height: 1.9rem; padding: 0 .4rem; margin-inline-start: -.4rem; border-radius: .45rem; font-weight: 500; color: var(--primary-600, #a21caf); cursor: pointer; }
    .farah-confirm-code + .farah-confirm-button + .farah-confirm-link { margin-inline-start: 0; }
    .farah-confirm-link:hover { text-decoration: underline; }
    .farah-confirm-link:active { background: rgba(162,28,175,.1); }
    .farah-confirm button.is-busy { opacity: .6; }
    .farah-confirm-ok { font-weight: 500; color: #15803d; }
    .dark .farah-confirm-ok { color: #4ade80; }
    .dark .farah-confirm-link { color: var(--primary-400, #e879f9); }
    .farah-confirm-error { flex-basis: 100%; color: #dc2626; }
</style>

{{-- A press that the page swallowed is carried out. Fields here are checked as soon as they are left, and while
     that check is on its way the panel switches its "Next" button off: pressing it straight from a field lost the
     first press (same for a button that moved under the finger when an error line appeared). The press is
     remembered and fired once, as soon as the button is on again. --}}
<script>
    if (! window.farahPressRescue) {
        window.farahPressRescue = true;
        const buttons = '.farah-signup-wizard .fi-sc-wizard-footer button, .farah-signup-wizard button[type=submit], .farah-confirm button';
        let pressed = null, clicked = false, at = 0, x = 0, y = 0;
        document.addEventListener('pointerdown', (e) => {
            pressed = e.target.closest ? e.target.closest(buttons) : null;
            clicked = false; at = Date.now(); x = e.clientX; y = e.clientY;
        }, true);
        document.addEventListener('click', (e) => {
            if (pressed && e.target.closest && e.target.closest('button') === pressed) clicked = true;
        }, true);
        document.addEventListener('pointerup', (e) => {
            const button = pressed;
            if (! button || Date.now() - at > 1500 || Math.hypot(e.clientX - x, e.clientY - y) > 12) return;
            let tries = 0;
            const fire = () => {
                if (clicked || pressed !== button || ! document.contains(button)) return;
                if (button.disabled || button.closest('[inert]')) {
                    if (++tries < 100) setTimeout(fire, 50);
                    return;
                }
                clicked = true;
                button.click();
            };
            setTimeout(fire, 40);
        }, true);
    }
</script>
