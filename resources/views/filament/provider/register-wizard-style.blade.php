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
    .farah-signup-wizard .fi-grid { row-gap: .85rem; }
    .farah-signup-wizard .fi-fo-field-wrp-error-list { margin: 0; }
    .farah-signup-wizard .fi-fo-field-wrp-error-message,
    .farah-signup-wizard .fi-fo-field-wrp-helper-text,
    .farah-signup-wizard .farah-password-hint { font-size: var(--farah-note); line-height: 1.45; }

    /* The terms and the privacy policy inside the agreement line read as links: brand colour, underlined. */
    .farah-signup-wizard label a { color: var(--primary-600, #a21caf); font-weight: 600; text-decoration: underline; text-underline-offset: 3px; }
    .farah-signup-wizard label a:hover { color: var(--primary-500, #c026d3); }
    .dark .farah-signup-wizard label a { color: var(--primary-400, #e879f9); }

    /* Confirm e-mail / mobile: a button inside the field's own box, "confirmed" in the same place. */
    .farah-signup-wizard .fi-input-wrp-label:has(.farah-verify) { padding-inline: .3rem; }
    .farah-verify { height: 1.75rem; padding: 0 .75rem; border-radius: .4rem; font-size: var(--farah-note); font-weight: 600; white-space: nowrap;
        color: var(--primary-700, #86198f); background: rgba(162,28,175,.1); cursor: pointer; }
    .farah-verify:hover { background: rgba(162,28,175,.18); }
    .farah-verify:active { transform: translateY(1px); }
    .dark .farah-verify { color: var(--primary-300, #f0abfc); background: rgba(232,121,249,.14); }
    .farah-verified { font-size: var(--farah-note); font-weight: 600; white-space: nowrap; color: #15803d; }
    .dark .farah-verified { color: #4ade80; }
    .farah-verify.is-busy, .farah-confirm button.is-busy { opacity: .6; }

    /* The code, under the field while it is awaited: one joined box, code on one side and confirm on the other. */
    .farah-confirm { display: flex; flex-wrap: wrap; align-items: center; gap: .3rem .6rem; font-size: var(--farah-note); line-height: 1.45; }
    .farah-confirm-group { display: inline-flex; height: 2rem; border-radius: .5rem; overflow: hidden; border: 1px solid rgba(120,120,130,.4); }
    .farah-confirm-group:focus-within { border-color: var(--primary-500, #a21caf); box-shadow: 0 0 0 1px var(--primary-500, #a21caf); }
    .farah-confirm-code { width: 6rem; padding: 0 .5rem; text-align: center; letter-spacing: .25em; border: 0; outline: 0;
        background: transparent; color: inherit; font-size: .8125rem; }
    .farah-confirm-code::placeholder { letter-spacing: 0; }
    .farah-confirm-button { padding: 0 .9rem; font-weight: 600; color: #fff; background: var(--primary-600, #a21caf); cursor: pointer; }
    .farah-confirm-button:hover { background: var(--primary-500, #c026d3); }
    .farah-confirm-error { color: #dc2626; }
</style>

{{-- A press that the page swallowed is carried out. Fields here are checked as soon as they are left, and while
     that check is on its way the panel switches its "Next" button off: pressing it straight from a field lost the
     first press (same for a button that moved under the finger when an error line appeared). The press is
     remembered and fired once, as soon as the button is on again. --}}
<script>
    if (! window.farahPressRescue) {
        window.farahPressRescue = true;
        const buttons = '.farah-signup-wizard .fi-sc-wizard-footer button, .farah-signup-wizard button[type=submit], .farah-confirm button, .farah-verify';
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
