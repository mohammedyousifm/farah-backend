<style>
    /*
     * Farah panel skin. Deliberately quiet: neutral surfaces, hairline borders, one brand
     * colour (primary, see App\Filament\Support\Brand) for actions and the current page.
     * No gradients outside the logo itself.
     */
    :root {
        --farah-canvas: #F7F6F9;
        --farah-surface: #FFFFFF;
        --farah-line: #EAE8EF;
        --farah-ink: #16141C;
        --farah-ink-soft: #5E5A6B;
        --farah-ink-muted: #9A96A6;
        --farah-active-bg: #F6ECF9;
    }
    .dark {
        --farah-canvas: #0E0D12;
        --farah-surface: #16141B;
        --farah-line: #26232D;
        --farah-ink: #F3F1F7;
        --farah-ink-soft: #B9B5C4;
        --farah-ink-muted: #7D7988;
        --farah-active-bg: rgba(208, 139, 227, .12);
    }

    /* Brand lock-up */
    .farah-brand { display: flex; align-items: center; gap: .55rem; line-height: 1; color: var(--farah-ink); }
    .farah-brand-mark { height: 1.9rem; width: auto; }
    .farah-brand-text { display: flex; flex-direction: column; gap: .2rem; }
    .farah-brand-ar { font-size: 1.25rem; font-weight: 800; }
    .farah-brand-en { font-size: .55rem; letter-spacing: .4em; color: var(--farah-ink-muted); font-weight: 700; }
    .fi-simple-main .farah-brand { flex-direction: column; gap: .6rem; }
    /* Sign-in and sign-up: the mark alone, no word under it, so the form starts higher. */
    .fi-simple-main .farah-brand-mark { height: 3rem; }
    .fi-simple-main .farah-brand-text { display: none; }
    .fi-simple-header .fi-logo { height: auto !important; margin-bottom: .35rem; }

    /* Canvas */
    .fi-body, .fi-main-ctn { background: var(--farah-canvas); }

    /* Top bar: flat, hairline divider */
    .fi-topbar, .fi-topbar-ctn > nav { background: var(--farah-surface) !important; box-shadow: none !important; border-bottom: 1px solid var(--farah-line); }

    /* Sidebar: light surface, quiet labels, the current page marked with a tint + a short bar */
    .fi-sidebar { background: var(--farah-surface) !important; border-inline-end: 1px solid var(--farah-line); }
    .fi-sidebar-header { background: var(--farah-surface) !important; box-shadow: none !important; border-bottom: 1px solid var(--farah-line) !important; }
    .fi-sidebar-group-label { color: var(--farah-ink-muted) !important; font-size: .72rem !important; font-weight: 700 !important; letter-spacing: .02em; }
    .fi-sidebar-item-label { color: var(--farah-ink-soft) !important; font-weight: 600; }
    .fi-sidebar-item-icon { color: var(--farah-ink-muted) !important; }
    .fi-sidebar-item-btn { position: relative; border-radius: .6rem; transition: background .12s, color .12s; }
    .fi-sidebar-item-btn:hover { background: var(--farah-canvas) !important; }
    .fi-sidebar-item-btn:hover .fi-sidebar-item-label { color: var(--farah-ink) !important; }
    .fi-sidebar-item.fi-active > .fi-sidebar-item-btn { background: var(--farah-active-bg) !important; box-shadow: none !important; }
    .fi-sidebar-item.fi-active > .fi-sidebar-item-btn::before {
        content: ""; position: absolute; inset-inline-start: -.75rem; top: 22%; bottom: 22%; width: 3px;
        border-radius: 0 3px 3px 0; background: var(--primary-600);
    }
    [dir="rtl"] .fi-sidebar-item.fi-active > .fi-sidebar-item-btn::before { border-radius: 3px 0 0 3px; }
    .fi-sidebar-item.fi-active .fi-sidebar-item-label { color: var(--primary-600) !important; font-weight: 700; }
    .fi-sidebar-item.fi-active .fi-sidebar-item-icon { color: var(--primary-600) !important; }
    .dark .fi-sidebar-item.fi-active .fi-sidebar-item-label,
    .dark .fi-sidebar-item.fi-active .fi-sidebar-item-icon { color: var(--primary-300) !important; }
    .dark .fi-sidebar-item.fi-active > .fi-sidebar-item-btn::before { background: var(--primary-400); }

    /* Sidebar still scrolls (mouse wheel / trackpad / touch), but without a visible scrollbar. */
    .fi-sidebar-nav, .fi-sidebar nav { scrollbar-width: none; -ms-overflow-style: none; }
    .fi-sidebar-nav::-webkit-scrollbar, .fi-sidebar nav::-webkit-scrollbar { display: none; width: 0; height: 0; }

    /* Tenant (business) switcher at the top of the provider sidebar */
    .fi-sidebar .fi-tenant-menu-trigger { border: 1px solid var(--farah-line); border-radius: .75rem; background: var(--farah-canvas); }
    .fi-sidebar .fi-tenant-menu-trigger-tenant-name { color: var(--farah-ink) !important; font-weight: 700; }

    /* Content surfaces: hairline cards instead of shadows */
    .fi-section, .fi-ta-ctn, .fi-wi-stats-overview-stat, .fi-fo-tabs, .fi-sc-tabs, .fi-in-tabs {
        box-shadow: none !important; border: 1px solid var(--farah-line) !important; --tw-ring-shadow: 0 0 #0000 !important;
    }
    .fi-header-heading { font-weight: 800; letter-spacing: -.01em; }
    .fi-ta-header-cell-label { font-weight: 700; color: var(--farah-ink-soft); }
    .fi-ta-text-item { font-variant-numeric: tabular-nums; }
    /* Tables stay on one line per row and scroll sideways; a cell never breaks into stacked lines. */
    .fi-ta-content { overflow-x: auto; }
    .fi-ta-table th, .fi-ta-table td, .fi-ta-table .fi-ta-text:not(.fi-wrapped) .fi-ta-text-item, .fi-ta-table .fi-ta-text:not(.fi-wrapped) .fi-ta-text-item-label, .fi-ta-table .fi-ta-header-cell-label { white-space: nowrap !important; }
    /* Columns written to wrap (long replies, reasons, notes) stay readable in full, in a column of fixed width. */
    .fi-ta-table td:has(.fi-ta-text.fi-wrapped), .fi-ta-table .fi-ta-text.fi-wrapped, .fi-ta-table .fi-ta-text.fi-wrapped * { white-space: normal !important; }
    .fi-ta-table .fi-ta-text.fi-wrapped { min-width: 18rem; max-width: 32rem; }
    /* Light/dark switch lives in the top bar; the copy inside the account menu is hidden. */
    .fi-theme-switcher, .fi-dropdown-list:has(> .fi-theme-switcher) { display: none !important; }
    .farah-theme-toggle { display: inline-flex; align-items: center; justify-content: center; width: 2.25rem; height: 2.25rem; border-radius: .6rem; color: var(--farah-ink-muted); }
    .farah-theme-toggle:hover { background: var(--farah-canvas); color: var(--farah-ink); }
    /* The unread count sits on the bell itself, not beside it. */
    .fi-topbar .fi-icon-btn > .fi-icon-btn-badge-ctn { inset-inline-start: 62% !important; top: .45rem !important; }
    /* Sidebar: the main pages sit at the top with no heading and no gap above them. */
    .fi-sidebar-nav { padding-top: .75rem !important; }
    .fi-sidebar-nav-groups { row-gap: 1rem !important; }
    .fi-badge { font-weight: 700; }

    /* Sign-in / register: calm neutral canvas, the card carries the brand */
    .fi-simple-layout { background: var(--farah-canvas) !important; }
    .fi-simple-main { box-shadow: 0 1px 2px rgba(16, 12, 24, .04), 0 12px 32px -12px rgba(16, 12, 24, .12) !important; border: 1px solid var(--farah-line); }

    .farah-json { font-size: .75rem; white-space: pre-wrap; word-break: break-word; direction: ltr; text-align: left; }
    /* Payload viewer (Integration Logs): readable rows + raw JSON. Payload text stays left-to-right in both languages. */
    .fj { min-width: 0; }
    .fj-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; margin-bottom: .75rem; }
    .fj-tabs { display: inline-flex; padding: 2px; border: 1px solid var(--farah-line); border-radius: .5rem; background: var(--farah-canvas); }
    .fj-tabs button { padding: .25rem .75rem; border-radius: .375rem; font-size: .75rem; font-weight: 700; color: var(--farah-ink-soft); }
    .fj-tabs button.is-on { background: var(--farah-surface); color: var(--farah-ink); box-shadow: 0 1px 2px rgba(16, 12, 24, .08); }
    .fj-tools, .fj-acts { display: inline-flex; flex-wrap: wrap; align-items: center; gap: .375rem; }
    .fj-acts { margin-inline-start: .5rem; }
    .fj-btn { padding: .125rem .5rem; border: 1px solid var(--farah-line); border-radius: .375rem; font-size: .7rem; font-weight: 700; color: var(--farah-ink-soft); background: var(--farah-surface); white-space: nowrap; }
    .fj-btn:hover { color: var(--primary-600, #B21FD1); border-color: currentColor; }
    .fj-copied { font-size: .7rem; font-weight: 700; color: rgb(5, 150, 105); }
    .fj-note, .fj-empty, .fj-sum { font-size: .75rem; color: var(--farah-ink-muted); }
    .fj-rows { margin: 0; direction: ltr; text-align: left; font-size: .8rem; }
    .fj-row { display: grid; grid-template-columns: minmax(6rem, 30%) minmax(0, 1fr); gap: .75rem; padding: .375rem 0; border-bottom: 1px solid var(--farah-line); }
    .fj-row:last-child { border-bottom: 0; }
    .fj-row.fj-nested { display: block; }
    .fj-row.fj-nested summary { display: flex; gap: .75rem; cursor: pointer; list-style: revert; }
    .fj-row.fj-nested dd { margin: .25rem 0 0; padding-inline-start: 1rem; border-inline-start: 2px solid var(--farah-line); }
    .fj-key { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-weight: 700; color: var(--farah-ink-soft); overflow-wrap: anywhere; }
    .fj-row > dd { margin: 0; min-width: 0; }
    .fj-val { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; overflow-wrap: anywhere; word-break: break-word; }
    .fj-raw { margin: 0; padding: .75rem; max-height: 32rem; overflow: auto; border-radius: .5rem; background: var(--farah-canvas); border: 1px solid var(--farah-line); }
    .fj-k { color: #7C3AED; } .fj-s { color: #047857; } .fj-n { color: #B45309; } .fj-b { color: #BE185D; font-weight: 700; }
    .dark .fj-k { color: #C4B5FD; } .dark .fj-s { color: #6EE7B7; } .dark .fj-n { color: #FCD34D; } .dark .fj-b { color: #F9A8D4; }
    .farah-diff td { vertical-align: top; padding: .25rem .5rem; border-bottom: 1px solid var(--farah-line); }

    /* Big numbers stay on one line ("5,440.00 SAR" used to break in two). */
    .fi-wi-stats-overview-stat-value { font-size: clamp(1.15rem, 1.6vw, 1.6rem) !important; white-space: nowrap; line-height: 1.3 !important; }

    /* The row under the pointer is easy to follow across a wide table. */
    .fi-ta-table tbody tr:hover > td { background: var(--farah-active-bg); }
    .dark .fi-ta-table tbody tr:hover > td { background: rgba(178, 31, 209, .10); }

    /* Keyboard users always see where they are. */
    :focus-visible { outline: 2px solid var(--primary-500, #B21FD1); outline-offset: 2px; border-radius: 6px; }

    /* Thin, quiet scrollbars instead of the heavy default ones. */
    * { scrollbar-width: thin; scrollbar-color: rgba(127, 127, 127, .35) transparent; }
    ::-webkit-scrollbar { width: 8px; height: 8px; }
    ::-webkit-scrollbar-thumb { background: rgba(127, 127, 127, .35); border-radius: 999px; }
    ::-webkit-scrollbar-track { background: transparent; }

    /* Selected text in the brand colour; no animation for people who asked their device for less motion. */
    ::selection { background: rgba(178, 31, 209, .22); }
    @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration: .01ms !important; transition-duration: .01ms !important; scroll-behavior: auto !important; } }
</style>

{{-- Opening a page from the bell (or any link) closes the notifications drawer: with in-place page changes it
     would otherwise stay open over the page that was just opened. --}}
<script>
    if (! window.farahBellCloser) {
        window.farahBellCloser = true;
        const closeBell = () => window.dispatchEvent(new CustomEvent('close-modal', { detail: { id: 'database-notifications' } }));
        document.addEventListener('livewire:navigate', closeBell);
        document.addEventListener('click', (e) => {
            if (e.target.closest('#database-notifications a[href]')) closeBell();
        });
    }
</script>
{{-- A wide table scrolls sideways: its row buttons stay in view instead of hiding past the edge on a laptop. --}}
<style>
    .fi-ta-table > tbody > .fi-ta-row > .fi-ta-cell:last-child:has(> .fi-ta-actions) {
        position: sticky; inset-inline-end: 0; z-index: 1; background-color: #fff;
    }
    .dark .fi-ta-table > tbody > .fi-ta-row > .fi-ta-cell:last-child:has(> .fi-ta-actions) { background-color: #18181b; }

    .farah-code-header { display: flex; flex-direction: column; align-items: center; text-align: center; }
    .farah-code-icon { width: 7.5rem; height: 7.5rem; color: var(--primary-600); margin-block: -.5rem .25rem; }
    .dark .farah-code-icon { color: var(--primary-400); }
    .farah-code-header h1 { font-size: 1.05rem; font-weight: 700; color: var(--farah-ink); }
    .farah-code-header p { margin-top: .5rem; font-size: .9rem; line-height: 1.7; color: var(--farah-ink-soft); }
    .farah-code-input { text-align: center; font-size: 1.35rem !important; letter-spacing: .45em; padding-block: .7rem !important; }
</style>
